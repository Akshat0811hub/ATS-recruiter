<?php

namespace App\Services;

use RuntimeException;

/**
 * Pure-PHP PKWARE ZIP32 streaming writer (zero temp ZIP file, O(N) single-pass I/O, 1 open file handle at a time).
 * Eliminates 504 Gateway Timeout and RLIMIT_NOFILE crashes on shared hosting (Hostinger / LiteSpeed)
 * by flushing bytes immediately to php://output.
 */
class StreamingZipWriter
{
    /** @var resource */
    private $output;

    private int $offset = 0;

    /** @var array<int, string> */
    private array $centralDirectory = [];

    private int $entryCount = 0;

    private bool $finished = false;

    /**
     * @param  resource|null  $outputStream  Defaults to php://output
     */
    public function __construct($outputStream = null)
    {
        $stream = $outputStream ?? @fopen('php://output', 'wb');
        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to open ZIP output stream.');
        }
        $this->output = $stream;
    }

    /**
     * Resume appending to an already-started ZIP file stream across sequential HTTP requests.
     *
     * @param  resource  $outputStream
     * @param  array{offset: int, entry_count: int, central_directory_b64: array<int, string>}  $state
     */
    public static function resume($outputStream, array $state): self
    {
        $writer = new self($outputStream);
        $writer->offset = (int) ($state['offset'] ?? 0);
        $writer->entryCount = (int) ($state['entry_count'] ?? 0);
        $writer->centralDirectory = array_map(
            static fn (string $b64): string => base64_decode($b64, true) ?: '',
            is_array($state['central_directory_b64'] ?? null) ? $state['central_directory_b64'] : []
        );

        return $writer;
    }

    /**
     * Export internal ZIP offsets & central directory state so the next HTTP chunk can append in O(1).
     *
     * @return array{offset: int, entry_count: int, central_directory_b64: array<int, string>}
     */
    public function exportState(): array
    {
        return [
            'offset' => $this->offset,
            'entry_count' => $this->entryCount,
            'central_directory_b64' => array_map(
                static fn (string $entry): string => base64_encode($entry),
                $this->centralDirectory
            ),
        ];
    }

    /**
     * Add an in-memory string entry (uses DEFLATE compression when smaller, else STORE).
     */
    public function addFromString(string $entryName, string $data, ?int $timestamp = null): void
    {
        $name = $this->sanitizeEntryName($entryName);
        $uncompressedSize = strlen($data);
        $crc = crc32($data) & 0xFFFFFFFF;

        $method = 0; // STORE
        $payload = $data;
        if ($uncompressedSize > 64 && function_exists('gzdeflate')) {
            $deflated = @gzdeflate($data, 5);
            if ($deflated !== false && strlen($deflated) < $uncompressedSize) {
                $method = 8; // DEFLATE
                $payload = $deflated;
            }
        }

        $compressedSize = strlen($payload);
        $this->writeLocalHeaderAndTrack($name, $method, $crc, $compressedSize, $uncompressedSize, $timestamp ?? time());
        $this->writeOut($payload);
        $this->flushOut();
    }

    /**
     * Stream a file directly from disk in 64 KB chunks using STORE (method 0) or DEFLATE for small text files.
     */
    public function addFileFromPath(string $absPath, string $entryName, bool $compressIfSmall = false): bool
    {
        if (! is_file($absPath) || ! is_readable($absPath)) {
            return false;
        }

        $size = @filesize($absPath);
        if ($size === false) {
            return false;
        }

        $mtime = @filemtime($absPath) ?: time();

        // For small compressible text files (.sql, .json, .txt, .csv) <= 6 MB, deflate to shrink download size dramatically
        if ($compressIfSmall && $size <= 6 * 1024 * 1024 && function_exists('gzdeflate')) {
            $contents = @file_get_contents($absPath);
            if ($contents !== false) {
                $this->addFromString($entryName, $contents, $mtime);

                return true;
            }
        }

        $crcHex = @hash_file('crc32b', $absPath);
        if ($crcHex === false) {
            return false;
        }
        $crc = (int) hexdec($crcHex) & 0xFFFFFFFF;

        $handle = @fopen($absPath, 'rb');
        if (! is_resource($handle)) {
            return false;
        }

        $name = $this->sanitizeEntryName($entryName);
        $this->writeLocalHeaderAndTrack($name, 0, $crc, $size, $size, $mtime);

        try {
            while (! feof($handle)) {
                $chunk = fread($handle, 65536);
                if ($chunk === false) {
                    break;
                }
                if ($chunk !== '') {
                    $this->writeOut($chunk);
                }
            }
        } finally {
            fclose($handle);
        }

        $this->flushOut();

        return true;
    }

    /**
     * Write the ZIP Central Directory and End of Central Directory (EOCD) record.
     */
    public function finish(): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;

        $cdOffset = $this->offset;
        $cdData = implode('', $this->centralDirectory);
        $cdSize = strlen($cdData);

        $this->writeOut($cdData);

        // End of central directory record (PK\x05\x06)
        $eocd = pack(
            'VvvvvVVv',
            0x06054B50,
            0,
            0,
            $this->entryCount,
            $this->entryCount,
            $cdSize,
            $cdOffset,
            0
        );
        $this->writeOut($eocd);
        $this->flushOut();
    }

    private function writeLocalHeaderAndTrack(
        string $name,
        int $method,
        int $crc,
        int $compressedSize,
        int $uncompressedSize,
        int $timestamp
    ): void {
        [$dosTime, $dosDate] = $this->unixToDosDateTime($timestamp);
        $nameLen = strlen($name);
        $flags = 0x0800; // UTF-8 filename flag
        $entryOffset = $this->offset;

        // Local file header (PK\x03\x04)
        $localHeader = pack(
            'VvvvvvVVVvv',
            0x04034B50,
            20, // version needed to extract (2.0)
            $flags,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compressedSize,
            $uncompressedSize,
            $nameLen,
            0 // extra field length
        ).$name;

        $this->writeOut($localHeader);

        // Central directory file header (PK\x01\x02)
        $this->centralDirectory[] = pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014B50,
            20, // version made by
            20, // version needed
            $flags,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compressedSize,
            $uncompressedSize,
            $nameLen,
            0, // extra length
            0, // comment length
            0, // disk number start
            0, // internal attributes
            32, // external attributes (archive)
            $entryOffset
        ).$name;

        $this->entryCount++;
    }

    private function writeOut(string $bytes): void
    {
        $len = strlen($bytes);
        $written = 0;
        while ($written < $len) {
            $n = fwrite($this->output, $written === 0 ? $bytes : substr($bytes, $written));
            if ($n === false || $n === 0) {
                break;
            }
            $written += $n;
        }
        $this->offset += $written;
    }

    private function flushOut(): void
    {
        @fflush($this->output);
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        @flush();
    }

    private function sanitizeEntryName(string $name): string
    {
        return ltrim(str_replace('\\', '/', $name), '/');
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function unixToDosDateTime(int $timestamp): array
    {
        $dt = getdate($timestamp);
        $year = max(1980, (int) $dt['year']);
        $dosDate = (($year - 1980) << 9) | (((int) $dt['mon']) << 5) | ((int) $dt['mday']);
        $dosTime = (((int) $dt['hours']) << 11) | (((int) $dt['minutes']) << 5) | (((int) $dt['seconds']) >> 1);

        return [$dosTime, $dosDate];
    }
}
