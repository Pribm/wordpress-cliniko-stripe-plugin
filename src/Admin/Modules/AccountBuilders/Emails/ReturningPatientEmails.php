<?php

namespace App\Admin\Modules\AccountBuilders\Emails;

use App\Admin\Modules\AccountBuilders\AccountBuilders;
use App\Service\NotificationService;
use App\Service\ReturningPatientEmailTemplate;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Account Builders > Emails tabs for the emails sent in the returning-patient flow.
 */
final class ReturningPatientEmails
{
    private const SAVE_ACTION = 'wp_cliniko_save_returning_patient_email';
    private const RESET_ACTION = 'wp_cliniko_reset_returning_patient_email';
    private const PREVIEW_ACTION = 'wp_cliniko_preview_returning_patient_email';

    private const LABELS = [
        'subject' => 'Email subject',
        'preheader' => 'Preview text',
        'heading' => 'Heading',
        'body' => 'Message',
        'code_label' => 'Code label',
        'links_text' => 'Text above the buttons',
        'button_text' => 'Button label',
        'footer' => 'Footer',
        'logo_url' => 'Logo URL',
        'background_color' => 'Page background',
        'card_color' => 'Email background',
        'text_color' => 'Text',
        'button_color' => 'Button',
        'button_text_color' => 'Button text',
        'code_background_color' => 'Code background',
    ];

    public static function init(): void
    {
        add_action('admin_post_' . self::SAVE_ACTION, [self::class, 'save']);
        add_action('admin_post_' . self::RESET_ACTION, [self::class, 'reset']);
        add_action('wp_ajax_' . self::PREVIEW_ACTION, [self::class, 'preview']);
    }

    public static function isType(string $type): bool
    {
        return array_key_exists($type, ReturningPatientEmailTemplate::types());
    }

    /** @return array<string,string> Field => label, for the widget controls. */
    public static function labels(): array
    {
        return self::LABELS;
    }

    public static function renderPage(string $type): void
    {
        $type = ReturningPatientEmailTemplate::normalizeType($type);
        $template = ReturningPatientEmailTemplate::get($type);
        $fields = ReturningPatientEmailTemplate::fields($type);
        $hasCode = in_array('code_label', $fields, true);
        $title = ReturningPatientEmailTemplate::types()[$type];
        $descriptions = [
            ReturningPatientEmailTemplate::CODE => 'Sent when a patient chooses “I’ve booked before” and enters their email. It contains the 6-digit code and, when the email belongs to one person, a button for each appointment type they can book again.',
            ReturningPatientEmailTemplate::ACCESS => 'Sent by the older returning-patient access on booking forms. It contains the 6-digit code and a secure link that reopens the patient’s most recent booking of that type.',
            ReturningPatientEmailTemplate::SHARED => 'Sent by the older access instead of a code when several patients share the email address, because their saved details can’t be opened from a shared inbox.',
        ];
        $variables = $hasCode
            ? ['{site_name}', '{appointment_type}', '{expires_minutes}', '{link_expires_minutes}']
            : ['{site_name}'];
        $resetUrl = wp_nonce_url(
            add_query_arg(['action' => self::RESET_ACTION, 'template_type' => $type], admin_url('admin-post.php')),
            self::RESET_ACTION
        );
        if (function_exists('wp_enqueue_media')) {
            wp_enqueue_media();
        }
        ?>
        <div class="wrap es-email-builder">
            <h1>Email templates</h1>
            <p>Customize branded patient emails and preview how they will appear.</p>
            <nav class="nav-tab-wrapper es-email-builder__tabs" aria-label="Email templates">
                <?php foreach (PatientVerificationEmails::templateTabs() as $tabType => $label) : ?>
                    <a class="nav-tab <?php echo $type === $tabType ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(AccountBuilders::url(AccountBuilders::TAB_EMAILS, ['email_template' => $tabType])); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
            <h2 class="es-email-builder__template-title"><?php echo esc_html($title); ?></h2>
            <p><?php echo esc_html($descriptions[$type]); ?></p>
            <?php if (isset($_GET['email_template_updated'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Email template saved.</p></div>
            <?php endif; ?>
            <?php if (isset($_GET['email_template_reset'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Email wording restored to its defaults.</p></div>
            <?php endif; ?>
            <?php if (isset($_GET['email_test'])) : ?>
                <div class="notice notice-<?php echo $_GET['email_test'] === 'sent' ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html($_GET['email_test'] === 'sent'
                    ? 'Test email sent to ' . wp_get_current_user()->user_email . '. It uses the saved template and a sample code.'
                    : 'The test email could not be sent. Check your site’s email settings.'); ?></p></div>
            <?php endif; ?>

            <div class="es-email-builder__grid">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="es-email-builder__editor" data-es-returning-email-form>
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE_ACTION); ?>">
                    <input type="hidden" name="template_type" value="<?php echo esc_attr($type); ?>">
                    <?php wp_nonce_field(self::SAVE_ACTION); ?>

                    <section class="es-email-panel">
                        <h2>Message</h2>
                        <?php foreach ($fields as $key) : ?>
                            <?php self::field('template', $key, $template[$key]); ?>
                        <?php endforeach; ?>
                    </section>

                    <section class="es-email-panel">
                        <h2>Branding</h2>
                        <p class="description">Shared by all three returning-patient emails.</p>
                        <div class="es-email-field">
                            <span><?php echo esc_html(self::LABELS['logo_url']); ?></span>
                            <div class="es-email-logo-row">
                                <input type="url" name="branding[logo_url]" value="<?php echo esc_attr($template['logo_url']); ?>">
                                <button type="button" class="button" data-es-choose-logo>Choose image</button>
                            </div>
                        </div>
                        <div class="es-email-colors">
                            <?php foreach (ReturningPatientEmailTemplate::COLOR_FIELDS as $key) : ?>
                                <?php if (!$hasCode && in_array($key, ['button_color', 'button_text_color', 'code_background_color'], true)) : ?>
                                    <input type="hidden" name="branding[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($template[$key]); ?>">
                                    <?php continue; ?>
                                <?php endif; ?>
                                <label class="es-email-color"><span><?php echo esc_html(self::LABELS[$key]); ?></span><input type="color" name="branding[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($template[$key]); ?>"></label>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <section class="es-email-panel">
                        <h2>Available variables</h2>
                        <p><?php foreach ($variables as $variable) : ?><code><?php echo esc_html($variable); ?></code> <?php endforeach; ?></p>
                        <p class="description"><?php echo esc_html($hasCode
                            ? 'The 6-digit code and the secure buttons are always added to the email and cannot be removed. In the button label, {appointment_type} is the type each button books.'
                            : 'This email never contains a code or link.'); ?></p>
                        <p class="description">Each booking widget can change this wording and branding for its own page, in the widget’s Patient Emails section in Elementor.</p>
                    </section>

                    <div class="es-email-builder__actions">
                        <?php submit_button('Save email template', 'primary', 'submit', false); ?>
                        <button type="submit" class="button" name="send_test" value="1">Save and send me a test</button>
                        <a class="button-link" href="<?php echo esc_url($resetUrl); ?>" onclick="return confirm('Restore the default wording for this email?')">Reset wording</a>
                    </div>
                </form>

                <aside class="es-email-builder__preview-column">
                    <div class="es-email-panel es-email-builder__preview-toolbar">
                        <strong>Live preview</strong>
                        <button type="button" class="button" data-email-width="360">Mobile</button>
                        <button type="button" class="button" data-email-width="600">Desktop</button>
                    </div>
                    <div class="es-email-panel es-email-inbox-preview">
                        <strong data-es-preview-subject></strong>
                        <span data-es-preview-preheader></span>
                    </div>
                    <div class="es-returning-email-frame" data-es-preview-shell>
                        <iframe title="Email preview" data-es-preview-frame sandbox="allow-same-origin"></iframe>
                    </div>
                </aside>
            </div>
        </div>
        <style>
            .es-email-builder__grid{display:grid;grid-template-columns:minmax(0,7fr) minmax(340px,5fr);gap:24px;align-items:start;max-width:1280px}
            .es-email-builder__tabs{margin:20px 0 22px}.es-email-builder__template-title{margin-bottom:4px}
            .es-email-panel{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:20px;margin:0 0 18px}
            .es-email-panel h2{margin-top:0}.es-email-field{display:block;margin:0 0 16px}.es-email-field>span{display:block;font-weight:600;margin-bottom:6px}
            .es-email-field input[type=text],.es-email-field input[type=url],.es-email-field textarea{width:100%}
            .es-email-logo-row{display:flex;gap:8px}.es-email-logo-row input{flex:1}
            .es-email-colors{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.es-email-color{display:flex;align-items:center;justify-content:space-between;gap:12px}
            .es-email-color input{width:52px;height:34px;padding:2px}.es-email-builder__actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
            .es-email-builder__preview-column{position:sticky;top:46px}.es-email-builder__preview-toolbar{display:flex;gap:8px;align-items:center}.es-email-builder__preview-toolbar strong{margin-right:auto}
            .es-email-inbox-preview{display:flex;gap:8px;white-space:nowrap;overflow:hidden}.es-email-inbox-preview strong{flex:0 0 auto}.es-email-inbox-preview span{color:#646970;overflow:hidden;text-overflow:ellipsis}
            .es-returning-email-frame{max-width:600px;margin:auto;transition:max-width .2s}
            .es-returning-email-frame iframe{display:block;width:100%;height:640px;border:1px solid #dcdcde;border-radius:8px;background:#fff}
            @media(max-width:960px){.es-email-builder__grid{grid-template-columns:1fr}.es-email-builder__preview-column{position:static}}
        </style>
        <script>
            (() => {
                const form = document.querySelector('[data-es-returning-email-form]');
                if (!form) return;
                const frame = document.querySelector('[data-es-preview-frame]');
                const subject = document.querySelector('[data-es-preview-subject]');
                const preheader = document.querySelector('[data-es-preview-preheader]');
                const endpoint = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
                const nonce = <?php echo wp_json_encode(wp_create_nonce(self::PREVIEW_ACTION)); ?>;
                let timer = 0;
                let latest = 0;
                const refresh = async () => {
                    const request = ++latest;
                    const data = new FormData(form);
                    data.set('action', <?php echo wp_json_encode(self::PREVIEW_ACTION); ?>);
                    data.set('_ajax_nonce', nonce);
                    try {
                        const response = await fetch(endpoint, { method: 'POST', body: data, credentials: 'same-origin' });
                        const result = await response.json();
                        if (request !== latest || !result.success) return;
                        frame.srcdoc = result.data.html;
                        subject.textContent = result.data.subject;
                        preheader.textContent = '— ' + result.data.preheader;
                    } catch (error) {
                        subject.textContent = 'Preview unavailable';
                    }
                };
                const schedule = () => { clearTimeout(timer); timer = setTimeout(refresh, 250); };
                form.addEventListener('input', schedule);
                frame.addEventListener('load', () => {
                    const body = frame.contentDocument && frame.contentDocument.body;
                    if (body) frame.style.height = Math.max(360, body.scrollHeight + 4) + 'px';
                });
                document.querySelectorAll('[data-email-width]').forEach((button) => button.addEventListener('click', () => {
                    document.querySelector('[data-es-preview-shell]').style.maxWidth = button.dataset.emailWidth + 'px';
                    setTimeout(() => frame.dispatchEvent(new Event('load')), 250);
                }));
                const chooser = document.querySelector('[data-es-choose-logo]');
                if (chooser && window.wp && wp.media) {
                    chooser.addEventListener('click', () => {
                        const media = wp.media({ title: 'Choose logo', library: { type: 'image' }, multiple: false });
                        media.on('select', () => {
                            const input = form.elements['branding[logo_url]'];
                            input.value = media.state().get('selection').first().toJSON().url || '';
                            schedule();
                        });
                        media.open();
                    });
                } else if (chooser) {
                    chooser.hidden = true;
                }
                refresh();
            })();
        </script>
        <?php
    }

    public static function save(): void
    {
        self::authorize(self::SAVE_ACTION);
        $type = ReturningPatientEmailTemplate::normalizeType(sanitize_key((string) ($_POST['template_type'] ?? '')));
        ReturningPatientEmailTemplate::save(
            $type,
            isset($_POST['template']) ? wp_unslash($_POST['template']) : [],
            isset($_POST['branding']) ? wp_unslash($_POST['branding']) : []
        );

        $args = ['email_template' => $type, 'email_template_updated' => 1];
        if (!empty($_POST['send_test'])) {
            $args['email_test'] = self::deliverTest($type) ? 'sent' : 'failed';
        }
        wp_safe_redirect(AccountBuilders::url(AccountBuilders::TAB_EMAILS, $args));
        exit;
    }

    public static function reset(): void
    {
        self::authorize(self::RESET_ACTION);
        $type = ReturningPatientEmailTemplate::normalizeType(sanitize_key((string) ($_GET['template_type'] ?? '')));
        ReturningPatientEmailTemplate::reset($type);
        wp_safe_redirect(AccountBuilders::url(AccountBuilders::TAB_EMAILS, ['email_template' => $type, 'email_template_reset' => 1]));
        exit;
    }

    /** Renders the unsaved form for the live preview. */
    public static function preview(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
        }
        check_ajax_referer(self::PREVIEW_ACTION);

        $type = ReturningPatientEmailTemplate::normalizeType(sanitize_key((string) ($_POST['template_type'] ?? '')));
        $template = array_merge(
            ReturningPatientEmailTemplate::get($type),
            ReturningPatientEmailTemplate::sanitizeText($type, isset($_POST['template']) ? wp_unslash($_POST['template']) : [], true),
            ReturningPatientEmailTemplate::sanitizeBranding(isset($_POST['branding']) ? wp_unslash($_POST['branding']) : [], true)
        );
        [$vars, $code, $links] = self::sample($type);

        wp_send_json_success([
            'subject' => ReturningPatientEmailTemplate::subject($template, $vars),
            'preheader' => strtr($template['preheader'], ['{site_name}' => (string) get_bloginfo('name')]),
            'html' => ReturningPatientEmailTemplate::render($template, $vars, $code, $links),
        ]);
    }

    private static function deliverTest(string $type): bool
    {
        $email = (string) wp_get_current_user()->user_email;
        if ($email === '') {
            return false;
        }

        $template = ReturningPatientEmailTemplate::get($type);
        [$vars, $code, $links] = self::sample($type);

        return (new NotificationService())->sendHtmlEmail(
            $email,
            '[Test] ' . ReturningPatientEmailTemplate::subject($template, $vars),
            ReturningPatientEmailTemplate::render($template, $vars, $code, $links)
        );
    }

    /** @return array{0:array<string,string>,1:string,2:list<array{label:string,url:string}>} */
    private static function sample(string $type): array
    {
        $vars = ['appointment_type' => 'Initial consultation', 'expires_minutes' => '10', 'link_expires_minutes' => '15'];
        $url = home_url('/');

        return match ($type) {
            ReturningPatientEmailTemplate::SHARED => [$vars, '', []],
            ReturningPatientEmailTemplate::ACCESS => [$vars, '482913', [['label' => 'Initial consultation', 'url' => $url]]],
            default => [$vars, '482913', [
                ['label' => 'Initial consultation', 'url' => $url],
                ['label' => 'Follow-up consultation', 'url' => $url],
            ]],
        };
    }

    private static function field(string $group, string $key, string $value): void
    {
        $name = $group . '[' . $key . ']';
        $multiline = in_array($key, ['body', 'links_text', 'footer'], true);
        echo '<label class="es-email-field"><span>' . esc_html(self::LABELS[$key]) . '</span>';
        if ($multiline) {
            printf('<textarea name="%1$s" rows="%2$d">%3$s</textarea>', esc_attr($name), $key === 'body' ? 5 : 3, esc_textarea($value));
        } else {
            printf('<input type="text" name="%1$s" value="%2$s">', esc_attr($name), esc_attr($value));
        }
        echo '</label>';
    }

    private static function authorize(string $action): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer($action);
    }
}
