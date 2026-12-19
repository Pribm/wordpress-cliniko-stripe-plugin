<?php

namespace App\Service;

use App\Exception\ApiException;
use App\Model\AppointmentType;
use App\Model\Attendee;
use App\Model\Booking;
use App\Model\Patient;
use App\Model\PatientForm;
use App\Widgets\ClinikoForm\RebookingDestinations;

if (!defined('ABSPATH')) {
    exit;
}

class PatientAccessService
{
    private const DEFAULT_HISTORY_LIMIT = 5;
    private const MAX_HISTORY_LIMIT = 10;
    private const MAX_PATIENT_MATCHES = 5;
    private const MAX_SHARED_EMAIL_MATCHES = 100;

    private NotificationService $notifications;
    private PatientAccessTokenService $tokens;
    private PatientAccessRequestStateService $requestStates;
    private PatientAccessRequestLookupCacheService $requestLookupCache;
    private float $minimumReplySeconds;

    /**
     * @param float|null $minimumReplySeconds Shortest time a code request may take when the
     *        server cannot send the reply before the lookup. Defaults to 3 seconds outside the CLI.
     */
    public function __construct(
        ?NotificationService $notifications = null,
        ?PatientAccessTokenService $tokens = null,
        ?PatientAccessRequestStateService $requestStates = null,
        ?PatientAccessRequestLookupCacheService $requestLookupCache = null,
        ?float $minimumReplySeconds = null
    ) {
        $this->minimumReplySeconds = max(0.0, $minimumReplySeconds ?? (PHP_SAPI === 'cli' ? 0.0 : 3.0));
        $this->notifications = $notifications ?: new NotificationService();
        $this->tokens = $tokens ?: new PatientAccessTokenService();
        $this->requestStates = $requestStates ?: new PatientAccessRequestStateService();
        $this->requestLookupCache = $requestLookupCache ?: new PatientAccessRequestLookupCacheService($this->tokens);
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function requestAccessCode(array $body): array
    {
        $email = $this->tokens->normalizeEmail((string) ($body['email'] ?? ''));
        $appointmentTypeId = trim((string) ($body['appointment_type_id'] ?? $body['module_id'] ?? ''));
        $returnUrl = trim((string) ($body['return_url'] ?? ''));
        // Selects that booking page's email wording. It is read from the saved page, never from the request.
        $pageId = max(0, (int) ($body['page_id'] ?? 0));
        // Caller-selected correlation IDs must never receive patient bearer tokens.

        if ($email === '' || (function_exists('is_email') && !is_email($email))) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Please provide a valid email address.',
            ];
        }

        $startedAt = microtime(true);
        if (($body['flow'] ?? '') === 'rebooking') {
            return $this->requestRebookingCode($email, $startedAt, $pageId);
        }

        if ($appointmentTypeId === '') {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Appointment type is required.',
            ];
        }

        // The challenge is issued before anything is looked up, and verifyAccessCode() looks the
        // patient up again. The reply cannot then reveal who is a patient or what they booked.
        $challenge = $this->tokens->issueChallenge($email, $appointmentTypeId, [str_repeat('0', 20)]);
        if ($challenge['challenge_token'] === '') {
            return [
                'ok' => false,
                'status' => 500,
                'message' => 'Verification is temporarily unavailable.',
            ];
        }

        return $this->replyBeforeWork(
            $startedAt,
            $this->requestAccessCodeSent((string) $challenge['challenge_token'], (int) $challenge['expires_in']),
            fn (): ?array => $this->sendAccessCodeEmail($email, $appointmentTypeId, $returnUrl, $challenge, $pageId)
        );
    }

    /**
     * Emails the code and magic link when the email has a completed booking of this type.
     *
     * @param array{challenge_token:string,code:string,expires_in:int} $challenge
     * @return array<string,mixed>|null An error reply, or null.
     */
    private function sendAccessCodeEmail(string $email, string $appointmentTypeId, string $returnUrl, array $challenge, int $pageId): ?array
    {
        $client = cliniko_client(false);
        $lookup = $this->resolveRequestLookup($email, $client, $appointmentTypeId);
        if (!$lookup['ok']) {
            error_log('[PatientAccessService] Patient access lookup failed: ' . (string) $lookup['error']);

            return [
                'ok' => false,
                'status' => 503,
                'message' => 'We could not check your completed bookings right now. Please try again.',
            ];
        }

        $patientIds = $lookup['patient_ids'];
        $latestBookingContext = $lookup['latest_booking_context'];
        if (empty($patientIds) || $latestBookingContext === null) {
            return null;
        }

        $owners = $this->findPatientIdsByEmailWithStatus($email, $client, true);
        if (!$owners['ok']) {
            error_log('[PatientAccessService] Patient access lookup failed: ' . (string) $owners['error']);

            return [
                'ok' => false,
                'status' => 503,
                'message' => 'We could not check your completed bookings right now. Please try again.',
            ];
        }

        if (!$this->belongToOnePerson($owners['patients'])) {
            // This route cannot ask who is booking, so a shared mailbox gets no code or saved details.
            $template = ReturningPatientEmailTemplate::forPage(ReturningPatientEmailTemplate::SHARED, $pageId);
            $sent = $this->notifications->sendHtmlEmail(
                $email,
                ReturningPatientEmailTemplate::subject($template),
                ReturningPatientEmailTemplate::render($template)
            );
            if (!$sent) {
                error_log('[PatientAccessService] Could not send a patient access email.');
            }

            return null;
        }

        $accessToken = $this->tokens->issue($email, $appointmentTypeId, $patientIds, $latestBookingContext);
        $magicLink = $accessToken !== '' ? $this->tokens->buildMagicHashLink($returnUrl, $accessToken) : '';

        $appointmentLabel = trim((string) ($latestBookingContext['appointment_label'] ?? ''));
        $vars = [
            'appointment_type' => $appointmentLabel,
            'expires_minutes' => (string) max(1, (int) ceil(max(1, (int) $challenge['expires_in']) / 60)),
            'link_expires_minutes' => (string) max(1, (int) ceil($this->tokens->ttl() / 60)),
        ];
        $template = ReturningPatientEmailTemplate::forPage(ReturningPatientEmailTemplate::ACCESS, $pageId);
        $sent = $this->notifications->sendHtmlEmail(
            $email,
            ReturningPatientEmailTemplate::subject($template, $vars),
            ReturningPatientEmailTemplate::render(
                $template,
                $vars,
                trim((string) $challenge['code']),
                $magicLink !== '' ? [['label' => $appointmentLabel, 'url' => $magicLink]] : []
            )
        );
        if (!$sent) {
            // A different reply here would reveal that the email matched.
            error_log('[PatientAccessService] Could not send a patient access email.');
        }

        return null;
    }

    /**
     * Sends the reply before the lookup and email where the server can finish a response early,
     * so how long a reply takes never depends on whether the email matched. Elsewhere the work
     * runs now and every reply is held to the same minimum time.
     *
     * @param array<string,mixed> $reply
     * @param callable():(array<string,mixed>|null) $work Returns an error reply, or null.
     * @return array<string,mixed>
     */
    private function replyBeforeWork(float $startedAt, array $reply, callable $work): array
    {
        if (PHP_SAPI !== 'cli' && (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request'))) {
            register_shutdown_function(static function () use ($work): void {
                ignore_user_abort(true);
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                } else {
                    call_user_func('litespeed_finish_request');
                }

                try {
                    $work();
                } catch (\Throwable $e) {
                    error_log('[PatientAccessService] Patient access email failed: ' . $e->getMessage());
                }
            });

            return $reply;
        }

        $error = $work();
        $wait = $this->minimumReplySeconds - (microtime(true) - $startedAt);
        if ($wait > 0) {
            usleep((int) round($wait * 1000000));
        }

        return $error ?? $reply;
    }

    /** @return array<string,mixed> */
    private function requestAccessCodeSent(string $challengeToken, int $expiresIn): array
    {
        return [
            'ok' => true,
            'status' => 200,
            'message' => 'If we found a completed booking of this type for that email, we sent a 6-digit code and a secure link. Check your inbox and spam folder.',
            'challenge_token' => $challengeToken,
            'expires_in' => max(1, $expiresIn),
            'request_id' => '',
        ];
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function requestAccessLink(array $body): array
    {
        return $this->requestAccessCode($body);
    }

    /** @return array<string,mixed> */
    private function requestRebookingCode(string $email, float $startedAt, int $pageId): array
    {
        // The code only proves access to the mailbox. verifyAccessCode() looks the email up again,
        // and asks who is booking when it belongs to several people.
        $challenge = $this->tokens->issueChallenge($email, '', [], [], true);
        if ($challenge['challenge_token'] === '') {
            return ['ok' => false, 'status' => 500, 'message' => 'Verification is temporarily unavailable.'];
        }

        return $this->replyBeforeWork(
            $startedAt,
            [
                'ok' => true,
                'status' => 200,
                'message' => 'If we could match your email to a patient record, we sent you a 6-digit code. Check your inbox and spam folder.',
                'challenge_token' => $challenge['challenge_token'],
                'expires_in' => $challenge['expires_in'],
            ],
            fn (): ?array => $this->sendRebookingCodeEmail($email, $challenge, $pageId)
        );
    }

    /**
     * @param array{challenge_token:string,code:string,expires_in:int} $challenge
     * @return array<string,mixed>|null An error reply, or null.
     */
    private function sendRebookingCodeEmail(string $email, array $challenge, int $pageId): ?array
    {
        $lookup = $this->findPatientIdsByEmailWithStatus($email, cliniko_client(false), true);
        if (!$lookup['ok']) {
            error_log('[PatientAccessService] Rebooking lookup failed: ' . (string) $lookup['error']);
            return ['ok' => false, 'status' => 503, 'message' => 'We could not check your bookings right now. Please try again.'];
        }

        $patientIds = $lookup['patient_ids'];
        if ($patientIds !== []) {
            // Booking links open one patient's details, so never send them to a mailbox several people share.
            $choices = $this->belongToOnePerson($lookup['patients'])
                ? $this->rebookingChoicesForPatients($email, $patientIds) ?? []
                : [];
            $vars = [
                'expires_minutes' => (string) max(1, (int) ceil($challenge['expires_in'] / 60)),
                'link_expires_minutes' => (string) max(1, (int) ceil($this->tokens->ttl() / 60)),
            ];
            $template = ReturningPatientEmailTemplate::forPage(ReturningPatientEmailTemplate::CODE, $pageId);
            $links = array_map(static fn (array $choice): array => ['label' => (string) $choice['label'], 'url' => (string) $choice['url']], $choices);
            $sent = $this->notifications->sendHtmlEmail(
                $email,
                ReturningPatientEmailTemplate::subject($template, $vars),
                ReturningPatientEmailTemplate::render($template, $vars, (string) $challenge['code'], $links)
            );
            if (!$sent) {
                error_log('[PatientAccessService] Could not send a rebooking verification email.');
            }
        }

        return null;
    }

    /**
     * Cliniko allows several records per email. Records with the same name and
     * date of birth are duplicates of one person.
     *
     * @param array<int,Patient> $patients
     */
    private function belongToOnePerson(array $patients): bool
    {
        if (count($patients) < 2) {
            return true;
        }

        $identities = array_unique(array_map([$this, 'patientIdentity'], $patients));
        return count($identities) === 1 && reset($identities) !== '';
    }

    private function patientIdentity(Patient $patient): string
    {
        return $this->identityKey($patient->getFirstName(), $patient->getLastName(), $patient->getDateOfBirth());
    }

    /** Ignores case, accents, spaces and punctuation. Empty when any part is missing. */
    private function identityKey(mixed $firstName, mixed $lastName, mixed $dateOfBirth): string
    {
        $parts = [];
        foreach ([$firstName, $lastName] as $name) {
            $name = is_string($name) ? $name : '';
            $name = function_exists('remove_accents') ? remove_accents($name) : $name;
            $name = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $name);
            $parts[] = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        }
        $parts[] = is_string($dateOfBirth) ? PatientSubmissionSanitizer::normalizeDateYmd($dateOfBirth) : '';

        return in_array('', $parts, true) ? '' : implode('|', $parts);
    }

    /**
     * Finishes a rebooking verification after the emailed code was accepted.
     *
     * @param mixed $identity First name, last name and date of birth, when the patient was asked for them.
     * @return array<string,mixed>
     */
    private function verifyRebookingPatient(string $email, mixed $identity): array
    {
        $lookup = $this->findPatientIdsByEmailWithStatus($email, cliniko_client(false), true);
        if (!$lookup['ok']) {
            return ['ok' => false, 'status' => 503, 'message' => 'We could not check your bookings right now. Please try again.'];
        }
        if ($lookup['patient_ids'] === []) {
            return ['ok' => false, 'status' => 403, 'message' => 'The verification code is invalid or has expired.'];
        }

        $patientIds = $lookup['patient_ids'];
        if (!$this->belongToOnePerson($lookup['patients'])) {
            if (!is_array($identity)) {
                return [
                    'ok' => true,
                    'status' => 200,
                    'identity_required' => true,
                    'message' => 'More than one person uses this email address. Tell us who is booking.',
                    'choices' => [],
                ];
            }
            if ($this->tokens->identityLocked($email)) {
                return [
                    'ok' => false,
                    'status' => 429,
                    'reason' => 'identity_locked',
                    'message' => 'Too many attempts. Please try again in an hour, or continue with this booking.',
                ];
            }

            $submitted = $this->identityKey(
                $identity['first_name'] ?? null,
                $identity['last_name'] ?? null,
                $identity['date_of_birth'] ?? null
            );
            if ($submitted === '') {
                return [
                    'ok' => false,
                    'status' => 422,
                    'reason' => 'identity_incomplete',
                    'message' => 'Enter your first name, last name and date of birth.',
                ];
            }

            $patientIds = [];
            foreach ($lookup['patients'] as $patient) {
                if ($this->patientIdentity($patient) === $submitted) {
                    $patientIds[] = trim((string) $patient->getId());
                }
            }
            if ($patientIds === []) {
                $this->tokens->recordIdentityFailure($email);
                return [
                    'ok' => false,
                    'status' => 403,
                    'reason' => 'identity_mismatch',
                    'message' => 'Those details don’t match a patient with this email address. Enter them as you did when you first booked, or continue with this booking.',
                ];
            }
        }

        $choices = $this->rebookingChoicesForPatients($email, $patientIds);
        return $choices !== null
            ? ['ok' => true, 'status' => 200, 'choices' => $choices]
            : ['ok' => false, 'status' => 503, 'message' => 'We could not check your bookings right now. Please try again.'];
    }

    /**
     * Lists each appointment type once, using the latest booking across one
     * person's duplicate records.
     *
     * @param array<int,string> $patientIds
     * @return list<array{appointment_type_id:string,label:string,url:string}>|null
     */
    private function rebookingChoicesForPatients(string $email, array $patientIds): ?array
    {
        $latest = [];
        foreach (array_slice($patientIds, 0, self::MAX_PATIENT_MATCHES) as $patientId) {
            $choices = $this->rebookingChoices($email, $patientId);
            if ($choices === null) {
                return null;
            }
            foreach ($choices as $choice) {
                $known = $latest[$choice['appointment_type_id']] ?? null;
                if ($known === null || strtotime($choice['starts_at']) > strtotime($known['starts_at'])) {
                    $latest[$choice['appointment_type_id']] = $choice;
                }
            }
        }

        $latest = array_values($latest);
        usort($latest, static fn (array $a, array $b): int => (int) strtotime($b['starts_at']) <=> (int) strtotime($a['starts_at']));
        return array_map(static function (array $choice): array {
            unset($choice['starts_at']);
            return $choice;
        }, $latest);
    }

    /** @return list<array{appointment_type_id:string,label:string,url:string,starts_at:string}>|null */
    private function rebookingChoices(string $email, string $patientId): ?array
    {
        $destinations = [];
        foreach (array_keys(RebookingDestinations::candidates()) as $typeId) {
            $pageId = RebookingDestinations::pageId((string) $typeId);
            $url = $pageId > 0 ? get_permalink($pageId) : false;
            if ($url) {
                $destinations[$typeId] = ['page_id' => $pageId, 'url' => $url];
            }
        }
        if ($destinations === []) {
            return [];
        }

        $client = cliniko_client(false);
        $query = 'bookings?per_page=100&sort=starts_at:desc'
            . '&q[]=' . rawurlencode('patient_ids:~' . $patientId);
        $choices = [];
        $nextUrl = $query;
        $visitedUrls = [];
        while ($nextUrl !== '' && !isset($visitedUrls[$nextUrl]) && $destinations !== []) {
            $visitedUrls[$nextUrl] = true;
            $response = $client->get($nextUrl);
            if (!$response->isSuccessful()) {
                error_log('[PatientAccessService] Could not load rebooking history from Cliniko.');
                return null;
            }

            foreach ($response->data['bookings'] ?? [] as $row) {
                if (!is_array($row) || !$this->isEligibleBookingRow($row)) {
                    continue;
                }
                $item = $this->buildHistoryItemFromBookingRow($row);
                $typeId = $item['appointment_type_id'];
                $destination = $destinations[$typeId] ?? null;
                $bookingId = $item['booking_id'];
                if ($destination === null || $bookingId === '') {
                    continue;
                }

                $bookingPatient = $this->extractLinkedResourceId($row['patient']['links']['self'] ?? null)
                    ?? trim((string) ($row['patient_id'] ?? ''));
                if ($bookingPatient !== $patientId && ($bookingPatient !== ''
                    || $this->findEligibleAttendeeRowForBookingAndPatient($bookingId, $patientId, $client) === null)) {
                    continue;
                }

                $label = trim((string) ($row['appointment_type_name'] ?? ''));
                if ($label === '') {
                    $label = AppointmentType::find($typeId, $client, false)?->getName() ?: 'Previous appointment';
                }
                $token = $this->tokens->issueRebookingAccess($email, $patientId, $bookingId, $typeId, $destination['page_id']);
                if ($token !== '') {
                    $choices[] = [
                        'appointment_type_id' => $typeId,
                        'label' => $label,
                        'url' => $this->tokens->buildRebookingLink($destination['url'], $token),
                        'starts_at' => (string) ($row['starts_at'] ?? ''),
                    ];
                }
                unset($destinations[$typeId]);
            }

            $nextUrl = (string) ($response->data['links']['next'] ?? '');
        }
        return $choices;
    }

    /** @param array<string,mixed> $claims @return array<string,mixed>|null */
    public function getRebookingPrefill(array $claims, int $pageId): ?array
    {
        $typeId = (string) $claims['appointment_type_id'];
        if ($pageId <= 0 || $pageId !== (int) ($claims['page_id'] ?? 0) || $pageId !== RebookingDestinations::pageId($typeId)) {
            return null;
        }

        $prefill = $this->getPrefill((string) $claims['sub'], (string) $claims['latest_booking_id'], $typeId, $claims['patient_ids'], true);
        if ($prefill !== null) {
            $prefill['appointment']['status'] = 'booked';
        }
        return $prefill;
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function verifyAccessCode(array $body): array
    {
        $email = $this->tokens->normalizeEmail((string) ($body['email'] ?? ''));
        $code = preg_replace('/\D+/', '', (string) ($body['code'] ?? ''));
        $challengeToken = trim((string) ($body['challenge_token'] ?? ''));

        if ($email === '' || (function_exists('is_email') && !is_email($email))) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Please provide a valid email address.',
            ];
        }

        if (!preg_match('/^\d{6}$/', (string) $code)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Please enter the 6-digit code sent to your email.',
            ];
        }

        $challengeClaims = $challengeToken !== ''
            ? $this->tokens->verifyChallenge($challengeToken, $email, (string) $code)
            : null;

        if ($challengeClaims === null) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'The verification code is invalid or has expired.',
            ];
        }

        $appointmentTypeId = trim((string) ($challengeClaims['appointment_type_id'] ?? ''));
        if (($challengeClaims['rebooking'] ?? false) === true) {
            return $this->verifyRebookingPatient($email, $body['identity'] ?? null);
        }
        if ($appointmentTypeId === '') {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Appointment type is required.',
            ];
        }

        // The challenge names no patient. Look the email up again (cached since the request)
        // and refuse a mailbox several people share, as the request did.
        $invalid = ['ok' => false, 'status' => 403, 'message' => 'The verification code is invalid or has expired.'];
        $client = cliniko_client(false);
        $lookup = $this->resolveRequestLookup($email, $client, $appointmentTypeId);
        $owners = $lookup['ok'] ? $this->findPatientIdsByEmailWithStatus($email, $client, true) : null;
        if (!$lookup['ok'] || $owners === null || !$owners['ok']) {
            return ['ok' => false, 'status' => 503, 'message' => 'We could not check your completed bookings right now. Please try again.'];
        }
        if (empty($lookup['patient_ids']) || $lookup['latest_booking_context'] === null || !$this->belongToOnePerson($owners['patients'])) {
            return $invalid;
        }

        $accessToken = $this->tokens->issue($email, $appointmentTypeId, $lookup['patient_ids'], $lookup['latest_booking_context']);
        if ($accessToken === '') {
            return [
                'ok' => false,
                'status' => 500,
                'message' => 'We could not complete verification.',
            ];
        }

        return [
            'ok' => true,
            'status' => 200,
            'message' => 'Verification successful.',
            'access_token' => $accessToken,
            'expires_in' => $this->tokens->ttl(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function getRequestStatus(string $requestId): array
    {
        return $this->requestStates->getStatus($requestId, true);
    }

    /**
     * @return array<string,mixed>
     */
    public function completeRequest(string $requestId, string $accessToken): array
    {
        return $this->requestStates->complete($requestId, $accessToken);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function getHistory(
        string $email,
        int $limit = self::DEFAULT_HISTORY_LIMIT,
        string $appointmentTypeId = '',
        array $patientIds = []
    ): array
    {
        return $this->loadHistoryItems(
            $this->tokens->normalizeEmail($email),
            $limit,
            trim($appointmentTypeId),
            $this->tokens->normalizePatientIds($patientIds)
        );
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getPrefill(
        string $email,
        string $bookingId,
        string $appointmentTypeId = '',
        array $patientIds = [],
        bool $rebooking = false
    ): ?array
    {
        $context = $this->loadAuthorizedBookingContext(
            $this->tokens->normalizeEmail($email),
            $bookingId,
            trim($appointmentTypeId),
            $this->tokens->normalizePatientIds($patientIds)
        );
        if ($context === null) {
            return null;
        }

        $patientData = $this->fetchPatientData($context['patient_id'], $context['client']);
        if ($patientData === null || ($rebooking && $this->tokens->normalizeEmail((string) ($patientData['email'] ?? '')) !== $email)) {
            return null;
        }

        $latestForm = $context['attendee_row'] !== null
            ? $this->fetchLatestPatientFormForAttendeeRow($context['attendee_row'], $context['client'], true, $rebooking)
            : null;
        $patientForms = $latestForm !== null ? [$latestForm] : [];

        return [
            'appointment' => $context['history_item'],
            'forms' => $patientForms,
            'latest_form' => $latestForm,
            'prefill' => [
                'patient' => $this->buildPatientPrefill($patientData, $context['history_item']),
                'content' => [
                    'sections' => $latestForm['content_sections'] ?? [],
                ],
                'history' => [
                    'booking_id' => $context['history_item']['booking_id'],
                    'appointment_id' => $context['history_item']['appointment_id'],
                    'patient_form_id' => $latestForm['id'] ?? '',
                    'starts_at' => $context['history_item']['starts_at'],
                    'appointment_label' => $context['history_item']['appointment_label'],
                    'appointment_type_id' => $context['history_item']['appointment_type_id'],
                    'practitioner_id' => $context['history_item']['practitioner_id'],
                    'practitioner_name' => $context['history_item']['practitioner_name'],
                ],
            ],
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getLatestPrefill(
        string $email,
        string $appointmentTypeId = '',
        array $patientIds = [],
        array $latestContext = []
    ): ?array
    {
        $normalizedEmail = $this->tokens->normalizeEmail($email);
        $normalizedAppointmentTypeId = trim($appointmentTypeId);
        $normalizedPatientIds = $this->tokens->normalizePatientIds($patientIds);
        $normalizedLatestContext = [
            'booking_id' => trim((string) ($latestContext['booking_id'] ?? '')),
            'patient_id' => trim((string) ($latestContext['patient_id'] ?? '')),
            'starts_at' => trim((string) ($latestContext['starts_at'] ?? '')),
            'appointment_label' => trim((string) ($latestContext['appointment_label'] ?? '')),
            'practitioner_id' => trim((string) ($latestContext['practitioner_id'] ?? '')),
            'practitioner_name' => trim((string) ($latestContext['practitioner_name'] ?? '')),
        ];
        $cachedLookup = $normalizedEmail !== '' && $normalizedAppointmentTypeId !== ''
            ? $this->requestLookupCache->load($normalizedEmail, $normalizedAppointmentTypeId, 0, false)
            : null;

        $context = $normalizedLatestContext['booking_id'] !== '' && $normalizedLatestContext['patient_id'] !== ''
            ? $this->loadStoredLatestAuthorizedContext(
                $normalizedAppointmentTypeId,
                $normalizedPatientIds,
                $normalizedLatestContext
            )
            : null;

        if ($context === null) {
            $context = $this->loadLatestAuthorizedBookingContext(
                $normalizedEmail,
                $normalizedAppointmentTypeId,
                $normalizedPatientIds
            );
        }
        if ($context === null) {
            return null;
        }

        $patientPrefill = $this->resolveCachedLatestPatientPrefill(
            $cachedLookup,
            $context['history_item'],
            (string) $context['patient_id'],
            $normalizedPatientIds
        );
        if ($patientPrefill === null) {
            $patientData = $this->fetchPatientData($context['patient_id'], $context['client']);
            if ($patientData === null) {
                return null;
            }

            $patientPrefill = $this->buildPatientPrefill($patientData, $context['history_item']);
        }

        $latestForm = $context['attendee_row'] !== null
            ? $this->fetchLatestPatientFormForAttendeeRow($context['attendee_row'], $context['client'], true)
            : null;
        $patientForms = $latestForm !== null ? [$latestForm] : [];

        return [
            'appointment' => $context['history_item'],
            'forms' => $patientForms,
            'latest_form' => $latestForm,
            'prefill' => [
                'patient' => $patientPrefill,
                'content' => [
                    'sections' => $latestForm['content_sections'] ?? [],
                ],
                'history' => [
                    'booking_id' => $context['history_item']['booking_id'],
                    'appointment_id' => $context['history_item']['appointment_id'],
                    'patient_form_id' => $latestForm['id'] ?? '',
                    'starts_at' => $context['history_item']['starts_at'],
                    'appointment_label' => $context['history_item']['appointment_label'],
                    'appointment_type_id' => $context['history_item']['appointment_type_id'],
                    'practitioner_id' => $context['history_item']['practitioner_id'],
                    'practitioner_name' => $context['history_item']['practitioner_name'],
                ],
            ],
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function loadHistoryItems(
        string $email,
        int $limit,
        string $appointmentTypeId = '',
        array $patientIds = []
    ): array
    {
        $appointmentTypeId = trim($appointmentTypeId);
        if ($appointmentTypeId === '' || ($email === '' && empty($patientIds))) {
            return [];
        }

        $limit = max(1, min(self::MAX_HISTORY_LIMIT, $limit));
        $client = cliniko_client(false);
        $resolvedPatientIds = !empty($patientIds)
            ? $this->tokens->normalizePatientIds($patientIds)
            : $this->findPatientIdsByEmail($email, $client);
        if (empty($resolvedPatientIds)) {
            return [];
        }

        $bookingRows = $this->loadBookingRowsForPatients(
            $resolvedPatientIds,
            $client,
            $appointmentTypeId,
            max(8, min(40, $limit * 4))
        );
        if (empty($bookingRows)) {
            return [];
        }

        $items = [];
        foreach ($bookingRows as $bookingRow) {
            $item = $this->buildHistoryItemFromBookingRow($bookingRow);
            $items[$item['booking_id']] = $item;
            if (count($items) >= $limit) {
                break;
            }
        }

        usort($items, static function (array $a, array $b): int {
            $aTs = strtotime((string) ($a['starts_at'] ?? '')) ?: 0;
            $bTs = strtotime((string) ($b['starts_at'] ?? '')) ?: 0;
            return $bTs <=> $aTs;
        });

        return array_slice($items, 0, $limit);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function loadAuthorizedBookingContext(
        string $email,
        string $bookingId,
        string $appointmentTypeId = '',
        array $patientIds = []
    ): ?array
    {
        $appointmentTypeId = trim($appointmentTypeId);
        if (trim($bookingId) === '' || $appointmentTypeId === '') {
            return null;
        }

        $client = cliniko_client(false);
        $resolvedPatientIds = !empty($patientIds)
            ? $this->tokens->normalizePatientIds($patientIds)
            : $this->findPatientIdsByEmail($email, $client);
        if (empty($resolvedPatientIds)) {
            return null;
        }

        $bookingRow = $this->fetchBookingRowById($bookingId, $client);
        if (empty($bookingRow) || !$this->isEligibleBookingRow($bookingRow, $appointmentTypeId)) {
            return null;
        }

        $patientId = $this->extractLinkedResourceId($bookingRow['patient']['links']['self'] ?? null)
            ?? trim((string) ($bookingRow['patient_id'] ?? ''));
        $attendeeRow = $this->findEligibleAttendeeRowForBooking($bookingRow, $resolvedPatientIds, $client);
        if ($patientId === '' && $attendeeRow !== null) {
            $patientId = $this->extractLinkedResourceId($attendeeRow['patient']['links']['self'] ?? null)
                ?? trim((string) ($attendeeRow['patient_id'] ?? ''));
        }

        if ($patientId === '' || !in_array($patientId, $resolvedPatientIds, true)) {
            return null;
        }

        $historyItem = $this->buildHistoryItemFromBookingRow($bookingRow);

        if (!hash_equals($appointmentTypeId, (string) ($historyItem['appointment_type_id'] ?? ''))) {
            return null;
        }

        return [
            'client' => $client,
            'attendee_row' => $attendeeRow,
            'patient_id' => $patientId,
            'history_item' => $historyItem,
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function loadLatestAuthorizedBookingContext(
        string $email,
        string $appointmentTypeId = '',
        array $patientIds = []
    ): ?array
    {
        $appointmentTypeId = trim($appointmentTypeId);
        if ($appointmentTypeId === '') {
            return null;
        }

        $client = cliniko_client(false);
        $resolvedPatientIds = !empty($patientIds)
            ? $this->tokens->normalizePatientIds($patientIds)
            : $this->findPatientIdsByEmail($email, $client);
        if (empty($resolvedPatientIds)) {
            return null;
        }

        $bookingRows = $this->loadBookingRowsForPatients(
            $resolvedPatientIds,
            $client,
            $appointmentTypeId,
            1
        );
        $bookingRow = is_array($bookingRows[0] ?? null) ? $bookingRows[0] : null;
        if ($bookingRow === null || !$this->isEligibleBookingRow($bookingRow, $appointmentTypeId)) {
            return null;
        }

        $patientId = $this->extractLinkedResourceId($bookingRow['patient']['links']['self'] ?? null)
            ?? trim((string) ($bookingRow['patient_id'] ?? ''));
        $attendeeRow = $this->findEligibleAttendeeRowForBooking($bookingRow, $resolvedPatientIds, $client);
        if ($patientId === '' && $attendeeRow !== null) {
            $patientId = $this->extractLinkedResourceId($attendeeRow['patient']['links']['self'] ?? null)
                ?? trim((string) ($attendeeRow['patient_id'] ?? ''));
        }

        if ($patientId === '' || !in_array($patientId, $resolvedPatientIds, true)) {
            return null;
        }

        $historyItem = $this->buildHistoryItemFromBookingRow($bookingRow);

        if (!hash_equals($appointmentTypeId, (string) ($historyItem['appointment_type_id'] ?? ''))) {
            return null;
        }

        return [
            'client' => $client,
            'attendee_row' => $attendeeRow,
            'patient_id' => $patientId,
            'history_item' => $historyItem,
        ];
    }

    /**
     * @param array<int,string> $patientIds
     * @return array<string,mixed>|null
     */
    private function loadStoredLatestAuthorizedContext(
        string $appointmentTypeId,
        array $patientIds,
        array $latestContext
    ): ?array
    {
        $bookingId = trim((string) ($latestContext['booking_id'] ?? ''));
        $patientId = trim((string) ($latestContext['patient_id'] ?? ''));
        if ($appointmentTypeId === '' || $bookingId === '' || $patientId === '') {
            return null;
        }

        if (!empty($patientIds) && !in_array($patientId, $patientIds, true)) {
            return null;
        }

        $client = cliniko_client(false);
        $attendeeRow = $this->findEligibleAttendeeRowForBookingAndPatient($bookingId, $patientId, $client);
        if ($attendeeRow === null) {
            return null;
        }

        return [
            'client' => $client,
            'attendee_row' => $attendeeRow,
            'patient_id' => $patientId,
            'history_item' => $this->buildHistoryItemFromStoredLatestContext(
                $bookingId,
                $appointmentTypeId,
                $latestContext
            ),
        ];
    }

    /**
     * @param array<int,string> $patientIds
     * @return array<string,mixed>|null
     */
    private function findLatestBookingContext(
        array $patientIds,
        $client,
        string $appointmentTypeId
    ): ?array {
        $result = $this->findLatestBookingContextWithStatus($patientIds, $client, $appointmentTypeId);
        return $result['ok'] ? $result['latest_booking_context'] : null;
    }

    /**
     * @param array<int,string> $patientIds
     * @return array{ok:bool,latest_booking_context:?array<string,mixed>,error:string}
     */
    private function findLatestBookingContextWithStatus(
        array $patientIds,
        $client,
        string $appointmentTypeId
    ): array {
        $bookingRowsResult = $this->loadBookingRowsForPatientsWithStatus(
            $patientIds,
            $client,
            trim($appointmentTypeId),
            1
        );
        if (!$bookingRowsResult['ok']) {
            return [
                'ok' => false,
                'latest_booking_context' => null,
                'error' => $bookingRowsResult['error'],
            ];
        }

        $bookingRows = $bookingRowsResult['rows'];
        $bookingRow = is_array($bookingRows[0] ?? null) ? $bookingRows[0] : null;
        if ($bookingRow === null) {
            return [
                'ok' => true,
                'latest_booking_context' => null,
                'error' => '',
            ];
        }

        $patientId = $this->extractLinkedResourceId($bookingRow['patient']['links']['self'] ?? null)
            ?? trim((string) ($bookingRow['patient_id'] ?? ''));
        if ($patientId === '' || !in_array($patientId, $patientIds, true)) {
            return [
                'ok' => true,
                'latest_booking_context' => null,
                'error' => '',
            ];
        }

        $historyItem = $this->buildHistoryItemFromBookingRow($bookingRow);

        return [
            'ok' => true,
            'latest_booking_context' => [
                'booking_id' => (string) ($historyItem['booking_id'] ?? ''),
                'patient_id' => $patientId,
                'starts_at' => (string) ($historyItem['starts_at'] ?? ''),
                'appointment_label' => (string) ($historyItem['appointment_label'] ?? ''),
                'practitioner_id' => (string) ($historyItem['practitioner_id'] ?? ''),
                'practitioner_name' => (string) ($historyItem['practitioner_name'] ?? ''),
            ],
            'error' => '',
        ];
    }

    /**
     * @param array<int,string> $patientIds
     * @return array{ok:bool,latest_booking_context:?array<string,mixed>,has_matching_booking:bool,error:string}
     */
    private function findLatestBookingContextWithFormStatus(
        array $patientIds,
        $client,
        string $appointmentTypeId
    ): array {
        $bookingRowsResult = $this->loadBookingRowsForPatientsWithStatus(
            $patientIds,
            $client,
            trim($appointmentTypeId),
            self::DEFAULT_HISTORY_LIMIT
        );
        if (!$bookingRowsResult['ok']) {
            return [
                'ok' => false,
                'latest_booking_context' => null,
                'has_matching_booking' => false,
                'error' => $bookingRowsResult['error'],
            ];
        }

        $hasMatchingBooking = false;
        foreach ($bookingRowsResult['rows'] as $bookingRow) {
            if (!$this->isEligibleBookingRow($bookingRow, $appointmentTypeId)) {
                continue;
            }

            $hasMatchingBooking = true;

            $attendeeResult = $this->findEligibleAttendeeRowForBookingWithStatus($bookingRow, $patientIds, $client);
            if (!$attendeeResult['ok']) {
                return [
                    'ok' => false,
                    'latest_booking_context' => null,
                    'has_matching_booking' => true,
                    'error' => $attendeeResult['error'],
                ];
            }

            $attendeeRow = $attendeeResult['attendee_row'];
            if ($attendeeRow === null) {
                continue;
            }

            $patientId = $this->extractLinkedResourceId($attendeeRow['patient']['links']['self'] ?? null)
                ?? $this->extractLinkedResourceId($bookingRow['patient']['links']['self'] ?? null)
                ?? trim((string) ($attendeeRow['patient_id'] ?? $bookingRow['patient_id'] ?? ''));
            if ($patientId === '' || !in_array($patientId, $patientIds, true)) {
                continue;
            }

            $formResult = $this->fetchLatestPatientFormForAttendeeRowWithStatus($attendeeRow, $client, false);
            if (!$formResult['ok']) {
                return [
                    'ok' => false,
                    'latest_booking_context' => null,
                    'has_matching_booking' => true,
                    'error' => $formResult['error'],
                ];
            }

            $latestForm = $formResult['form'];
            if ($latestForm === null) {
                continue;
            }

            $historyItem = $this->buildHistoryItemFromBookingRow($bookingRow);

            return [
                'ok' => true,
                'latest_booking_context' => [
                    'booking_id' => (string) ($historyItem['booking_id'] ?? ''),
                    'patient_id' => $patientId,
                    'starts_at' => (string) ($historyItem['starts_at'] ?? ''),
                    'appointment_label' => (string) ($historyItem['appointment_label'] ?? ''),
                    'practitioner_id' => (string) ($historyItem['practitioner_id'] ?? ''),
                    'practitioner_name' => (string) ($historyItem['practitioner_name'] ?? ''),
                    'patient_form_id' => (string) ($latestForm['id'] ?? ''),
                    'patient_form_name' => (string) ($latestForm['name'] ?? ''),
                ],
                'has_matching_booking' => true,
                'error' => '',
            ];
        }

        return [
            'ok' => true,
            'latest_booking_context' => null,
            'has_matching_booking' => $hasMatchingBooking,
            'error' => '',
        ];
    }

    /**
     * @param array<int,Patient> $patients
     * @return array<int,Patient>
     */
    private function dedupePatients(array $patients): array
    {
        $unique = [];
        foreach ($patients as $patient) {
            $id = (string) $patient->getId();
            if ($id === '' || isset($unique[$id])) {
                continue;
            }
            $unique[$id] = $patient;
        }

        return array_values($unique);
    }

    /**
     * @return array<int,string>
     */
    private function findPatientIdsByEmail(string $email, $client): array
    {
        $result = $this->findPatientIdsByEmailWithStatus($email, $client);
        return $result['ok'] ? $result['patient_ids'] : [];
    }

    /**
     * @return array{ok:bool,patient_ids:array<int,string>,patients:array<int,Patient>,error:string}
     */
    private function findPatientIdsByEmailWithStatus(string $email, $client, bool $requireExactEmail = false): array
    {
        $query = sprintf(
            '?order=desc&sort=updated_at&per_page=%d&q[]=%s',
            $requireExactEmail ? self::MAX_SHARED_EMAIL_MATCHES : self::MAX_PATIENT_MATCHES,
            rawurlencode('email:=' . $email)
        );

        try {
            $patients = Patient::queryManyByQueryString($query, $client, true);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'patient_ids' => [],
                'patients' => [],
                'error' => $e->getMessage(),
            ];
        }

        if ($requireExactEmail) {
            $patients = array_filter($patients, fn (Patient $patient): bool => !$patient->isArchived()
                && $this->tokens->normalizeEmail((string) $patient->getEmail()) === $email);
        }

        $patients = $this->dedupePatients($patients);

        return [
            'ok' => true,
            'patient_ids' => array_values(array_filter(array_map(
                static function (Patient $patient): string {
                    return trim((string) $patient->getId());
                },
                $patients
            ))),
            'patients' => $patients,
            'error' => '',
        ];
    }

    /**
     * @param array<int,string> $patientIds
     * @return array<int,array<string,mixed>>
     */
    private function loadBookingRowsForPatients(
        array $patientIds,
        $client,
        string $appointmentTypeId,
        int $perPatientLimit
    ): array {
        $result = $this->loadBookingRowsForPatientsWithStatus($patientIds, $client, $appointmentTypeId, $perPatientLimit);
        return $result['ok'] ? $result['rows'] : [];
    }

    /**
     * @param array<int,string> $patientIds
     * @return array{ok:bool,rows:array<int,array<string,mixed>>,error:string}
     */
    private function loadBookingRowsForPatientsWithStatus(
        array $patientIds,
        $client,
        string $appointmentTypeId,
        int $perPatientLimit
    ): array {
        $appointmentTypeId = trim($appointmentTypeId);
        if ($appointmentTypeId === '') {
            return [
                'ok' => true,
                'rows' => [],
                'error' => '',
            ];
        }

        $rowsById = [];
        foreach ($patientIds as $patientId) {
            $queryResult = $this->queryBookingsForPatientIdWithStatus($patientId, $client, $appointmentTypeId, $perPatientLimit);
            if (!$queryResult['ok']) {
                return [
                    'ok' => false,
                    'rows' => [],
                    'error' => $queryResult['error'],
                ];
            }

            foreach ($queryResult['rows'] as $row) {
                if (!$this->isEligibleBookingRow($row, $appointmentTypeId)) {
                    continue;
                }

                $bookingId = trim((string) ($row['id'] ?? ''));
                if ($bookingId === '') {
                    continue;
                }

                $rowsById[$bookingId] = $row;
            }
        }

        $rows = array_values($rowsById);
        usort($rows, static function (array $a, array $b): int {
            $aTs = strtotime((string) ($a['starts_at'] ?? '')) ?: 0;
            $bTs = strtotime((string) ($b['starts_at'] ?? '')) ?: 0;
            return $bTs <=> $aTs;
        });

        return [
            'ok' => true,
            'rows' => $rows,
            'error' => '',
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function queryBookingsForPatientId(
        string $patientId,
        $client,
        string $appointmentTypeId,
        int $limit
    ): array {
        $result = $this->queryBookingsForPatientIdWithStatus($patientId, $client, $appointmentTypeId, $limit);
        return $result['ok'] ? $result['rows'] : [];
    }

    /**
     * @return array{ok:bool,rows:array<int,array<string,mixed>>,error:string}
     */
    private function queryBookingsForPatientIdWithStatus(
        string $patientId,
        $client,
        string $appointmentTypeId,
        int $limit
    ): array {
        $appointmentTypeId = trim($appointmentTypeId);
        if ($patientId === '' || $appointmentTypeId === '') {
            return [
                'ok' => true,
                'rows' => [],
                'error' => '',
            ];
        }

        $parts = [
            'order=desc',
            'sort=starts_at',
            'per_page=' . max(1, min(50, $limit)),
            'q[]=' . rawurlencode('patient_ids:~' . $patientId),
            'q[]=' . rawurlencode('appointment_type_id:=' . $appointmentTypeId),
        ];

        $response = $client->get('bookings?' . implode('&', $parts));
        if (!$response->isSuccessful()) {
            return [
                'ok' => false,
                'rows' => [],
                'error' => (string) ($response->error ?? 'Failed to load Cliniko bookings.'),
            ];
        }

        $rows = $response->data['bookings'] ?? [];
        return [
            'ok' => true,
            'rows' => is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [],
            'error' => '',
        ];
    }

    /**
     * @return array{ok:bool,patient_ids:array<int,string>,latest_booking_context:?array<string,mixed>,patient_prefill:array<string,string>,has_matching_booking:bool,error:string}
     */
    private function resolveRequestLookup(string $email, $client, string $appointmentTypeId): array
    {
        $normalizedEmail = $this->tokens->normalizeEmail($email);
        $normalizedAppointmentTypeId = trim($appointmentTypeId);
        $cacheTtl = $this->tokens->challengeTtl();

        $cached = $this->requestLookupCache->load($normalizedEmail, $normalizedAppointmentTypeId, $cacheTtl);
        if ($cached !== null) {
            return [
                'ok' => true,
                'patient_ids' => $cached['patient_ids'],
                'latest_booking_context' => $cached['latest_booking_context'],
                'patient_prefill' => $cached['patient_prefill'],
                'has_matching_booking' => true,
                'error' => '',
            ];
        }

        $patientLookup = $this->findLatestPatientByEmailForRequestWithStatus($normalizedEmail, $client);
        if (!$patientLookup['ok']) {
            return [
                'ok' => false,
                'patient_ids' => [],
                'latest_booking_context' => null,
                'patient_prefill' => [],
                'has_matching_booking' => false,
                'error' => $patientLookup['error'],
            ];
        }

        $patient = $patientLookup['patient'];
        if ($patient === null) {
            return [
                'ok' => true,
                'patient_ids' => [],
                'latest_booking_context' => null,
                'patient_prefill' => [],
                'has_matching_booking' => false,
                'error' => '',
            ];
        }

        $patientId = trim((string) $patient->getId());
        if ($patientId === '') {
            return [
                'ok' => true,
                'patient_ids' => [],
                'latest_booking_context' => null,
                'patient_prefill' => [],
                'has_matching_booking' => false,
                'error' => '',
            ];
        }

        $patientIds = [$patientId];
        $bookingLookup = $this->findLatestBookingForPatientAndAppointmentTypeWithStatus($patientId, $normalizedAppointmentTypeId, $client);
        if (!$bookingLookup['ok']) {
            return [
                'ok' => false,
                'patient_ids' => $patientIds,
                'latest_booking_context' => null,
                'patient_prefill' => [],
                'has_matching_booking' => false,
                'error' => $bookingLookup['error'],
            ];
        }

        $booking = $bookingLookup['booking'];
        if ($booking === null) {
            return [
                'ok' => true,
                'patient_ids' => $patientIds,
                'latest_booking_context' => null,
                'patient_prefill' => [],
                'has_matching_booking' => false,
                'error' => '',
            ];
        }

        $latestBookingContext = $this->buildLatestBookingContextFromBookingModel($booking, $patientId);
        $patientPrefill = $this->buildPatientPrefillFromPatientModel(
            $patient,
            (string) ($latestBookingContext['practitioner_id'] ?? '')
        );
        $this->requestLookupCache->store(
            $normalizedEmail,
            $normalizedAppointmentTypeId,
            $patientIds,
            $latestBookingContext,
            $patientPrefill,
            $cacheTtl
        );

        return [
            'ok' => true,
            'patient_ids' => $patientIds,
            'latest_booking_context' => $latestBookingContext,
            'patient_prefill' => $patientPrefill,
            'has_matching_booking' => true,
            'error' => '',
        ];
    }

    /**
     * @return array{ok:bool,patient:?Patient,error:string}
     */
    private function findLatestPatientByEmailForRequestWithStatus(string $email, $client): array
    {
        $query = sprintf(
            '?order=desc&sort=updated_at&per_page=1&q[]=%s',
            rawurlencode('email:=' . $email)
        );

        try {
            $patient = Patient::query($query, $client, true);
        } catch (ApiException $e) {
            return [
                'ok' => false,
                'patient' => null,
                'error' => $e->getMessage(),
            ];
        }

        return [
            'ok' => true,
            'patient' => $patient,
            'error' => '',
        ];
    }

    /**
     * @return array{ok:bool,booking:?Booking,error:string}
     */
    private function findLatestBookingForPatientAndAppointmentTypeWithStatus(
        string $patientId,
        string $appointmentTypeId,
        $client
    ): array {
        if ($patientId === '' || $appointmentTypeId === '') {
            return [
                'ok' => true,
                'booking' => null,
                'error' => '',
            ];
        }

        $query = '?' . implode('&', [
            'order=desc',
            'sort=starts_at',
            'per_page=1',
            'q[]=' . rawurlencode('patient_ids:~' . $patientId),
            'q[]=' . rawurlencode('appointment_type_id:=' . $appointmentTypeId),
        ]);

        try {
            $bookings = Booking::queryManyByQueryString($query, $client, true);
        } catch (ApiException $e) {
            return [
                'ok' => false,
                'booking' => null,
                'error' => $e->getMessage(),
            ];
        }

        $booking = $bookings[0] ?? null;
        if (!$booking instanceof Booking || !$this->isEligibleBookingModel($booking, $appointmentTypeId)) {
            return [
                'ok' => true,
                'booking' => null,
                'error' => '',
            ];
        }

        return [
            'ok' => true,
            'booking' => $booking,
            'error' => '',
        ];
    }

    /**
     * @return array{ok:bool,attendee:?Attendee,error:string}
     */
    private function findLatestAttendeeForBookingAndPatientWithStatus(Booking $booking, string $patientId, $client): array
    {
        $bookingId = trim((string) $booking->getId());
        if ($bookingId === '' || $patientId === '') {
            return [
                'ok' => true,
                'attendee' => null,
                'error' => '',
            ];
        }

        $query = '?' . implode('&', [
            'order=desc',
            'sort=created_at',
            'per_page=1',
            'q[]=' . rawurlencode('booking_id:=' . $bookingId),
            'q[]=' . rawurlencode('patient_id:=' . $patientId),
        ]);

        try {
            $attendees = Attendee::queryManyByQueryString($query, $client, true);
        } catch (ApiException $e) {
            return [
                'ok' => false,
                'attendee' => null,
                'error' => $e->getMessage(),
            ];
        }

        $attendee = $attendees[0] ?? null;
        if (!$attendee instanceof Attendee || !$this->isEligibleAttendeeModel($attendee)) {
            return [
                'ok' => true,
                'attendee' => null,
                'error' => '',
            ];
        }

        return [
            'ok' => true,
            'attendee' => $attendee,
            'error' => '',
        ];
    }

    /**
     * @return array{ok:bool,form:?PatientForm,error:string}
     */
    private function findLatestPatientFormForAttendeeWithStatus(Attendee $attendee, $client): array
    {
        $link = $attendee->getPatientFormsLink();
        $url = trim((string) ($link->url ?? ''));
        if ($url === '') {
            return [
                'ok' => true,
                'form' => null,
                'error' => '',
            ];
        }

        try {
            $forms = PatientForm::queryManyByUrl($url, $client, true);
        } catch (ApiException $e) {
            return [
                'ok' => false,
                'form' => null,
                'error' => $e->getMessage(),
            ];
        }

        $forms = array_values(array_filter($forms, function (PatientForm $form): bool {
            return trim((string) ($form->getArchivedAt() ?? '')) === '';
        }));

        if (empty($forms)) {
            return [
                'ok' => true,
                'form' => null,
                'error' => '',
            ];
        }

        usort($forms, static function (PatientForm $a, PatientForm $b): int {
            $aTs = strtotime((string) ($a->getCompletedAt() ?: $a->getUpdatedAt() ?: $a->getCreatedAt() ?: '')) ?: 0;
            $bTs = strtotime((string) ($b->getCompletedAt() ?: $b->getUpdatedAt() ?: $b->getCreatedAt() ?: '')) ?: 0;
            return $bTs <=> $aTs;
        });

        return [
            'ok' => true,
            'form' => $forms[0],
            'error' => '',
        ];
    }

    private function isEligibleBookingModel(Booking $booking, string $appointmentTypeId): bool
    {
        $dto = $booking->getDTO();
        $deletedAt = is_object($dto) && property_exists($dto, 'deletedAt') ? (string) ($dto->deletedAt ?? '') : '';

        return !$booking->isArchived()
            && $deletedAt === ''
            && !$booking->wasCancelled()
            && !$booking->didNotArrive()
            && $booking->getAppointmentTypeId() === $appointmentTypeId;
    }

    private function isEligibleAttendeeModel(Attendee $attendee): bool
    {
        return !$attendee->isArchived()
            && trim((string) ($attendee->getDeletedAt() ?? '')) === ''
            && trim((string) ($attendee->getCancelledAt() ?? '')) === '';
    }

    /**
     * @return array<string,mixed>
     */
    private function buildLatestBookingContextFromBookingModel(
        Booking $booking,
        string $patientId,
        ?PatientForm $latestForm = null
    ): array {
        return [
            'booking_id' => trim((string) $booking->getId()),
            'patient_id' => trim($patientId),
            'starts_at' => trim((string) ($booking->getStartsAt() ?? '')),
            'appointment_label' => trim((string) ($booking->getAppointmentTypeName() ?? '')),
            'practitioner_id' => trim((string) ($booking->getPractitionerId() ?? '')),
            'practitioner_name' => trim((string) ($booking->getPractitionerName() ?? '')),
            'patient_form_id' => $latestForm ? trim((string) ($latestForm->getId() ?? '')) : '',
            'patient_form_name' => $latestForm ? trim((string) ($latestForm->getName() ?? '')) : '',
        ];
    }

    /**
     * @param array<string,mixed> $bookingRow
     */
    private function isEligibleBookingRow(array $bookingRow, string $appointmentTypeId = ''): bool
    {
        if (!empty($bookingRow['archived_at'] ?? null) || !empty($bookingRow['deleted_at'] ?? null)) {
            return false;
        }

        if (!empty($bookingRow['cancelled_at'] ?? null) || !empty($bookingRow['did_not_arrive'] ?? false)) {
            return false;
        }

        if ($appointmentTypeId !== '') {
            $rowAppointmentTypeId = $this->extractLinkedResourceId($bookingRow['appointment_type']['links']['self'] ?? null)
                ?? trim((string) ($bookingRow['appointment_type_id'] ?? ''));
            if ($rowAppointmentTypeId === '' || !hash_equals($appointmentTypeId, $rowAppointmentTypeId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function fetchBookingRowById(string $bookingId, $client): ?array
    {
        if ($bookingId === '') {
            return null;
        }

        $response = $client->get('bookings/' . rawurlencode($bookingId));
        if (!$response->isSuccessful()) {
            return null;
        }

        return is_array($response->data) ? $response->data : null;
    }

    /**
     * @param array<string,mixed> $bookingRow
     * @param array<int,string> $patientIds
     * @return array<string,mixed>|null
     */
    private function findEligibleAttendeeRowForBooking(array $bookingRow, array $patientIds, $client): ?array
    {
        $result = $this->findEligibleAttendeeRowForBookingWithStatus($bookingRow, $patientIds, $client);
        return $result['ok'] ? $result['attendee_row'] : null;
    }

    /**
     * @param array<string,mixed> $bookingRow
     * @param array<int,string> $patientIds
     * @return array{ok:bool,attendee_row:?array<string,mixed>,error:string}
     */
    private function findEligibleAttendeeRowForBookingWithStatus(array $bookingRow, array $patientIds, $client): array
    {
        $bookingId = trim((string) ($bookingRow['id'] ?? ''));
        if ($bookingId === '') {
            return [
                'ok' => true,
                'attendee_row' => null,
                'error' => '',
            ];
        }

        foreach ($this->buildBookingAttendeeCandidatePatientIds($bookingRow, $patientIds) as $patientId) {
            $result = $this->findEligibleAttendeeRowForBookingAndPatientWithStatus($bookingId, $patientId, $client);
            if (!$result['ok']) {
                return $result;
            }

            if ($result['attendee_row'] !== null) {
                return $result;
            }
        }

        return [
            'ok' => true,
            'attendee_row' => null,
            'error' => '',
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function findEligibleAttendeeRowForBookingAndPatient(
        string $bookingId,
        string $patientId,
        $client
    ): ?array {
        $result = $this->findEligibleAttendeeRowForBookingAndPatientWithStatus($bookingId, $patientId, $client);
        return $result['ok'] ? $result['attendee_row'] : null;
    }

    /**
     * @return array{ok:bool,attendee_row:?array<string,mixed>,error:string}
     */
    private function findEligibleAttendeeRowForBookingAndPatientWithStatus(
        string $bookingId,
        string $patientId,
        $client
    ): array {
        if ($bookingId === '' || $patientId === '') {
            return [
                'ok' => true,
                'attendee_row' => null,
                'error' => '',
            ];
        }

        $parts = [
            'order=desc',
            'sort=created_at',
            'per_page=10',
            'q[]=' . rawurlencode('booking_id:=' . $bookingId),
            'q[]=' . rawurlencode('patient_id:=' . $patientId),
        ];

        $response = $client->get('attendees?' . implode('&', $parts));
        if (!$response->isSuccessful()) {
            return [
                'ok' => false,
                'attendee_row' => null,
                'error' => (string) ($response->error ?? 'Failed to load Cliniko attendees.'),
            ];
        }

        $rows = $response->data['attendees'] ?? [];
        if (!is_array($rows)) {
            return [
                'ok' => true,
                'attendee_row' => null,
                'error' => '',
            ];
        }

        foreach ($rows as $row) {
            if (!is_array($row) || !$this->isEligibleAttendeeRow($row)) {
                continue;
            }

            $rowPatientId = $this->extractLinkedResourceId($row['patient']['links']['self'] ?? null)
                ?? trim((string) ($row['patient_id'] ?? ''));
            $rowBookingId = $this->extractLinkedResourceId($row['booking']['links']['self'] ?? null)
                ?? trim((string) ($row['booking_id'] ?? ''));

            if (!hash_equals($patientId, $rowPatientId) || !hash_equals($bookingId, $rowBookingId)) {
                continue;
            }

            return [
                'ok' => true,
                'attendee_row' => $row,
                'error' => '',
            ];
        }

        return [
            'ok' => true,
            'attendee_row' => null,
            'error' => '',
        ];
    }

    /**
     * @param array<string,mixed> $bookingRow
     * @param array<int,string> $patientIds
     * @return array<int,string>
     */
    private function buildBookingAttendeeCandidatePatientIds(array $bookingRow, array $patientIds): array
    {
        $ordered = [];
        $primaryPatientId = $this->extractLinkedResourceId($bookingRow['patient']['links']['self'] ?? null)
            ?? trim((string) ($bookingRow['patient_id'] ?? ''));

        if ($primaryPatientId !== '' && in_array($primaryPatientId, $patientIds, true)) {
            $ordered[$primaryPatientId] = $primaryPatientId;
        }

        foreach ($patientIds as $patientId) {
            $normalizedPatientId = trim((string) $patientId);
            if ($normalizedPatientId === '' || isset($ordered[$normalizedPatientId])) {
                continue;
            }

            $ordered[$normalizedPatientId] = $normalizedPatientId;
        }

        return array_values($ordered);
    }

    /**
     * @param array<string,mixed> $row
     */
    private function isEligibleAttendeeRow(array $row): bool
    {
        if (trim((string) ($row['id'] ?? '')) === '') {
            return false;
        }

        return empty($row['archived_at'] ?? null)
            && empty($row['deleted_at'] ?? null)
            && empty($row['cancelled_at'] ?? null);
    }

    /**
     * @param array<string,mixed> $bookingRow
     * @return array<string,mixed>
     */
    private function buildHistoryItemFromBookingRow(
        array $bookingRow,
        string $appointmentLabel = ''
    ): array {
        $practitionerId = $this->extractLinkedResourceId($bookingRow['practitioner']['links']['self'] ?? null)
            ?? trim((string) ($bookingRow['practitioner_id'] ?? ''));
        $appointmentTypeId = $this->extractLinkedResourceId($bookingRow['appointment_type']['links']['self'] ?? null)
            ?? trim((string) ($bookingRow['appointment_type_id'] ?? ''));
        $resolvedAppointmentLabel = trim((string) ($bookingRow['appointment_type_name'] ?? ''));
        $practitionerName = trim((string) ($bookingRow['practitioner_name'] ?? ''));

        return [
            'booking_id' => trim((string) ($bookingRow['id'] ?? '')),
            'appointment_id' => trim((string) ($bookingRow['id'] ?? '')),
            'starts_at' => (string) ($bookingRow['starts_at'] ?? ''),
            'ends_at' => (string) ($bookingRow['ends_at'] ?? ''),
            'status' => 'completed',
            'appointment_label' => $resolvedAppointmentLabel !== ''
                ? $resolvedAppointmentLabel
                : ($appointmentLabel !== '' ? $appointmentLabel : 'Previous appointment'),
            'appointment_type_id' => $appointmentTypeId,
            'practitioner_id' => $practitionerId,
            'practitioner_name' => $practitionerName,
            'has_form' => null,
            'forms_count' => null,
            'patient_form_id' => '',
            'patient_form_name' => '',
        ];
    }

    /**
     * @param array<string,mixed> $latestContext
     * @return array<string,mixed>
     */
    private function buildHistoryItemFromStoredLatestContext(
        string $bookingId,
        string $appointmentTypeId,
        array $latestContext
    ): array {
        $startsAt = trim((string) ($latestContext['starts_at'] ?? ''));
        $appointmentLabel = trim((string) ($latestContext['appointment_label'] ?? ''));
        $practitionerId = trim((string) ($latestContext['practitioner_id'] ?? ''));
        $practitionerName = trim((string) ($latestContext['practitioner_name'] ?? ''));

        return [
            'booking_id' => $bookingId,
            'appointment_id' => $bookingId,
            'starts_at' => $startsAt,
            'ends_at' => '',
            'status' => 'completed',
            'appointment_label' => $appointmentLabel !== '' ? $appointmentLabel : 'Previous appointment',
            'appointment_type_id' => $appointmentTypeId,
            'practitioner_id' => $practitionerId,
            'practitioner_name' => $practitionerName,
            'has_form' => null,
            'forms_count' => null,
            'patient_form_id' => '',
            'patient_form_name' => '',
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function fetchLatestPatientFormForAttendeeRow(array $attendeeRow, $client, bool $includeContent, bool $completedOnly = false): ?array
    {
        $result = $this->fetchLatestPatientFormForAttendeeRowWithStatus($attendeeRow, $client, $includeContent, $completedOnly);
        return $result['ok'] ? $result['form'] : null;
    }

    /**
     * @return array{ok:bool,form:?array<string,mixed>,error:string}
     */
    private function fetchLatestPatientFormForAttendeeRowWithStatus(array $attendeeRow, $client, bool $includeContent, bool $completedOnly = false): array
    {
        $link = $this->extractLinkedResourceUrl($attendeeRow['patient_forms']['links']['self'] ?? null);
        if ($link === '') {
            return [
                'ok' => true,
                'form' => null,
                'error' => '',
            ];
        }

        $response = $client->get($this->withCollectionQuery($link, [
            'order' => 'desc',
            'sort' => 'updated_at',
            'per_page' => $completedOnly ? '100' : '1',
        ]));
        if (!$response->isSuccessful()) {
            return [
                'ok' => false,
                'form' => null,
                'error' => (string) ($response->error ?? 'Failed to load Cliniko patient forms.'),
            ];
        }

        $rows = is_array($response->data['patient_forms'] ?? null) ? $response->data['patient_forms'] : [];
        if ($completedOnly) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => !empty($row['completed_at']) && empty($row['archived_at'])));
        }
        if (empty($rows)) {
            return [
                'ok' => true,
                'form' => null,
                'error' => '',
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $aTs = strtotime((string) ($a['created_at'] ?? $a['updated_at'] ?? '')) ?: 0;
            $bTs = strtotime((string) ($b['created_at'] ?? $b['updated_at'] ?? '')) ?: 0;
            return $bTs <=> $aTs;
        });

        $row = reset($rows);
        if (!is_array($row)) {
            return [
                'ok' => true,
                'form' => null,
                'error' => '',
            ];
        }

        $formId = trim((string) ($row['id'] ?? ''));
        if ($formId === '') {
            return [
                'ok' => true,
                'form' => null,
                'error' => '',
            ];
        }

        $entry = [
            'id' => $formId,
            'name' => (string) ($row['name'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
            'completed_at' => (string) ($row['completed_at'] ?? ''),
        ];

        if ($includeContent) {
            $collectionHasContent = is_array($row['content'] ?? null) && array_key_exists('sections', $row['content']);
            if ($collectionHasContent) {
                $entry['content_sections'] = $this->normalizeContentSections($row['content']['sections'] ?? []);
                $entry['patient_form_template_id'] =
                    $this->extractLinkedResourceId($row['patient_form_template']['links']['self'] ?? null)
                    ?? trim((string) ($row['patient_form_template_id'] ?? ''));
            } else {
                $detail = $client->get('patient_forms/' . rawurlencode($formId));
                if ($detail->isSuccessful()) {
                    $data = is_array($detail->data) ? $detail->data : [];
                    $entry['content_sections'] = $this->normalizeContentSections($data['content']['sections'] ?? []);
                    $entry['patient_form_template_id'] =
                        $this->extractLinkedResourceId($data['patient_form_template']['links']['self'] ?? null)
                        ?? trim((string) ($data['patient_form_template_id'] ?? ''));
                } else {
                    $entry['content_sections'] = [];
                    $entry['patient_form_template_id'] = '';
                }
            }
        }

        return [
            'ok' => true,
            'form' => $entry,
            'error' => '',
        ];
    }

    /**
     * @param array<string,string> $params
     */
    private function withCollectionQuery(string $url, array $params): string
    {
        $value = trim($url);
        if ($value === '' || empty($params)) {
            return $value;
        }

        $parts = function_exists('wp_parse_url') ? wp_parse_url($value) : parse_url($value);
        if (!is_array($parts)) {
            return $value;
        }

        $query = [];
        if (isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $query);
        }

        foreach ($params as $key => $paramValue) {
            $normalizedKey = trim((string) $key);
            if ($normalizedKey === '') {
                continue;
            }

            $query[$normalizedKey] = (string) $paramValue;
        }

        $scheme = isset($parts['scheme']) && is_string($parts['scheme']) ? $parts['scheme'] . '://' : '';
        $host = isset($parts['host']) && is_string($parts['host']) ? $parts['host'] : '';
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $user = isset($parts['user']) && is_string($parts['user']) ? $parts['user'] : '';
        $pass = isset($parts['pass']) && is_string($parts['pass']) ? ':' . $parts['pass'] : '';
        $auth = $user !== '' ? $user . $pass . '@' : '';
        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '';
        $fragment = isset($parts['fragment']) && is_string($parts['fragment']) && $parts['fragment'] !== ''
            ? '#' . $parts['fragment']
            : '';

        return $scheme
            . $auth
            . $host
            . $port
            . $path
            . '?' . http_build_query($query)
            . $fragment;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function fetchPatientData(string $patientId, $client): ?array
    {
        if ($patientId === '') {
            return null;
        }

        $response = $client->get('patients/' . rawurlencode($patientId));
        if (!$response->isSuccessful()) {
            return null;
        }

        return is_array($response->data) ? $response->data : null;
    }

    /**
     * @param array<string,mixed> $patientData
     * @param array<string,mixed> $historyItem
     * @return array<string,mixed>
     */
    private function buildPatientPrefill(array $patientData, array $historyItem): array
    {
        $phoneNumbers = is_array($patientData['patient_phone_numbers'] ?? null)
            ? $patientData['patient_phone_numbers']
            : [];
        $firstPhone = is_array($phoneNumbers[0] ?? null) ? $phoneNumbers[0] : [];

        return [
            'first_name' => (string) ($patientData['first_name'] ?? ''),
            'last_name' => (string) ($patientData['last_name'] ?? ''),
            'email' => (string) ($patientData['email'] ?? ''),
            'phone' => (string) ($firstPhone['number'] ?? ''),
            'medicare' => (string) ($patientData['medicare'] ?? ''),
            'medicare_reference_number' => (string) ($patientData['medicare_reference_number'] ?? ''),
            'address_1' => (string) ($patientData['address_1'] ?? ''),
            'address_2' => (string) ($patientData['address_2'] ?? ''),
            'city' => (string) ($patientData['city'] ?? ''),
            'state' => (string) ($patientData['state'] ?? ''),
            'post_code' => (string) ($patientData['post_code'] ?? ''),
            'country' => (string) ($patientData['country'] ?? ''),
            'date_of_birth' => (string) ($patientData['date_of_birth'] ?? ''),
            'practitioner_id' => (string) ($historyItem['practitioner_id'] ?? ''),
            'appointment_start' => '',
            'appointment_date' => '',
        ];
    }

    /**
     * @return array<string,string>
     */
    private function buildPatientPrefillFromPatientModel(Patient $patient, string $practitionerId): array
    {
        return [
            'first_name' => trim($patient->getFirstName()),
            'last_name' => trim($patient->getLastName()),
            'email' => trim((string) $patient->getEmail()),
            'phone' => trim((string) $patient->getPhone()),
            'medicare' => trim((string) $patient->getMedicare()),
            'medicare_reference_number' => trim((string) $patient->getMedicareReferenceNumber()),
            'address_1' => trim((string) $patient->getAddress1()),
            'address_2' => trim((string) $patient->getAddress2()),
            'city' => trim((string) $patient->getCity()),
            'state' => trim((string) $patient->getState()),
            'post_code' => trim((string) $patient->getPostCode()),
            'country' => trim((string) $patient->getCountry()),
            'date_of_birth' => trim((string) $patient->getDateOfBirth()),
            'practitioner_id' => trim($practitionerId),
            'appointment_start' => '',
            'appointment_date' => '',
        ];
    }

    /**
     * @param array<string,mixed>|null $cachedLookup
     * @param array<string,mixed> $historyItem
     * @param array<int,string> $patientIds
     * @return array<string,string>|null
     */
    private function resolveCachedLatestPatientPrefill(
        ?array $cachedLookup,
        array $historyItem,
        string $patientId,
        array $patientIds = []
    ): ?array {
        if ($cachedLookup === null) {
            return null;
        }

        $cachedPatientIds = $this->tokens->normalizePatientIds(
            is_array($cachedLookup['patient_ids'] ?? null) ? $cachedLookup['patient_ids'] : []
        );
        $cachedContext = is_array($cachedLookup['latest_booking_context'] ?? null)
            ? $cachedLookup['latest_booking_context']
            : [];
        $cachedPrefill = is_array($cachedLookup['patient_prefill'] ?? null)
            ? $cachedLookup['patient_prefill']
            : [];

        if (empty($cachedPrefill) || $patientId === '') {
            return null;
        }

        if (!empty($patientIds) && !in_array($patientId, $patientIds, true)) {
            return null;
        }

        if (!empty($cachedPatientIds) && !in_array($patientId, $cachedPatientIds, true)) {
            return null;
        }

        $bookingId = trim((string) ($historyItem['booking_id'] ?? ''));
        if (
            $bookingId === ''
            || !hash_equals($bookingId, trim((string) ($cachedContext['booking_id'] ?? '')))
            || !hash_equals($patientId, trim((string) ($cachedContext['patient_id'] ?? '')))
        ) {
            return null;
        }

        $cachedPrefill['practitioner_id'] = trim((string) ($historyItem['practitioner_id'] ?? ''));
        $cachedPrefill['appointment_start'] = '';
        $cachedPrefill['appointment_date'] = '';

        return array_map(
            static fn($value): string => trim((string) $value),
            $cachedPrefill
        );
    }

    /**
     * @param mixed $rawSections
     * @return array<int,array<string,mixed>>
     */
    private function normalizeContentSections($rawSections): array
    {
        if (!is_array($rawSections)) {
            return [];
        }

        $sections = [];
        foreach ($rawSections as $section) {
            $questionsIn = is_array($section['questions'] ?? null) ? $section['questions'] : [];
            $questions = [];

            foreach ($questionsIn as $question) {
                $type = (string) ($question['type'] ?? 'text');
                if ($type === 'signature') {
                    continue;
                }

                $entry = [
                    'name' => (string) ($question['name'] ?? ''),
                    'type' => $type,
                    'required' => !empty($question['required']),
                ];

                if ($type === 'checkboxes' || $type === 'radiobuttons') {
                    $answers = is_array($question['answers'] ?? null) ? $question['answers'] : [];
                    $entry['answers'] = array_values(array_filter(array_map(
                        static function ($answer): ?array {
                            if (!is_array($answer)) {
                                return null;
                            }

                            $value = trim((string) ($answer['value'] ?? ''));
                            if ($value === '') {
                                return null;
                            }

                            return array_merge(
                                ['value' => $value],
                                array_key_exists('selected', $answer) ? ['selected' => (bool) $answer['selected']] : []
                            );
                        },
                        $answers
                    )));

                    if (array_key_exists('answer', $question)) {
                        $entry['answer'] = is_array($question['answer'])
                            ? array_values(array_map('strval', $question['answer']))
                            : (string) ($question['answer'] ?? '');
                    }

                    if (isset($question['other']) && is_array($question['other'])) {
                        $entry['other'] = [
                            'enabled' => !empty($question['other']['enabled']),
                            'selected' => !empty($question['other']['selected']),
                            'value' => (string) ($question['other']['value'] ?? ''),
                        ];
                    }
                } else {
                    $entry['answer'] = is_scalar($question['answer'] ?? null)
                        ? (string) $question['answer']
                        : '';
                }

                $questions[] = $entry;
            }

            $sections[] = [
                'name' => (string) ($section['name'] ?? ''),
                'description' => (string) ($section['description'] ?? ''),
                'questions' => $questions,
            ];
        }

        return $sections;
    }

    /**
     * @param mixed $url
     */
    private function extractLinkedResourceId($url): ?string
    {
        $value = trim((string) $url);
        if ($value === '') {
            return null;
        }

        $path = parse_url($value, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return null;
        }

        $segments = array_values(array_filter(explode('/', trim($path, '/'))));
        if (empty($segments)) {
            return null;
        }

        return (string) end($segments);
    }

    /**
     * @param mixed $url
     */
    private function extractLinkedResourceUrl($url): string
    {
        return trim((string) $url);
    }
}
