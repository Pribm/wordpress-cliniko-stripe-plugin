<?php

namespace App\Workers;

use App\Client\Cliniko\CachedClientDecorator;
use App\Client\Cliniko\Client;

if (!defined('ABSPATH')) {
    exit;
}

final class ClinikoFormTemplateCacheWorker
{
    public static function register(): void
    {
        add_action('cliniko_refresh_patient_form_template_cache', [self::class, 'handle'], 10, 1);
    }

    /**
     * Refresh a stale patient form template cache entry without blocking the page request.
     *
     * @param array{url?: string, ttl?: int} $args
     */
    public static function handle(array $args): void
    {
        $url = trim((string) ($args['url'] ?? ''));
        if (!CachedClientDecorator::isPatientFormTemplateUrl($url)) {
            return;
        }

        $lockKey = CachedClientDecorator::formTemplateRefreshLockKey($url);
        $ttl = max(60, min(604800, (int) ($args['ttl'] ?? 21600)));

        try {
            $response = (new CachedClientDecorator(Client::getInstance(), $ttl))->refresh($url);
            if (!$response->isSuccessful() || empty($response->data)) {
                error_log('[ClinikoFormTemplateCacheWorker] Cliniko did not return a refreshed patient form template.');
            }
        } catch (\Throwable $error) {
            error_log('[ClinikoFormTemplateCacheWorker] Template refresh failed: ' . $error->getMessage());
        } finally {
            delete_transient($lockKey);
        }
    }
}
