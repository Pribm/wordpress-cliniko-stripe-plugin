<?php

namespace App\Service;

use App\Model\PatientFormTemplate;

if (!defined('ABSPATH')) {
    exit;
}

final class BookingFormTemplateCache
{
    private const CACHE_GROUP = 'wp_cliniko_booking_form_template';

    public static function find(string $id, bool $forceRefresh = false): ?PatientFormTemplate
    {
        if (!ctype_digit($id)) {
            return null;
        }

        $client = cliniko_client(!$forceRefresh, 0, self::CACHE_GROUP);
        return PatientFormTemplate::find($id, $client);
    }

    public static function invalidate(): void
    {
        update_option(self::CACHE_GROUP . '_revision', wp_generate_uuid4(), false);
    }
}
