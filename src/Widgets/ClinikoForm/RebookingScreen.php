<?php

namespace App\Widgets\ClinikoForm;

if (!defined('ABSPATH')) {
    exit;
}

final class RebookingScreen
{
    public const COPY = [
        'welcome_kicker' => ['Welcome caption', 'Secure online booking'],
        'welcome_title' => ['Welcome heading', 'Welcome to Easyscripts'],
        'welcome_text' => ['Welcome text', 'Choose how you’d like to begin. If you’ve booked {current_appointment_type} with us before, you can use your saved details to make things a little faster.'],
        'new_patient' => ['New patient button', "I'm a new patient"],
        'returning_patient' => ['Returning patient button', 'I have booked before'],
        'email_title' => ['Email heading', 'Enter your email'],
        'email_text' => ['Email text', 'Use the email address you booked with. We’ll send you a six-digit code.'],
        'email_label' => ['Email address field', 'Email address'],
        'send_code' => ['Send code button', 'Email me a code'],
        'code_title' => ['Verification heading', 'Enter your code'],
        'code_text' => ['Verification text', 'Enter the six-digit code from your email to see your rebooking options.'],
        'code_label' => ['Code field', '6-digit code'],
        'verify_code' => ['Verify button', 'Verify code'],
        'resend_code' => ['Send another code button', 'Send a new code'],
        'identity_title' => ['Shared email heading', 'Who is booking?'],
        'identity_text' => ['Shared email text', 'More than one person uses this email address. Enter the patient’s details so we can open the right records.'],
        'first_name_label' => ['First name field', 'First name'],
        'last_name_label' => ['Last name field', 'Last name'],
        'birth_date_label' => ['Date of birth field', 'Date of birth'],
        'confirm_identity' => ['Confirm patient button', 'Find my bookings'],
        'choices_title' => ['Appointment choices heading', 'Choose an appointment'],
        'choices_text' => ['Appointment choices text', 'Choose a type you’ve booked before or continue with this booking.'],
        'no_choices' => ['No rebooking options text', 'None of the appointment types you’ve booked are available to rebook online.'],
        'rebook' => ['Rebook link name (screen readers)', 'Book {appointment_type} again'],
        'rebook_action' => ['Rebook link action', 'Book again'],
        'redirecting' => ['Opening another page message', 'Opening {appointment_type}…'],
        'continue' => ['Continue button', 'Continue with {current_appointment_type}'],
        'back' => ['Back button', 'Back'],
        'loading_title' => ['Loading heading', 'Opening your saved details'],
        'loading_text' => ['Loading text', 'Please wait while we load your saved details.'],
        'review_title' => ['Review heading', 'Review saved details'],
        'review_text' => ['Review text', 'Check your details and update anything that’s changed.'],
        'review_medical' => ['Continue to medical details button', 'Continue to medical details'],
        'review_consent' => ['Continue to consent button', 'Continue to consent'],
        'review_time' => ['Choose time button', 'Choose appointment time'],
        'review_checkout' => ['Checkout button', 'Proceed to checkout'],
        'review_another_email' => ['Use another email button', 'Use another email'],
    ];

    /** @param array<string,mixed> $settings */
    public static function render(array $settings, bool $isEditor, int $pageId, string $typeId): void
    {
        if (
            !$isEditor
            && ($settings['rebooking_skip_for_logged_in_patient'] ?? '') === 'yes'
            && !empty($settings['authenticated_patient_booking_active'])
        ) {
            return;
        }

        $template = file_get_contents(__DIR__ . '/templates/returning-patient-screen.phtml');
        if ($template === false) {
            return;
        }

        $copy = [];
        foreach (self::COPY as $key => [, $default]) {
            $value = sanitize_textarea_field((string) ($settings['rebooking_' . $key] ?? $default));
            $copy[$key] = $value === '' && !str_ends_with($key, '_text') ? $default : $value;
        }
        $containerClass = sanitize_html_class(ltrim(trim((string) ($settings['rebooking_container_class'] ?? '')), '.'));
        $layoutDebug = ($settings['rebooking_layout_debug'] ?? '') === 'yes';
        $image = is_array($settings['rebooking_image'] ?? null) ? $settings['rebooking_image'] : [];
        $imageMarkup = self::renderImage($image, ($settings['rebooking_show_image'] ?? 'yes') === 'yes');
        $destinations = [];
        $setupNotes = [];
        if ($isEditor) {
            if (($settings['rebooking_destination'] ?? '') === 'yes') {
                $destinations['regular appointment type'] = RebookingDestinations::pageId($typeId);
            }
            $matchedType = RebookingDestinations::enabledMatchedType($settings);
            if ($matchedType !== '') {
                $destinations['matched appointment type'] = RebookingDestinations::pageId($matchedType);
            }

            if ($destinations === []) {
                $setupNotes[] = 'Patients cannot rebook on this page yet. Turn on “Use this page for returning patients” below Appointment Type.';
            } elseif (in_array(0, $destinations, true)) {
                $setupNotes[] = 'Publish this page, without a password, so returning patients can be sent here.';
            }
            if ($containerClass === '') {
                $setupNotes[] = 'Set “Headless container class to toggle” so your booking form stays hidden while this screen is open. Skip this if your form hides itself.';
            }
        }

        require __DIR__ . '/templates/returning-patient.phtml';
    }

    /** @param array<string,mixed> $image */
    private static function renderImage(array $image, bool $show): ?string
    {
        if (!$show) {
            return '';
        }

        $class = 'es-hpr-prompt-custom-image es-hpr-image';
        $id = (int) ($image['id'] ?? 0);
        $markup = $id > 0 ? wp_get_attachment_image($id, 'large', false, ['class' => $class]) : '';
        $url = esc_url((string) ($image['url'] ?? ''));
        if ($markup === '' && $url !== '') {
            $markup = '<img class="' . $class . '" src="' . $url . '" alt="">';
        }

        return $markup === '' ? null : '<div class="es-hpr-prompt-art">' . $markup . '</div>';
    }
}
