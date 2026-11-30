<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;

/**
 * Lightweight zero-dependency S3-compatible Flysystem v3 adapter using AWS Signature V4.
 * Supports Cloudflare R2, AWS S3, Backblaze B2, DigitalOcean Spaces, and Wasabi on shared hosting.
 */
class S3CompatibleFlysystemAdapter implements FilesystemAdapter
{
    private string $accessKey;

    private string $secretKey;

    private string $region;

    private string $bucket;

    private string $endpoint;

    private bool $usePathStyle;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $this->accessKey = trim((string) ($config['key'] ?? ''));
        $this->secretKey = trim((string) ($config['secret'] ?? ''));
        $this->region = trim((string) ($config['region'] ?? 'auto')) ?: 'auto';
        $this->bucket = trim((string) ($config['bucket'] ?? ''));
        $rawEndpoint = trim((string) ($config['endpoint'] ?? ''));
        $this->endpoint = rtrim($rawEndpoint !== '' ? $rawEndpoint : "https://s3.{$this->region}.amazonaws.com", '/');
        $this->usePathStyle = filter_var($config['use_path_style_endpoint'] ?? true, FILTER_VALIDATE_BOOLEAN);
    }

    public function fileExists(string $path): bool
    {
        try {
            $response = $this->sendSignedRequest('HEAD', $path);

            return $response->status() === 200;
        } catch (\Throwable $e) {
            throw UnableToCheckExistence::forLocation($path, $e);
        }
    }

    public function directoryExists(string $path): bool
    {
        return true;
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $mime = (string) $config->get('ContentType', 'application/octet-stream');
        $response = $this->sendSignedRequest('PUT', $path, $contents, ['Content-Type' => $mime]);

        if (! $response->successful()) {
            throw UnableToWriteFile::atLocation($path, "S3 HTTP {$response->status()}: ".$response->body());
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $body = is_resource($contents) ? (string) stream_get_contents($contents) : (string) $contents;
        $this->write($path, $body, $config);
    }

    public function read(string $path): string
    {
        $response = $this->sendSignedRequest('GET', $path);
        if (! $response->successful()) {
            throw UnableToReadFile::fromLocation($path, "S3 HTTP {$response->status()}");
        }

        return $response->body();
    }

    public function readStream(string $path)
    {
        $contents = $this->read($path);
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw UnableToReadFile::fromLocation($path, 'Unable to open temp stream.');
        }
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        $response = $this->sendSignedRequest('DELETE', $path);
        if (! in_array($response->status(), [200, 204, 404], true)) {
            throw UnableToDeleteFile::atLocation($path, "S3 HTTP {$response->status()}");
        }
    }

    public function deleteDirectory(string $path): void {}

    public function createDirectory(string $path, Config $config): void {}

    public function setVisibility(string $path, string $visibility): void {}

    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, null, 'private');
    }

    public function mimeType(string $path): FileAttributes
    {
        $response = $this->sendSignedRequest('HEAD', $path);
        if (! $response->successful()) {
            throw UnableToRetrieveMetadata::mimeType($path, "S3 HTTP {$response->status()}");
        }

        return new FileAttributes($path, null, null, null, $response->header('Content-Type') ?: 'application/octet-stream');
    }

    public function lastModified(string $path): FileAttributes
    {
        $response = $this->sendSignedRequest('HEAD', $path);
        if (! $response->successful()) {
            throw UnableToRetrieveMetadata::lastModified($path, "S3 HTTP {$response->status()}");
        }
        $ts = strtotime((string) $response->header('Last-Modified')) ?: time();

        return new FileAttributes($path, null, null, $ts);
    }

    public function fileSize(string $path): FileAttributes
    {
        $response = $this->sendSignedRequest('HEAD', $path);
        if (! $response->successful()) {
            throw UnableToRetrieveMetadata::fileSize($path, "S3 HTTP {$response->status()}");
        }

        return new FileAttributes($path, (int) $response->header('Content-Length'));
    }

    public function listContents(string $path, bool $deep): iterable
    {
        return [];
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->copy($source, $destination, $config);
        $this->delete($source);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $contents = $this->read($source);
        $this->write($destination, $contents, $config);
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function sendSignedRequest(string $method, string $path, string $payload = '', array $extraHeaders = []): Response
    {
        $encodedSegments = array_map('rawurlencode', array_filter(explode('/', ltrim($path, '/')), fn ($s) => $s !== ''));
        $encodedKey = implode('/', $encodedSegments);

        $parsed = parse_url($this->endpoint);
        $scheme = $parsed['scheme'] ?? 'https';
        $baseHost = $parsed['host'] ?? '';
        $port = isset($parsed['port']) ? ':'.$parsed['port'] : '';
        $basePath = isset($parsed['path']) ? rtrim($parsed['path'], '/') : '';

        if ($this->usePathStyle) {
            $hostHeader = $baseHost.$port;
            $canonicalUri = $basePath.'/'.rawurlencode($this->bucket).($encodedKey !== '' ? '/'.$encodedKey : '');
        } else {
            $hostHeader = $this->bucket.'.'.$baseHost.$port;
            $canonicalUri = $basePath.'/'.$encodedKey;
        }

        $url = "{$scheme}://{$hostHeader}{$canonicalUri}";
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $payloadHash = hash('sha256', $payload);

        $headersToSign = [
            'host' => $hostHeader,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        ksort($headersToSign);

        $canonicalHeaders = '';
        foreach ($headersToSign as $k => $v) {
            $canonicalHeaders .= strtolower($k).':'.trim($v)."\n";
        }
        $signedHeaders = implode(';', array_keys($headersToSign));

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            '',
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $credentialScope = "{$dateStamp}/{$this->region}/s3/aws4_request";
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4'.$this->secretKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authorization = "AWS4-HMAC-SHA256 Credential={$this->accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $requestHeaders = array_merge($extraHeaders, [
            'Host' => $hostHeader,
            'x-amz-date' => $amzDate,
            'x-amz-content-sha256' => $payloadHash,
            'Authorization' => $authorization,
        ]);

        $pending = Http::withHeaders($requestHeaders)->timeout(30);

        return match (strtoupper($method)) {
            'HEAD' => $pending->head($url),
            'GET' => $pending->get($url),
            'DELETE' => $pending->delete($url),
            default => $pending->withBody($payload, $extraHeaders['Content-Type'] ?? 'application/octet-stream')->send($method, $url),
        };
    }
}
