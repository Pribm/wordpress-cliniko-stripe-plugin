<?php

namespace App\Widgets\ClinikoForm;

if (!defined('ABSPATH')) {
    exit;
}

/** Server-side source of truth for case creation and guest file uploads per widget. */
final class GuestBookingCaseSettingsRegistry
{
    private const OPTION_KEY = 'wp_cliniko_guest_booking_case_settings';

    /** @param array<string,mixed> $settings */
    public static function isEnabled(array $settings): bool
    {
        return ($settings['appointment_source'] ?? 'custom_form') === 'custom_form'
            && ($settings['enable_initial_case_attachments'] ?? '') === 'yes';
    }

    /** @param array<int,array<string,mixed>> $elements */
    public static function syncElementorPage(int $postId, array $elements): void
    {
        if (wp_is_post_revision($postId)) {
            return;
        }

        $registry = self::all();
        $updated = array_filter($registry, static fn(array $config): bool => (int) ($config['post_id'] ?? 0) !== $postId);
        self::collectWidgets($postId, $elements, $updated);

        if ($updated !== $registry) {
            update_option(self::OPTION_KEY, $updated, false);
        }
    }

    public static function contextId(int $postId, string $widgetId): string
    {
        return hash('sha256', $postId . '|' . $widgetId);
    }

    /** @return array<string,mixed>|null */
    public static function find(string $contextId): ?array
    {
        $config = self::all()[$contextId] ?? null;
        return is_array($config) ? $config : null;
    }

    /** @return array<string,mixed>|null */
    public static function findForBooking(string $contextId, string $moduleId, string $templateId): ?array
    {
        $config = self::find($contextId);
        if (!$config || empty($config['enabled']) || (string) ($config['template_id'] ?? '') !== $templateId) {
            return null;
        }

        $allowedTypes = $config['appointment_type_ids'] ?? [];
        return is_array($allowedTypes) && in_array($moduleId, $allowedTypes, true) ? $config : null;
    }

    /** @return array<string,array<string,mixed>> */
    private static function all(): array
    {
        $stored = get_option(self::OPTION_KEY, []);
        return is_array($stored) ? $stored : [];
    }

    /** @param array<int,array<string,mixed>> $elements @param array<string,array<string,mixed>> $registry */
    private static function collectWidgets(int $postId, array $elements, array &$registry): void
    {
        foreach ($elements as $element) {
            $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
            if (($element['widgetType'] ?? '') === 'cliniko_stripe_payment' && self::isEnabled($settings)) {
                $widgetId = trim((string) ($element['id'] ?? ''));
                $templateId = trim((string) ($settings['cliniko_form_template_id'] ?? ''));
                $moduleId = trim((string) ($settings['module_id'] ?? ''));
                $appointmentTypeIds = array_values(array_unique(array_filter([
                    $moduleId,
                    trim((string) ($settings['return_policy_appointment_type'] ?? '')),
                ], static fn(string $id): bool => $id !== '' && ctype_digit($id))));

                if ($widgetId !== '' && ctype_digit($templateId) && $appointmentTypeIds !== []) {
                    $registry[self::contextId($postId, $widgetId)] = [
                        'post_id' => $postId,
                        'widget_id' => $widgetId,
                        'template_id' => $templateId,
                        'appointment_type_ids' => $appointmentTypeIds,
                        'enabled' => true,
                        'max_files' => max(1, min(10, (int) ($settings['initial_case_max_files'] ?? 5))),
                        'max_file_size_mb' => max(1, min(25, (int) ($settings['initial_case_max_file_size_mb'] ?? 10))),
                    ];
                }
            }

            if (is_array($element['elements'] ?? null) && $element['elements'] !== []) {
                self::collectWidgets($postId, $element['elements'], $registry);
            }
        }
    }
}
