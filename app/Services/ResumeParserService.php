<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Extracts candidate details from PDF, DOCX, RTF, and TXT resumes locally.
 * Extracts full name, mobile number, email, current location, total experience,
 * current/expected CTC, notice period, and skills when supported by the resume.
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

    private static ?string $compiledCityRegex = null;

    private static ?string $compiledSkillsRegex = null;

    public function __construct(private readonly PdfTextExtractor $pdfTextExtractor) {}

    /**
     * @return array<string, mixed>
     */
    public function parseUploadedFile(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: '');
        $path = $file->getRealPath();
        $rawText = '';
        $isImageOnly = false;
        $isEncrypted = false;
        $ocrAvailable = false;
        $usedOcr = false;

        if ($path && file_exists($path)) {
            if ($ext === 'pdf') {
                $diag = $this->pdfTextExtractor->extractWithDiagnostics($path);
                $rawText = $diag['text'];
                $isEncrypted = $diag['is_encrypted'];
                $ocrAvailable = $diag['ocr_available'];
                $usedOcr = $diag['used_ocr'];
                $hasLetters = preg_match('/\p{L}/u', mb_scrub($rawText)) === 1;
                $isImageOnly = ! $isEncrypted && ! $hasLetters && $diag['has_images'];
            } else {
                $rawText = $this->extractTextFromPath($path, $ext);
            }
        }

        $isReadable = preg_match('/\p{L}/u', mb_scrub($rawText)) === 1;
        $parseNotice = null;
        if ($ext === 'pdf' && ! $isReadable) {
            if ($isEncrypted) {
                $parseNotice = 'This PDF is password-protected or encrypted, so details could not be read automatically. Enter the candidate details manually below.';
            } elseif ($isImageOnly && ! $ocrAvailable) {
                $parseNotice = 'This PDF appears to be image-only (scanned) and local OCR is not installed on this server. Enter the candidate details manually below.';
            } else {
                $parseNotice = 'No readable text was found in this PDF. Upload a text-based copy or enter the candidate details manually below.';
            }
        }

        // Never treat the filename as the candidate's name.
        return $this->extractFieldsFromText($rawText) + [
            'text_status' => $isReadable ? 'readable' : 'unreadable',
            'is_image_only' => $isImageOnly,
            'is_encrypted' => $isEncrypted,
            'ocr_available' => $ocrAvailable,
            'used_ocr' => $usedOcr,
            'parse_notice' => $parseNotice,
        ];
    }

    public function extractTextFromPath(string $path, string $ext): string
    {
        if (! file_exists($path)) {
            return '';
        }

        return match (strtolower($ext)) {
            'docx' => $this->extractFromDocx($path),
            'pdf' => $this->pdfTextExtractor->extract($path),
            'rtf' => $this->extractFromRtf((string) file_get_contents($path)),
            default => (string) file_get_contents($path),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function extractFieldsFromText(string $text): array
    {
        $clean = str_replace(
            ["\r\n", "\r", "\f", "\u{FB00}", "\u{FB01}", "\u{FB02}", "\u{FB03}", "\u{FB04}"],
            ["\n", "\n", "\n", 'ff', 'fi', 'fl', 'ffi', 'ffl'],
            mb_scrub($text)
        );
        $clean = preg_replace('/[\x{00AD}\x{200B}-\x{200F}\x{FEFF}]/u', '', $clean);
        $lines = array_values(array_filter(array_map(
            fn (string $line): string => trim(preg_replace('/[\h\x00-\x09\x0B\x0E-\x1F]+/u', ' ', $line)),
            explode("\n", $clean),
        ), fn (string $line): bool => $line !== ''));
        $flat = implode("\n", $lines);

        $email = $this->extractEmail($flat);
        $phone = $this->extractPhone($flat);
        $fullName = $this->extractName($lines, $email);
        $currentCtc = $this->extractCtc($flat, '\b(?:(?:current|present|last\h+drawn|existing)\h+(?:annual\h+)?(?:c\.?t\.?c\.?|salary|package|compensation)|c\.?t\.?c\.?\h+(?:drawn|current)|annual\h+(?:c\.?t\.?c\.?|salary|package)|cctc)\b|(?:^|[|;])\h*c\.?t\.?c\.?\b');
        $expectedCtc = $this->extractCtc($flat, '\b(?:(?:expected|desired)\h+(?:annual\h+)?(?:c\.?t\.?c\.?|salary|package|compensation)|salary\h+expectation|e\.?c\.?t\.?c\.?)\b');
        $totalExperience = $this->extractExperience($flat);
        $noticeDays = $this->extractNoticePeriod($flat);
        $location = $this->extractLocation($flat, $lines);
        $preferredLocation = $this->extractPreferredLocation($flat);
        $skills = $this->extractSkills($lines, $flat);
        $experiences = $this->extractExperiences($lines);
        $academics = $this->extractAcademics($lines);
        [$currentEmployer, $currentDesignation] = $this->extractEmployerAndDesignation($flat, $experiences);
        $qualifications = $this->extractQualifications($flat, $academics);
        $links = $this->extractSocialLinks($flat);
        $gender = $this->extractGender($flat);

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
        if ($currentEmployer) {
            $detected[] = 'Company';
        }
        if ($currentDesignation) {
            $detected[] = 'Role';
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
        if ($qualifications) {
            $detected[] = 'Education';
        }
        if (! empty($skills)) {
            $detected[] = 'Skills';
        }

        return [
            'full_name' => $fullName,
            'mobile_number' => $phone,
            'email' => $email,
            'current_employer' => $currentEmployer,
            'current_designation' => $currentDesignation,
            'qualifications' => $qualifications,
            'current_ctc' => $currentCtc,
            'expected_ctc' => $expectedCtc,
            'total_experience' => $totalExperience,
            'notice_period_days' => $noticeDays,
            'current_location' => $location,
            'preferred_location' => $preferredLocation,
            'skills_csv' => implode(', ', $skills),
            'experiences' => $experiences,
            'academics' => $academics,
            'linkedin_url' => $links['linkedin_url'],
            'naukri_url' => $links['naukri_url'],
            'portfolio_url' => $links['portfolio_url'],
            'gender' => $gender,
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

    private function extractFromRtf(string $rtf): string
    {
        $text = preg_replace('/\\\\par[d]?/', "\n", $rtf) ?? $rtf;
        $text = preg_replace('/\\\\[a-z]+\d* ?/i', ' ', $text) ?? $text;
        $text = str_replace(['{', '}'], '', $text);

        return trim($text);
    }

    private function extractEmail(string $text): ?string
    {
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $matches);
        foreach ($matches[0] as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return strtolower($email);
            }
        }

        return null;
    }

    private function extractPhone(string $text): ?string
    {
        $pattern = '/(?<![\d+])(?:\+?91[\h()\-]*|0)?([6-9](?:[\h()\-]*\d){9})(?![\h()\-]*\d)/';
        if (preg_match('/\b(?:mobile|mob\.?|phone|ph\.?|tel(?:ephone)?|contact|whatsapp|call|m)(?:\h+number|\h+no\.?)?\h*[:=\-]?\h*([^\r\n|;]+)/i', $text, $label)
            && preg_match($pattern, $label[1], $match)) {
            return preg_replace('/\D+/', '', $match[1]);
        }

        if (preg_match($pattern, $text, $match)) {
            return preg_replace('/\D+/', '', $match[1]);
        }

        return null;
    }

    /** @param  list<string>  $lines */
    private function extractName(array $lines, ?string $email): ?string
    {
        $namePattern = '[\p{L}][\p{L}\p{M}.\x{2019}\'-]*(?:\h+[\p{L}][\p{L}\p{M}.\x{2019}\'-]*){1,3}';
        $cities = array_map('strtolower', $this->allKnownCities());

        // Pass 1: Explicit candidate/applicant/full name labels (same line, table cell, or next line).
        $explicitLabel = '(?:candidate(?:\'s)?\h+name|applicant(?:\'s)?\h+name|full\h+name|name\h+of\h+(?:the\h+)?(?:candidate|applicant)|employee\h+name|subject\h+name)';
        $plainNameLabel = '(?<![A-Za-z])name';
        $disallowedLabelPrefix = '/\b(?:company|client|employer|organi[sz]ation|firm|verifier|verified|reviewer|checked|prepared|approved|reference|referee|manager|supervisor|father|mother|spouse|husband|wife|college|university|school|institute|project|bank|account|file|report|document|case|vendor|agency|branch|department|designation|position|role|job|course|degree|hr)\b/i';

        $scanLimit = min(count($lines), 80);
        for ($pass = 0; $pass < 2; $pass++) {
            $labelRegex = $pass === 0 ? $explicitLabel : $plainNameLabel;

            for ($i = 0; $i < $scanLimit; $i++) {
                $line = $lines[$i];
                if ($pass === 1 && preg_match($disallowedLabelPrefix, $line)) {
                    continue;
                }

                // Same-line label + value (separated by :, =, -, |, or whitespace after explicit BGV label)
                $sep = $pass === 0 ? '(?:\h*[:=\-|]\h*|\h+)' : '\h*[:=\-|]\h*';
                if (preg_match('/^(?:'.$labelRegex.')'.$sep.'('.$namePattern.')(?=\h*(?:[|;,]|$))/iu', $line, $match)) {
                    $candidate = trim($match[1]);
                    if (! $this->isDisqualifiedName($candidate, $cities)) {
                        return $this->formatName($candidate);
                    }
                }

                // Label on its own line (or ending with :/-) with value on the next line (common in BGV tables)
                if (preg_match('/^(?:'.$labelRegex.')\h*[:=\-]?\h*$/iu', $line) && isset($lines[$i + 1])) {
                    $nextCandidate = trim(preg_split('/[|–—]/u', $lines[$i + 1], 2)[0]);
                    if (preg_match('/^'.$namePattern.'$/u', $nextCandidate) && ! $this->isDisqualifiedName($nextCandidate, $cities)) {
                        return $this->formatName($nextCandidate);
                    }
                }
            }
        }

        // Detect BGV / verification reports so we never guess a report title or verifier as candidate name.
        $topChunk = implode("\n", array_slice($lines, 0, 20));
        $isBgvReport = preg_match('/\b(?:background\h+verification|bgv\h+report|verification\h+report|employment\h+verification|screening\h+report)\b/i', $topChunk) === 1;

        $emailLocal = $email ? strtolower((string) strstr($email, '@', true)) : '';
        $emailCompact = preg_replace('/[^a-z]/', '', $emailLocal);
        $emailTokens = array_values(array_filter(
            preg_split('/[^a-z]+/', $emailLocal) ?: [],
            fn (string $t): bool => strlen($t) >= 3
        ));

        $contextExclusion = '/\b(?:verified\h+by|prepared\h+by|checked\h+by|reviewed\h+by|approved\h+by|verifier|referee|reference|reporting\h+manager|supervisor|hr\h+contact|company\h+name|client\h+name|employer\h+name|father(?:\'s)?\h+name|mother(?:\'s)?\h+name)\b/i';

        $headerName = null;
        $tokenMatchName = null;

        foreach (array_slice($lines, 0, 40) as $index => $line) {
            if ($index > 0 && preg_match($contextExclusion, $lines[$index - 1])) {
                continue;
            }
            if (preg_match($contextExclusion, $line)) {
                continue;
            }

            $candidate = trim(preg_split('/[|–—]/u', $line, 2)[0]);
            if (! preg_match('/^'.$namePattern.'$/u', $candidate)
                || $this->isDisqualifiedName($candidate, $cities)) {
                continue;
            }

            $asciiLower = strtolower(Str::ascii($candidate));
            $normalized = preg_replace('/[^a-z]/', '', $asciiLower);
            if ($emailCompact !== '' && strlen($normalized) >= 5 && str_contains($emailCompact, $normalized)) {
                return $this->formatName($candidate);
            }

            // Match multi-word names in any order against concatenated emails (e.g. "Akshat Singh" <-> "singhakshat875@gmail.com").
            $nameWords = array_values(array_filter(preg_split('/[^a-z]+/', $asciiLower) ?: [], fn (string $w): bool => strlen($w) >= 3));
            if ($emailCompact !== '' && count($nameWords) >= 2) {
                $matchedWordCount = count(array_filter($nameWords, fn (string $w): bool => str_contains($emailCompact, $w)));
                if ($matchedWordCount === count($nameWords)) {
                    return $this->formatName($candidate);
                }
            }

            if ($isBgvReport) {
                continue;
            }

            // Partial email token match (e.g., "rohan.dev92@gmail.com" matching "Rohan Sharma")
            if ($tokenMatchName === null && $emailTokens !== []) {
                foreach ($nameWords as $word) {
                    if (in_array($word, $emailTokens, true) || ($emailCompact !== '' && strlen($word) >= 4 && str_contains($emailCompact, $word))) {
                        $tokenMatchName = $this->formatName($candidate);
                        break;
                    }
                }
            }

            if ($index < 8) {
                $headerName ??= $this->formatName($candidate);
            }
        }

        return $tokenMatchName ?? $headerName;
    }

    /** @param  list<string>  $cities */
    private function isDisqualifiedName(string $candidate, array $cities): bool
    {
        if (mb_strlen($candidate) > 60 || preg_match('/\h+[A-Za-z]$/', $candidate)) {
            return true;
        }

        if (in_array(strtolower($candidate), $cities, true)) {
            return true;
        }

        $disallowed = '/\b(?:resume|curriculum|vitae|profile|summary|contact|address|objective|experience|education|skills|work\h+history|employment|professional|developer|engineer|analyst|manager|consultant|consulting|designer|executive|specialist|recruiter|sales|accountant|architect|intern|fresher|director|officer|coordinator|supervisor|portfolio|personal\h+details|certifications?|certificate|achievements?|projects?|languages|interests?|hobbies|references?|referee|declaration|competencies|about\h+me|key\h+skills|technical\h+skills|customer\h+success|account\h+management|immediate\h+joiner|notice\h+period|background|verification|verified|verifier|reviewer|approver|report|bgv|screening|confidential|document|letter|offer|joining|appraisal|payslip|salary|statement|assessment|evaluation|audit|dossier|status|details|information|record|result|discrepancy|insufficiency|pvt|private|limited|ltd|llp|inc|corp|corporation|company|enterprises|industries|solutions|technologies|services|systems|electronics|outsourcing|group|global|international|infotech|ventures|holdings|orbitouch|orbitverify|india|linux|windows|macos|ubuntu|android|ios|microsoft|adobe|canva|chrome|overleaf|latex|github|linkedin|naukri|indeed|office|excel|word|powerpoint|python|java|javascript|typescript|react|angular|laravel|php|docker|kubernetes|sql|mysql|html|css|aws|azure|tally|sap|autocad|figma|photoshop)\b/iu';

        return preg_match($disallowed, $candidate) === 1;
    }

    private function formatName(string $name): string
    {
        return $name === mb_strtoupper($name) || $name === mb_strtolower($name)
            ? mb_convert_case($name, MB_CASE_TITLE)
            : $name;
    }

    private function extractCtc(string $text, string $labelPattern): ?int
    {
        $amount = '(?:\d{1,3}(?:,\d{2,3})+|\d+)(?:\.\d+)?';
        $unit = '(?:lpa|lakhs?(?:\(s\))?|lacs?(?:\(s\))?|l\/a|l|k)(?![A-Za-z])';
        $period = '(?:(?:per\h*|\/\h*)month\b|p\.?m\.?\b|monthly\b|(?:per\h*|\/\h*)(?:annum|year)\b|p\.?a\.?\b|annual(?:ly)?\b)';
        $regex = '/(?:'.$labelPattern.')\h*[:=\-]?\h*(?:\n\h*)?(?:rs\.?|inr|₹)?\h*('.$amount.')\h*\/?-?\h*('.$unit.')?\h*('.$period.')?/imu';
        if (! preg_match($regex, $text, $match)) {
            return null;
        }

        $value = (float) str_replace(',', '', $match[1]);
        $unit = strtolower($match[2] ?? '');
        $period = strtolower($match[3] ?? '');
        $monthly = preg_match('/month|p\.?m/i', $period) === 1;

        if ($unit === 'k') {
            $value *= 1000 * ($monthly || ($period === '' && $value <= 300) ? 12 : 1);
        } elseif ($unit !== '' || ($period === '' && $value > 0 && $value < 100)) {
            $value *= 100000;
        } elseif ($monthly) {
            $value *= 12;
        }

        return $value > 0 && $value <= PHP_INT_MAX / 2 ? (int) round($value) : null;
    }

    private function extractExperience(string $text): ?float
    {
        $duration = '(?:(\d{1,2}(?:\.\d+)?)\h*\+?\h*(?:years?(?:\(s\))?|yrs?(?:\(s\))?)\.?(?![A-Za-z])(?:\h*(?:and\h+|&\h+)?(\d{1,2})\h*(?:months?(?:\(s\))?|mos?)\.?(?![A-Za-z]))?|(\d{1,3})\h*(?:months?(?:\(s\))?|mos?)\.?(?![A-Za-z]))';
        $label = 'total\h+(?:work\h+|relevant\h+)?(?:experience|exp\.?)|(?:^|[|;])\h*(?:(?:work|professional|overall)\h+)?(?:experience|exp\.?)';
        if (preg_match('/(?:'.$label.')\h*[:=\-]?\h*\n?\h*'.$duration.'/im', $text, $match)
            || preg_match('/(?<![\d.])'.$duration.'\h*(?:of\h+)?(?:(?:work|professional|total)\h+)?(?:experience|exp)\b/i', $text, $match)) {
            $years = (float) ($match[1] ?? 0) + (int) ($match[3] ?? $match[2] ?? 0) / 12;

            return $years <= 60 ? round($years, 1) : null;
        }

        if (preg_match('/(?:'.$label.')\h*[:=\-]?\h*fresher\b/im', $text)) {
            return 0.0;
        }

        return null;
    }

    private function extractNoticePeriod(string $text): ?int
    {
        $label = '(?:notice\h+period|availability(?:\h+to\h+join)?)\h*[:=\-]?\h*\n?\h*';
        if (preg_match('/'.$label.'(?:immediate(?:ly)?(?:\h+joiner)?\b|no\h+notice\b|0\h*days?\b)/i', $text)) {
            return 0;
        }
        if (preg_match('/'.$label.'(\d{1,3})\h*(days?|weeks?|months?)\b/i', $text, $match)) {
            $multiplier = match (strtolower($match[2][0])) {
                'm' => 30,
                'w' => 7,
                default => 1,
            };
            $days = (int) $match[1] * $multiplier;

            return $days <= 365 ? $days : null;
        }
        if (preg_match('/(?:^|[|;\n])\h*immediate\h+joiner\b/im', $text)) {
            return 0;
        }

        return null;
    }

    /** @param  list<string>  $lines */
    private function extractLocation(string $text, array $lines): ?string
    {
        if (preg_match('/(?:^|[|;])\h*(?:(?:current\h+)?(?:location|city|address)|based\h+in|residing\h+in|hometown)\h*[:=\-]\h*\n?\h*([\p{L}][\p{L}\p{M}\h,.\/\'-]{1,79})(?=$|[|;])/imu', $text, $match)) {
            $loc = trim($match[1], " \t\n\r\0\x0B,-/");

            return $loc !== '' ? $loc : null;
        }

        if (self::$compiledCityRegex === null) {
            $cities = $this->allKnownCities();
            usort($cities, fn (string $left, string $right): int => strlen($right) <=> strlen($left));
            $escaped = array_map(fn (string $c): string => preg_quote($c, '/'), $cities);
            self::$compiledCityRegex = '/(?:^|[|;,])\h*('.implode('|', $escaped).')\h*(?:[|;,]|$)/i';
        }

        foreach (array_slice($lines, 0, 12) as $line) {
            if (preg_match('/^(?:work|professional|education|experience|projects?|references?\b)/i', $line)) {
                break;
            }
            if (preg_match(self::$compiledCityRegex, $line, $cityMatch)) {
                return $cityMatch[1];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function extractSkills(array $lines, string $text): array
    {
        foreach ($lines as $index => $line) {
            if (! preg_match('/^(?:(?:technical|key|core|professional|computer|top)\h+)?skills(?:\h+(?:and|&)\h+tools)?\h*(?:[:–—-]\h*(.*)|$)|^core\h+competencies\h*(?:[:–—-]\h*(.*)|$)/iu', $line, $heading)) {
                continue;
            }

            $skillLines = [($heading[2] ?? $heading[1] ?? '')];
            foreach (array_slice($lines, $index + 1, 8) as $next) {
                if (preg_match('/^(?:professional\h+summary|(?:work\h+)?experience|employment|education|projects?|certifications?|languages(?:\h+known)?\h*$|achievements?|references?|interests?|personal\h+details)\b/i', $next)) {
                    break;
                }
                // Strip inline category prefixes such as "Languages: PHP, Python" or "Frameworks: Laravel, React".
                $cleanedLine = preg_replace('/^[A-Za-z][A-Za-z0-9 &\/-]{1,28}:\h*/', '', $next) ?? $next;
                $skillLines[] = $cleanedLine;
            }

            $skills = [];
            foreach (preg_split('/[,;|\n•·▪]+/u', implode("\n", $skillLines)) as $skill) {
                $skill = trim(preg_replace('/^\h*[-–—*]\h*/u', '', $skill));
                if ($skill !== '' && mb_strlen($skill) <= 45 && str_word_count($skill) <= 6 && ! preg_match('/[:@]|\.$/', $skill)) {
                    $skills[mb_strtolower($skill)] ??= $skill;
                }
            }

            if ($skills !== []) {
                return array_slice(array_values($skills), 0, 24);
            }
        }

        if (self::$compiledSkillsRegex === null) {
            $sortedSkills = self::KNOWN_SKILLS;
            usort($sortedSkills, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $escaped = array_map(fn (string $s): string => preg_quote($s, '/'), $sortedSkills);
            self::$compiledSkillsRegex = '/(?<![A-Za-z0-9])('.implode('|', $escaped).')(?![A-Za-z0-9])/i';
        }

        $matched = [];
        if (preg_match_all(self::$compiledSkillsRegex, $text, $allMatches)) {
            $canonicalMap = [];
            foreach (self::KNOWN_SKILLS as $skill) {
                $canonicalMap[strtolower($skill)] = $skill;
            }
            foreach ($allMatches[1] as $rawSkill) {
                $key = strtolower($rawSkill);
                $matched[$key] ??= ($canonicalMap[$key] ?? $rawSkill);
                if (count($matched) >= 12) {
                    break;
                }
            }
        }

        return array_values($matched);
    }

    /** @return list<string> */
    private function allKnownCities(): array
    {
        $configured = config('india_locations', []);
        $cities = self::KNOWN_CITIES;
        if (is_array($configured)) {
            foreach ($configured as $entry) {
                if (is_string($entry) && $entry !== '') {
                    $cityPart = trim(explode(',', $entry, 2)[0]);
                    if ($cityPart !== '' && mb_strlen($cityPart) >= 3) {
                        $cities[] = $cityPart;
                    }
                }
            }
        }

        return array_values(array_unique($cities));
    }

    /**
     * Extract structured work history entries (company, title, from YYYY-MM, until YYYY-MM or '').
     *
     * @param  list<string>  $lines
     * @return list<array{company: string, title: string, from: string, until: string}>
     */
    private function extractExperiences(array $lines): array
    {
        $monthMap = [
            'jan' => '01', 'january' => '01', 'feb' => '02', 'february' => '02',
            'mar' => '03', 'march' => '03', 'apr' => '04', 'april' => '04',
            'may' => '05', 'jun' => '06', 'june' => '06', 'jul' => '07', 'july' => '07',
            'aug' => '08', 'august' => '08', 'sep' => '09', 'sept' => '09', 'september' => '09',
            'oct' => '10', 'october' => '10', 'nov' => '11', 'november' => '11',
            'dec' => '12', 'december' => '12',
        ];

        $dateToken = '(?:(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\.?[\h,\-\/]+\d{4}|(?:0?[1-9]|1[0-2])[\/\-]\d{4}|(?:19|20)\d{2})';
        $endToken = '(?:'.$dateToken.'|Present|Current|Till\h+Date|Now|Ongoing)';
        $rangeRegex = '/('.$dateToken.')\h*(?:-|–|—|to)\h*('.$endToken.')/i';

        $toYearMonth = function (string $raw) use ($monthMap): string {
            $raw = trim($raw);
            if (preg_match('/^(?:present|current|till\h+date|now|ongoing)$/i', $raw)) {
                return '';
            }
            if (preg_match('/^([A-Za-z]+)\.?[\h,\-\/]+((?:19|20)\d{2})$/', $raw, $m)) {
                $mm = $monthMap[strtolower($m[1])] ?? '01';

                return $m[2].'-'.$mm;
            }
            if (preg_match('/^(0?[1-9]|1[0-2])[\/\-]((?:19|20)\d{2})$/', $raw, $m)) {
                return $m[2].'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
            }
            if (preg_match('/^((?:19|20)\d{2})$/', $raw, $m)) {
                return $m[1].'-01';
            }

            return '';
        };

        $sectionStart = 0;
        $sectionEnd = count($lines);
        foreach ($lines as $idx => $line) {
            if (preg_match('/^(?:work\h+experience|professional\h+experience|employment\h+history|experience|career\h+history)\h*:?$/i', $line)) {
                $sectionStart = $idx + 1;
                break;
            }
        }
        if ($sectionStart > 0) {
            for ($i = $sectionStart; $i < count($lines); $i++) {
                if (preg_match('/^(?:education|academic|qualifications?|certifications?|projects?|skills|technical\h+skills|personal\h+details|declaration|references?)\h*:?$/i', $lines[$i])) {
                    $sectionEnd = $i;
                    break;
                }
            }
        }

        $roleWords = '/\b(?:engineer|developer|manager|executive|analyst|consultant|specialist|coordinator|officer|lead|head|director|associate|assistant|architect|designer|intern|trainee|recruiter|accountant|supervisor|administrator|representative|technician|sales|hr|marketing|operations)\b/i';
        $companyWords = '/\b(?:pvt\.?|private|limited|ltd\.?|llp|inc\.?|corp\.?|solutions|technologies|services|systems|industries|electronics|enterprises|consultants|consulting|group|infotech|india|hospital|bank|labs|motors|logistics|finance|media|retail|pharma|strips)\b/i';

        $experiences = [];
        for ($i = $sectionStart; $i < $sectionEnd && count($experiences) < 5; $i++) {
            $line = $lines[$i];
            if (! preg_match($rangeRegex, $line, $m)) {
                continue;
            }

            $from = $toYearMonth($m[1]);
            $until = $toYearMonth($m[2]);
            if ($from === '') {
                continue;
            }

            $withoutRange = trim(preg_replace($rangeRegex, '', $line) ?? '', " \t\n\r\0\x0B|–—-(),");
            $company = '';
            $title = '';

            // Check same line first (e.g. "Assistant Executive - HR | Uttam Strips Limited (Mar 2025 - Present)")
            if ($withoutRange !== '' && mb_strlen($withoutRange) <= 120) {
                $parts = array_values(array_filter(array_map('trim', preg_split('/\h*(?:\||@|\bat\b|—|–)\h*/i', $withoutRange) ?: [])));
                if (count($parts) >= 2) {
                    if (preg_match($companyWords, $parts[0]) && ! preg_match($companyWords, $parts[1])) {
                        $company = $parts[0];
                        $title = $parts[1];
                    } else {
                        $title = $parts[0];
                        $company = $parts[1];
                    }
                } elseif (preg_match($companyWords, $withoutRange)) {
                    $company = $withoutRange;
                } elseif (preg_match($roleWords, $withoutRange)) {
                    $title = $withoutRange;
                }
            }

            // Look at the 1–2 lines right above the date range for missing Company / Title
            for ($back = 1; $back <= 2 && ($company === '' || $title === ''); $back++) {
                $prevIdx = $i - $back;
                if ($prevIdx < $sectionStart) {
                    break;
                }
                $prev = trim($lines[$prevIdx], " \t\n\r\0\x0B•·▪-");
                if ($prev === '' || mb_strlen($prev) > 100 || preg_match($rangeRegex, $prev)) {
                    break;
                }
                if (preg_match('/^(?:responsibilities|key\h+responsibilities|roles?\h+and\h+responsibilities|achievements?)\b/i', $prev)) {
                    continue;
                }

                $parts = array_values(array_filter(array_map('trim', preg_split('/\h*(?:\||@|\bat\b|—|–)\h*/i', $prev) ?: [])));
                if (count($parts) >= 2 && $company === '' && $title === '') {
                    if (preg_match($companyWords, $parts[0]) && ! preg_match($companyWords, $parts[1])) {
                        $company = $parts[0];
                        $title = $parts[1];
                    } else {
                        $title = $parts[0];
                        $company = $parts[1];
                    }
                } elseif ($company === '' && preg_match($companyWords, $prev)) {
                    $company = $prev;
                } elseif ($title === '' && preg_match($roleWords, $prev)) {
                    $title = $prev;
                } elseif ($company === '' && $title !== '') {
                    $company = $prev;
                } elseif ($title === '' && $company !== '') {
                    $title = $prev;
                }
            }

            if ($company !== '' || $title !== '') {
                $experiences[] = [
                    'company' => mb_substr($company, 0, 160),
                    'title' => mb_substr($title, 0, 140),
                    'from' => $from,
                    'until' => $until,
                ];
            }
        }

        return $experiences;
    }

    /**
     * Extract academic / education entries (education, college, passing_year).
     *
     * @param  list<string>  $lines
     * @return list<array{education: string, college: string, passing_year: string}>
     */
    private function extractAcademics(array $lines): array
    {
        $degreeRegex = '/\b(?:B\.?\h*Tech|B\.?\h*E\.?|M\.?\h*Tech|M\.?\h*E\.?|BCA|MCA|MBA|PGDM|BBA|B\.?\h*Com|M\.?\h*Com|B\.?\h*Sc|M\.?\h*Sc|B\.?\h*A\.?|M\.?\h*A\.?|LLB|CA|CS|ICWA|Ph\.?\h*D|Diploma|Bachelor\h+of\h+[A-Za-z &]+|Master\h+of\h+[A-Za-z &]+)\b/i';
        $academics = [];

        foreach ($lines as $idx => $line) {
            if (! preg_match($degreeRegex, $line, $degMatch) || mb_strlen($line) > 160) {
                continue;
            }
            $year = preg_match('/\b((?:19|20)\d{2})\b/', $line, $ym) ? $ym[1] : '';
            $education = trim($degMatch[0]);
            $college = trim(preg_replace([$degreeRegex, '/\b(?:19|20)\d{2}\b/'], '', $line) ?? '', " \t\n\r\0\x0B|–—-,()");

            if ($college === '' && isset($lines[$idx + 1]) && preg_match('/\b(?:university|college|institute|school|academy|board)\b/i', $lines[$idx + 1])) {
                $college = trim($lines[$idx + 1]);
                if ($year === '' && preg_match('/\b((?:19|20)\d{2})\b/', $college, $ym2)) {
                    $year = $ym2[1];
                }
            }

            $key = strtolower($education.'|'.$year);
            if (! isset($academics[$key])) {
                $academics[$key] = [
                    'education' => mb_substr($education, 0, 140),
                    'college' => mb_substr($college, 0, 180),
                    'passing_year' => $year,
                ];
            }
            if (count($academics) >= 3) {
                break;
            }
        }

        return array_values($academics);
    }

    /**
     * @param  list<array{company: string, title: string, from: string, until: string}>  $experiences
     * @return array{0: ?string, 1: ?string}
     */
    private function extractEmployerAndDesignation(string $text, array $experiences): array
    {
        $employer = null;
        if (preg_match('/(?:^|[|;])\h*(?:current\h+(?:company|employer|organi[sz]ation)|employer)\h*[:=\-]\h*([^\r\n|;]{2,120})/im', $text, $m)) {
            $employer = trim($m[1]);
        } elseif (! empty($experiences[0]['company'])) {
            $employer = $experiences[0]['company'];
        }

        $designation = null;
        if (preg_match('/(?:^|[|;])\h*(?:current\h+(?:designation|role|title|position)|designation|job\h+title)\h*[:=\-]\h*([^\r\n|;]{2,120})/im', $text, $m)) {
            $designation = trim($m[1]);
        } elseif (! empty($experiences[0]['title'])) {
            $designation = $experiences[0]['title'];
        }

        return [$employer ?: null, $designation ?: null];
    }

    /** @param  list<array{education: string, college: string, passing_year: string}>  $academics */
    private function extractQualifications(string $text, array $academics): ?string
    {
        if (preg_match('/(?:^|[|;])\h*(?:highest\h+)?qualifications?\h*[:=\-]\h*([^\r\n|;]{2,140})/im', $text, $m)) {
            return trim($m[1]);
        }
        if (! empty($academics[0]['education'])) {
            return trim($academics[0]['education'].($academics[0]['college'] ? ' — '.$academics[0]['college'] : ''));
        }

        return null;
    }

    private function extractPreferredLocation(string $text): ?string
    {
        if (preg_match('/(?:^|[|;])\h*(?:preferred\h+(?:location|city)|looking\h+for\h+jobs?\h+in)\h*[:=\-]\h*([\p{L}][\p{L}\p{M}\h,.\/\'-]{1,79})(?=$|[|;])/imu', $text, $m)) {
            return trim($m[1], " \t\n\r\0\x0B,-/");
        }

        return null;
    }

    /** @return array{linkedin_url: ?string, naukri_url: ?string, portfolio_url: ?string} */
    private function extractSocialLinks(string $text): array
    {
        $linkedin = preg_match('/(?:https?:\/\/)?(?:www\.)?linkedin\.com\/in\/[A-Za-z0-9\-_%]+/i', $text, $lm)
            ? (str_starts_with(strtolower($lm[0]), 'http') ? $lm[0] : 'https://'.$lm[0])
            : null;
        $naukri = preg_match('/(?:https?:\/\/)?(?:www\.)?naukri\.com\/[^\s|;,]+/i', $text, $nm)
            ? (str_starts_with(strtolower($nm[0]), 'http') ? $nm[0] : 'https://'.$nm[0])
            : null;
        $portfolio = preg_match('/(?:https?:\/\/)?(?:www\.)?(?:github\.com|behance\.net|dribbble\.com)\/[A-Za-z0-9\-_\/%]+/i', $text, $pm)
            ? (str_starts_with(strtolower($pm[0]), 'http') ? $pm[0] : 'https://'.$pm[0])
            : null;

        return [
            'linkedin_url' => $linkedin,
            'naukri_url' => $naukri,
            'portfolio_url' => $portfolio,
        ];
    }

    private function extractGender(string $text): ?string
    {
        if (preg_match('/(?:^|[|;])\h*gender\h*[:=\-]\h*(male|female|other)\b/im', $text, $m)) {
            return ucfirst(strtolower($m[1]));
        }

        return null;
    }
}
