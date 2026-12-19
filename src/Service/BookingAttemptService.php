<?php

namespace App\Service;

use App\Admin\Modules\Settings\Credentials;
use App\Client\Cliniko\Client;
use App\Contracts\ApiClientInterface;
use App\Debug\Runtime;
use App\DTO\CreatePatientDTO;
use App\DTO\CreatePatientFormDTO;
use App\Infra\JobDispatcher;
use App\Model\AppointmentType;
use App\Model\AvailableTimes;
use App\Model\Booking;
use App\Model\IndividualAppointment;
use App\Model\Patient;
use App\Model\PatientCase;
use App\Model\PatientForm;
use App\Model\PatientFormTemplate;
use App\Support\Auth;
use App\Exception\ApiException;
use App\Validator\AppointmentRequestValidator;
use App\Validator\PatientFormValidator;
use App\Widgets\ClinikoForm\ReturnPolicySettingsRegistry;
use App\Widgets\ClinikoForm\GuestBookingCaseSettingsRegistry;
use App\Widgets\ClinikoForm\Webhooks\WebhookDispatchService;
use App\Widgets\ClinikoForm\Webhooks\WebhookSettingsRegistry;
use App\Workers\BookingReturnHistoryWorker;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

if (!defined('ABSPATH')) {
    exit;
}

class BookingAttemptService
{
    private const CLEANUP_DELAY_SECONDS = 1800;
    private const RETURN_HISTORY_RETRY_DELAYS = [60, 300, 900];
    private const ATTENDEE_RETRY_COUNT = 5;
    private const ATTENDEE_RETRY_DELAY_US = 400000;
    private const PATIENT_FORM_ATTACH_RETRY_COUNT = 6;
    private const PATIENT_FORM_ATTACH_RETRY_DELAY_US = 400000;

    private BookingAttemptStore $store;

    public function __construct(?BookingAttemptStore $store = null)
    {
        $this->store = $store ?: new BookingAttemptStore();
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function preflight(array $body, ?array $authenticatedPatientData = null, int $authenticatedUserId = 0): array
    {
        Client::allowBookingRateLimitWait();
        $gateway = strtolower(trim((string) ($body['gateway'] ?? ($body['payment']['gateway'] ?? ''))));
        $moduleId = trim((string) ($body['moduleId'] ?? ''));
        $templateId = trim((string) ($body['patient_form_template_id'] ?? ''));
        $hasReturnPolicy = array_key_exists('return_policy_id', $body);
        $caseAttachmentsContextId = trim((string) ($body['guest_case_attachments_id'] ?? ''));
        $guestCaseSettings = null;
        if ($caseAttachmentsContextId !== '') {
            $guestCaseSettings = GuestBookingCaseSettingsRegistry::findForBooking(
                $caseAttachmentsContextId,
                $moduleId,
                $templateId
            );
            if ($guestCaseSettings === null) {
                return $this->errorResponse(409, 'This booking form has changed. Refresh the page and try again.');
            }
        }
        if (ReturnPolicySettingsRegistry::reservesType($moduleId)) {
            return $this->errorResponse(403, 'This appointment type requires a return policy booking.');
        }

        $patientRaw = is_array($body['patient'] ?? null)
            ? $body['patient']
            : json_decode((string) ($body['patient'] ?? '[]'), true);
        $contentRaw = is_array($body['content'] ?? null)
            ? $body['content']
            : json_decode((string) ($body['content'] ?? '[]'), true);
        $submissionTemplateBody = is_array($body['submission_template'] ?? null)
            ? $body['submission_template']
            : [];
        $headlessFieldsRaw = $body['headless_patient_fields']
            ?? ($submissionTemplateBody['headless_patient_fields'] ?? []);

        $patient = PatientSubmissionSanitizer::sanitize(is_array($patientRaw) ? $patientRaw : []);
        $content = PatientFormPayloadSanitizer::sanitizeContent($contentRaw);
        $headlessPatientFields = PatientCustomFieldService::normalizeDefinitions(
            is_array($headlessFieldsRaw) ? $headlessFieldsRaw : []
        );

        $validationPayload = [
            'moduleId' => $moduleId,
            'patient_form_template_id' => $templateId,
            'patient' => $patient,
            'content' => $content,
        ];

        $errors = AppointmentRequestValidator::validate(
            $validationPayload,
            false,
            $authenticatedPatientData !== null
        );
        $errors = array_merge($errors, PatientFormValidator::validateContentSections($content));
        $errors = array_merge(
            $errors,
            PatientCustomFieldService::validate($patient, $headlessPatientFields)
        );

        $customFields = PatientCustomFieldService::buildCustomFields($patient, $headlessPatientFields);
        if ($customFields !== null) {
            $patient['custom_fields'] = $customFields;
        } else {
            unset($patient['custom_fields']);
        }

        if (empty(trim((string) ($patient['appointment_start'] ?? '')))) {
            $errors[] = [
                'field' => 'patient.appointment_start',
                'label' => 'Appointment Start',
                'code' => 'required',
                'detail' => 'Appointment time is required before payment.',
            ];
        }

        if (!empty($errors)) {
            return $this->errorResponse(
                422,
                'Invalid request parameters.',
                [
                    'code' => 'preflight_validation_failed',
                    'detail' => $this->summarizeErrors($errors),
                    'errors' => $errors,
                ]
            );
        }

        $client = cliniko_client(false, Credentials::getClinikoApiCacheTtl());
        $guestPatient = null;
        $returnPolicy = null;
        if ($hasReturnPolicy) {
            $body['patient'] = $patientRaw;
            $body['content'] = $content;
            $result = (new BookingReturnPolicy())->resolve($body, $authenticatedPatientData['id'] ?? null, $client);
            if (!$result['ok']) {
                return $result;
            }
            $guestPatient = $result['guest_patient'];
            $quote = $result['quote'];
            $acceptedQuote = $body['return_policy_quote'] ?? [];
            if (($acceptedQuote['appointment_type_id'] ?? null) !== $quote['appointment_type_id']
                || ($acceptedQuote['amount_cents'] ?? null) !== $quote['amount_cents']
            ) {
                return $this->errorResponse(409, 'The booking quote changed. Review the updated details before paying.', [
                    'code' => 'return_policy_quote_changed',
                    'quote' => $quote,
                ]);
            }
            $moduleId = $quote['appointment_type_id'];
            $gateway = $result['policy']['gateway'];
            $returnPolicy = $result;
        }

        $apptType = $returnPolicy['type'] ?? AppointmentType::find($moduleId, $client);
        if (!$apptType) {
            return $this->errorResponse(
                404,
                'Appointment type not found.',
                [
                    'code' => 'appointment_type_not_found',
                    'field' => 'moduleId',
                    'detail' => sprintf('No Cliniko appointment type was found for moduleId "%s".', $moduleId),
                    'context' => ['moduleId' => $moduleId],
                ]
            );
        }
        if ($returnPolicy === null && ReturnPolicySettingsRegistry::reservesType((string) $apptType->getId())) {
            return $this->errorResponse(403, 'This appointment type requires a return policy booking.');
        }

        $template = $returnPolicy['template'] ?? PatientFormTemplate::find($templateId, $client);
        if (!$template) {
            return $this->errorResponse(
                404,
                'Patient form template not found.',
                [
                    'code' => 'patient_form_template_not_found',
                    'field' => 'patient_form_template_id',
                    'detail' => sprintf('No Cliniko patient form template was found for id "%s".', $templateId),
                    'context' => ['patient_form_template_id' => $templateId],
                ]
            );
        }

        $amount = $returnPolicy['quote']['amount_cents'] ?? $apptType->getBillableItemsFinalPrice();
        if ($amount > 0 && !in_array($gateway, ['stripe', 'tyrohealth'], true)) {
            return $this->errorResponse(
                422,
                'Unsupported payment gateway.',
                [
                    'code' => 'unsupported_payment_gateway',
                    'field' => 'gateway',
                    'detail' => sprintf(
                        'This appointment type requires payment, but gateway "%s" is not supported. Expected "stripe" or "tyrohealth".',
                        $gateway === '' ? '[empty]' : $gateway
                    ),
                    'context' => ['gateway' => $gateway, 'amount' => $amount],
                ]
            );
        }

        $practitionerValidation = $this->validatePractitionerSelection((string) $patient['practitioner_id'], $apptType);
        if ($practitionerValidation !== null) {
            return $practitionerValidation;
        }

        $slotValidation = $this->validateSelectedAppointmentTime(
            (string) $patient['practitioner_id'],
            (string) $patient['appointment_start'],
            $moduleId,
            $client
        );
        if ($slotValidation !== null) {
            return $slotValidation;
        }

        $resolvedPatient = null;
        $patientCreated = false;
        $patientForm = null;

        try {
            if ($guestPatient !== null) {
                $resolvedPatient = $guestPatient;
            } elseif (is_array($authenticatedPatientData)) {
                $authenticatedPatientId = trim((string) ($authenticatedPatientData['id'] ?? ''));
                $resolvedPatient = $authenticatedPatientId !== ''
                    ? Patient::find($authenticatedPatientId, $client)
                    : null;
                if (!$resolvedPatient) {
                    throw new \RuntimeException('The authenticated Cliniko patient could not be found.');
                }
            } else {
                [$resolvedPatient, $patientCreated] = $this->findOrCreatePatient($patient, $client);
            }
            $patientForm = $this->createDraftPatientForm(
                $resolvedPatient->getId(),
                $templateId,
                $template->getName() ?: 'Patient Form',
                $content,
                $client
            );
        } catch (\Throwable $e) {
            if ($patientCreated && $resolvedPatient) {
                $this->archivePatientSafely((string) $resolvedPatient->getId(), $client);
            }

            Runtime::logException('booking_preflight_failed', $e, [
                'module_id' => $moduleId,
                'patient_form_template_id' => $templateId,
            ]);

            return [
                'ok' => false,
                'status' => 422,
                'message' => 'We could not validate your booking details. Please review them and try again.',
                'code' => 'cliniko_preflight_rejected',
                'source' => 'cliniko',
            ];
        }

        // A return-pricing match leaves the existing patient profile intact.
        $preservePatientProfile = $returnPolicy !== null && $authenticatedPatientData === null && !$patientCreated;
        $gatewayForAttempt = $amount > 0 ? $gateway : 'free';
        $invoiceReference = $gatewayForAttempt === 'tyrohealth'
            ? $this->buildTyroInvoiceReference((string) $apptType->getName(), (string) $patientForm->getId())
            : null;

        $attemptToken = PublicRequestGuard::issueAttemptToken();
        $webhookConfig = $returnPolicy
            ? WebhookSettingsRegistry::findForWidget(
                $returnPolicy['policy']['post_id'],
                $returnPolicy['policy']['widget_id'],
                $returnPolicy['policy']['default_type_id'],
                $templateId
            )
            : WebhookSettingsRegistry::findForBooking($moduleId, $templateId);
        $attempt = $this->store->create([
            'status' => 'preflighted',
            'progress' => ['code' => 'preflighted', 'message' => 'Form validated with Cliniko.'],
            'module_id' => $moduleId,
            'patient_form_template_id' => $templateId,
            'guest_case_attachments' => $guestCaseSettings ? [
                'enabled' => true,
                'max_files' => (int) ($guestCaseSettings['max_files'] ?? 5),
                'max_file_size_mb' => (int) ($guestCaseSettings['max_file_size_mb'] ?? 10),
            ] : ['enabled' => false],
            'appointment_label' => (string) $apptType->getName(),
            'gateway' => $gatewayForAttempt,
            'amount' => $amount,
            'currency' => 'aud',
            'patient' => $patient,
            'content' => $content,
            'patient_id' => (string) $resolvedPatient->getId(),
            'return_policy_history' => $preservePatientProfile && $guestPatient === null
                ? null
                : ($returnPolicy['history_entry'] ?? null),
            'preserve_patient_profile' => $preservePatientProfile,
            'patient_was_created' => $patientCreated,
            'patient_mode' => is_array($authenticatedPatientData) ? 'account' : 'guest',
            'user_id' => $authenticatedUserId > 0 ? $authenticatedUserId : null,
            'patient_form_id' => (string) $patientForm->getId(),
            'attempt_token_hash' => PublicRequestGuard::hashAttemptToken($attemptToken),
            'invoice_reference' => $invoiceReference,
            'payment' => [
                'status' => $amount > 0 ? 'pending' : 'skipped',
                'gateway' => $gatewayForAttempt,
                'reference' => null,
                'receipt_url' => null,
            ],
            'booking' => ['appointment_id' => null, 'attendee_id' => null],
            'cliniko_form_webhook_context' => $webhookConfig ? [
                'id' => (string) ($webhookConfig['id'] ?? ''),
                'post_id' => (int) ($webhookConfig['post_id'] ?? 0),
                'widget_id' => (string) ($webhookConfig['widget_id'] ?? ''),
            ] : null,
        ]);

        (new \App\Infra\JobDispatcher())->enqueue(
            'cliniko_cleanup_booking_attempt',
            ['attempt_id' => $attempt['attempt_id']],
            self::CLEANUP_DELAY_SECONDS,
            $attempt['attempt_id']
        );

        $paymentClientSecret = null;
        if ($gatewayForAttempt === 'stripe' && $amount > 0) {
            $stripeMeta = $patient;
            unset(
                $stripeMeta['medicare'],
                $stripeMeta['medicare_reference_number'],
                $stripeMeta['medicare_mode'],
                $stripeMeta['medicare_provider'],
                $stripeMeta['health_identifier_number'],
                $stripeMeta['custom_fields']
            );
            // Authenticated booking requests deliberately contain scheduling
            // fields only. Prefer submitted guest identity/address values, and
            // use the resolved Cliniko record as the fallback.
            $patientFirstName = trim((string) ($patient['first_name'] ?? ''));
            if ($patientFirstName === '') {
                $patientFirstName = trim($resolvedPatient->getFirstName());
            }
            $patientLastName = trim((string) ($patient['last_name'] ?? ''));
            if ($patientLastName === '') {
                $patientLastName = trim($resolvedPatient->getLastName());
            }
            $patientName = trim($patientFirstName . ' ' . $patientLastName);
            $patientEmail = trim((string) $resolvedPatient->getEmail());
            $patientPhone = $preservePatientProfile ? '' : trim((string) $resolvedPatient->getPhone());
            $addressField = static function ($submitted, $existing): string {
                $submitted = trim((string) ($submitted ?? ''));
                return $submitted !== '' ? $submitted : trim((string) ($existing ?? ''));
            };
            $customerAddress = $preservePatientProfile ? [] : array_filter([
                'line1' => $addressField($patient['address_1'] ?? null, $resolvedPatient->getAddress1()),
                'line2' => $addressField($patient['address_2'] ?? null, $resolvedPatient->getAddress2()),
                'city' => $addressField($patient['city'] ?? null, $resolvedPatient->getCity()),
                'state' => $addressField($patient['state'] ?? null, $resolvedPatient->getState()),
                'postal_code' => $addressField($patient['post_code'] ?? null, $resolvedPatient->getPostCode()),
            ], static fn (string $value): bool => $value !== '');
            $countryCode = PatientSubmissionSanitizer::countryCode($patient['country'] ?? null)
                ?? PatientSubmissionSanitizer::countryCode($resolvedPatient->getCountry());
            if (!$preservePatientProfile && $countryCode !== null) {
                $customerAddress['country'] = $countryCode;
            }

            foreach ([
                'first_name' => $patientFirstName,
                'last_name' => $patientLastName,
                'email' => $patientEmail,
                'phone' => $patientPhone,
            ] as $identityKey => $identityValue) {
                if (!isset($stripeMeta[$identityKey]) || trim((string) $stripeMeta[$identityKey]) === '') {
                    $stripeMeta[$identityKey] = $identityValue;
                }
            }
            $stripeMeta['booking_attempt_id'] = (string) $attempt['attempt_id'];
            $stripeMeta['patient_form_id'] = (string) ($attempt['patient_form_id'] ?? '');
            $stripeMeta['module_id'] = (string) ($attempt['module_id'] ?? '');

            try {
                $intent = (new StripeService())->createPaymentIntentForPatient(
                    (string) $attempt['patient_id'],
                    $patientName,
                    $patientEmail,
                    $patientPhone,
                    (int) $attempt['amount'],
                    (string) ($attempt['appointment_label'] ?? ''),
                    $stripeMeta,
                    'cliniko-attempt-' . (string) $attempt['attempt_id'],
                    $customerAddress
                );

                if (empty($intent->id) || empty($intent->client_secret) || empty($intent->customer)) {
                    throw new \RuntimeException('Stripe did not return a complete PaymentIntent.');
                }

                $attempt = $this->store->update((string) $attempt['attempt_id'], [
                    'stripe_customer_id' => (string) $intent->customer,
                    'stripe_payment_intent_id' => (string) $intent->id,
                    'payment' => ['payment_intent_id' => (string) $intent->id],
                ]) ?? $attempt;
                $paymentClientSecret = (string) $intent->client_secret;
            } catch (\Throwable $e) {
                Runtime::logException('booking_stripe_intent_setup_failed', $e, [
                    'attempt_id' => (string) $attempt['attempt_id'],
                    'amount' => (int) $attempt['amount'],
                ]);
                $this->store->update((string) $attempt['attempt_id'], [
                    'status' => 'failed',
                    'progress' => ['code' => 'payment_setup_failed', 'message' => 'Stripe payment setup failed.'],
                    'payment' => ['status' => 'setup_failed'],
                ]);

                return $this->errorResponse(
                    503,
                    'Payment could not be set up. Please try again.',
                    ['code' => 'stripe_payment_setup_failed']
                );
            }
        }

        $this->webhooks()->queue('booking.preflighted', $attempt);

        $paymentResponse = [
            'required' => $amount > 0,
            'gateway' => $gatewayForAttempt,
            'amount' => $amount,
            'currency' => 'aud',
            'invoice_reference' => $invoiceReference,
        ];
        if ($paymentClientSecret !== null) {
            $paymentResponse['client_secret'] = $paymentClientSecret;
        }

        return [
            'ok' => true,
            'status' => 200,
            'attempt' => [
                'id' => $attempt['attempt_id'],
                'status' => $attempt['status'],
                'token' => $attemptToken,
            ],
            'payment' => $paymentResponse,
            'booking' => [
                'appointment_label' => (string) $apptType->getName(),
                'patient_form_id' => (string) $patientForm->getId(),
            ],
        ];
    }

    /**
     * Authenticated shortcode preflight. The linked patient is resolved on the
     * server; submitted identity fields are never used as the authority.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function preflightAuthenticated(array $body): array
    {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
            return $this->errorResponse(403, 'You must be logged in.');
        }

        $bookingFormId = sanitize_key((string) ($body['booking_form_id'] ?? ''));
        $bookingFormNonce = trim((string) ($body['booking_form_nonce'] ?? ''));
        if ($bookingFormId === '' || $bookingFormNonce === '' || !wp_verify_nonce($bookingFormNonce, 'cliniko_patient_booking_form_' . $bookingFormId)) {
            return $this->errorResponse(403, 'This booking form is no longer valid. Please reload the page.');
        }

        return $this->preflightWithAuthenticatedPatient($body);
    }

    /**
     * Authenticated ClinikoForm widget preflight. The nonce is tied to the
     * widget's appointment type and patient-form template, and is only
     * generated when the widget's authenticated-patient setting is active.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function preflightAuthenticatedWidget(array $body): array
    {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
            return $this->errorResponse(403, 'You must be logged in.');
        }

        if (!$this->hasAuthenticatedWidgetNonce($body)) {
            return $this->errorResponse(403, 'This booking form is no longer valid. Please reload the page.');
        }

        return $this->preflightWithAuthenticatedPatient($body);
    }

    /** API authentication is enforced by AccessPolicy; identity still comes from Auth. */
    public function preflightApiPatient(array $body): array
    {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in()) return $this->errorResponse(403, 'You must be logged in.');
        return $this->preflightWithAuthenticatedPatient($body);
    }

    /** @param array<string,mixed> $body */
    private function hasAuthenticatedWidgetNonce(array $body): bool
    {
        $moduleId = preg_replace('/[^0-9]/', '', (string) ($body['moduleId'] ?? '')) ?: '';
        $templateId = preg_replace('/[^0-9]/', '', (string) ($body['patient_form_template_id'] ?? '')) ?: '';
        $nonce = trim((string) ($body['authenticated_booking_nonce'] ?? ''));
        return $moduleId !== '' && $templateId !== '' && $nonce !== ''
            && (bool) wp_verify_nonce($nonce, 'cliniko_form_authenticated_booking_' . $moduleId . '_' . $templateId);
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function quoteReturnPolicy(array $body): array
    {
        $patientId = null;
        $client = cliniko_client(false);
        if (!empty($body['authenticated_booking_nonce'])) {
            if (!is_user_logged_in() || !$this->hasAuthenticatedWidgetNonce($body)) {
                return $this->errorResponse(403, 'This booking form is no longer valid. Please reload the page.');
            }
            try {
                $patientId = Auth::patientData()['id'] ?? null;
            } catch (ApiException $exception) {
                return $this->errorResponse(503, 'Cliniko is temporarily unavailable. Please try again shortly.', [
                    'code' => 'cliniko_connection_unavailable',
                ]);
            }
            if ($patientId === null) {
                return $this->errorResponse(403, 'A verified Cliniko patient account is required.');
            }
        }

        $result = (new BookingReturnPolicy())->resolve($body, $patientId, $client);
        return $result['ok'] ? ['ok' => true, 'status' => 200, 'quote' => $result['quote']] : $result;
    }

    /**
     * Resolve the linked patient on the server and retain only scheduling
     * fields from the browser request. This keeps patient identity out of the
     * authenticated headless/widget payload and prevents client data from
     * becoming the patient authority.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function preflightWithAuthenticatedPatient(array $body): array
    {
        $userId = (int) get_current_user_id();
        try {
            $patientData = Auth::patientData();
        } catch (\Throwable $e) {
            if ($e instanceof ApiException) {
                return $this->errorResponse(
                    503,
                    'Cliniko is temporarily unavailable. Please try again shortly.',
                    ['code' => 'cliniko_connection_unavailable']
                );
            }
            return $this->errorResponse(
                403,
                'Your Cliniko patient account could not be resolved.',
                ['code' => 'cliniko_patient_not_found']
            );
        }

        if (!is_array($patientData) || trim((string) ($patientData['id'] ?? '')) === '') {
            return $this->errorResponse(403, 'A verified Cliniko patient account is required.');
        }

        $serverPatient = [];
        foreach ([
            'first_name', 'last_name', 'email', 'phone', 'date_of_birth',
            'medicare', 'medicare_reference_number', 'address_1', 'address_2',
            'city', 'state', 'post_code', 'country', 'custom_fields',
        ] as $key) {
            if (array_key_exists($key, $patientData)) {
                $serverPatient[$key] = $patientData[$key];
            }
        }
        $submittedPatient = is_array($body['patient'] ?? null) ? $body['patient'] : [];
        $body['patient'] = array_merge(
            $serverPatient,
            array_intersect_key($submittedPatient, array_flip([
                'appointment_start',
                'appointment_date',
                'practitioner_id',
                'patient_booked_time',
            ]))
        );

        $renewalAppointmentId = preg_replace('/[^0-9]/', '', (string) ($body['renewal_appointment_id'] ?? '')) ?: '';
        if ($renewalAppointmentId !== '') {
            try {
                (new PatientBookingRenewalService())->getAuthorizedPrefill(
                    $renewalAppointmentId,
                    trim((string) $patientData['id']),
                    cliniko_client(false)
                );
            } catch (\Throwable $e) {
                return $this->errorResponse(403, 'This appointment is not available for renewal.');
            }
        }

        return $this->preflight($body, $patientData, $userId);
    }

    /**
     * @return array<string,mixed>
     */
    public function chargeStripe(string $attemptId): array
    {
        $attempt = $this->store->get($attemptId);
        if (!$attempt) {
            return ['ok' => false, 'status' => 404, 'message' => 'Booking attempt not found.'];
        }

        if (in_array((string) ($attempt['payment']['status'] ?? ''), ['verified', 'authorized'], true)) {
            return ['ok' => true, 'status' => 200, 'payment' => $attempt['payment']];
        }

        if ((int) ($attempt['amount'] ?? 0) <= 0) {
            return ['ok' => false, 'status' => 422, 'message' => 'This booking attempt does not require payment.'];
        }

        $paymentIntentId = trim((string) ($attempt['stripe_payment_intent_id'] ?? ''));
        $customerId = trim((string) ($attempt['stripe_customer_id'] ?? ''));
        if ($paymentIntentId === '' || $customerId === '') {
            return ['ok' => false, 'status' => 409, 'message' => 'Stripe payment setup is missing for this attempt.'];
        }

        try {
            $stripe = new StripeService();
            $intent = $stripe->retrievePaymentIntent($paymentIntentId);
            if ((string) ($intent->status ?? '') === 'requires_capture') {
                if (!$this->stripeIntentMatchesAttempt($attempt, $intent)
                    || (int) ($intent->amount_capturable ?? 0) !== (int) ($attempt['amount'] ?? 0)
                ) {
                    return ['ok' => false, 'status' => 402, 'message' => 'Payment authorization could not be verified. Please try again.'];
                }

                $payment = $this->stripeAuthorizationRecord($attempt, $paymentIntentId, $intent, $stripe);
                $updatedAttempt = $this->store->update($attemptId, [
                    'status' => 'payment_authorized',
                    'progress' => ['code' => 'payment_authorized', 'message' => 'Card authorized. Confirming your appointment.'],
                    'payment' => $payment,
                ]);

                return ['ok' => true, 'status' => 200, 'payment' => $payment, 'attempt' => $updatedAttempt];
            }

            $charge = $this->stripeChargeForAttempt($attempt, $stripe, $intent);
        } catch (\Throwable $e) {
            Runtime::logException('booking_stripe_payment_failed', $e, [
                'attempt_id' => $attemptId,
                'amount' => (int) ($attempt['amount'] ?? 0),
            ]);

            return [
                'ok' => false,
                'status' => 402,
                'message' => 'Payment could not be completed. Please try again.',
            ];
        }

        if (!$charge) {
            return ['ok' => false, 'status' => 402, 'message' => 'Payment could not be verified. Please try again.'];
        }

        $payment = $this->stripePaymentRecord($attempt, $paymentIntentId, $charge);

        $updatedAttempt = $this->store->update($attemptId, [
            'status' => 'paid',
            'progress' => ['code' => 'payment_verified', 'message' => 'Payment confirmed.'],
            'payment' => $payment,
        ]);

        if ($updatedAttempt) {
            $this->webhooks()->queue('payment.verified', $updatedAttempt);
        }

        return ['ok' => true, 'status' => 200, 'payment' => $payment];
    }

    /** @return object|null The Charge only when its PaymentIntent matches this attempt. */
    private function stripeChargeForAttempt(array $attempt, StripeService $stripe, object $intent): ?object
    {
        if (
            !$this->stripeIntentMatchesAttempt($attempt, $intent)
            || (string) ($intent->status ?? '') !== 'succeeded'
            || (int) ($intent->amount_received ?? 0) !== (int) ($attempt['amount'] ?? 0)
        ) {
            return null;
        }

        $charge = $intent->latest_charge ?? null;
        if (is_string($charge) && $charge !== '') {
            $charge = $stripe->retrieveCharge($charge);
        }

        return is_object($charge) && !empty($charge->id) ? $charge : null;
    }

    private function stripeIntentMatchesAttempt(array $attempt, object $intent): bool
    {
        $attemptId = (string) ($attempt['attempt_id'] ?? '');
        $paymentIntentId = (string) ($attempt['stripe_payment_intent_id'] ?? '');
        $customerId = (string) ($attempt['stripe_customer_id'] ?? '');
        $intentCustomer = $intent->customer ?? '';
        if (is_object($intentCustomer)) {
            $intentCustomer = (string) ($intentCustomer->id ?? '');
        }

        $intentMetadata = $intent->metadata ?? null;
        $metadataAttemptId = is_object($intentMetadata)
            ? (string) ($intentMetadata->booking_attempt_id ?? '')
            : (string) (is_array($intentMetadata) ? ($intentMetadata['booking_attempt_id'] ?? '') : '');

        return $attemptId !== ''
            && $paymentIntentId !== ''
            && $customerId !== ''
            && (string) ($intent->id ?? '') === $paymentIntentId
            && (int) ($intent->amount ?? 0) === (int) ($attempt['amount'] ?? 0)
            && strtolower((string) ($intent->currency ?? '')) === strtolower((string) ($attempt['currency'] ?? 'aud'))
            && hash_equals($customerId, (string) $intentCustomer)
            && hash_equals($attemptId, $metadataAttemptId);
    }

    /** @return array<string,mixed> */
    private function stripeAuthorizationRecord(array $attempt, string $paymentIntentId, object $intent, StripeService $stripe): array
    {
        $charge = $intent->latest_charge ?? null;
        if (is_string($charge) && $charge !== '') {
            $charge = $stripe->retrieveCharge($charge);
        }

        return [
            'status' => 'authorized',
            'gateway' => 'stripe',
            'reference' => is_object($charge) ? (string) ($charge->id ?? '') : '',
            'payment_intent_id' => $paymentIntentId,
            'receipt_url' => null,
            'amount' => (int) ($attempt['amount'] ?? 0),
            'currency' => (string) ($attempt['currency'] ?? 'aud'),
            'card_last4' => is_object($charge) ? ($charge->payment_method_details->card->last4 ?? null) : null,
            'brand' => is_object($charge) ? ($charge->payment_method_details->card->brand ?? null) : null,
        ];
    }

    /** @return array<string,mixed> */
    private function stripePaymentRecord(array $attempt, string $paymentIntentId, object $charge): array
    {
        return [
            'status' => 'verified',
            'gateway' => 'stripe',
            'reference' => (string) $charge->id,
            'payment_intent_id' => $paymentIntentId,
            'receipt_url' => $charge->receipt_url ?? null,
            'amount' => (int) ($attempt['amount'] ?? 0),
            'currency' => (string) ($attempt['currency'] ?? 'aud'),
            'card_last4' => $charge->payment_method_details->card->last4 ?? null,
            'brand' => $charge->payment_method_details->card->brand ?? null,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function confirmTyroPayment(string $attemptId, string $transactionId): array
    {
        $attempt = $this->store->get($attemptId);
        if (!$attempt) {
            return ['ok' => false, 'status' => 404, 'message' => 'Booking attempt not found.'];
        }

        if (($attempt['payment']['status'] ?? '') === 'verified') {
            return ['ok' => true, 'status' => 200, 'payment' => $attempt['payment']];
        }

        if ((int) ($attempt['amount'] ?? 0) <= 0) {
            return ['ok' => false, 'status' => 422, 'message' => 'This booking attempt does not require payment.'];
        }

        try {
            $tyro = new TyroHealthService();
            $transaction = $tyro->fetchTransaction($transactionId);
            if (
                !$tyro->isPaidTransaction(
                    $transaction,
                    (int) $attempt['amount'],
                    (string) ($attempt['invoice_reference'] ?? '')
                )
            ) {
                return ['ok' => false, 'status' => 422, 'message' => 'Tyro payment could not be verified.'];
            }
        } catch (\Throwable $e) {
            Runtime::logException('booking_tyro_payment_verification_failed', $e, [
                'attempt_id' => $attemptId,
            ]);

            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Payment could not be verified. Please try again.',
            ];
        }

        $payment = [
            'status' => 'verified',
            'gateway' => 'tyrohealth',
            'reference' => $transactionId,
            'receipt_url' => null,
            'amount' => (int) $attempt['amount'],
            'currency' => (string) ($attempt['currency'] ?? 'aud'),
        ];

        $updatedAttempt = $this->store->update($attemptId, [
            'status' => 'paid',
            'progress' => ['code' => 'payment_verified', 'message' => 'Payment confirmed.'],
            'payment' => $payment,
        ]);

        if ($updatedAttempt) {
            $this->webhooks()->queue('payment.verified', $updatedAttempt);
        }

        return ['ok' => true, 'status' => 200, 'payment' => $payment];
    }

    /**
     * @return array<string,mixed>
     */
    public function finalize(string $attemptId, array $uploadedFiles = []): array
    {
        $attempt = $this->store->get($attemptId);
        if (!$attempt) {
            return ['ok' => false, 'status' => 404, 'message' => 'Booking attempt not found.'];
        }

        if (($attempt['status'] ?? '') === 'completed') {
            return $this->completedBookingAttemptResponse($attemptId, $attempt);
        }

        Client::allowBookingRateLimitWait();
        $client = cliniko_client(false);
        // Duration and template name do not need a live read for every booking.
        $referenceClient = cliniko_client(true);

        try {
            $finalizeLock = $this->acquireBookingAttemptFinalizeLock($attemptId);
        } catch (\Throwable $e) {
            return $this->errorResponse(503, 'This booking is being confirmed. Please wait a moment and try again.', [
                'code' => 'booking_finalize_lock_unavailable',
            ]);
        }

        try {
            $attempt = $this->store->get($attemptId);
            if (!$attempt) {
                return ['ok' => false, 'status' => 404, 'message' => 'Booking attempt not found.'];
            }
            if (($attempt['status'] ?? '') === 'completed') {
                return $this->completedBookingAttemptResponse($attemptId, $attempt);
            }

            $paymentStatus = (string) ($attempt['payment']['status'] ?? 'pending');
            if (!in_array($paymentStatus, ['authorized', 'verified', 'skipped'], true)) {
                return ['ok' => false, 'status' => 422, 'message' => 'Payment has not been verified for this attempt.'];
            }

            $attemptStatus = (string) ($attempt['status'] ?? '');
            $updatedAt = strtotime((string) ($attempt['updated_at'] ?? ''));
            if ($attemptStatus === 'finalizing' && $updatedAt !== false && $updatedAt > time() - 600) {
                return $this->errorResponse(409, 'This booking is already being confirmed. Please wait a moment and check again.', [
                    'code' => 'booking_finalize_in_progress',
                ]);
            }

            $attempt = $this->store->update($attemptId, [
                'status' => 'finalizing',
                'progress' => ['code' => 'making_appointment', 'message' => 'Making appointment.'],
            ]) ?: $attempt;
        } finally {
            $this->releaseDatabaseAdvisoryLock($finalizeLock);
        }

        $paymentStatus = (string) ($attempt['payment']['status'] ?? 'pending');
        $paymentGateway = strtolower((string) ($attempt['payment']['gateway'] ?? ''));
        $patient = is_array($attempt['patient'] ?? null) ? $attempt['patient'] : [];
        $patientId = trim((string) ($attempt['patient_id'] ?? ''));
        $patientFormId = trim((string) ($attempt['patient_form_id'] ?? ''));
        $moduleId = trim((string) ($attempt['module_id'] ?? ''));
        $templateId = trim((string) ($attempt['patient_form_template_id'] ?? ''));

        try {
            if ($patientId === '' || $patientFormId === '' || $moduleId === '' || $templateId === '') {
                throw new \RuntimeException('Booking attempt is incomplete.');
            }

            // Booking is not authority to overwrite an existing patient profile.
            // New patients were populated at creation; account edits use PatientService.

            $apptType = AppointmentType::find($moduleId, $referenceClient);
            if (!$apptType) {
                throw new \RuntimeException('Appointment type not found.');
            }

            $businessId = (string) get_option('wp_cliniko_business_id');
            if ($businessId === '') {
                throw new \RuntimeException('Cliniko business ID is not configured.');
            }

            $start = new DateTimeImmutable((string) ($patient['appointment_start'] ?? ''));
            $end = $start->add(new DateInterval('PT' . $apptType->getDurationInMinutes() . 'M'));

            $patientCaseId = '';
            if (!empty($attempt['guest_case_attachments']['enabled'])) {
                $storedAttachments = $this->uploadGuestBookingAttachments($attemptId, $attempt, $uploadedFiles, $patientId, $client);
                $attachmentIds = array_values(array_filter(array_map(
                    static fn(array $attachment): string => trim((string) ($attachment['id'] ?? '')),
                    $storedAttachments
                )));
                $patientCaseId = trim((string) ($attempt['booking']['patient_case_id'] ?? ''));

                if ($patientCaseId === '') {
                    $caseData = new \App\DTO\CreatePatientCaseDTO();
                    $caseData->issueDate = function_exists('current_time') ? current_time('Y-m-d') : gmdate('Y-m-d');
                    $caseData->name = 'Initial appointment case';
                    $caseData->patientId = $patientId;
                    $caseData->patientAttachmentIds = $attachmentIds;
                    $patientCase = PatientCase::create($caseData, $client);
                    if (!$patientCase || !$patientCase->getId()) {
                        throw new \RuntimeException('Failed to create the initial patient case.');
                    }
                    $patientCaseId = (string) $patientCase->getId();
                    $attempt = $this->store->update($attemptId, [
                        'booking' => ['patient_case_id' => $patientCaseId],
                        'progress' => ['code' => 'linking_case', 'message' => 'Linking your appointment and files.'],
                    ]) ?: $attempt;
                } elseif ($attachmentIds !== []) {
                    PatientCase::patch($patientCaseId, ['patient_attachment_ids' => $attachmentIds], $client);
                }
            } elseif ($this->normalizeGuestAttachmentUploads($uploadedFiles) !== []) {
                throw new \RuntimeException('File uploads are not enabled for this booking form.');
            }

            $appointmentData = [
                'appointment_type_id' => $apptType->getId(),
                'business_id' => $businessId,
                'starts_at' => $start->format(DATE_ATOM),
                'ends_at' => $end->format(DATE_ATOM),
                'patient_id' => $patientId,
                'practitioner_id' => (string) ($patient['practitioner_id'] ?? ''),
            ];
            if ($patientCaseId !== '') {
                $appointmentData['patient_case_id'] = $patientCaseId;
            }
            $appointmentId = trim((string) ($attempt['booking']['appointment_id'] ?? ''));
            if ($appointmentId === '') {
                $slotLock = $this->acquireAppointmentSlotLock(
                    $businessId,
                    (string) ($patient['practitioner_id'] ?? ''),
                    (string) ($patient['appointment_start'] ?? '')
                );

                try {
                    // Another request for this attempt may have completed the
                    // create step while this request waited for the practitioner/day lock.
                    $latestAttempt = $this->store->get($attemptId) ?: $attempt;
                    $appointmentId = trim((string) ($latestAttempt['booking']['appointment_id'] ?? ''));
                    $attempt = $latestAttempt;
                    $slotValidation = null;

                    if ($appointmentId === '') {
                        // Stripe is authorized but not captured at this point.
                        // Recheck live availability while holding the per-day
                        // lock, then create the Cliniko appointment. This skips
                        // the five-minute display cache. Tyro is excluded because
                        // its current flow has already captured payment and this
                        // integration has no automatic void/refund operation.
                        if ($paymentGateway !== 'tyrohealth') {
                            $slotValidation = $this->validateSelectedAppointmentTime(
                                (string) ($patient['practitioner_id'] ?? ''),
                                (string) ($patient['appointment_start'] ?? ''),
                                $moduleId,
                                $client
                            );
                        }

                        if ($slotValidation === null) {
                            $appointment = IndividualAppointment::create($appointmentData, $client);
                            if (!$appointment || !$appointment->getId()) {
                                throw new \RuntimeException('Failed to create appointment.');
                            }

                            $appointmentId = (string) $appointment->getId();
                            $attempt = $this->store->update($attemptId, [
                                'booking' => ['appointment_id' => $appointmentId],
                                'progress' => ['code' => 'linking_form', 'message' => 'Sending your form to the doctor.'],
                            ]) ?: $attempt;
                        }
                    }
                } finally {
                    $this->releaseDatabaseAdvisoryLock($slotLock);
                }

                if ($slotValidation !== null) {
                    return $this->failFinalizationForUnavailableSlot(
                        $attemptId,
                        $attempt,
                        $client,
                        $slotValidation
                    );
                }
            }

            $attendeeId = $this->resolveAttendeeIdWithRetry($appointmentId, $client);
            if ($attendeeId === null) {
                throw new \RuntimeException('Unable to resolve appointment attendee.');
            }

            $template = PatientFormTemplate::find($templateId, $referenceClient);
            $appointmentLabel = $start
                ->setTimezone(function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC'))
                ->format('F j, Y \a\t g:i A (T)');

            PatientForm::patch($patientFormId, [
                'attendee_id' => $attendeeId,
                'name' => sprintf('%s - Appointment on %s', $template?->getName() ?: 'Patient Form', $appointmentLabel),
            ], $client);

            if (!$this->verifyPatientFormAttachment($patientFormId, $attendeeId, $client)) {
                throw new \RuntimeException('Patient form attachment could not be verified.');
            }

            if ($paymentStatus === 'authorized' && $paymentGateway === 'stripe') {
                $conflictValidation = $this->validateCreatedAppointmentConflicts($appointmentId, $client);
                if ($conflictValidation !== null) {
                    if (!$this->cancelAppointmentSafely(
                        $appointmentId,
                        $client,
                        'Booking could not be completed because the appointment time conflicted.'
                    )) {
                        throw new \RuntimeException('The appointment conflict could not be cleared before payment capture.');
                    }
                    if ($patientFormId !== '') {
                        $this->archivePatientFormSafely($patientFormId, $client);
                    }

                    AppointmentAvailabilityCache::invalidateForBooking(
                        $businessId,
                        $moduleId,
                        (string) ($patient['practitioner_id'] ?? '')
                    );

                    return $this->failFinalizationForUnavailableSlot(
                        $attemptId,
                        $attempt,
                        $client,
                        $conflictValidation
                    );
                }

                $paymentIntentId = trim((string) ($attempt['stripe_payment_intent_id'] ?? ''));
                if ($paymentIntentId === '') {
                    throw new \RuntimeException('Stripe authorization is missing from this booking attempt.');
                }

                $stripe = new StripeService();
                $capturedIntent = $stripe->capturePaymentIntent(
                    $paymentIntentId,
                    'cliniko-booking-capture-' . $attemptId
                );
                $capturedCharge = $this->stripeChargeForAttempt($attempt, $stripe, $capturedIntent);
                if (!$capturedCharge) {
                    throw new \RuntimeException('Stripe capture could not be verified after appointment creation.');
                }

                $capturedPayment = $this->stripePaymentRecord($attempt, $paymentIntentId, $capturedCharge);
                $attempt = $this->store->update($attemptId, [
                    'status' => 'finalizing',
                    'progress' => ['code' => 'payment_verified', 'message' => 'Payment captured.'],
                    'payment' => $capturedPayment,
                ]) ?: $attempt;
                $this->webhooks()->queue('payment.verified', $attempt);
            }

            $finalAttempt = $this->store->update($attemptId, [
                'status' => 'completed',
                'progress' => ['code' => 'completed', 'message' => 'Appointment confirmed.'],
                'booking' => [
                    'appointment_id' => $appointmentId,
                    'patient_case_id' => $patientCaseId !== '' ? $patientCaseId : null,
                    'attendee_id' => $attendeeId,
                    'starts_at' => $start->format(DATE_ATOM),
                    'ends_at' => $end->format(DATE_ATOM),
                ],
            ]);

            if ($finalAttempt) {
                AppointmentAvailabilityCache::invalidateForBooking(
                    $businessId,
                    $moduleId,
                    (string) ($patient['practitioner_id'] ?? '')
                );
                $this->webhooks()->queue('booking.completed', $finalAttempt);
                if (($finalAttempt['patient_mode'] ?? $attempt['patient_mode'] ?? '') === 'account'
                    && function_exists('cliniko_dashboard_cache_invalidate')
                ) {
                    cliniko_dashboard_cache_invalidate();
                }
            }

            $result = [
                'ok' => true,
                'status' => 200,
                'result' => [
                    'booking' => $finalAttempt['booking'] ?? [],
                    'payment' => $finalAttempt['payment'] ?? [],
                    'patient_form_id' => $patientFormId,
                    'confirmation' => $this->buildConfirmationData($finalAttempt ?: $attempt),
                ],
            ];
        } catch (\Throwable $e) {
            Runtime::logException('booking_finalize_failed', $e, [
                'attempt_id' => $attemptId,
            ]);

            $failedAttempt = $this->store->update($attemptId, [
                'status' => 'failed',
                'progress' => ['code' => 'failed', 'message' => 'We could not complete your booking.'],
                'error' => 'We could not complete your booking. Please try again.',
            ]);

            $this->refundAndCleanupFailedAttempt($failedAttempt ?: $attempt, $client);
            $failedAppointmentId = trim((string) ($failedAttempt['booking']['appointment_id'] ?? $attempt['booking']['appointment_id'] ?? ''));
            if ($failedAppointmentId !== '') {
                if ($this->cancelAppointmentSafely($failedAppointmentId, $client)) {
                    AppointmentAvailabilityCache::invalidateForBooking(
                        isset($businessId) ? (string) $businessId : (string) get_option('wp_cliniko_business_id'),
                        (string) ($failedAttempt['module_id'] ?? $attempt['module_id'] ?? ''),
                        (string) ($failedAttempt['patient']['practitioner_id'] ?? $attempt['patient']['practitioner_id'] ?? '')
                    );
                }
            }
            if ($failedAttempt) {
                $this->webhooks()->queue('booking.failed', $failedAttempt);
            }

            $latestAttempt = $this->store->get($attemptId) ?: ($failedAttempt ?: $attempt);
            $paymentStatus = (string) ($latestAttempt['payment']['status'] ?? '');
            $slotBusy = $e->getMessage() === 'This appointment time is being booked. Please try again in a moment.';
            $failureMessage = 'We could not complete your booking. Please try again.';

            if ($paymentStatus === 'authorization_released') {
                $failureMessage = $slotBusy
                    ? 'Another patient is confirming this time. Your card was not charged; your bank may briefly show a pending authorization that will be released. Please choose another time.'
                    : 'Your card was not charged; your bank may briefly show a pending authorization that will be released. Please try again.';
            } elseif ($paymentStatus === 'authorization_release_failed' || $paymentStatus === 'refund_failed') {
                $failureMessage = 'We could not automatically release the payment. Please contact the clinic before trying again.';
            } elseif ($paymentStatus === 'refunded') {
                $failureMessage = 'Your booking could not be completed. A refund has been initiated for your payment.';
            }

            return [
                'ok' => false,
                'status' => $slotBusy ? 409 : 500,
                'message' => $failureMessage,
                'code' => $slotBusy ? 'appointment_slot_busy' : 'booking_finalize_failed',
            ];
        }

        $this->syncReturnPolicyHistory($attemptId);
        return $result;
    }

    /**
     * Upload validated guest files to Cliniko and persist each attachment ID on the booking attempt.
     *
     * @param array<string,mixed> $attempt
     * @param array<string,mixed> $uploadedFiles PHP upload parameter structure
     * @return list<array{id:string,upload_key:string,filename:string}>
     */
    private function uploadGuestBookingAttachments(
        string $attemptId,
        array $attempt,
        array $uploadedFiles,
        string $patientId,
        ApiClientInterface $client
    ): array {
        $config = is_array($attempt['guest_case_attachments'] ?? null) ? $attempt['guest_case_attachments'] : [];
        $uploads = $this->normalizeGuestAttachmentUploads($uploadedFiles);
        if (empty($config['enabled'])) {
            if ($uploads !== []) {
                throw new \RuntimeException('File uploads are not enabled for this booking form.');
            }
            return [];
        }

        $existing = is_array($attempt['booking_attachments'] ?? null) ? array_values($attempt['booking_attachments']) : [];
        $maxFiles = max(1, min(10, (int) ($config['max_files'] ?? 5)));
        $maxBytes = max(1, min(25, (int) ($config['max_file_size_mb'] ?? 10))) * 1024 * 1024;
        $maxTotalBytes = 50 * 1024 * 1024;
        $totalBytes = array_sum(array_map(
            static fn(array $attachment): int => max(0, (int) ($attachment['size'] ?? 0)),
            array_filter($existing, 'is_array')
        ));
        $validated = [];
        $knownKeys = [];
        foreach ($existing as $attachment) {
            if (is_array($attachment) && !empty($attachment['upload_key'])) {
                $knownKeys[(string) $attachment['upload_key']] = true;
            }
        }

        foreach ($uploads as $index => $upload) {
            if ((int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new \RuntimeException('One of the selected files could not be received.');
            }
            $path = (string) ($upload['tmp_name'] ?? '');
            if ($path === '' || !is_uploaded_file($path) || !is_file($path)) {
                throw new \RuntimeException('One of the selected files is invalid.');
            }

            $size = (int) filesize($path);
            if ($size < 1 || $size > $maxBytes) {
                throw new \RuntimeException('A selected file is empty or exceeds the size limit.');
            }
            $filename = sanitize_file_name((string) ($upload['name'] ?? ''));
            $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
            $mime = $this->uploadedFileMimeType($path);
            if (!$this->isAllowedGuestAttachment($extension, $mime)) {
                throw new \RuntimeException('Use a PDF, image, Word document, or plain text file.');
            }
            if ($filename === '' || $extension === '') {
                throw new \RuntimeException('A selected file must have a valid filename and extension.');
            }

            $contentHash = hash_file('sha256', $path);
            $uploadKey = hash('sha256', implode('|', [$index, $filename, $size, (string) $contentHash]));
            if (!isset($knownKeys[$uploadKey])) {
                $validated[] = ['path' => $path, 'filename' => $filename, 'upload_key' => $uploadKey];
                $knownKeys[$uploadKey] = true;
                $totalBytes += $size;
            }
        }

        if (count($existing) + count($validated) > $maxFiles || $totalBytes > $maxTotalBytes) {
            throw new \RuntimeException('The selected files exceed the upload limits for this booking.');
        }

        $attachmentService = new ClinikoAttachmentService($client);
        foreach ($validated as $upload) {
            $record = $attachmentService->uploadPatientAttachment(
                $patientId,
                $upload['path'],
                $upload['filename'],
                'Online appointment attachment: ' . $upload['filename']
            );
            $attachmentId = trim((string) ($record['id'] ?? ($record['patient_attachment']['id'] ?? '')));
            if ($attachmentId === '') {
                throw new \RuntimeException('Cliniko did not return the uploaded attachment ID.');
            }
            $existing[] = [
                'id' => $attachmentId,
                'upload_key' => $upload['upload_key'],
                'filename' => $upload['filename'],
                'size' => (int) filesize($upload['path']),
            ];
            $this->store->update($attemptId, ['booking_attachments' => $existing]);
        }

        return array_values(array_filter($existing, 'is_array'));
    }

    /** @param array<string,mixed> $files @return list<array<string,mixed>> */
    private function normalizeGuestAttachmentUploads(array $files): array
    {
        $field = $files['attachments'] ?? null;
        if (!is_array($field) || !array_key_exists('name', $field)) {
            return [];
        }

        $uploads = [];
        if (is_array($field['name'])) {
            foreach (array_keys($field['name']) as $index) {
                $error = (int) ($field['error'][$index] ?? UPLOAD_ERR_NO_FILE);
                if ($error === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $uploads[] = [
                    'name' => $field['name'][$index] ?? '',
                    'tmp_name' => $field['tmp_name'][$index] ?? '',
                    'error' => $error,
                    'size' => $field['size'][$index] ?? 0,
                ];
            }
            return $uploads;
        }

        if ((int) ($field['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $uploads[] = $field;
        }
        return $uploads;
    }

    private function uploadedFileMimeType(string $path): string
    {
        if (class_exists('finfo')) {
            $fileInfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $fileInfo->file($path);
            return is_string($mime) ? strtolower($mime) : '';
        }
        $mime = function_exists('mime_content_type') ? mime_content_type($path) : false;
        return is_string($mime) ? strtolower($mime) : '';
    }

    private function isAllowedGuestAttachment(string $extension, string $mime): bool
    {
        $allowed = [
            'pdf' => ['application/pdf'],
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'heic' => ['image/heic', 'image/heif'],
            'doc' => ['application/msword', 'application/x-ole-storage'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            'txt' => ['text/plain'],
        ];
        return isset($allowed[$extension]) && in_array($mime, $allowed[$extension], true);
    }

    public function syncReturnPolicyHistory(string $attemptId): void
    {
        $attempt = $this->store->get($attemptId);
        $entry = $attempt['return_policy_history'] ?? null;
        $retry = $attempt['return_policy_history_retry'] ?? [];
        if (!is_array($entry)
            || ($attempt['status'] ?? '') !== 'completed'
            || empty($attempt['booking']['appointment_id'])
            || !empty($retry['failed'])
            || (int) ($retry['at'] ?? 0) > time()
        ) {
            return;
        }

        try {
            (new BookingReturnPolicy())->appendHistory(
                $attempt['patient_id'],
                $entry['field_token'],
                $entry['answer'],
                cliniko_client(false)
            );
            $this->store->update($attemptId, [
                'return_policy_history' => null,
                'return_policy_history_retry' => null,
            ]);
        } catch (\Throwable $error) {
            $retryCount = (int) ($retry['count'] ?? 0);
            $delay = self::RETURN_HISTORY_RETRY_DELAYS[$retryCount] ?? null;
            if ($delay === null) {
                $this->store->update($attemptId, ['return_policy_history_retry' => ['failed' => true]]);
                error_log('[Cliniko] Could not save return policy history for booking attempt ' . $attemptId);
                return;
            }

            try {
                $retryAt = time() + $delay;
                (new JobDispatcher())->enqueue(BookingReturnHistoryWorker::HOOK, ['attempt_id' => $attemptId], $delay);
                $this->store->update($attemptId, [
                    'return_policy_history_retry' => ['count' => $retryCount + 1, 'at' => $retryAt],
                ]);
            } catch (\Throwable $queueError) {
                error_log('[Cliniko] Could not enqueue return policy history for booking attempt ' . $attemptId);
            }
        }
    }

    /**
     * Return only the fields needed by the configured success page.
     * The complete patient record remains server-side in the booking attempt.
     *
     * @param array<string,mixed> $attempt
     * @return array<string,mixed>
     */
    private function buildConfirmationData(array $attempt): array
    {
        $patient = is_array($attempt['patient'] ?? null) ? $attempt['patient'] : [];
        $booking = is_array($attempt['booking'] ?? null) ? $attempt['booking'] : [];
        $firstName = trim((string) ($patient['first_name'] ?? ''));
        $lastName = trim((string) ($patient['last_name'] ?? ''));

        return [
            'patient' => [
                'name' => trim($firstName . ' ' . $lastName),
                'email' => trim((string) ($patient['email'] ?? '')),
            ],
            'appointment' => [
                'starts_at' => (string) ($booking['starts_at'] ?? ($patient['appointment_start'] ?? '')),
                'ends_at' => (string) ($booking['ends_at'] ?? ''),
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function getStatus(string $attemptId): array
    {
        $attempt = $this->store->get($attemptId);
        if (!$attempt) {
            return ['ok' => false, 'status' => 404, 'message' => 'Booking attempt not found.'];
        }

        return [
            'ok' => true,
            'status' => 200,
            'attempt' => [
                'id' => $attempt['attempt_id'],
                'status' => $attempt['status'] ?? 'unknown',
                'progress' => $attempt['progress'] ?? [],
                'payment' => $attempt['payment'] ?? [],
                'booking' => $attempt['booking'] ?? [],
                'error' => $attempt['error'] ?? null,
            ],
        ];
    }

    public function cleanupAbandonedAttempt(string $attemptId): void
    {
        $attempt = $this->store->get($attemptId);
        if (!$attempt) {
            return;
        }

        $status = (string) ($attempt['status'] ?? '');
        if ($status === 'completed') {
            // Recover an append interrupted after the booking was confirmed.
            $this->syncReturnPolicyHistory($attemptId);
            return;
        }
        if ($status === 'cleaned') {
            return;
        }

        $client = cliniko_client(false);
        $payment = is_array($attempt['payment'] ?? null) ? $attempt['payment'] : [];
        $paymentStatus = (string) ($payment['status'] ?? 'pending');
        $paymentGateway = (string) ($payment['gateway'] ?? '');
        $paymentRef = trim((string) ($payment['reference'] ?? ''));
        $refundStatus = null;

        if (
            $paymentGateway === 'stripe'
            && $paymentStatus !== 'verified'
            && !empty($attempt['stripe_payment_intent_id'])
        ) {
            try {
                $stripe = new StripeService();
                $intent = $stripe->retrievePaymentIntent((string) $attempt['stripe_payment_intent_id']);
                $intentStatus = (string) ($intent->status ?? '');

                if ($intentStatus === 'succeeded') {
                    $charge = $this->stripeChargeForAttempt($attempt, $stripe, $intent);
                    if (!$charge) {
                        $this->store->update($attemptId, [
                            'status' => 'payment_review',
                            'progress' => ['code' => 'stripe_payment_review', 'message' => 'Payment needs review before cleanup.'],
                            'cleanup' => ['payment_review_required' => true],
                        ]);
                        Runtime::logEvent([
                            'event' => 'abandoned_stripe_payment_mismatch',
                            'attempt_id' => $attemptId,
                            'payment_intent_id' => (string) ($intent->id ?? ''),
                        ]);
                        return;
                    }

                    $paymentRef = (string) $charge->id;
                    $paymentStatus = 'verified';
                    $payment = $this->stripePaymentRecord($attempt, (string) $intent->id, $charge);
                    $attempt = $this->store->update($attemptId, [
                        'status' => 'paid',
                        'payment' => $payment,
                    ]) ?? $attempt;
                } elseif ($intentStatus === 'processing') {
                    $this->retryStripeCleanup($attemptId, $attempt);
                    return;
                } elseif (in_array($intentStatus, ['requires_payment_method', 'requires_confirmation', 'requires_action', 'requires_capture'], true)) {
                    $stripe->cancelPaymentIntent((string) $intent->id);
                    $refundStatus = 'authorization_released';
                } elseif ($intentStatus === 'canceled') {
                    $refundStatus = 'authorization_released';
                } elseif ($intentStatus !== 'canceled') {
                    $this->retryStripeCleanup($attemptId, $attempt);
                    return;
                }
            } catch (\Throwable $e) {
                Runtime::logException('abandoned_stripe_payment_recheck_failed', $e, [
                    'attempt_id' => $attemptId,
                    'payment_intent_id' => (string) ($attempt['stripe_payment_intent_id'] ?? ''),
                ]);
                $this->retryStripeCleanup($attemptId, $attempt);
                return;
            }
        }

        if ($paymentStatus === 'verified' && $paymentGateway === 'stripe' && $paymentRef !== '') {
            try {
                (new StripeService())->refundCharge(
                    $paymentRef,
                    isset($attempt['amount']) ? (int) $attempt['amount'] : null,
                    'requested_by_customer',
                    ['booking_attempt_id' => $attemptId, 'failure' => 'attempt_abandoned']
                );
                $refundStatus = 'refunded';
            } catch (\Throwable $e) {
                $refundStatus = 'refund_failed';
            }
        }

        $appointmentId = trim((string) ($attempt['booking']['appointment_id'] ?? ''));
        if (
            $appointmentId !== ''
            && $paymentGateway === 'stripe'
            && in_array($refundStatus, ['authorization_released', 'refunded'], true)
        ) {
            if ($this->cancelAppointmentSafely(
                $appointmentId,
                $client,
                'Booking was not completed before the payment authorization expired.'
            )) {
                AppointmentAvailabilityCache::invalidateForBooking(
                    (string) get_option('wp_cliniko_business_id'),
                    (string) ($attempt['module_id'] ?? ''),
                    (string) ($attempt['patient']['practitioner_id'] ?? '')
                );
            }
        }

        $patientFormArchived = false;
        $patientArchived = false;

        $patientFormId = trim((string) ($attempt['patient_form_id'] ?? ''));
        if ($patientFormId !== '') {
            $patientFormArchived = $this->archivePatientFormSafely($patientFormId, $client);
        }

        $patientId = trim((string) ($attempt['patient_id'] ?? ''));
        $patientWasCreated = !empty($attempt['patient_was_created']);
        $appointmentId = trim((string) ($attempt['booking']['appointment_id'] ?? ''));
        if ($patientWasCreated && $patientId !== '' && $appointmentId === '') {
            $patientArchived = $this->archivePatientSafely($patientId, $client);
        }

        $this->store->update($attemptId, [
            'status' => 'cleaned',
            'progress' => ['code' => 'cleaned', 'message' => 'Abandoned checkout cleaned up.'],
            'payment' => $refundStatus ? ['status' => $refundStatus] : [],
            'cleanup' => [
                'patient_form_archived' => $patientFormArchived,
                'patient_archived' => $patientArchived,
                'cleaned_at' => gmdate(DATE_ATOM),
            ],
        ]);
    }

    /** Retry cleanup rather than archive records while Stripe cannot confirm payment state. */
    private function retryStripeCleanup(string $attemptId, array $attempt): void
    {
        $retryCount = (int) ($attempt['cleanup']['stripe_recheck_count'] ?? 0) + 1;
        if ($retryCount > 12) {
            $this->store->update($attemptId, [
                'status' => 'payment_review',
                'progress' => ['code' => 'stripe_payment_review', 'message' => 'Payment needs review before cleanup.'],
                'cleanup' => [
                    'stripe_recheck_count' => $retryCount,
                    'payment_review_required' => true,
                ],
            ]);
            return;
        }

        $this->store->update($attemptId, [
            'progress' => ['code' => 'stripe_payment_recheck', 'message' => 'Checking payment status before cleanup.'],
            'cleanup' => ['stripe_recheck_count' => $retryCount],
        ]);
        (new \App\Infra\JobDispatcher())->enqueue(
            'cliniko_cleanup_booking_attempt',
            ['attempt_id' => $attemptId],
            300,
            'stripe-cleanup-' . $attemptId . '-' . $retryCount
        );
    }

    /**
     * @return array{0:Patient,1:bool}
     */
    private function findOrCreatePatient(array $patient, $client): array
    {
        $query = '?q[]=email:=' . rawurlencode((string) ($patient['email'] ?? ''))
            . '&q[]=first_name:=' . rawurlencode((string) ($patient['first_name'] ?? ''))
            . '&q[]=last_name:=' . rawurlencode((string) ($patient['last_name'] ?? ''));

        $existing = Patient::selectByDateOfBirth(
            Patient::queryManyByQueryString($query, $client),
            $patient['date_of_birth'] ?? ''
        );
        if ($existing) {
            return [$existing, false];
        }

        $dto = new CreatePatientDTO();
        $dto->firstName = (string) ($patient['first_name'] ?? '');
        $dto->lastName = (string) ($patient['last_name'] ?? '');
        $dto->email = (string) ($patient['email'] ?? '');
        $dto->address1 = $patient['address_1'] ?? null;
        $dto->address2 = $patient['address_2'] ?? null;
        $dto->city = $patient['city'] ?? null;
        $dto->state = $patient['state'] ?? null;
        $dto->postCode = $patient['post_code'] ?? null;
        $dto->country = $patient['country'] ?? null;
        $dto->countryCode = PatientSubmissionSanitizer::countryCode($patient['country'] ?? null);
        $dto->dateOfBirth = $patient['date_of_birth'] ?? null;
        $dto->medicare = $patient['medicare'] ?? null;
        $dto->medicareReferenceNumber = $patient['medicare_reference_number'] ?? null;
        if (is_array($patient['custom_fields'] ?? null)) {
            $dto->customFields = $patient['custom_fields'];
        }
        $dto->patientPhoneNumbers = [['number' => (string) ($patient['phone'] ?? ''), 'phone_type' => 'Home']];
        $dto->acceptedPrivacyPolicy = true;

        $created = Patient::create($dto, $client);
        if (!$created) {
            throw new \RuntimeException('Unable to create patient.');
        }

        return [$created, true];
    }

    private function createDraftPatientForm(string $patientId, string $templateId, string $templateName, array $content, $client): PatientForm
    {
        $dto = new CreatePatientFormDTO();
        $dto->completed = true;
        $dto->content_sections = $content;
        $dto->business_id = (string) get_option('wp_cliniko_business_id');
        $dto->patient_form_template_id = $templateId;
        $dto->patient_id = $patientId;
        $dto->name = sprintf('%s appointment', $templateName);

        $patientForm = PatientForm::create($dto, $client);
        if (!$patientForm) {
            throw new \RuntimeException('Failed to create patient form.');
        }

        return $patientForm;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function validatePractitionerSelection(string $practitionerId, AppointmentType $apptType): ?array
    {
        $practitioners = $apptType->getPractitioners();
        if (empty($practitioners)) {
            return null;
        }

        foreach ($practitioners as $practitioner) {
            if ((string) $practitioner->getId() === $practitionerId) {
                return null;
            }
        }

        return $this->errorResponse(
            422,
            'Selected practitioner is not valid for this appointment type.',
            [
                'code' => 'invalid_practitioner_for_appointment_type',
                'field' => 'patient.practitioner_id',
                'detail' => sprintf(
                    'Practitioner "%s" is not linked to appointment type "%s".',
                    $practitionerId,
                    (string) $apptType->getId()
                ),
                'context' => [
                    'patient.practitioner_id' => $practitionerId,
                    'moduleId' => (string) $apptType->getId(),
                    'allowed_practitioner_ids' => array_map(
                        static fn($practitioner) => (string) $practitioner->getId(),
                        $practitioners
                    ),
                ],
            ]
        );
    }

    /**
     * @return array<string,mixed>|null
     */
    private function validateSelectedAppointmentTime(string $practitionerId, string $appointmentStart, string $moduleId, $client): ?array
    {
        try {
            $selectedAppointment = new DateTimeImmutable($appointmentStart);
            $clinicTimezone = function_exists('wp_timezone')
                ? wp_timezone()
                : new DateTimeZone('UTC');
            $dateKey = $selectedAppointment->setTimezone($clinicTimezone)->format('Y-m-d');
        } catch (\Throwable $exception) {
            return $this->errorResponse(
                422,
                'Appointment date is invalid.',
                [
                    'code' => 'invalid_appointment_start',
                    'field' => 'patient.appointment_start',
                    'detail' => sprintf('Appointment start "%s" could not be parsed into a booking date.', $appointmentStart),
                    'context' => ['patient.appointment_start' => $appointmentStart],
                ]
            );
        }

        $businessId = (string) get_option('wp_cliniko_business_id');
        if ($businessId === '') {
            return $this->errorResponse(
                400,
                'Cliniko business ID is not configured.',
                [
                    'code' => 'cliniko_business_not_configured',
                    'detail' => 'The backend could not validate availability because wp_cliniko_business_id is empty.',
                ]
            );
        }

        $page = AvailableTimes::findForPractitionerAppointmentType(
            $businessId,
            $practitionerId,
            $moduleId,
            $dateKey,
            $dateKey,
            $client,
            1,
            100
        );

        if (!$page) {
            return $this->errorResponse(
                422,
                'Could not verify the selected appointment time.',
                [
                    'code' => 'appointment_time_verification_failed',
                    'field' => 'patient.appointment_start',
                    'detail' => sprintf(
                        'Cliniko returned no availability page for practitioner "%s", appointment type "%s", and date "%s".',
                        $practitionerId,
                        $moduleId,
                        $dateKey
                    ),
                    'context' => [
                        'patient.practitioner_id' => $practitionerId,
                        'moduleId' => $moduleId,
                        'patient.appointment_start' => $appointmentStart,
                        'appointment_date' => $dateKey,
                    ],
                ]
            );
        }

        $selectedTimestamp = $selectedAppointment->getTimestamp();
        do {
            foreach ($page->getAppointmentStartStrings() as $availableStart) {
                try {
                    $availableTimestamp = (new DateTimeImmutable($availableStart))->getTimestamp();
                } catch (\Throwable $exception) {
                    continue;
                }

                if ($availableTimestamp === $selectedTimestamp) {
                    return null;
                }
            }
            $page = $page->getNextPage();
        } while ($page);

        return $this->errorResponse(
            422,
            'The selected appointment time is no longer available.',
            [
                'code' => 'appointment_time_unavailable',
                'field' => 'patient.appointment_start',
                'detail' => sprintf(
                    'Appointment start "%s" was not found in Cliniko availability for practitioner "%s" and appointment type "%s".',
                    $appointmentStart,
                    $practitionerId,
                    $moduleId
                ),
                'context' => [
                    'patient.practitioner_id' => $practitionerId,
                    'moduleId' => $moduleId,
                    'patient.appointment_start' => $appointmentStart,
                    'appointment_date' => $dateKey,
                ],
            ]
        );
    }

    /**
     * Check Cliniko's conflict endpoint immediately before capturing Stripe.
     * This catches bookings created after the availability recheck.
     *
     * @return array<string,mixed>|null
     */
    private function validateCreatedAppointmentConflicts(string $appointmentId, ApiClientInterface $client): ?array
    {
        try {
            $response = $client->get('individual_appointments/' . rawurlencode($appointmentId) . '/conflicts');
            $data = is_array($response->data ?? null) ? $response->data : [];
            $exists = $data['conflicts']['exist'] ?? null;

            if (!$response->isSuccessful() || !is_bool($exists)) {
                return $this->errorResponse(
                    503,
                    'Could not verify the appointment time after creating it.',
                    ['code' => 'appointment_conflict_check_failed']
                );
            }

            if ($exists) {
                return $this->errorResponse(
                    409,
                    'The selected appointment time conflicts with another booking.',
                    ['code' => 'appointment_time_unavailable']
                );
            }

            return null;
        } catch (\Throwable $e) {
            Runtime::logException('booking_appointment_conflict_check_failed', $e, [
                'appointment_id' => $appointmentId,
            ]);

            return $this->errorResponse(
                503,
                'Could not verify the appointment time after creating it.',
                ['code' => 'appointment_conflict_check_failed']
            );
        }
    }

    /** @param array<string,mixed> $attempt */
    private function completedBookingAttemptResponse(string $attemptId, array $attempt): array
    {
        $this->syncReturnPolicyHistory($attemptId);

        return [
            'ok' => true,
            'status' => 200,
            'result' => [
                'booking' => $attempt['booking'] ?? [],
                'payment' => $attempt['payment'] ?? [],
                'patient_form_id' => $attempt['patient_form_id'] ?? null,
                'confirmation' => $this->buildConfirmationData($attempt),
            ],
        ];
    }

    private function buildTyroInvoiceReference(string $label, string $patientFormId): string
    {
        $prefix = preg_replace('/[^A-Za-z0-9]/', '', strtoupper(substr($label, 0, 10))) ?: 'BOOKING';
        return substr($prefix . '-' . strtoupper(substr($patientFormId, 0, 12)), 0, 32);
    }

    private function resolveAttendeeIdWithRetry(string $appointmentId, $client): ?string
    {
        for ($attempt = 0; $attempt < self::ATTENDEE_RETRY_COUNT; $attempt++) {
            $booking = Booking::find($appointmentId, $client);
            if ($booking) {
                $attendees = $booking->getAttendees();
                if (!empty($attendees) && !empty($attendees[0])) {
                    return (string) $attendees[0]->getId();
                }
            }

            if ($attempt < self::ATTENDEE_RETRY_COUNT - 1) {
                usleep(self::ATTENDEE_RETRY_DELAY_US);
            }
        }

        return null;
    }

    private function verifyPatientFormAttachment(string $patientFormId, string $attendeeId, $client): bool
    {
        for ($attempt = 0; $attempt < self::PATIENT_FORM_ATTACH_RETRY_COUNT; $attempt++) {
            $response = $client->get('patient_forms/' . $patientFormId);
            $data = is_array($response->data) ? $response->data : [];
            $linkedAttendeeId = $this->extractLinkedResourceId($data['attendee']['links']['self'] ?? null)
                ?? trim((string) ($data['attendee_id'] ?? ''));

            if ($linkedAttendeeId !== '' && $linkedAttendeeId === $attendeeId) {
                return true;
            }

            if ($attempt < self::PATIENT_FORM_ATTACH_RETRY_COUNT - 1) {
                usleep(self::PATIENT_FORM_ATTACH_RETRY_DELAY_US);
            }
        }

        return false;
    }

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
     * @param array<string,mixed> $attempt
     */
    private function failFinalizationForUnavailableSlot(
        string $attemptId,
        array $attempt,
        $client,
        array $validation
    ): array {
        $isUnavailable = (string) ($validation['code'] ?? '') === 'appointment_time_unavailable';
        $code = $isUnavailable ? 'appointment_time_unavailable' : 'appointment_time_recheck_failed';
        $message = $isUnavailable
            ? 'That appointment time was just taken. Please choose another time.'
            : 'We could not confirm that appointment time. Please try again.';

        $failedAttempt = $this->store->update($attemptId, [
            'status' => 'failed',
            'progress' => [
                'code' => $code,
                'message' => $isUnavailable ? 'The selected appointment time is no longer available.' : 'Availability could not be confirmed.',
            ],
            'error' => $message,
        ]) ?: $attempt;

        $this->refundAndCleanupFailedAttempt($failedAttempt, $client);
        $latestAttempt = $this->store->get($attemptId) ?: $failedAttempt;
        $paymentStatus = (string) ($latestAttempt['payment']['status'] ?? '');

        if ($paymentStatus === 'authorization_released') {
            $message = $isUnavailable
                ? 'That time was just taken. Your card was not charged; your bank may briefly show a pending authorization that will be released. Please choose another time.'
                : 'We could not confirm that time. Your card was not charged; your bank may briefly show a pending authorization that will be released. Please try again.';
        } elseif ($paymentStatus === 'refunded') {
            $message = $isUnavailable
                ? 'That time was just taken. A refund has been initiated for your payment. Please choose another time.'
                : 'We could not confirm that time. A refund has been initiated for your payment. Please try again.';
        } elseif ($paymentStatus === 'refund_failed' || $paymentStatus === 'authorization_release_failed') {
            $message = $isUnavailable
                ? 'That time was just taken. We could not automatically release the payment authorization; please contact the clinic so they can resolve the payment.'
                : 'We could not confirm that time or release the payment authorization automatically. Please contact the clinic before trying again.';
        } elseif ($paymentStatus === 'verified' && (string) ($latestAttempt['payment']['gateway'] ?? '') === 'tyrohealth') {
            $message = 'That time was just taken after payment completed. Please contact the clinic so they can arrange a refund and help you choose another time.';
        }

        if ($failedAttempt) {
            $this->webhooks()->queue('booking.failed', $latestAttempt);
        }

        return $this->errorResponse(
            $isUnavailable ? 409 : 503,
            $message,
            ['code' => $code]
        );
    }

    private function acquireAppointmentSlotLock(
        string $businessId,
        string $practitionerId,
        string $appointmentStart
    ): string {
        global $wpdb;

        if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
            throw new \RuntimeException('The booking system could not lock the selected appointment time.');
        }

        try {
            $appointmentDate = new DateTimeImmutable($appointmentStart);
            if (function_exists('wp_timezone')) {
                $appointmentDate = $appointmentDate->setTimezone(wp_timezone());
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('The selected appointment time is invalid.', 0, $e);
        }

        // Serialize this practitioner's same-day bookings, including overlaps
        // between different appointment types. MySQL lock names cap at 64 chars.
        $lockName = 'cliniko_slot_' . substr(hash('sha256', serialize([
            $businessId,
            $practitionerId,
            $appointmentDate->format('Y-m-d'),
        ])), 0, 48);

        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 10));
        if ((string) $acquired !== '1') {
            throw new \RuntimeException('This appointment time is being booked. Please try again in a moment.');
        }

        return $lockName;
    }

    private function acquireBookingAttemptFinalizeLock(string $attemptId): string
    {
        global $wpdb;

        if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
            throw new \RuntimeException('The booking system could not serialize this finalization.');
        }

        // MySQL advisory lock names are limited to 64 characters.
        $lockName = 'cliniko_finalize_' . substr(hash('sha256', $attemptId), 0, 44);
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 10));
        if ((string) $acquired !== '1') {
            throw new \RuntimeException('This booking is already being finalized.');
        }

        return $lockName;
    }

    private function releaseDatabaseAdvisoryLock(string $lockName): void
    {
        global $wpdb;

        if ($lockName === '' || !is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
            return;
        }

        try {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        } catch (\Throwable $e) {
            Runtime::logException('booking_advisory_lock_release_failed', $e, ['lock_name' => $lockName]);
        }
    }

    private function refundAndCleanupFailedAttempt(array $attempt, $client): void
    {
        $payment = is_array($attempt['payment'] ?? null) ? $attempt['payment'] : [];
        $paymentGateway = (string) ($payment['gateway'] ?? '');
        $paymentRef = trim((string) ($payment['reference'] ?? ''));
        $amount = isset($attempt['amount']) ? (int) $attempt['amount'] : null;

        if ($paymentGateway === 'stripe') {
            try {
                $stripe = new StripeService();
                $paymentIntentId = trim((string) ($attempt['stripe_payment_intent_id'] ?? $payment['payment_intent_id'] ?? ''));
                $intent = $paymentIntentId !== '' ? $stripe->retrievePaymentIntent($paymentIntentId) : null;
                $intentStatus = (string) ($intent->status ?? '');

                if ($intentStatus === 'requires_capture') {
                    try {
                        $cancelled = $stripe->cancelPaymentIntent($paymentIntentId);
                    } catch (\Throwable $cancelError) {
                        // A duplicate finalization can race another request that
                        // already released this authorization. Confirm that state
                        // before treating the release as failed.
                        $cancelled = $stripe->retrievePaymentIntent($paymentIntentId);
                        if ((string) ($cancelled->status ?? '') !== 'canceled') {
                            throw $cancelError;
                        }
                    }
                    $released = (string) ($cancelled->status ?? '') === 'canceled';
                    $this->store->update((string) ($attempt['attempt_id'] ?? ''), [
                        'payment' => ['status' => $released ? 'authorization_released' : 'authorization_release_failed'],
                    ]);
                } elseif ($intentStatus === 'canceled') {
                    $this->store->update((string) ($attempt['attempt_id'] ?? ''), [
                        'payment' => ['status' => 'authorization_released'],
                    ]);
                } elseif ($intentStatus === 'succeeded') {
                    $charge = $this->stripeChargeForAttempt($attempt, $stripe, $intent);
                    $paymentRef = $paymentRef !== '' ? $paymentRef : (string) ($charge->id ?? '');
                    if ($paymentRef === '') {
                        throw new \RuntimeException('Captured Stripe payment has no verified charge reference.');
                    }

                    $stripe->refundCharge(
                        $paymentRef,
                        $amount,
                        'requested_by_customer',
                        ['booking_attempt_id' => (string) ($attempt['attempt_id'] ?? ''), 'failure' => 'booking_finalize_failed']
                    );
                    $this->store->update((string) ($attempt['attempt_id'] ?? ''), ['payment' => ['status' => 'refunded']]);
                } elseif ($paymentRef !== '') {
                    $stripe->refundCharge(
                        $paymentRef,
                        $amount,
                        'requested_by_customer',
                        ['booking_attempt_id' => (string) ($attempt['attempt_id'] ?? ''), 'failure' => 'booking_finalize_failed']
                    );
                    $this->store->update((string) ($attempt['attempt_id'] ?? ''), ['payment' => ['status' => 'refunded']]);
                }
            } catch (\Throwable $e) {
                $this->store->update((string) ($attempt['attempt_id'] ?? ''), [
                    'payment' => [
                        'status' => ($payment['status'] ?? '') === 'authorized'
                            ? 'authorization_release_failed'
                            : 'refund_failed',
                    ],
                ]);
            }
        }

        $patientFormId = trim((string) ($attempt['patient_form_id'] ?? ''));
        $attendeeId = trim((string) ($attempt['booking']['attendee_id'] ?? ''));
        if ($patientFormId !== '' && $attendeeId === '') {
            $this->archivePatientFormSafely($patientFormId, $client);
        }
    }

    private function cancelAppointmentSafely(
        string $appointmentId,
        $client,
        string $cancellationNote = 'Booking payment could not be completed.'
    ): bool
    {
        try {
            $response = $client->patch('individual_appointments/' . rawurlencode($appointmentId) . '/cancel', [
                'cancellation_reason' => 50,
                'cancellation_note' => $cancellationNote,
            ]);
            return $response->isSuccessful();
        } catch (\Throwable $e) {
            Runtime::logException('booking_failed_appointment_cancel_failed', $e, [
                'appointment_id' => $appointmentId,
            ]);
            return false;
        }
    }

    private function archivePatientFormSafely(string $patientFormId, $client): bool
    {
        try {
            return PatientForm::delete($patientFormId, $client);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function archivePatientSafely(string $patientId, $client): bool
    {
        try {
            return Patient::delete($patientId, $client);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function webhooks(): WebhookDispatchService
    {
        return new WebhookDispatchService($this->store);
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function errorResponse(int $status, string $message, array $extra = []): array
    {
        return array_merge(
            [
                'ok' => false,
                'status' => $status,
                'message' => $message,
            ],
            $extra
        );
    }

    /**
     * @param array<int,array<string,mixed>> $errors
     */
    private function summarizeErrors(array $errors): string
    {
        if (empty($errors)) {
            return 'Validation failed.';
        }

        $parts = [];
        foreach (array_slice($errors, 0, 3) as $error) {
            $label = trim((string) ($error['label'] ?? $error['field'] ?? 'Field'));
            $detail = trim((string) ($error['detail'] ?? $error['code'] ?? 'Invalid value.'));
            $parts[] = $label . ': ' . $detail;
        }

        if (count($errors) > 3) {
            $parts[] = '+' . (count($errors) - 3) . ' more issue(s).';
        }

        return implode(' ', $parts);
    }

    private function humanizeField(string $field): string
    {
        $field = trim($field);
        if ($field === '') {
            return 'Field';
        }

        $last = preg_replace('/[\[\]_.]+/', ' ', $field);
        $last = preg_replace('/\s+/', ' ', (string) $last);
        return ucwords(trim((string) $last));
    }
}
