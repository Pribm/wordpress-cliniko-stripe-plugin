<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/../');

require __DIR__ . '/../vendor/autoload.php';

use App\Service\BookingAttemptStore;
use App\Service\PatientAccessTokenService;
use App\Service\PublicRequestGuard;

if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        private string $body = '';
        private string $method = 'POST';
        private string $route = '';
        /** @var array<string,mixed> */
        private array $params = [];
        /** @var array<string,string> */
        private array $headers = [];

        public function __construct(string $method = 'POST', string $route = '')
        {
            $this->method = $method;
            $this->route = $route;
        }

        public function set_body(string $body): void
        {
            $this->body = $body;
        }

        public function get_body(): string
        {
            return $this->body;
        }

        public function get_method(): string
        {
            return $this->method;
        }

        public function get_route(): string
        {
            return $this->route;
        }

        /**
         * @param array<string,mixed> $params
         */
        public function set_params(array $params): void
        {
            $this->params = $params;
        }

        /**
         * @return mixed|null
         */
        public function get_param(string $key)
        {
            return $this->params[$key] ?? null;
        }

        public function set_header(string $key, string $value): void
        {
            $this->headers[strtolower($key)] = $value;
        }

        public function get_header(string $key): ?string
        {
            $normalized = strtolower($key);
            return $this->headers[$normalized] ?? null;
        }

        /**
         * @return array<string,string>
         */
        public function get_headers(): array
        {
            return $this->headers;
        }
    }
}

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        private string $code;
        private string $message;
        /** @var array<string,mixed> */
        private array $data;

        /**
         * @param array<string,mixed> $data
         */
        public function __construct(string $code, string $message, array $data = [])
        {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        public function get_error_code(): string
        {
            return $this->code;
        }

        /**
         * @return array<string,mixed>
         */
        public function get_error_data(): array
        {
            return $this->data;
        }
    }
}

if (!function_exists('get_option')) {
    function get_option(string $name, $default = false)
    {
        return $GLOBALS['__wp_options'][$name] ?? $default;
    }
}

if (!function_exists('add_option')) {
    function add_option(string $name, $value, string $deprecated = '', bool $autoload = true): bool
    {
        if (array_key_exists($name, $GLOBALS['__wp_options'])) {
            return false;
        }
        $GLOBALS['__wp_options'][$name] = $value;
        return true;
    }
}

if (!function_exists('update_option')) {
    function update_option(string $name, $value, bool $autoload = true): bool
    {
        $GLOBALS['__wp_options'][$name] = $value;
        return true;
    }
}

if (!function_exists('get_transient')) {
    function get_transient(string $name)
    {
        return $GLOBALS['__wp_transients'][$name] ?? false;
    }
}

if (!function_exists('set_transient')) {
    function set_transient(string $name, $value, int $ttl): bool
    {
        $GLOBALS['__wp_transients'][$name] = $value;
        return true;
    }
}

if (!function_exists('get_site_url')) {
    function get_site_url(): string
    {
        return 'https://example.test';
    }
}

if (!function_exists('wp_parse_url')) {
    function wp_parse_url(string $url)
    {
        return parse_url($url);
    }
}

if (!function_exists('sanitize_email')) {
    function sanitize_email(string $email): string
    {
        return (string) filter_var($email, FILTER_SANITIZE_EMAIL);
    }
}

if (!function_exists('wp_salt')) {
    function wp_salt(string $scheme = 'auth'): string
    {
        return 'test-salt';
    }
}

function reset_guard_state(): void
{
    $GLOBALS['__wp_options'] = [];
    $GLOBALS['__wp_transients'] = [];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'request-guard-test';
}

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function test_public_mutation_without_guard_token(): void
{
    $guard = new PublicRequestGuard(new BookingAttemptStore());
    $request = new WP_REST_Request('POST', '/v2/booking-attempts/preflight');

    $allowed = $guard->allowPublicMutation($request);
    assert_true($allowed === true, 'Expected public mutation to pass without a guard token');
}

function test_attempt_mutation_requires_matching_attempt_token(): void
{
    $store = new BookingAttemptStore();
    $attemptToken = PublicRequestGuard::issueAttemptToken();
    $attempt = $store->create([
        'status' => 'preflighted',
        'attempt_token_hash' => PublicRequestGuard::hashAttemptToken($attemptToken),
    ]);

    $guard = new PublicRequestGuard($store);
    $request = new WP_REST_Request('POST', '/v2/booking-attempts/finalize');
    $request->set_header('X-ES-Attempt-Token', $attemptToken);
    $request->set_params([
        'attempt_id' => $attempt['attempt_id'],
    ]);

    $allowed = $guard->allowAttemptMutation($request);
    assert_true($allowed === true, 'Expected matching attempt token to pass guard');

    $bad = new WP_REST_Request('POST', '/v2/booking-attempts/finalize');
    $bad->set_header('X-ES-Attempt-Token', 'wrong-token');
    $bad->set_params([
        'attempt_id' => $attempt['attempt_id'],
    ]);

    $denied = $guard->allowAttemptMutation($bad);
    assert_true($denied instanceof WP_Error, 'Expected wrong attempt token to be denied');
}

function test_public_read_without_guard_token(): void
{
    $guard = new PublicRequestGuard(new BookingAttemptStore());

    $request = new WP_REST_Request('GET', '/v1/available-times');
    $allowed = $guard->allowPublicRead($request);
    assert_true($allowed === true, 'Expected public read route to pass without a guard token');
}

function test_patient_access_request_is_rate_limited(): void
{
    $guard = new PublicRequestGuard(new BookingAttemptStore());
    $request = new WP_REST_Request('POST', '/v2/patient-access/request');
    $request->set_params(['email' => 'patient@example.test']);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        assert_true(
            $guard->allowPatientAccessRequest($request) === true,
            "Expected patient access request {$attempt} to pass"
        );
    }

    $denied = $guard->allowPatientAccessRequest($request);
    assert_true($denied instanceof WP_Error, 'Expected the sixth patient access request to be denied');
    assert_true($denied->get_error_data()['status'] === 429, 'Expected a 429 rate-limit response');

    $request->set_params(['email' => ' PATIENT@example.test ']);
    $_SERVER['REMOTE_ADDR'] = '192.0.2.50';
    assert_true($guard->allowPatientAccessRequest($request) instanceof WP_Error, 'Changing network or letter case must not reset the recipient limit');

    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $allowed = 0;
    for ($i = 0; $i < 80; $i++) {
        $request->set_params(['email' => "patient{$i}@example.test"]);
        $allowed += $guard->allowPatientAccessRequest($request) === true ? 1 : 0;
    }
    assert_true($allowed === 54, "Other patients on one network share a 60-request budget; {$allowed} passed after the first 6");
}

function test_patient_access_verify_is_rate_limited_and_status_handoff_is_retired(): void
{
    $guard = new PublicRequestGuard(new BookingAttemptStore());
    $verify = new WP_REST_Request('POST', '/v2/patient-access/verify');
    $verify->set_params(['challenge_token' => 'challenge-one']);

    for ($attempt = 1; $attempt <= 15; $attempt++) {
        assert_true(
            $guard->allowPatientAccessRequest($verify) === true,
            "Expected patient access verification {$attempt} to pass the endpoint rate limit"
        );
    }

    $denied = $guard->allowPatientAccessRequest($verify);
    assert_true($denied instanceof WP_Error, 'Expected the sixteenth verification request to be denied');
    assert_true($denied->get_error_data()['status'] === 429, 'Expected a 429 verification rate-limit response');
    $verify->set_params(['challenge_token' => 'challenge-two']);
    assert_true($guard->allowPatientAccessRequest($verify) === true, 'One patient must not block another patient verification');

    $status = new WP_REST_Request('GET', '/v2/patient-access/request-status');
    $retired = $guard->allowPatientAccessRequest($status);
    assert_true($retired instanceof WP_Error && $retired->get_error_data()['status'] === 410, 'Public bearer-token handoff must be retired');
    $complete = new WP_REST_Request('POST', '/v2/patient-access/request-complete');
    $retired = $guard->allowPatientAccessRead($complete);
    assert_true($retired instanceof WP_Error && $retired->get_error_data()['status'] === 410, 'Token publication through completion must be retired');
}

function test_retired_legacy_mutations_and_forwarded_ip_spoofing(): void
{
    $guard = new PublicRequestGuard(new BookingAttemptStore());
    foreach (['/v1/send-patient-form', '/v1/tyrohealth/charge'] as $route) {
        $denied = $guard->allowPublicMutation(new WP_REST_Request('POST', $route));
        assert_true($denied instanceof WP_Error && $denied->get_error_data()['status'] === 410, 'Unsafe legacy mutation must return 410');
    }
    $request = new WP_REST_Request('POST', '/v2/booking-attempts/preflight');
    for ($i = 0; $i < 40; $i++) {
        $_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.' . ($i + 1);
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.' . ($i + 1);
        $_SERVER['HTTP_USER_AGENT'] = 'different-' . $i;
        assert_true($guard->allowPublicMutation($request) === true, 'Requests within limit should pass');
    }
    $_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.200';
    $_SERVER['HTTP_USER_AGENT'] = 'another-agent';
    $denied = $guard->allowPublicMutation($request);
    assert_true($denied instanceof WP_Error && $denied->get_error_data()['status'] === 429, 'Caller-controlled forwarding headers/UA must not reset the limit');
}

function test_rebooking_read_requires_its_own_header_token(): void
{
    $tokens = new PatientAccessTokenService();
    $guard = new PublicRequestGuard(new BookingAttemptStore(), $tokens);
    $request = new WP_REST_Request('GET', '/v2/patient-access/rebooking-prefill');
    $rebooking = $tokens->issueRebookingAccess('patient@example.test', '1', '2', '3', 4);
    $request->set_params(['patient_access_token' => $rebooking]);
    assert_true($guard->allowRebookingRead($request) instanceof WP_Error, 'Rebooking tokens belong in the request header.');
    $request->set_header(PublicRequestGuard::PATIENT_ACCESS_TOKEN_HEADER, $tokens->issue('patient@example.test', '3', ['1']));
    assert_true($guard->allowRebookingRead($request) instanceof WP_Error, 'A legacy patient-history token must not unlock rebooking.');
    $request->set_header(PublicRequestGuard::PATIENT_ACCESS_TOKEN_HEADER, $rebooking);
    assert_true($guard->allowRebookingRead($request) === true, 'A valid rebooking token must pass the rebooking route guard.');
    assert_true($guard->allowPatientAccessRead($request) instanceof WP_Error, 'The rebooking token must not unlock legacy patient history.');
}

function make_attempt_request(BookingAttemptStore $store, string $action): WP_REST_Request
{
    $token = PublicRequestGuard::issueAttemptToken();
    $attempt = $store->create(['status' => 'preflighted', 'attempt_token_hash' => PublicRequestGuard::hashAttemptToken($token)]);
    $request = new WP_REST_Request('POST', '/v2/booking-attempts/' . $action);
    $request->set_header('X-ES-Attempt-Token', $token);
    $request->set_params(['attempt_id' => $attempt['attempt_id']]);
    return $request;
}

function test_many_bookings_from_one_ip_do_not_block_each_other(): void
{
    $store = new BookingAttemptStore();
    $guard = new PublicRequestGuard($store);
    for ($i = 0; $i < 100; $i++) {
        assert_true($guard->allowBookingPreflight(new WP_REST_Request('POST', '/v2/booking-attempts/preflight')) === true, 'Preflight blocked');
        assert_true($guard->allowAttemptMutation(make_attempt_request($store, 'finalize')) === true, 'Finalize blocked by other bookings');
    }
}

function test_status_polling_and_quotes_do_not_use_booking_budgets(): void
{
    $store = new BookingAttemptStore();
    $guard = new PublicRequestGuard($store);
    $finalize = make_attempt_request($store, 'finalize');
    $status = new WP_REST_Request('GET', '/v2/booking-attempts/status');
    $status->set_header('X-ES-Attempt-Token', (string) $finalize->get_header('X-ES-Attempt-Token'));
    $status->set_params(['attempt_id' => $finalize->get_param('attempt_id')]);
    for ($i = 0; $i < 600; $i++) {
        assert_true($guard->allowAttemptMutation($status) === true, 'Status polling within budget was denied');
    }
    assert_true($guard->allowAttemptMutation($status) instanceof WP_Error, 'Status polling must stay limited');
    assert_true($guard->allowAttemptMutation($finalize) === true, 'Status polling blocked finalize');

    $quote = new WP_REST_Request('POST', '/v2/booking-attempts/return-policy-quote');
    do {
        $allowed = $guard->allowBookingQuote($quote);
    } while ($allowed === true);
    assert_true($guard->allowBookingPreflight(new WP_REST_Request('POST', '/v2/booking-attempts/preflight')) === true, 'Quotes blocked preflight');
}

function test_forwarded_ip_is_used_only_behind_a_trusted_proxy(): void
{
    define('WP_CLINIKO_TRUSTED_PROXIES', '10.0.0.0/8, 2400:cb00::/32');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1, 203.0.113.9, 10.2.3.4';
    foreach (['10.1.1.1' => '203.0.113.9', '2400:cb00::1' => '203.0.113.9', '198.51.100.7' => '198.51.100.7'] as $remote => $expected) {
        $_SERVER['REMOTE_ADDR'] = $remote;
        assert_true(App\Support\ClientIp::get() === $expected, "Wrong client IP for {$remote}");
    }
    unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    $_SERVER['REMOTE_ADDR'] = '10.1.1.1';
    assert_true(App\Support\ClientIp::get() === '10.1.1.1', 'Missing header must fall back to the connection');
    assert_true(App\Support\ClientIp::rateLimitKey() === '10.1.1.1', 'IPv4 limits stay per address');

    // One IPv6 connection controls a whole /64, so it shares one limit.
    $_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa::1';
    $first = App\Support\ClientIp::rateLimitKey();
    $_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:ffff:1:2:3';
    assert_true($first === '2001:db8:1:2::/64' && App\Support\ClientIp::rateLimitKey() === $first, 'IPv6 must be limited per /64');
    $_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::1';
    assert_true(App\Support\ClientIp::rateLimitKey() !== $first, 'Different /64 networks keep separate limits');
}

function run_test(string $name, callable $test): bool
{
    reset_guard_state();

    try {
        $test();
        echo "[PASS] {$name}\n";
        return true;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: " . get_class($e) . ': ' . $e->getMessage() . " ({$e->getFile()}:{$e->getLine()})\n";
        return false;
    }
}

$tests = [
    'public_mutation_without_guard_token' => 'test_public_mutation_without_guard_token',
    'attempt_mutation_requires_matching_attempt_token' => 'test_attempt_mutation_requires_matching_attempt_token',
    'public_read_without_guard_token' => 'test_public_read_without_guard_token',
    'patient_access_request_is_rate_limited' => 'test_patient_access_request_is_rate_limited',
    'rebooking_read_requires_its_own_header_token' => 'test_rebooking_read_requires_its_own_header_token',
    'patient_access_verify_is_rate_limited_and_status_handoff_is_retired' => 'test_patient_access_verify_is_rate_limited_and_status_handoff_is_retired',
    'retired_legacy_mutations_and_forwarded_ip_spoofing' => 'test_retired_legacy_mutations_and_forwarded_ip_spoofing',
    'many_bookings_from_one_ip_do_not_block_each_other' => 'test_many_bookings_from_one_ip_do_not_block_each_other',
    'status_polling_and_quotes_do_not_use_booking_budgets' => 'test_status_polling_and_quotes_do_not_use_booking_budgets',
    'forwarded_ip_is_used_only_behind_a_trusted_proxy' => 'test_forwarded_ip_is_used_only_behind_a_trusted_proxy',
];

$passed = 0;
foreach ($tests as $name => $fn) {
    if (run_test($name, $fn)) {
        $passed++;
    }
}

$total = count($tests);
echo "\n{$passed}/{$total} request guard tests passed.\n";

exit($passed === $total ? 0 : 1);
