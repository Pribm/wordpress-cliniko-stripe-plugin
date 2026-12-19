<?php

namespace App\Service;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Emails sent while a returning patient opens their saved booking details.
 *
 * Wording is stored per email; branding is shared by all three. A booking page can
 * override both from the booking widget (saved with the page, never sent by the browser).
 */
final class ReturningPatientEmailTemplate
{
    public const CODE = 'returning_code';
    public const ACCESS = 'returning_access';
    public const SHARED = 'returning_shared';

    public const OPTION = 'wp_cliniko_returning_patient_email_templates';
    public const PAGE_META = '_cliniko_returning_patient_email';

    public const TEXT_FIELDS = ['subject', 'preheader', 'heading', 'body', 'code_label', 'links_text', 'button_text', 'footer'];
    public const BRAND_FIELDS = ['logo_url', 'background_color', 'card_color', 'text_color', 'button_color', 'button_text_color', 'code_background_color'];
    public const COLOR_FIELDS = ['background_color', 'card_color', 'text_color', 'button_color', 'button_text_color', 'code_background_color'];
    private const MULTILINE_FIELDS = ['body', 'links_text', 'footer'];

    /** @return array<string,string> Email type => admin label. */
    public static function types(): array
    {
        return [
            self::CODE => 'Returning patient code',
            self::ACCESS => 'Saved booking link',
            self::SHARED => 'Shared email notice',
        ];
    }

    /** @return list<string> Text fields the email uses. */
    public static function fields(string $type): array
    {
        return match (self::normalizeType($type)) {
            self::SHARED => ['subject', 'preheader', 'heading', 'body', 'footer'],
            default => self::TEXT_FIELDS,
        };
    }

    /** @return array<string,string> */
    public static function brandingDefaults(): array
    {
        $verification = PatientVerificationEmailTemplate::get();
        return [
            'logo_url' => (string) ($verification['logo_url'] ?? ''),
            'background_color' => (string) ($verification['background_color'] ?? '#f3f4f6'),
            'card_color' => (string) ($verification['card_color'] ?? '#ffffff'),
            'text_color' => (string) ($verification['text_color'] ?? '#1f2937'),
            'button_color' => (string) ($verification['button_color'] ?? '#2563eb'),
            'button_text_color' => (string) ($verification['button_text_color'] ?? '#ffffff'),
            'code_background_color' => '#f1f5f9',
        ];
    }

    /** @return array<string,string> */
    public static function textDefaults(string $type): array
    {
        $ignore = 'If you did not request this email, you can ignore it.';

        return match (self::normalizeType($type)) {
            self::ACCESS => [
                'subject' => 'Your {appointment_type} access details',
                'preheader' => 'Your code to reopen your saved booking details.',
                'heading' => 'Your saved booking details',
                'body' => 'Use the code below to reopen your most recent {appointment_type} booking. Enter it on the form within {expires_minutes} minutes.',
                'code_label' => 'Your 6-digit code',
                'links_text' => 'Prefer not to type the code? This secure link expires in {link_expires_minutes} minutes.',
                'button_text' => 'Open your saved details',
                'footer' => $ignore,
            ],
            self::SHARED => [
                'subject' => 'About your request to open saved booking details',
                'preheader' => 'Saved details can’t be opened from a shared email address.',
                'heading' => 'We couldn’t open your saved details',
                'body' => "Someone asked to open saved booking details for this email address.\n\nMore than one patient uses this email address, so saved details can’t be opened from it. You can still book by filling in the form, or contact the clinic for help.",
                'footer' => $ignore,
            ],
            default => [
                'subject' => 'Your booking verification code',
                'preheader' => 'Your code to book with {site_name} again.',
                'heading' => 'Your verification code',
                'body' => 'Enter this code on the booking page within {expires_minutes} minutes.',
                'code_label' => 'Your 6-digit code',
                'links_text' => 'Or choose a type you’ve booked before to book it again. These links expire in {link_expires_minutes} minutes.',
                'button_text' => 'Book {appointment_type} again',
                'footer' => $ignore,
            ],
        };
    }

    /** @return array<string,string> Saved wording and branding, before any page override. */
    public static function get(string $type): array
    {
        $type = self::normalizeType($type);
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $text = is_array($stored[$type] ?? null) ? $stored[$type] : [];
        $branding = is_array($stored['branding'] ?? null) ? $stored['branding'] : [];

        return array_merge(
            self::textDefaults($type),
            array_intersect_key($text, self::textDefaults($type)),
            self::brandingDefaults(),
            array_intersect_key($branding, self::brandingDefaults())
        );
    }

    /** @return array<string,string> The template for one booking page, with its widget overrides. */
    public static function forPage(string $type, int $pageId): array
    {
        $template = self::get($type);
        foreach (self::pageOverrides($type, $pageId) as $key => $value) {
            $template[$key] = $value;
        }

        return $template;
    }

    /** @return array<string,string> */
    public static function pageOverrides(string $type, int $pageId): array
    {
        $page = $pageId > 0 ? get_post($pageId) : null;
        if ($page === null || $page->post_status !== 'publish') {
            return [];
        }

        $stored = get_post_meta($pageId, self::PAGE_META, true);
        if (!is_array($stored)) {
            return [];
        }

        $type = self::normalizeType($type);
        $overrides = array_merge(
            is_array($stored['branding'] ?? null) ? $stored['branding'] : [],
            is_array($stored[$type] ?? null) ? $stored[$type] : []
        );

        return array_filter(
            array_intersect_key($overrides, array_flip(array_merge(self::fields($type), self::BRAND_FIELDS))),
            static fn ($value): bool => is_string($value) && $value !== ''
        );
    }

    /**
     * Saves the admin form. Branding is shared, so saving one email updates it for all three.
     *
     * @param mixed $text
     * @param mixed $branding
     */
    public static function save(string $type, $text, $branding): void
    {
        $type = self::normalizeType($type);
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $stored[$type] = self::sanitizeText($type, $text, true);
        $stored['branding'] = self::sanitizeBranding($branding, true);
        update_option(self::OPTION, $stored, false);
    }

    public static function reset(string $type): void
    {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        unset($stored[self::normalizeType($type)]);
        update_option(self::OPTION, $stored, false);
    }

    /**
     * @param mixed $input
     * @return array<string,string> With $fillDefaults, blank fields get the default; otherwise they are dropped.
     */
    public static function sanitizeText(string $type, $input, bool $fillDefaults): array
    {
        $input = is_array($input) ? $input : [];
        $defaults = self::textDefaults($type);
        $result = [];
        foreach (self::fields($type) as $key) {
            $raw = trim((string) ($input[$key] ?? ''));
            $value = in_array($key, self::MULTILINE_FIELDS, true) ? sanitize_textarea_field($raw) : sanitize_text_field($raw);
            if ($value === '' && $fillDefaults) {
                $value = $defaults[$key];
            }
            if ($value !== '') {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param mixed $input
     * @return array<string,string>
     */
    public static function sanitizeBranding($input, bool $fillDefaults): array
    {
        $input = is_array($input) ? $input : [];
        $defaults = self::brandingDefaults();
        $result = [];
        $logo = esc_url_raw(trim((string) ($input['logo_url'] ?? '')));
        if ($logo !== '' || $fillDefaults) {
            $result['logo_url'] = $logo;
        }
        foreach (self::COLOR_FIELDS as $key) {
            $color = sanitize_hex_color((string) ($input[$key] ?? ''));
            if (is_string($color) && $color !== '') {
                $result[$key] = $color;
            } elseif ($fillDefaults) {
                $result[$key] = $defaults[$key];
            }
        }

        return $result;
    }

    /**
     * @param array<string,string> $template
     * @param array<string,string> $vars appointment_type, expires_minutes, link_expires_minutes
     */
    public static function subject(array $template, array $vars = []): string
    {
        return self::replace($template['subject'], $vars);
    }

    /**
     * Builds the email. The code and links are always included and cannot be edited away.
     *
     * @param array<string,string> $template
     * @param array<string,string> $vars appointment_type, expires_minutes, link_expires_minutes
     * @param list<array{label:string,url:string}> $links
     */
    public static function render(array $template, array $vars = [], string $code = '', array $links = []): string
    {
        $color = static fn (string $key): string => esc_attr($template[$key] ?? self::brandingDefaults()[$key]);
        $text = static fn (string $key): string => nl2br(esc_html(self::replace((string) ($template[$key] ?? ''), $vars)), false);
        $font = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

        $logo = trim((string) ($template['logo_url'] ?? ''));
        $html = $logo !== ''
            ? '<img src="' . esc_url($logo) . '" alt="' . esc_attr((string) get_bloginfo('name')) . '" style="display:block;max-width:180px;max-height:64px;margin:0 0 28px;border:0">'
            : '';
        $html .= '<h1 style="margin:0 0 16px;font-size:24px;line-height:1.3;font-weight:700;color:' . $color('text_color') . '">' . $text('heading') . '</h1>';
        $html .= '<p style="margin:0;font-size:16px;line-height:1.6">' . $text('body') . '</p>';

        if ($code !== '') {
            $html .= '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:28px 0 0"><tr>'
                . '<td style="background:' . $color('code_background_color') . ';border-radius:10px;padding:16px 24px">'
                . '<div style="font-size:12px;line-height:1.4;letter-spacing:.06em;text-transform:uppercase;opacity:.7">' . $text('code_label') . '</div>'
                . '<strong style="display:block;margin-top:6px;font-size:32px;line-height:1.2;letter-spacing:.3em;font-weight:700">' . esc_html($code) . '</strong>'
                . '</td></tr></table>';
        }

        if ($links !== []) {
            $html .= '<p style="margin:28px 0 0;font-size:15px;line-height:1.6">' . $text('links_text') . '</p>';
            foreach ($links as $link) {
                $label = self::replace((string) ($template['button_text'] ?? ''), ['appointment_type' => $link['label']] + $vars);
                $html .= '<p style="margin:12px 0 0"><a href="' . esc_url($link['url']) . '" style="display:inline-block;background:' . $color('button_color')
                    . ';color:' . $color('button_text_color') . ';text-decoration:none;padding:12px 22px;border-radius:8px;font-size:15px;font-weight:600;line-height:1.3">'
                    . esc_html($label) . '</a></p>';
            }
        }

        $html .= '<p style="margin:32px 0 0;font-size:13px;line-height:1.5;opacity:.7">' . $text('footer') . '</p>';

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;padding:0;background:' . $color('background_color') . '">'
            . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent">' . esc_html(self::replace((string) ($template['preheader'] ?? ''), $vars)) . '</div>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:' . $color('background_color') . '"><tr><td align="center" style="padding:32px 16px">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:560px;background:' . $color('card_color') . ';border-radius:12px"><tr>'
            . '<td style="padding:36px 32px;' . $font . ';color:' . $color('text_color') . '">' . $html . '</td>'
            . '</tr></table></td></tr></table></body></html>';
    }

    /** @param array<string,string> $vars */
    private static function replace(string $value, array $vars): string
    {
        $label = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags((string) ($vars['appointment_type'] ?? ''))));

        return strtr($value, [
            '{site_name}' => (string) get_bloginfo('name'),
            '{appointment_type}' => $label !== '' ? $label : 'appointment',
            '{expires_minutes}' => (string) ($vars['expires_minutes'] ?? '10'),
            '{link_expires_minutes}' => (string) ($vars['link_expires_minutes'] ?? '30'),
        ]);
    }

    public static function normalizeType(string $type): string
    {
        return array_key_exists($type, self::types()) ? $type : self::CODE;
    }
}
