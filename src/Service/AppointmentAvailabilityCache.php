<?php

namespace App\Service;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Short-lived WordPress cache for read-only appointment availability.
 * Booking validation deliberately bypasses this cache.
 */
final class AppointmentAvailabilityCache
{
    public const TTL_SECONDS = 300;

    /** @param array<string,scalar|null> $identity
     *  @return array<string,mixed>|null
     */
    public static function get(string $scope, array $identity): ?array
    {
        if (!function_exists('get_transient')) {
            return null;
        }

        $cached = get_transient(self::key($scope, $identity));
        if (!is_array($cached) || !isset($cached['payload']) || !is_array($cached['payload'])) {
            return null;
        }

        return $cached['payload'];
    }

    /** @param array<string,scalar|null> $identity
     *  @param array<string,mixed> $payload
     */
    public static function set(string $scope, array $identity, array $payload): void
    {
        if (!function_exists('set_transient')) {
            return;
        }

        set_transient(
            self::key($scope, $identity),
            ['payload' => $payload],
            self::TTL_SECONDS
        );
    }

    public static function invalidateForBooking(string $businessId, string $appointmentTypeId, string $practitionerId): void
    {
        if (!function_exists('get_transient') || !function_exists('set_transient')) {
            return;
        }

        $generationKey = self::generationKey($businessId, $appointmentTypeId, $practitionerId);
        $generation = (int) get_transient($generationKey);
        $generationTtl = defined('DAY_IN_SECONDS') ? 30 * DAY_IN_SECONDS : 2592000;
        set_transient($generationKey, $generation + 1, $generationTtl);
    }

    /** @param array<string,scalar|null> $identity */
    private static function key(string $scope, array $identity): string
    {
        $identity['generation'] = self::generation(
            (string) ($identity['business_id'] ?? ''),
            (string) ($identity['appointment_type_id'] ?? ''),
            (string) ($identity['practitioner_id'] ?? '')
        );
        return 'cliniko_availability_' . hash('sha256', serialize([$scope, $identity]));
    }

    private static function generation(string $businessId, string $appointmentTypeId, string $practitionerId): int
    {
        if (!function_exists('get_transient')) {
            return 0;
        }

        return (int) get_transient(self::generationKey($businessId, $appointmentTypeId, $practitionerId));
    }

    private static function generationKey(string $businessId, string $appointmentTypeId, string $practitionerId): string
    {
        return 'cliniko_availability_generation_' . hash(
            'sha256',
            serialize([$businessId, $appointmentTypeId, $practitionerId])
        );
    }
}
