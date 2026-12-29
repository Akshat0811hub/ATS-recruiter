<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Extracts candidate details from PDF, DOCX, DOC, RTF, and TXT resumes locally.
 * Handles multi-column layouts, varied font encodings, spaced headers, prose/table/block
 * experience entries, summed non-overlapping total experience, latest employer, and academics.
 */
class ResumeParserService
{
    /** @var array<int, string> */
    private const KNOWN_CITIES = [
        'New Delhi', 'Delhi', 'Noida', 'Greater Noida', 'Gurgaon', 'Gurugram', 'Faridabad', 'Ghaziabad',
        'Mumbai', 'Navi Mumbai', 'Thane', 'Pune', 'Pimpri', 'Chinchwad', 'Bengaluru', 'Bangalore',
        'Hyderabad', 'Secunderabad', 'Chennai', 'Kolkata', 'Howrah', 'Ahmedabad', 'Gandhinagar',
        'Jaipur', 'Chandigarh', 'Mohali', 'Panchkula', 'Zirakpur', 'Kharar', 'Indore', 'Lucknow',
        'Surat', 'Vadodara', 'Baroda', 'Nagpur', 'Nashik', 'Kochi', 'Cochin', 'Ernakulam', 'Coimbatore',
        'Bhopal', 'Ludhiana', 'Kanpur', 'Patna', 'Dehradun', 'Visakhapatnam', 'Vizag', 'Mysuru', 'Mysore',
        'Trivandrum', 'Thiruvananthapuram', 'Bhiwadi', 'Manesar', 'Rewari', 'Alwar', 'Neemrana',
        'Baddi', 'Vapi', 'Ankleshwar', 'Bharuch', 'Taloja', 'Panvel', 'Kalyan', 'Dombivli', 'Vasai',
        'Virar', 'Mira Road', 'Andheri', 'Belagavi', 'Belgaum', 'Hubli', 'Hubballi', 'Mangalore',
        'Mangaluru', 'Aurangabad', 'Chhatrapati Sambhajinagar', 'Solapur', 'Kolhapur', 'Satara',
        'Ranchi', 'Jamshedpur', 'Dhanbad', 'Raipur', 'Bilaspur', 'Bhubaneswar', 'Cuttack', 'Rourkela',
        'Guwahati', 'Siliguri', 'Durgapur', 'Asansol', 'Amritsar', 'Jalandhar', 'Patiala', 'Bathinda',
        'Agra', 'Varanasi', 'Prayagraj', 'Allahabad', 'Meerut', 'Aligarh', 'Bareilly', 'Moradabad',
        'Gorakhpur', 'Jhansi', 'Mathura', 'Rohtak', 'Panipat', 'Sonipat', 'Ambala', 'Karnal', 'Hisar',
        'Yamunanagar', 'Kurukshetra', 'Sirsa', 'Udaipur', 'Jodhpur', 'Kota', 'Ajmer', 'Bikaner', 'Sikar',
        'Rajkot', 'Bhavnagar', 'Jamnagar', 'Junagadh', 'Anand', 'Valsad', 'Navsari', 'Mehsana', 'Morbi',
        'Gwalior', 'Jabalpur', 'Ujjain', 'Pithampur', 'Dewas', 'Sagar', 'Madurai', 'Trichy',
        'Tiruchirappalli', 'Salem', 'Erode', 'Tiruppur', 'Vellore', 'Hosur', 'Thanjavur', 'Thoothukudi',
        'Vijayawada', 'Guntur', 'Warangal', 'Tirupati', 'Nellore', 'Kakinada', 'Rajahmundry', 'Kurnool',
        'Kozhikode', 'Calicut', 'Thrissur', 'Kollam', 'Kannur', 'Kottayam', 'Alappuzha', 'Palakkad',
        'Shimla', 'Solan', 'Haridwar', 'Roorkee', 'Haldwani', 'Rudrapur', 'Kashipur', 'Rishikesh',
        'Jammu', 'Srinagar', 'Panaji', 'Margao', 'Goa', 'Puducherry', 'Pondicherry', 'Akola',
        'Amravati', 'Jalgaon', 'Latur', 'Sangli', 'Ahmednagar', 'Jadcherla', 'Shahapur', 'Khopoli',
        'Dubai', 'Abu Dhabi', 'Sharjah', 'Doha', 'Riyadh', 'Singapore', 'London', 'Toronto',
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

    private static ?string $compiledLooseCityRegex = null;

    /** @var array<string, string>|null */
    private static ?array $canonicalCityMap = null;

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
            'doc' => $this->extractFromDoc($path),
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
        $lines = $this->excludeThirdPartyDetails($this->normalizeLines($text));
        $flat = implode("\n", $lines);

        $email = $this->extractEmail($flat);
        [$phone, $alternatePhone] = $this->extractPhones($lines);
        $fullName = $this->extractName($lines, $email, $phone);
        $currentCtc = $this->extractCtc($flat, '\b(?:(?:current|present|last\h+drawn|existing|gross|fixed|in-?hand|take[- ]?home)\h+(?:annual\h+|monthly\h+)?(?:c\.?t\.?c\.?|salary|package|compensation|remuneration|pay)|(?:c\.?t\.?c\.?|salary)\h+(?:drawn|current)|annual\h+(?:c\.?t\.?c\.?|salary|package)|cctc)\b|(?:^|[|;])\h*c\.?t\.?c\.?\b');
        $expectedCtc = $this->extractCtc($flat, '\b(?:(?:expected|desired)\h+(?:annual\h+)?(?:c\.?t\.?c\.?|salary|package|compensation)|salary\h+expectation|e\.?c\.?t\.?c\.?)\b');
        $noticeDays = $this->extractNoticePeriod($flat);
        $skills = $this->extractSkills($lines, $flat);
        $experiences = $this->extractExperiences($lines);
        $latestExperience = $experiences[0] ?? null;

        // Calculate Total Experience by summing non-overlapping work intervals across all previous companies;
        // fall back to explicit summary experience text when no dated job intervals exist.
        $summedExperience = $this->calculateTotalExperienceFromIntervals($experiences);
        $explicitExperience = $this->extractExperience($flat);
        $totalExperience = $summedExperience ?? $explicitExperience;
        $relevantExperience = $this->extractExperience($flat, relevant: true);

        $academics = $this->extractAcademics($lines);
        [$currentEmployer, $currentDesignation] = $this->extractEmployerAndDesignation($flat, $experiences);
        $location = $this->extractLocation($flat, $lines, $fullName);
        $preferredLocation = $this->extractPreferredLocation($flat);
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
        if ($alternatePhone) {
            $detected[] = 'Alternate Phone';
        }
        if ($email) {
            $detected[] = 'Email';
        }
        if ($location) {
            $detected[] = 'Current City';
        }
        if ($totalExperience !== null) {
            $detected[] = 'Total Experience';
        }
        if ($relevantExperience !== null) {
            $detected[] = 'Relevant Experience';
        }
        if ($preferredLocation) {
            $detected[] = 'Preferred Location';
        }
        if ($experiences !== []) {
            $detected[] = 'Employment History';
        }
        if ($currentEmployer) {
            $detected[] = 'Latest Company';
        }
        if ($currentDesignation) {
            $detected[] = 'Title';
        }
        if ($qualifications || ! empty($academics)) {
            $detected[] = 'Academic Details';
        }
        if ($currentCtc !== null) {
            $detected[] = 'Current CTC';
        }
        if ($expectedCtc !== null) {
            $detected[] = 'Expected CTC';
        }
        if ($noticeDays !== null) {
            $detected[] = 'Notice Period';
        }
        if (! empty($skills)) {
            $detected[] = 'Skills';
        }

        foreach (['linkedin_url' => 'LinkedIn', 'naukri_url' => 'Naukri', 'portfolio_url' => 'Portfolio'] as $key => $label) {
            if ($links[$key] !== null) {
                $detected[] = $label;
            }
        }

        return [
            'full_name' => $fullName,
            'mobile_number' => $phone,
            'alternate_number' => $alternatePhone,
            'email' => $email,
            'current_employer' => $currentEmployer,
            'current_designation' => $currentDesignation,
            'qualifications' => $qualifications,
            'current_ctc' => $currentCtc,
            'expected_ctc' => $expectedCtc,
            'total_experience' => $totalExperience,
            'relevant_experience' => $relevantExperience,
            'notice_period_days' => $noticeDays,
            'current_location' => $location,
            'preferred_location' => $preferredLocation,
            'skills_csv' => implode(', ', $skills),
            'latest_experience' => $latestExperience,
            'experiences' => array_slice($experiences, 0, 10),
            'academics' => $academics,
            'linkedin_url' => $links['linkedin_url'],
            'naukri_url' => $links['naukri_url'],
            'portfolio_url' => $links['portfolio_url'],
            'gender' => $gender,
            'detected_fields' => $detected,
        ];
    }

    /**
     * Normalize raw extracted text across PDF, Word, Canva, LaTeX, and Naukri templates.
     *
     * @return list<string>
     */
    private function normalizeLines(string $text): array
    {
        $clean = str_replace(
            ["\r\n", "\r", "\f", "\u{FB00}", "\u{FB01}", "\u{FB02}", "\u{FB03}", "\u{FB04}", "\u{00A0}"],
            ["\n", "\n", "\n", 'ff', 'fi', 'fl', 'ffi', 'ffl', ' '],
            mb_scrub($text)
        );
        // Strip zero-width marks and Private Use Area icon glyphs (FontAwesome, Wingdings, Canva icons)
        $clean = preg_replace('/[\x{00AD}\x{200B}-\x{200F}\x{FEFF}]/u', '', $clean) ?? $clean;
        $clean = preg_replace('/[\x{E000}-\x{F8FF}\x{FFF0}-\x{FFFF}]/u', ' ', $clean) ?? $clean;

        $lines = [];
        foreach (explode("\n", $clean) as $rawLine) {
            $line = trim(preg_replace('/[\x00-\x08\x0B\x0E-\x1F]+/u', ' ', $rawLine) ?? $rawLine);
            if ($line === '') {
                continue;
            }

            // Collapse letter-spaced decorative text (e.g. "P R O F I L E   S U M M A R Y" -> "PROFILE SUMMARY")
            $line = $this->collapseLetterSpacedWords($line);
            $line = trim(preg_replace('/\h+/u', ' ', $line) ?? $line);

            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function collapseLetterSpacedWords(string $line): string
    {
        // Match runs of >= 3 single letters separated by single spaces (preserving 2+ spaces as word separators)
        return preg_replace_callback(
            '/(?<![A-Za-z])((?:[A-Za-z] ){2,}[A-Za-z])(?![A-Za-z])/',
            function (array $m): string {
                $collapsed = str_replace(' ', '', $m[1]);
                // Avoid collapsing legitimate short word phrases like "I a m" only if unlikely,
                // while always collapsing 4+ letter spaced tokens (E M A I L, P R O F I L E, S K I L L S).
                if (strlen($collapsed) >= 4 || $m[1] === strtoupper($m[1])) {
                    return $collapsed;
                }

                return $m[1];
            },
            $line
        ) ?? $line;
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

        $headers = [];
        $footers = [];
        $body = '';

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('/^word\/header\d*\.xml$/i', $name)) {
                $headers[] = $name;
            } elseif (preg_match('/^word\/footer\d*\.xml$/i', $name)) {
                $footers[] = $name;
            }
        }
        sort($headers);
        sort($footers);

        $ordered = array_merge($headers, ['word/document.xml'], $footers);
        foreach ($ordered as $entry) {
            $content = $zip->getFromName($entry);
            if ($content !== false) {
                $body .= "\n".$content;
            }
        }
        $zip->close();

        // Modern Word DOCX files duplicate textboxes inside <mc:Choice> and <mc:Fallback>; keep only primary content.
        $body = preg_replace('/<mc:Fallback\b[^>]*>.*?<\/mc:Fallback>/is', '', $body) ?? $body;
        $body = preg_replace('/<w:tab[^>]*\/>/i', ' ', $body) ?? $body;
        $body = preg_replace('/<\/w:(?:p|tr|tc|br)>/i', "\n", $body) ?? $body;
        $body = preg_replace('/<w:br[^>]*\/>/i', "\n", $body) ?? $body;

        return html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Pure-PHP best-effort text extraction for legacy binary MS Word (.doc) resumes.
     */
    private function extractFromDoc(string $path): string
    {
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return '';
        }

        // Word can store Unicode metadata alongside an ANSI document body. Read both encodings.
        $chunks = [];
        $encodings = [
            'UTF-16LE' => '/(?:[\x20-\x7E\xA0-\xFF\r\n\t]\x00){6,}/',
            'Windows-1252' => '/[\x20-\x7E\xA0-\xFF\r\n\t]{12,}/',
        ];
        foreach ($encodings as $encoding => $pattern) {
            preg_match_all($pattern, $raw, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$run, $offset]) {
                $decoded = trim(mb_convert_encoding($run, 'UTF-8', $encoding));
                if (! preg_match('/\p{L}{3,}/u', $decoded)
                    || preg_match('/^(?:<|theme\/|Root Entry\b|WordDocument\b|[01]Table\b|Microsoft(?: Office)? Word\b|Normal\.dotm?\b|CompObj\b|(?:Document)?SummaryInformation\b)/i', $decoded)) {
                    continue;
                }

                $chunks[$offset] = str_replace("\r", "\n", $decoded);
            }
        }

        ksort($chunks);

        return implode("\n", $chunks);
    }

    private function extractFromRtf(string $rtf): string
    {
        // Strip metadata groups like fonttbl, colortbl, stylesheet, info
        $text = preg_replace('/\{\\\\(?:fonttbl|colortbl|stylesheet|info|pict|object)[^{}]*(?:\{[^{}]*\}[^{}]*)*\}/is', '', $rtf) ?? $rtf;
        $text = preg_replace('/\\\\(?:par|line)\b/', "\n", $text) ?? $text;
        $text = preg_replace('/\\\\[a-z]+\d* ?/i', ' ', $text) ?? $text;
        $text = str_replace(['{', '}'], '', $text);

        return trim($text);
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function excludeThirdPartyDetails(array $lines): array
    {
        $candidateLines = [];
        $skipNext = false;
        $inReferences = false;
        foreach ($lines as $line) {
            if (preg_match('/^(?:(?:professional|personal|employment)\h+)?(?:references?|referees?|emergency\h+contact(?:\h+details)?)\h*:?\h*$/iu', $line)) {
                $inReferences = true;

                continue;
            }
            if (preg_match('/^(?:candidate|applicant)(?:\h+(?:name|details|contact)|\h*:)|^(?:personal\h+(?:information|details)|education|(?:work|professional)\h+experience|skills|declaration)\h*:?\h*$/iu', $line)) {
                $inReferences = false;
            }
            if ($skipNext) {
                $skipNext = false;
                if (preg_match('/^[\p{L}\p{M}.\x{2019}\x{27}\h-]{2,60}$/u', $line)) {
                    continue;
                }
            }
            if ($inReferences || preg_match('/^(?:referee|reference|emergency\h+contact|verified\h+by|verifier|prepared\h+by|reviewed\h+by|reporting\h+manager|manager\h+name|supervisor\h+name|hr\h+contact|(?:father|mother|spouse)(?:\'s)?\h+name)\b/iu', $line)) {
                $skipNext = ! $inReferences && preg_match('/^(?:(?:verified|prepared|reviewed)\h+by|(?:reference|referee|manager|supervisor)\h+name)\h*:?\h*$/iu', $line) === 1;

                continue;
            }

            $candidateLines[] = trim(preg_split('/[|;]\h*(?:references?|referee|emergency\h+contact|hr\h+contact)\b/iu', $line, 2)[0]);
        }

        return $candidateLines;
    }

    private function extractEmail(string $text): ?string
    {
        $pattern = '[A-Z0-9._%+\-]+(?:\h+[-._%+]\h*[A-Z0-9]+)?\h*@\h*[A-Z0-9\-]+(?:\h*\.\h*[A-Z0-9\-]+)*\h*\.\h*[A-Z]{2,}(?![A-Z0-9])';
        $label = '(?:(candidate|applicant|primary|personal|alternate|alternative|secondary|other)\h+)?e[ -]?mail(?:\h+(?:id|address))?(?![\p{L}\p{M}])';
        $ranks = ['candidate' => 3, 'applicant' => 3, 'primary' => 2, 'personal' => 2, '' => 1];
        $ranked = [];
        $lines = preg_split('/\R/u', $text) ?: [];

        foreach ($lines as $index => $line) {
            foreach (preg_split('/[|;•]/u', $line) ?: [] as $segment) {
                $segment = trim($segment);
                if (preg_match('/^'.$label.'\h*[:=\-––]?\h*(.*)$/iu', $segment, $match)) {
                    $qualifier = strtolower($match[1]);
                    if (! isset($ranks[$qualifier])) {
                        continue;
                    }
                    $rank = $ranks[$qualifier];
                    $segment = trim($match[2]);
                    if ($segment === '') {
                        $nextLine = trim($lines[$index + 1] ?? '');
                        if (preg_match('/^'.$pattern.'$/iu', $nextLine) && ! preg_match('/^'.$label.'$/iu', trim($lines[$index - 1] ?? ''))) {
                            $segment = $nextLine;
                        }
                    }
                } else {
                    $rank = 0;
                    if (preg_match('/^(?:alternate|alternative|secondary|other)\h+e[ -]?mail/iu', trim($lines[$index - 1] ?? ''))) {
                        continue;
                    }
                }

                preg_match_all('/'.$pattern.'/iu', $segment, $matches);
                foreach ($matches[0] as $rawEmail) {
                    $email = strtolower(preg_replace('/\s+/u', '', $rawEmail) ?? $rawEmail);
                    if (filter_var($email, FILTER_VALIDATE_EMAIL) && ! $this->isGenericMailbox($email)) {
                        $ranked[$rank][$email] = true;
                    }
                }
            }
        }

        krsort($ranked);
        $best = reset($ranked);

        return is_array($best) && count($best) === 1 ? array_key_first($best) : null;
    }

    private function isGenericMailbox(string $email): bool
    {
        return strlen($email) > 180
            || preg_match('/^(?:hr|careers|info|support|admin|noreply|no-reply|contact|jobs|recruitment)@/i', $email) === 1;
    }

    private function extractPhones(array $lines): array
    {
        $label = '(?:mobile|mob\.?|phone|ph\.?|tel(?:ephone)?|contact|whatsapp|cell)(?:\h+(?:number|no\.?))?';
        $alternateLabel = '(?:alt\.?|alternate|alternative|secondary|other)\h*(?:'.$label.'|number|no\.?)';
        $number = '(?:\+?91[\h().-]*|0)?([6-9](?:[\h().-]*\d){9})';
        $number = '(?<![\w@+])'.$number.'(?![\h().-]*\d|[\w@])';
        $primary = [];
        $alternate = [];
        $unlabeled = [];
        $inHeader = true;
        foreach ($lines as $index => $line) {
            if (preg_match('/^(?:education|academic(?:s|\h+background)|(?:professional|work)\h+experience|employment(?:\h+history)?|technical\h+skills|projects?)\b/i', $line)) {
                $inHeader = false;
            }
            foreach (preg_split('/[|;•]/u', $line) ?: [] as $part) {
                $part = trim($part);
                if (preg_match('/^(?:'.$alternateLabel.'|'.$label.'\h*\((?:alt|alternate|secondary)\))\h*[:=–-]?\h*$/iu', $part)) {
                    $part .= ': '.($lines[$index + 1] ?? '');
                } elseif (preg_match('/^'.$label.'\h*[:=–-]?\h*$/iu', $part)) {
                    $part .= ': '.($lines[$index + 1] ?? '');
                }

                $isAlternate = preg_match('/^(?:'.$alternateLabel.'|'.$label.'\h*\((?:alt|alternate|secondary)\))\h*[:=–-]?\h*/iu', $part, $match) === 1;
                $isPrimary = ! $isAlternate && preg_match('/^(?:(?:candidate|applicant|primary|personal)\h+)?'.$label.'\h*[:=–-]?\h*/iu', $part, $match) === 1;
                if (! $isAlternate && ! $isPrimary && (! $inHeader || $index > 18 || preg_match('/^[\p{L}\h_-]+[:=]/u', $part))) {
                    continue;
                }
                $value = ($isAlternate || $isPrimary) ? substr($part, strlen($match[0])) : $part;
                $value = preg_replace('/\S+@\S+|(?:https?:\/\/|www\.)\S+/i', ' ', $value) ?? '';
                if (preg_match('/^\+(?!91(?:[\h().-]*\d){10}(?![\h().-]*\d))([1-9](?:[\h().-]*\d){9,14})(?![\h().-]*\d)/u', trim($value), $international)) {
                    $numbers = ['+'.preg_replace('/\D/', '', $international[1])];
                } else {
                    preg_match_all('/'.$number.'/u', $value, $phones);
                    $numbers = array_map(fn (string $digits): string => preg_replace('/\D/', '', $digits), $phones[1]);
                }

                if ($isAlternate) {
                    $alternate = array_merge($alternate, $numbers);
                } elseif ($isPrimary) {
                    // Single labeled line listing "Primary / Secondary" (e.g. "Mobile: 9876543210 / 9123456789")
                    $uniqueInPart = array_values(array_unique($numbers));
                    if (count($uniqueInPart) === 2 && preg_match('/[\/,&]|\bor\b/i', $value)) {
                        $primary[] = $uniqueInPart[0];
                        $alternate[] = $uniqueInPart[1];
                    } else {
                        $primary = array_merge($primary, $numbers);
                    }
                } else {
                    $unlabeled = array_merge($unlabeled, $numbers);
                }
            }
        }

        $alternate = array_unique($alternate);
        $primary = array_unique($primary ?: array_diff($unlabeled, $alternate));
        $phone = count($primary) === 1 ? reset($primary) : null;
        $alternate = array_filter($alternate, fn (string $value): bool => $value !== $phone);

        return [$phone, count($alternate) === 1 ? reset($alternate) : null];
    }

    private function nameMatchesEmail(string $name, ?string $email): bool
    {
        $local = strtolower((string) strstr($email ?? '', '@', true));
        $compact = preg_replace('/[^a-z]/', '', $local) ?? '';
        $words = preg_split('/[^a-z]+/', strtolower(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $joined = implode('', $words);
        if (strlen($joined) >= 4 && ($joined === $compact || (count($words) > 1 && $compact === implode('', array_reverse($words))))) {
            return true;
        }
        if (count($words) < 2 || strlen($joined) < 5) {
            return false;
        }

        // Require both ends of the name. A shared first name or surname alone is insufficient.
        $first = $words[0];
        $last = $words[count($words) - 1];

        return strlen($first) >= 2 && strlen($last) >= 2 && $first !== $last
            && str_contains($compact, $first) && str_contains($compact, $last);
    }

    /** @param  list<string>  $lines */
    private function extractName(array $lines, ?string $email, ?string $phone): ?string
    {
        $namePattern = '[\p{L}][\p{L}\p{M}.\x{2019}\'-]*(?:\h+[\p{L}][\p{L}\p{M}.\x{2019}\'-]*){0,4}';
        $cities = array_map('strtolower', $this->allKnownCities());
        $topChunk = implode("\n", array_slice($lines, 0, 20));
        $isBgvReport = preg_match('/\b(?:background\h+verification|bgv\h+report|verification\h+report|employment\h+verification|screening\h+report)\b/i', $topChunk) === 1;
        $isApplicationForm = preg_match('/\b(?:application|registration|joining|enrol[l]?ment)\h+form\b/i', $topChunk) === 1;

        // Pass 1: Explicit candidate/applicant/full name labels (same line, table cell, or next line).
        $explicitLabel = '(?:candidate(?:\'s)?\h+name|applicant(?:\'s)?\h+name|full\h+name|name\h+of\h+(?:the\h+)?(?:candidate|applicant)|employee\h+name|subject\h+name)';
        $plainNameLabel = '(?<![A-Za-z])name';
        $disallowedLabelPrefix = '/\b(?:company|client|employer|organi[sz]ation|firm|verifier|verified|reviewer|checked|prepared|approved|reference|referee|manager|supervisor|father|mother|spouse|husband|wife|college|university|school|institute|project|bank|account|file|report|document|case|vendor|agency|branch|department|designation|position|role|job|course|degree|hr)\b/i';

        $scanLimit = min(count($lines), 80);
        for ($pass = 0; $pass < 2; $pass++) {
            $labelRegex = $pass === 0 ? $explicitLabel : $plainNameLabel;

            $names = [];
            for ($i = 0; $i < $scanLimit; $i++) {
                $line = $lines[$i];
                if ($pass === 1 && preg_match($disallowedLabelPrefix, $line)) {
                    continue;
                }

                $sep = $pass === 0 || $isApplicationForm ? '(?:\h*[:=\-|]\h*|\h+)' : '\h*[:=\-|]\h*';
                if (preg_match('/^(?:'.$labelRegex.')'.$sep.'(?:(?:Mr|Ms|Mrs|Miss|Dr)\.?\h+)?('.$namePattern.')(?=\h*(?:[|;,]|$))/iu', $line, $match)) {
                    $candidate = trim($match[1]);
                    if (! $this->isDisqualifiedName($candidate, $cities)) {
                        $names[mb_strtolower($candidate)] = $this->formatName($candidate);

                        continue;
                    }
                }

                if (preg_match('/^(?:'.$labelRegex.')\h*[:=\-|]?\h*$/iu', $line) && isset($lines[$i + 1])) {
                    $nextCandidate = preg_replace('/^(?:Mr|Ms|Mrs|Miss|Dr)\.?\h+/i', '', trim(preg_split('/[|–—]/u', $lines[$i + 1], 2)[0])) ?? '';
                    if (preg_match('/^'.$namePattern.'$/u', $nextCandidate) && ! $this->isDisqualifiedName($nextCandidate, $cities)) {
                        $names[mb_strtolower($nextCandidate)] = $this->formatName($nextCandidate);
                    }
                }
            }
            if ($names !== []) {
                if (count($names) === 1) {
                    return reset($names);
                }

                $matches = array_filter($names, fn (string $name): bool => $this->nameMatchesEmail($name, $email));

                return count($matches) === 1 ? reset($matches) : null;
            }
        }

        $emailMatches = [];
        $headerCandidates = [];
        $inHeader = true;
        foreach (array_slice($lines, 0, 24) as $index => $line) {
            if (preg_match('/^(?:education|academic(?:s|\h+background)|(?:professional|work)\h+experience|employment(?:\h+history)?|technical\h+skills|projects?)\b/i', $line)) {
                $inHeader = false;
            }

            $raw = trim(preg_split('/[|–—•·]/u', $line, 2)[0]);
            $raw = preg_replace('/^(?:Mr|Ms|Mrs|Miss|Dr)\.?\h+/i', '', $raw) ?? $raw;
            $raw = trim(preg_replace('/\h+(?:\+?\d[\d\h().-]{7,}|[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}).*$/i', '', $raw) ?? $raw);
            if (! preg_match('/^'.$namePattern.'$/u', $raw) || $this->isDisqualifiedName($raw, $cities)) {
                continue;
            }

            $name = $this->formatName($raw);
            if ($this->nameMatchesEmail($raw, $email)) {
                $emailMatches[mb_strtolower($name)] = $name;
            }

            if ($isBgvReport || $isApplicationForm || ! $inHeader || $index >= 8) {
                continue;
            }
            $nearby = implode("\n", array_slice($lines, max(0, $index - 2), 7));
            $nearPhone = $phone !== null && str_contains(preg_replace('/\D/', '', $nearby) ?? '', ltrim($phone, '+'));
            $nearEmail = $email !== null && str_contains(strtolower(preg_replace('/\h+/', '', $nearby) ?? ''), $email);
            $hasMultipleWords = preg_match('/\h/u', $raw) === 1;
            if (($nearPhone || $nearEmail) && ($hasMultipleWords || ($index <= 2 && mb_strlen($raw) >= 4))) {
                $headerCandidates[mb_strtolower($name)] = $name;
            }
        }

        if ($emailMatches !== []) {
            return count($emailMatches) === 1 ? reset($emailMatches) : null;
        }

        return count($headerCandidates) === 1 ? reset($headerCandidates) : null;
    }

    /** @param  list<string>  $cities */
    private function isDisqualifiedName(string $candidate, array $cities): bool
    {
        if (mb_strlen($candidate) > 60) {
            return true;
        }

        if (in_array(strtolower($candidate), $cities, true)
            || preg_match('/\b(?:application|registration|enrol[l]?ment|joining|personal|candidate|employment|interview)\h+(?:form|sheet|questionnaire)\b|\b(?:application|registration|forms?|questionnaire|unavailable|unknown|not\h+(?:provided|available)|to\h+be\h+(?:filled|confirmed))\b$/iu', $candidate)) {
            return true;
        }

        $disallowed = '/\b(?:resume|curriculum|vitae|profile|summary|contact|address|objective|experience|education|skills|work\h+history|employment|professional|developer|engineer|analyst|manager|consultant|consulting|designer|executive|specialist|recruiter|sales|accountant|architect|intern|fresher|director|officer|coordinator|supervisor|portfolio|personal\h+details|certifications?|certificate|achievements?|projects?|languages|interests?|hobbies|references?|referee|declaration|competencies|about\h+me|key\h+skills|technical\h+skills|(?:technical|customer|desktop|application|IT)\h+support|help\h*desk|customer\h+success|account\h+management|immediate\h+joiner|notice\h+period|background|verification|verified|verifier|reviewer|approver|report|bgv|screening|confidential|document|letter|offer|joining|appraisal|payslip|salary|statement|assessment|evaluation|audit|dossier|status|details|information|record|result|discrepancy|insufficiency|pvt|private|limited|ltd|llp|inc|corp|corporation|company|enterprises|industries|solutions|technologies|services|systems|electronics|outsourcing|group|global|international|infotech|ventures|holdings|orbitouch|orbitverify|india|maharashtra|karnataka|telangana|tamil\h+nadu|uttar\h+pradesh|haryana|rajasthan|gujarat|west\h+bengal|madhya\h+pradesh|punjab|kerala|bihar|odisha|jharkhand|uttarakhand|himachal|linux|windows|macos|ubuntu|android|ios|microsoft|adobe|canva|chrome|overleaf|latex|github|linkedin|naukri|indeed|office|excel|word|powerpoint|python|java|javascript|typescript|react|angular|laravel|php|docker|kubernetes|sql|mysql|html|css|aws|azure|tally|sap|autocad|figma|photoshop|university|college|institute|school|board|academy|polytechnic|bachelor|master|diploma|degree|engineering|science|commerce|arts|management)\b/iu';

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
        $regex = '/(?:'.$labelPattern.')\h*[:=\-]?\h*(?:\n\h*)?(?:rs\.?|inr|₹)?\h*('.$amount.')\h*(?:\/-)?\h*('.$unit.')?\h*('.$period.')?/imu';
        preg_match_all($regex, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $annualValues = [];
        foreach ($matches as $match) {
            [$matched, $offset] = $match[0];
            $tail = substr($text, $offset + strlen($matched));
            if (preg_match('/^\h*(?:-|–|—|\bto\b|\/)\h*(?:₹|rs\.?|inr)?\h*\d|^\h*(?:USD|GBP|EUR|AED|SGD|CAD|AUD)\b/iu', $tail)) {
                return null;
            }

            $value = (float) str_replace(',', '', $match[1][0]);
            $unit = strtolower($match[2][0] ?? '');
            $period = strtolower($match[3][0] ?? '');
            $monthly = preg_match('/month|p\.?m/i', $period) === 1;

            if ($unit === 'k') {
                $value *= 1000 * ($monthly ? 12 : 1);
                if ($period === '') {
                    return null;
                }
            } elseif ($unit !== '') {
                $value *= 100000 * ($monthly ? 12 : 1);
            } elseif ($monthly) {
                $value *= 12;
            }

            if ($unit === '' && $period === '' && $value < 100) {
                return null;
            }
            if ($value <= 0 || $value > PHP_INT_MAX / 2) {
                return null;
            }

            $annualValues[(int) round($value)] = true;
        }

        return count($annualValues) === 1 ? array_key_first($annualValues) : null;
    }

    private function extractExperience(string $text, bool $relevant = false): ?float
    {
        $duration = '(?:(\d{1,2}(?:\.\d+)?)\h*\+?\h*(?:years?(?:\(s\))?|yrs?(?:\(s\))?)\.?(?![A-Za-z])(?:\h*(?:and\h+|&\h+)?(\d{1,2})\h*(?:months?(?:\(s\))?|mos?)\.?(?![A-Za-z]))?|(\d{1,3})\h*(?:months?(?:\(s\))?|mos?)\.?(?![A-Za-z]))';
        $labels = $relevant
            ? '(?:total\h+)?relevant\h+(?:experience|exp\.?)'
            : '(?:(?:total|work|professional|overall|industrial)\h+){0,2}(?:experience|exp\.?)';
        $labeledDuration = '/(?:^|[|;])\h*'.$labels.'\h*[:=–-]?\h*\n?\h*'.$duration.'/im';
        $summaryDuration = '/(?<![\d.])'.$duration.'\h*(?:of\h+)?'.($relevant ? 'relevant\h+' : '(?:(?:work|professional|total|rich|hands[ -]?on|overall|industrial)\h+){0,2}').'(?:experience|exp)\b/i';
        $yearsByDuration = [];
        preg_match_all($labeledDuration, $text, $matches, PREG_SET_ORDER);
        if (preg_match('/(?:^|[|;])\h*'.$labels.'\h*[:=\-]?\h*fresher\b/im', $text)) {
            $yearsByDuration['0 months'] = 0.0;
        }
        if ($matches === [] && $yearsByDuration === []) {
            preg_match_all($summaryDuration, $text, $matches, PREG_SET_ORDER);
        }
        foreach ($matches as $match) {
            $years = (float) ($match[1] ?? 0) + (int) ($match[3] ?? $match[2] ?? 0) / 12;
            if ($years > 60) {
                return null;
            }

            $yearsByDuration[round($years * 12, 3).' months'] = round($years, 1);
        }

        if (count($yearsByDuration) === 1) {
            return reset($yearsByDuration);
        }

        return null;
    }

    /**
     * Sum non-overlapping work experience intervals (in years, rounded to 1 decimal place).
     *
     * @param  list<array{company: string, title: string, location: string, from: string, until: string}>  $experiences
     */
    private function calculateTotalExperienceFromIntervals(array $experiences): ?float
    {
        if ($experiences === []) {
            return null;
        }

        $now = Carbon::now();
        $currentMonthIndex = ($now->year * 12) + ($now->month - 1);
        $intervals = [];

        foreach ($experiences as $exp) {
            if (! preg_match('/^((?:19|20)\d{2})-(\d{2})$/', $exp['from'] ?? '', $fm)) {
                continue;
            }
            $startMonth = ((int) $fm[1] * 12) + ((int) $fm[2] - 1);

            if (($exp['until'] ?? '') === '') {
                $endMonth = $currentMonthIndex;
            } elseif (preg_match('/^((?:19|20)\d{2})-(\d{2})$/', $exp['until'], $um)) {
                $endMonth = ((int) $um[1] * 12) + ((int) $um[2] - 1);
                // Cap far-future dates at current month
                if ($endMonth > $currentMonthIndex + 2) {
                    $endMonth = $currentMonthIndex;
                }
            } else {
                continue;
            }

            if ($startMonth > $currentMonthIndex + 1 || $endMonth < $startMonth) {
                continue;
            }

            // Inclusive month span (at least 1 month)
            $intervals[] = [$startMonth, max($startMonth, $endMonth)];
        }

        if ($intervals === []) {
            return null;
        }

        usort($intervals, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [$intervals[0]];
        for ($i = 1; $i < count($intervals); $i++) {
            [$start, $end] = $intervals[$i];
            $lastIdx = count($merged) - 1;
            if ($start <= $merged[$lastIdx][1] + 1) {
                $merged[$lastIdx][1] = max($merged[$lastIdx][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        $totalMonths = 0;
        foreach ($merged as [$start, $end]) {
            $totalMonths += ($end - $start) + 1;
        }

        $years = round($totalMonths / 12, 1);

        return ($years > 0 && $years <= 50) ? $years : null;
    }

    private function extractNoticePeriod(string $text): ?int
    {
        $label = '(?:notice\h+period|availability(?:\h+to\h+join)?)\h*[:=–-]?\h*\n?\h*';
        $period = '/'.$label.'(?:serving\h+notice(?:\h+period)?\h*[\(\-–,:]?\h*)?(\d{1,3})\h*(days?|weeks?|months?)\b(?!\h*(?:-|–|—|to)\h*\d)/i';
        $bareDaysLabel = '/(?:notice\h+period|availability)\h*\(\h*(?:in\h+)?days?\h*\)\h*[:=–-]?\h*(\d{1,3})\b(?!\h*(?:-|–|—|to)\h*\d)/i';
        $prefixPeriod = '/(?:^|[|;,])\h*(\d{1,3})\h*(days?|weeks?|months?)\h+notice(?:\h+period)?\b/im';
        $durations = [];
        if (preg_match('/'.$label.'(?:immediate(?:ly)?(?:\h+joiner)?\b|no\h+notice\b)|(?:^|[|;])\h*immediate\h+joiner\b/im', $text)) {
            $durations[0] = true;
        }

        foreach ([$period, $prefixPeriod] as $regex) {
            preg_match_all($regex, $text, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $number, $unit]) {
                $multiplier = match (strtolower($unit[0])) {
                    'm' => 30,
                    'w' => 7,
                    default => 1,
                };
                $days = (int) $number * $multiplier;
                if ($days > 365) {
                    return null;
                }

                $durations[$days] = true;
            }
        }

        if (preg_match_all($bareDaysLabel, $text, $bareMatches, PREG_SET_ORDER)) {
            foreach ($bareMatches as [, $number]) {
                $days = (int) $number;
                if ($days > 365) {
                    return null;
                }

                $durations[$days] = true;
            }
        }

        return count($durations) === 1 ? array_key_first($durations) : null;
    }

    /**
     * @param  list<string>  $lines
     */
    private function extractLocation(string $text, array $lines, ?string $fullName = null): ?string
    {
        $this->ensureCityRegexCompiled();

        // Pass 1: Explicit location / city / address labels
        if (preg_match('/(?:^|[|;])\h*(?:(?:current|present)\h+(?:location|city|address)|(?:residing|based)\h+in)\h*[:=\-]\h*\n?\h*([\p{L}\d][\p{L}\p{M}\d\h,.\/()\'-]{1,110})(?=$|[|;])/imu', $text, $match)) {
            $rawLoc = trim($match[1], " \t\n\r\0\x0B,-/");
            if ($rawLoc !== '' && ! preg_match('/\b(?:date|signature|declaration|none|nil|n\/a)\b/i', $rawLoc)) {
                if (preg_match('/^delhi\h*[\/\-]?\h*ncr$/i', $rawLoc)) {
                    return 'Delhi / NCR';
                }
                // If it's a full street address containing a known city, extract the clean canonical city name
                if ($city = $this->findKnownCityInText($rawLoc)) {
                    return $city;
                }
                if (mb_strlen($rawLoc) <= 40
                    && ! preg_match('/\d/', $rawLoc)
                    && ! preg_match('/\b(?:h\.?no|house\h*no|plot|flat|ward|sector|block|street|lane|road|vill(?:age)?|post|po|tehsil|near|opp|behind|distt?)\b/i', $rawLoc)) {
                    return $this->canonicalizeCity($rawLoc);
                }
            }
        }

        // Pass 2: Top 25 header lines (before Work Experience / Education) with clean word-boundary city scan
        $nameLower = $fullName !== null ? mb_strtolower(trim($fullName)) : '';
        foreach (array_slice($lines, 0, 25) as $index => $line) {
            if (preg_match('/^(?:work\h+experience|professional\h+experience|employment\h+history|education|academic|projects?|references?)\b/i', $line)) {
                break;
            }
            if ($nameLower !== '' && mb_strtolower(trim($line)) === $nameLower) {
                continue;
            }
            if (preg_match('/\bdelhi\h*(?:[\/\-]\h*)?ncr\b/i', $line)) {
                return 'Delhi / NCR';
            }
            $line = implode(' | ', array_filter(
                preg_split('/[|;]/u', $line) ?: [],
                fn (string $part): bool => ! preg_match('/^\h*(?:preferred|desired|permanent|work|office|company|job)\h+(?:locations?|cit(?:y|ies)|address)\b/iu', $part)
            ));
            $locationText = preg_replace('/\S+@\S+|(?:https?:\/\/|www\.)\S+/i', ' ', $line) ?? '';
            if (preg_match((string) self::$compiledCityRegex, $locationText, $cityMatch)) {
                return $this->canonicalizeCity($cityMatch[1]);
            }
            if ($city = $this->findKnownCityInText($locationText)) {
                return $city;
            }
            if (preg_match('/^(?:location|city)\h*[:=\-]\h*([\p{L}][\p{L}\p{M} .\'-]{1,45})(?=\h*(?:[|;]|$))/iu', $line, $cityLabel)
                && ! preg_match('/^(?:unknown|none|not\h+(?:available|specified)|nil)$/i', $cityLabel[1])) {
                return $this->canonicalizeCity(trim($cityLabel[1]));
            }
            if (preg_match('/^([\p{L}][\p{L}\p{M} .\'-]{1,45})\h*,?\h+([1-9]\d{5})(?=\h*(?:[|;,]|$))/u', $line, $locality)
                && (str_contains($line, '@') || preg_match('/@|\+91|\b[6-9]\d{9}\b/', $lines[$index + 1] ?? ''))) {
                return $this->canonicalizeCity(trim($locality[1]));
            }
        }

        // Pass 3: Explicit residential / correspondence address lines anywhere in the resume (e.g. middle or footer Personal Details)
        foreach ($lines as $line) {
            if (preg_match('/^(?:(?:current|present|residential|correspondence|communication)\h+)?address\h*[:=\-]/i', $line)
                || preg_match('/^(?:residing\h+in|pin\h*code)\h*[:=\-]/i', $line)) {
                if (preg_match('/\bdelhi\h*[\/\-]?\h*ncr\b/i', $line)) {
                    return 'Delhi / NCR';
                }
                if ($city = $this->findKnownCityInText($line)) {
                    return $city;
                }
            }
        }

        return null;
    }

    private function ensureCityRegexCompiled(): void
    {
        if (self::$compiledCityRegex !== null) {
            return;
        }

        $cities = $this->allKnownCities();
        usort($cities, fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        $escaped = array_map(fn (string $c): string => preg_quote($c, '/'), $cities);

        self::$compiledCityRegex = '/(?:^|[|;,])\h*('.implode('|', $escaped).')\h*(?:[|;,]|$)/i';
        self::$compiledLooseCityRegex = '/(?<![A-Za-z])('.implode('|', $escaped).')(?![A-Za-z])/i';

        self::$canonicalCityMap = [];
        foreach ($cities as $c) {
            self::$canonicalCityMap[strtolower($c)] = $c;
        }
    }

    private function findKnownCityInText(string $text): ?string
    {
        $this->ensureCityRegexCompiled();
        // Avoid matching cities inside email addresses or URLs
        $clean = preg_replace('/(?:[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}|https?:\/\/\S+|www\.\S+)/i', ' ', $text) ?? $text;
        if (preg_match((string) self::$compiledLooseCityRegex, $clean, $m)) {
            return $this->canonicalizeCity($m[1]);
        }

        return null;
    }

    private function canonicalizeCity(string $city): string
    {
        $this->ensureCityRegexCompiled();
        $trimmed = trim($city);
        $lower = strtolower($trimmed);

        if (isset(self::$canonicalCityMap[$lower])) {
            return self::$canonicalCityMap[$lower];
        }

        return $trimmed === mb_strtoupper($trimmed)
            ? mb_convert_case($trimmed, MB_CASE_TITLE)
            : $trimmed;
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function extractSkills(array $lines, string $text): array
    {
        $skills = [];
        foreach ($lines as $index => $line) {
            if (! preg_match('/^(?:(?:technical|key|core|professional|computer|top|soft|hard|additional|functional)\h+)?skills(?:\h+(?:and|&)\h+tools)?\h*(?:[:–—-]\h*(.*)|$)|^core\h+competencies\h*(?:[:–—-]\h*(.*)|$)/iu', $line, $heading)) {
                continue;
            }

            $skillLines = [($heading[2] ?? $heading[1] ?? '')];
            foreach (array_slice($lines, $index + 1, 24) as $next) {
                if (preg_match('/^(?:professional\h+summary|(?:work|total|relevant|professional)\h+experience|experience|employment|education|projects?|certifications?|languages(?:\h+known)?\h*$|achievements?|references?|interests?|personal\h+details|notice\h+period|(?:current|expected)\h+(?:ctc|salary|location)|(?:(?:technical|key|core|professional|computer|top|soft|hard|additional|functional)\h+)?skills|core\h+competencies)\b/i', $next)) {
                    break;
                }
                $cleanedLine = preg_replace('/^[A-Za-z][A-Za-z0-9 &\/-]{1,28}:\h*/', '', $next) ?? $next;
                $skillLines[] = $cleanedLine;
            }

            foreach (preg_split('/[,;|\n•·▪]+/u', implode("\n", $skillLines)) as $skill) {
                $skill = trim(preg_replace('/^\h*[-–—*]\h*/u', '', $skill));
                if ($skill !== '' && mb_strlen($skill) <= 45 && str_word_count($skill) <= 6 && preg_match('/[\p{L}]/u', $skill) && ! preg_match('/[:@]|\.$|^\d+\h+(?:lpa|days?|years?)\b/i', $skill)) {
                    $skills[mb_strtolower($skill)] ??= $skill;
                }
            }

        }

        if ($skills !== []) {
            return array_slice(array_values($skills), 0, 60);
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
     * Extract structured work history entries sorted latest-first (company, title, from YYYY-MM, until YYYY-MM or '').
     *
     * @param  list<string>  $lines
     * @return list<array{company: string, title: string, location: string, from: string, until: string}>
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

        $monthNames = 'Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?';
        $dateToken = '(?:(?:(?:\d{1,2})(?:st|nd|rd|th)?\h+)?(?:'.$monthNames.')\.?[\h,\-\/\']+(?:(?:19|20)\d{2}|\'?\d{2})|(?:(?:0?[1-9]|[12]\d|3[01])[\/\-.])?(?:0?[1-9]|1[0-2])[\/\-.](?:19|20)\d{2}|(?:199\d|20[0-2]\d))';
        $endToken = '(?:'.$dateToken.'|Present|Current(?:ly)?|Till\h+Date|Till\h+Now|Till\h+Present|Now|Ongoing|Continuing|Date)';
        $rangeRegex = '/(?<![A-Za-z0-9])('.$dateToken.')\h*(?:-|–|—|\bto\b)\h*('.$endToken.')(?![A-Za-z0-9])/i';
        $sinceRegex = '/\b(?:since|working\h+since|from)\h+('.$dateToken.')(?![A-Za-z0-9])/i';

        $currentYear = Carbon::now()->year;
        $toYearMonth = function (string $raw) use ($monthMap, $currentYear): string {
            $raw = trim($raw);
            if (preg_match('/^(?:present|current(?:ly)?|till\h+(?:date|now|present)|now|ongoing|continuing|date)$/i', $raw)) {
                return '';
            }
            if (preg_match('/^(?:(?:\d{1,2})(?:st|nd|rd|th)?\h+)?([A-Za-z]+)\.?[\h,\-\/\']+((?:19|20)\d{2}|\'?\d{2})$/', $raw, $m)) {
                $mm = $monthMap[strtolower($m[1])] ?? '01';
                $yrRaw = ltrim($m[2], "'");
                $yr = strlen($yrRaw) === 2 ? ((int) $yrRaw > ($currentYear % 100) + 5 ? '19'.$yrRaw : '20'.$yrRaw) : $yrRaw;

                return $yr.'-'.$mm;
            }
            // DD/MM/YYYY (Indian standard) -> YYYY-MM
            if (preg_match('/^(0?[1-9]|[12]\d|3[01])[\/\-.](0?[1-9]|1[0-2])[\/\-.]((?:19|20)\d{2})$/', $raw, $m)) {
                return $m[3].'-'.str_pad($m[2], 2, '0', STR_PAD_LEFT);
            }
            if (preg_match('/^(0?[1-9]|1[0-2])[\/\-.]((?:19|20)\d{2})$/', $raw, $m)) {
                return $m[2].'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
            }
            if (preg_match('/^((?:19|20)\d{2})$/', $raw, $m)) {
                return $m[1].'-01';
            }

            return '';
        };

        // Locate Experience section boundaries (tolerant of decorative prefixes/suffixes)
        $sectionStart = 0;
        $sectionEnd = count($lines);
        $expHeadingRegex = '/^(?:(?:professional|work|industrial|relevant|prior|previous|organi[sz]ational|working|job|internship\h*(?:&|and)\h*work)\h+){0,2}(?:(?:experience|employment|career)(?:\h+(?:history|summary|details|timeline|profile|background|journey|overview|progression|highlights))?|(?:work|job)\h+(?:history|summary|background)|professional\h+background)\h*:?$/i';
        $stopHeadingRegex = '/^(?:education(?:al)?(?:\h+(?:details|qualifications?|background))?|academic(?:\h+(?:details|qualifications?|background|record))?|qualifications?|scholastic(?:\h+record)?|academic\h+projects?\b.*|certifications?(?:\h+(?:&|and)\h+training)?|projects?|skills|technical\h+skills|core\h+competencies|personal\h+(?:details|information|profile)|declaration|references?|languages(?:\h+known)?|hobbies|interests?)\h*:?$/i';

        foreach ($lines as $idx => $line) {
            if (preg_match($expHeadingRegex, $line)) {
                $sectionStart = $idx + 1;
                break;
            }
        }
        if ($sectionStart > 0) {
            for ($i = $sectionStart; $i < count($lines); $i++) {
                if (preg_match($stopHeadingRegex, $lines[$i])) {
                    $sectionEnd = $i;
                    break;
                }
            }
        }

        // Track Education section range so we NEVER mistake education dates for work experience when scanning full doc
        [$eduStart, $eduEnd] = $this->findEducationSectionRange($lines);

        $roleWords = '/\b(?:engineer|developer|manager|executive|execuve|analysts?|consultant|specialist|coordinator|officer|lead|head|director|associate|assistant|architect|designer|intern|trainee|recruiter|accountant|supervisor|administrator|representative|technician|sales|hr|marketing|operations|writer|editor|planner|buyer|controller|auditor|counselor|counsellor|advisor|teacher|trainer|faculty|professor|scientist|chemist|pharmacist|doctor|nurse|operator|foreman|incharge|in-charge|vp|vice\h+president|gm|general\h+manager|avp|dgm|agm|ceo|cto|cfo|coo|chief|partner|founder|team\h+leader|tl|sme|qa|qc|tester|devops|sre|product|scrum|master|business\h+development|bdm|bde|kpo|bpo|warehouse|logistics|supply\h+chain|procurement|production|maintenance|quality|design)\b/i';
        $companyWords = '/\b(?:pvt\.?|private|limited|ltd\.?|llp|inc\.?|corp\.?|corporation|solutions?|technologies|technology|tech|services|systems|industries|industry|electronics|enterprises|consultants|consulting|group|infotech|india|hospital|bank|labs|laboratories|motors|logistics|finance|financial|media|retail|pharma|pharmaceuticals?|strips|health|healthcare|insurance|robotics|fertilizers|petrochemicals|constructions?|builders|infra|infrastructure|energy|power|telecom|communications|software|digital|global|international|ventures|holdings|associates|agency|studio|works|foods|agro|textiles|steels?|metals?|chemicals?|plastics?|automotive|auto|engineering|manufacturing|exports?|imports?|trading|traders|forge|cables|polymers|packaging|paints|cement|ceramics|bearings|automation|diagnostics|hospitality|realty|interiors|apparels|freight|aviation|beverages|dairy|alloys|pipes|pumps|valves|solar|networks|analytics|advisory|partners|capital|securities|finserv|fintech|broking|mills|foundry|clinic|lifesciences|biotech|l&t|tcs|infosys|wipro|hcl|accenture|deloitte|ey|kpmg|pwc|capgemini|cognizant|ibm|oracle|sap|amazon|flipkart|paytm|zomato|swiggy|blinkit|zepto|reliance|tata|mahindra|bajaj|adani|birla|godrej|bosch|siemens|honeywell|abb|schneider|zoho|freshworks|razorpay|phonepe|meesho|nykaa|delhivery|lenskart|genpact|wns|exl|concentrix|teleperformance|ltimindtree|mphasis|coforge|hexaware|kpit|birlasoft|zensar|cyient|hdfc|icici|axis|kotak|sbi|jio|airtel|itc|hul|cipla|lupin|biocon|apollo|fortis|maruti|hyundai|google|microsoft|adobe|salesforce|cisco|intel|samsung|jpmorgan|barclays|hsbc|citi|policybazaar|makemytrip|indiamart|justdial|cars24|nobroker|oyo|m\/s)\b/i';
        $educationNoise = '/\b(?:university|college|school|board|cbse|icse|ssc|hsc|b\.?tech|m\.?tech|b\.?com|m\.?com|mba|pgdm|bca|mca|bba|b\.?sc|m\.?sc|bachelor|master\h+of|diploma|cgpa|sgpa|percentage|gpa|marks|graduat|matriculation|higher\h+secondary|10th|12th|class\h+x|pursuing)\b/i';
        $proseVerbNoise = '/^(?:responsible\h+for|handled|handling|managed|managing|developed|developing|designed|designing|worked\h+on|working\h+on|prepared|preparing|maintained|maintaining|ensured|ensuring|coordinated|coordinating|assisted\h+in|created|creating|implemented|implementing|performed|performing|provided|providing|conducted|conducting|monitored|monitoring|supported|supporting|achieved|led\h+a\h+team|collaborated|participated|experience\h+in|knowledge\h+of|proficient\h+in|letters,|documents|verified|spearheaded|actively|generating|consistently|driving|overseeing|key\h+responsibilities|key\h+result|roles?\h+(?:and|&)\h+responsibilities|strength\h*[-:]|for\h+commercial)\b/i';

        $experiences = [];
        $seenKeys = [];
        $locationLabel = '/^(?:(?:work|job|company|office)\h+)?(?:location|city)\h*[:=\-–]\h*(.+)$/iu';

        // Pass A: Structured label blocks (Company / Organization + Designation + Duration, including inline date on Company line)
        for ($i = $sectionStart; $i < $sectionEnd; $i++) {
            $line = $lines[$i];
            if (! preg_match('/^(?:company(?:\h+name)?|organi[sz]ation(?:\h+name)?|employer(?:\h+name)?|name\h+of\h+(?:the\h+)?company)\h*[:=\-–]+\h*(.+)$/iu', $line, $cm)) {
                continue;
            }
            $rawCompany = $cm[1];
            $from = '';
            $until = '';
            if (preg_match($rangeRegex, $rawCompany, $inlineDm)) {
                $from = $toYearMonth($inlineDm[1]);
                $until = $toYearMonth($inlineDm[2]);
                $rawCompany = preg_replace($rangeRegex, '', $rawCompany) ?? $rawCompany;
            } elseif (preg_match($sinceRegex, $rawCompany, $inlineSm)) {
                $from = $toYearMonth($inlineSm[1]);
                $until = '';
                $rawCompany = preg_replace($sinceRegex, '', $rawCompany) ?? $rawCompany;
            }

            [$company, $location] = $this->splitWorkLocation($this->cleanExpField($rawCompany));
            $title = '';

            // Check 1 line above for standalone role title (e.g. "HR Trainee\nCompany Name: ...")
            if ($i > $sectionStart) {
                $prev = $this->cleanExpField($lines[$i - 1]);
                if ($prev !== '' && mb_strlen($prev) <= 75 && preg_match($roleWords, $prev) && ! preg_match($companyWords, $prev) && ! preg_match($proseVerbNoise, $prev)) {
                    $title = $prev;
                }
            }

            for ($j = $i + 1; $j <= min($i + 5, $sectionEnd - 1); $j++) {
                $sub = $lines[$j];
                if (preg_match('/^(?:company(?:\h+name)?|organi[sz]ation(?:\h+name)?|employer(?:\h+name)?)\h*[:=\-–]/iu', $sub)) {
                    break;
                }
                if ($title === '' && preg_match('/^(?:designation|role|position|job\h+title|title|post)\h*[:=\-–]+\h*(.+)$/iu', $sub, $tm)) {
                    $title = $this->cleanExpField($tm[1]);
                } elseif (preg_match($locationLabel, $sub, $place)) {
                    $location = $this->findKnownCityInText($place[1]) ?? mb_substr(trim($place[1]), 0, 150);
                } elseif ($from === '' && preg_match($rangeRegex, $sub, $dm)) {
                    $from = $toYearMonth($dm[1]);
                    $until = $toYearMonth($dm[2]);
                } elseif ($from === '' && preg_match($sinceRegex, $sub, $sm)) {
                    $from = $toYearMonth($sm[1]);
                    $until = '';
                }
            }

            if ($from !== '' && ($company !== '' || $title !== '')) {
                $key = strtolower($from.'|'.$until.'|'.$company);
                if (! isset($seenKeys[$key])) {
                    $seenKeys[$key] = true;
                    $experiences[] = [
                        'company' => mb_substr($company, 0, 160),
                        'title' => mb_substr($title, 0, 140),
                        'location' => $location,
                        'from' => $from,
                        'until' => $until,
                    ];
                }
            }
        }

        // Pass B: Date-anchored extraction (prose, same-line, above/below block)
        for ($i = $sectionStart; $i < $sectionEnd; $i++) {
            if ($sectionStart === 0 && $eduStart !== null && $i >= $eduStart && $i < $eduEnd) {
                continue;
            }

            $line = $lines[$i];
            if (preg_match('/@|https?:\/\/|www\./i', $line) || preg_match($educationNoise, $line)) {
                continue;
            }

            $from = '';
            $until = '';
            $matchedPattern = null;
            if (preg_match($rangeRegex, $line, $m)) {
                $from = $toYearMonth($m[1]);
                $until = $toYearMonth($m[2]);
                $matchedPattern = $rangeRegex;
            } elseif (preg_match($sinceRegex, $line, $m)) {
                $from = $toYearMonth($m[1]);
                $until = '';
                $matchedPattern = $sinceRegex;
            } else {
                continue;
            }

            if ($from === '') {
                continue;
            }

            // Skip unrealistic future start/end dates (usually college graduation ranges like 2024 - 2027)
            $fromYear = (int) substr($from, 0, 4);
            $untilYear = $until !== '' ? (int) substr($until, 0, 4) : $currentYear;
            if ($fromYear > $currentYear || $fromYear < 1975 || $untilYear > $currentYear + 1 || ($until !== '' && $until < $from)) {
                continue;
            }

            $company = '';
            $title = '';
            $location = '';

            // 1. Check prose pattern across current line + immediate neighbors (e.g. "Working with X as Y")
            $proseWindow = $line;
            if ($i > $sectionStart && ! preg_match($rangeRegex, $lines[$i - 1]) && mb_strlen($lines[$i - 1]) <= 130) {
                $proseWindow = $lines[$i - 1].' '.$proseWindow;
            }
            if ($i + 1 < $sectionEnd && ! preg_match($rangeRegex, $lines[$i + 1]) && mb_strlen($lines[$i + 1]) <= 130) {
                $proseWindow = $proseWindow.' '.$lines[$i + 1];
            }
            $proseClean = trim(preg_replace($matchedPattern, ' ', $proseWindow) ?? $proseWindow);
            if (preg_match('/\b(?:currently\h+)?work(?:ing|ed)\h+(?:with|at|in|for)\h+([A-Za-z0-9&.,()\-\/\h]{2,90}?)(?:\h+as\h+(?:an?\h+)?([A-Za-z0-9&.,()\-\/\h]{2,60}?)(?=[.,;\n]|$|\h+(?:from|since|for|in\h+the)\b))(?=$|[.,;\n\h])/i', $proseClean, $pm)) {
                $company = $this->cleanExpField($pm[1]);
                $title = $this->cleanExpField($pm[2]);
            } elseif (preg_match('/\b(?:currently\h+)?work(?:ing|ed)\h+as\h+(?:an?\h+)?([A-Za-z0-9&.,()\-\/\h]{2,60}?)\h+(?:with|at|in)\h+([A-Za-z0-9&.,()\-\/\h]{2,90}?)(?=$|[.,;\n]|\h+(?:from|since)\b)/i', $proseClean, $pm)) {
                $title = $this->cleanExpField($pm[1]);
                $company = $this->cleanExpField($pm[2]);
            }

            // 2. Check same line after stripping the date range
            if ($company === '' || $title === '') {
                $withoutRange = $this->cleanExpField(preg_replace($matchedPattern, '', $line) ?? '');
                if ($withoutRange !== '' && mb_strlen($withoutRange) <= 120 && ! preg_match($proseVerbNoise, $withoutRange) && ! preg_match($expHeadingRegex, $withoutRange)) {
                    [$withoutRange, $location] = $this->splitWorkLocation($withoutRange);
                    [$c, $t] = $this->splitCompanyAndTitle($withoutRange, $companyWords, $roleWords);
                    if ($company === '' && $c !== '') {
                        $company = $c;
                    }
                    if ($title === '' && $t !== '') {
                        $title = $t;
                    }
                }
            }

            // 3. Dates attached to a heading can be followed by the title or location.
            $neighborOffsets = ($company !== '' || $title !== '') ? [1, -1, 2, -2] : [-1, -2, 1, 2];
            foreach ($neighborOffsets as $offset) {
                $idx = $i + $offset;
                if ($idx < $sectionStart || $idx >= $sectionEnd) {
                    continue;
                }
                $neighbor = $lines[$idx];
                if (preg_match('/^[•·▪▸►➢➤*]\h*/u', $neighbor)) {
                    continue;
                }
                $candLine = $this->cleanExpField($neighbor);
                if ($candLine === ''
                    || mb_strlen($candLine) > 105
                    || str_word_count($candLine) > 13
                    || preg_match($rangeRegex, $candLine)
                    || preg_match($sinceRegex, $candLine)
                    || preg_match($expHeadingRegex, $candLine)
                    || preg_match($stopHeadingRegex, $candLine)
                    || preg_match($educationNoise, $candLine)
                    || preg_match($proseVerbNoise, $candLine)
                    || preg_match('/@|https?:\/\/|www\.|^(?:responsibilities|key\h+responsibilities|roles?\h+(?:and|&)\h+responsibilities|achievements?|highlights?|job\h+profile|duration|period)\b/i', $candLine)) {
                    continue;
                }

                // Only use a location next to this date row. An earlier city label can precede a standalone range.
                if (($offset === 1 && ($company !== '' || $title !== ''))
                    || ($offset === -1 && ($company === '' && $title === '') && $location === '')) {
                    if (preg_match($locationLabel, $neighbor, $place)) {
                        $location = $this->findKnownCityInText($place[1]) ?? mb_substr(trim($place[1]), 0, 150);

                        continue;
                    }
                    if ($this->isStandaloneLocationLine($candLine)) {
                        $location = $this->findKnownCityInText($candLine) ?? '';

                        continue;
                    }
                }

                if (($company !== '' && $title !== '') || $this->isStandaloneLocationLine($candLine)) {
                    continue;
                }

                [$c, $t] = $this->splitCompanyAndTitle($candLine, $companyWords, $roleWords);
                if ($c !== '' && $t !== '') {
                    if ($company === '') {
                        $company = $c;
                    }
                    if ($title === '') {
                        $title = $t;
                    }
                } elseif ($company === '' && $c !== '') {
                    $company = $c;
                } elseif ($title === '' && $t !== '') {
                    $title = $t;
                } elseif ($company === '' && $title !== ''
                    && (abs($offset) === 1 || ($offset === -2 && $sectionStart > 0))
                    && $c === '' && $t === ''
                    && mb_strlen($candLine) >= 2 && mb_strlen($candLine) <= 65
                    && str_word_count($candLine) <= 6
                    && ! str_ends_with($candLine, '.')
                    && ! preg_match('/[:;]|\d{4}/', $candLine)
                    && preg_match('/^[A-Z][\p{L}0-9&.,()\'\h\-]+$/u', $candLine)) {
                    // Clean heading line directly paired with a confirmed Role + Date (catches SMEs/startups without Pvt/Ltd)
                    $company = $candLine;
                }
            }

            [$company, $inlineLocation] = $this->splitWorkLocation($this->cleanExpField($company));
            [$title, $titleLocation] = $this->splitWorkLocation($this->cleanExpField($title));
            $location = $inlineLocation ?: ($titleLocation ?: $location);

            if ($company !== '' && preg_match($proseVerbNoise, $company)) {
                $company = '';
            }
            if ($title !== '' && preg_match($proseVerbNoise, $title)) {
                $title = '';
            }

            if ($company !== '' || $title !== '') {
                $key = strtolower($from.'|'.$until.'|'.($company ?: $title));
                if (! isset($seenKeys[$key])) {
                    $seenKeys[$key] = true;
                    $experiences[] = [
                        'company' => mb_substr($company, 0, 160),
                        'title' => mb_substr($title, 0, 140),
                        'location' => $location,
                        'from' => $from,
                        'until' => $until,
                    ];
                }
            }
        }

        // Pass C: Single-date current role (e.g. "Title | September 2025") or dateless latest role directly under Experience heading
        if ($sectionStart > 0) {
            $singleMonthRegex = '/(?<![A-Za-z0-9])((?:'.$monthNames.')\.?\h+(?:199\d|20[0-2]\d))(?![A-Za-z0-9])/i';
            $presentOnlyRegex = '/\(\h*(?:present|current|ongoing|till\h+date)\h*\)|\b(?:present|currently\h+working)\b/i';

            // Scan top 4 lines right under the Experience heading for a current/latest role without an end date
            $topExpLines = array_slice($lines, $sectionStart, min(4, $sectionEnd - $sectionStart));
            $headCompany = '';
            $headTitle = '';
            $headFrom = '';

            foreach ($topExpLines as $topIdx => $topLine) {
                if (preg_match('/^[•·▪▸►➢➤*\-]\h*/u', $topLine) || mb_strlen($topLine) > 110 || preg_match($proseVerbNoise, $topLine)) {
                    break;
                }
                if (preg_match($rangeRegex, $topLine) || preg_match($sinceRegex, $topLine)) {
                    // Already captured by Pass A/B
                    $headCompany = '';
                    $headTitle = '';
                    $headFrom = '';
                    break;
                }

                $cleanTop = $topLine;
                if ($headFrom === '' && preg_match($singleMonthRegex, $cleanTop, $smm)) {
                    $headFrom = $toYearMonth($smm[1]);
                    $cleanTop = preg_replace($singleMonthRegex, '', $cleanTop) ?? $cleanTop;
                }
                $hasPresent = preg_match($presentOnlyRegex, $cleanTop) === 1;
                if ($hasPresent) {
                    $cleanTop = preg_replace($presentOnlyRegex, '', $cleanTop) ?? $cleanTop;
                }

                $cleanTop = $this->cleanExpField($cleanTop);
                if ($cleanTop === '' || $this->isStandaloneLocationLine($cleanTop)) {
                    continue;
                }

                [$c, $t] = $this->splitCompanyAndTitle($cleanTop, $companyWords, $roleWords);
                if ($headCompany === '' && $c !== '') {
                    $headCompany = $c;
                }
                if ($headTitle === '' && $t !== '') {
                    $headTitle = $t;
                }
                if ($headCompany === '' && $headTitle !== '' && $c === '' && $t === '' && ! preg_match($roleWords, $cleanTop)) {
                    $headCompany = $cleanTop;
                } elseif ($headTitle === '' && $headCompany !== '' && $c === '' && $t === '' && ! preg_match($companyWords, $cleanTop)) {
                    $headTitle = $cleanTop;
                }

                if ($headCompany !== '' && $headTitle !== '' && ($headFrom !== '' || $hasPresent || $experiences === [])) {
                    break;
                }
            }

            if (($headCompany !== '' || $headTitle !== '') && ($headFrom !== '' || $experiences === [])) {
                $dup = false;
                foreach ($experiences as $existing) {
                    if ($headCompany !== '' && strcasecmp($existing['company'], $headCompany) === 0) {
                        $dup = true;
                        break;
                    }
                }
                if (! $dup) {
                    [$headCompany, $location] = $this->splitWorkLocation($headCompany);
                    array_unshift($experiences, [
                        'company' => mb_substr($headCompany, 0, 160),
                        'title' => mb_substr($headTitle, 0, 140),
                        'location' => $location,
                        'from' => $headFrom,
                        'until' => '',
                    ]);
                }
            }
        }

        // Sort LATEST FIRST: ongoing (until === '') first, then latest until DESC, then latest from DESC
        usort($experiences, function (array $a, array $b): int {
            $aOngoing = $a['until'] === '' ? 1 : 0;
            $bOngoing = $b['until'] === '' ? 1 : 0;
            if ($aOngoing !== $bOngoing) {
                return $bOngoing <=> $aOngoing;
            }
            if ($a['until'] !== $b['until']) {
                return strcmp($b['until'], $a['until']);
            }

            return strcmp($b['from'], $a['from']);
        });

        return $experiences;
    }

    /**
     * Split a line into [company, title] using separators and role/company vocabulary heuristics.
     *
     * @return array{0: string, 1: string}
     */
    private function splitCompanyAndTitle(string $line, string $companyWords, string $roleWords): array
    {
        $deptOnly = '/^(?:human\h+resources?|hr|finance|accounts?|operations?|sales|marketing|admin(?:istration)?|it|engineering|production|quality(?:\h+assurance|\h+control)?|supply\h+chain|procurement|logistics|payroll|talent\h+acquisition|recruitment|business\h+development)$/i';

        if (preg_match('/^(.+?)\h+[–—]\h+(.+)$/u', $line, $heading)) {
            $left = $this->cleanExpField($heading[1]);
            $right = $this->cleanExpField($heading[2]);
            if (! preg_match($roleWords, $left) && preg_match($roleWords, $right) && ! preg_match($deptOnly, $left)) {
                return [$left, $right];
            }
        }

        // Prefer strong separators (|, @, " at ", em/en dash)
        $parts = array_values(array_filter(array_map(
            fn (string $p): string => $this->cleanExpField($p),
            preg_split('/\h*(?:\||@|\bat\b|—|–)\h*/i', $line) ?: []
        )));

        // If no strong separator, try " - " only when left and right cleanly represent Company vs Role
        if (count($parts) === 1 && preg_match('/^(.+?)\h+-\h+(.+)$/', $line, $dm)) {
            $left = $this->cleanExpField($dm[1]);
            $right = $this->cleanExpField($dm[2]);
            $leftIsCo = preg_match($companyWords, $left) === 1 && ! preg_match($deptOnly, $left);
            $rightIsCo = preg_match($companyWords, $right) === 1 && ! preg_match($deptOnly, $right);
            $leftIsRole = preg_match($roleWords, $left) === 1;
            $rightIsRole = preg_match($roleWords, $right) === 1;

            if (($leftIsCo && $rightIsRole && ! $rightIsCo) || ($leftIsRole && $rightIsCo && ! $leftIsCo)) {
                $parts = [$left, $right];
            }
        }

        if (count($parts) >= 3) {
            $coPart = '';
            $rolePart = '';
            foreach ($parts as $part) {
                if ($coPart === '' && preg_match($companyWords, $part) && ! preg_match($deptOnly, $part)) {
                    $coPart = $part;
                } elseif ($rolePart === '' && preg_match($roleWords, $part)) {
                    $rolePart = $part;
                }
            }
            if ($coPart !== '' && $rolePart !== '') {
                return [$coPart, $rolePart];
            }
        }

        if (count($parts) >= 2) {
            $p0 = $parts[0];
            $p1 = $parts[1];
            // Keep "VP - Human Resources" or "Manager | Operations" together as a Role rather than treating department as a company
            if ((preg_match($roleWords, $p0) && preg_match($deptOnly, $p1)) || (preg_match($deptOnly, $p0) && preg_match($roleWords, $p1))) {
                return ['', $line];
            }

            $p0Co = preg_match($companyWords, $p0) === 1;
            $p1Co = preg_match($companyWords, $p1) === 1;
            $p0Role = preg_match($roleWords, $p0) === 1;
            $p1Role = preg_match($roleWords, $p1) === 1;

            if ($p0Co && ! $p1Co) {
                return [$p0, $p1];
            }
            if ($p1Co && ! $p0Co) {
                return [$p1, $p0];
            }
            if ($p1Role && ! $p0Role) {
                return [$p0, $p1];
            }

            return [$p1, $p0];
        }

        $isCo = preg_match($companyWords, $line) === 1;
        $isRole = preg_match($roleWords, $line) === 1;

        if ($isCo && ! $isRole) {
            return [$line, ''];
        }
        if ($isRole && ! $isCo) {
            return ['', $line];
        }
        if ($isCo && $isRole) {
            // Try separating trailing role from company (e.g. "L&T (DEC Dept.) Assistant Manager")
            if (preg_match('/^(.+?)\h+((?:Sr\.?|Senior|Jr\.?|Junior|Lead|Chief|Head|Assistant|Associate|Deputy|Vice|General|Executive|Principal|Staff)?\h*(?:Manager|Engineer|Developer|Executive|Analyst|Consultant|Specialist|Coordinator|Officer|Director|Architect|Designer|Recruiter|Accountant|Supervisor|Administrator|Technician|Trainee|Intern|Lead|Head|VP).*)$/i', $line, $split) && ! preg_match($companyWords, $split[2])) {
                return [$this->cleanExpField($split[1]), $this->cleanExpField($split[2])];
            }

            return [$line, ''];
        }

        return ['', ''];
    }

    private function cleanExpField(string $value): string
    {
        // Strip leading emojis / decorative symbols (e.g. 🔹, ▪, ➢, ✓, ❖)
        $v = preg_replace('/^[\p{So}\p{Sk}\p{Sm}•·▪▸►➢➤*]+\h*/u', '', $value) ?? $value;
        $v = trim(preg_replace('/^[\s•·▪*–—|:,;\-]+|[\s•·▪*–—|:,;\-]+$/u', '', $v) ?? $v);
        $v = preg_replace('/^\d+\.\h*/', '', $v) ?? $v;
        $v = preg_replace('/^(?:(?:currently\h+)?working\h+(?:with|at|in)|worked\h+(?:with|at|in)|company(?:\h+name)?\h*[:=\-–]+|organi[sz]ation(?:\h+name)?\h*[:=\-–]+|employer(?:\h+name)?\h*[:=\-–]+|designa(?:ti)?on\h*[:=\-–]+|role\h*[:=\-–]+)\h*/iu', '', $v) ?? $v;
        $v = preg_replace('/\h*\b(?:duration|period|from|since)\h*[:\-]?$/i', '', $v) ?? $v;
        $v = preg_replace('/\h+\d{1,2}\/\s*\.?$/', '', $v) ?? $v;

        // Some embedded fonts omit the mappings for the "ti" and "tt" ligatures.
        $v = preg_replace(['/\bExecuve\b/i', '/\bSoluon(s?)\b/i', '/\bCorporaon\b/i', '/\bUar\h+Pradesh\b/i'], ['Executive', 'Solution$1', 'Corporation', 'Uttar Pradesh'], $v) ?? $v;
        $v = preg_replace('/\bllp\b/i', 'LLP', $v) ?? $v;

        return trim(preg_replace('/^[\s•·▪*–—|:,;\-]+|[\s•·▪*–—|:,;\-]+$/u', '', $v) ?? $v);
    }

    /** @return array{string, string} */
    private function splitWorkLocation(string $value): array
    {
        if (preg_match('/^(.+?)(?:,\h*|\h*[|–—]\h*|\h+\()([^()]+)\.?\)?$/u', $value, $parts)) {
            $place = rtrim($parts[2], '. ');
            if ($this->isStandaloneLocationLine($place) && ($city = $this->findKnownCityInText($place))) {
                return [trim($parts[1]), $city];
            }
        }

        return [$value, ''];
    }

    private function isStandaloneLocationLine(string $line): bool
    {
        if (mb_strlen($line) > 40) {
            return false;
        }
        $stripped = trim(preg_replace('/\b(?:india|maharashtra|karnataka|telangana|tamil\h+nadu|uttar\h+pradesh|haryana|rajasthan|gujarat|west\h+bengal|madhya\h+pradesh|punjab|kerala|bihar|odisha|uttarakhand|himachal|ncr|up|mp|ap|ts|mh|ka|tn|rj|gj|wb|hr|pb)\b/i', '', $line) ?? $line, " \t\n\r\0\x0B,-|()");
        if ($stripped === '') {
            return true;
        }
        $city = $this->findKnownCityInText($stripped);

        return $city !== null && strcasecmp($stripped, $city) === 0;
    }

    /**
     * Find the start and end line indices of the Education / Academic section if present.
     *
     * @param  list<string>  $lines
     * @return array{0: ?int, 1: ?int}
     */
    private function findEducationSectionRange(array $lines): array
    {
        $eduHeading = '/^(?:education(?:al)?(?:\h+(?:details|qualifications?|background|summary|profile))?|academic(?:\h+(?:details|qualifications?|background|record|credentials|profile))?|qualifications?|scholastic(?:\h+record)?)\h*:?$/i';
        $nextSection = '/^(?:(?:work|professional|industrial)\h+experience|employment(?:\h+history)?|experience|projects?|certifications?|skills|technical\h+skills|core\h+competencies|achievements?|awards?|personal\h+(?:details|information|profile)|declaration|references?|languages(?:\h+known)?|hobbies|interests?|internships?|training)\h*:?$/i';

        $start = null;
        foreach ($lines as $idx => $line) {
            if (preg_match($eduHeading, $line)) {
                $start = $idx + 1;
                break;
            }
        }
        if ($start === null) {
            return [null, null];
        }

        $end = count($lines);
        for ($i = $start; $i < count($lines); $i++) {
            if (preg_match($nextSection, $lines[$i])) {
                $end = $i;
                break;
            }
        }

        return [$start, $end];
    }

    /**
     * Extract academic / education entries (education, college, passing_year) with zero prose false positives.
     *
     * @param  list<string>  $lines
     * @return list<array{education: string, college: string, passing_year: string}>
     */
    private function extractAcademics(array $lines): array
    {
        // Unambiguous degrees (case-insensitive)
        $longDegreeRegex = '/\b(?:B\.?\h*Tech|M\.?\h*Tech|B\.?\h*Com|M\.?\h*Com|B\.?\h*Sc|M\.?\h*Sc|B\.?\h*Pharm|M\.?\h*Pharm|B\.?\h*Arch|B\.?\h*Ed|M\.?\h*Ed|B\.?\h*Des|M\.?\h*Des|B\.?\h*Voc|B\.?\h*P\.?\h*T|M\.?\h*P\.?\h*T|Ph\.?\h*D\.?|(?:Executive\h+)?M\.?\h*B\.?\h*A\.?|PGDM|PGDBA|M\.?\h*C\.?\h*A\.?|B\.?\h*C\.?\h*A\.?|B\.?\h*B\.?\h*A\.?|BMS|LL\.?B\.?|LL\.?M\.?|MBBS|BDS|B\.?\h*H\.?\h*M\.?|I\.?\h*T\.?\h*I\.?|ICWA|CMA|CFA|PG\h+Diploma(?:\h+in\h+[A-Za-z &\/.]{2,40})?|Diploma(?:\h+in\h+[A-Za-z &\/.]{2,40})?|Polytechnic(?:\h+in\h+[A-Za-z &\/.]{2,35})?|Bachelor\h+of\h+[A-Za-z &\/]{2,45}|Master\h+of\h+[A-Za-z &\/]{2,45}|Post\h+Graduate\h+Diploma(?:\h+in\h+[A-Za-z &\/]{2,40})?|12th|XII|Higher\h+Secondary|HSC|10th|Matriculation|SSC)\b/i';
        // Dotted or strictly UPPERCASE short degrees (NEVER matches lowercase English words "be", "me", "ba", "ma", "ca", "cs"!)
        $shortDegreeRegex = '/(?<![A-Za-z])(?:B\.E\.?|M\.E\.?|B\.A\.?|M\.A\.?|B\.S\.?|M\.S\.?|C\.A\.?|C\.S\.?|BE|ME|BA|MA|CA|CS)(?![A-Za-z])/';

        $institutionRegex = '/\b(?:university|college|institute|institution|school|academy|board|polytechnic|vidyalaya|vidyapeeth|mahavidyalaya|campus|cbse|icse|nios|msbte|hsbte|bteup|sbtet|icai|icsi|icmai|aiims|ignou|vtu|aktu|uptu|rgpv|rtu|gtu|wbut|makaut|sppu|jntu|mdu|ccs|bput|mgsu|ggsipu|ipu|mgu|ktu|cusat|ptu|ikgptu|gndu|davv|dtu|nsut|iit|nit|iiit|bits|iim|du|mu|pu|bhu|amu|jnu|jamia|anna|osmania|kakatiya|andhra|pune|mumbai|delhi|calcutta|madras|bangalore|bharathiar|visvesvaraya|dayanand|sharda|amity|lpu|vit|srm|manipal|symbiosis|christ|nmims|ximb|mdi|imt|npti|bikaner|lucknow|kanpur|kurukshetra|panjab|gujarat|rajasthan|calicut|kerala|mysore|mangalore|savitribai|shivaji|nagpur|guwahati|patna|ranchi|galgotias|chitkara|thapar|kiit|parul|nirma|upes|gla|tiss|xlri|spjimr|sibm|bimtech|t-series|niit|aptech)\b/i';

        [$eduStart, $eduEnd] = $this->findEducationSectionRange($lines);

        $extractFromSlice = function (int $startIdx, int $endIdx, bool $inEducationSection) use ($lines, $longDegreeRegex, $shortDegreeRegex, $institutionRegex): array {
            $found = [];

            for ($idx = $startIdx; $idx < $endIdx; $idx++) {
                $line = $lines[$idx];
                if (mb_strlen($line) > 180 || preg_match('/@|https?:\/\/|www\./i', $line)) {
                    continue;
                }

                $degMatch = null;
                if (preg_match($longDegreeRegex, $line, $m1)) {
                    $degMatch = $m1;
                } elseif (preg_match($shortDegreeRegex, $line, $m2)) {
                    $token = $m2[0];
                    // Bare 2-letter uppercase tokens without dots (BE/ME/BA/MA/CA/CS) only allowed inside Education section
                    // or alongside an institution/engineering/year context
                    $hasDot = str_contains($token, '.');
                    if ($inEducationSection || $hasDot || preg_match($institutionRegex, $line) || preg_match('/\b(?:engineering|arts|commerce|chartered|company\h+secretary|honours|hons|19[89]\d|20[0-3]\d)\b/i', $line)) {
                        $degMatch = $m2;
                    }
                }

                if ($degMatch === null) {
                    continue;
                }

                // Skip prose sentences (e.g. "Looking for a challenging role...", "I have completed...") unless inside Education section
                if (! $inEducationSection && str_word_count($line) > 16) {
                    continue;
                }

                $education = trim($degMatch[0], " \t\n\r\0\x0B.,:-");
                $extractedSpec = '';

                // Append parenthetical specialization if immediately following degree (e.g. "B.Tech (Computer Science)" or "M.B.A. (Operations)")
                if (preg_match('/'.preg_quote($degMatch[0], '/').'\.?\h*(?:\(([^)]{2,45})\)|(?:in|[-–—])\h*([A-Za-z &\/]{3,40}))/i', $line, $specM)) {
                    $spec = trim(($specM[1] !== '' ? $specM[1] : ($specM[2] ?? '')), " \t\n\r\0\x0B.,:-()");
                    if ($spec !== '' && ! preg_match($institutionRegex, $spec) && ! preg_match('/\d{4}|%|cgpa/i', $spec) && ! str_contains(strtolower($education), strtolower($spec))) {
                        $extractedSpec = $spec;
                        $education .= ' ('.$spec.')';
                    }
                }

                $year = $this->extractAcademicYear($line);

                // Extract college from remaining text on same line
                $patternsToStrip = [
                    '/'.preg_quote($degMatch[0], '/').'/i',
                    '/\b(?:19[89]\d|20[0-3]\d)\h*(?:-|–|—|to)\h*(?:19[89]\d|20[0-3]\d|present|pursuing|\d{2})\b/i',
                    '/\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\.?\h*(?:19[89]\d|20[0-3]\d)\b/i',
                    '/\b(?:19[89]\d|20[0-3]\d)\b/',
                    '/\b(?:cgpa|sgpa|gpa|percentage|marks|score|grade)\h*[:=\-]?\h*\d+(?:\.\d+)?%?(?:\s*\/\s*\d+)?/i',
                    '/\b\d{1,2}(?:\.\d{1,2})?\s*%/i',
                    '/\b(?:passed|completed|pursuing|expected|course|from|with|aggregate|first\h+class|distinction)\b/i',
                ];
                if ($extractedSpec !== '') {
                    array_unshift($patternsToStrip, '/\(?'.preg_quote($extractedSpec, '/').'\)?/i');
                }
                $remainder = preg_replace($patternsToStrip, ' ', $line) ?? '';
                $remainder = $this->cleanCollegeField($remainder);

                $college = '';
                if ($remainder !== '' && preg_match($institutionRegex, $remainder)) {
                    $college = $remainder;
                }

                // Look 1–2 lines below (and 1 line above) for College / University & Passing Year
                $neighborOffsets = [1, 2, -1];
                foreach ($neighborOffsets as $offset) {
                    $nIdx = $idx + $offset;
                    if ($nIdx < $startIdx || $nIdx >= $endIdx) {
                        continue;
                    }
                    $nLine = $lines[$nIdx];
                    if (preg_match($longDegreeRegex, $nLine)) {
                        if ($offset > 0) {
                            break;
                        }

                        continue;
                    }

                    if ($year === '') {
                        $year = $this->extractAcademicYear($nLine);
                    }
                    if ($college === '' && preg_match($institutionRegex, $nLine) && mb_strlen($nLine) <= 160) {
                        $cleanCol = preg_replace([
                            '/\b(?:19[89]\d|20[0-3]\d)\h*(?:-|–|—|to)\h*(?:19[89]\d|20[0-3]\d|present|pursuing|\d{2})\b/i',
                            '/\b(?:19[89]\d|20[0-3]\d)\b/',
                            '/\b(?:cgpa|sgpa|gpa|percentage|marks)\h*[:=\-]?\h*\d+(?:\.\d+)?%?/i',
                            '/\b\d{1,2}(?:\.\d{1,2})?\s*%/i',
                        ], ' ', $nLine) ?? $nLine;
                        $college = $this->cleanCollegeField($cleanCol);
                    }
                }

                $key = strtolower(preg_replace('/\s+/', ' ', $education).'|'.$year);
                if (! isset($found[$key])) {
                    $found[$key] = [
                        'education' => mb_substr($education, 0, 140),
                        'college' => mb_substr($college, 0, 180),
                        'passing_year' => $year,
                    ];
                }
                if (count($found) >= 4) {
                    break;
                }
            }

            return array_values($found);
        };

        // Scan Education section first; fall back to full document only if Education section yielded nothing
        $academics = ($eduStart !== null && $eduEnd !== null)
            ? $extractFromSlice($eduStart, $eduEnd, true)
            : [];

        if ($academics === []) {
            $academics = $extractFromSlice(0, count($lines), false);
        }

        // Prioritize higher qualifications / most recent passing year
        usort($academics, function (array $a, array $b): int {
            $rank = function (string $edu): int {
                if (preg_match('/\b(?:Ph\.?\h*D|M\.?\h*B\.?\h*A|PGDM|PGDBA|M\.?\h*Tech|M\.?\h*E\.?|M\.?\h*C\.?\h*A|M\.?\h*Sc|M\.?\h*Com|M\.?\h*A\.?|M\.?\h*Des|M\.?\h*P\.?\h*T|Master|LL\.?M|Post\h+Graduate|PG\h+Diploma)\b/i', $edu)) {
                    return 4;
                }
                if (preg_match('/\b(?:B\.?\h*Tech|B\.?\h*E\.?|B\.?\h*C\.?\h*A|B\.?\h*B\.?\h*A|B\.?\h*Sc|B\.?\h*Com|B\.?\h*A\.?|B\.?\h*Des|B\.?\h*Voc|B\.?\h*P\.?\h*T|B\.?\h*H\.?\h*M|Bachelor|LL\.?B|MBBS|BDS|B\.?\h*Pharm|B\.?\h*Arch|CA|CS|ICWA)\b/i', $edu)) {
                    return 3;
                }
                if (preg_match('/\b(?:Diploma|Polytechnic|I\.?\h*T\.?\h*I)\b/i', $edu)) {
                    return 2;
                }

                return 1;
            };

            $rDiff = $rank($b['education']) <=> $rank($a['education']);
            if ($rDiff !== 0) {
                return $rDiff;
            }

            return strcmp($b['passing_year'], $a['passing_year']);
        });

        return array_slice($academics, 0, 3);
    }

    private function extractAcademicYear(string $line): string
    {
        // Range like "2018 - 2022" or "2018-22" -> return passing (end) year
        if (preg_match('/\b(19[89]\d|20[0-2]\d)\h*(?:-|–|—|to)\h*(19[89]\d|20[0-3]\d|\d{2}|present|pursuing)\b/i', $line, $m)) {
            $end = strtolower($m[2]);
            if ($end === 'present' || $end === 'pursuing') {
                return 'Pursuing';
            }
            if (strlen($m[2]) === 2) {
                return substr($m[1], 0, 2).$m[2];
            }

            return $m[2];
        }

        if (preg_match('/\b(19[89]\d|20[0-3]\d)\b/', $line, $ym)) {
            return $ym[1];
        }

        if (preg_match('/\bpursuing\b/i', $line)) {
            return 'Pursuing';
        }

        return '';
    }

    private function cleanCollegeField(string $raw): string
    {
        $clean = preg_replace('/^(?:college|university|institute|institution|school|board)\h*[:=\-–]+\h*/iu', '', $raw) ?? $raw;
        // Strip stray leading closing-paren fragments (e.g. "M.Pharm) – Pharmaceutics · Uttar Pradesh Technical University")
        $clean = preg_replace('/^[^()]{1,35}\)\h*(?:[–—\-·•|:]\h*)?/u', '', $clean) ?? $clean;
        // Strip leading specialization prefix separated by pipe or middle dot when an institution follows
        if (preg_match('/^[^|·•]{2,40}[|·•]\h*(.+)$/', $clean, $m) && preg_match('/\b(?:university|college|institute|school|board|academy|iit|nit|iim|ignou|wbut|uptu|aktu|vtu|mdu|ccs)\b/i', $m[1])) {
            $clean = $m[1];
        }
        // Collapse consecutive duplicate words (e.g. "CCS CCS University" -> "CCS University")
        $clean = preg_replace('/\b([A-Za-z]{2,})\h+\1\b/i', '$1', $clean) ?? $clean;
        $clean = preg_replace('/\h+/', ' ', $clean) ?? $clean;

        return trim($clean, " \t\n\r\0\x0B|–—-,():?•·▪*.");
    }

    /**
     * @param  list<array{company: string, title: string, location: string, from: string, until: string}>  $experiences
     * @return array{0: ?string, 1: ?string}
     */
    private function extractEmployerAndDesignation(string $text, array $experiences): array
    {
        $employer = null;
        if (preg_match('/(?:^|[|;])\h*current\h+(?:company|employer|organi[sz]ation)\h*[:=\-]\h*([^\r\n|;]{2,120})/im', $text, $m)) {
            $employer = trim($m[1]);
        } elseif (! empty($experiences[0]['company'])) {
            $employer = $experiences[0]['company'];
        } elseif ($experiences === [] && preg_match('/^employer\h*[:=\-]\h*([^\r\n|;]{2,120})/im', $text, $m)) {
            $employer = trim($m[1]);
        }

        $designation = null;
        if (preg_match('/(?:^|[|;])\h*current\h+(?:designation|role|title|position)\h*[:=\-]\h*([^\r\n|;]{2,120})/im', $text, $m)) {
            $designation = trim($m[1]);
        } elseif (! empty($experiences[0]['title'])) {
            $designation = $experiences[0]['title'];
        } elseif ($experiences === [] && preg_match('/^(?:designation|job\h+title)\h*[:=\-]\h*([^\r\n|;]{2,120})/im', $text, $m)) {
            $designation = trim($m[1]);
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
        if (preg_match('/(?:^|[|;])\h*(?:(?:preferred|desired)\h+(?:locations?|cit(?:y|ies))|looking\h+for\h+jobs?\h+in)\h*[:=\-]\h*([\p{L}][\p{L}\p{M}\h,.\/\'-]{1,79})(?=$|[|;])/imu', $text, $m)) {
            $raw = trim($m[1], " \t\n\r\0\x0B,-/");

            if (preg_match('/^(?:none|not\h+(?:specified|available)|nil)$/i', $raw)) {
                return null;
            }

            return $raw;
        }

        return null;
    }

    /** @return array{linkedin_url: ?string, naukri_url: ?string, portfolio_url: ?string} */
    private function extractSocialLinks(string $text): array
    {
        $linkedin = preg_match('/(?:https?:\/\/)?(?:(?:www|[a-z]{2})\.)?linkedin\.com\/in\/[A-Za-z0-9\-_%]+/i', $text, $lm)
            ? (str_starts_with(strtolower($lm[0]), 'http') ? $lm[0] : 'https://'.$lm[0])
            : null;
        $naukri = preg_match('/(?:https?:\/\/)?(?:www\.)?naukri\.com\/[^\s|;,]+/i', $text, $nm)
            ? (str_starts_with(strtolower($nm[0]), 'http') ? $nm[0] : 'https://'.$nm[0])
            : null;
        $portfolio = preg_match('/(?:https?:\/\/)?(?:www\.)?(?:github\.com|behance\.net|dribbble\.com)\/[A-Za-z0-9\-_\/%]+/i', $text, $pm)
            ? (str_starts_with(strtolower($pm[0]), 'http') ? $pm[0] : 'https://'.$pm[0])
            : null;

        if (preg_match('/(?:^|[|;])\h*(?:portfolio|personal\h+(?:site|website))\h*[:=]\h*(https?:\/\/[^\s|;]+|www\.[^\s|;]+)/im', $text, $site)) {
            $link = rtrim($site[1], '.,;)');
            $url = str_starts_with(strtolower($link), 'www.') ? 'https://'.$link : $link;
            if (filter_var($url, FILTER_VALIDATE_URL) && strlen($url) <= 255) {
                $portfolio = $url;
            }
        }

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
