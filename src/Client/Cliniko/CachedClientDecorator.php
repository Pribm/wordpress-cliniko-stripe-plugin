<?php

namespace App\Client\Cliniko;

use App\Contracts\ApiClientInterface;
use App\Contracts\ClientResponse;
use App\Infra\JobDispatcher;

class CachedClientDecorator implements ApiClientInterface
{
    private const FORM_TEMPLATE_STALE_MAX_AGE = 2592000;
    private const FORM_TEMPLATE_REFRESH_LOCK_TTL = 300;

    protected ApiClientInterface $client;
    protected int $ttl;
    private string $cacheKeyPrefix;
    private ?string $persistentCacheRevision;

    public function __construct(ApiClientInterface $client, int $ttl = 300, ?string $persistentCacheGroup = null)
    {
        $this->client = $client;
        $this->ttl = $ttl;
        $this->cacheKeyPrefix = $persistentCacheGroup ?? 'cliniko_api';
        $this->persistentCacheRevision = $persistentCacheGroup === null
            ? null
            : (string) get_option($persistentCacheGroup . '_revision', 'initial');
    }

    public function get(string $url): ClientResponse
    {
        $cacheKey = $this->cacheKey($url);
        $cached = $this->readCacheValue($cacheKey);

        if ($cached !== false) {
            if ($this->isPatientFormTemplateRequest($url)) {
                $staleKey = self::staleFormTemplateKey($url);
                if (get_option($staleKey) === false && is_array($cached) && $cached !== []) {
                    $this->storeFormTemplateSnapshot($staleKey, $cached);
                }
            }
            return new ClientResponse($cached, null, null, null, 'cache');
        }

        if ($this->isPatientFormTemplateRequest($url)) {
            $stale = get_option(self::staleFormTemplateKey($url));
            $staleFetchedAt = is_array($stale) ? (int) ($stale['fetched_at'] ?? 0) : 0;
            $staleData = is_array($stale) && is_array($stale['data'] ?? null)
                ? $stale['data']
                : null;

            if (
                $staleData !== null
                && $staleFetchedAt > 0
                && time() - $staleFetchedAt <= self::FORM_TEMPLATE_STALE_MAX_AGE
            ) {
                $this->schedulePatientFormTemplateRefresh($url);
                return new ClientResponse($staleData, null, null, null, 'stale-cache');
            }
        }

        $response = $this->client->get($url);

        if ($response->isSuccessful() && !empty($response->data)) {
            $this->storeCacheValue($cacheKey, $response->data, $url);
        }

        return $response;
    }

    public function refresh(string $url): ClientResponse
    {
        $cacheKey = $this->cacheKey($url);

        // Force real API call
        $response = $this->client->get($url);

        if ($response->isSuccessful()) {
            $this->storeCacheValue($cacheKey, $response->data, $url);
        }

        return $response;
    }

    public function invalidate(string $url): void
    {
        $cacheKey = $this->cacheKey($url);
        if ($this->persistentCacheRevision !== null) {
            delete_option($cacheKey);
            return;
        }
        delete_transient($cacheKey);
        if ($this->isPatientFormTemplateRequest($url)) {
            delete_option(self::staleFormTemplateKey($url));
        }
    }

    public function post(string $url, array $data): ClientResponse
    {
        return $this->client->post($url, $data);
    }

    public function put(string $url, array $data): ClientResponse
    {
        // Invalida o cache da chave relacionada
        $this->invalidate($url);
        return $this->client->put($url, $data);
    }

    public function patch(string $url, array $data): ClientResponse
    {
        $this->invalidate($url);
        return $this->client->patch($url, $data);
    }

    private function cacheKey(string $url): string
    {
        return $this->cacheKeyPrefix . '_' . md5('GET_' . $url);
    }

    private function readCacheValue(string $cacheKey): mixed
    {
        if ($this->persistentCacheRevision === null) {
            return get_transient($cacheKey);
        }

        $entry = get_option($cacheKey);
        if (is_array($entry) && ($entry['revision'] ?? null) === $this->persistentCacheRevision) {
            return $entry['data'] ?? false;
        }
        return false;
    }

    /**
     * Persistent groups use non-autoloaded options and invalidate by revision.
     * Other callers keep their existing transient TTL behavior.
     *
     * @param mixed $value
     */
    private function storeCacheValue(string $cacheKey, $value, string $url): void
    {
        if ($this->persistentCacheRevision !== null) {
            update_option($cacheKey, [
                'revision' => $this->persistentCacheRevision,
                'data' => $value,
            ], false);
            return;
        }

        if ($this->ttl > 0) {
            set_transient($cacheKey, $value, $this->ttl);
        } else {
            $optionName = '_transient_' . $cacheKey;
            $timeoutName = '_transient_timeout_' . $cacheKey;

            // Remove timeout to keep this entry non-expiring.
            delete_option($timeoutName);

            if (!add_option($optionName, $value, '', false)) {
                update_option($optionName, $value, false);
            }
        }

        if ($this->isPatientFormTemplateRequest($url) && is_array($value) && $value !== []) {
            $this->storeFormTemplateSnapshot(self::staleFormTemplateKey($url), $value);
        }
    }

    /**
     * @param array<string, mixed> $value
     */
    private function storeFormTemplateSnapshot(string $key, array $value): void
    {
        update_option($key, ['data' => $value, 'fetched_at' => time()], false);
    }

    public static function formTemplateRefreshLockKey(string $url): string
    {
        return 'cliniko_form_template_refresh_' . md5($url);
    }

    public static function isPatientFormTemplateUrl(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : $url;
        $path = preg_replace('#^/v[0-9]+/#', '', '/' . ltrim($path, '/'));

        return is_string($path)
            && preg_match('#^/patient_form_templates/[0-9]+/?$#', $path) === 1;
    }

    private function isPatientFormTemplateRequest(string $url): bool
    {
        return self::isPatientFormTemplateUrl($url);
    }

    private static function staleFormTemplateKey(string $url): string
    {
        return 'cliniko_form_template_stale_' . md5($url);
    }

    private function schedulePatientFormTemplateRefresh(string $url): void
    {
        $lockKey = self::formTemplateRefreshLockKey($url);
        if (get_transient($lockKey)) {
            return;
        }

        set_transient($lockKey, 1, self::FORM_TEMPLATE_REFRESH_LOCK_TTL);

        try {
            (new JobDispatcher())->enqueue(
                'cliniko_refresh_patient_form_template_cache',
                ['url' => $url, 'ttl' => $this->ttl],
                0,
                'patient-form-template-' . md5($url)
            );
        } catch (\Throwable) {
            delete_transient($lockKey);
        }
    }
}
