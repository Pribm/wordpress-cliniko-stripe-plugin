<?php

namespace App\Service;

use App\Support\ClientIp;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

class PublicRequestGuard
{
    public const ATTEMPT_TOKEN_HEADER = 'x-es-attempt-token';
    public const PATIENT_ACCESS_TOKEN_HEADER = 'x-es-patient-access-token';

    private BookingAttemptStore $store;
    private PatientAccessTokenService $patientAccessTokens;

    public function __construct(
        ?BookingAttemptStore $store = null,
        ?PatientAccessTokenService $patientAccessTokens = null
    )
    {
        $this->store = $store ?: new BookingAttemptStore();
        $this->patientAccessTokens = $patientAccessTokens ?: new PatientAccessTokenService();
    }

    public static function issueAttemptToken(): string
    {
        return self::randomToken(24);
    }

    public static function hashAttemptToken(string $token): string
    {
        return hash_hmac('sha256', $token, self::secret());
    }

    /**
     * Public preflight / token mint / legacy sensitive POSTs.
     *
     * @return bool|mixed
     */
    public function allowPublicMutation(WP_REST_Request $request)
    {
        if (in_array(rtrim((string) $request->get_route(), '/'), ['/v1/send-patient-form', '/v1/tyrohealth/charge'], true)) {
            return $this->deny('This legacy operation has been retired. Use the verified booking-attempt flow.', 410);
        }
        return $this->authorize($request, 'public-mutation', 40, 600);
    }

    /**
     * Booking creation. It has its own budget so price quotes cannot use it up.
     * The limit is per IP and must leave room for patients who share one.
     *
     * @return bool|mixed
     */
    public function allowBookingPreflight(WP_REST_Request $request)
    {
        return $this->authorize($request, 'booking-preflight', 150, 600);
    }

    /**
     * Return-pricing quotes, requested while the patient completes the form.
     *
     * @return bool|mixed
     */
    public function allowBookingQuote(WP_REST_Request $request)
    {
        return $this->authorize($request, 'booking-quote', 300, 600);
    }

    /**
     * Charge, confirm, finalize and status requests for one booking attempt.
     *
     * The secret token identifies the booking, so valid requests are limited
     * per attempt instead of per IP: other patients on the same network must
     * not block a booking that is already being paid. Status polling is counted
     * separately so it cannot block the finalize request.
     *
     * @return bool|mixed
     */
    public function allowAttemptMutation(WP_REST_Request $request)
    {
        if (!$this->isSameOriginOrMissing($request)) {
            return $this->deny('Forbidden origin.');
        }

        $denied = $this->validateAttemptToken($request);
        if ($denied !== null) {
            return $this->consumeRateLimit('attempt-invalid', 80, 600) ? $denied : $this->tooManyRequests(600);
        }

        $attemptId = trim((string) $this->readRequestValue($request, ['attempt_id'], []));
        $isStatus = str_ends_with(rtrim((string) $request->get_route(), '/'), '/booking-attempts/status');
        $allowed = $isStatus
            ? $this->consumeRateLimit('attempt-status', 600, 600, 'attempt:' . $attemptId)
            : $this->consumeRateLimit('attempt-mutation', 80, 600, 'attempt:' . $attemptId);

        return $allowed ? true : $this->tooManyRequests(600);
    }

    /**
     * Tyro SDK token minting. Every Tyro booking needs one, so this matches the
     * booking creation budget.
     *
     * @return bool|mixed
     */
    public function allowSdkToken(WP_REST_Request $request)
    {
        return $this->authorize($request, 'sdk-token', 150, 600);
    }

    /**
     * Public read-only booking metadata routes.
     *
     * @return bool|mixed
     */
    public function allowPublicRead(WP_REST_Request $request)
    {
        return $this->authorize($request, 'public-read', 600, 600);
    }

    /**
     * Calendar reads are served from a five-minute snapshot for repeated keys,
     * so give this read-only traffic its own higher per-IP budget. Cache misses
     * still receive a finite ceiling to protect Cliniko from abusive queries.
     *
     * @return bool|mixed
     */
    public function allowAvailabilityRead(WP_REST_Request $request)
    {
        return $this->authorize($request, 'availability-read', 1200, 600);
    }

    /**
     * Stateless patient-history link request route.
     *
     * @return bool|mixed
     */
    public function allowPatientAccessRequest(WP_REST_Request $request)
    {
        if (rtrim((string) $request->get_route(), '/') === '/v2/patient-access/request-status') return $this->deny('Cross-device patient access handoff has been retired. Use email code verification.', 410);
        if (!$this->isSameOriginOrMissing($request)) {
            return $this->deny('Forbidden origin.');
        }

        $route = rtrim((string) $request->get_route(), '/');
        if (substr($route, -23) === '/patient-access/request') {
            // The IP budget covers patients sharing a network and mistyped addresses.
            if (!$this->consumeRateLimit('patient-access-request', 60, 600)) {
                return $this->tooManyRequests(600);
            }

            // The strict limit follows the recipient, so nobody can be flooded
            // with codes or have theirs guessed through repeated challenges.
            $email = $request->get_param('email');
            $email = is_string($email) ? $this->patientAccessTokens->normalizeEmail($email) : '';
            if ($email !== '' && !$this->consumeRateLimit('patient-access-email', 5, 600, 'email:' . hash_hmac('sha256', $email, self::secret()))) {
                return $this->tooManyRequests(600, 'Several codes were already requested for this email address. Use the most recent one, or try again in %s.');
            }
        } elseif (substr($route, -22) === '/patient-access/verify') {
            if (!$this->consumeRateLimit('patient-access-verify', 150, 600)) {
                return $this->tooManyRequests(600);
            }

            // Each challenge also locks after three wrong codes.
            $challenge = $request->get_param('challenge_token');
            if (is_string($challenge) && trim($challenge) !== ''
                && !$this->consumeRateLimit('patient-access-challenge', 15, 600, 'challenge:' . trim($challenge))
            ) {
                return $this->tooManyRequests(600);
            }
        }

        return true;
    }

    /**
     * Stateless patient-history access routes.
     *
     * @return bool|mixed
     */
    public function allowPatientAccessRead(WP_REST_Request $request)
    {
        if (rtrim((string) $request->get_route(), '/') === '/v2/patient-access/request-complete') return $this->deny('Cross-device patient access handoff has been retired. Use email code verification.', 410);
        if (!$this->isSameOriginOrMissing($request)) {
            return $this->deny('Forbidden origin.');
        }

        $token = trim((string) $this->readRequestValue(
            $request,
            ['patient_access_token', 'access_token'],
            [self::PATIENT_ACCESS_TOKEN_HEADER]
        ));

        if ($token === '' || $this->patientAccessTokens->validate($token) === null) {
            return $this->deny('Invalid or expired patient access token.');
        }

        return true;
    }

    /** @return bool|mixed */
    public function allowRebookingRead(WP_REST_Request $request)
    {
        if (!$this->isSameOriginOrMissing($request)) {
            return $this->deny('Forbidden origin.');
        }

        $token = trim((string) $request->get_header(self::PATIENT_ACCESS_TOKEN_HEADER));
        if ($token === '' || $this->patientAccessTokens->validateRebookingAccess($token) === null) {
            return $this->deny('This booking link is invalid or has expired. Request a new code or continue with this booking.');
        }

        return true;
    }

    /**
     * Patient profile mutations use the same token and origin checks as reads.
     *
     * @return bool|mixed
     */
    public function allowPatientAccessMutation(WP_REST_Request $request)
    {
        return $this->allowPatientAccessRead($request);
    }

    /**
     * @return bool|mixed
     */
    private function authorize(WP_REST_Request $request, string $bucket, int $limit, int $windowSeconds)
    {
        if (!$this->isSameOriginOrMissing($request)) {
            return $this->deny('Forbidden origin.');
        }

        if (!$this->consumeRateLimit($bucket, $limit, $windowSeconds)) {
            return $this->tooManyRequests($windowSeconds);
        }

        return true;
    }

    /**
     * @return mixed|null Null when the attempt token is valid; otherwise the denial.
     */
    private function validateAttemptToken(WP_REST_Request $request)
    {
        $attemptId = trim((string) $this->readRequestValue($request, ['attempt_id'], []));
        $attemptToken = trim((string) $this->readRequestValue(
            $request,
            ['attempt_token'],
            [self::ATTEMPT_TOKEN_HEADER]
        ));

        if ($attemptId === '' || $attemptToken === '') {
            return $this->deny('Invalid booking attempt token.');
        }

        $attempt = $this->store->get($attemptId);
        if (!empty($attempt['api_namespace'])) return $this->deny('Use the API Access namespace for this managed attempt.');
        $storedHash = trim((string) ($attempt['attempt_token_hash'] ?? ''));
        if ($storedHash === '' || !hash_equals($storedHash, self::hashAttemptToken($attemptToken))) {
            return $this->deny('Invalid booking attempt token.');
        }

        return null;
    }

    private function isSameOriginOrMissing(WP_REST_Request $request): bool
    {
        $origin = trim((string) $this->readHeader($request, 'origin'));
        if ($origin !== '' && !$this->isAllowedOrigin($origin)) {
            return false;
        }

        $referer = trim((string) $this->readHeader($request, 'referer'));
        if ($referer !== '' && !$this->isAllowedOrigin($referer)) {
            return false;
        }

        return true;
    }

    private function isAllowedOrigin(string $url): bool
    {
        return hash_equals(self::siteOrigin(), self::normalizeOrigin($url));
    }

    /**
     * Fixed window: the key changes each window, so continued traffic cannot
     * keep extending an exhausted budget.
     */
    private function consumeRateLimit(string $bucket, int $limit, int $windowSeconds, ?string $identity = null): bool
    {
        // Same rule as ApiRateLimiter: local testing all comes from one address.
        // The environment type must never be local/development on a live site.
        if (function_exists('wp_get_environment_type') && in_array(wp_get_environment_type(), ['local', 'development'], true)) {
            return true;
        }

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('cliniko_public_rate_limit', $limit, $bucket);
            $limit = is_numeric($filtered) ? max(1, (int) $filtered) : $limit;
        }

        $window = intdiv(time(), $windowSeconds);
        $clientKey = hash('sha256', $bucket . '|' . ($identity ?? ClientIp::rateLimitKey()) . '|' . $window);
        $storageKey = 'cliniko_guard_' . substr($clientKey, 0, 40);
        $current = $this->getRateLimitValue($storageKey);
        $count = is_int($current) ? $current : (int) $current;

        if ($count >= $limit) {
            return false;
        }

        $this->setRateLimitValue($storageKey, $count + 1, $windowSeconds);
        return true;
    }

    /**
     * @param string[] $paramKeys
     * @param string[] $headerKeys
     * @return mixed|null
     */
    private function readRequestValue(WP_REST_Request $request, array $paramKeys, array $headerKeys)
    {
        foreach ($paramKeys as $key) {
            $value = $request->get_param($key);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        foreach ($headerKeys as $key) {
            $value = $this->readHeader($request, $key);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return mixed|null
     */
    private function readHeader(WP_REST_Request $request, string $key)
    {
        $value = $request->get_header($key);
        if ($value !== null) {
            return $value;
        }

        $headers = $request->get_headers();
        foreach ($headers as $headerKey => $headerValue) {
            if (strcasecmp((string) $headerKey, $key) === 0) {
                /** @var mixed $normalizedHeaderValue */
                $normalizedHeaderValue = $headerValue;
                if (is_array($normalizedHeaderValue)) {
                    return $normalizedHeaderValue[0] ?? null;
                }

                return $normalizedHeaderValue;
            }
        }

        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $key));
        return $_SERVER[$serverKey] ?? null;
    }

    /**
     * @return mixed
     */
    private function getRateLimitValue(string $key)
    {
        if (function_exists('get_transient')) {
            return get_transient($key);
        }

        return function_exists('get_option') ? get_option($key, 0) : 0;
    }

    private function setRateLimitValue(string $key, int $value, int $ttl): void
    {
        if (function_exists('set_transient')) {
            set_transient($key, $value, $ttl);
            return;
        }

        if (function_exists('update_option')) {
            update_option($key, $value, false);
        }
    }

    /**
     * @return bool|mixed
     */
    private function tooManyRequests(int $windowSeconds, string $message = 'Too many requests. Please try again in %s.')
    {
        $retryAfter = $windowSeconds - time() % $windowSeconds;
        if (!headers_sent()) {
            header('Retry-After: ' . $retryAfter);
        }

        $minutes = (int) ceil($retryAfter / 60);
        return $this->deny(sprintf($message, $minutes === 1 ? '1 minute' : $minutes . ' minutes'), 429);
    }

    /**
     * @return bool|mixed
     */
    private function deny(string $message, int $status = 403)
    {
        if (class_exists('\WP_Error')) {
            return new \WP_Error('rest_forbidden', $message, ['status' => $status]);
        }

        return false;
    }

    private static function secret(): string
    {
        if (function_exists('wp_salt')) {
            return (string) wp_salt('auth');
        }

        if (defined('AUTH_SALT') && AUTH_SALT) {
            return (string) AUTH_SALT;
        }

        return __FILE__;
    }

    private static function randomToken(int $bytes): string
    {
        try {
            $raw = random_bytes($bytes);
        } catch (\Throwable $e) {
            $raw = md5(uniqid('cliniko_guard_', true), true);
        }

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function siteOrigin(): string
    {
        $url = function_exists('get_site_url') ? (string) get_site_url() : 'http://localhost';
        return self::normalizeOrigin($url);
    }

    private static function normalizeOrigin(string $url): string
    {
        $parts = function_exists('wp_parse_url') ? wp_parse_url($url) : parse_url($url);
        if (!is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';

        return $host === '' ? '' : $scheme . '://' . $host . $port;
    }
}
