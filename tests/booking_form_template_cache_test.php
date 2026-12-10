<?php
declare(strict_types=1);

use App\Controller\ClinikoController;
use App\Service\BookingFormTemplateCache;

define('ABSPATH', __DIR__ . '/../');
require ABSPATH . 'vendor/autoload.php';
require ABSPATH . 'src/Helpers/cliniko_client.php';

$options = [];
$transients = [];
$requests = 0;
$templateName = 'Original form';
$status = 200;
$purgeDuringRequest = false;

function get_option(string $name, mixed $default = false): mixed
{
    return $GLOBALS['options'][$name] ?? $default;
}

function update_option(string $name, mixed $value, bool $autoload): bool
{
    expect_same(false, $autoload, 'Template cache must not autoload.');
    $GLOBALS['options'][$name] = $value;
    return true;
}

function get_transient(string $name): mixed
{
    return $GLOBALS['transients'][$name] ?? false;
}

function set_transient(string $name, mixed $value, int $ttl): bool
{
    $GLOBALS['transients'][$name] = $value;
    return true;
}

function wp_generate_uuid4(): string
{
    return bin2hex(random_bytes(16));
}

function sanitize_text_field(string $value): string { return trim($value); }
function wp_cliniko_get_secret_option(string $name): string { return 'test-key-au1'; }
function is_wp_error(mixed $response): bool { return false; }
function wp_remote_retrieve_response_code(array $response): int { return $response['status']; }
function wp_remote_retrieve_body(array $response): string { return $response['body']; }

function wp_remote_get(string $url, array $args): array
{
    expect_same('https://api.au1.cliniko.com/v1/patient_form_templates/123', $url, 'Unexpected Cliniko request.');
    $GLOBALS['requests']++;

    if ($GLOBALS['purgeDuringRequest']) {
        BookingFormTemplateCache::invalidate();
    }

    return [
        'status' => $GLOBALS['status'],
        'body' => json_encode([
            'id' => '123',
            'name' => $GLOBALS['templateName'],
            'restricted_to_practitioner' => false,
            'content' => ['sections' => [[
                'name' => 'Consent',
                'questions' => [['name' => 'Consent question', 'type' => 'text', 'required' => true]],
            ]]],
        ], JSON_THROW_ON_ERROR),
    ];
}

class WP_REST_Request
{
    public function __construct(private array $params) {}
    public function get_params(): array { return $this->params; }
}

class WP_REST_Response
{
    public function __construct(public array $data, public int $status) {}
}

function expect_same(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$controller = new ClinikoController();
$request = new WP_REST_Request(['patient_form_template_id' => '123']);

expect_same('Original form', BookingFormTemplateCache::find('123')?->getName(), 'Widget should fetch the template.');
$templateName = 'Updated form';
$cached = $controller->getPatientFormTemplate($request);
expect_same(200, $cached->status, 'Cached REST response should succeed.');
expect_same('Original form', $cached->data['data']['name'], 'REST should reuse the widget template.');
expect_same('Consent question', $cached->data['data']['submission_template']['content']['sections'][0]['questions'][0]['name'], 'REST should build the submission template.');
expect_same(1, $requests, 'A second consumer should not call Cliniko.');
expect_same([], $transients, 'Booking templates should not have a transient TTL.');

$fresh = $controller->getPatientFormTemplate(new WP_REST_Request(['patient_form_template_id' => '123', 'refresh' => '1']));
expect_same('Updated form', $fresh->data['data']['name'], 'Explicit bypass should fetch directly from Cliniko.');
expect_same('Original form', BookingFormTemplateCache::find('123')?->getName(), 'Bypass should leave the shared template cached.');

cliniko_client(true)->get('patient_form_templates/123');
BookingFormTemplateCache::invalidate();
$status = 503;
expect_same(404, $controller->getPatientFormTemplate($request)->status, 'An upstream failure after purge should fail the lookup.');
$status = 200;
expect_same('Updated form', BookingFormTemplateCache::find('123')?->getName(), 'The next lookup should retry and cache the updated template.');
expect_same(5, $requests, 'A purge should invalidate only the booking template and an error should not be cached.');
cliniko_client(true)->get('patient_form_templates/123');
expect_same(5, $requests, 'The general Cliniko transient should survive a booking template purge.');

BookingFormTemplateCache::invalidate();
$purgeDuringRequest = true;
BookingFormTemplateCache::find('123');
$purgeDuringRequest = false;
$templateName = 'Form after purge';
expect_same('Form after purge', BookingFormTemplateCache::find('123')?->getName(), 'A request that began before a purge should not repopulate the active cache.');
expect_same(7, $requests, 'The first lookup after a purge should fetch again.');

echo "Booking form template cache tests passed.\n";
