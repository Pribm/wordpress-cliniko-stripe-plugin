<?php

namespace App\Admin\Modules\Integrations;

use App\Widgets\ClinikoForm\ReturnPolicySettingsRegistry;
use App\Widgets\ClinikoForm\RebookingDestinations;
use App\Widgets\ClinikoForm\PatientEmailSettings;
use App\Widgets\ClinikoForm\GuestBookingCaseSettingsRegistry;
use App\Widgets\ClinikoForm\Webhooks\WebhookSettingsRegistry;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles syncing Elementor widget email templates + switchers into WP options.
 */
class ElementorTemplateSync
{
    /**
     * Register hooks.
     */
    public static function init(): void
    {
        add_action('elementor/editor/after_save', [self::class, 'handleAfterSave'], 10, 2);
        add_action('deleted_post', [self::class, 'removeReturnPolicies']);
        add_action('publish_page', [RebookingDestinations::class, 'claim']);
    }

    /**
     * Callback when Elementor saves a page.
     *
     * @param int   $post_id
     * @param array $editor_data
     */
    public static function handleAfterSave(int $post_id, array $editor_data): void
    {
        WebhookSettingsRegistry::syncElementorPage($post_id, $editor_data);
        ReturnPolicySettingsRegistry::syncElementorPage($post_id, $editor_data);
        RebookingDestinations::syncElementorPage($post_id, $editor_data);
        PatientEmailSettings::syncElementorPage($post_id, $editor_data);
        GuestBookingCaseSettingsRegistry::syncElementorPage($post_id, $editor_data);
        self::walkElements($editor_data);
    }

    public static function removeReturnPolicies(int $postId): void
    {
        ReturnPolicySettingsRegistry::syncElementorPage($postId, []);
        GuestBookingCaseSettingsRegistry::syncElementorPage($postId, []);
    }

    /**
     * Walk Elementor element tree recursively.
     *
     * @param array $elements
     */
    private static function walkElements(array $elements): void
    {
        foreach ($elements as $element) {
            if (!empty($element['widgetType']) && $element['widgetType'] === 'cliniko_stripe_payment') {
                $settings = $element['settings'] ?? [];

                // --- Failure Email ---
                update_option(
                    'wp_cliniko_failure_email_tpl',
                    $settings['failure_email_template'] ?? ''
                );
                update_option(
                    'wp_cliniko_send_email_on_failure',
                    $settings['send_email_on_failure'] ?? 'yes'
                );

                // --- Success Email ---
                update_option(
                    'wp_cliniko_success_email_tpl',
                    $settings['success_email_template'] ?? ''
                );
                update_option(
                    'wp_cliniko_send_email_on_success',
                    $settings['send_email_on_success'] ?? 'no'
                );
            }

            // Recurse into nested elements
            if (!empty($element['elements']) && is_array($element['elements'])) {
                self::walkElements($element['elements']);
            }
        }
    }
}
