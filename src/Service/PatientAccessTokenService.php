<?php

namespace App\Service;

if (!defined('ABSPATH')) {
    exit;
}

class PatientAccessTokenService
{
    public const ACCESS_TOKEN_TTL = 900;
    public const CHALLENGE_TOKEN_TTL = 600;
    public const MAX_CHALLENGE_FAILURES = 3;
    private const CHALLENGE_PADDING = 1024;
    public const MAX_IDENTITY_FAILURES = 10;
    public const IDENTITY_FAILURE_WINDOW = 3600;
    public const HASH_FRAGMENT_KEY = 'es_patient_access_token';
    public const REBOOKING_FRAGMENT_KEY = 'es_rebooking_token';
    public const QUERY_PARAM_KEY = 'patient_access_token';

    /**
     * @param array<int|string,mixed> $patientIds
     */
    public function issue(
        string $email,
        string $appointmentTypeId = '',
        array $patientIds = [],
        array $latestContext = []
    ): string
    {
        return $this->issueScopedPayload(
            $email,
            $appointmentTypeId,
            $patientIds,
            $latestContext,
            'patient-access',
            self::ACCESS_TOKEN_TTL
        );
    }

    /**
     * @return array{challenge_token:string,code:string,expires_in:int}
     * @param array<int|string,mixed> $patientIds
     * @param array<string,mixed> $latestContext
     */
    public function issueChallenge(
        string $email,
        string $appointmentTypeId = '',
        array $patientIds = [],
        array $latestContext = [],
        bool $rebooking = false,
        bool $decoy = false
    ): array
    {
        $code = $this->randomNumericCode();
        if ($rebooking) {
            // Cliniko IDs are int64 strings. Keep the browser's challenge length independent of whether an email matches.
            $patientId = (string) ($patientIds[0] ?? '');
            $patientIds = [str_pad(ctype_digit($patientId) ? $patientId : '0', 20, '0', STR_PAD_LEFT)];
        }
        $token = $this->issueScopedPayload(
            $email,
            $appointmentTypeId,
            $patientIds,
            $latestContext,
            'patient-access-code',
            self::CHALLENGE_TOKEN_TTL,
            // A decoy is returned when nothing matched, so the reply does not reveal
            // whether the email belongs to a patient. verifyChallenge() rejects it.
            $rebooking ? ['code' => $code, 'rebooking' => true] : ['code' => $code, 'decoy' => $decoy]
        );

        return [
            'challenge_token' => $token,
            'code' => $code,
            'expires_in' => self::CHALLENGE_TOKEN_TTL,
        ];
    }

    public function issueRebookingAccess(
        string $email,
        string $patientId,
        string $bookingId,
        string $appointmentTypeId,
        int $pageId
    ): string {
        return $this->issueScopedPayload(
            $email,
            $appointmentTypeId,
            [$patientId],
            ['booking_id' => $bookingId],
            'patient-rebooking',
            self::ACCESS_TOKEN_TTL,
            ['page_id' => $pageId]
        );
    }

    /** @return array<string,mixed>|null */
    public function validateRebookingAccess(string $token): ?array
    {
        $payload = $this->decryptPayload($token);
        return is_array($payload) ? $this->normalizeValidatedPayload($payload, 'patient-rebooking', false) : null;
    }

    /**
     * @param array<int|string,mixed> $patientIds
     * @param array<string,mixed> $latestContext
     * @param array<string,mixed> $patientPrefill
     */
    public function issueLookupCache(
        string $email,
        string $appointmentTypeId = '',
        array $patientIds = [],
        array $latestContext = [],
        array $patientPrefill = [],
        int $ttlSeconds = 0
    ): string {
        return $this->issueScopedPayload(
            $email,
            $appointmentTypeId,
            $patientIds,
            $latestContext,
            'patient-access-lookup',
            $ttlSeconds > 0 ? $ttlSeconds : self::CHALLENGE_TOKEN_TTL,
            [
                'patient_prefill' => $this->normalizePatientPrefill($patientPrefill),
            ]
        );
    }

    /**
     * @return array<string,mixed>|null
     */
    public function validate(string $token): ?array
    {
        $payload = $this->decryptPayload($token);
        if (!is_array($payload)) {
            return null;
        }

        return $this->normalizeValidatedPayload($payload, 'patient-access', false);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function validateLookupCache(string $token): ?array
    {
        $payload = $this->decryptPayload($token);
        if (!is_array($payload)) {
            return null;
        }

        return $this->normalizeValidatedPayload($payload, 'patient-access-lookup', false);
    }

    public function ttl(): int
    {
        return self::ACCESS_TOKEN_TTL;
    }

    public function challengeTtl(): int
    {
        return self::CHALLENGE_TOKEN_TTL;
    }

    public function normalizeEmail(string $email): string
    {
        $normalized = trim(strtolower($email));
        if (function_exists('sanitize_email')) {
            $normalized = sanitize_email($normalized);
        }

        return $normalized;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function validateChallenge(string $challengeToken): ?array
    {
        $payload = $this->decryptPayload($challengeToken);
        if (!is_array($payload)) {
            return null;
        }

        return $this->normalizeValidatedPayload($payload, 'patient-access-code', true);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function verifyChallenge(string $challengeToken, string $email, string $code): ?array
    {
        $payload = $this->validateChallenge($challengeToken);
        if ($payload === null) {
            return null;
        }

        // Count failures per issued challenge. The token text is not a safe key:
        // it was possible to respell it and start a new count.
        $failureKey = $this->challengeFailureStorageKey($payload);
        if ($this->challengeFailureCount($failureKey) >= self::MAX_CHALLENGE_FAILURES) {
            return null;
        }

        $normalizedEmail = $this->normalizeEmail($email);
        $normalizedCode = preg_replace('/\D+/', '', $code);

        if (
            $normalizedEmail === ''
            || !hash_equals((string) $payload['sub'], $normalizedEmail)
            || !preg_match('/^\d{6}$/', $normalizedCode)
            || !hash_equals((string) $payload['code'], $normalizedCode)
        ) {
            $this->recordChallengeFailure($failureKey, (int) ($payload['exp'] ?? 0));
            return null;
        }

        $this->clearChallengeFailures($failureKey);

        return ($payload['decoy'] ?? false) === true ? null : $payload;
    }

    /**
     * Counted per email, not per code, so requesting new codes does not allow
     * more guesses at the other patients who share the address.
     */
    public function identityLocked(string $email): bool
    {
        return function_exists('get_transient')
            && (int) get_transient($this->identityFailureStorageKey($email)) >= self::MAX_IDENTITY_FAILURES;
    }

    public function recordIdentityFailure(string $email): void
    {
        if (function_exists('get_transient') && function_exists('set_transient')) {
            $key = $this->identityFailureStorageKey($email);
            set_transient($key, (int) get_transient($key) + 1, self::IDENTITY_FAILURE_WINDOW);
        }
    }

    private function identityFailureStorageKey(string $email): string
    {
        $hash = hash_hmac('sha256', $this->normalizeEmail($email), $this->secret());
        return 'cliniko_patient_identity_fail_' . substr($hash, 0, 32);
    }

    private function challengeFailureCount(string $failureKey): int
    {
        if (!function_exists('get_transient')) {
            return 0;
        }

        return max(0, (int) get_transient($failureKey));
    }

    private function recordChallengeFailure(string $failureKey, int $expiresAt): void
    {
        if (!function_exists('set_transient')) {
            return;
        }

        $count = min(
            self::MAX_CHALLENGE_FAILURES,
            $this->challengeFailureCount($failureKey) + 1
        );
        $ttl = max(1, $expiresAt - time());
        set_transient($failureKey, $count, $ttl);
    }

    private function clearChallengeFailures(string $failureKey): void
    {
        if (function_exists('delete_transient')) {
            delete_transient($failureKey);
        }
    }

    /** @param array<string,mixed> $payload A decrypted challenge. */
    private function challengeFailureStorageKey(array $payload): string
    {
        $identity = implode('|', [(string) ($payload['sub'] ?? ''), (string) ($payload['nonce'] ?? ''), (string) ($payload['exp'] ?? '')]);
        $hash = hash_hmac('sha256', $identity, $this->secret());
        return 'cliniko_patient_access_fail_' . substr($hash, 0, 32);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>|null
     */
    private function normalizeValidatedPayload(array $payload, string $scope, bool $requiresCode): ?array
    {
        if (trim((string) ($payload['scope'] ?? '')) !== $scope) {
            return null;
        }

        $expiresAt = (int) ($payload['exp'] ?? 0);
        if ($expiresAt <= time()) {
            return null;
        }

        $host = trim((string) ($payload['host'] ?? ''));
        if ($host === '' || !hash_equals($host, $this->siteOrigin())) {
            return null;
        }

        $payload['sub'] = $this->normalizeEmail((string) ($payload['sub'] ?? ''));
        $payload['appointment_type_id'] = trim((string) ($payload['appointment_type_id'] ?? ''));
        $payload['patient_ids'] = $this->normalizePatientIds(
            is_array($payload['patient_ids'] ?? null) ? $payload['patient_ids'] : []
        );
        $payload['latest_booking_id'] = $this->normalizeId((string) ($payload['latest_booking_id'] ?? ''));
        $payload['latest_patient_id'] = $this->normalizeId((string) ($payload['latest_patient_id'] ?? ''));
        $payload['latest_starts_at'] = trim((string) ($payload['latest_starts_at'] ?? ''));
        $payload['latest_appointment_label'] = trim((string) ($payload['latest_appointment_label'] ?? ''));
        $payload['latest_practitioner_id'] = $this->normalizeId((string) ($payload['latest_practitioner_id'] ?? ''));
        $payload['latest_practitioner_name'] = trim((string) ($payload['latest_practitioner_name'] ?? ''));
        $payload['patient_prefill'] = $this->normalizePatientPrefill(
            is_array($payload['patient_prefill'] ?? null) ? $payload['patient_prefill'] : []
        );

        if ($payload['sub'] === '' || empty($payload['patient_ids'])) {
            return null;
        }

        if ($requiresCode) {
            $payload['code'] = preg_replace('/\D+/', '', (string) ($payload['code'] ?? ''));
            if (!preg_match('/^\d{6}$/', (string) $payload['code'])) {
                return null;
            }
        }

        return $payload;
    }

    /**
     * @param array<int|string,mixed> $patientIds
     * @return array<int,string>
     */
    public function normalizePatientIds(array $patientIds): array
    {
        $normalized = [];
        foreach ($patientIds as $patientId) {
            $value = $this->normalizeId((string) $patientId);
            if ($value === '' || isset($normalized[$value])) {
                continue;
            }

            $normalized[$value] = $value;
        }

        return array_values($normalized);
    }

    public function normalizeId(string $value): string
    {
        return trim($value);
    }

    /**
     * @param array<string,scalar|null> $extraParams
     */
    public function buildMagicLink(string $returnUrl, string $token, array $extraParams = []): string
    {
        return $this->buildMagicLinkUrl($returnUrl, $token, $extraParams, false);
    }

    /**
     * @param array<string,scalar|null> $extraParams
     */
    public function buildMagicHashLink(string $returnUrl, string $token, array $extraParams = []): string
    {
        return $this->buildMagicLinkUrl($returnUrl, $token, $extraParams, true);
    }

    public function buildRebookingLink(string $url, string $token): string
    {
        return $this->buildMagicLinkUrl($url, $token, [], true, self::REBOOKING_FRAGMENT_KEY);
    }

    /**
     * @param array<string,scalar|null> $extraParams
     */
    private function buildMagicLinkUrl(
        string $returnUrl,
        string $token,
        array $extraParams,
        bool $useHash,
        string $fragmentKey = self::HASH_FRAGMENT_KEY
    ): string
    {
        $base = $this->normalizeReturnUrl($returnUrl);
        if ($token === '') {
            return $base;
        }

        $parts = function_exists('wp_parse_url') ? wp_parse_url($base) : parse_url($base);
        if (!is_array($parts)) {
            return $base;
        }

        $path = isset($parts['path']) && is_string($parts['path']) && $parts['path'] !== ''
            ? $parts['path']
            : '/';

        $queryParams = [];
        if (isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $queryParams);
        }

        unset($queryParams[self::QUERY_PARAM_KEY], $queryParams['access_token'], $queryParams['request_id']);

        $params = [];
        if (!$useHash) {
            $params = $queryParams;
            $params[self::QUERY_PARAM_KEY] = $token;
            unset($params['access_token']);
        } else {
            $params[$fragmentKey] = $token;
        }

        foreach ($extraParams as $key => $value) {
            $normalizedKey = trim((string) $key);
            if ($normalizedKey === '') {
                continue;
            }

            if ($value === null || $value === '') {
                unset($params[$normalizedKey]);
                continue;
            }

            $params[$normalizedKey] = (string) $value;
        }

        $query = http_build_query($queryParams);
        $suffix = http_build_query($params);

        if ($useHash) {
            return $this->siteOrigin()
                . $path
                . ($query !== '' ? '?' . $query : '')
                . ($suffix !== '' ? '#' . $suffix : '');
        }

        return $this->siteOrigin()
            . $path
            . ($suffix !== '' ? '?' . $suffix : '');
    }

    public function normalizeReturnUrl(string $returnUrl): string
    {
        $fallback = $this->siteUrl();
        $raw = trim($returnUrl);
        if ($raw === '') {
            return $fallback;
        }

        if (!preg_match('#^https?://#i', $raw)) {
            $raw = '/' . ltrim($raw, '/');
            if (function_exists('home_url')) {
                $raw = (string) home_url($raw);
            } else {
                $raw = rtrim($fallback, '/') . $raw;
            }
        }

        $parts = function_exists('wp_parse_url') ? wp_parse_url($raw) : parse_url($raw);
        if (!is_array($parts)) {
            return $fallback;
        }

        $origin = $this->normalizeOrigin($raw);
        if ($origin === '' || !hash_equals($origin, $this->siteOrigin())) {
            return $fallback;
        }

        $path = isset($parts['path']) && is_string($parts['path']) && $parts['path'] !== ''
            ? $parts['path']
            : '/';
        $query = isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== ''
            ? '?' . $parts['query']
            : '';

        return $this->siteOrigin() . $path . $query;
    }

    /**
     * @param array<int|string,mixed> $patientIds
     * @param array<string,mixed> $latestContext
     * @param array<string,mixed> $extraClaims
     */
    private function issueScopedPayload(
        string $email,
        string $appointmentTypeId,
        array $patientIds,
        array $latestContext,
        string $scope,
        int $ttlSeconds,
        array $extraClaims = []
    ): string {
        $normalizedEmail = $this->normalizeEmail($email);
        $normalizedPatientIds = $this->normalizePatientIds($patientIds);
        if ($normalizedEmail === '' || empty($normalizedPatientIds)) {
            return '';
        }

        $payload = array_merge(
            [
                'sub' => $normalizedEmail,
                'exp' => time() + max(1, $ttlSeconds),
                'iat' => time(),
                'host' => $this->siteOrigin(),
                'scope' => $scope,
                'appointment_type_id' => trim($appointmentTypeId),
                'patient_ids' => $normalizedPatientIds,
                'nonce' => $this->randomToken(10),
                'latest_booking_id' => $this->normalizeId((string) ($latestContext['booking_id'] ?? '')),
                'latest_patient_id' => $this->normalizeId((string) ($latestContext['patient_id'] ?? '')),
                'latest_starts_at' => trim((string) ($latestContext['starts_at'] ?? '')),
                'latest_appointment_label' => trim((string) ($latestContext['appointment_label'] ?? '')),
                'latest_practitioner_id' => $this->normalizeId((string) ($latestContext['practitioner_id'] ?? '')),
                'latest_practitioner_name' => trim((string) ($latestContext['practitioner_name'] ?? '')),
            ],
            $extraClaims
        );
        if ($scope === 'patient-access-code') {
            $payload['pad'] = '';
            $length = strlen((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
            $payload['pad'] = str_repeat('.', (int) (ceil($length / self::CHALLENGE_PADDING) * self::CHALLENGE_PADDING) - $length);
        }

        return $this->encryptPayload($payload);
    }

    /**
     * @param array<string,mixed> $patientPrefill
     * @return array<string,string>
     */
    private function normalizePatientPrefill(array $patientPrefill): array
    {
        $allowedKeys = [
            'first_name',
            'last_name',
            'email',
            'phone',
            'medicare',
            'medicare_reference_number',
            'address_1',
            'address_2',
            'city',
            'state',
            'post_code',
            'country',
            'date_of_birth',
            'practitioner_id',
            'appointment_start',
            'appointment_date',
        ];

        $normalized = [];
        foreach ($allowedKeys as $key) {
            $normalized[$key] = trim((string) ($patientPrefill[$key] ?? ''));
        }

        return $normalized;
    }

    private function secret(): string
    {
        if (function_exists('wp_salt')) {
            return (string) wp_salt('auth');
        }

        if (defined('AUTH_SALT') && AUTH_SALT) {
            return (string) AUTH_SALT;
        }

        return __FILE__;
    }

    private function encryptionKey(): string
    {
        return hash_hmac('sha256', 'patient-access|enc', $this->secret(), true);
    }

    private function macKey(): string
    {
        return hash_hmac('sha256', 'patient-access|mac', $this->secret(), true);
    }

    private function siteUrl(): string
    {
        return function_exists('get_site_url') ? (string) get_site_url() : 'http://localhost';
    }

    private function siteOrigin(): string
    {
        return $this->normalizeOrigin($this->siteUrl());
    }

    private function normalizeOrigin(string $url): string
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

    private function randomToken(int $bytes): string
    {
        try {
            $raw = random_bytes($bytes);
        } catch (\Throwable $e) {
            $raw = md5(uniqid('patient_access_', true), true);
        }

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function randomNumericCode(): string
    {
        try {
            $value = random_int(0, 999999);
        } catch (\Throwable $e) {
            $value = (int) (microtime(true) * 1000000) % 1000000;
        }

        return str_pad((string) $value, 6, '0', STR_PAD_LEFT);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        $padded = strtr($value, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod > 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        $decoded = base64_decode($padded, true);
        return is_string($decoded) ? $decoded : null;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function encryptPayload(array $payload): string
    {
        if (!function_exists('openssl_encrypt')) {
            return '';
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return '';
        }

        $cipherMethod = 'aes-256-cbc';
        $ivLength = openssl_cipher_iv_length($cipherMethod);
        if ($ivLength <= 0) {
            return '';
        }

        try {
            $iv = random_bytes($ivLength);
        } catch (\Throwable $e) {
            return '';
        }

        $ciphertext = openssl_encrypt(
            $json,
            $cipherMethod,
            $this->encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv
        );

        if (!is_string($ciphertext) || $ciphertext === '') {
            return '';
        }

        $mac = hash_hmac('sha256', $iv . $ciphertext, $this->macKey(), true);
        return $this->base64UrlEncode($iv . $mac . $ciphertext);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function decryptPayload(string $token): ?array
    {
        if (!function_exists('openssl_decrypt')) {
            return null;
        }

        $token = trim($token);
        $decoded = $this->base64UrlDecode($token);
        // Reject any other spelling of the same bytes (spaces, padding, unused bits),
        // so a token has exactly one form for rate limits and failure counts.
        if ($decoded === null || $decoded === '' || !hash_equals($this->base64UrlEncode($decoded), $token)) {
            return null;
        }

        $cipherMethod = 'aes-256-cbc';
        $ivLength = openssl_cipher_iv_length($cipherMethod);
        if ($ivLength <= 0 || strlen($decoded) <= ($ivLength + 32)) {
            return null;
        }

        $iv = substr($decoded, 0, $ivLength);
        $mac = substr($decoded, $ivLength, 32);
        $ciphertext = substr($decoded, $ivLength + 32);

        $expectedMac = hash_hmac('sha256', $iv . $ciphertext, $this->macKey(), true);
        if (!hash_equals($expectedMac, $mac)) {
            return null;
        }

        $json = openssl_decrypt(
            $ciphertext,
            $cipherMethod,
            $this->encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv
        );

        if (!is_string($json) || $json === '') {
            return null;
        }

        $payload = json_decode($json, true);
        return is_array($payload) ? $payload : null;
    }
}
