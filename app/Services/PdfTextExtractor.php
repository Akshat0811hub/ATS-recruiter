<?php

namespace App\Services;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class PdfTextExtractor
{
    private const MAX_STREAM_BYTES = 4 * 1024 * 1024;

    private const MAX_PAGES = 6;

    private const MONTH_YEAR = '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\.?\h+(?:19|20)\d{2}';

    private const EMPLOYMENT_DATE_RANGE = '(?:'.self::MONTH_YEAR.'|(?:19|20)\d{2})\h*(?:-|–|—|\bto\b)\h*(?:'.self::MONTH_YEAR.'|(?:19|20)\d{2}|present|current|now|ongoing)';

    private static bool $pdftotextChecked = false;

    private static ?string $pdftotextBinary = null;

    private static bool $ocrChecked = false;

    /** @var array{pdftoppm: string, tesseract: string}|null */
    private static ?array $ocrToolsCache = null;

    public function extract(string $path): string
    {
        return $this->extractWithDiagnostics($path)['text'];
    }

    /**
     * Extract text from a local PDF and return diagnostics (image-only, encrypted, local OCR availability).
     *
     * @return array{text: string, has_images: bool, is_encrypted: bool, ocr_available: bool, used_ocr: bool}
     */
    public function extractWithDiagnostics(string $path): array
    {
        $rawPdf = file_exists($path) ? (string) file_get_contents($path) : '';
        $isPdfHeader = str_contains(substr($rawPdf, 0, 1024), '%PDF-');
        $isEncrypted = $isPdfHeader && preg_match('/\/Encrypt\s+\d+\s+\d+\s+R/', $rawPdf) === 1;
        $hasImages = str_contains($rawPdf, '/Image') && preg_match('/\/Subtype\s*\/Image\b/', $rawPdf) === 1;

        if ($isEncrypted) {
            return [
                'text' => '',
                'has_images' => $hasImages,
                'is_encrypted' => true,
                'ocr_available' => false,
                'used_ocr' => false,
            ];
        }

        $text = '';
        $binary = $this->findPdftotextBinary();
        if ($binary !== null) {
            try {
                $process = new Process([$binary, '-l', (string) self::MAX_PAGES, '-enc', 'UTF-8', '-nopgbrk', $path, '-'], timeout: 6);
                if ($process->run() === 0) {
                    $text = trim($process->getOutput());
                }
            } catch (ExceptionInterface) {
                // Some hosting environments disallow subprocesses.
            }
        }

        if ($text === '' || ! preg_match('/\p{L}/u', mb_scrub($text))) {
            $phpText = $this->extractWithPhp($rawPdf);
            if ($phpText !== '') {
                $text = $phpText;
            }
        } elseif (preg_match_all('/^\h*'.self::EMPLOYMENT_DATE_RANGE.'\h*$/imu', $text) >= 2) {
            $positionedText = $this->extractWithPhp($rawPdf);
            // Some PDFs put right-aligned tenure cells into a separate text block.
            $attachedDates = '/^\h*(?!'.self::EMPLOYMENT_DATE_RANGE.'\h*$)\S[^\r\n]*?\h+'.self::EMPLOYMENT_DATE_RANGE.'\h*$/imu';
            if (preg_match_all($attachedDates, $positionedText) > preg_match_all($attachedDates, $text)) {
                $text = $positionedText;
            }
        }

        $hasLetters = preg_match('/\p{L}/u', mb_scrub($text)) === 1;
        $ocrAvailable = false;
        $usedOcr = false;

        // Only probe local OCR binaries when the PDF actually has no readable text layer.
        if (! $hasLetters) {
            $ocrTools = $this->detectLocalOcrTools();
            $ocrAvailable = $ocrTools !== null;
            if ($ocrTools !== null) {
                $ocrText = $this->extractWithLocalOcr($path, $ocrTools['pdftoppm'], $ocrTools['tesseract']);
                if ($ocrText !== '') {
                    $text = $ocrText;
                    $usedOcr = true;
                }
            }
        }

        return [
            'text' => trim($text),
            'has_images' => $hasImages,
            'is_encrypted' => false,
            'ocr_available' => $ocrAvailable,
            'used_ocr' => $usedOcr,
        ];
    }

    private function findPdftotextBinary(): ?string
    {
        if (! self::$pdftotextChecked) {
            self::$pdftotextChecked = true;
            self::$pdftotextBinary = function_exists('proc_open') ? (new ExecutableFinder)->find('pdftotext') : null;
        }

        return self::$pdftotextBinary;
    }

    /**
     * Check whether local OCR binaries (pdftoppm + tesseract) are available (cached per process).
     *
     * @return array{pdftoppm: string, tesseract: string}|null
     */
    public function detectLocalOcrTools(): ?array
    {
        if (self::$ocrChecked) {
            return self::$ocrToolsCache;
        }

        self::$ocrChecked = true;
        if (! function_exists('proc_open')) {
            return null;
        }

        $finder = new ExecutableFinder;
        $tesseract = $finder->find('tesseract');
        $pdftoppm = $finder->find('pdftoppm');

        if ($tesseract === null || $pdftoppm === null) {
            return null;
        }

        self::$ocrToolsCache = [
            'pdftoppm' => $pdftoppm,
            'tesseract' => $tesseract,
        ];

        return self::$ocrToolsCache;
    }

    private function extractWithLocalOcr(string $path, string $pdftoppm, string $tesseract): string
    {
        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ats_ocr_'.bin2hex(random_bytes(6));
        if (! @mkdir($tmpDir, 0700, true)) {
            return '';
        }

        try {
            $prefix = $tmpDir.DIRECTORY_SEPARATOR.'page';
            $render = new Process([$pdftoppm, '-png', '-r', '200', '-f', '1', '-l', '3', $path, $prefix], timeout: 15);
            if ($render->run() !== 0) {
                return '';
            }

            $images = glob($prefix.'-*.png') ?: [];
            sort($images);
            $chunks = [];
            foreach ($images as $image) {
                $ocr = new Process([$tesseract, $image, 'stdout', '--psm', '6'], timeout: 15);
                if ($ocr->run() === 0) {
                    $chunks[] = trim($ocr->getOutput());
                }
            }

            return trim(implode("\n\n", array_filter($chunks)));
        } catch (ExceptionInterface) {
            return '';
        } finally {
            foreach (glob($tmpDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpDir);
        }
    }

    private function extractWithPhp(string $pdf): string
    {
        if (! str_contains(substr($pdf, 0, 1024), '%PDF-') || preg_match('/\/Encrypt\s+\d+\s+\d+\s+R/', $pdf)) {
            return '';
        }

        $objects = [];
        $streams = [];
        $remainingBytes = 3 * self::MAX_STREAM_BYTES;
        $parts = preg_split('/(?:^|[\r\n])(\d+)[ \t]+(\d+)[ \t]+obj\b/', $pdf, -1, PREG_SPLIT_DELIM_CAPTURE);

        for ($index = 1; $index + 2 < count($parts); $index += 3) {
            $key = $parts[$index].':'.$parts[$index + 1];
            $body = $parts[$index + 2];

            if (! preg_match('/\bstream(?:\r\n|\n|\r)/', $body, $header, PREG_OFFSET_CAPTURE)) {
                $objects[$key] = strstr($body, 'endobj', true) ?: $body;

                continue;
            }

            [$marker, $offset] = $header[0];
            $dictionary = substr($body, 0, $offset);
            $objects[$key] = $dictionary;

            if ($remainingBytes <= 0 || preg_match('/\/Subtype\s*\/Image\b/', $dictionary)) {
                continue;
            }

            $stream = substr($body, $offset + strlen($marker));
            $streamEnd = strrpos($stream, 'endstream');
            if ($streamEnd === false || $streamEnd > self::MAX_STREAM_BYTES) {
                continue;
            }

            $stream = substr($stream, 0, $streamEnd);
            $limit = min(self::MAX_STREAM_BYTES, $remainingBytes);
            $decoded = $this->decodeStream($stream, $dictionary, $limit);

            if ($decoded !== false && strlen($decoded) <= $limit) {
                $streams[$key] = $decoded;
                $remainingBytes -= strlen($decoded);
            }
        }

        // Unpack PDF 1.5+ compressed Object Streams (/Type /ObjStm) used by Word/Chrome/LibreOffice.
        $this->unpackObjectStreams($objects, $streams);

        $globalFontMaps = $this->buildGlobalFontMaps($objects, $streams);
        $pageOutputs = [];
        $consumedStreams = [];

        // Prefer page-ordered extraction (capped at MAX_PAGES for speed on large portfolios) so per-page font maps never collide.
        $pagesProcessed = 0;
        foreach ($objects as $objKey => $dict) {
            if (! preg_match('/\/Type\s*\/Page\b(?!s)/', $dict)) {
                continue;
            }
            if ($pagesProcessed >= self::MAX_PAGES) {
                break;
            }
            $pagesProcessed++;

            $pageFonts = $this->extractFontMapsWithInheritance($dict, $objects, $streams) + $globalFontMaps;
            $contentRefs = $this->resolveContentStreamKeys($dict, $objects);

            $combined = '';
            foreach ($contentRefs as $refKey) {
                if (isset($streams[$refKey])) {
                    $combined .= "\n".$streams[$refKey];
                    $consumedStreams[$refKey] = true;
                }
            }

            // Also include any Form XObjects (recursively up to depth 3) referenced by this page.
            $visitedForms = [];
            $formStreams = $this->resolveFormXObjects($dict, $objects, $streams, $pageFonts, $visitedForms, 0);
            foreach ($formStreams as $formKey => $formText) {
                $consumedStreams[$formKey] = true;
                if ($formText !== '') {
                    $pageOutputs[] = $formText;
                }
            }

            if ($combined !== '' && str_contains($combined, 'BT') && preg_match('/\bBT\b/', $combined)) {
                $pageText = $this->readTextOperators($combined, $pageFonts);
                if ($pageText !== '') {
                    $pageOutputs[] = $pageText;
                }
            }
        }

        // Fallback whenever page-tree traversal produced no text (e.g., indirect /ObjStm pages or non-standard streams).
        if ($pageOutputs === []) {
            foreach ($streams as $key => $stream) {
                if (isset($consumedStreams[$key])) {
                    continue;
                }
                if (str_contains($stream, 'BT') && preg_match('/\bBT\b/', $stream)) {
                    $streamFonts = $this->extractFontMapsFromResourceOwner($objects[$key] ?? '', $objects, $streams) + $globalFontMaps;
                    $chunk = $this->readTextOperators($stream, $streamFonts);
                    if ($chunk !== '') {
                        $pageOutputs[] = $chunk;
                    }
                }
            }
        }

        return trim(implode("\n", $pageOutputs));
    }

    private function decodeStream(string $stream, string $dictionary, int $limit): string|false
    {
        $filters = [];
        if (preg_match('/\/Filter\s*\[([^\]]+)\]/s', $dictionary, $arr)) {
            preg_match_all('/\/([A-Za-z0-9]+)/', $arr[1], $names);
            $filters = $names[1];
        } elseif (preg_match('/\/Filter\s*\/([A-Za-z0-9]+)/', $dictionary, $single)) {
            $filters = [$single[1]];
        }

        if ($filters === []) {
            return $stream;
        }

        $data = $stream;
        foreach ($filters as $filter) {
            $data = match ($filter) {
                'FlateDecode', 'Fl' => $this->inflateStream($data, $limit),
                'ASCIIHexDecode', 'AHx' => $this->decodeAsciiHex($data),
                'ASCII85Decode', 'A85' => $this->decodeAscii85($data),
                default => false,
            };
            if ($data === false || strlen($data) > $limit) {
                return false;
            }
        }

        // Apply PNG predictor unfiltering if specified in /DecodeParms (common in Word/Chrome PDF 1.5+ ObjStm).
        if (preg_match('/\/Predictor\s+(\d+)/', $dictionary, $predMatch)) {
            $predictor = (int) $predMatch[1];
            if ($predictor >= 10 && $predictor <= 15) {
                $columns = preg_match('/\/Columns\s+(\d+)/', $dictionary, $colMatch) ? max(1, (int) $colMatch[1]) : 1;
                $data = $this->unfilterPngPredictor($data, $columns);
            }
        }

        return $data;
    }

    private function decodeAsciiHex(string $data): string|false
    {
        $end = strpos($data, '>');
        if ($end !== false) {
            $data = substr($data, 0, $end);
        }
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', $data) ?? '';
        if ($hex === '') {
            return '';
        }
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }

        return hex2bin($hex);
    }

    private function decodeAscii85(string $data): string|false
    {
        $end = strpos($data, '~>');
        if ($end !== false) {
            $data = substr($data, 0, $end);
        }
        $data = preg_replace('/\s+/', '', $data) ?? '';
        $output = '';
        $chunk = [];
        $len = strlen($data);

        for ($i = 0; $i < $len; $i++) {
            $ch = $data[$i];
            if ($ch === 'z' && $chunk === []) {
                $output .= "\0\0\0\0";

                continue;
            }
            $ord = ord($ch);
            if ($ord < 33 || $ord > 117) {
                return false;
            }
            $chunk[] = $ord - 33;
            if (count($chunk) === 5) {
                $val = (((($chunk[0] * 85 + $chunk[1]) * 85 + $chunk[2]) * 85 + $chunk[3]) * 85) + $chunk[4];
                $output .= pack('N', $val);
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $origCount = count($chunk);
            while (count($chunk) < 5) {
                $chunk[] = 84;
            }
            $val = (((($chunk[0] * 85 + $chunk[1]) * 85 + $chunk[2]) * 85 + $chunk[3]) * 85) + $chunk[4];
            $output .= substr(pack('N', $val), 0, $origCount - 1);
        }

        return $output;
    }

    private function unfilterPngPredictor(string $data, int $columns): string
    {
        $rowLen = $columns + 1;
        $total = strlen($data);
        if ($rowLen <= 1 || $total < $rowLen) {
            return $data;
        }

        $out = '';
        $prev = array_fill(0, $columns, 0);
        for ($offset = 0; $offset + $rowLen <= $total; $offset += $rowLen) {
            $type = ord($data[$offset]);
            $curr = [];
            for ($c = 0; $c < $columns; $c++) {
                $raw = ord($data[$offset + 1 + $c]);
                $left = $c > 0 ? $curr[$c - 1] : 0;
                $up = $prev[$c];
                $upLeft = $c > 0 ? $prev[$c - 1] : 0;

                $val = match ($type) {
                    1 => ($raw + $left) & 0xFF,
                    2 => ($raw + $up) & 0xFF,
                    3 => ($raw + intdiv($left + $up, 2)) & 0xFF,
                    4 => ($raw + $this->paethPredictor($left, $up, $upLeft)) & 0xFF,
                    default => $raw,
                };
                $curr[$c] = $val;
                $out .= chr($val);
            }
            $prev = $curr;
        }

        return $out;
    }

    private function paethPredictor(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }

        return $pb <= $pc ? $b : $c;
    }

    private function inflateStream(string $stream, int $limit): string|false
    {
        $candidates = [$stream, rtrim($stream, "\r\n"), trim($stream, "\r\n")];
        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }
            $decoded = @gzuncompress($candidate, $limit);
            if ($decoded !== false) {
                return $decoded;
            }
            $decoded = @gzinflate($candidate, $limit);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $objects
     * @param  array<string, string>  $streams
     */
    private function unpackObjectStreams(array &$objects, array $streams): void
    {
        foreach ($objects as $key => $dict) {
            if (! isset($streams[$key]) || ! preg_match('/\/Type\s*\/ObjStm\b/', $dict)) {
                continue;
            }
            if (! preg_match('/\/N\s+(\d+)/', $dict, $nMatch) || ! preg_match('/\/First\s+(\d+)/', $dict, $firstMatch)) {
                continue;
            }

            $count = (int) $nMatch[1];
            $first = (int) $firstMatch[1];
            $stream = $streams[$key];
            if ($first <= 0 || $first >= strlen($stream) || $count <= 0 || $count > 2000) {
                continue;
            }

            $header = trim(substr($stream, 0, $first));
            $nums = preg_split('/\s+/', $header) ?: [];
            $pairs = [];
            for ($i = 0; $i + 1 < count($nums) && count($pairs) < $count; $i += 2) {
                $pairs[] = [(int) $nums[$i], (int) $nums[$i + 1]];
            }

            $body = substr($stream, $first);
            $bodyLen = strlen($body);
            foreach ($pairs as $idx => [$objNum, $relOffset]) {
                $nextOffset = isset($pairs[$idx + 1]) ? $pairs[$idx + 1][1] : $bodyLen;
                if ($relOffset < 0 || $nextOffset < $relOffset || $relOffset >= $bodyLen) {
                    continue;
                }
                $objKey = $objNum.':0';
                if (! isset($objects[$objKey])) {
                    $objects[$objKey] = trim(substr($body, $relOffset, $nextOffset - $relOffset));
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $objects
     * @return list<string>
     */
    private function resolveContentStreamKeys(string $pageDict, array $objects): array
    {
        if (preg_match('/\/Contents\s+(\d+)\s+(\d+)\s+R\b/', $pageDict, $single)) {
            $key = $single[1].':'.$single[2];
            $target = $objects[$key] ?? '';
            if (preg_match('/^\s*\[(.*?)\]\s*$/s', $target, $arr)) {
                return $this->extractObjectRefs($arr[1]);
            }

            return [$key];
        }

        if (preg_match('/\/Contents\s*\[(.*?)\]/s', $pageDict, $arrayMatch)) {
            return $this->extractObjectRefs($arrayMatch[1]);
        }

        return [];
    }

    /**
     * @param  array<string, string>  $objects
     * @param  array<string, string>  $streams
     * @param  array<string, array<string, string>>  $inheritedFonts
     * @param  array<string, bool>  $visited
     * @return array<string, string>
     */
    private function resolveFormXObjects(
        string $ownerDict,
        array $objects,
        array $streams,
        array $inheritedFonts = [],
        array &$visited = [],
        int $depth = 0
    ): array {
        if ($depth >= 3) {
            return [];
        }

        $resources = $this->resolveResourcesDict($ownerDict, $objects);
        if ($resources === '') {
            return [];
        }

        $xobjBlock = $this->extractSubDict($resources, 'XObject', $objects);
        if ($xobjBlock === '') {
            return [];
        }

        $results = [];
        preg_match_all('/\/[^\s\/<>()\[\]]+\s+(\d+)\s+(\d+)\s+R\b/', $xobjBlock, $refs, PREG_SET_ORDER);
        foreach ($refs as [, $num, $gen]) {
            $key = $num.':'.$gen;
            if (isset($visited[$key])) {
                continue;
            }
            $visited[$key] = true;

            $dict = $objects[$key] ?? '';
            if (! preg_match('/\/Subtype\s*\/Form\b/', $dict) || ! isset($streams[$key])) {
                continue;
            }

            $fonts = $this->extractFontMapsFromResourceOwner($dict, $objects, $streams) + $inheritedFonts;
            if (str_contains($streams[$key], 'BT') && preg_match('/\bBT\b/', $streams[$key])) {
                $results[$key] = $this->readTextOperators($streams[$key], $fonts);
            }

            foreach ($this->resolveFormXObjects($dict, $objects, $streams, $fonts, $visited, $depth + 1) as $nestedKey => $nestedText) {
                $results[$nestedKey] = $nestedText;
            }
        }

        return $results;
    }

    /**
     * Resolve font maps from a page and inherit any /Resources defined on parent /Pages nodes.
     *
     * @param  array<string, string>  $objects
     * @param  array<string, string>  $streams
     * @return array<string, array<string, string>>
     */
    private function extractFontMapsWithInheritance(string $pageDict, array $objects, array $streams): array
    {
        $maps = $this->extractFontMapsFromResourceOwner($pageDict, $objects, $streams);
        $current = $pageDict;
        $seen = [];
        for ($hop = 0; $hop < 5; $hop++) {
            if (! preg_match('/\/Parent\s+(\d+)\s+(\d+)\s+R\b/', $current, $parentRef)) {
                break;
            }
            $parentKey = $parentRef[1].':'.$parentRef[2];
            if (isset($seen[$parentKey]) || ! isset($objects[$parentKey])) {
                break;
            }
            $seen[$parentKey] = true;
            $current = $objects[$parentKey];
            $maps += $this->extractFontMapsFromResourceOwner($current, $objects, $streams);
        }

        return $maps;
    }

    /** @return list<string> */
    private function extractObjectRefs(string $fragment): array
    {
        preg_match_all('/(\d+)\s+(\d+)\s+R\b/', $fragment, $matches, PREG_SET_ORDER);
        $keys = [];
        foreach ($matches as [, $num, $gen]) {
            $keys[] = $num.':'.$gen;
        }

        return $keys;
    }

    /**
     * @param  array<string, string>  $objects
     */
    private function resolveResourcesDict(string $ownerDict, array $objects): string
    {
        if (preg_match('/\/Resources\s+(\d+)\s+(\d+)\s+R\b/', $ownerDict, $ref)) {
            return $objects[$ref[1].':'.$ref[2]] ?? '';
        }

        return $this->extractSubDict($ownerDict, 'Resources', $objects);
    }

    /**
     * Extract a balanced << ... >> sub-dictionary or resolve an indirect reference for a PDF key.
     *
     * @param  array<string, string>  $objects
     */
    private function extractSubDict(string $dict, string $keyName, array $objects): string
    {
        if (preg_match('/\/'.preg_quote($keyName, '/').'\s+(\d+)\s+(\d+)\s+R\b/', $dict, $ref)) {
            return $objects[$ref[1].':'.$ref[2]] ?? '';
        }

        if (! preg_match('/\/'.preg_quote($keyName, '/').'\s*<</', $dict, $match, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        $start = $match[0][1] + strlen($match[0][0]) - 2;
        $depth = 0;
        $len = strlen($dict);
        for ($i = $start; $i < $len - 1; $i++) {
            if ($dict[$i] === '<' && $dict[$i + 1] === '<') {
                $depth++;
                $i++;
            } elseif ($dict[$i] === '>' && $dict[$i + 1] === '>') {
                $depth--;
                $i++;
                if ($depth === 0) {
                    return substr($dict, $start + 2, $i - $start - 3);
                }
            }
        }

        return '';
    }

    /**
     * @param  array<string, string>  $objects
     * @param  array<string, string>  $streams
     * @return array<string, array<string, string>>
     */
    private function extractFontMapsFromResourceOwner(string $ownerDict, array $objects, array $streams): array
    {
        $resources = $this->resolveResourcesDict($ownerDict, $objects);
        if ($resources === '') {
            return [];
        }

        $fontBlock = $this->extractSubDict($resources, 'Font', $objects);
        if ($fontBlock === '') {
            return [];
        }

        $maps = [];
        preg_match_all('/\/([^\s\/<>()\[\]]+)\s+(\d+)\s+(\d+)\s+R\b/', $fontBlock, $references, PREG_SET_ORDER);
        foreach ($references as [, $name, $objectNumber, $generation]) {
            $font = $objects[$objectNumber.':'.$generation] ?? '';
            if (preg_match('/\/ToUnicode\s+(\d+)\s+(\d+)\s+R\b/', $font, $reference)) {
                $stream = $streams[$reference[1].':'.$reference[2]] ?? '';
                if ($stream !== '') {
                    $maps[$name] = $this->readUnicodeMap($stream);
                }
            } elseif (preg_match('/\/DescendantFonts\s*\[\s*(\d+)\s+(\d+)\s+R/', $font, $descRef)) {
                $descFont = $objects[$descRef[1].':'.$descRef[2]] ?? '';
                if (preg_match('/\/ToUnicode\s+(\d+)\s+(\d+)\s+R\b/', $descFont, $descUnicode)) {
                    $stream = $streams[$descUnicode[1].':'.$descUnicode[2]] ?? '';
                    if ($stream !== '') {
                        $maps[$name] = $this->readUnicodeMap($stream);
                    }
                }
            }
        }

        return $maps;
    }

    /**
     * @param  array<string, string>  $objects
     * @param  array<string, string>  $streams
     * @return array<string, array<string, string>>
     */
    private function buildGlobalFontMaps(array $objects, array $streams): array
    {
        $fontReferences = [];
        foreach ($objects as $object) {
            $fontBlock = $this->extractSubDict($object, 'Font', $objects);
            if ($fontBlock === '') {
                continue;
            }

            preg_match_all('/\/([^\s\/<>()\[\]]+)\s+(\d+)\s+(\d+)\s+R\b/', $fontBlock, $references, PREG_SET_ORDER);
            foreach ($references as [, $name, $objectNumber, $generation]) {
                $fontReferences[$name][$objectNumber.':'.$generation] = true;
            }
        }

        $maps = [];
        foreach ($fontReferences as $name => $references) {
            if (count($references) !== 1) {
                continue;
            }

            $font = $objects[array_key_first($references)] ?? '';
            if (preg_match('/\/ToUnicode\s+(\d+)\s+(\d+)\s+R\b/', $font, $reference)) {
                $stream = $streams[$reference[1].':'.$reference[2]] ?? '';
                if ($stream !== '') {
                    $maps[$name] = $this->readUnicodeMap($stream);
                }
            }
        }

        return $maps;
    }

    /** @return array<string, string> */
    private function readUnicodeMap(string $stream): array
    {
        $map = [];
        preg_match_all('/begin(bfchar|bfrange)(.*?)end\1/s', $stream, $sections, PREG_SET_ORDER);
        foreach ($sections as [, $type, $body]) {
            $pattern = $type === 'bfchar'
                ? '/<([\da-f]{2,8})>\s*<([\da-f]{4,32})>/i'
                : '/<([\da-f]{2,8})>\s*<([\da-f]{2,8})>\s*(?:<([\da-f]{4,8})>|\[([^\]]*)\])/i';
            preg_match_all($pattern, $body, $entries, PREG_SET_ORDER);
            foreach ($entries as $entry) {
                if (count($map) >= 16384) {
                    return $map;
                }

                if ($type === 'bfchar') {
                    $map['#'.strtoupper($entry[1])] = $this->decodeUtf16($entry[2]);

                    continue;
                }

                $start = hexdec($entry[1]);
                $last = min(hexdec($entry[2]), $start + 2048);
                $width = strlen($entry[1]);
                $destinations = [];
                if (isset($entry[4])) {
                    preg_match_all('/<([\da-f]{4,32})>/i', $entry[4], $destinations);
                }
                for ($code = $start; $code <= $last; $code++) {
                    $hex = isset($entry[4])
                        ? ($destinations[1][$code - $start] ?? '')
                        : sprintf('%0'.strlen($entry[3]).'X', hexdec($entry[3]) + $code - $start);
                    $map['#'.sprintf('%0'.$width.'X', $code)] = $this->decodeUtf16($hex);
                }
            }
        }

        return $map;
    }

    private function decodeUtf16(string $hex): string
    {
        return strlen($hex) % 4 === 0 ? mb_convert_encoding(hex2bin($hex), 'UTF-8', 'UTF-16BE') : '';
    }

    /**
     * Coordinate-aware PDF text extraction with CTM/Tm matrix tracking and automatic two-column layout handling.
     *
     * @param  array<string, array<string, string>>  $fontMaps
     */
    private function readTextOperators(string $stream, array $fontMaps): string
    {
        $glyph = <<<'REGEX'
        \((?:\\[\s\S]|[^\\()])*\)|<[0-9A-Fa-f\s]+>
        REGEX;
        $number = '[-+]?(?:\d+(?:\.\d*)?|\.\d+)';
        $pattern = '~(?<gstate>\b[qQ]\b)'
            .'|(?<cma>'.$number.')\s+(?<cmb>'.$number.')\s+(?<cmc>'.$number.')\s+(?<cmd>'.$number.')\s+(?<cme>'.$number.')\s+(?<cmf>'.$number.')\s+cm\b'
            .'|(?<font>/[^\s/<>\[\]()]+)\s+(?<fsize>'.$number.')\s+Tf\b'
            .'|(?<leading>'.$number.')\s+TL\b'
            .'|(?<tstar>T\*)'
            .'|(?<tdx>'.$number.')\s+(?<tdy>'.$number.')\s+(?<tdop>T[Dd])\b'
            .'|(?<tma>'.$number.')\s+(?<tmb>'.$number.')\s+(?<tmc>'.$number.')\s+(?<tmd>'.$number.')\s+(?<tmx>'.$number.')\s+(?<tmy>'.$number.')\s+Tm\b'
            .'|(?<block>\b(?:BT|ET)\b)'
            .'|(?<single>'.$glyph.')\s*(?<show>Tj\b|\'|\x22)'
            .'|\[(?<array>(?:(?:'.$glyph.'|'.$number.')\s*)+)\]\s*TJ\b~';

        $ctm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        /** @var list<array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}> $ctmStack */
        $ctmStack = [];
        $tlm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $font = '';
        $fontSize = 11.0;
        $leading = 14.0;
        $cursorOffsetX = 0.0;
        $hasPosition = false;
        $insideText = false;
        $offset = 0;
        $seq = 0;

        /** @var list<array{x: float, y: float, text: string, size: float, seq: int}> $runs */
        $runs = [];

        while (preg_match($pattern, $stream, $token, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset)) {
            $offset = $token[0][1] + strlen($token[0][0]);

            if ($token['gstate'][0] !== null) {
                if ($token['gstate'][0] === 'q') {
                    if (count($ctmStack) < 64) {
                        $ctmStack[] = $ctm;
                    }
                } elseif ($ctmStack !== []) {
                    $ctm = array_pop($ctmStack);
                }

                continue;
            }

            if ($token['cma'][0] !== null) {
                $m = [
                    (float) $token['cma'][0],
                    (float) $token['cmb'][0],
                    (float) $token['cmc'][0],
                    (float) $token['cmd'][0],
                    (float) $token['cme'][0],
                    (float) $token['cmf'][0],
                ];
                $ctm = $this->multiplyMatrix($m, $ctm);

                continue;
            }

            if ($token['block'][0] !== null) {
                $insideText = $token['block'][0] === 'BT';
                if ($insideText) {
                    $tlm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                    $cursorOffsetX = 0.0;
                }

                continue;
            }

            // Allow Tf font selection both before and inside BT...ET blocks (many Word/Chrome PDFs set Tf before BT).
            if ($token['font'][0] !== null) {
                $font = substr($token['font'][0], 1);
                $fontSize = abs((float) $token['fsize'][0]) ?: 11.0;

                continue;
            }

            if (! $insideText) {
                continue;
            }

            if ($token['leading'][0] !== null) {
                $leading = abs((float) $token['leading'][0]) ?: 14.0;

                continue;
            }

            if ($token['tmx'][0] !== null) {
                $tlm = [
                    (float) $token['tma'][0],
                    (float) $token['tmb'][0],
                    (float) $token['tmc'][0],
                    (float) $token['tmd'][0],
                    (float) $token['tmx'][0],
                    (float) $token['tmy'][0],
                ];
                $cursorOffsetX = 0.0;
                $hasPosition = true;

                continue;
            }

            if ($token['tdx'][0] !== null) {
                $dx = (float) $token['tdx'][0];
                $dy = (float) $token['tdy'][0];
                if ($token['tdop'][0] === 'TD') {
                    $leading = abs($dy) ?: $leading;
                }
                $tlm[4] = $tlm[0] * $dx + $tlm[2] * $dy + $tlm[4];
                $tlm[5] = $tlm[1] * $dx + $tlm[3] * $dy + $tlm[5];
                $cursorOffsetX = 0.0;
                $hasPosition = true;

                continue;
            }

            if ($token['tstar'][0] !== null) {
                $tlm[4] = $tlm[2] * (-$leading) + $tlm[4];
                $tlm[5] = $tlm[3] * (-$leading) + $tlm[5];
                $cursorOffsetX = 0.0;

                continue;
            }

            $chunk = '';
            if ($token['single'][0] !== null) {
                if ($token['show'][0] !== 'Tj') {
                    $tlm[4] = $tlm[2] * (-$leading) + $tlm[4];
                    $tlm[5] = $tlm[3] * (-$leading) + $tlm[5];
                    $cursorOffsetX = 0.0;
                }
                $chunk = $this->decodeGlyphs($token['single'][0], $fontMaps[$font] ?? []);
            } elseif ($token['array'][0] !== null) {
                preg_match_all('~'.$glyph.'|'.$number.'~', $token['array'][0], $parts);
                foreach ($parts[0] as $part) {
                    $chunk .= is_numeric($part)
                        ? ((float) $part <= -200 ? ' ' : '')
                        : $this->decodeGlyphs($part, $fontMaps[$font] ?? []);
                }
            }

            if ($chunk !== '') {
                $combined = $this->multiplyMatrix($tlm, $ctm);
                $effectiveSize = max(4.0, $fontSize * hypot($combined[2], $combined[3]));
                $pageX = $combined[4] + $cursorOffsetX;
                $pageY = $combined[5];

                $runs[] = [
                    'x' => $pageX,
                    'y' => $pageY,
                    'text' => $chunk,
                    'size' => $effectiveSize,
                    'seq' => $seq++,
                ];
                $cursorOffsetX += $this->estimateRunWidth($chunk, $effectiveSize);
            }
        }

        if ($runs === []) {
            return '';
        }

        if (! $hasPosition) {
            return implode("\n", array_column($runs, 'text'));
        }

        return $this->assembleLayoutText($runs);
    }

    /**
     * Multiply two 2D PDF affine matrices (row-vector convention: p' = p * A * B).
     *
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $a
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $b
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    private function multiplyMatrix(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2],
            $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2],
            $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4],
            $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }

    private function estimateRunWidth(string $text, float $fontSize): float
    {
        $len = mb_strlen($text);
        if ($len === 0) {
            return 0.0;
        }

        // Estimate average glyph width accounting for uppercase/wide vs narrow characters.
        $upper = preg_match_all('/[A-ZMW@%]/', $text);
        $narrow = preg_match_all('/[ijlItf1.,;:\'|!\(\)\[\]\s]/', $text);
        $regular = max(0, $len - $upper - $narrow);

        return max(1.0, ($upper * 0.66 + $regular * 0.54 + $narrow * 0.30) * $fontSize);
    }

    /**
     * Reconstruct reading order, splitting two-column resumes cleanly so sidebar and main content do not merge.
     *
     * @param  list<array{x: float, y: float, text: string, size: float, seq: int}>  $runs
     */
    private function assembleLayoutText(array $runs): string
    {
        $splitX = $this->detectColumnSplit($runs);

        if ($splitX === null) {
            return $this->assembleSingleColumn($runs);
        }

        // Separate top full-width header (above the highest row that has both columns), then left col, then right col.
        $leftRuns = [];
        $rightRuns = [];
        foreach ($runs as $run) {
            if ($run['x'] < $splitX) {
                $leftRuns[] = $run;
            } else {
                $rightRuns[] = $run;
            }
        }

        $maxRightY = max(array_column($rightRuns, 'y'));
        $maxLeftY = max(array_column($leftRuns, 'y'));
        $colStartY = min($maxLeftY, $maxRightY) + 18.0;

        $headerRuns = [];
        $col1Runs = [];
        $col2Runs = [];

        foreach ($runs as $run) {
            if ($run['y'] > $colStartY) {
                $headerRuns[] = $run;
            } elseif ($run['x'] < $splitX) {
                $col1Runs[] = $run;
            } else {
                $col2Runs[] = $run;
            }
        }

        // Order the main column (typically wider or containing larger heading font) before or cleanly alongside sidebar.
        $col1MaxSize = $col1Runs !== [] ? max(array_column($col1Runs, 'size')) : 0.0;
        $col2MaxSize = $col2Runs !== [] ? max(array_column($col2Runs, 'size')) : 0.0;

        $sections = [];
        if ($headerRuns !== []) {
            $sections[] = $this->assembleSingleColumn($headerRuns);
        }

        if ($col2MaxSize > $col1MaxSize + 1.5) {
            if ($col2Runs !== []) {
                $sections[] = $this->assembleSingleColumn($col2Runs);
            }
            if ($col1Runs !== []) {
                $sections[] = $this->assembleSingleColumn($col1Runs);
            }
        } else {
            if ($col1Runs !== []) {
                $sections[] = $this->assembleSingleColumn($col1Runs);
            }
            if ($col2Runs !== []) {
                $sections[] = $this->assembleSingleColumn($col2Runs);
            }
        }

        return implode("\n", array_filter($sections, fn (string $s): bool => $s !== ''));
    }

    /**
     * Detect a clear two-column vertical split when multiple rows contain distinct left and right blocks.
     *
     * @param  list<array{x: float, y: float, text: string, size: float, seq: int}>  $runs
     */
    private function detectColumnSplit(array $runs): ?float
    {
        if (count($runs) < 4) {
            return null;
        }

        // Group runs by approximate Y baseline to see if multiple rows have a wide horizontal gap.
        $rows = [];
        foreach ($runs as $run) {
            $bucket = (int) round($run['y'] / 4);
            $rows[$bucket][] = $run;
        }

        $gapMidpoints = [];
        $dateMarginRows = 0;
        foreach ($rows as $rowRuns) {
            if (count($rowRuns) < 2) {
                continue;
            }
            usort($rowRuns, fn (array $a, array $b): int => $a['x'] <=> $b['x']);
            for ($i = 0; $i + 1 < count($rowRuns); $i++) {
                $left = $rowRuns[$i];
                $right = $rowRuns[$i + 1];
                $leftEnd = $left['x'] + $this->estimateRunWidth($left['text'], $left['size']);
                $gap = $right['x'] - $leftEnd;
                // A true column gutter is wide and starts well into the page (e.g., x >= 150pt).
                if ($gap >= 36.0 && $right['x'] >= 150.0 && $left['x'] <= 260.0) {
                    $rightText = $this->assembleSingleColumn(array_slice($rowRuns, $i + 1));
                    if (preg_match('/^'.self::EMPLOYMENT_DATE_RANGE.'$/iu', $rightText)) {
                        $dateMarginRows++;
                        break;
                    }
                    $gapMidpoints[] = ($leftEnd + $right['x']) / 2.0;
                    break;
                }
            }
        }

        if (count($gapMidpoints) < 2 || $dateMarginRows >= count($gapMidpoints)) {
            return null;
        }

        sort($gapMidpoints);
        $medianSplit = $gapMidpoints[(int) floor(count($gapMidpoints) / 2)];

        // Confirm both left and right sides have meaningful content (at least 2 runs each).
        $leftCount = 0;
        $rightCount = 0;
        foreach ($runs as $run) {
            if ($run['x'] < $medianSplit) {
                $leftCount++;
            } else {
                $rightCount++;
            }
        }

        return ($leftCount >= 2 && $rightCount >= 2) ? $medianSplit : null;
    }

    /**
     * Group runs into visual lines sorted top-to-bottom (descending Y), left-to-right (ascending X).
     *
     * @param  list<array{x: float, y: float, text: string, size: float, seq: int}>  $runs
     */
    private function assembleSingleColumn(array $runs): string
    {
        usort($runs, function (array $a, array $b): int {
            if (abs($a['y'] - $b['y']) > 3.0) {
                return $b['y'] <=> $a['y'];
            }
            if (abs($a['x'] - $b['x']) > 0.5) {
                return $a['x'] <=> $b['x'];
            }

            return $a['seq'] <=> $b['seq'];
        });

        $lines = [];
        $currentLine = '';
        $currentY = null;
        $prevEndX = null;

        foreach ($runs as $run) {
            if ($currentY === null || abs($run['y'] - $currentY) > 3.0) {
                if ($currentLine !== '') {
                    $lines[] = trim($currentLine);
                }
                $currentLine = $run['text'];
                $currentY = $run['y'];
                $prevEndX = $run['x'] + $this->estimateRunWidth($run['text'], $run['size']);

                continue;
            }

            $gap = $prevEndX !== null ? ($run['x'] - $prevEndX) : 0.0;
            $needsSpace = $gap > max(2.2, $run['size'] * 0.25)
                && ! str_ends_with($currentLine, ' ')
                && ! str_starts_with($run['text'], ' ');

            $currentLine .= ($needsSpace ? ' ' : '').$run['text'];
            $prevEndX = max($prevEndX ?? 0.0, $run['x'] + $this->estimateRunWidth($run['text'], $run['size']));
        }

        if ($currentLine !== '') {
            $lines[] = trim($currentLine);
        }

        return implode("\n", $lines);
    }

    /** @param  array<string, string>  $map */
    private function decodeGlyphs(string $token, array $map): string
    {
        $content = substr($token, 1, -1);
        if ($token[0] === '<') {
            $hex = preg_replace('/\s+/', '', $content);
            $bytes = hex2bin($hex.(strlen($hex) % 2 ? '0' : ''));
        } else {
            $bytes = preg_replace_callback('/\\\\([0-7]{1,3}|\r\n|[\s\S])/', fn (array $match): string => match ($match[1]) {
                'n', 'r' => "\n",
                't' => "\t",
                'b', 'f' => ' ',
                "\r\n", "\r", "\n" => '',
                default => strspn($match[1], '01234567') === strlen($match[1]) ? chr(octdec($match[1]) & 255) : $match[1],
            }, $content);
        }

        if ($map === []) {
            if (str_starts_with($bytes, "\xFE\xFF")) {
                return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
            }

            // Detect un-BOMmed UTF-16BE ASCII strings (<0041006B0073...>) emitted by Canva/Chrome/Skia.
            $len = strlen($bytes);
            if ($len >= 4 && $len % 2 === 0 && substr_count($bytes, "\x00") >= intdiv($len, 4)) {
                return mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
            }

            return mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }

        $hex = strtoupper(bin2hex($bytes));
        $text = '';
        for ($offset = 0, $length = strlen($hex); $offset < $length;) {
            for ($width = min(8, $length - $offset); $width >= 2; $width -= 2) {
                $key = '#'.substr($hex, $offset, $width);
                if (isset($map[$key])) {
                    $text .= $map[$key];
                    $offset += $width;

                    continue 2;
                }
            }
            $byteVal = hexdec(substr($hex, $offset, 2));
            if ($byteVal >= 0x20 && $byteVal <= 0x7E) {
                $text .= chr($byteVal);
            }
            $offset += 2;
        }

        return $text;
    }
}
