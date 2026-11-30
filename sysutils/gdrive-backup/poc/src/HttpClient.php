<?php

namespace GDriveBackup\OAuth;

final class HttpResponse
{
    /** @var int */
    public $status;

    /** @var string */
    public $body;

    public function __construct(int $status, string $body)
    {
        $this->status = $status;
        $this->body = $body;
    }
}

/** HTTPS-only form transport with bounded time and response size. */
final class HttpClient
{
    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const REQUEST_TIMEOUT_SECONDS = 20;
    private const MAX_RESPONSE_BYTES = 65536;

    /** @var callable|null Test transport; never configured by the CLI. */
    private $transport;

    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport;
    }

    public function postForm(string $url, array $fields): HttpResponse
    {
        $parsed = parse_url($url);
        if (!is_array($parsed) || ($parsed['scheme'] ?? '') !== 'https' || ($parsed['host'] ?? '') !== 'oauth2.googleapis.com') {
            throw new OAuthException('Refusing to send OAuth data to an unapproved endpoint.');
        }

        if ($this->transport !== null) {
            try {
                $response = call_user_func($this->transport, $url, $fields);
            } catch (\Throwable $error) {
                throw new OAuthException('Network request failed. Check DNS, connectivity, system time and TLS certificates.', 'network_error');
            }
            if ($response instanceof HttpResponse) {
                return $response;
            }
            if (is_array($response) && isset($response['status'], $response['body'])) {
                return new HttpResponse((int)$response['status'], (string)$response['body']);
            }
            throw new OAuthException('The HTTP transport returned an invalid response.', 'invalid_transport_response');
        }

        if (!function_exists('curl_init')) {
            throw new OAuthException('PHP cURL is required. Install or enable the PHP cURL extension.');
        }

        $curl = curl_init($url);
        if ($curl === false) {
            throw new OAuthException('Could not initialize the HTTPS request.', 'network_error');
        }
        $body = '';
        $tooLarge = false;
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT_SECONDS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);

        $result = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_errno($curl);
        curl_close($curl);

        if ($result === false) {
            if ($tooLarge) {
                throw new OAuthException('Google returned an oversized response. No response content was retained.', 'response_too_large');
            }
            throw new OAuthException(
                'Network request failed (transport error ' . $curlError . '). Check DNS, connectivity, system time and TLS certificates.',
                'network_error'
            );
        }

        return new HttpResponse($status, $body);
    }
}
