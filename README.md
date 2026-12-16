# WordPress Cliniko Payment Integration

Production-ready WordPress plugin that connects Cliniko bookings and patient forms with payment flows in Stripe and Tyro Health, with Elementor widgets for custom booking experiences.

## Version
- Current plugin version: `2.3.0`

## Overview
This plugin supports two booking approaches:
- `Cliniko Embed`: Cliniko handles the booking UI in an iframe.
- `Custom Form`: your Elementor form collects answers, schedules appointments, and routes payment through the selected gateway.

For custom form mode, appointment scheduling can use:
- `Next Available Time`
- `Calendar Selection` with practitioner-aware availability

## What Is New in 2.1.1
- Fixed street address field names in Cliniko patient creation requests.

## What Is New in 2.1.0
- Template Builder configurations can now be exported selectively to a versioned JSON bundle and imported on another site.
- Migration covers patient forms, onboarding, booking forms and aliases, dashboard modules, component styles, redirects, email templates, and custom-code bundles.
- Merge mode preserves destination-only templates, while confirmed replace mode overwrites only the groups included in the export.
- Imports are restricted to whitelisted Template Builder data and exclude credentials, patient records, account settings, and uploaded-font references.

## Core Features
- Shard-aware Cliniko API integration.
- Elementor widgets for appointment cards and booking forms.
- Ultimate Member-backed patient identity, verification, synchronisation, and access control.
- Patient portal shortcodes for appointments, profiles, forms, attachments, and communications.
- Guest, authenticated-patient, and renewal booking-form builders.
- Multi-step booking flow with custom step sequencing.
- Async scheduling pipeline through Action Scheduler (WP-Cron fallback).
- Validation pipeline for patient form payloads.
- Gateway handling for Stripe and Tyro Health.
- Signed server-side webhooks for custom-form booking events.
- Encrypted patient dashboard caches with mutation-driven invalidation.

## Requirements
- WordPress `>= 5.9`
- PHP `>= 7.4` (tested up to 8.2)
- Ultimate Member (required)
- Elementor `>= 3.10`
- PHP OpenSSL extension enabled
- Cliniko API key
- Stripe keys (publishable and secret) for Stripe mode

Nextend Social Login is optional and supported for social patient registration. Elementor is required only for Elementor widget workflows; shortcode-based patient portal and booking features can be configured from the plugin admin.

## Installation
1. Install the plugin in `/wp-content/plugins/` or upload the ZIP from WordPress admin.
2. Activate the plugin.
3. Open `Cliniko + Stripe -> API Credentials`.
4. Configure credentials:
   - Cliniko API Key
   - Cliniko App Name
   - Cliniko Shard (for example `au4`)
   - Stripe Publishable Key
   - Stripe Secret Key
5. Click `Connect to Cliniko` and select business, practitioner, and appointment type.

Cliniko app and shard can be derived from your Cliniko URL:
- Example: `https://my-clinic.au4.cliniko.com/...`
- App Name: `my-clinic`
- Shard: `au4`

For patient accounts:

1. Open `Cliniko + Stripe -> Patient Accounts`, enable patient synchronisation, and select the Ultimate Member patient role.
2. Create a public verification page containing `[cliniko_patient_verification success_url="/patient-dashboard/" login_after_verification="yes"]`.
3. Configure the verification page URL and email under `Cliniko + Stripe -> Template Builder -> Email Templates`.
4. Build portal modules and forms in Template Builder, place their generated shortcodes on Ultimate Member-protected pages, and test registration and login in a private browser.

The complete setup and testing procedure is available in `Cliniko + Stripe -> User Guide`.

## Patient Portal and Booking Shortcodes

Version 2.0.0 adds configurable shortcode builders for:

- Patient onboarding and profile editing.
- Appointment lists, details, and appointment-count variables.
- Patient-form history and current template submission.
- Attachment listing/upload and patient communications.
- Guest, authenticated-patient, and renewal booking forms.
- Patient verification and account closure.

Authenticated shortcodes resolve the linked Cliniko patient on the server. Patient identifiers and profile data are not embedded into public page configuration, and protected mutations require the appropriate WordPress session, verification state, nonce, and authorization policy.

## Template Migration

Open `Cliniko + Stripe -> Template Builder -> Import / Export` to download a versioned JSON bundle or import one on another site. Exports can include patient forms, onboarding, booking forms and aliases, dashboard modules, component styles, redirects, email templates, and custom-code bundles.

Merge mode preserves destination-only templates and replaces matching template IDs or fields. Replace mode overwrites each group included in the file and requires explicit confirmation. If an import contains URLs pointing to `localhost`, a localhost subdomain, `127.0.0.1`, or `[::1]`, the plugin pauses before writing data, shows every detected URL, and lets an administrator replace them with the current site origin (or another HTTP/HTTPS destination) while preserving paths, queries, and fragments. The administrator can also keep the original local URLs.

Credentials, patient records, patient-account settings, verification-page settings, and uploaded font files are never included. Review other destination-specific URLs and external IDs after importing.

## Elementor Widgets

### Cliniko: Appointment Type Card
Displays appointment type details with configurable icon, price presentation, and CTA.

Main controls:
- Appointment type
- Icon and colors
- Price position
- Button text/icon/link
- Optional custom CSS class

### Cliniko: Stripe Booking Form
Main booking wizard widget.

Main capabilities:
- Multi-step form flow
- Cliniko embed mode support
- Custom form mode support
- Optional payment step depending on gateway mode

## Custom Form Flow
For custom form mode, the flow generally includes:
1. Booking questions and patient details
2. Appointment scheduling (`Next Available` or `Calendar Selection`)
3. Payment handoff (if gateway enabled)
4. Async scheduling and form processing in workers

Calendar mode behavior:
- Calendar step displays date grid and available slots.
- Practitioner selection is tied to calendar scheduling context.
- Date buttons with no availability are disabled.
- Slot selection updates `patient[appointment_start]`.

Gateway behavior:
- Final wizard action should continue to payment flow (not direct browser submit).
- Wizard UI can be hidden while payment UI is active.

## Custom Form Return Policy

In the Elementor widget, open **Content → Return Policy** and enable the policy. Select a text question from the widget’s Cliniko template, a paragraph custom field, and a dedicated return appointment type. The regular appointment type is the default.

A confirmed booking for a matched or newly created patient appends the answer to the patient's field if there is no matching line. The return type applies when the answer matches an entire line after normalizing spaces and case. Signed-in patients use their verified Cliniko link. For guests, the server compares their email, first name, last name, and date of birth with active Cliniko records. The regular price applies unless one record matches and its history contains the answer. The match applies only to pricing and requires no email code or account.

The widget starts checking the price after the answer and matching details are complete. It reuses a quote for up to one minute for the same inputs. The server rechecks the quote before charging. For existing patients, a guest's return-policy booking preserves the saved profile. A confirmed guest booking adds to the existing history when the details match one record.

In custom headless UIs, call `await window.ClinikoHeadlessCalendar.resolveBookingQuote({ content, patient })` after collecting the mapped answer and guest's booking details, before loading times. The helper can also read both values from the current headless payload when called with no argument. It reuses a recent quote for the same inputs and accepts `{ refresh: true }` as a second argument to request a fresh one. A shell that dispatches `es:headless:payload-updated` starts the quote in the background when the answer and matching details are complete. If your UI stores the selected slot separately, clear it and reload availability when the returned `appointment_type_id` changes.

## Returning Patient Onboarding and Rebooking

On a headless Custom Form page, open **Content > Onboarding** and enable **Returning Patient Access**. You can set the welcome text, button labels, and image in the same section. Edit the verification, appointment choices, and review copy under **Content > Returning Patient Flow**. Use **Style > Returning Patient Screen** for the visual settings.

Publish the form and turn on **Use this page for returning patients** below the regular **Appointment Type**. If the form uses a return policy, the same switch below **Return Policy > Appointment type when matched** independently registers that Cliniko type against the same page. Review the active pages under **Cliniko + Stripe > Returning Patient Pages**.

A confirmed Cliniko booking qualifies as soon as it is recorded, including an upcoming appointment. The flow lists configured appointment types for the verified patient and excludes cancelled bookings and no-shows. Patients receive a six-digit code and short-lived booking links. They can open a mapped form with their saved details or continue with the form they started on. The destination form applies its current questionnaire and return policy when the patient makes the new booking.

The widget renders the returning-patient screen automatically. Use the compatible headless shell on the page so the screen can hand off to the booking form. The widget uses the root HTML template directly, so remove any older manual copy of that template from Elementor Custom Code.

### Root HTML files

| File | Role |
| --- | --- |
| [returningPatientCustomCode.html](returningPatientCustomCode.html) | Widget-rendered welcome screen, email verification, appointment selection, and saved-details review. |
| [medicationSelectionCode.html](medicationSelectionCode.html) | Online Prescriptions medication selection. The **med**, **medicine**, and **medication** query parameters can prefill the medication and open the booking flow directly. |
| [headless-form-return-pricing.html](headless-form-return-pricing.html) and [headless-legacy1.html](headless-legacy1.html) | Headless booking shell variants that expose **ClinikoHeadlessBridge**. |
| [headless-shell-calendar.html](headless-shell-calendar.html) | Headless calendar rendering and availability UI. |
| [loremipsum.html](loremipsum.html) | Styles for the custom headless booking shell. |

### Local checks

Run the rebooking, access, and return-price tests from the plugin directory. Use test fixtures for verification and booking tests.

~~~sh
php tests/patient_rebooking_test.php
php tests/patient_access_challenge_test.php
php tests/request_guard_test.php
php tests/authenticated_patient_routes_test.php
php tests/booking_attempt_flow_test.php
php tests/booking_form_template_cache_test.php
node tests/returning_patient_screen_test.js
node tests/form_return_policy_quote_test.js
~~~

The template-cache test covers the booking form template cache and its refresh behavior.

## Custom Form Webhooks
Custom-form widgets can send server-side webhook events to an external system without exposing webhook URLs, signing secrets, booking attempt tokens, payment tokens, or form payload templates to the browser.

Configure webhooks in the Elementor `Cliniko: Stripe Booking Form` widget:
- Enable `Webhooks`.
- Enter the destination `Webhook URL`.
- Select one or more events:
  - `booking.preflighted`
  - `payment.verified`
  - `booking.completed`
  - `booking.failed`
- Optionally set a signing secret. If left blank, the plugin generates and stores one server-side.
- Optionally enable basic patient fields. When enabled, only first name, last name, email, and phone are included.

Delivery behavior:
- Webhook settings are synced when the Elementor page is saved.
- Events are queued through Action Scheduler using the `cliniko_form_webhook_send` action.
- Failed deliveries with HTTP `4xx`/`5xx` responses or WordPress HTTP errors are retried up to three times after roughly 1 minute, 5 minutes, and 15 minutes.
- The plugin sends `Content-Type: application/json` and these headers:
  - `X-Cliniko-Webhook-Event`
  - `X-Cliniko-Webhook-Timestamp`
  - `X-Cliniko-Webhook-Signature`

Signature verification:
```text
sha256 = HMAC_SHA256(timestamp + "." + raw_json_body, signing_secret)
```

Compare the calculated signature with the `X-Cliniko-Webhook-Signature` header after removing the `sha256=` prefix.

Payload privacy:
- Payment card last four digits and card brand are removed before delivery.
- Patient form answers, Medicare details, health identifiers, access tokens, attempt tokens, and Stripe tokens are never included in webhook payloads.
- `booking_attempt.id` is included as an operational identifier, but the private booking attempt token is not.

## Headless Mode (Custom Form)
Headless mode exposes the Cliniko template so your own booking shell can render the form while using the plugin's payment step. When enabled, the plugin renders the returning-patient screen ahead of that shell.

Where the template is exposed:
- `formHandlerData.sections` (global JS object)
- `.cliniko-form-headless .cliniko-form-template-json` (JSON script tag)

Submission-ready skeleton:
- `formHandlerData.submission_template`
- `.cliniko-form-headless .cliniko-form-submission-template-json` (JSON script tag)

Headless calendar (build your own UI):
- Helper: `window.ClinikoHeadlessCalendar` (available only in headless mode).
- Defaults: if you omit `appointmentTypeId`, it falls back to `formHandlerData.module_id`.
- Date format: use `YYYY-MM-DD` for `dateKey`, `from`, and `to`.
- Dynamic updates:
  - `updateFormtemplate(templateId)` loads a new patient form template from backend, updates `formHandlerData.sections`, and returns the fresh template object.
  - `updateAppointmentType(appointmentTypeId, updatePaymentStep = true)` loads appointment-type details, updates `formHandlerData.module_id`, refreshes payment summary values, and returns the fresh appointment object.

How to submit:
1. Build a payload with `patient` and `content` from your UI.
2. Expose it as `window.clinikoHeadlessPayload` or `window.clinikoGetHeadlessPayload()`.
3. Show the payment UI when ready.

Payment UI notes:
- Stripe: call `showStripePaymentForm()` or set `#payment_form` to `display:flex` and let the payment button handle submission.
- Tyro Health: show `#payment_form`. Ensure your headless patient fields map to the IDs/names read by `tyrohealth.js` (for example `#patient-first-name`, `#patient-last-name`, `#patient-email`), or adjust `tyrohealth.js` to your field IDs.

Headless calendar flow (recommended):
1. Load practitioners (optional).
2. Load the current month grid via `fetchCalendar()` and render it (you can use `grid_html` or your own UI).
3. On date click, load times via `fetchAllTimesForDate()`.
4. Group the times with `groupTimesByPeriod()` for morning/afternoon/evening.
5. When the user selects a time, call `updateHeadlessPatient({ appointment_start, practitioner_id })`.
6. If you use `clinikoGetHeadlessPayload()`, write these fields into the returned payload yourself (the helper can’t mutate a computed payload).

Headless calendar example (minimal):
```js
const cal = window.ClinikoHeadlessCalendar;
const practitioners = await cal.fetchPractitioners();
const practitionerId = practitioners?.[0]?.id || "";
const monthKey = cal.getMonthKeyFromDate(new Date());
const calendar = await cal.fetchCalendar({ practitionerId, monthKey });
// calendar.grid_html, calendar.month_label, calendar.month_key

const dateKey = "2026-02-10";
const times = await cal.fetchAllTimesForDate({ dateKey, practitionerId });
const buckets = cal.groupTimesByPeriod(times);
// render buckets.morning / buckets.afternoon / buckets.evening

cal.updateHeadlessPatient({ appointment_start: times[0], practitioner_id: practitionerId });
```


Minimal payload shape:
```json
{
  "moduleId": "appointment_type_id",
  "patient_form_template_id": "form_template_id",
  "patient": {
    "first_name": "Jane",
    "last_name": "Doe",
    "email": "jane@example.com",
    "phone": "0400 000 000",
    "medicare": "1234 56789",
    "medicare_reference_number": "1"
  },
  "content": {
    "sections": [
      {
        "name": "Section Name",
        "questions": [
          {
            "name": "Question Label",
            "type": "text",
            "required": true,
            "answer": "Free text answer"
          },
          {
            "name": "Options Question",
            "type": "radiobuttons",
            "required": true,
            "answers": [
              { "value": "Yes", "selected": true },
              { "value": "No" }
            ]
          }
        ]
      }
    ]
  }
}
```

### Headless Payload Details
The widget exposes a submission template with these shapes. You can use it directly or clone it and fill the answers.

Patient object fields (all string values):
- `patient.first_name`
- `patient.last_name`
- `patient.email`
- `patient.phone`
- `patient.medicare`
- `patient.medicare_reference_number`
- `patient.address_1`
- `patient.address_2`
- `patient.city`
- `patient.state`
- `patient.post_code`
- `patient.country`
- `patient.date_of_birth`
- `patient.appointment_start` (ISO 8601 string)
- `patient.practitioner_id`

Content schema notes:
- `content.sections` is an array of sections from the Cliniko template.
- `content.sections[].questions[].name` is the stable key and label.
- `content.sections[].questions[].type` can be `text`, `textarea`, `checkboxes`, or `radiobuttons`.
- `content.sections[].questions[].required` is a boolean.
- For `text`/`textarea`, send `answer` (string).
- For `checkboxes`/`radiobuttons`, send `answers` (array of `{ value, selected }`).
- For `radiobuttons`, only one `answers[].selected` can be `true`.
- `selected: false` entries are sanitized server-side (removed before Cliniko payload dispatch).
- If the template enables "other", include `other` as `{ enabled: true, selected: true|false, value: "..." }`.
- `signature` questions are not allowed in payloads.

## Headless API Reference

The machine-readable Swagger/OpenAPI document for this Cliniko plugin is available at [`docs/openapi.yaml`](docs/openapi.yaml). Import it into Swagger UI, Postman, Insomnia, or another OpenAPI-compatible tool and replace its example server URL with the WordPress site URL.

These are the REST endpoints the headless helpers call. They are registered under the WordPress REST API and protected by same-origin checks plus route-specific tokens where needed.

Base path:
`/wp-json/v1`

Auth:
- Booking-attempt mutation routes (`/wp-json/v2/booking-attempts/*`) also require the attempt token via `attempt_token` or `X-ES-Attempt-Token`.
- Patient-access routes require the patient access token via `patient_access_token`, `access_token`, or `X-ES-Patient-Access-Token`.

Response conventions:
- Cliniko data endpoints return `{ success: true, data: ... }` on success.
- Payment endpoints return `{ status: "success", payment: ..., scheduling: ... }` on success.
- Errors return a `message` and may include an `errors` array with `{ field, label, code, detail }`.

### GET /practitioners
Lists practitioners for an appointment type.

Query params:
- `appointment_type_id` (required). Aliases: `module_id`, `moduleId`.

Example request:
`GET /wp-json/v1/practitioners?appointment_type_id=123`

Returns:
- `success` boolean
- `data.appointment_type_id` string
- `data.practitioners` array of `{ id, name }` (inactive/hidden practitioners are filtered when possible)

Example response:
```json
{
  "success": true,
  "data": {
    "appointment_type_id": "123",
    "practitioners": [
      { "id": "456", "name": "Jane Smith" }
    ]
  }
}
```

### GET /appointment-type
Returns appointment type details and computed payment amount.

Query params:
- `appointment_type_id` (required). Aliases: `module_id`, `moduleId`.
- `refresh` (optional). `1|true|yes` bypasses cached Cliniko response.

Example request:
`GET /wp-json/v1/appointment-type?appointment_type_id=123`

Returns:
- `success` boolean
- `data.appointment_type_id` string
- `data.name` string
- `data.description` string
- `data.duration_in_minutes` integer
- `data.amount_cents` integer
- `data.amount` string (decimal)
- `data.currency` string
- `data.payment_required` boolean

### GET /patient-form-template
Returns a patient form template (sections) plus a submission-ready skeleton.

Query params:
- `patient_form_template_id` (required). Aliases: `template_id`, `id`.
- `refresh` (optional). `1|true|yes` bypasses cached Cliniko response.

Example request:
`GET /wp-json/v1/patient-form-template?patient_form_template_id=999`

Returns:
- `success` boolean
- `data.patient_form_template_id` string
- `data.name` string
- `data.sections` array
- `data.submission_template` object

### GET /appointment-calendar
Returns an HTML calendar grid (plus labels) for a given appointment type and optional practitioner.

Query params:
- `appointment_type_id` (required). Aliases: `module_id`, `moduleId`.
- `practitioner_id` (optional). If omitted, the first practitioner for the appointment type is used.
- `month` (optional). Format: `YYYY-MM`. Defaults to the current month.

Example request:
`GET /wp-json/v1/appointment-calendar?appointment_type_id=123&practitioner_id=456&month=2026-02`

Returns:
- `success` boolean
- `data.month_label` string (human-readable month)
- `data.month_key` string (format `YYYY-MM`)
- `data.grid_html` string (calendar day grid HTML)
- `data.practitioner_id` string
- `data.appointment_type_id` string

Example response:
```json
{
  "success": true,
  "data": {
    "month_label": "February 2026",
    "month_key": "2026-02",
    "grid_html": "<div class=\"calendar-day ...\">...</div>",
    "practitioner_id": "456",
    "appointment_type_id": "123"
  }
}
```

### GET /available-times
Returns available appointment start times for a given date range.

Query params:
- `appointment_type_id` (required). Aliases: `module_id`, `moduleId`.
- `from` (required). Format: `YYYY-MM-DD`.
- `to` (required). Format: `YYYY-MM-DD`.
- `practitioner_id` (optional). If omitted, the first practitioner for the appointment type is used.
- `page` (optional). Defaults to `1`.
- `per_page` (optional). Defaults to `100`, max `100`.

Example request:
`GET /wp-json/v1/available-times?appointment_type_id=123&from=2026-02-10&to=2026-02-10&practitioner_id=456`

Returns:
- `success` boolean
- `data.available_times` array of `{ appointment_start }`
- `data.total_entries` integer
- `data.links.self|next|previous` strings
- `data.appointment_type_id` string
- `data.practitioner_id` string
- `data.from` string
- `data.to` string

Example response:
```json
{
  "success": true,
  "data": {
    "available_times": [
      { "appointment_start": "2026-02-10T01:30:00Z" }
    ],
    "total_entries": 12,
    "links": {
      "self": "https://example.com/wp-json/v1/available-times?...",
      "next": null,
      "previous": null
    },
    "appointment_type_id": "123",
    "practitioner_id": "456",
    "from": "2026-02-10",
    "to": "2026-02-10"
  }
}
```

### POST /send-patient-form
Queues a patient form submission to Cliniko (no payment). This is also the endpoint used for the Cliniko iframe flow.

Body (JSON):
- `patient_form_template_id` (required)
- `patient.email` (required)
- `patient.patient_booked_time` (required). ISO 8601 UTC string (example: `2026-02-10T01:30:00Z`)
- `content.sections` (required). Use the same structure you get from the headless template JSON.
- `moduleId` (optional)

Example request body:
```json
{
  "moduleId": "123",
  "patient_form_template_id": "999",
  "patient": {
    "email": "jane@example.com",
    "patient_booked_time": "2026-02-10T01:30:00Z"
  },
  "content": {
    "sections": [
      {
        "name": "Section Name",
        "questions": [
          {
            "name": "Question Label",
            "type": "text",
            "required": true,
            "answer": "Free text answer"
          }
        ]
      }
    ]
  }
}
```

Notes:
- `signature` questions are not allowed in `content`.
- Required questions must include valid answers. For radiobuttons, only one option may be selected.
- `selected: false` values in `checkboxes`/`radiobuttons` are stripped server-side before Cliniko submission.
- If an "other" option is selected, it must include a non-empty `other.value`.

Success response (HTTP 202):
```json
{
  "success": true,
  "message": "Patient form creation has been queued.",
  "queued": {
    "payload_key": "cliniko_pf_job_payload_...",
    "status": "queued"
  }
}
```

Error response (HTTP 400):
```json
{
  "success": false,
  "message": "Invalid request parameters.",
  "errors": [
    { "field": "patient.email", "label": "Email", "code": "invalid", "detail": "Email is invalid or missing." }
  ]
}
```

### POST /payments/charge (Stripe)
Charges Stripe and queues scheduling. Also handles zero-cost bookings (no Stripe token required when payment is not required).

Body (JSON):
- `moduleId` (required)
- `patient_form_template_id` (required)
- `stripeToken` (required if payment is required; must start with `tok_` or `pm_`)
- `patient` (required)
- `patient.first_name`, `patient.last_name`, `patient.email` (required)
- `patient.practitioner_id` (required, numeric Cliniko ID)
- `patient.medicare` (required, 9 digits)
- `patient.medicare_reference_number` (required, single digit 1-9)
- `patient.date_of_birth` (optional, `YYYY-MM-DD` if provided)
- `patient.appointment_start` (optional, ISO 8601 datetime if provided)
- `patient.appointment_date` (optional, `YYYY-MM-DD` if provided)
- `content` (required; validated to match Cliniko patient form structure)
- `signature_attachment_id` (optional)

Example request body:
```json
{
  "moduleId": "123",
  "patient_form_template_id": "999",
  "stripeToken": "tok_visa",
  "patient": {
    "first_name": "Jane",
    "last_name": "Doe",
    "email": "jane@example.com",
    "practitioner_id": "1547537765724333824",
    "medicare": "1234 56789",
    "medicare_reference_number": "1",
    "date_of_birth": "1992-02-23",
    "appointment_start": "2026-02-12T05:50:00Z"
  },
  "content": {
    "sections": []
  }
}
```

Success response:
```json
{
  "status": "success",
  "payment": {
    "id": "ch_...",
    "amount": 12500,
    "currency": "aud",
    "receipt_url": "https://...",
    "card_last4": "4242",
    "brand": "visa"
  },
  "scheduling": { "status": "queued" }
}
```

Notes:
- If the appointment type does not require payment, `stripeToken` can be omitted and the response will include a `null` payment id with amount `0`.
- `content` is accepted as-is; keep its structure aligned with the template.

### POST /tyrohealth/sdk-token
Returns a short-lived Tyro Health Partner SDK token.

Request body: none

Success response:
```json
{ "token": "..." }
```

### POST /tyrohealth/invoice
Returns pricing metadata for the Tyro Health SDK.

Body (JSON):
- `moduleId` (required)

Example request body:
```json
{
  "moduleId": "123"
}
```

Success response:
```json
{
  "success": true,
  "data": {
    "chargeAmount": "125.00",
    "invoiceReference": "Appointment Type Name",
    "providerNumber": "123456"
  }
}
```

### POST /tyrohealth/charge
Queues scheduling after a Tyro Health transaction.

Body (JSON):
- `moduleId` (required)
- `patient_form_template_id` (required)
- `tyroTransactionId` or `transactionId` (required when payment is required). This must be the Tyro SDK transaction `_id` returned from `renderCreateTransaction` on success, not the human-facing transaction number.
- `invoiceReference` (optional)
- `patient` (required)
- `content` (optional; accepted but not validated here)
- `signature_attachment_id` (optional)

Example request body:
```json
{
  "moduleId": "123",
  "patient_form_template_id": "999",
  "tyroTransactionId": "66b9f1a4c4b3f9d1e8a12345",
  "patient": {
    "first_name": "Jane",
    "last_name": "Doe",
    "email": "jane@example.com"
  },
  "content": {
    "sections": []
  }
}
```

Success response:
```json
{
  "status": "success",
  "payment": {
    "id": "txn_...",
    "amount": 12500,
    "currency": "aud",
    "receipt_url": null
  },
  "scheduling": { "status": "queued" }
}
```

Notes:
- If the appointment type does not require payment, `tyroTransactionId` can be omitted and the response will include a `null` payment id with amount `0`.
- `content` is accepted as-is; keep its structure aligned with the template.
- The backend verifies the transaction's approved/completed status, charged amount, invoice reference, and approved payment total before it marks the attempt as paid.

## Async Processing
The plugin uses Action Scheduler for background jobs.

Primary pattern:
- Frontend submits structured payload.
- Controller validates and persists payload metadata.
- Worker processes booking and patient form tasks.

If Action Scheduler is not available, WP-Cron is used as fallback.

## Security Notes
- API credentials are stored in WordPress options with capability checks.
- Inputs are sanitized/validated before processing.
- Widget output uses escaped attributes/content.
- Stripe secret key is never exposed in frontend payloads.
- Webhook signing secrets are stored server-side and encrypted when the plugin secret option helpers are available.
- Webhook payloads intentionally omit clinical form answers, Medicare data, card details, and access tokens.

## Troubleshooting

### Calendar not visible in custom form wizard
- Confirm appointment source is `custom_form`.
- Confirm scheduling mode is `calendar`.
- Confirm the wizard includes the `[data-appointment-selection]` block.

### Payment step does not open
- Confirm selected gateway is enabled in widget settings.
- Confirm final wizard action triggers gateway flow instead of direct form submit.
- Confirm only the selected gateway assets are loaded.

### Practitioner not populated
- Confirm practitioner endpoint is reachable from site context.
- Confirm appointment type is correctly configured.

## Changelog
See `CHANGELOG.md` for release history.

## Contributing
Pull requests are welcome. For major changes, open an issue first with:
- use case
- expected behavior
- implementation notes

## License
MIT
