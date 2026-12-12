<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Exceptions\HttpException;

/**
 * Minimal HTTPS GET client (cURL, with a stream fallback) used to download
 * reference data. TLS certificate verification is always on; if the phone's
 * PHP build has no CA bundle, set reference.ca_bundle in the config.
 */
final class HttpClient
{
    private const USER_AGENT = 'AzurLaneCompanion/1.0 (self-hosted; reference-data sync)';

    private ?string $caBundle;

    public function __construct(Config $config)
    {
        $caBundle = $config->get('reference.ca_bundle');
        $this->caBundle = is_string($caBundle) && $caBundle !== '' ? $caBundle : null;
    }

    public function get(string $url, int $timeoutSeconds, int $maxBytes): string
    {
        if (!str_starts_with(strtolower($url), 'https://')) {
            throw new HttpException(500, 'insecure_url', 'Only HTTPS URLs may be downloaded.');
        }
        return function_exists('curl_init')
            ? $this->viaCurl($url, $timeoutSeconds, $maxBytes)
            : $this->viaStream($url, $timeoutSeconds, $maxBytes);
    }

    private function viaCurl(string $url, int $timeout, int $maxBytes): string
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new HttpException(502, 'download_failed', 'Could not initialise cURL.');
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static fn ($ch, $downTotal, $downNow): int => $downNow > $maxBytes ? 1 : 0,
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($this->caBundle !== null) {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }
        curl_setopt_array($handle, $options);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        curl_close($handle);

        if ($errno !== 0 || !is_string($body)) {
            $hint = '';
            if (in_array($errno, [60, 77], true)) {
                $hint = ' The PHP build has no usable CA certificates: set reference.ca_bundle in config.php, or upload the file instead.';
            } elseif ($errno === 42) {
                $hint = ' The file exceeds reference.max_download_bytes.';
            }
            throw new HttpException(502, 'download_failed', sprintf('Download failed (cURL error %d: %s).%s', $errno, $error, $hint));
        }
        if ($status !== 200) {
            throw new HttpException(502, 'download_failed', sprintf('Download failed: the server answered HTTP %d.', $status));
        }
        return $body;
    }

    private function viaStream(string $url, int $timeout, int $maxBytes): string
    {
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        if ($this->caBundle !== null) {
            $ssl['cafile'] = $this->caBundle;
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'user_agent' => self::USER_AGENT,
                'follow_location' => 1,
                'max_redirects' => 3,
                'ignore_errors' => true,
            ],
            'ssl' => $ssl,
        ]);

        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            $error = error_get_last()['message'] ?? 'unknown error';
            throw new HttpException(502, 'download_failed', 'Download failed: ' . $error);
        }
        $body = stream_get_contents($stream, $maxBytes + 1);
        $meta = stream_get_meta_data($stream);
        fclose($stream);

        $status = 0;
        foreach ((array) ($meta['wrapper_data'] ?? []) as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $m)) {
                $status = (int) $m[1]; // last status line wins (after redirects)
            }
        }
        if ($body === false || $status !== 200) {
            throw new HttpException(502, 'download_failed', sprintf('Download failed: the server answered HTTP %d.', $status));
        }
        if (strlen($body) > $maxBytes) {
            throw new HttpException(502, 'download_too_large', 'The downloaded file exceeds reference.max_download_bytes.');
        }
        return $body;
    }
}
