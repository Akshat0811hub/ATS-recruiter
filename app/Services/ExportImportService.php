<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateSkill;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\ImportExportLog;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\ResumeVersion;
use App\Models\ScreeningRecord;
use App\Models\StatusHistory;
use App\Models\StorageRecord;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class ExportImportService
{
    public function __construct(
        private readonly CandidateDuplicateService $duplicateService,
        private readonly StorageManagementService $storageService,
        private readonly PdfTextExtractor $pdfTextExtractor
    ) {}

    /**
     * Prevent spreadsheet formula injection (=, +, -, @, tab, CR) on exported cell values.
     */
    public static function sanitizeCell(mixed $value): string
    {
        $str = trim((string) $value);
        if ($str === '') {
            return '';
        }

        if (preg_match('/^[=+\-@\t\r]/', $str)) {
            return "'".$str;
        }

        return $str;
    }

    /**
     * Normalize an imported cell by trimming whitespace and stripping a leading
     * spreadsheet-protection apostrophe before +, -, =, or @.
     */
    public static function cleanImportedCell(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        if (str_starts_with($str, "'") && strlen($str) > 1 && preg_match("/^'[=+\\-@]/", $str)) {
            $str = substr($str, 1);
        }

        return trim($str) !== '' ? trim($str) : null;
    }

    /**
     * Normalize an import header label into snake_case (e.g. "Candidate Name" -> "candidate_name").
     */
    public static function normalizeHeaderKey(string $header): string
    {
        $cleaned = strtolower(trim(ltrim($header, "\xEF\xBB\xBF\"' \t\r\n")));
        $cleaned = preg_replace('/\s+/', '_', $cleaned) ?? $cleaned;

        return trim($cleaned, '_');
    }

    /**
     * Extract normalized associative rows from CSV, TXT, XLSX, or PDF candidate record files.
     *
     * @return array{headers: list<string>, rows: list<array<string, mixed>>}
     */
    public function extractRowsFromImportFile(string $path, string $extension): array
    {
        $ext = strtolower($extension);

        return match ($ext) {
            'xlsx' => $this->extractRowsFromXlsx($path),
            'pdf' => $this->extractRowsFromPdf($path),
            default => $this->extractRowsFromDelimitedText($path),
        };
    }

    /**
     * @return array{headers: list<string>, rows: list<array<string, mixed>>}
     */
    private function extractRowsFromDelimitedText(string $path): array
    {
        $rows = [];
        $headers = [];

        if (($handle = fopen($path, 'r')) === false) {
            return ['headers' => [], 'rows' => []];
        }

        $firstLine = fgets($handle);
        rewind($handle);
        $delimiter = ',';
        if ($firstLine !== false) {
            $semiCount = substr_count($firstLine, ';');
            $tabCount = substr_count($firstLine, "\t");
            $commaCount = substr_count($firstLine, ',');
            if ($tabCount > $commaCount && $tabCount >= $semiCount) {
                $delimiter = "\t";
            } elseif ($semiCount > $commaCount) {
                $delimiter = ';';
            }
        }

        while (($data = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($headers === []) {
                $headers = array_values(array_map(fn ($h) => self::normalizeHeaderKey((string) $h), $data));

                continue;
            }
            if (count($data) === 1 && trim((string) $data[0]) === '') {
                continue;
            }
            if (count(array_filter($data, fn ($cell) => trim((string) $cell) !== '')) === 0) {
                continue;
            }
            $rowAssoc = [];
            foreach ($headers as $idx => $key) {
                if ($key !== '') {
                    $cellVal = $data[$idx] ?? null;
                    if (! array_key_exists($key, $rowAssoc) || (trim((string) ($rowAssoc[$key] ?? '')) === '' && trim((string) ($cellVal ?? '')) !== '')) {
                        $rowAssoc[$key] = $cellVal;
                    }
                }
            }
            $rows[] = $rowAssoc;
        }
        fclose($handle);

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Pure-PHP XLSX reader with support for shared strings and clickable cell hyperlinks (e.g. Resume links).
     *
     * @return array{headers: list<string>, rows: list<array<string, mixed>>}
     */
    private function extractRowsFromXlsx(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            return ['headers' => [], 'rows' => []];
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return ['headers' => [], 'rows' => []];
        }

        try {
            $sharedStrings = [];
            $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedXml !== false) {
                $sst = @simplexml_load_string($sharedXml);
                if ($sst !== false) {
                    foreach ($sst->si as $si) {
                        $text = '';
                        if (isset($si->t)) {
                            $text = (string) $si->t;
                        } elseif (isset($si->r)) {
                            foreach ($si->r as $run) {
                                $text .= (string) $run->t;
                            }
                        }
                        $sharedStrings[] = $text;
                    }
                }
            }

            // Read external hyperlink relationships for sheet1 so clickable "Resume" cells resolve to their URLs
            $relTargets = [];
            $relsXml = $zip->getFromName('xl/worksheets/_rels/sheet1.xml.rels');
            if ($relsXml !== false) {
                $rels = @simplexml_load_string($relsXml);
                if ($rels !== false) {
                    foreach ($rels->Relationship as $rel) {
                        $attrs = $rel->attributes();
                        $rId = (string) ($attrs['Id'] ?? '');
                        $target = (string) ($attrs['Target'] ?? '');
                        if ($rId !== '' && $target !== '') {
                            $relTargets[$rId] = $target;
                        }
                    }
                }
            }

            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml === false) {
                return ['headers' => [], 'rows' => []];
            }

            $sheet = @simplexml_load_string($sheetXml);
            if ($sheet === false || ! isset($sheet->sheetData)) {
                return ['headers' => [], 'rows' => []];
            }

            $cellHyperlinks = [];
            if (isset($sheet->hyperlinks)) {
                foreach ($sheet->hyperlinks->hyperlink as $hl) {
                    $attrs = $hl->attributes();
                    $ref = strtoupper((string) ($attrs['ref'] ?? ''));
                    $rAttrs = $hl->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                    $rId = (string) ($rAttrs['id'] ?? '');
                    if ($ref !== '' && $rId !== '' && isset($relTargets[$rId])) {
                        $cellHyperlinks[$ref] = $relTargets[$rId];
                    }
                }
            }

            $matrix = [];
            foreach ($sheet->sheetData->row as $rowNode) {
                $rowCells = [];
                foreach ($rowNode->c as $cell) {
                    $ref = strtoupper((string) ($cell['r'] ?? ''));
                    $colLetters = preg_replace('/\d+/', '', $ref) ?? '';
                    $colIdx = $this->xlsxColumnToIndex($colLetters);
                    $type = (string) ($cell['t'] ?? '');

                    if ($type === 's') {
                        $value = $sharedStrings[(int) $cell->v] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $value = (string) ($cell->is->t ?? '');
                    } else {
                        $value = (string) ($cell->v ?? '');
                    }

                    // Prefer actual hyperlink URL when a cell links out to an http(s) resume file
                    if ($ref !== '' && isset($cellHyperlinks[$ref]) && preg_match('/^https?:\/\//i', $cellHyperlinks[$ref])) {
                        $value = $cellHyperlinks[$ref];
                    }

                    $rowCells[$colIdx] = trim($value);
                }

                if ($rowCells !== []) {
                    $maxCol = max(array_keys($rowCells));
                    $dense = [];
                    for ($i = 0; $i <= $maxCol; $i++) {
                        $dense[] = $rowCells[$i] ?? '';
                    }
                    if (count(array_filter($dense, fn (string $v): bool => $v !== '')) > 0) {
                        $matrix[] = $dense;
                    }
                }
            }

            if ($matrix === []) {
                return ['headers' => [], 'rows' => []];
            }

            $headers = array_values(array_map(fn (string $h): string => self::normalizeHeaderKey($h), array_shift($matrix)));
            $rows = [];
            foreach ($matrix as $data) {
                $assoc = [];
                foreach ($headers as $idx => $key) {
                    if ($key !== '') {
                        $cellVal = $data[$idx] ?? null;
                        if (! array_key_exists($key, $assoc) || (trim((string) ($assoc[$key] ?? '')) === '' && trim((string) ($cellVal ?? '')) !== '')) {
                            $assoc[$key] = $cellVal;
                        }
                    }
                }
                $rows[] = $assoc;
            }

            return ['headers' => $headers, 'rows' => $rows];
        } finally {
            $zip->close();
        }
    }

    private function xlsxColumnToIndex(string $letters): int
    {
        $index = 0;
        $letters = strtoupper($letters);
        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }

        return max(0, $index - 1);
    }

    /**
     * Extract candidate records from a PDF sheet (CSV-printed PDF, IntelloHire PDF export, or tabular record PDF).
     * Also captures embedded PDF hyperlink annotations (/URI (https://...)) for clickable resume links.
     *
     * @return array{headers: list<string>, rows: list<array<string, mixed>>}
     */
    private function extractRowsFromPdf(string $path): array
    {
        $rawPdf = file_exists($path) ? (string) file_get_contents($path) : '';
        $text = $this->pdfTextExtractor->extract($path);
        $annotationUrls = $this->extractPdfAnnotationUrls($rawPdf);

        $normalized = str_replace(["\r\n", "\r"], "\n", mb_scrub($text));
        $lines = array_values(array_filter(
            array_map(fn (string $l): string => trim($l), explode("\n", $normalized)),
            fn (string $l): bool => $l !== ''
        ));

        if ($lines === []) {
            return ['headers' => [], 'rows' => []];
        }

        // Strategy 1: CSV-formatted text inside the PDF (e.g. "Resume","Profile","Candidate Name","Phone",...)
        $csvResult = $this->tryParseCsvFromLines($lines);
        if ($csvResult !== null && ! empty($csvResult['rows'])) {
            return $csvResult;
        }

        // Strategy 2: Tabular / record-sheet PDF (extract each candidate anchored by phone + email + URL)
        return $this->parseTabularCandidatePdf($lines, $annotationUrls);
    }

    /**
     * Extract clickable /URI (https://...) links from PDF link annotations.
     *
     * @return list<string>
     */
    private function extractPdfAnnotationUrls(string $rawPdf): array
    {
        if ($rawPdf === '') {
            return [];
        }

        $urls = [];
        if (preg_match_all('/\/URI\s*\(((?:\\\\.|[^\\\\)])+)\)/', $rawPdf, $matches)) {
            foreach ($matches[1] as $rawUri) {
                $uri = stripcslashes(trim($rawUri));
                if (preg_match('/^https?:\/\/\S+/i', $uri)) {
                    $urls[] = $uri;
                }
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * Reconstruct logical CSV lines from PDF text (handles long URLs wrapped across multiple PDF lines).
     *
     * @param  list<string>  $lines
     * @return array{headers: list<string>, rows: list<array<string, mixed>>}|null
     */
    private function tryParseCsvFromLines(array $lines): ?array
    {
        $headerLineIdx = null;
        foreach (array_slice($lines, 0, 12) as $idx => $line) {
            if (substr_count($line, ',') >= 3 && preg_match('/\b(?:candidate\s+name|full\s+name|name)\b/i', $line) && preg_match('/\b(?:phone|mobile)\b/i', $line)) {
                $headerLineIdx = $idx;
                break;
            }
        }

        if ($headerLineIdx === null) {
            return null;
        }

        // Reassemble lines where quotes or long URLs were split across line breaks by PDF page width
        $logicalLines = [];
        $buffer = '';
        for ($i = $headerLineIdx; $i < count($lines); $i++) {
            $piece = $lines[$i];
            if ($buffer === '') {
                $buffer = $piece;
            } else {
                // Join without space if previous line ended mid-URL/token, otherwise keep single space
                $joiner = preg_match('/[\/=\-_?&.%A-Za-z0-9]$/', $buffer) && preg_match('/^[\/=\-_?&.%A-Za-z0-9"]+/', $piece) && str_contains($buffer, 'http')
                    ? ''
                    : ' ';
                $buffer .= $joiner.$piece;
            }

            // Line is balanced when double-quotes are even and it has enough columns
            if (substr_count($buffer, '"') % 2 === 0 && substr_count($buffer, ',') >= 2) {
                $logicalLines[] = $buffer;
                $buffer = '';
            }
        }
        if ($buffer !== '' && substr_count($buffer, ',') >= 2) {
            $logicalLines[] = $buffer;
        }

        if (count($logicalLines) < 2) {
            return null;
        }

        $headerCells = str_getcsv($logicalLines[0], ',', '"', '');
        $headers = array_values(array_map(fn ($h) => self::normalizeHeaderKey((string) $h), $headerCells));

        $rows = [];
        for ($i = 1; $i < count($logicalLines); $i++) {
            $cells = str_getcsv($logicalLines[$i], ',', '"', '');
            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            $assoc = [];
            foreach ($headers as $colIdx => $key) {
                if ($key !== '') {
                    $assoc[$key] = $cells[$colIdx] ?? null;
                }
            }
            $rows[] = $assoc;
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Parse non-CSV tabular PDF candidate sheets (e.g. IntelloHire / Excel-exported PDFs).
     *
     * @param  list<string>  $lines
     * @param  list<string>  $annotationUrls
     * @return array{headers: list<string>, rows: list<array<string, mixed>>}
     */
    private function parseTabularCandidatePdf(array $lines, array $annotationUrls): array
    {
        $fullText = implode("\n", $lines);
        $resumeUrlsInText = [];
        if (preg_match_all('/https?:\/\/[^\s,"\']+/i', $fullText, $urlMatches)) {
            $resumeUrlsInText = array_values(array_unique($urlMatches[0]));
        }
        $allResumeUrls = $resumeUrlsInText !== [] ? $resumeUrlsInText : $annotationUrls;

        // Group lines into candidate chunks whenever a 10-digit Indian phone number or email appears
        $records = [];
        $current = [];
        $currentHasPhone = false;
        foreach ($lines as $line) {
            // Skip pure table header lines
            if (preg_match('/^(?:resume|s\.?no\.?|#)\b/i', $line) && preg_match('/\b(?:candidate\s+name|full\s+name|phone|mobile|email)\b/i', $line)) {
                continue;
            }

            $lineHasPhone = preg_match('/(?<![\d+])(?:\+?91[\h\-]*)?([6-9]\d{9})(?!\d)/', $line) === 1;
            $lineStartsUrl = preg_match('/^https?:\/\//i', $line) === 1;

            if (($lineStartsUrl && $current !== [] && $currentHasPhone) || ($lineHasPhone && $currentHasPhone)) {
                $records[] = implode(' | ', $current);
                $current = [$line];
                $currentHasPhone = $lineHasPhone;
            } else {
                $current[] = $line;
                if ($lineHasPhone) {
                    $currentHasPhone = true;
                }
            }
        }
        if ($current !== [] && $currentHasPhone) {
            $records[] = implode(' | ', $current);
        }

        $knownCities = [
            'Delhi', 'New Delhi', 'Noida', 'Greater Noida', 'Gurgaon', 'Gurugram', 'Faridabad', 'Ghaziabad',
            'Mumbai', 'Navi Mumbai', 'Thane', 'Pune', 'Bengaluru', 'Bangalore', 'Hyderabad', 'Chennai',
            'Kolkata', 'Ahmedabad', 'Surat', 'Vadodara', 'Jaipur', 'Chandigarh', 'Mohali', 'Panchkula',
            'Lucknow', 'Kanpur', 'Indore', 'Bhopal', 'Nagpur', 'Nashik', 'Coimbatore', 'Kochi',
            'Patna', 'Ranchi', 'Bhubaneswar', 'Dehradun', 'Hisar', 'Rohtak', 'Panipat', 'Sonipat', 'Bhiwadi', 'Rewari',
        ];
        $cityPattern = '/\b('.implode('|', array_map(fn (string $c): string => preg_quote($c, '/'), $knownCities)).')\b/i';

        $rows = [];
        foreach ($records as $idx => $chunk) {
            $phone = null;
            if (preg_match('/(?<![\d+])(?:\+?91[\h\-]*)?([6-9]\d{9})(?!\d)/', $chunk, $pm)) {
                $phone = $pm[1];
            }
            if ($phone === null) {
                continue;
            }

            $email = null;
            if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $chunk, $em)) {
                $email = strtolower($em[0]);
            }

            $resumeUrl = null;
            if (preg_match('/https?:\/\/[^\s|,"\']+/i', $chunk, $um)) {
                $resumeUrl = $um[0];
            } elseif (isset($allResumeUrls[$idx])) {
                $resumeUrl = $allResumeUrls[$idx];
            }

            $expRaw = null;
            if (preg_match('/\b(\d{1,2}\s*y(?:rs?|ears?)?(?:\s*\d{1,2}\s*m(?:os?|onths?)?)?|\d{1,2}\s*m(?:os?|onths?))\b/i', $chunk, $xm)) {
                $expRaw = trim($xm[1]);
            }

            $currentCtc = null;
            $expectedCtc = null;
            if (preg_match_all('/(?<![\d.])(\d{1,2}\.\d{1,2})(?![\d.])/', $chunk, $ctcMatches) && count($ctcMatches[1]) >= 1) {
                $currentCtc = $ctcMatches[1][0];
                $expectedCtc = $ctcMatches[1][1] ?? null;
            }

            $notice = null;
            if ($expectedCtc !== null && preg_match('/'.preg_quote($expectedCtc, '/').'\s*[|,\s]+\s*(\d{1,3})\b/', $chunk, $nm)) {
                $notice = $nm[1];
            } elseif (preg_match('/\b(\d{1,3})\s*days?\b/i', $chunk, $nm)) {
                $notice = $nm[1];
            }

            $location = null;
            if (preg_match($cityPattern, $chunk, $lm)) {
                $location = $lm[1];
            }

            // Strip extracted tokens to cleanly pick Name, Profile, and Last Company
            $stripped = preg_replace([
                '/https?:\/\/[^\s|,"\']+/i',
                '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
                '/(?:\+?91[\h\-]*)?[6-9]\d{9}/',
            ], ' | ', $chunk) ?? $chunk;

            $segments = array_values(array_filter(
                array_map(fn (string $s): string => trim($s, " \t\n\r\0\x0B|,-"), preg_split('/\s*\|\s*/', $stripped) ?: []),
                fn (string $s): bool => $s !== '' && ! preg_match('/^(?:resume|download|view)$/i', $s)
            ));

            $name = null;
            $profile = null;
            $company = null;
            foreach ($segments as $seg) {
                if ($location !== null && strcasecmp($seg, $location) === 0) {
                    continue;
                }
                if ($expRaw !== null && strcasecmp($seg, $expRaw) === 0) {
                    continue;
                }
                if (is_numeric($seg)) {
                    continue;
                }

                // Prefer uppercase/title-case 1–4 word alphabetic segment as Candidate Name
                if ($name === null && preg_match('/^[A-Za-z]+(?:\s+[A-Za-z]+){0,3}$/', $seg) && ! preg_match('/\b(?:executive|manager|engineer|developer|analyst|associate|intern|lead|specialist|consultant|recruiter|officer|pvt|ltd|limited|group|technologies|solutions|enterprise|services)\b/i', $seg)) {
                    $name = $seg === strtoupper($seg) ? mb_convert_case($seg, MB_CASE_TITLE) : $seg;
                } elseif ($profile === null && preg_match('/\b(?:executive|manager|engineer|developer|analyst|associate|intern|lead|specialist|consultant|recruiter|officer|coordinator|sales|hr|marketing|operations|affiliate)\b/i', $seg)) {
                    $profile = $seg;
                } elseif ($company === null) {
                    $company = $seg;
                }
            }

            // Fallback name from email local part if PDF columns were tightly concatenated
            if ($name === null && $email !== null) {
                $local = preg_replace('/\d+/', ' ', (string) strstr($email, '@', true)) ?? '';
                $local = trim(preg_replace('/[^A-Za-z]+/', ' ', $local) ?? '');
                if ($local !== '') {
                    $name = mb_convert_case($local, MB_CASE_TITLE);
                }
            }

            if ($name !== null) {
                $rows[] = [
                    'resume' => $resumeUrl,
                    'profile' => $profile,
                    'candidate_name' => $name,
                    'phone' => $phone,
                    'email' => $email,
                    'total_experience' => $expRaw,
                    'current_ctc' => $currentCtc,
                    'expected_ctc' => $expectedCtc,
                    'notice_period' => $notice,
                    'current_location' => $location,
                    'last_company' => $company,
                ];
            }
        }

        $headers = $rows !== []
            ? ['resume', 'profile', 'candidate_name', 'phone', 'email', 'total_experience', 'current_ctc', 'expected_ctc', 'notice_period', 'current_location', 'last_company']
            : [];

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Generate a formula-safe CSV stream from headers and rows, logging the export in import_export_logs.
     */
    public function generateSafeCsv(string $entityType, string $filename, array $headers, iterable $rows): string
    {
        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, array_map([self::class, 'sanitizeCell'], $headers));

        $rowCount = 0;
        foreach ($rows as $row) {
            fputcsv($handle, array_map([self::class, 'sanitizeCell'], (array) $row));
            $rowCount++;
        }

        rewind($handle);
        $csvContent = (string) stream_get_contents($handle);
        fclose($handle);

        ImportExportLog::create([
            'operation_type' => 'export',
            'entity_type' => $entityType,
            'user_id' => Auth::id(),
            'file_name' => $filename,
            'total_rows' => $rowCount,
            'processed_rows' => $rowCount,
            'status' => 'completed',
        ]);

        AuditService::log('data.exported', $entityType, null, null, [
            'file_name' => $filename,
            'rows_exported' => $rowCount,
        ]);

        return $csvContent;
    }

    /**
     * Parse human-friendly experience strings ("1y", "0y 3m", "2 yrs 6 mos", "5.5", "Fresher").
     * Returns float on valid value, null on empty, or false on invalid non-numeric text.
     */
    public static function parseExperienceValue(?string $raw): float|false|null
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $clean = trim($raw);
        if (is_numeric($clean)) {
            $val = (float) $clean;

            return $val >= 0 && $val <= 60 ? round($val, 1) : false;
        }

        if (preg_match('/^(?:fresher|nil|none|n\/a|-)$/i', $clean)) {
            return 0.0;
        }

        // "1y", "0y 3m", "2 yrs 6 months", "1.5 years"
        if (preg_match('/^(?:(\d{1,2}(?:\.\d+)?)\s*(?:y(?:rs?|ears?)?))?(?:\s*(?:and|&)?\s*(\d{1,2})\s*(?:m(?:os?|onths?)?))?$/i', $clean, $m)
            && (($m[1] ?? '') !== '' || ($m[2] ?? '') !== '')) {
            $years = (float) ($m[1] !== '' ? $m[1] : 0) + ((int) ($m[2] ?? 0) / 12);

            return $years >= 0 && $years <= 60 ? round($years, 1) : false;
        }

        return false;
    }

    /**
     * Parse CTC values in either full INR ("450000") or Lakhs ("2.64", "3.60 LPA", "Rs. 4.5 Lacs").
     * Values strictly between 0 and 100 (or tagged LPA/Lacs/Lakhs) are converted to annual INR.
     */
    public static function parseCtcValue(?string $raw): float|false|null
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $clean = trim($raw);
        if (preg_match('/^(?:nil|none|n\/a|-)$/i', $clean)) {
            return null;
        }

        $explicitLakhs = preg_match('/\b(?:lpa|lacs?|lakhs?|l\/a)\b/i', $clean) === 1;
        $stripped = preg_replace('/(?:₹|rs\.?|inr|lpa|lacs?|lakhs?|l\/a|per\s+annum|p\.?a\.?|\/year|\/yr|,|\s)/i', '', $clean) ?? '';

        if ($stripped === '' || ! is_numeric($stripped)) {
            return false;
        }

        $val = (float) $stripped;
        if ($val < 0) {
            return false;
        }

        if ($explicitLakhs || ($val > 0 && $val < 100)) {
            return round($val * 100000, 2);
        }

        return round($val, 2);
    }

    /**
     * Parse notice period strings ("10", "0", "30 days", "Immediate", "2 months", "2 weeks").
     */
    public static function parseNoticePeriodValue(?string $raw): int|false|null
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $clean = trim($raw);
        if (is_numeric($clean)) {
            $val = (int) round((float) $clean);

            return $val >= 0 && $val <= 365 ? $val : false;
        }

        if (preg_match('/^(?:immediate(?:ly)?(?:\s+joiner)?|now|0\s*days?|nil|none)$/i', $clean)) {
            return 0;
        }

        if (preg_match('/^(\d{1,3})\s*(days?|d|weeks?|w|months?|mos?|m)$/i', $clean, $m)) {
            $qty = (int) $m[1];
            $unit = strtolower($m[2][0]);
            $days = match ($unit) {
                'm' => $qty * 30,
                'w' => $qty * 7,
                default => $qty,
            };

            return $days >= 0 && $days <= 365 ? $days : false;
        }

        return false;
    }

    /**
     * Normalize a company name by stripping common legal entity suffixes (Pvt, Ltd, Private, Limited, LLP, Inc, etc.)
     * so "RMES India Pvt Ltd" reliably matches "RMES India Private Limited".
     */
    public static function normalizeCompanyCoreName(?string $companyName): string
    {
        $norm = JobDuplicateService::normalizeText($companyName);
        if ($norm === '') {
            return '';
        }

        $suffixes = ['private', 'pvt', 'limited', 'ltd', 'llp', 'llc', 'inc', 'incorporated', 'corp', 'corporation', 'company', 'co'];
        $tokens = array_values(array_filter(
            explode(' ', $norm),
            fn (string $t): bool => $t !== '' && ! in_array($t, $suffixes, true)
        ));

        return implode(' ', $tokens);
    }

    /**
     * Allowed target pipeline stages for bulk candidate imports.
     *
     * @return array<string, string>
     */
    public static function importStageOptions(): array
    {
        return [
            'submitted' => 'Screening (Client)',
            'screened' => 'Internal Screening',
            'sourced' => 'Candidate Leads',
            'interview_scheduled' => 'Round 1 (Interview)',
            'interview_in_progress' => 'Round 2 / Final Interview',
            'joined' => 'Joined',
        ];
    }

    /**
     * Process candidate import rows in memory-safe batches for shared hosting.
     * Supports single-job attachment OR multi-job auto-mapping by Job Designation under a selected Client,
     * places imported applications in the chosen pipeline stage (e.g. Screening (Client)),
     * matches recruiters by name, links remote Resume URLs without timing out on large sheets,
     * and records full rollback metadata for 1-click Undo.
     *
     * @param  array<string, mixed>  $options
     */
    public function importCandidatesFromRows(
        array $rows,
        string $fileName = 'candidates_import.csv',
        ?int $jobRequirementId = null,
        array $options = []
    ): ImportExportLog {
        $totalRows = count($rows);
        $processed = 0;
        $applicationsCreated = 0;
        $duplicates = 0;
        $failed = 0;
        $resumesLinked = 0;
        $errors = [];

        $targetJob = $jobRequirementId ? JobRequirement::with('client')->find($jobRequirementId) : null;
        $targetClientId = isset($options['client_id']) && (int) $options['client_id'] > 0
            ? (int) $options['client_id']
            : ($targetJob?->client_id);
        $newClientName = trim((string) ($options['new_client_name'] ?? ''));
        $targetClient = $targetClientId ? Client::find($targetClientId) : null;
        $autoCreateMissingJobs = (bool) ($options['auto_create_missing_jobs'] ?? false);
        $createdClientId = null;

        // If user typed a company name instead of choosing an existing client, match existing by normalized or legal-suffix-stripped core name first!
        if ($targetJob === null && $targetClient === null && $newClientName !== '') {
            $normNewClient = JobDuplicateService::normalizeText($newClientName);
            $coreNewClient = self::normalizeCompanyCoreName($newClientName);
            foreach (Client::query()->get() as $existingClient) {
                $existingNorm = JobDuplicateService::normalizeText($existingClient->company_name);
                $existingCore = self::normalizeCompanyCoreName($existingClient->company_name);
                if ($existingNorm === $normNewClient || ($coreNewClient !== '' && mb_strlen($coreNewClient) >= 3 && $existingCore === $coreNewClient)) {
                    $targetClient = $existingClient;
                    break;
                }
            }
        }

        $allowedStages = array_keys(self::importStageOptions());
        $requestedStage = trim((string) ($options['target_stage'] ?? 'sourced'));
        $targetStage = in_array($requestedStage, $allowedStages, true) ? $requestedStage : 'sourced';
        $targetStageLabel = self::importStageOptions()[$targetStage] ?? 'Candidate Leads';

        // Avoid shared-hosting HTTP timeout on huge sheets (>25 resume URLs): link URLs immediately instead of blocking on 490 downloads.
        $resumeUrlCount = 0;
        foreach ($rows as $r) {
            $u = self::cleanImportedCell($r['candidate_resume'] ?? $r['resume'] ?? $r['resume_url'] ?? $r['resume_link'] ?? $r['cv'] ?? $r['cv_url'] ?? $r['cv_link'] ?? null);
            if ($u !== null && preg_match('/^https?:\/\//i', $u)) {
                $resumeUrlCount++;
            }
        }
        $downloadRemoteResumes = array_key_exists('download_remote_resumes', $options)
            ? (bool) $options['download_remote_resumes']
            : ($resumeUrlCount <= 25);

        $actorId = Auth::id();

        // Preload users for fast recruiter name matching (exact full name or unique first name)
        $usersByFullName = [];
        $usersByFirstName = [];
        $firstNameCollisions = [];
        foreach (User::query()->where('is_active', true)->get(['id', 'name']) as $u) {
            $normFull = JobDuplicateService::normalizeText($u->name);
            if ($normFull !== '') {
                $usersByFullName[$normFull] = (int) $u->id;
                $first = explode(' ', $normFull)[0] ?? '';
                if ($first !== '') {
                    if (isset($usersByFirstName[$first]) && $usersByFirstName[$first] !== (int) $u->id) {
                        $firstNameCollisions[$first] = true;
                    } else {
                        $usersByFirstName[$first] = (int) $u->id;
                    }
                }
            }
        }

        // Preload client jobs for fast designation matching
        $clientJobsByNorm = [];
        $clientJobsByCompact = [];
        if ($targetJob === null && $targetClient !== null) {
            $existingClientJobs = JobRequirement::query()
                ->where('client_id', $targetClient->id)
                ->orderByRaw("CASE WHEN status IN ('successfully_closed', 'cancelled') THEN 1 ELSE 0 END ASC")
                ->orderByDesc('id')
                ->get();

            foreach ($existingClientJobs as $cj) {
                $normTitle = JobDuplicateService::normalizeText($cj->title);
                $compactTitle = preg_replace('/[^a-z0-9]+/', '', $normTitle) ?? '';
                if ($normTitle !== '' && ! isset($clientJobsByNorm[$normTitle])) {
                    $clientJobsByNorm[$normTitle] = $cj;
                }
                if ($compactTitle !== '' && ! isset($clientJobsByCompact[$compactTitle])) {
                    $clientJobsByCompact[$compactTitle] = $cj;
                }
            }
        }

        // Rollback trackers (exact IDs created by THIS import batch only!)
        $createdCandidateIds = [];
        $createdApplicationIds = [];
        $createdJobIds = [];
        $createdAssignmentIds = [];
        $createdResumeVersionIds = [];
        $createdStorageRecordIds = [];
        $createdStatusHistoryIds = [];
        $jobsSummary = [];
        $assignedJobRecruiters = [];

        DB::beginTransaction();
        try {
            // Auto-create brand-new Client inside the transaction if user typed a company name not yet in ATS
            if ($targetJob === null && $targetClient === null && $newClientName !== '') {
                $cleanCompanyName = preg_replace('/\s+/u', ' ', $newClientName) ?? $newClientName;
                $slugDomain = Str::slug($cleanCompanyName) ?: 'client';
                $targetClient = Client::create([
                    'company_name' => $cleanCompanyName,
                    'city' => 'India',
                    'country' => 'India',
                    'primary_hr_name' => 'HR Team',
                    'primary_hr_email' => "hr@{$slugDomain}.com",
                    'primary_hr_phone' => '0000000000',
                    'account_manager_id' => $actorId,
                    'placement_fee_percentage' => 8.33,
                    'currency' => 'INR',
                    'replacement_period_days' => 90,
                    'payment_terms_days' => 30,
                    'status' => 'active',
                    'created_by' => $actorId,
                ]);
                $createdClientId = (int) $targetClient->id;
                $autoCreateMissingJobs = true;
            }

            foreach ($rows as $index => $row) {
                $rowNumber = $index + 2; // Account for header row
                $fullName = self::cleanImportedCell($row['full_name'] ?? $row['candidate_name'] ?? $row['candidate'] ?? $row['name'] ?? null);
                $mobile = self::cleanImportedCell($row['mobile_number'] ?? $row['mobile'] ?? $row['phone'] ?? $row['phone_number'] ?? $row['contact'] ?? $row['contact_number'] ?? null);
                $email = self::cleanImportedCell($row['email'] ?? $row['email_address'] ?? $row['email_id'] ?? null);

                if ($fullName === null || $mobile === null) {
                    $failed++;
                    $errors[] = "Row {$rowNumber}: Missing required candidate name or phone number.";

                    continue;
                }

                if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $failed++;
                    $errors[] = "Row {$rowNumber}: Invalid email address ({$email}).";

                    continue;
                }

                // Resolve target Job Requirement for this row (single selected job OR Client + Job Designation column)
                $rowJob = $targetJob;
                $rawJobDesignation = self::cleanImportedCell($row['job_designation'] ?? $row['job_title'] ?? $row['opening'] ?? $row['position'] ?? null);
                $cleanJobDesignation = $rawJobDesignation !== null
                    ? (preg_replace('/\s+/u', ' ', trim($rawJobDesignation)) ?? trim($rawJobDesignation))
                    : null;

                if ($rowJob === null && $targetClient !== null && $cleanJobDesignation !== null) {
                    $normDesig = JobDuplicateService::normalizeText($cleanJobDesignation);
                    $compactDesig = preg_replace('/[^a-z0-9]+/', '', $normDesig) ?? '';

                    $rowJob = $clientJobsByNorm[$normDesig]
                        ?? ($compactDesig !== '' ? ($clientJobsByCompact[$compactDesig] ?? null) : null);

                    if ($rowJob === null && $autoCreateMissingJobs) {
                        $hiringTypeRaw = strtolower((string) (self::cleanImportedCell($row['hiring_type'] ?? null) ?? ''));
                        $employmentType = str_contains($hiringTypeRaw, 'contract') ? 'contract' : 'full_time';

                        $rowJob = JobRequirement::create([
                            'client_id' => $targetClient->id,
                            'title' => $cleanJobDesignation,
                            'location' => $targetClient->city ?: 'India',
                            'country' => $targetClient->country ?: 'India',
                            'work_mode' => 'onsite',
                            'employment_type' => $employmentType,
                            'openings_count' => 1,
                            'remaining_count' => 1,
                            'priority' => 'medium',
                            'status' => 'assigned',
                            'created_by' => $actorId,
                            'internal_instructions' => "Auto-created from bulk sheet import ({$fileName}).",
                        ]);

                        $createdJobIds[] = (int) $rowJob->id;
                        if ($normDesig !== '') {
                            $clientJobsByNorm[$normDesig] = $rowJob;
                        }
                        if ($compactDesig !== '') {
                            $clientJobsByCompact[$compactDesig] = $rowJob;
                        }
                    }

                    if ($rowJob === null) {
                        $failed++;
                        $errors[] = "Row {$rowNumber} ({$fullName}): No job opening matched '{$cleanJobDesignation}' under {$targetClient->company_name}.";

                        continue;
                    }
                }

                // Resolve recruiter attribution from Excel Recruiter column (fallback to importing actor)
                $rowRecruiterRaw = self::cleanImportedCell($row['recruiter'] ?? $row['recruiter_name'] ?? $row['sourced_by'] ?? $row['owner'] ?? null);
                $rowRecruiterId = $actorId;
                if ($rowRecruiterRaw !== null) {
                    $normRec = JobDuplicateService::normalizeText($rowRecruiterRaw);
                    $firstRec = explode(' ', $normRec)[0] ?? '';
                    if (isset($usersByFullName[$normRec])) {
                        $rowRecruiterId = $usersByFullName[$normRec];
                    } elseif ($firstRec !== '' && isset($usersByFirstName[$firstRec]) && ! isset($firstNameCollisions[$firstRec])) {
                        $rowRecruiterId = $usersByFirstName[$firstRec];
                    }
                }

                $totalExpRaw = self::cleanImportedCell($row['total_experience'] ?? $row['total_experience_(yrs)'] ?? $row['experience'] ?? $row['exp'] ?? null);
                $relevantExpRaw = self::cleanImportedCell($row['relevant_experience'] ?? $row['relevant_experience_(yrs)'] ?? null);
                $currentCtcRaw = self::cleanImportedCell($row['current_ctc'] ?? $row['current_salary'] ?? $row['current_ctc_(lpa)'] ?? $row['current_ctc_(lacs)'] ?? null);
                $expectedCtcRaw = self::cleanImportedCell($row['expected_ctc'] ?? $row['expected_salary'] ?? $row['offered_ctc'] ?? $row['expected_ctc_(lpa)'] ?? $row['expected_ctc_(lacs)'] ?? null);
                $noticeDaysRaw = self::cleanImportedCell($row['notice_period_days'] ?? $row['notice_period_(days)'] ?? $row['notice_period'] ?? $row['notice'] ?? null);

                $parsedTotalExp = self::parseExperienceValue($totalExpRaw);
                $parsedRelExp = self::parseExperienceValue($relevantExpRaw);
                $parsedCurrentCtc = self::parseCtcValue($currentCtcRaw);
                $parsedExpectedCtc = self::parseCtcValue($expectedCtcRaw);
                $parsedNoticeDays = self::parseNoticePeriodValue($noticeDaysRaw);

                $numericValid = true;
                foreach ([
                    'total_experience' => $parsedTotalExp,
                    'relevant_experience' => $parsedRelExp,
                    'current_ctc' => $parsedCurrentCtc,
                    'expected_ctc' => $parsedExpectedCtc,
                    'notice_period_days' => $parsedNoticeDays,
                ] as $fieldLabel => $parsedVal) {
                    if ($parsedVal === false) {
                        $failed++;
                        $errors[] = "Row {$rowNumber}: {$fieldLabel} has an invalid value.";
                        $numericValid = false;
                        break;
                    }
                }

                if (! $numericValid) {
                    continue;
                }

                $resumeUrl = self::cleanImportedCell($row['candidate_resume'] ?? $row['resume'] ?? $row['resume_url'] ?? $row['resume_link'] ?? $row['cv'] ?? $row['cv_url'] ?? $row['cv_link'] ?? null);

                $existingDuplicates = $this->duplicateService->findDuplicates($mobile, $email);
                $candidate = null;
                $candidateWasCreated = false;

                if ($existingDuplicates->isNotEmpty()) {
                    if ($rowJob === null) {
                        $duplicates++;
                        $errors[] = "Row {$rowNumber}: Duplicate skipped; a candidate with matching contact details already exists.";

                        continue;
                    }

                    // Reuse existing candidate so multi-job rows in the same sheet (or pre-existing ATS candidates) can still be attached to the target job!
                    $candidate = $existingDuplicates->first();
                    $alreadyAppliedToJob = CandidateApplication::withTrashed()
                        ->where('candidate_id', $candidate->id)
                        ->where('job_requirement_id', $rowJob->id)
                        ->exists();

                    if ($alreadyAppliedToJob) {
                        $duplicates++;
                        $errors[] = "Row {$rowNumber} ({$fullName}): Already added to {$rowJob->title} ({$rowJob->job_code}); skipped duplicate.";

                        continue;
                    }

                    // Preserve external resume link on existing candidate if they didn't have one yet
                    if ($resumeUrl !== null && preg_match('/^https?:\/\//i', $resumeUrl)) {
                        $existingCustom = is_array($candidate->custom_fields_data) ? $candidate->custom_fields_data : [];
                        if (empty($existingCustom['external_resume_url']) && ! $candidate->primaryResume) {
                            $existingCustom['external_resume_url'] = $resumeUrl;
                            Candidate::find($candidate->id)?->update(['custom_fields_data' => $existingCustom]);
                        }
                    }
                } else {
                    $consentInput = strtolower((string) (self::cleanImportedCell($row['consent_status'] ?? null) ?? 'pending'));
                    $consentStatus = in_array($consentInput, ['granted', 'pending', 'withdrawn'], true) ? $consentInput : 'pending';

                    $totalExperience = $parsedTotalExp !== null ? $parsedTotalExp : 0.0;
                    $relevantExperience = $parsedRelExp !== null ? $parsedRelExp : $totalExperience;

                    $employer = self::cleanImportedCell($row['current_employer'] ?? $row['last_company'] ?? $row['current_company'] ?? $row['company'] ?? $row['company_name'] ?? null);
                    $designation = self::cleanImportedCell($row['current_designation'] ?? $row['profile'] ?? $row['designation'] ?? $row['role'] ?? $cleanJobDesignation ?? $row['title'] ?? null);
                    $location = self::cleanImportedCell($row['current_location'] ?? $row['location'] ?? $row['city'] ?? $row['current_city'] ?? null);
                    $preferredLocation = self::cleanImportedCell($row['preferred_location'] ?? $row['looking_for_jobs_in'] ?? $row['preferred_city'] ?? null);

                    $remarkParts = [];
                    if ($baseRemark = self::cleanImportedCell($row['remarks'] ?? null)) {
                        $remarkParts[] = $baseRemark;
                    }
                    if ($sheetStatus = self::cleanImportedCell($row['candidate_status'] ?? null)) {
                        $remarkParts[] = "Sheet Status: {$sheetStatus}";
                    }
                    if ($sheetFeedback = self::cleanImportedCell($row['feedback'] ?? null)) {
                        $remarkParts[] = "Feedback: {$sheetFeedback}";
                    }
                    if ($rowRecruiterRaw !== null) {
                        $remarkParts[] = "Sheet Recruiter: {$rowRecruiterRaw}";
                    }

                    $customFieldsData = [];
                    if ($employer !== null || $designation !== null) {
                        $customFieldsData['experiences'] = [[
                            'company' => $employer ?? '',
                            'title' => $designation ?? '',
                            'location' => $location ?? '',
                            'from' => '',
                            'until' => '',
                        ]];
                    }
                    if ($resumeUrl !== null && preg_match('/^https?:\/\//i', $resumeUrl)) {
                        $customFieldsData['external_resume_url'] = $resumeUrl;
                    }

                    $candidate = Candidate::create([
                        'full_name' => $fullName,
                        'mobile_number' => $mobile,
                        'alternate_number' => self::cleanImportedCell($row['alternate_number'] ?? null),
                        'email' => $email,
                        'current_location' => $location,
                        'preferred_location' => $preferredLocation,
                        'country' => self::cleanImportedCell($row['country'] ?? null) ?? 'India',
                        'current_employer' => $employer,
                        'current_designation' => $designation,
                        'total_experience' => $totalExperience,
                        'relevant_experience' => $relevantExperience,
                        'qualifications' => self::cleanImportedCell($row['qualifications'] ?? $row['education'] ?? null),
                        'industry' => self::cleanImportedCell($row['industry'] ?? null),
                        'current_ctc' => $parsedCurrentCtc,
                        'expected_ctc' => $parsedExpectedCtc,
                        'currency' => self::cleanImportedCell($row['currency'] ?? null) ?? 'INR',
                        'notice_period_days' => $parsedNoticeDays,
                        'source' => self::cleanImportedCell($row['source'] ?? null) ?? 'Bulk Import',
                        'current_stage' => $rowJob !== null ? $targetStage : 'sourced',
                        'consent_status' => $consentStatus,
                        'consent_recorded_at' => $consentStatus === 'granted' ? now() : null,
                        'assigned_recruiter_id' => $rowRecruiterId,
                        'created_by' => $actorId,
                        'remarks' => $remarkParts !== [] ? implode(' | ', $remarkParts) : null,
                        'custom_fields_data' => $customFieldsData !== [] ? $customFieldsData : null,
                    ]);

                    $createdCandidateIds[] = (int) $candidate->id;
                    $candidateWasCreated = true;

                    if (! empty($row['skills'])) {
                        $skillsList = is_array($row['skills'])
                            ? $row['skills']
                            : array_filter(array_map('trim', explode(',', (string) $row['skills'])));

                        foreach (array_unique($skillsList) as $skillName) {
                            $cleanedSkill = self::cleanImportedCell($skillName);
                            if ($cleanedSkill !== null) {
                                CandidateSkill::firstOrCreate([
                                    'candidate_id' => $candidate->id,
                                    'skill_name' => $cleanedSkill,
                                ]);
                            }
                        }
                    }

                    if ($resumeUrl !== null && preg_match('/^https?:\/\//i', $resumeUrl)) {
                        if ($downloadRemoteResumes) {
                            $attachedMeta = $this->attachResumeFromUrl($candidate, $resumeUrl);
                            if ($attachedMeta !== null) {
                                $resumesLinked++;
                                $createdResumeVersionIds[] = $attachedMeta['resume_version_id'];
                                $createdStorageRecordIds[] = $attachedMeta['storage_record_id'];
                            } else {
                                $errors[] = "Row {$rowNumber} ({$fullName}): Candidate imported, but resume URL could not be downloaded automatically (link saved on profile).";
                            }
                        } else {
                            // External resume URL is saved on profile and opens directly from View Resume!
                            $resumesLinked++;
                        }
                    }
                }

                if ($rowJob !== null) {
                    $application = CandidateApplication::create([
                        'candidate_id' => $candidate->id,
                        'job_requirement_id' => $rowJob->id,
                        'client_id' => $rowJob->client_id,
                        'recruiter_id' => $rowRecruiterId,
                        'pipeline_stage' => $targetStage,
                        'is_active' => true,
                        'stage_updated_at' => now(),
                    ]);

                    $createdApplicationIds[] = (int) $application->id;
                    $applicationsCreated++;

                    // Every candidate imported into a job via bulk sheet is automatically marked Shared with Client (manual candidates remain untouched!)
                    ClientSubmission::firstOrCreate(
                        ['candidate_application_id' => $application->id],
                        [
                            'job_requirement_id' => $rowJob->id,
                            'client_id' => $rowJob->client_id,
                            'candidate_id' => $candidate->id,
                            'recruiter_id' => $rowRecruiterId,
                            'resume_version_id' => $candidate->primaryResume?->id,
                            'snapshot_candidate_name' => $candidate->full_name,
                            'snapshot_designation' => $candidate->current_designation,
                            'snapshot_employer' => $candidate->current_employer,
                            'snapshot_relevant_experience' => (float) ($candidate->relevant_experience ?? 0),
                            'snapshot_total_experience' => (float) ($candidate->total_experience ?? 0),
                            'snapshot_current_ctc' => $candidate->current_ctc,
                            'snapshot_expected_ctc' => $candidate->expected_ctc,
                            'snapshot_currency' => $candidate->currency ?: 'INR',
                            'snapshot_notice_period_days' => (int) ($candidate->notice_period_days ?? 30),
                            'snapshot_location' => $candidate->current_location,
                            'screening_summary' => "Auto-shared from bulk candidate import ({$fileName}).",
                            'client_decision' => 'pending_review',
                            'submitted_at' => now(),
                        ]
                    );

                    if ($targetStage !== 'sourced') {
                        $history = StatusHistory::create([
                            'trackable_type' => CandidateApplication::class,
                            'trackable_id' => $application->id,
                            'from_status' => 'sourced',
                            'to_status' => $targetStage,
                            'changed_by' => $actorId,
                            'reason' => "Bulk imported directly into {$targetStageLabel} ({$fileName})",
                        ]);
                        $createdStatusHistoryIds[] = (int) $history->id;
                    }

                    // Ensure matched recruiter is assigned to auto-created jobs so they can see their cards
                    if (in_array((int) $rowJob->id, $createdJobIds, true) && $rowRecruiterId) {
                        $assignKey = $rowJob->id.'_'.$rowRecruiterId;
                        if (! isset($assignedJobRecruiters[$assignKey])) {
                            $assignedJobRecruiters[$assignKey] = true;
                            $assignment = JobAssignment::firstOrCreate(
                                [
                                    'job_requirement_id' => $rowJob->id,
                                    'recruiter_id' => $rowRecruiterId,
                                ],
                                [
                                    'assigned_by' => $actorId,
                                    'status' => 'active',
                                    'is_primary' => false,
                                    'submission_target' => 5,
                                    'priority' => 'medium',
                                ]
                            );
                            if ($assignment->wasRecentlyCreated) {
                                $createdAssignmentIds[] = (int) $assignment->id;
                            }
                        }
                    }

                    if (! isset($jobsSummary[$rowJob->id])) {
                        $jobsSummary[$rowJob->id] = [
                            'job_id' => (int) $rowJob->id,
                            'job_code' => $rowJob->job_code,
                            'title' => $rowJob->title,
                            'count' => 0,
                            'was_created' => in_array((int) $rowJob->id, $createdJobIds, true),
                        ];
                    }
                    $jobsSummary[$rowJob->id]['count']++;
                }

                if ($candidateWasCreated || $rowJob !== null) {
                    $processed++;
                }
            }

            $rollbackMetadata = [
                'client_id' => $targetClient?->id,
                'client_name' => $targetClient?->company_name,
                'created_client_id' => $createdClientId,
                'target_stage' => $targetStage,
                'target_stage_label' => $targetStageLabel,
                'created_candidate_ids' => array_values(array_unique($createdCandidateIds)),
                'created_application_ids' => array_values(array_unique($createdApplicationIds)),
                'created_job_ids' => array_values(array_unique($createdJobIds)),
                'created_assignment_ids' => array_values(array_unique($createdAssignmentIds)),
                'created_resume_version_ids' => array_values(array_unique($createdResumeVersionIds)),
                'created_storage_record_ids' => array_values(array_unique($createdStorageRecordIds)),
                'created_status_history_ids' => array_values(array_unique($createdStatusHistoryIds)),
                'jobs_summary' => array_values($jobsSummary),
            ];

            $log = ImportExportLog::create([
                'operation_type' => 'import',
                'entity_type' => 'candidates',
                'user_id' => $actorId,
                'file_name' => $fileName,
                'total_rows' => $totalRows,
                'processed_rows' => $processed,
                'duplicate_rows' => $duplicates,
                'failed_rows' => $failed,
                'error_details' => array_slice($errors, 0, 100),
                'rollback_metadata' => $rollbackMetadata,
                'status' => ($failed > 0 || $duplicates > 0) ? 'completed_with_warnings' : 'completed',
            ]);

            $log->setAttribute('resumes_linked', $resumesLinked);
            $log->setAttribute('applications_created', $applicationsCreated);
            $log->setAttribute('jobs_created', count($createdJobIds));
            $log->setAttribute('jobs_matched', count($jobsSummary));
            $log->setAttribute('client_created', $createdClientId !== null);
            $log->setAttribute('client_name', $targetClient?->company_name);

            AuditService::log('candidates.imported', $log, $log->id, null, [
                'file_name' => $fileName,
                'client_name' => $targetClient?->company_name,
                'target_stage' => $targetStage,
                'total_rows' => $totalRows,
                'processed_rows' => $processed,
                'applications_created' => $applicationsCreated,
                'jobs_created' => count($createdJobIds),
                'resumes_linked' => $resumesLinked,
                'duplicate_rows' => $duplicates,
                'failed_rows' => $failed,
            ]);

            ActivityLog::create([
                'user_id' => $actorId,
                'subject_type' => ImportExportLog::class,
                'subject_id' => $log->id,
                'event' => 'bulk_import_created',
                'title' => "Bulk Import: {$fileName}",
                'description' => ($targetClient ? "{$targetClient->company_name} · " : '')
                    ."{$processed} rows processed, {$applicationsCreated} placed in {$targetStageLabel}"
                    .(count($createdJobIds) > 0 ? ', '.count($createdJobIds).' job(s) created' : ''),
                'properties' => [
                    'import_log_id' => $log->id,
                    'file_name' => $fileName,
                    'client_name' => $targetClient?->company_name,
                    'target_stage' => $targetStage,
                    'processed_rows' => $processed,
                    'applications_created' => $applicationsCreated,
                ],
                'created_at' => now(),
            ]);

            DB::commit();

            return $log;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Cleanly undo a previous candidate bulk import batch using its exact rollback_metadata IDs.
     * Never deletes pre-existing candidates, jobs, or clients that still have non-batch records.
     *
     * @return array{already_reverted: bool, applications_removed: int, candidates_removed: int, jobs_removed: int, clients_removed: int}
     */
    public function undoCandidateImport(ImportExportLog $log): array
    {
        return DB::transaction(function () use ($log): array {
            $locked = ImportExportLog::lockForUpdate()->findOrFail($log->id);

            if ($locked->reverted_at !== null || $locked->status === 'reverted') {
                return [
                    'already_reverted' => true,
                    'applications_removed' => 0,
                    'candidates_removed' => 0,
                    'jobs_removed' => 0,
                    'clients_removed' => 0,
                ];
            }

            $meta = is_array($locked->rollback_metadata) ? $locked->rollback_metadata : [];
            $historyIds = array_map('intval', (array) ($meta['created_status_history_ids'] ?? []));
            $appIds = array_map('intval', (array) ($meta['created_application_ids'] ?? []));
            $candIds = array_map('intval', (array) ($meta['created_candidate_ids'] ?? []));
            $jobIds = array_map('intval', (array) ($meta['created_job_ids'] ?? []));
            $assignIds = array_map('intval', (array) ($meta['created_assignment_ids'] ?? []));
            $resumeIds = array_map('intval', (array) ($meta['created_resume_version_ids'] ?? []));
            $storageIds = array_map('intval', (array) ($meta['created_storage_record_ids'] ?? []));
            $createdClientId = isset($meta['created_client_id']) ? (int) $meta['created_client_id'] : 0;

            if ($historyIds !== []) {
                StatusHistory::whereIn('id', $historyIds)->delete();
            }

            $appsRemoved = 0;
            if ($appIds !== []) {
                StatusHistory::where('trackable_type', CandidateApplication::class)
                    ->whereIn('trackable_id', $appIds)
                    ->delete();
                ScreeningRecord::whereIn('candidate_application_id', $appIds)->delete();
                ClientSubmission::whereIn('candidate_application_id', $appIds)->delete();
                $appsRemoved = CandidateApplication::withTrashed()->whereIn('id', $appIds)->forceDelete();
            }

            if ($resumeIds !== []) {
                ResumeVersion::whereIn('id', $resumeIds)->delete();
            }
            if ($storageIds !== []) {
                $storageRecords = StorageRecord::withTrashed()->whereIn('id', $storageIds)->get();
                StorageRecord::withTrashed()->whereIn('id', $storageIds)->forceDelete();
                foreach ($storageRecords as $sr) {
                    $filePath = (string) ($sr->file_path ?? '');
                    if ($filePath === '') {
                        continue;
                    }
                    $stillReferenced = StorageRecord::withTrashed()
                        ->where('disk', $sr->disk)
                        ->where('file_path', $filePath)
                        ->exists();
                    if (! $stillReferenced) {
                        try {
                            Storage::disk($sr->disk ?: 'local')->delete($filePath);
                        } catch (\Throwable) {
                            // Ignore storage cleanup error on already-deleted files
                        }
                    }
                }
            }

            $candidatesRemoved = 0;
            if ($candIds !== []) {
                // Only delete candidates created in this batch that have no remaining applications outside this batch
                $protectedCandidateIds = CandidateApplication::withTrashed()
                    ->whereIn('candidate_id', $candIds)
                    ->pluck('candidate_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                $deletableCandidateIds = array_values(array_diff($candIds, $protectedCandidateIds));
                if ($deletableCandidateIds !== []) {
                    CandidateSkill::whereIn('candidate_id', $deletableCandidateIds)->delete();
                    $candidatesRemoved = Candidate::withTrashed()->whereIn('id', $deletableCandidateIds)->forceDelete();
                }
            }

            if ($assignIds !== []) {
                JobAssignment::whereIn('id', $assignIds)->delete();
            }

            $jobsRemoved = 0;
            if ($jobIds !== []) {
                // Only delete auto-created jobs that have no remaining applications
                $protectedJobIds = CandidateApplication::withTrashed()
                    ->whereIn('job_requirement_id', $jobIds)
                    ->pluck('job_requirement_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                $deletableJobIds = array_values(array_diff($jobIds, $protectedJobIds));
                if ($deletableJobIds !== []) {
                    JobAssignment::whereIn('job_requirement_id', $deletableJobIds)->delete();
                    $jobsRemoved = JobRequirement::withTrashed()->whereIn('id', $deletableJobIds)->forceDelete();
                }
            }

            $clientsRemoved = 0;
            if ($createdClientId > 0) {
                $hasRemainingJobs = JobRequirement::withTrashed()->where('client_id', $createdClientId)->exists();
                $hasRemainingApps = CandidateApplication::withTrashed()->where('client_id', $createdClientId)->exists();
                if (! $hasRemainingJobs && ! $hasRemainingApps) {
                    $clientsRemoved = Client::withTrashed()->whereKey($createdClientId)->forceDelete();
                }
            }

            $locked->update([
                'status' => 'reverted',
                'reverted_at' => now(),
                'reverted_by' => Auth::id(),
            ]);

            AuditService::log('candidates.import_reverted', $locked, $locked->id, null, [
                'file_name' => $locked->file_name,
                'applications_removed' => $appsRemoved,
                'candidates_removed' => $candidatesRemoved,
                'jobs_removed' => $jobsRemoved,
                'clients_removed' => $clientsRemoved,
            ]);

            ActivityLog::create([
                'user_id' => Auth::id(),
                'subject_type' => ImportExportLog::class,
                'subject_id' => $locked->id,
                'event' => 'bulk_import_reverted',
                'title' => "Import Deleted / Undone: {$locked->file_name}",
                'description' => "Removed {$appsRemoved} application(s), {$candidatesRemoved} candidate(s), {$jobsRemoved} job(s)"
                    .($clientsRemoved > 0 ? ", {$clientsRemoved} company" : '').'. Permanent record kept in history.',
                'properties' => [
                    'import_log_id' => $locked->id,
                    'file_name' => $locked->file_name,
                    'applications_removed' => $appsRemoved,
                    'candidates_removed' => $candidatesRemoved,
                    'jobs_removed' => $jobsRemoved,
                    'clients_removed' => $clientsRemoved,
                ],
                'created_at' => now(),
            ]);

            return [
                'already_reverted' => false,
                'applications_removed' => $appsRemoved,
                'candidates_removed' => $candidatesRemoved,
                'jobs_removed' => $jobsRemoved,
                'clients_removed' => $clientsRemoved,
            ];
        });
    }

    /**
     * Count active candidates that have an external_resume_url saved from bulk import
     * but have not yet been downloaded into the local/overflow Private File Storage Vault.
     */
    public function countPendingExternalResumes(?int $importLogId = null): int
    {
        return $this->pendingExternalResumesQuery($importLogId)->count();
    }

    /**
     * Download a small chunk (default 8) of pending external_resume_url resumes into the
     * Private File Storage Vault (StorageRecord + ResumeVersion) so they appear in Storage
     * Management with SHA-256 deduplication and never time out on shared hosting.
     *
     * @return array{synced: int, failed: int, remaining: int, recent_files: list<string>}
     */
    public function syncPendingExternalResumes(int $batchSize = 8, ?int $importLogId = null): array
    {
        $limit = max(1, min(20, $batchSize));
        $candidates = $this->pendingExternalResumesQuery($importLogId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $synced = 0;
        $failed = 0;
        $recentFiles = [];
        $newResumeIds = [];
        $newStorageIds = [];

        foreach ($candidates as $candidate) {
            $custom = is_array($candidate->custom_fields_data) ? $candidate->custom_fields_data : [];
            $url = trim((string) ($custom['external_resume_url'] ?? ''));

            if ($url === '' || ! preg_match('/^https?:\/\//i', $url)) {
                $custom['external_resume_sync_failed'] = true;
                $candidate->update(['custom_fields_data' => $custom]);
                $failed++;

                continue;
            }

            $attachedMeta = $this->attachResumeFromUrl($candidate, $url);
            if ($attachedMeta !== null) {
                $synced++;
                $newResumeIds[] = $attachedMeta['resume_version_id'];
                $newStorageIds[] = $attachedMeta['storage_record_id'];
                $recentFiles[] = $attachedMeta['filename'];
                unset($custom['external_resume_sync_failed']);
                $custom['external_resume_synced_at'] = now()->toDateTimeString();
                $candidate->update(['custom_fields_data' => $custom]);
            } else {
                $failed++;
                $custom['external_resume_sync_failed'] = true;
                $candidate->update(['custom_fields_data' => $custom]);
            }
        }

        // Track synced resume/storage IDs in the originating ImportExportLog so 1-click Undo removes them too
        if ($importLogId && ($newResumeIds !== [] || $newStorageIds !== [])) {
            DB::transaction(function () use ($importLogId, $newResumeIds, $newStorageIds): void {
                $log = ImportExportLog::lockForUpdate()->find($importLogId);
                if (! $log) {
                    return;
                }
                $meta = is_array($log->rollback_metadata) ? $log->rollback_metadata : [];
                $meta['created_resume_version_ids'] = array_values(array_unique(array_merge(
                    array_map('intval', (array) ($meta['created_resume_version_ids'] ?? [])),
                    $newResumeIds
                )));
                $meta['created_storage_record_ids'] = array_values(array_unique(array_merge(
                    array_map('intval', (array) ($meta['created_storage_record_ids'] ?? [])),
                    $newStorageIds
                )));
                $log->update(['rollback_metadata' => $meta]);
            });
        }

        return [
            'synced' => $synced,
            'failed' => $failed,
            'remaining' => $this->countPendingExternalResumes($importLogId),
            'recent_files' => $recentFiles,
        ];
    }

    private function pendingExternalResumesQuery(?int $importLogId = null)
    {
        $query = Candidate::query()
            ->whereNotNull('custom_fields_data')
            ->where('custom_fields_data', 'like', '%external_resume_url%')
            ->where('custom_fields_data', 'not like', '%"external_resume_sync_failed":true%')
            ->where('custom_fields_data', 'not like', '%"external_resume_sync_failed": true%')
            ->whereDoesntHave('resumeVersions');

        if ($importLogId) {
            $log = ImportExportLog::find($importLogId);
            $meta = is_array($log?->rollback_metadata) ? $log->rollback_metadata : [];
            $candIds = array_map('intval', (array) ($meta['created_candidate_ids'] ?? []));
            if ($candIds !== []) {
                $query->whereIn('id', $candIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        return $query;
    }

    /**
     * Safely download a remote resume file (SSRF-guarded) and attach it as the candidate's primary ResumeVersion.
     *
     * @return array{resume_version_id: int, storage_record_id: int, filename: string}|null
     */
    private function attachResumeFromUrl(Candidate $candidate, string $url): ?array
    {
        if (! $this->isSafeRemoteUrl($url)) {
            return null;
        }

        $tmpPath = null;

        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->withHeaders(['User-Agent' => 'OrbiTouch-ATS/1.0'])
                ->get($url);

            if (! $response->successful()) {
                return null;
            }

            $body = $response->body();
            $maxBytes = min(10 * 1024 * 1024, max(5 * 1024 * 1024, $this->storageService->getMaxFileUploadBytes()));
            if ($body === '' || strlen($body) > $maxBytes) {
                return null;
            }

            // Never save HTML login/404 pages as resumes
            $head = strtolower(ltrim(substr($body, 0, 512)));
            if (str_starts_with($head, '<!doctype html') || str_starts_with($head, '<html') || str_starts_with($head, '<?php')) {
                return null;
            }

            $pathPart = (string) parse_url($url, PHP_URL_PATH);
            $filename = rawurldecode(basename($pathPart));
            $contentDisposition = (string) $response->header('Content-Disposition');
            if ($contentDisposition !== '' && preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";\r\n]+)"?/i', $contentDisposition, $cdm)) {
                $filename = rawurldecode(trim($cdm[1], "\"' "));
            }

            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
            if ($ext === '' || ! in_array($ext, ['pdf', 'doc', 'docx', 'rtf', 'txt'], true)) {
                $ext = match (true) {
                    str_starts_with($body, '%PDF-') || $contentType === 'application/pdf' => 'pdf',
                    str_starts_with($body, "PK\x03\x04") || str_contains($contentType, 'wordprocessingml') => 'docx',
                    $contentType === 'application/msword' => 'doc',
                    str_contains($contentType, 'rtf') || str_starts_with($body, '{\\rtf') => 'rtf',
                    $contentType === 'text/plain' => 'txt',
                    default => '',
                };
            }

            if ($ext === '') {
                return null;
            }

            $baseName = trim((string) pathinfo($filename, PATHINFO_FILENAME));
            $isGenericBase = $baseName === '' || in_array(strtolower($baseName), ['cv', 'resume', 'file', 'download', 'document'], true);
            $titleSlug = trim(preg_replace('/[^A-Za-z0-9]+/', '_', Str::title(trim($candidate->full_name))) ?? '', '_');
            $fallbackBase = ($titleSlug !== '' ? $titleSlug : 'Candidate').'_Resume';
            $cleanBase = $isGenericBase
                ? $fallbackBase
                : (preg_replace('/[^A-Za-z0-9._\- ]+/', '_', $baseName) ?: $fallbackBase);
            $safeName = trim($cleanBase, '_ ').'.'.$ext;

            $tmpPath = tempnam(sys_get_temp_dir(), 'ats_imp_res_');
            if ($tmpPath === false) {
                return null;
            }
            file_put_contents($tmpPath, $body);

            $mime = match ($ext) {
                'pdf' => 'application/pdf',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'doc' => 'application/msword',
                'rtf' => 'application/rtf',
                default => 'text/plain',
            };

            $uploaded = new UploadedFile($tmpPath, $safeName, $mime, null, true);
            $storageRecord = $this->storageService->storePrivateFile($uploaded, 'resume', Candidate::class, $candidate->id);

            $resumeVersion = ResumeVersion::create([
                'candidate_id' => $candidate->id,
                'version_number' => 1,
                'storage_record_id' => $storageRecord->id,
                'original_filename' => $safeName,
                'mime_type' => $storageRecord->mime_type,
                'file_size_bytes' => $storageRecord->size_bytes,
                'sha256_checksum' => $storageRecord->sha256_checksum,
                'is_primary' => true,
                'uploaded_by' => Auth::id(),
                'notes' => 'Auto-linked from bulk import URL',
            ]);

            $candidate->update(['primary_resume_checksum' => $storageRecord->sha256_checksum]);

            return [
                'resume_version_id' => (int) $resumeVersion->id,
                'storage_record_id' => (int) $storageRecord->id,
                'filename' => $safeName,
            ];
        } catch (\Throwable) {
            return null;
        } finally {
            if ($tmpPath && file_exists($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * Guard against SSRF: only allow public http(s) URLs, never localhost / private / link-local IP ranges.
     */
    private function isSafeRemoteUrl(string $url): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        $ip = @gethostbyname($host);
        if ($ip !== $host && filter_var($ip, FILTER_VALIDATE_IP)) {
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return true;
    }
}
