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
use App\Widgets\ClinikoForm\RebookingScreen;
use App\Widgets\ClinikoForm\ReturnPolicySettingsRegistry;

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
function esc_html($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value): string { return esc_html($value); }
function esc_url($value): string { return esc_html($value); }
function esc_url_raw(string $value): string { return $value; }
function sanitize_textarea_field(string $value): string { return trim(strip_tags($value)); }
function wp_json_encode($value, int $flags = 0): string { return json_encode($value, $flags); }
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

    public function sendGenericEmail(string $toEmail, string $subject, string $message, string $type = 'success'): bool
    {
        $this->messages[] = $message;
        return true;
    }
}

final class RebookingCliniko implements ApiClientInterface
{
    public array $patients = [['id' => '31', 'email' => 'patient@example.test', 'first_name' => 'Sam']];
    public array $bookings = [];

    public function get(string $url): ClientResponse
    {
        $path = parse_url($url, PHP_URL_PATH);
        if ($path === 'bookings') {
            check_rebooking(!str_contains(urldecode($url), 'q[]=ends_at:'), 'The booking lookup must include appointments that have not ended.');
        }
        return match ($path) {
            'patients' => new ClientResponse(['patients' => $this->patients]),
            'patients/31' => new ClientResponse($this->patients[0]),
            'bookings' => str_contains($url, 'page=2')
                ? new ClientResponse(['bookings' => array_slice($this->bookings, 2)])
                : new ClientResponse(['bookings' => array_slice($this->bookings, 0, 2), 'links' => ['next' => 'bookings?page=2']]),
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
preg_match('/<strong>(\d{6})<\/strong>/', $mail->messages[0], $matches);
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

$cliniko->patients[] = ['id' => '32', 'email' => 'patient@example.test'];
$duplicate = $service->requestAccessCode($request);
check_rebooking($duplicate['message'] === $result['message'] && count($mail->messages) === 1, 'A shared email must not receive either patient’s history.');
check_rebooking(strlen($duplicate['challenge_token']) === strlen($result['challenge_token']), 'A challenge must not disclose a match through its length.');

ob_start();
RebookingScreen::render([], false, 101, '1');
$screen = ob_get_clean();
check_rebooking(str_contains($screen, 'data-es-hpr-page-id="101" hidden'), 'The widget must render the returning screen with the current destination context.');
check_rebooking(str_contains($screen, 'WELCOME_SCREEN.png') && str_contains($screen, 'Welcome to Easyscripts'), 'The screen must render the original default artwork and heading.');
check_rebooking(str_contains($screen, 'function consumeRebookingToken()'), 'The headless widget must load the returning-patient script from the template.');

ob_start();
RebookingScreen::render(['rebooking_welcome_title' => 'Welcome & book', 'rebooking_show_image' => ''], true, 101, '1');
$screen = ob_get_clean();
check_rebooking(str_contains($screen, 'data-es-hpr-editor') && str_contains($screen, 'Welcome &amp; book'), 'The Elementor preview must render the saved widget copy.');
check_rebooking(!str_contains($screen, 'WELCOME_SCREEN.png'), 'The Elementor switch must allow hiding the original welcome image.');

echo "Patient rebooking tests passed.\n";
