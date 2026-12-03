<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Zero-dependency resume auto-parser for PDF, DOCX, RTF, and TXT files.
 * Extracts candidate name, phone, email, current/expected CTC, experience, notice period, location, and skills.
 */
class ResumeParserService
{
    /** @var array<int, string> */
    private const KNOWN_CITIES = [
        'New Delhi', 'Delhi', 'Noida', 'Greater Noida', 'Gurgaon', 'Gurugram', 'Faridabad', 'Ghaziabad',
        'Mumbai', 'Navi Mumbai', 'Thane', 'Pune', 'Bengaluru', 'Bangalore', 'Hyderabad', 'Chennai',
        'Kolkata', 'Ahmedabad', 'Jaipur', 'Chandigarh', 'Mohali', 'Indore', 'Lucknow', 'Surat',
        'Vadodara', 'Nagpur', 'Nashik', 'Kochi', 'Coimbatore', 'Bhopal', 'Ludhiana', 'Kanpur',
        'Patna', 'Dehradun', 'Visakhapatnam', 'Mysuru', 'Mysore', 'Trivandrum', 'Thiruvananthapuram',
    ];

    /** @var array<int, string> */
    private const KNOWN_SKILLS = [
        'PHP', 'Laravel', 'JavaScript', 'TypeScript', 'React', 'Angular', 'Vue', 'Node.js', 'Python',
        'Django', 'Java', 'Spring Boot', '.NET', 'ASP.NET', 'C#', 'C++', 'SQL', 'MySQL', 'PostgreSQL',
        'MongoDB', 'AWS', 'Azure', 'Docker', 'Kubernetes', 'HTML', 'CSS', 'Tailwind', 'Git', 'REST API',
        'Tally', 'Tally Prime', 'GST', 'TDS', 'SAP', 'SAP FICO', 'Excel', 'Advanced Excel', 'Power BI',
        'Tableau', 'AutoCAD', 'SolidWorks', 'Revit', 'BIM', 'MEP', 'HVAC', 'PLC', 'SCADA', 'QA', 'QC',
        'B2B Sales', 'B2C Sales', 'Business Development', 'Lead Generation', 'Account Management',
        'Channel Sales', 'Field Sales', 'Key Account Management', 'CRM', 'Salesforce', 'Digital Marketing',
        'SEO', 'SEM', 'Google Ads', 'Meta Ads', 'Social Media Marketing', 'Content Writing', 'Video Editing',
        'Premiere Pro', 'After Effects', 'Photoshop', 'Illustrator', 'Figma', 'HR Operations', 'Recruitment',
        'Payroll', 'Compliance', 'Supply Chain', 'Procurement', 'Logistics', 'Operations', 'Project Management',
    ];

    /**
     * @return array<string, mixed>
     */
    public function parseUploadedFile(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: '');
        $path = $file->getRealPath();
        $rawText = '';

        if ($path && file_exists($path)) {
            $rawText = $this->extractTextFromPath($path, $ext);
        }

        return $this->extractFieldsFromText($rawText, pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
    }

    public function extractTextFromPath(string $path, string $ext): string
    {
        if (! file_exists($path)) {
            return '';
        }

        return match (strtolower($ext)) {
            'docx' => $this->extractFromDocx($path),
            'pdf' => $this->extractFromPdf($path),
            'rtf' => $this->extractFromRtf((string) file_get_contents($path)),
            default => (string) file_get_contents($path),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function extractFieldsFromText(string $text, ?string $fallbackFilename = null): array
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', ' ', $text) ?? $text;
        $clean = str_replace(["\r\n", "\r"], "\n", $clean);
        $lines = array_values(array_filter(array_map(fn ($l) => trim(preg_replace('/\s+/', ' ', $l) ?? $l), explode("\n", $clean))));
        $flat = implode("\n", $lines);

        $email = $this->extractEmail($flat);
        $phone = $this->extractPhone($flat);
        $fullName = $this->extractName($lines, $email, $fallbackFilename);
        $currentCtc = $this->extractCtc($flat, '(?:current\s*(?:annual\s*)?(?:ctc|salary|package)|present\s*(?:ctc|salary)|ctc\s*(?:drawn|current)|annual\s*ctc|ctc)');
        $expectedCtc = $this->extractCtc($flat, '(?:expected\s*(?:annual\s*)?(?:ctc|salary|package)|ectc|desired\s*(?:ctc|salary))');
        $totalExperience = $this->extractExperience($flat);
        $noticeDays = $this->extractNoticePeriod($flat);
        $location = $this->extractLocation($flat);
        $skills = $this->extractSkills($flat);

        $detected = [];
        if ($fullName) {
            $detected[] = 'Name';
        }
        if ($phone) {
            $detected[] = 'Phone';
        }
        if ($email) {
            $detected[] = 'Email';
        }
        if ($currentCtc !== null) {
            $detected[] = 'Current CTC';
        }
        if ($expectedCtc !== null) {
            $detected[] = 'Expected CTC';
        }
        if ($totalExperience !== null) {
            $detected[] = 'Experience';
        }
        if ($noticeDays !== null) {
            $detected[] = 'Notice Period';
        }
        if ($location) {
            $detected[] = 'Location';
        }
        if (! empty($skills)) {
            $detected[] = 'Skills';
        }

        return [
            'full_name' => $fullName,
            'mobile_number' => $phone,
            'email' => $email,
            'current_ctc' => $currentCtc,
            'expected_ctc' => $expectedCtc,
            'total_experience' => $totalExperience,
            'notice_period_days' => $noticeDays,
            'current_location' => $location,
            'skills_csv' => implode(', ', $skills),
            'detected_fields' => $detected,
        ];
    }

    private function extractFromDocx(string $path): string
    {
        if (! class_exists(ZipArchive::class)) {
            return '';
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return '';
        }

        $xml = '';
        foreach (['word/header1.xml', 'word/document.xml'] as $entry) {
            $content = $zip->getFromName($entry);
            if ($content !== false) {
                $xml .= "\n".$content;
            }
        }
        $zip->close();

        $xml = preg_replace('/<\/w:(?:p|tr|tc|br)>/i', "\n", $xml) ?? $xml;

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function extractFromPdf(string $path): string
    {
        $raw = (string) file_get_contents($path);
        if ($raw === '') {
            return '';
        }

        $chunks = [];

        // Extract text from compressed FlateDecode streams as well as uncompressed streams
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $matches)) {
            foreach ($matches[1] as $stream) {
                $decoded = @gzuncompress($stream);
                if ($decoded === false) {
                    $decoded = @gzinflate($stream);
                }
                $data = $decoded !== false ? $decoded : $stream;
                $extracted = $this->extractPdfTextOperators($data);
                if ($extracted !== '') {
                    $chunks[] = $extracted;
                }
            }
        }

        // Fallback: scan raw PDF bytes for plain text operators
        if (empty($chunks)) {
            $chunks[] = $this->extractPdfTextOperators($raw);
        }

        $result = trim(implode("\n", $chunks));
        if ($result === '') {
            // Last resort readable ASCII extraction
            if (preg_match_all('/[A-Za-z0-9@.+:,\/\- ]{5,}/', $raw, $ascii)) {
                $result = implode("\n", array_slice($ascii[0], 0, 200));
            }
        }

        return $result;
    }

    private function extractPdfTextOperators(string $data): string
    {
        $lines = [];
        // Match PDF text blocks inside Tj or TJ operators
        if (preg_match_all('/\(([^()]*)\)\s*Tj/s', $data, $tj)) {
            foreach ($tj[1] as $s) {
                $lines[] = $this->unescapePdfString($s);
            }
        }
        if (preg_match_all('/\[(.*?)\]\s*TJ/s', $data, $tjs)) {
            foreach ($tjs[1] as $arr) {
                if (preg_match_all('/\(([^()]*)\)/s', $arr, $parts)) {
                    $lines[] = implode('', array_map(fn ($s) => $this->unescapePdfString($s), $parts[1]));
                }
            }
        }

        return trim(implode("\n", array_filter($lines, fn ($l) => trim($l) !== '')));
    }

    private function unescapePdfString(string $str): string
    {
        return str_replace(['\\(', '\\)', '\\\\', '\\n', '\\r', '\\t'], ['(', ')', '\\', "\n", "\n", ' '], $str);
    }

    private function extractFromRtf(string $rtf): string
    {
        $text = preg_replace('/\\\\par[d]?/', "\n", $rtf) ?? $rtf;
        $text = preg_replace('/\\\\[a-z]+\d* ?/i', ' ', $text) ?? $text;
        $text = str_replace(['{', '}'], '', $text);

        return trim($text);
    }

    private function extractEmail(string $text): ?string
    {
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $m)) {
            return strtolower(trim($m[0]));
        }

        return null;
    }

    private function extractPhone(string $text): ?string
    {
        if (preg_match('/(?:\+91[\s\-]?|91[\s\-]?|0)?([6-9]\d{4}[\s\-]?\d{5})\b/', $text, $m)) {
            $digits = preg_replace('/\D+/', '', $m[1]);
            if (is_string($digits) && strlen($digits) === 10) {
                return $digits;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function extractName(array $lines, ?string $email, ?string $fallbackFilename): ?string
    {
        // Explicit "Name: ..." label first
        foreach (array_slice($lines, 0, 20) as $line) {
            if (preg_match('/^(?:full\s*)?name\s*[:\-]\s*([A-Za-z][A-Za-z.\s]{1,50})$/i', $line, $m)) {
                return ucwords(strtolower(trim($m[1])));
            }
        }

        // Top clean header line (2-4 alphabetic words, skipping generic headings)
        $ignorePattern = '/^(?:resume|curriculum\s*vitae|cv|bio[\s\-]?data|profile|summary|contact|mobile|phone|email|address|objective|experience|education)$/i';
        foreach (array_slice($lines, 0, 8) as $line) {
            $candidate = trim(preg_replace('/[^A-Za-z.\s]/', '', $line) ?? '');
            $words = array_values(array_filter(explode(' ', $candidate)));
            if (count($words) >= 2 && count($words) <= 4 && strlen($candidate) <= 45 && ! preg_match($ignorePattern, $candidate) && ! str_contains($line, '@') && ! preg_match('/\d{5,}/', $line)) {
                return ucwords(strtolower($candidate));
            }
        }

        if ($fallbackFilename) {
            $cleaned = preg_replace('/(?:resume|cv|updated|new|latest|final|\d+|_+|\-+)/i', ' ', $fallbackFilename) ?? '';
            $cleaned = trim(preg_replace('/\s+/', ' ', $cleaned) ?? '');
            if (strlen($cleaned) >= 3 && strlen($cleaned) <= 45) {
                return ucwords(strtolower($cleaned));
            }
        }

        if ($email) {
            $local = explode('@', $email)[0];
            $cleaned = trim(preg_replace('/[^a-zA-Z]+/', ' ', $local) ?? '');
            if (strlen($cleaned) >= 3) {
                return ucwords(strtolower($cleaned));
            }
        }

        return null;
    }

    private function extractCtc(string $text, string $labelPattern): ?int
    {
        $regex = '/'.$labelPattern.'\s*[:\-=]?\s*(?:rs\.?|inr|₹)?\s*(\d+(?:[.,]\d+)?)\s*(lpa|lakhs?|lacs?|l\/a|l\b|k|per\s*month|pm|\/month)?/i';
        if (! preg_match($regex, $text, $m)) {
            return null;
        }

        $numStr = str_replace(',', '', $m[1]);
        $val = (float) $numStr;
        $unit = strtolower(trim($m[2] ?? ''));

        if ($val <= 0) {
            return null;
        }

        if (str_contains($unit, 'l') || ($unit === '' && $val < 100)) {
            return (int) round($val * 100000);
        }
        if ($unit === 'k') {
            return (int) round($val * 1000 * ($val <= 300 ? 12 : 1));
        }
        if (str_contains($unit, 'month') || $unit === 'pm') {
            return (int) round($val * 12);
        }

        return (int) round($val);
    }

    private function extractExperience(string $text): ?float
    {
        if (preg_match('/(?:total\s*experience|experience|work\s*experience)\s*[:\-]?\s*(\d+(?:\.\d)?)\s*\+?\s*(?:years?|yrs?)/i', $text, $m)) {
            return min(50.0, (float) $m[1]);
        }
        if (preg_match('/(\d+(?:\.\d)?)\s*\+?\s*(?:years?|yrs?)\s*(?:of\s*)?(?:experience|exp)/i', $text, $m)) {
            return min(50.0, (float) $m[1]);
        }

        return null;
    }

    private function extractNoticePeriod(string $text): ?int
    {
        if (preg_match('/notice\s*period\s*[:\-]?\s*immediate/i', $text)) {
            return 0;
        }
        if (preg_match('/notice\s*period\s*[:\-]?\s*(\d+)\s*(days?|months?)/i', $text, $m)) {
            $n = (int) $m[1];

            return str_starts_with(strtolower($m[2]), 'month') ? $n * 30 : $n;
        }

        return null;
    }

    private function extractLocation(string $text): ?string
    {
        foreach (self::KNOWN_CITIES as $city) {
            if (preg_match('/\b'.preg_quote($city, '/').'\b/i', $text)) {
                return $city;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function extractSkills(string $text): array
    {
        $matched = [];
        foreach (self::KNOWN_SKILLS as $skill) {
            $pattern = '/(?<![A-Za-z0-9])'.preg_quote($skill, '/').'(?![A-Za-z0-9])/i';
            if (preg_match($pattern, $text)) {
                $matched[] = $skill;
            }
            if (count($matched) >= 12) {
                break;
            }
        }

        return $matched;
    }
}
