<?php

use App\Widgets\ClinikoForm\PatientEmailSettings;
use App\Widgets\ClinikoForm\RebookingScreen;
use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Typography;

if (!defined('ABSPATH')) {
    exit;
}

function register_returning_patient_controls($widget): void
{
    $customForm = ['appointment_source' => 'custom_form'];
    $historyEnabled = $customForm + ['enable_patient_history_access' => 'yes'];
    $headless = $historyEnabled + ['form_type' => 'headless'];
    $welcomeKeys = array_fill_keys(['welcome_kicker', 'welcome_title', 'welcome_text', 'new_patient', 'returning_patient'], true);

    $widget->start_controls_section('rebooking_onboarding', [
        'label' => 'Onboarding',
        'tab' => Controls_Manager::TAB_CONTENT,
        'condition' => $customForm,
    ]);
    $widget->add_control('enable_patient_history_access', [
        'label' => 'Enable Returning Patient Access',
        'type' => Controls_Manager::SWITCHER,
        'label_on' => 'Yes',
        'label_off' => 'No',
        'return_value' => 'yes',
        'default' => 'no',
        'description' => 'Let returning patients verify their email and retrieve their saved booking details.',
    ]);
    $widget->add_control('rebooking_container_class', [
        'label' => 'Headless container class to toggle',
        'type' => Controls_Manager::TEXT,
        'placeholder' => 'booking-container',
        'description' => 'Enter one CSS class without the leading dot. This container is hidden while onboarding is open and shown again when onboarding hands control to the headless booking form.',
        'condition' => $headless,
    ]);
    $widget->add_control('rebooking_skip_for_logged_in_patient', [
        'label' => 'Skip onboarding for logged-in patients',
        'type' => Controls_Manager::SWITCHER,
        'label_on' => 'Yes',
        'label_off' => 'No',
        'return_value' => 'yes',
        'default' => 'no',
        'description' => 'When enabled, verified Cliniko patient accounts skip this screen. Ordinary WordPress logins still see onboarding.',
        'condition' => $headless,
    ]);
    $widget->add_control('rebooking_show_image', [
        'label' => 'Show welcome image', 'type' => Controls_Manager::SWITCHER, 'default' => 'yes', 'return_value' => 'yes',
        'condition' => $headless,
    ]);
    $widget->add_control('rebooking_image', [
        'label' => 'Welcome image', 'type' => Controls_Manager::MEDIA,
        'condition' => $headless + ['rebooking_show_image' => 'yes'],
    ]);
    register_returning_patient_copy_controls($widget, array_intersect_key(RebookingScreen::COPY, $welcomeKeys), $headless);
    $widget->end_controls_section();

    $widget->start_controls_section('rebooking_content', [
        'label' => 'Returning Patient Flow',
        'tab' => Controls_Manager::TAB_CONTENT,
        'condition' => $historyEnabled,
    ]);
    $widget->add_control('patient_history_access_placement_mode', [
        'label' => 'Returning Patient Access Placement',
        'type' => Controls_Manager::SELECT,
        'default' => 'first_question',
        'options' => [
            'first_question' => 'Before First Question',
            'before_specific_question' => 'Before Specific Question',
            'after_specific_question' => 'After Specific Question',
        ],
        'description' => 'Defaults to the first questionnaire block. Use a specific question anchor if you want to place it deeper in the form.',
    ]);
    $widget->add_control('patient_history_access_anchor_question', [
        'label' => 'Question Anchor',
        'type' => Controls_Manager::TEXT,
        'placeholder' => 'Section Name :: Question Name',
        'condition' => ['patient_history_access_placement_mode!' => 'first_question'],
        'description' => 'Use the exact question label, or "Section Name :: Question Name" to disambiguate duplicates. If blank or unmatched, the CTA falls back to the first question.',
    ]);
    $widget->add_control('patient_history_access_limit', [
        'label' => 'Past Appointments Limit',
        'type' => Controls_Manager::NUMBER,
        'min' => 1,
        'max' => 10,
        'step' => 1,
        'default' => 5,
        'description' => 'Maximum number of past appointments to load from Cliniko for the secure retrieval panel.',
    ]);
    register_returning_patient_copy_controls($widget, array_diff_key(RebookingScreen::COPY, $welcomeKeys), $headless);
    $widget->end_controls_section();

    PatientEmailSettings::registerControls($widget);
}

/**
 * @param array<string,array{string,string}> $fields
 * @param array<string,string> $condition
 */
function register_returning_patient_copy_controls($widget, array $fields, array $condition): void
{
    foreach ($fields as $key => [$label, $default]) {
        $control = [
            'label' => $label,
            'type' => str_ends_with($key, '_text') || $key === 'no_choices' ? Controls_Manager::TEXTAREA : Controls_Manager::TEXT,
            'default' => $default,
            'condition' => $condition,
        ];
        if (in_array($key, ['rebook', 'continue', 'welcome_text'], true)) {
            $placeholder = $key === 'rebook' ? '{appointment_type}' : '{current_appointment_type}';
            $control['description'] = 'Use ' . $placeholder . ' to show the appointment type.';
        }
        $widget->add_control('rebooking_' . $key, $control);
    }
}

function register_returning_patient_style_controls($widget): void
{
    $widget->start_controls_section('rebooking_style', [
        'label' => 'Returning Patient Screen',
        'tab' => Controls_Manager::TAB_STYLE,
        'condition' => ['appointment_source' => 'custom_form', 'enable_patient_history_access' => 'yes', 'form_type' => 'headless'],
    ]);

    $screen = '{{WRAPPER}} .es-hpr-widget';
    $shell = 'html body {{WRAPPER}} .es-hpr-widget.es-hpr-shell';
    $shellEditor = $shell . '[data-es-hpr-editor]';
    $card = '{{WRAPPER}} .es-hpr-card';
    $buttons = '{{WRAPPER}} .es-hpr-widget .es-hpr-btn';
    foreach ([
        'surface' => ['Card background', '--es-hpr-card-background'],
        'text_color' => ['Text colour', '--es-hpr-copy-color'],
        'title_color' => ['Heading colour', '--es-hpr-title-color'],
        'accent' => ['Button and accent colour', '--es-hpr-accent'],
        'button_text' => ['Primary button text', '--es-hpr-btn-text'],
        'button_hover' => ['Button hover colour', '--es-hpr-accent-dark'],
    ] as $key => [$label, $property]) {
        $widget->add_control('rebooking_' . $key, [
            'label' => $label, 'type' => Controls_Manager::COLOR,
            'selectors' => [$screen => $property . ': {{VALUE}};'],
        ]);
    }

    foreach ([
        'text' => ['Text typography', $screen],
        'headings' => ['Heading typography', '{{WRAPPER}} .es-hpr-title, {{WRAPPER}} .es-hpr-prompt-title'],
        'button' => ['Button typography', $buttons],
    ] as $key => [$label, $selector]) {
        $widget->add_group_control(Group_Control_Typography::get_type(), [
            'name' => 'rebooking_' . $key . '_typography', 'label' => $label, 'selector' => $selector,
        ]);
    }
    $widget->add_group_control(Group_Control_Border::get_type(), ['name' => 'rebooking_card_border', 'selector' => $card]);
    $widget->add_group_control(Group_Control_Box_Shadow::get_type(), [
        'name' => 'rebooking_card_shadow',
        'label' => 'Card shadow',
        'selector' => $card,
    ]);

    $widget->add_responsive_control('rebooking_fixed_navbar_height', [
        'label' => 'Fixed navbar height',
        'type' => Controls_Manager::SLIDER,
        'size_units' => ['px', 'vh'],
        'range' => [
            'px' => ['min' => 0, 'max' => 400],
            'vh' => ['min' => 0, 'max' => 50],
        ],
        'description' => 'Total height of fixed headers and navigation bars above the onboarding screen. The screen reserves this space and centers the card below it.',
        'selectors' => [
            $shell => '--es-hpr-navbar-height: {{SIZE}}{{UNIT}} !important;',
        ],
    ]);
    $widget->add_control('rebooking_layout_debug', [
        'label' => 'Show layout debug boxes',
        'type' => Controls_Manager::SWITCHER,
        'return_value' => 'yes',
        'default' => 'no',
        'description' => 'Temporarily outlines the reserved navbar area, remaining screen area, and onboarding card.',
    ]);
    $widget->add_responsive_control('rebooking_container_min_height', [
        'label' => 'Container minimum height',
        'type' => Controls_Manager::SLIDER,
        'size_units' => ['px', 'vh'],
        'range' => [
            'px' => ['min' => 0, 'max' => 1600],
            'vh' => ['min' => 0, 'max' => 150],
        ],
        'description' => 'Sets a minimum height while keeping the container at least as tall as the viewport area below the fixed navbar.',
        'selectors' => [
            $shell => '--es-hpr-container-min-height: {{SIZE}}{{UNIT}} !important; min-height: max(calc(100vh - var(--es-hpr-navbar-height)), {{SIZE}}{{UNIT}}) !important; min-height: max(calc(100dvh - var(--es-hpr-navbar-height)), {{SIZE}}{{UNIT}}) !important;',
            $shellEditor => '--es-hpr-container-min-height: {{SIZE}}{{UNIT}} !important; min-height: max(calc(100vh - var(--es-hpr-navbar-height)), {{SIZE}}{{UNIT}}) !important; min-height: max(calc(100dvh - var(--es-hpr-navbar-height)), {{SIZE}}{{UNIT}}) !important;',
        ],
    ]);
    $widget->add_responsive_control('rebooking_card_horizontal_alignment', [
        'label' => 'Card horizontal alignment',
        'type' => Controls_Manager::CHOOSE,
        'options' => [
            'flex-start' => ['title' => 'Left', 'icon' => 'eicon-h-align-left'],
            'center' => ['title' => 'Center', 'icon' => 'eicon-h-align-center'],
            'flex-end' => ['title' => 'Right', 'icon' => 'eicon-h-align-right'],
        ],
        'selectors' => [
            $shell => 'justify-content: {{VALUE}} !important;',
            $shellEditor => 'justify-content: {{VALUE}} !important;',
        ],
    ]);
    $widget->add_responsive_control('rebooking_card_vertical_alignment', [
        'label' => 'Card vertical alignment',
        'type' => Controls_Manager::CHOOSE,
        'options' => [
            'flex-start' => ['title' => 'Top', 'icon' => 'eicon-v-align-top'],
            'center' => ['title' => 'Middle', 'icon' => 'eicon-v-align-middle'],
            'flex-end' => ['title' => 'Bottom', 'icon' => 'eicon-v-align-bottom'],
        ],
        'selectors' => [
            $shell => 'align-items: {{VALUE}} !important;',
            $shellEditor => 'align-items: {{VALUE}} !important;',
        ],
    ]);

    foreach ([
        'card_margin' => ['Card margin', $card, 'margin'],
        'card_padding' => ['Card padding', '{{WRAPPER}} .es-hpr-body', 'padding'],
        'card_radius' => ['Card corner radius', $card, 'border-radius'],
        'button_padding' => ['Button padding', $buttons, 'padding'],
        'button_radius' => ['Button corner radius', $buttons, 'border-radius'],
    ] as $key => [$label, $selector, $property]) {
        $widget->add_responsive_control('rebooking_' . $key, [
            'label' => $label, 'type' => Controls_Manager::DIMENSIONS, 'size_units' => ['px', 'em', '%'],
            'selectors' => [$selector => $property . ': {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};'],
        ]);
    }

    foreach ([
        'card_width' => ['Maximum card width', $card, 'max-width'],
        'image_width' => ['Image width', '{{WRAPPER}} .es-hpr-image', 'width'],
        'spacing' => ['Space between elements', $screen, '--es-hpr-gap'],
    ] as $key => [$label, $selector, $property]) {
        $widget->add_responsive_control('rebooking_' . $key, [
            'label' => $label, 'type' => Controls_Manager::SLIDER, 'size_units' => ['px', '%', 'rem'],
            'range' => ['px' => ['min' => 0, 'max' => 1200], 'rem' => ['min' => 0, 'max' => 75]],
            'selectors' => [$selector => $property . ': {{SIZE}}{{UNIT}};'],
        ]);
    }
    $widget->add_responsive_control('rebooking_image_alignment', [
        'label' => 'Image alignment', 'type' => Controls_Manager::CHOOSE,
        'options' => [
            'start' => ['title' => 'Left', 'icon' => 'eicon-h-align-left'],
            'center' => ['title' => 'Center', 'icon' => 'eicon-h-align-center'],
            'end' => ['title' => 'Right', 'icon' => 'eicon-h-align-right'],
        ],
        'selectors' => ['{{WRAPPER}} .es-hpr-image' => 'justify-self: {{VALUE}};'],
    ]);
    $widget->end_controls_section();
}
