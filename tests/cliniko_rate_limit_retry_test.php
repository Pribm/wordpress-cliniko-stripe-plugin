<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/../');
require __DIR__ . '/../vendor/autoload.php';

use App\Client\Cliniko\Client;

$GLOBALS['responses'] = [];
$GLOBALS['sent'] = 0;

function wp_cliniko_get_secret_option(string $name): string { return 'test-au1'; }
function is_wp_error($value): bool { return false; }
function wp_remote_post(string $url, array $args): array { $GLOBALS['sent']++; return array_shift($GLOBALS['responses']); }
function wp_remote_get(string $url, array $args): array { return wp_remote_post($url, $args); }
function wp_remote_retrieve_response_code(array $response): int { return $response['status']; }
function wp_remote_retrieve_body(array $response): string { return $response['body'] ?? ''; }
function wp_remote_retrieve_header(array $response, string $name): string { return (string) ($response['headers'][$name] ?? ''); }

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$message}\n");
        exit(1);
    }
}

$limited = static fn(int $seconds): array => ['status' => 429, 'headers' => ['x-ratelimit-reset' => time() + $seconds]];
$ok = ['status' => 201, 'body' => '{"id":"1"}'];
$client = Client::getInstance();

$GLOBALS['responses'] = [$limited(1), $ok];
check($client->post('patients', [])->isSuccessful() && $GLOBALS['sent'] === 2, 'A short rate limit must be waited out.');

$GLOBALS['sent'] = 0;
$GLOBALS['responses'] = [$limited(20), $ok];
$started = microtime(true);
check($client->get('patients')->statusCode === 429 && $GLOBALS['sent'] === 1, 'Page reads must not wait for a distant reset.');
check(microtime(true) - $started < 1, 'A distant reset must fail fast.');

Client::allowBookingRateLimitWait();
$GLOBALS['sent'] = 0;
$GLOBALS['responses'] = [$limited(5), $ok];
check($client->post('individual_appointments', [])->isSuccessful() && $GLOBALS['sent'] === 2, 'Booking steps must wait longer than page reads.');

echo "Cliniko rate limit retry tests passed.\n";
