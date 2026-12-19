<?php
namespace App\Client\Cliniko;

use App\Contracts\ApiClientInterface;
use App\Contracts\ClientResponse;

if (!defined('ABSPATH')) exit;

class Client implements ApiClientInterface
{
    private static ?self $instance = null;

    private string $authHeader;
    private string $baseUrl;

    private const FALLBACK_SHARD = 'au1';
    private const VALID_SHARD_PATTERN = '/\b\w{2}\d{1,2}\b/i';
    private const DEFAULT_REQUEST_TIMEOUT = 15.0;
    private const DEFAULT_RATE_LIMIT_WAIT = 3.0;
    private const BOOKING_RATE_LIMIT_WAIT = 30.0;

    /** Seconds this PHP request may still spend waiting for Cliniko's rate limit to reset. */
    private static float $rateLimitWait = self::DEFAULT_RATE_LIMIT_WAIT;

    private function __construct()
    {
        $apiKey = \wp_cliniko_get_secret_option('wp_cliniko_api_key');
        $this->authHeader = 'Basic ' . base64_encode($apiKey . ':');
        $this->baseUrl = $this->buildBaseUrlFromToken($apiKey);
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function buildBaseUrlFromToken(string $token): string
    {
        $parts = explode('-', $token);
        $shard = end($parts);

        if (!preg_match(self::VALID_SHARD_PATTERN, $shard)) {
            $shard = self::FALLBACK_SHARD;
        }

        return "https://api.{$shard}.cliniko.com/v1/";
    }

    /** Booking steps wait longer than page reads instead of failing on a Cliniko 429. */
    public static function allowBookingRateLimitWait(): void
    {
        self::$rateLimitWait = self::BOOKING_RATE_LIMIT_WAIT;
    }

    /**
     * Cliniko rejects a 429 request without processing it, so any method can be
     * repeated safely once the limit resets.
     *
     * @param callable():(array<string,mixed>|\WP_Error) $send
     * @return array<string,mixed>|\WP_Error
     */
    private function sendWithRateLimitRetry(callable $send)
    {
        while (true) {
            $response = $send();
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 429) {
                return $response;
            }

            $reset = (int) wp_remote_retrieve_header($response, 'x-ratelimit-reset');
            // Jitter keeps waiting requests from all resuming at the same instant.
            $wait = max(1, $reset - time()) + random_int(0, 1000) / 1000;
            if ($wait > self::$rateLimitWait) {
                return $response;
            }

            self::$rateLimitWait -= $wait;
            usleep((int) ($wait * 1000000));
        }
    }

    public function get(string $endpointOrUrl): ClientResponse
    {
        $url = str_starts_with($endpointOrUrl, 'http') ? $endpointOrUrl : $this->baseUrl . ltrim($endpointOrUrl, '/');

        $response = $this->sendWithRateLimitRetry(fn() => wp_remote_get($url, [
            'headers' => $this->getDefaultHeaders(),
            'timeout' => $this->requestTimeout(),
        ]));

        return $this->buildClientResponse($response);
    }

    public function post(string $endpoint, array $data): ClientResponse
    {
        $url = $this->baseUrl . ltrim($endpoint, '/');

        $response = $this->sendWithRateLimitRetry(fn() => wp_remote_post($url, [
            'headers' => array_merge($this->getDefaultHeaders(), [
                'Content-Type' => 'application/json'
            ]),
            'body' => json_encode($data),
            'timeout' => $this->requestTimeout(),
        ]));

        return $this->buildClientResponse($response);
    }

    public function put(string $endpoint, array $data): ClientResponse
    {
        $url = $this->baseUrl . ltrim($endpoint, '/');

        $response = $this->sendWithRateLimitRetry(fn() => wp_remote_request($url, [
            'method' => 'PUT',
            'headers' => array_merge($this->getDefaultHeaders(), [
                'Content-Type' => 'application/json'
            ]),
            'body' => json_encode($data),
            'timeout' => $this->requestTimeout(),
        ]));

        return $this->buildClientResponse($response);
    }

    public function patch(string $endpoint, array $data): ClientResponse
    {
        $url = $this->baseUrl . ltrim($endpoint, '/');

        $response = $this->sendWithRateLimitRetry(fn() => wp_remote_request($url, [
            'method' => 'PATCH',
            'headers' => array_merge($this->getDefaultHeaders(), [
                'Content-Type' => 'application/json'
            ]),
            'body' => json_encode($data),
            'timeout' => $this->requestTimeout(),
        ]));

        return $this->buildClientResponse($response);
    }

    public function delete(string $endpoint): ClientResponse
    {
        $url = $this->baseUrl . ltrim($endpoint, '/');

        $response = $this->sendWithRateLimitRetry(fn() => wp_remote_request($url, [
            'method' => 'DELETE',
            'headers' => $this->getDefaultHeaders(),
            'timeout' => $this->requestTimeout(),
        ]));

        if (is_wp_error($response)) {
            return new ClientResponse(null, $response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $data = $this->decodeBody($body);

        if ($status !== 204) {
            return new ClientResponse(
                $data,
                $this->formatHttpError($status, $data, $body),
                $status,
                $body
            );
        }

        return new ClientResponse(['deleted' => true], null, $status, $body);
    }

    private function getDefaultHeaders(): array
    {
        return [
            'Authorization' => $this->authHeader,
            'Accept' => 'application/json',
            'User-Agent' => self::userAgent(),
        ];
    }

    private static function userAgent(): string
    {
        $version = defined('WP_CLINIKO_PLUGIN_VERSION')
            ? (string) constant('WP_CLINIKO_PLUGIN_VERSION')
            : 'unknown';

        return 'WordPress-Cliniko-Stripe-Plugin/' . $version
            . ' (https://github.com/Pribm/wordpress-cliniko-stripe-plugin)';
    }

    private function requestTimeout(): float
    {
        $timeout = self::DEFAULT_REQUEST_TIMEOUT;

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('cliniko_http_timeout', $timeout);
            if (is_numeric($filtered)) {
                $timeout = (float) $filtered;
            }
        }

        return max(1.0, $timeout);
    }

    /**
     * @param array<string,mixed>|\WP_Error $response
     */
    private function buildClientResponse($response): ClientResponse
    {
        if (is_wp_error($response)) {
            return new ClientResponse(null, $response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $data = $this->decodeBody($body);

        if ($status < 200 || $status >= 300) {
            return new ClientResponse(
                $data,
                $this->formatHttpError($status, $data, $body),
                $status,
                $body
            );
        }

        return new ClientResponse($data, null, $status, $body);
    }

    private function decodeBody(string $body): ?array
    {
        if ($body === '') {
            return null;
        }

        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function formatHttpError(int $status, ?array $data, string $body): string
    {
        $parts = ["HTTP {$status}"];

        if (is_array($data)) {
            if (isset($data['message']) && is_string($data['message']) && $data['message'] !== '') {
                $parts[] = $data['message'];
            } elseif (isset($data['errors'])) {
                $encoded = json_encode($data['errors'], JSON_UNESCAPED_SLASHES);
                if (is_string($encoded)) {
                    $parts[] = $encoded;
                }
            }
        }

        return implode(' - ', $parts);
    }
}
