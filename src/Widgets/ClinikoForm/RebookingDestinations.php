<?php

namespace App\Widgets\ClinikoForm;

if (!defined('ABSPATH')) {
    exit;
}

final class RebookingDestinations
{
    private const PAGE_META = '_cliniko_rebooking_type';
    private const OPTION_PREFIX = 'wp_cliniko_rebooking_page_';

    /** @param array<string,mixed> $settings */
    public static function supportsScreen(array $settings): bool
    {
        return ($settings['appointment_source'] ?? 'custom_form') === 'custom_form'
            && ($settings['form_type'] ?? '') === 'headless'
            && ($settings['enable_patient_history_access'] ?? '') === 'yes';
    }

    /** @param array<int,array<string,mixed>> $elements */
    public static function syncElementorPage(int $pageId, array $elements): void
    {
        if (get_post_type($pageId) !== 'page' || wp_is_post_revision($pageId)) {
            return;
        }

        $widgets = [];
        self::collectBookingWidgets($elements, $widgets);
        $widget = count($widgets) === 1 ? $widgets[0] : [];
        $settings = $widget['settings'] ?? [];
        $typeIds = [];
        if (self::supportsScreen($settings) && ctype_digit((string) ($settings['cliniko_form_template_id'] ?? ''))) {
            $typeId = (string) ($settings['module_id'] ?? '2');
            if (($settings['rebooking_destination'] ?? '') === 'yes' && ctype_digit($typeId)) {
                $typeIds[] = $typeId;
            }

            $matchedType = self::enabledMatchedType($settings);
            if ($matchedType !== '') {
                $contextId = ReturnPolicySettingsRegistry::contextId($pageId, (string) ($widget['id'] ?? ''));
                $policy = ReturnPolicySettingsRegistry::find($contextId);
                if (($policy['return_type_id'] ?? '') === $matchedType) {
                    $typeIds[] = $matchedType;
                }
            }
        }

        if ($typeIds === []) {
            delete_post_meta($pageId, self::PAGE_META);
            return;
        }

        update_post_meta($pageId, self::PAGE_META, count($typeIds) === 1 ? $typeIds[0] : $typeIds);
        self::claim($pageId);
    }

    /** @param array<string,mixed> $settings */
    public static function enabledMatchedType(array $settings): string
    {
        $typeId = (string) ($settings['return_policy_appointment_type'] ?? '');
        return ($settings['rebooking_return_policy_destination'] ?? '') === 'yes'
            && ReturnPolicySettingsRegistry::isEnabled($settings)
            && ctype_digit($typeId)
            ? $typeId
            : '';
    }

    public static function claim(int $pageId): void
    {
        foreach (self::typeIds($pageId) as $typeId) {
            if (!self::isCandidate($pageId, $typeId) || self::pageId($typeId) !== 0) {
                continue;
            }
            // A first assignment is automatic. A different live owner can only be replaced in Settings.
            $option = self::OPTION_PREFIX . $typeId;
            $stored = (int) get_option($option, 0);
            if ($stored === 0) {
                add_option($option, $pageId, '', false);
            } elseif (!self::isCandidate($stored, $typeId)) {
                update_option($option, $pageId, false);
            }
        }
    }

    public static function pageId(string $typeId): int
    {
        if (!ctype_digit($typeId)) {
            return 0;
        }

        $pageId = (int) get_option(self::OPTION_PREFIX . $typeId, 0);
        return self::isCandidate($pageId, $typeId) ? $pageId : 0;
    }

    /** @return array<string,list<int>> */
    public static function candidates(): array
    {
        $pages = get_posts([
            'post_type' => 'page',
            'post_status' => 'publish',
            'has_password' => false,
            'meta_key' => self::PAGE_META,
            'numberposts' => -1,
            'orderby' => 'title',
            'order' => 'ASC',
        ]);

        $byType = [];
        foreach ($pages as $page) {
            foreach (self::typeIds($page->ID) as $typeId) {
                $byType[$typeId][] = (int) $page->ID;
            }
        }
        return $byType;
    }

    public static function replace(string $typeId, int $pageId, int $expectedPageId): bool
    {
        if (!ctype_digit($typeId) || self::pageId($typeId) !== $expectedPageId || !self::isCandidate($pageId, $typeId)) {
            return false;
        }

        return $pageId === $expectedPageId || update_option(self::OPTION_PREFIX . $typeId, $pageId, false);
    }

    private static function isCandidate(int $pageId, string $typeId): bool
    {
        $page = $pageId > 0 ? get_post($pageId) : null;
        return $page !== null && $page->post_type === 'page' && $page->post_status === 'publish'
            && $page->post_password === '' && in_array($typeId, self::typeIds($pageId), true);
    }

    /** @return list<string> */
    private static function typeIds(int $pageId): array
    {
        // Older pages store one type ID as a string.
        $stored = (array) get_post_meta($pageId, self::PAGE_META, true);
        return array_values(array_filter($stored, static fn ($typeId): bool => is_string($typeId) && ctype_digit($typeId)));
    }

    /** @param array<int,array<string,mixed>> $elements @param list<array<string,mixed>> $widgets */
    private static function collectBookingWidgets(array $elements, array &$widgets): void
    {
        foreach ($elements as $element) {
            if (($element['widgetType'] ?? '') === 'cliniko_stripe_payment') {
                $widgets[] = $element;
            }
            if (!empty($element['elements'])) {
                self::collectBookingWidgets($element['elements'], $widgets);
            }
        }
    }
}
