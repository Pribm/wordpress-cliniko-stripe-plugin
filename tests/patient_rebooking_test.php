<?php
declare(strict_types=1);

define('ABSPATH', dirname(__DIR__));
require ABSPATH . '/vendor/autoload.php';

use App\Admin\Modules\Integrations\ElementorTemplateSync;
use App\Contracts\ApiClientInterface;
use App\Contracts\ClientResponse;
use App\Service\NotificationService;
use App\Service\PatientAccessService;
use App\Service\PatientAccessTokenService;
use App\Widgets\ClinikoForm\RebookingDestinations;
use App\Service\ReturningPatientEmailTemplate;
use App\Widgets\ClinikoForm\PatientEmailSettings;
use App\Widgets\ClinikoForm\RebookingScreen;
use App\Widgets\ClinikoForm\ReturnPolicySettingsRegistry;

function get_transient(string $key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient(string $key, $value, int $ttl): bool { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient(string $key): bool { unset($GLOBALS['transients'][$key]); return true; }
function get_site_url(): string { return 'https://example.test'; }
function wp_salt(string $scheme): string { return 'rebooking-test'; }
function get_post(int $id): ?object { return $GLOBALS['pages'][$id] ?? null; }
function get_post_type(int $id): ?string { return get_post($id)->post_type ?? null; }
function get_permalink(int $id): string { return get_site_url() . '/' . get_post($id)->post_name . '/'; }
function wp_is_post_revision(int $id): bool { return false; }
function get_posts(array $parameters): array { return array_values(array_filter($GLOBALS['pages'], static fn ($page) => $page->post_status === 'publish')); }
function get_post_meta(int $id, string $key, bool $single): string|array { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta(int $id, string $key, string|array $value): bool { $GLOBALS['meta'][$id][$key] = $value; return true; }
function delete_post_meta(int $id, string $key): bool { unset($GLOBALS['meta'][$id][$key]); return true; }
function get_option(string $name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function update_option(string $name, $value, $autoload = false): bool { $GLOBALS['options'][$name] = $value; return true; }
function add_option(string $name, $value, string $deprecated, bool $autoload): bool
{
    return !isset($GLOBALS['options'][$name]) && update_option($name, $value);
}
function wp_strip_all_tags(string $value): string { return trim(strip_tags($value)); }
function esc_html($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value): string { return esc_html($value); }
function esc_url($value): string { return esc_html($value); }
function esc_url_raw(string $value): string { return $value; }
function sanitize_textarea_field(string $value): string { return trim(strip_tags($value)); }
function sanitize_html_class(string $value): string { return (string) preg_replace('/[^A-Za-z0-9_-]/', '', $value); }
function wp_json_encode($value, int $flags = 0): string { return json_encode($value, $flags); }
function get_bloginfo(string $show = ''): string { return 'Test Clinic'; }
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function sanitize_hex_color(string $value): ?string { return preg_match('/^#[0-9a-f]{6}$/i', $value) ? $value : null; }
function cliniko_client(bool $cached): ApiClientInterface { return $GLOBALS['cliniko']; }

function check_rebooking(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

final class RebookingMail extends NotificationService
{
    public array $messages = [];
    public array $subjects = [];

    public function sendGenericEmail(string $toEmail, string $subject, string $message, string $type = 'success'): bool
    {
        $this->messages[] = $message;
        return true;
    }

    public function sendHtmlEmail(string $toEmail, string $subject, string $html): bool
    {
        $this->subjects[] = $subject;
        $this->messages[] = $html;
        return true;
    }
}

final class RebookingCliniko implements ApiClientInterface
{
    public array $patients = [['id' => '31', 'email' => 'patient@example.test', 'first_name' => 'Sam']];
    public array $bookings = [];
    public array $sharedBookings = [];

    public function get(string $url): ClientResponse
    {
        $path = parse_url($url, PHP_URL_PATH);
        if ($path === 'bookings') {
            check_rebooking(!str_contains(urldecode($url), 'q[]=ends_at:'), 'The booking lookup must include appointments that have not ended.');
        }
        return match ($path) {
            'patients' => new ClientResponse(['patients' => $this->patients]),
            'patients/31' => new ClientResponse($this->patients[0]),
            'bookings' => preg_match('/patient_ids:~(32|33|34)/', urldecode($url), $id)
                ? new ClientResponse(['bookings' => array_values(array_filter($this->sharedBookings, static fn (array $row): bool => $row['patient_id'] === $id[1]))])
                : (str_contains($url, 'page=2')
                ? new ClientResponse(['bookings' => array_slice($this->bookings, 2)])
                : new ClientResponse(['bookings' => array_slice($this->bookings, 0, 2), 'links' => ['next' => 'bookings?page=2']])),
            'bookings/73' => new ClientResponse($this->bookings[2]),
            'bookings/76' => new ClientResponse($this->bookings[0]),
            'bookings/71' => new ClientResponse($this->bookings[4]),
            'attendees' => new ClientResponse(['attendees' => []]),
            default => throw new RuntimeException('Unexpected Cliniko request ' . $url),
        };
    }

    public function post(string $url, array $data): ClientResponse { throw new LogicException('Unexpected POST'); }
    public function put(string $url, array $data): ClientResponse { throw new LogicException('Unexpected PUT'); }
    public function patch(string $url, array $data): ClientResponse { throw new LogicException('Unexpected PATCH'); }
}

function rebooking_widget(string $type, array $overrides = []): array
{
    return [['elements' => [['id' => 'booking-widget', 'widgetType' => 'cliniko_stripe_payment', 'settings' => $overrides + [
        'form_type' => 'headless', 'enable_patient_history_access' => 'yes', 'rebooking_destination' => 'yes',
        'module_id' => $type, 'cliniko_form_template_id' => '123',
    ]]]]];
}

foreach ([101 => 'spontan', 102 => 'telehealth', 103 => 'other-spontan'] as $id => $slug) {
    $GLOBALS['pages'][$id] = (object) ['ID' => $id, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'post_name' => $slug];
    RebookingDestinations::syncElementorPage($id, rebooking_widget($id === 102 ? '2' : '1'));
}
check_rebooking(RebookingDestinations::pageId('1') === 101, 'The second widget must not silently replace the destination.');
check_rebooking(!RebookingDestinations::replace('1', 103, 102), 'A stale destination change must fail.');
check_rebooking(get_post_meta(101, '_cliniko_rebooking_type', true) === '1', 'Existing single-type pages keep their stored destination.');

$returnPolicy = [
    'return_policy_enabled' => 'yes',
    'return_policy_appointment_type' => '3',
    'return_policy_history_field' => 'patient-history',
    ReturnPolicySettingsRegistry::questionControl('123') => str_repeat('a', 64),
];
ElementorTemplateSync::handleAfterSave(101, rebooking_widget('1', $returnPolicy));
check_rebooking(RebookingDestinations::pageId('3') === 0, 'Selecting a matched type alone must not register it for rebooking.');
$returnPolicy['rebooking_return_policy_destination'] = 'yes';
ElementorTemplateSync::handleAfterSave(101, rebooking_widget('1', $returnPolicy));
check_rebooking(RebookingDestinations::pageId('1') === 101 && RebookingDestinations::pageId('3') === 101, 'The regular and matched types can both route to the same form.');
check_rebooking(RebookingDestinations::candidates()['3'] === [101], 'The matched type must be listed in the booking-page registry.');
check_rebooking(ReturnPolicySettingsRegistry::reservesType('3'), 'Registering the matched type as a destination must preserve its return policy.');

$cliniko = $GLOBALS['cliniko'] = new RebookingCliniko();
$row = ['appointment_type_name' => 'Spontan', 'appointment_type_id' => '1', 'patient_id' => '31', 'ends_at' => '2020-01-01T02:00:00Z'];
$cliniko->bookings = [
    ['id' => '76', 'appointment_type_name' => 'Telehealth', 'appointment_type_id' => '2', 'ends_at' => gmdate('c', time() + 86400)] + $row,
    ['id' => '75', 'cancelled_at' => '2020-01-01T00:00:00Z'] + $row,
    ['id' => '73'] + $row,
    ['id' => '72'] + $row,
    ['id' => '71', 'appointment_type_id' => '3', 'appointment_type_name' => 'Spontan Return'] + $row,
];

$tokens = new PatientAccessTokenService();
$mail = new RebookingMail();
$service = new PatientAccessService($mail, $tokens);
$request = ['email' => 'patient@example.test', 'appointment_type_id' => '2', 'flow' => 'rebooking'];
$result = $service->requestAccessCode($request);
check_rebooking($result['ok'] && !isset($result['choices']) && count($mail->messages) === 1, 'Choices must only be sent by email before verification.');
check_rebooking(substr_count($mail->messages[0], 'Book Spontan again') === 1 && substr_count($mail->messages[0], 'Book Telehealth again') === 1, 'The email should include upcoming bookings and list each eligible type once.');
check_rebooking(str_contains($mail->messages[0], 'Book Spontan Return again'), 'The email should include the enabled matched appointment type.');
preg_match('/<strong[^>]*>(\d{6})<\/strong>/', $mail->messages[0], $matches);
$verified = $service->verifyAccessCode($request + ['code' => $matches[1], 'challenge_token' => $result['challenge_token']]);
check_rebooking($verified['ok'] && array_column($verified['choices'], 'appointment_type_id') === ['2', '1', '3'], 'The verified chooser should include the regular and matched bookings.');
$choicesByType = array_column($verified['choices'], 'url', 'appointment_type_id');
$url = $choicesByType['1'];
check_rebooking(parse_url($url, PHP_URL_PATH) === '/spontan/', 'The verified choice must open the configured Spontan page.');
parse_str(parse_url($url, PHP_URL_FRAGMENT), $fragment);
$linkToken = $fragment[PatientAccessTokenService::REBOOKING_FRAGMENT_KEY];
check_rebooking($tokens->validate($linkToken) === null, 'A rebooking grant must not unlock the legacy patient-history routes.');
$claims = $tokens->validateRebookingAccess($linkToken);
check_rebooking($claims['latest_booking_id'] === '73', 'The grant must be tied to the selected past appointment.');
check_rebooking($service->getRebookingPrefill($claims, 102) === null, 'A Spontan grant must not prefill the Telehealth page.');
$prefill = $service->getRebookingPrefill($claims, 101);
check_rebooking($prefill['prefill']['patient']['first_name'] === 'Sam', 'The right page should receive verified saved details.');
check_rebooking(parse_url($choicesByType['3'], PHP_URL_PATH) === '/spontan/', 'The matched type should route to the same policy form.');
parse_str(parse_url($choicesByType['3'], PHP_URL_FRAGMENT), $fragment);
$matchedClaims = $tokens->validateRebookingAccess($fragment[PatientAccessTokenService::REBOOKING_FRAGMENT_KEY]);
$matchedPrefill = $service->getRebookingPrefill($matchedClaims, 101);
check_rebooking($matchedPrefill['appointment']['booking_id'] === '71', 'The policy form must load the saved booking for the matched type.');
parse_str(parse_url($choicesByType['2'], PHP_URL_FRAGMENT), $fragment);
$upcomingClaims = $tokens->validateRebookingAccess($fragment[PatientAccessTokenService::REBOOKING_FRAGMENT_KEY]);
$upcomingPrefill = $service->getRebookingPrefill($upcomingClaims, 102);
check_rebooking($upcomingPrefill['appointment']['booking_id'] === '76' && $upcomingPrefill['appointment']['status'] === 'booked', 'A confirmed upcoming visit must open saved details immediately.');
$cliniko->bookings[0]['cancelled_at'] = gmdate('c');
check_rebooking($service->getRebookingPrefill($upcomingClaims, 102) === null, 'A cancelled upcoming visit must no longer prefill.');
$cliniko->bookings[2]['did_not_arrive'] = true;
check_rebooking($service->getRebookingPrefill($claims, 101) === null, 'A booking that becomes ineligible must no longer prefill.');
check_rebooking(RebookingDestinations::replace('1', 103, 101) && RebookingDestinations::pageId('1') === 103, 'An administrator can explicitly select a different enabled page.');

$returnPolicy['rebooking_destination'] = '';
ElementorTemplateSync::handleAfterSave(101, rebooking_widget('1', $returnPolicy));
check_rebooking(RebookingDestinations::candidates()['1'] === [103] && RebookingDestinations::pageId('3') === 101, 'Switching off the regular destination on a page must preserve its matched destination.');
$returnPolicy['return_policy_appointment_type'] = '4';
ElementorTemplateSync::handleAfterSave(101, rebooking_widget('1', $returnPolicy));
check_rebooking(RebookingDestinations::pageId('3') === 0 && RebookingDestinations::pageId('4') === 101, 'Changing the selected matched type must update the destination.');
check_rebooking($service->getRebookingPrefill($matchedClaims, 101) === null, 'An old email link must respect the updated matched destination.');
$returnPolicy['return_policy_enabled'] = '';
ElementorTemplateSync::handleAfterSave(101, rebooking_widget('1', $returnPolicy));
check_rebooking(RebookingDestinations::pageId('4') === 0 && RebookingDestinations::pageId('1') === 103, 'Disabling the rule must remove its matched destination only.');

// Several patients can share one email address in Cliniko.
$cliniko->patients = [
    ['id' => '31', 'email' => 'patient@example.test', 'first_name' => 'Sam', 'last_name' => 'O’Brien', 'date_of_birth' => '1980-05-01'],
    ['id' => '32', 'email' => 'patient@example.test', 'first_name' => 'Ana', 'last_name' => 'O’Brien', 'date_of_birth' => '2012-03-09'],
    ['id' => '33', 'email' => 'patient@example.test', 'first_name' => 'ANA ', 'last_name' => "O'Brien", 'date_of_birth' => '2012-03-09'],
    ['id' => '34', 'email' => 'patient@example.test', 'first_name' => 'Leo', 'last_name' => 'O’Brien', 'date_of_birth' => null],
];
$cliniko->sharedBookings = [
    ['id' => '81', 'patient_id' => '32', 'starts_at' => '2020-01-01T00:00:00Z'] + $row,
    ['id' => '82', 'patient_id' => '33', 'starts_at' => '2021-01-01T00:00:00Z'] + $row,
];
$duplicate = $service->requestAccessCode($request);
check_rebooking($duplicate['message'] === $result['message'] && count($mail->messages) === 2, 'A shared email must still receive its code.');
check_rebooking(!str_contains($mail->messages[1], '<a '), 'A shared mailbox must not receive links to anyone’s saved details.');
preg_match('/<strong[^>]*>(\d{6})<\/strong>/', $mail->messages[1], $matches);
$shared = $request + ['code' => $matches[1], 'challenge_token' => $duplicate['challenge_token']];
$asked = $service->verifyAccessCode($shared);
check_rebooking($asked['ok'] && $asked['identity_required'] && $asked['choices'] === [], 'The code alone must not open a shared email’s bookings.');
$ana = ['first_name' => 'ana', 'last_name' => 'OBRIEN', 'date_of_birth' => '2012-03-09'];
$wrongCode = $service->verifyAccessCode(['code' => $matches[1] === '000000' ? '000001' : '000000', 'identity' => $ana] + $shared);
check_rebooking(!$wrongCode['ok'] && !isset($wrongCode['reason']), 'Patient details must not replace the emailed code.');
$found = $service->verifyAccessCode($shared + ['identity' => $ana]);
check_rebooking($found['ok'] && count($found['choices']) === 1, 'Duplicate records for one person must be combined.');
check_rebooking(array_keys($found['choices'][0]) === ['appointment_type_id', 'label', 'url'], 'Choices keep their response shape.');
parse_str(parse_url($found['choices'][0]['url'], PHP_URL_FRAGMENT), $fragment);
$sharedClaims = $tokens->validateRebookingAccess($fragment[PatientAccessTokenService::REBOOKING_FRAGMENT_KEY]);
check_rebooking($sharedClaims['patient_ids'] === ['33'] && $sharedClaims['latest_booking_id'] === '82', 'The latest booking of the matching patient must be used.');
$incomplete = $service->verifyAccessCode($shared + ['identity' => ['first_name' => 'Leo', 'last_name' => 'O’Brien', 'date_of_birth' => '']]);
check_rebooking($incomplete['status'] === 422, 'A record without a date of birth must never match a blank one.');
foreach (range(1, PatientAccessTokenService::MAX_IDENTITY_FAILURES) as $attempt) {
    $mismatch = $service->verifyAccessCode($shared + ['identity' => ['date_of_birth' => '1980-05-01'] + $ana]);
    check_rebooking($mismatch['status'] === 403 && $mismatch['reason'] === 'identity_mismatch', 'Details from two patients must not match.');
}
check_rebooking($service->verifyAccessCode($shared + ['identity' => $ana])['status'] === 429, 'Repeated wrong details must lock the address.');
$cliniko->patients = array_slice($cliniko->patients, 1, 2);
$samePerson = $service->requestAccessCode($request);
check_rebooking(str_contains(end($mail->messages), 'Book Spontan again'), 'Duplicates of one person need no extra question.');
check_rebooking(strlen($duplicate['challenge_token']) === strlen($result['challenge_token']), 'A challenge must not disclose a match through its length.');

// The older code request must not reveal whether an email or booking exists.
$sentBefore = count($mail->messages);
$cliniko->patients = [];
$unknown = $service->requestAccessCode(['email' => 'nobody@example.test', 'appointment_type_id' => '1']);
check_rebooking($unknown['ok'] && $unknown['status'] === 200 && $unknown['challenge_token'] !== '', 'An unknown email must get the usual reply.');
check_rebooking(count($mail->messages) === $sentBefore, 'An unknown email must not be sent anything.');
$cliniko->patients = [['id' => '31', 'email' => 'patient@example.test', 'first_name' => 'Sam']];
// Earlier checks cancelled the type-1 bookings, so give this patient a fresh one.
$cliniko->bookings = [['id' => '90', 'starts_at' => '2020-01-01T01:00:00Z',
    'appointment_type' => ['links' => ['self' => 'https://api.example.test/appointment_types/1']]] + $row];
$known = $service->requestAccessCode(['email' => 'patient@example.test', 'appointment_type_id' => '1']);
check_rebooking(count($mail->messages) === $sentBefore + 1, 'A patient with a booking of this type must receive a code.');
check_rebooking($known['message'] === $unknown['message'] && $known['status'] === $unknown['status'], 'Both replies must read the same.');
check_rebooking(strlen($known['challenge_token']) === strlen($unknown['challenge_token']), 'Both challenges must have the same length.');
$noBooking = $service->requestAccessCode(['email' => 'patient@example.test', 'appointment_type_id' => '999']);
check_rebooking($noBooking['message'] === $unknown['message'] && count($mail->messages) === $sentBefore + 1, 'A patient without this appointment type must get the same reply and no email.');
preg_match('/<strong[^>]*>(\d{6})<\/strong>/', end($mail->messages), $legacyCode);
$legacy = $service->verifyAccessCode(['email' => 'patient@example.test', 'code' => $legacyCode[1], 'challenge_token' => $known['challenge_token']]);
check_rebooking($legacy['ok'] && ($legacy['access_token'] ?? '') !== '', 'The emailed code must still unlock the saved booking.');

// The older route cannot ask who is booking, so a shared mailbox gets a note instead of a code or link.
$cliniko->patients[] = ['id' => '35', 'email' => 'patient@example.test', 'first_name' => 'Kim'];
$sentBefore = count($mail->messages);
$sharedLegacy = $service->requestAccessCode(['email' => 'patient@example.test', 'appointment_type_id' => '1']);
check_rebooking($sharedLegacy['message'] === $unknown['message'] && strlen($sharedLegacy['challenge_token']) === strlen($unknown['challenge_token']), 'A shared mailbox must get the usual reply.');
check_rebooking(count($mail->messages) === $sentBefore + 1 && str_contains(end($mail->messages), 'More than one patient uses this email address'), 'A shared mailbox must be told why saved details cannot be opened.');
check_rebooking(!preg_match('/<strong[^>]*>\d{6}<\/strong>/', end($mail->messages)) && !str_contains(end($mail->messages), '<a '), 'A shared mailbox must not receive a code or link.');
$sharedVerify = $service->verifyAccessCode(['email' => 'patient@example.test', 'code' => $legacyCode[1], 'challenge_token' => $known['challenge_token']]);
check_rebooking(!$sharedVerify['ok'] && $sharedVerify['status'] === 403, 'A code must not open saved details once the email is shared.');
array_pop($cliniko->patients);

// Without a way to reply early, every request takes the same minimum time.
$slowService = new PatientAccessService($mail, $tokens, null, null, 0.3);
$startedAt = microtime(true);
$slowService->requestAccessCode(['email' => 'nobody@example.test', 'appointment_type_id' => '1']);
check_rebooking(microtime(true) - $startedAt >= 0.3, 'An unmatched request must wait for the minimum reply time.');
$startedAt = microtime(true);
$slowService->requestAccessCode(['email' => 'nobody@example.test', 'appointment_type_id' => '1', 'flow' => 'rebooking']);
check_rebooking(microtime(true) - $startedAt >= 0.3, 'An unmatched rebooking request must wait for the minimum reply time.');

// Admins style these emails in Account Builders > Emails, and a booking page can override them.
$GLOBALS['options'][ReturningPatientEmailTemplate::OPTION] = [
    ReturningPatientEmailTemplate::CODE => ['subject' => 'Your {site_name} code', 'heading' => 'Welcome back'],
    'branding' => ['button_color' => '#123abc'],
];
$service->requestAccessCode($request);
check_rebooking(end($mail->subjects) === 'Your Test Clinic code' && str_contains(end($mail->messages), 'Welcome back'), 'The saved email wording must be used.');
check_rebooking(str_contains(end($mail->messages), 'background:#123abc'), 'The saved branding must be used.');
$GLOBALS['meta'][101][ReturningPatientEmailTemplate::PAGE_META] = [
    ReturningPatientEmailTemplate::CODE => ['heading' => 'Book your next visit', 'subject' => ''],
    'branding' => ['button_color' => '#00aa55'],
];
$service->requestAccessCode($request + ['page_id' => 101]);
check_rebooking(str_contains(end($mail->messages), 'Book your next visit') && end($mail->subjects) === 'Your Test Clinic code', 'A page override must replace only the fields it sets.');
check_rebooking(str_contains(end($mail->messages), 'background:#00aa55'), 'A page override must change the branding.');
check_rebooking(preg_match('/<strong[^>]*>\d{6}<\/strong>/', end($mail->messages)) === 1 && str_contains(end($mail->messages), 'Book Spontan again'), 'The code and links are always included.');
$service->requestAccessCode($request + ['page_id' => 999]);
check_rebooking(str_contains(end($mail->messages), 'Welcome back'), 'An unknown page must fall back to the saved wording.');
unset($GLOBALS['options'][ReturningPatientEmailTemplate::OPTION], $GLOBALS['meta'][101][ReturningPatientEmailTemplate::PAGE_META]);

// The widget's Patient Emails settings are copied to the page when Elementor saves it.
PatientEmailSettings::syncElementorPage(102, rebooking_widget('2', [
    'patient_email_custom' => 'yes',
    'patient_email_returning_code_heading' => '  Hi again <b>friend</b> ',
    'patient_email_returning_code_subject' => '',
    'patient_email_button_color' => '#ff0000',
    'patient_email_text_color' => 'rgba(0,0,0,.5)',
    'patient_email_logo' => ['url' => 'https://example.test/logo.png', 'id' => 5],
]));
$pageEmail = get_post_meta(102, ReturningPatientEmailTemplate::PAGE_META, true);
check_rebooking($pageEmail === [
    ReturningPatientEmailTemplate::CODE => ['heading' => 'Hi again friend'],
    'branding' => ['logo_url' => 'https://example.test/logo.png', 'button_color' => '#ff0000'],
], 'Only filled, valid widget fields must be saved for the page.');
PatientEmailSettings::syncElementorPage(102, rebooking_widget('2', ['patient_email_returning_code_heading' => 'Hidden']));
check_rebooking(get_post_meta(102, ReturningPatientEmailTemplate::PAGE_META, true) === '', 'Turning the switch off must remove the page’s emails.');

ob_start();
RebookingScreen::render([], false, 101, '1');
$screen = ob_get_clean();
check_rebooking(str_contains($screen, 'data-es-hpr-page-id="101" hidden'), 'The widget must render the returning screen with the current destination context.');
check_rebooking(!str_contains($screen, 'Returning patient setup'), 'Setup notes must never reach patients.');
check_rebooking(str_contains($screen, 'WELCOME_SCREEN.png') && str_contains($screen, 'Welcome to Easyscripts'), 'The screen must render the original default artwork and heading.');
check_rebooking(str_contains($screen, 'function consumeRebookingToken()'), 'The headless widget must load the returning-patient script from the template.');

ob_start();
RebookingScreen::render(['rebooking_welcome_title' => 'Welcome & book', 'rebooking_show_image' => ''], true, 101, '1');
$screen = ob_get_clean();
check_rebooking(str_contains($screen, 'data-es-hpr-editor') && str_contains($screen, 'Welcome &amp; book'), 'The Elementor preview must render the saved widget copy.');
check_rebooking(str_contains($screen, 'Returning patient setup') && str_contains($screen, 'Patients cannot rebook on this page yet'), 'The editor must list missing setup steps.');
check_rebooking(!str_contains($screen, 'WELCOME_SCREEN.png'), 'The Elementor switch must allow hiding the original welcome image.');

echo "Patient rebooking tests passed.\n";
