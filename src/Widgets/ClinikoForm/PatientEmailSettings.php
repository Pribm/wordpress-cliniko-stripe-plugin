<?php

namespace App\Widgets\ClinikoForm;

use App\Admin\Modules\AccountBuilders\AccountBuilders;
use App\Service\ReturningPatientEmailTemplate;
use Elementor\Controls_Manager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Per-page wording and branding for the returning-patient emails.
 *
 * The settings are copied to post meta when Elementor saves the page. Emails read them
 * from there by page ID, so a request can choose a page but never supply its own wording.
 */
final class PatientEmailSettings
{
    private const SWITCH = 'patient_email_custom';
    private const PREFIX = 'patient_email_';
    private const WIDGET_FIELDS = ['subject', 'heading', 'body', 'button_text', 'footer'];
    private const LABELS = [
        'subject' => 'Email subject',
        'heading' => 'Heading',
        'body' => 'Message',
        'button_text' => 'Button label',
        'footer' => 'Footer',
        'background_color' => 'Page background',
        'card_color' => 'Email background',
        'text_color' => 'Text',
        'button_color' => 'Button',
        'button_text_color' => 'Button text',
        'code_background_color' => 'Code background',
    ];

    /** @param \Elementor\Widget_Base $widget */
    public static function registerControls($widget): void
    {
        $condition = ['appointment_source' => 'custom_form', 'enable_patient_history_access' => 'yes'];
        $custom = $condition + [self::SWITCH => 'yes'];

        $widget->start_controls_section('patient_emails', [
            'label' => 'Patient Emails',
            'tab' => Controls_Manager::TAB_CONTENT,
            'condition' => $condition,
        ]);
        $widget->add_control('patient_email_note', [
            'type' => Controls_Manager::RAW_HTML,
            'raw' => sprintf(
                'The verification emails use the design in <a href="%s" target="_blank" rel="noopener">Account Builders &rsaquo; Emails</a>, where you can preview them and send a test. Change them here for this page only.',
                esc_url(AccountBuilders::url(AccountBuilders::TAB_EMAILS, ['email_template' => ReturningPatientEmailTemplate::CODE]))
            ),
            'content_classes' => 'elementor-panel-alert elementor-panel-alert-info',
        ]);
        $widget->add_control(self::SWITCH, [
            'label' => 'Use different emails on this page',
            'type' => Controls_Manager::SWITCHER,
            'label_on' => 'Yes',
            'label_off' => 'No',
            'return_value' => 'yes',
            'default' => '',
            'description' => 'Leave a field blank to keep the wording from Account Builders. Save the page to apply changes.',
        ]);

        foreach (ReturningPatientEmailTemplate::types() as $type => $typeLabel) {
            $saved = ReturningPatientEmailTemplate::get($type);
            $widget->add_control(self::PREFIX . $type . '_heading', [
                'label' => $typeLabel,
                'type' => Controls_Manager::HEADING,
                'separator' => 'before',
                'condition' => $custom,
            ]);
            foreach (self::widgetFields($type) as $field) {
                $widget->add_control(self::PREFIX . $type . '_' . $field, [
                    'label' => self::LABELS[$field],
                    'type' => in_array($field, ['body', 'footer'], true) ? Controls_Manager::TEXTAREA : Controls_Manager::TEXT,
                    'placeholder' => $saved[$field],
                    'label_block' => true,
                    'condition' => $custom,
                ]);
            }
        }

        $widget->add_control(self::PREFIX . 'branding_heading', [
            'label' => 'Branding',
            'type' => Controls_Manager::HEADING,
            'separator' => 'before',
            'condition' => $custom,
        ]);
        $widget->add_control(self::PREFIX . 'logo', [
            'label' => 'Logo',
            'type' => Controls_Manager::MEDIA,
            'condition' => $custom,
        ]);
        foreach (ReturningPatientEmailTemplate::COLOR_FIELDS as $field) {
            $widget->add_control(self::PREFIX . $field, [
                'label' => self::LABELS[$field],
                'type' => Controls_Manager::COLOR,
                'alpha' => false,
                'global' => ['active' => false],
                'condition' => $custom,
            ]);
        }
        $widget->end_controls_section();
    }

    /** @param array<int,array<string,mixed>> $elements */
    public static function syncElementorPage(int $pageId, array $elements): void
    {
        if ($pageId <= 0 || wp_is_post_revision($pageId)) {
            return;
        }

        $overrides = [];
        foreach (self::bookingWidgets($elements) as $settings) {
            if (($settings['enable_patient_history_access'] ?? '') === 'yes' && ($settings[self::SWITCH] ?? '') === 'yes') {
                $overrides = self::overrides($settings);
                break;
            }
        }

        if ($overrides === []) {
            delete_post_meta($pageId, ReturningPatientEmailTemplate::PAGE_META);
            return;
        }

        update_post_meta($pageId, ReturningPatientEmailTemplate::PAGE_META, $overrides);
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,array<string,string>>
     */
    public static function overrides(array $settings): array
    {
        $overrides = [];
        foreach (array_keys(ReturningPatientEmailTemplate::types()) as $type) {
            $input = [];
            foreach (self::widgetFields($type) as $field) {
                $input[$field] = (string) ($settings[self::PREFIX . $type . '_' . $field] ?? '');
            }
            $text = ReturningPatientEmailTemplate::sanitizeText($type, $input, false);
            if ($text !== []) {
                $overrides[$type] = $text;
            }
        }

        $branding = ['logo_url' => (string) ($settings[self::PREFIX . 'logo']['url'] ?? '')];
        foreach (ReturningPatientEmailTemplate::COLOR_FIELDS as $field) {
            $branding[$field] = (string) ($settings[self::PREFIX . $field] ?? '');
        }
        $branding = ReturningPatientEmailTemplate::sanitizeBranding($branding, false);
        if ($branding !== []) {
            $overrides['branding'] = $branding;
        }

        return $overrides;
    }

    /** @return list<string> */
    private static function widgetFields(string $type): array
    {
        return array_values(array_intersect(self::WIDGET_FIELDS, ReturningPatientEmailTemplate::fields($type)));
    }

    /**
     * @param array<int,array<string,mixed>> $elements
     * @return list<array<string,mixed>>
     */
    private static function bookingWidgets(array $elements): array
    {
        $found = [];
        foreach ($elements as $element) {
            if (($element['widgetType'] ?? '') === 'cliniko_stripe_payment' && is_array($element['settings'] ?? null)) {
                $found[] = $element['settings'];
            }
            if (!empty($element['elements']) && is_array($element['elements'])) {
                array_push($found, ...self::bookingWidgets($element['elements']));
            }
        }

        return $found;
    }
}
