## [2.3.0] - 2026-12-15

### Added
- Custom booking widgets can optionally create an initial Cliniko patient case, link it to the new appointment, and attach guest-uploaded files to both the patient and case. The setting supports regular and headless form submissions.
- Template imports detect localhost, loopback IPv4, and loopback IPv6 URLs anywhere in imported data, including redirects and embedded HTML, CSS, and JavaScript. Administrators can replace them before saving while preserving URL paths, queries, and fragments.

### Changed
- Patient form templates are served from the cache immediately; stale structures remain available during a background refresh. The widget reports whether its form structure came from Cliniko, the fresh cache, or the stale cache.
- Headless form initialization publishes readiness and cache-source information so custom integrations can use prepared data without repeatedly checking for it.

## [Unreleased]

## [2.4.2] - 2026-12-21

### Fixed
- Improved the returning-patient screen on mobile with better card sizing, touch targets, loading placement, and scroll positioning between steps.

## [2.4.1] - 2026-12-19

### Fixed
- Updated GrumPHP to the maintained 2.25+ release line so Composer can resolve it without allowing the vulnerable 1.x version.

### Changed
- Updated GitHub Actions checkout steps to v7 to use the supported Node.js 24 runtime.

## [2.4.0] - 2026-12-19

### Security
- Verification codes can no longer be guessed past the three-attempt limit by rewriting the code token. Tokens are only accepted exactly as issued, and failed attempts are counted per issued code.
- The patient access code request replies the same way whether or not the email belongs to a patient or has a booking of that type, so it cannot be used to find out who is a patient.
- Code requests no longer take longer when the email matches. The code token is issued before any lookup, and the lookup and email run after the reply under FastCGI or LiteSpeed. Other servers hold every request to at least 3 seconds.
- The older code request (with `appointment_type_id`) no longer sends a code or secure link to an email shared by several patients. It sends a note explaining that saved details cannot be opened from a shared address.
- The old signed patient access token format is no longer accepted. Only encrypted tokens are valid.
- Rate limits treat each IPv6 /64 network as one visitor, so changing addresses within a network does not bypass them.

### Fixed
- Returning patients whose email address is shared by several Cliniko records now receive their code. They confirm their first name, last name and date of birth, and only the matching patient's bookings are opened.
- A new booking only reuses a Cliniko record with the same email, full name and date of birth. Records without a date of birth can still be reused. If the recorded dates of birth differ, for example a child booking under a parent's email and name, a new patient record is created.
- The returning-patient screen always shows dates of birth as dd/mm/yyyy.

### Changed
- The saved-details review is a single card. Nested boxes, gradients, shadows and badges were removed, sections are divided by lines, and repeated headings were dropped.
- Bookings no longer fail with "Too many requests" because of other patients on the same network, booking-progress polling, or price quotes. Payment and finalize requests are limited per booking, and rate-limit windows now reset after 10 minutes instead of being extended by continued traffic.
- The returning-patient screen no longer blocks a booking when the headless form is slow or not connected. A code stays usable after going back or after a refused resend, and temporary loading failures offer a retry.
- Returning patients can request a booking code even when others on the same network recently did. Codes are limited to 5 per email address every 10 minutes, with a wider limit per network, and the message says how long to wait.
- Public rate limits are skipped when the WordPress environment type is `local` or `development`, matching the managed API.
- The managed API limits each signed-in patient separately instead of sharing one budget across every user of an app.
- Requests rejected by Cliniko's rate limit are retried after it resets, with a longer wait for booking steps. Failed availability lookups are no longer cached or shown as "no availability".
- The calendar endpoint now honors its `refresh` parameter, and available times no longer reappear from a second cache after a booking.

### Added
- Account Builders > Emails has three new tabs for the returning-patient emails: the verification code (with its book-again buttons), the saved booking link, and the shared email notice. Each has editable wording, shared branding, a live preview, and a "Save and send me a test" button. The code and secure links are always included.
- The booking widget has a Patient Emails section to change that wording and branding for one page. The settings are saved with the page; code requests only send the page ID.
- `ClinikoReturningPatient.connect()` connects a custom headless form to the returning-patient screen. Every method is optional, and existing `ClinikoHeadlessBridge` shells keep working. See `docs/returning-patient-integration.md`.
- The Elementor editor lists missing returning-patient setup steps, and patients can request a new code from the verification step.
- `WP_CLINIKO_TRUSTED_PROXIES` (wp-config.php) identifies the real visitor IP behind a CDN or proxy, and the `cliniko_public_rate_limit` filter adjusts public limits.

## [2.2.0] - 2026-11-26
### Added
- Added configurable return pricing to the Elementor booking widget. A form answer can select a dedicated appointment type when it matches the patient's Cliniko booking history.
- Guests can qualify for return pricing when their email, first name, last name, and date of birth match a single active patient record.

### Changed
- The booking form checks the price before checkout, and the server validates the quote before payment. Successful bookings record eligible answers for future return pricing.

### Fixed
- Patient access code and verification responses now prevent caching.

## [2.1.2] - 2026-10-29
### Fixed
- Active Stripe booking attempts now use PaymentIntents linked to a reused or created Stripe Customer, with the patient's name, contact details, and address recorded on the Customer.

## [2.1.1] - 2026-10-13
### Fixed
- Corrected patient creation payloads to send street address lines as `address_1`, `address_2`, and `address_3`, as required by Cliniko.

## [2.1.0] - 2026-10-02
### Added
- Added a Template Builder Import / Export screen for moving patient forms, onboarding flows, booking forms and aliases, dashboard modules, component styles, redirects, email templates, and custom-code bundles between sites using a versioned JSON file.
- Template imports support merge and confirmed replace modes, enforce administrator permissions and nonces, accept only whitelisted Template Builder options, and exclude credentials, patient data, account settings, and uploaded-font references.

## [2.0.0] - 2026-10-01
### Added
- Added an Ultimate Member-backed patient-account system with Cliniko matching/creation, one-time email verification, configurable patient roles, pending-review handling, strict login protection, and Nextend Social Login compatibility.
- Added public patient-verification pages with configurable redirects and optional automatic verification/login through a fresh, non-persistent WordPress session.
- Added patient portal builders and shortcodes for profile editing, onboarding, appointment dashboards/details, patient-form history and submission, attachments, communications, unread counts, appointment counts, and patient variables.
- Added guest, authenticated-patient, and renewal booking-form shortcodes with saved booking aliases, server-resolved patient identity, optional patient-details review, calendar/practitioner controls, Stripe or Tyro Health payment selection, and custom-code bundles.
- Added protected patient REST APIs for profile and email changes, appointments, attachments, communications, patient linking, and authenticated booking preflight.
- Added encrypted, patient-scoped dashboard caching for profile, appointment, attachment, communication, and patient-form reads, with versioned mutation-driven invalidation.
- Added secure account-closure confirmation and receipt workflows with editable branded email templates and a final signed-in confirmation step.
- Added an accessible global Cliniko connection notice for shortcode API failures and browser offline state.
- Added reusable admin components, shortcode styling controls, expanded responsive booking-form styling, and configurable progress indicators.
- Added an in-plugin User Guide and a machine-readable OpenAPI document at `docs/openapi.yaml`.

### Changed
- Reorganised the admin experience into API Credentials, Patient Accounts, Template Builder, Patient Booking Forms, Tools, Debug, and User Guide sections.
- Split public, patient-link, authenticated-patient, and authenticated-booking routes into dedicated route registrars backed by explicit authorization policies.
- Reorganised DTOs into appointment, form, patient, payment, and settings namespaces and added Composer classmap discovery for DTO hydration.
- Expanded patient custom-field support for current Cliniko definitions, choice options, stale-field removal, conditional onboarding fields, and safer submission payloads.
- Updated the Elementor booking widget to support authenticated patient booking without serialising patient details into the page, and disabled save-on-exit storage for authenticated flows.
- Expanded the booking wizard with responsive layouts, configurable navigation states, patient-detail review, gateway-specific state handling, and file modification-time asset cache busting.
- Improved Cliniko model pagination and booking-attempt handling for authenticated patients, existing appointments, renewal flows, and cache invalidation.

### Security
- Patient access now requires a configured role, a verified encrypted Cliniko link, a resolvable patient, and route-specific nonces/policies.
- Linked accounts are suspended only after two consecutive live Cliniko `404` responses; transient failures do not revoke access, and restored verified patients can recover access safely.
- Attachment uploads validate ownership, use TLS verification, restrict supported actions, and archive Cliniko resources instead of deleting clinical records.
- Email-change and account-closure operations use expiring tokens, attempt limits, same-user checks, and session revocation where appropriate.

### Fixed
- Corrected PHPStan type contracts for debug settings, dashboard columns, custom-code bundles, redirects, and WordPress bootstrap constants.
- Prevented stale or archived Cliniko custom fields from breaking unrelated patient updates.
- Improved patient-form history pagination, communication read state, protected-page redirects, and Nextend/Ultimate Member redirect compatibility.

### Upgrade Notes
- Ultimate Member is now a required plugin dependency. Version 2.0.0 will not initialise its patient-account and booking features until Ultimate Member is active.
- Review the new **Cliniko + Stripe &rarr; Patient Accounts** settings, configure the patient role and verification page, and test registration/login in a private browser before enabling the portal in production.
- The former flat admin modules and DTO layout have been replaced by the new settings, builder, route, authorization, and domain DTO structure.

## [1.6.16] - 2026-08-24
### Changed
- Headless calendar and available-time requests now bypass browser and frontend response caches, and their REST endpoints explicitly return no-store headers.

### Fixed
- Booking preflight now validates Cliniko appointment timestamps using the clinic timezone and compares equivalent appointment instants, preventing valid morning slots from being checked against the previous UTC date.

## [1.6.15] - 2026-06-30
### Added
- Added per-widget custom-form webhooks for `booking.preflighted`, `payment.verified`, `booking.completed`, and `booking.failed` events.
- Added server-side webhook signing, encrypted/generated signing secret storage, retry scheduling, and privacy-filtered webhook payloads.

### Changed
- Public booking requests now prompt the bundled Action Scheduler async runner after immediate jobs are enqueued, reducing delay before booking and webhook workers run.
- Custom-form booking attempts now remember the matched Elementor webhook context so later payment and booking events use the same widget configuration.

### Fixed
- Cliniko patient-form create and attach requests no longer send `email_to_patient_on_completion` unless the field is explicitly set, avoiding Cliniko rejections for unsupported payload fields.

## [1.6.14] - 2026-06-10
### Changed
- Tightened Cliniko DTO and model hydration to normalize linked resources, nullable fields, and response payloads.
- Updated helper, client, and stub types to keep the booking and payment flows aligned with PHPStan.

## [1.6.13] - 2026-06-05
### Fixed
- Cliniko, Stripe secret, and Tyro admin API keys are now encrypted at rest in `wp_options` instead of being stored as plaintext.

## [1.6.12] - 2026-06-04
### Fixed
- Tyro payment confirmation now uses the SDK transaction `_id` instead of the human-facing transaction number, which prevents verifier 422s for invalid Mongo IDs.
- Tyro payment verification now uses a transaction DTO and requires matching approved/completed status, invoice reference, charged amount, and approved payment total before marking an attempt paid.

## [1.6.11] - 2026-05-19
### Fixed
- Booking-attempt Stripe charges now strip additional Medicare and custom-field payload data before metadata is sent to Stripe.

## [1.6.10] - 2026-05-19
### Fixed
- Removed the cached-page request token gate from public booking routes so stale page caches and headless frontends no longer fail with `Invalid or expired booking token`.
- Public booking and availability requests now rely on the existing same-origin and route-specific checks only.

## [1.6.9] - 2026-05-12
### Added
- Headless custom patient fields can now be configured in the Cliniko form widget, with inferred payload paths, optional advanced Cliniko mapping, and pre-submit validation.

### Changed
- Booking preflight and scheduling now carry custom field values through to Cliniko patient payloads.
- Medicare validation now follows the shell UI branch selection and supports the `medicare_mode` and legacy `has_medicare` payload shapes.

### Fixed
- Headless submissions now fail fast when custom patient fields are invalid instead of sending malformed payloads to Cliniko.

## [1.6.7] - 2026-04-16
### Changed
- Custom-form appointment selection now sits after patient details, and returning-patient checkout now opens the shared calendar step before payment when calendar selection is enabled.
- Medicare capture now keeps the 10-digit card formatted as `xxxx xxxxx x` while storing the IRN separately across the headless and widget flows.

### Fixed
- Returning-patient and booking payloads now preserve the same appointment-state contract when handing off between the retrieval widget and the shell calendar.

## [1.6.6] - 2026-04-15
### Changed
- Returning-patient lookup now treats the latest matching Cliniko booking as eligible without requiring the appointment start time to be in the past.

### Fixed
- Patient-access request failures no longer depend on local timezone timing for future bookings when the latest matching booking should be selected.

## [1.6.5] - 2026-04-07
### Added
- Admin Debug screen with passive observability for plugin REST requests, outbound HTTP calls, Cliniko client usage, mail outcomes, and fatal errors.
- Encrypted request-lookup cache for returning-patient access, keyed by email + appointment type and refreshed on reuse within the verification-code TTL window.

### Changed
- Returning-patient access emails now include both the 6-digit code and a secure magic-link option.
- `POST /wp-json/v2/patient-access/request` now uses a narrower Cliniko lookup path for cold requests: patient by email, then latest matching booking by patient id + appointment type.
- `GET /wp-json/v2/patient-access/latest` now reuses cached patient prefill data when available, reducing the number of follow-up Cliniko reads after code verification.
- Returning-patient widget copy now reflects the new email behavior in the shipped custom-form frontend.

### Fixed
- Patient-access request failures now return explicit frontend errors when no patient record or no matching completed booking exists, instead of a generic success-style response.
- Cliniko HTTP client now uses an explicit timeout for outbound requests.

## [1.6.4] - 2026-04-01
### Added
- Secure returning-patient access for custom-form widgets, including emailed 6-digit verification codes and short-lived patient access tokens.
- New patient-access routes under `v2`:
  - `POST /wp-json/v2/patient-access/request`
  - `POST /wp-json/v2/patient-access/verify`
  - `GET /wp-json/v2/patient-access/request-status`
  - `POST /wp-json/v2/patient-access/request-complete`
  - `GET /wp-json/v2/patient-access/appointments`
  - `GET /wp-json/v2/patient-access/appointments/{booking_id}/prefill`
  - `GET /wp-json/v2/patient-access/latest`
- Widget controls to enable returning-patient access, place it around a specific question, and limit how many completed appointments are offered for retrieval.

### Changed
- Custom-form frontend now supports a standalone returning-patient gate with verification, latest-prefill loading, and handoff into the live booking flow.
- Public request guarding now separates patient-access request validation from patient-access read validation with dedicated token handling.

## [1.6.3] - 2026-03-16
### Added
- Headless runtime helpers `updateFormtemplate(templateId)`/`updateFormTemplate(templateId)` and `updateAppointmentType(appointmentTypeId, updatePaymentStep = true)` to swap Cliniko form/template context without reloading the page.
- New guarded read endpoints for dynamic headless updates:
  - `GET /wp-json/v1/appointment-type`
  - `GET /wp-json/v1/patient-form-template`
- `window.clinikoResetTyroAttempt()` to safely reset Tyro attempt state when appointment/payment context changes at runtime.

### Changed
- Widget localization now exposes `appointment_type_url` and `patient_form_template_url` so headless helpers can fetch fresh backend data directly.
- Headless docs now include dynamic-update helpers and request-token guarded API usage guidance.

## [1.6.2] - 2026-03-10
### Fixed
- Custom-form payment progress now stays monotonic while the booking-attempt status polling catches up with payment and finalize updates.
- Stripe and Tyro payment overlays now reuse and reset shared loader state correctly, avoiding backward progress jumps during checkout.

## [1.6.1] - 2026-03-10
### Fixed
- Cleaned up PHPStan/GrumPHP issues across DTOs, request guarding, Cliniko workers, and booking helpers so the repository passes the current pre-commit static-analysis hook again.
- Tightened minor type handling in admin and Cliniko client code without changing booking behavior.

## [1.6.0] - 2026-03-10
### Added
- Backend-owned booking-attempt flow with dedicated preflight, payment confirmation, finalize, and status endpoints.
- Draft patient-form creation during preflight, plus abandoned-attempt cleanup for orphan Cliniko records.
- Public request and attempt token guards for booking reads/writes, with same-origin checks and rate limiting.
- Live Cliniko integration coverage for the new booking-attempt flow and new request-guard/booking-attempt test coverage.

### Changed
- Custom-form Stripe and Tyro flows now preflight, verify payment, and finalize booking through the booking-attempt pipeline instead of relying on the legacy async scheduling path.
- Widget/frontend assets now use the plugin release version for cache busting.
- Headless/custom-form feedback now polls booking status and surfaces staged progress during booking completion.
- Headless/test-shell support now mirrors the new booking-attempt contract and request-token protected read endpoints.

### Fixed
- Patient-form attach failures no longer report success when the appointment exists but the Cliniko form was not linked.
- Optional free-text answers are normalized before Cliniko submission so empty values do not trigger Cliniko validation failures.
- Conditional hidden answers are cleared from headless submission state to prevent stale payload data.
- Preflight error responses now expose structured Cliniko validation details without dumping raw HTML error pages to the frontend.

## [1.5.4] - 2026-02-13
### Changed
- Calendar month/day availability summary now always comes directly from Cliniko API (backend summary transient path removed).
- Calendar-related endpoints now resolve practitioner fallback and availability with live Cliniko reads; practitioners endpoint now supports `refresh=1` to bypass practitioner cache.
- Admin cache clear in Tools now removes both `cliniko_api_*` and legacy `cliniko_cal_sum_*` transients (including timeout entries).
- Calendar frontend in `form-handler.js` now uses request dedupe, short-lived in-memory cache, and sliding prefetch for current + next month.
- `save-on-exit.js` is now enqueued/localized only when `save_on_exit` is enabled (and not headless), preventing unused script injection.
- Medicare mask updated to 9 digits (`0000 00000`) to match current validation rules.

### Fixed
- Strengthened payload validation for appointment submissions (numeric Cliniko IDs, stricter patient/date/time/contact checks).
- Improved patient/content normalization before submit to keep payloads consistent across form UI and headless flows.

## [1.5.3] - 2026-02-12
### Fixed
- Added backend payload sanitization for `radiobuttons` and `checkboxes` so `answers[].selected = false` is stripped before payload validation/dispatch.
- Applied the sanitizer across all form intake routes:
  - `POST /wp-json/v1/send-patient-form`
  - `POST /wp-json/v1/payments/charge`
  - `POST /wp-json/v1/tyrohealth/charge`
- Prevented Cliniko API validation failures caused by explicitly sending `selected: false` for non-selected options.

## [1.5.2] - 2026-02-10
### Added
- Headless custom form mode to expose Cliniko template JSON and a submission-ready payload skeleton.
- Headless calendar helpers for practitioners, calendar grid, and available times (plus time grouping utilities).
- Widget controls for Cliniko API cache TTL and manual cache refresh.
- Expanded headless documentation with payload schema and API reference details.

### Changed
- Headless submissions now read `window.clinikoHeadlessPayload` or `window.clinikoGetHeadlessPayload()` when no form UI is present.
- Stripe headless flow initializes when the payment form becomes visible.
- Tyro Health submission falls back to headless payload data when DOM fields are not present.

## [1.5.1] - 2026-02-09
### Changed
- Cliniko form rendering now reuses preloaded template sections to avoid duplicate API fetches.
- External widget assets (Toastify, IMask, input masks, multistep/unstyled CSS) are emitted only once per page to reduce redundant downloads.
- Payment charge endpoint now validates payload early and returns 422 on invalid requests before any payment attempt.
- Appointment request validation now supports optional content-section validation (used for payment precheck flow).

## [1.5.0] - 2026-02-06
### Added
- Custom-form calendar scheduling flow for paid bookings (Stripe and Tyro Health), including available-time selection from Cliniko.
- Monthly appointment calendar rendering with practitioner-aware availability and day-level slot grouping (Morning, Afternoon, Evening).
- Backend availability integration using the project architecture pattern (DTO/Model/Controller) for available-times/calendar endpoints.
- Practitioner selection support in custom-form flow, driven from frontend selection while keeping credentials server-side.
- Unstyled form fallback styles for calendar/times so scheduling UI remains usable without Elementor styling.

### Changed
- Appointment scheduling UX updated to show calendar and times panel as first-class booking steps in custom-form flows.
- Calendar navigation and loading states improved (month navigation, loading transitions, disabled non-available days).
- Theming alignment improved so calendar/buttons can inherit Elementor global colors while preserving period marker colors.
- Scheduling worker flow kept asynchronous, with booking/form-link behavior aligned to attendee-based linking requirements.

### Fixed
- Payment-gateway asset loading now respects selected gateway in custom form:
  - Stripe selected: only Stripe assets/flow loaded.
  - Tyro Health selected: only Tyro Health assets/flow loaded.
- Resolved mixed gateway injection scenarios where Tyro scripts could load on Stripe configuration.
- Fixed custom-form patient form creation/linking path to use attendee-aware linking when attaching forms to appointments.
- Improved booking/form time consistency handling in custom scheduling flow.

## [1.4.3] - 2026-02-02
### Added
- Cliniko embed flow now collects patient address details (Address Line 1/2, City, State, Post Code) on the patient step.

## [1.4.1] - 2025-11-29
### Added
- **Attendee Model + DTO:** introduced `Attendee` model and `AttendeeDTO` to represent Cliniko attendees with linked resources (booking, patient, patient case, invoices, patient forms) and standard getters/lazy-loading patterns.
- **Booking → Attendees Relation:** added `Booking::getAttendees()` to fetch and cache the booking’s linked attendees collection from Cliniko (`booking.attendees.links.self`), returning an array of `Attendee` models.

### Changed
- **Required answer validation now supports “Other”:** `checkboxes` and `radiobuttons` questions now treat `question.other.selected=true` as a valid selection (in addition to `answers[].selected`).

### Fixed
- **False “At least one option must be selected” errors:** required questions no longer fail validation when the only selected choice is the “Other” option.
- **“Other” value enforcement:** when “Other” is selected, the validator now requires a non-empty `other.value` and returns a clear field path error (`content.sections.X.questions.Y.other.value`).
- **Radiobutton consistency:** `radiobuttons` now enforce a single selection across both standard answers and “Other”.

### Upgrade Notes
1. If your frontend sends “Other” selections, ensure it includes:
   - `other.enabled = true`
   - `other.selected = true`
   - `other.value = "..."` (non-empty)
2. (Optional) Align schema docs: your payload uses `answers[].value` (not `answers[].label`). Consider adding `content.sections[].questions[].answers[].value` to `expectedSchema()` for clearer error metadata.
3. When linking Patient Forms to an attendee, ensure `attendee_id` is the **Attendee ID** (not the Patient ID). This may require creating/fetching the attendee after the booking exists before creating the patient form.


## [1.3.4] - 2025-10-30
### Added
- **Smart Form Restore:** pressing “Continue” in the restore banner now **restores all saved inputs, signature data, and jumps directly to the last step** where the user left off.  
- **Automatic Step Navigation:** introduced step restoration logic compatible with existing multistep navigation (`showStep()` or fallback to manual display).  
- **`restoreform` CustomEvent:** dispatched after restore, allowing other scripts to hook into post-restore actions (e.g., analytics, UI updates).

### Changed
- Refactored `applyValues()` to avoid forcibly hiding/showing steps and instead rely on the form’s native navigation logic.  
- Simplified restore behavior for improved consistency with manual step transitions and navigation button states.

### Fixed
- Form restore previously filled fields but didn’t navigate to the last saved step — now it restores both data and state seamlessly.  
- Minor sync issues between restored step index and progress indicator resolved.

### Upgrade Notes
1. The restore flow will now **auto-jump** to the last saved step on pressing “Continue.”  
2. Custom step managers can listen to:  
   ```js
   document.addEventListener("restoreform", e => {
     console.log("Restored step:", e.detail.step);
   });


## [1.3.3] - 2025-10-29
### Added
- Settings: **Cliniko App Name** and **Cliniko Shard (Region)** with sanitization and inline guidance (derive both from your embed URL).
- Credentials helpers:  
  `Credentials::getAppName()`, `Credentials::getShard()`, `Credentials::getApiBase()`, `Credentials::getEmbedHost()`.
- Multistep form logic: when Cliniko embed is configured, **Patient** becomes the **penultimate** step and the **Cliniko iframe** is always the **final** step. If embed isn’t configured, **Patient** is the final step.
- Frontend: `submitBookingForm(...)` now supports **iframe mode**, switching endpoint and payload automatically.
- Frontend (iframe mode): **`patient_booked_time`** is now **required** and merged into the `patient` object.
- Robust `postMessage` listeners for `cliniko-bookings-resize:*` and `cliniko-bookings-page:*` events.
- Action Scheduler bundled and bootstrapped (with graceful **WP-Cron fallback** when unavailable).

### Changed
- **Shard-aware Cliniko API**: “Connect to Cliniko” now targets `https://api.<shard>.cliniko.com/v1/...` (removed hardcoded `au4`).
- Improved admin copy and status messages during the connect flow.

### Fixed
- Prevented rendering the Cliniko embed step when configuration is incomplete (app name/shard/business/practitioner/appointment type).
- Extra escaping/sanitization for attributes in the multistep form.
- More reliable first-step controls after returning from iframe navigation.

### Upgrade Notes
1. Go to **Settings → API Credentials** and set **Cliniko App Name** (e.g., `lorem-ipsum`) and **Cliniko Shard** (e.g., `au4`). Save.
2. Click **Connect to Cliniko** to load Businesses (now shard-aware).
3. In the frontend, when using the iframe confirmation flow, call:
   - `submitBookingForm(/* token */ null, /* errorEl */ null, /* isClinikoIframe */ true, { patientBookedTime: new Date().toISOString() })`.

---

## [1.3.2] - 2025-10-xx
- Internal improvements and minor fixes.

---

## [1.3.1] - 2025-10-xx
- Internal improvements and minor fixes.

---

## [1.3.0] - 2025-10-xx
- Initial public release of the 1.3 series.

---

## [1.2.8] - 2025-09-02

### Added
- **Exit & Draft Save System** for patient forms:
  - Automatically saves appointment progress (all answers + step index) into `localStorage`.
  - Patient-friendly **exit modal** when leaving mid-form:
    - Options: *Stay on this page*, *Leave without saving*, *Save & Leave*.
  - **Restore bar** displayed at the top of the form if a saved draft exists, with *Continue* or *Start Over* actions.
- **Unique draft keys per form/page**:
  - Each booking page (e.g. `/book/erectile-disfunction`, `/prescriptions`) maintains its own independent draft state.
- **Stripe integration awareness**:
  - Draft save/leave modal is skipped when patient completes final payment.
  - Draft is automatically cleared after successful payment and booking confirmation.

### Changed
- **Toasts**:
  - Unified with the existing `showToast()` helper.
  - Language adapted to be more patient-friendly (avoids technical terms like *draft*):
    - On restore: *“Your appointment form has been restored. You can continue where you left off.”*
    - On auto-save: *“Don’t worry, your appointment details will be saved automatically if you leave.”*
    - On submit: *“We’ve saved your appointment details while confirming your booking.”*
- **Navigation guard**:
  - In-form links now trigger the save/leave modal before navigation.
  - Browser refresh/close now triggers silent auto-save (no intrusive prompts).

### Internal
- Introduced versioned storage key schema: `clinikoFormProgress:v9:{pathname}`.
- Exposed `window.currentStep` globally for use across scripts.
- Preserves and restores **signature pad** input during draft restore.
- Hardened event binding to prevent duplicate observers in Stripe and exit-save logic.


## [1.2.4] - 2025-08-24

### Added
- **NotificationService**:
  - Centralized handling of success/failure emails
  - Prevents duplicates via transient lock
  - Supports Elementor-driven templates with placeholder substitution
- **Elementor widget controls**:
  - `send_email_on_success` / `send_email_on_failure` toggles
  - `success_email_template` / `failure_email_template` raw HTML inputs
  - Templates synced to WordPress options via new `ElementorTemplateSync`
- **Success toast style** on frontend:
  - Green checkmark icon, light green background
  - Distinguishable from error toast (red)

### Changed
- **ClinikoSchedulingWorker**:
  - Now delegates notifications to `NotificationService`
  - Success flow triggers confirmation email if enabled
  - Failure flow triggers refund + failure email if enabled
  - Removed inline `wp_mail` duplication in worker

### Internal
- Improved maintainability by decoupling email logic from worker
- Elementor template sync ensures admin edits persist to runtime options
- Unified toast helper supports both success and error styling


## [1.2.3] - 2025-08-21

### Added
- **Standardized error format** across backend:
  - Each error now contains `field`, `label`, `code`, `detail`
  - Easier to map to frontend fields and show friendly messages
- **Frontend error rendering**:
  - Errors are displayed as a styled `<ul>` list under the payment form
  - Each message is prefixed with the field label for clarity
- **Medicare validation rules**:
  - Medicare number must contain **exactly 10 digits**
  - Medicare reference number must be **a single digit between 1–9**

### Changed
- **ClinikoController**:
  - Now returns consistent error responses (`errors[]` array) for validation, API, and server exceptions
  - Validation errors return `422`, API/server issues return `500`
- **Stripe initialization**:
  - Refactored to singleton (`getStripe()`) to avoid multiple initializations
  - Payment button handler is attached only once (`paymentHandlerAttached` guard)
- **Multi-step form validation (`isCurrentStepValid`)**:
  - Added checks for Medicare fields (digit count & range)
  - Improved error messages for phone, postcode, and Medicare
- **Frontend feedback**:
  - Inline error messages styled in red
  - Borders reset automatically when user corrects the field

### Internal
- Unified backend and frontend error handling to use the same data contract
- Reduced duplication of Stripe initialization code
- Improved maintainability by centralizing validation logic both server- and client-side


## [1.2.2] - 2025-08-20

### Changed
- **PatientForm model refactor** for consistency and static analysis compliance:
  - `create()` now always returns a `PatientForm` or throws an `ApiException` (never `null`)
  - `delete()` now returns `void` and throws on failure instead of returning `true`
  - Improved error handling in `create()` and `update()` (guards against empty API responses)
  - Stricter type hints and docblocks added across methods
  - Cleaned up unused imports and redundant null checks

### Internal
- Aligns with the ongoing refactor of models and code abstraction
- PHPStan warnings removed by ensuring clear contracts in return types
- Safe handling of linked entity fetches with stronger defensive coding

## [1.1.6] - 2025-10-04

### Added
- New **Tools & Maintenance** page in the WordPress admin panel (`wp-cliniko-tools`)
- **Clear API Cache** button to purge all Cliniko GET request transients
- **Connectivity Test** for Cliniko and Stripe APIs with feedback display
- **Trigger Data Sync** tool to manually sync appointment types from Cliniko
- **System Info Display** section to show:
  - Site URL, Home URL
  - WordPress and PHP versions
  - Active theme and server software
  - Memory limit, execution time
  - Cliniko/Stripe key status and plugin version

### Changed
- Layout improvements to the Tools page:
  - Admin notices are clearer and styled
  - Maintenance actions grouped in a visual container
  - System info organized into a striped table for better readability

### Internal
- Created `App\Admin\Modules\Tools` module with proper hook registration
- Reused `CachedClientDecorator` logic and `AppointmentType::sync()` for backend utilities


## [1.1.5] - 2025-10-03

### Added
- Custom validation for patient fields:
  - Phone number: only accepts valid Australian numbers (minimum 10 digits after +61)
  - Postcode: must be exactly 4 digits
  - Email: format validation
- Visual feedback for invalid fields:
  - Red border and inline error message below the field
  - Styles are automatically removed when the user starts typing again

### Changed
- Improved "Back" button behavior: now properly centered and only shown when applicable

## [1.1.4] - 2025-10-02

### Added
- Toastify.js integration to replace native alert popups with subtle Material-like toast notifications
- Custom `showToast()` helper with theme-based styling and inline SVG icon
- Validation listeners to reset field outlines/borders when user starts typing or selecting

### Changed
- Required checkbox groups now display a red outline if no options are selected
- Improved UX: error messages are now unobtrusive and styled, without interrupting flow
- `isCurrentStepValid()` now handles grouped checkboxes, radios, and general field validation in a more modular way

### Fixed
- Prevented "false" output from appearing when conditionally adding `data-required-group` attribute
- Fixed issue where validation errors didn't clear styling when user corrected the field

## [1.1.3] - 2025-07-16

### Added
- Support for icons in multi-step form buttons (prev/next), with position and spacing control
- Elementor controls to manage button icons visually

### Changed
- Reorganized all widgets into structured `src/Widgets` folder
- Default button styles now inherit primary theme color

### Fixed
- Avoided PHP warning from `esc_attr()` when handling Dimensions arrays
- Improved flexibility and maintainability of inline styles and template logic

## [1.1.2] - 2025-07-14

### Added
- Styled error message display below payment form (instead of alert)
- Graceful fallback if Stripe fails to initialize.

### Changed
- All backend and frontend errors now properly hide the loading overlay
- Improved user feedback for booking errors from backend or Stripe

### Fixed
- Loader would not hide on token or submission failures
- Alerts were replaced with inline error messages for better user experience

## [1.1.1] - 2025-07-14

### Added

- **Custom Button Class**: Added control to assign dynamic CSS classes to the booking button.
- **Hover Slide Effect**: Enabled optional right-to-left hover background transition using Elementor global colors (`--e-global-color-primary` → `--e-global-color-secondary`).
- **Improved Flexibility**: Users can now apply custom animations, Tailwind classes, or raw CSS using the dynamic class feature.

### Internal

- Updated button HTML in `render.phtml` to support dynamic class injection.
- Added CSS guidance and usage examples for hover transitions based on global variables.


## [1.1.0] - 2025-07-14

### Added

- **New Widget**: Created `Cliniko: Appointment Type Card` Elementor widget.
  - Dynamically fetches Appointment Types from Cliniko.
  - Includes custom icon, description, price, and booking button.
  - Fully customizable layout and styles via Elementor controls.
- **Price Position Control**: Allow price label positioning (top-left, top-right, bottom-left, bottom-right).
- **Button Icon Toggle**: Toggle to show/hide icon inside the booking button.
- **Button Text Alignment**: Responsive alignment control for the button text (left, center, right).
- **Card Height Control**: Define fixed, percentage, or viewport height for uniform layout.

### Changed

- **Default Paddings**:
  - Card: `20px` on all sides
  - Button: `12px` vertical, `20px` horizontal
- **Button Styling**:
  - Default background: theme’s primary color (via `var(--e-global-color-primary)`)
  - Default text color: white (`#fff`)
  - Rounded corners (8px radius)
- **SVG Icon Support**:
  - Added `svg` selectors to support custom uploaded icons with color and sizing controls

### Performance

- **Client Caching**:
  - Introduced `CachedClientDecorator` using WordPress `transient` API
  - Transparent caching of all GET requests to Cliniko API
  - TTL configurable (default 5 minutes)
  - Helper `cliniko_client($withCache)` to switch between cached and raw clients
- **Editor Mode Optimization**:
  - In Elementor editor, data is loaded from cache via `get_transient()` to prevent unnecessary API calls

### Internal

- Moved widget rendering into `.phtml` template
- Organized controls into logical sections (Content, Layout, Style, Typography)
- Namespaced widget under `App\Widgets\AppointmentTypeCard`
- Updated widget `get_title()` and `get_name()` to clearly identify it as a **Cliniko** integration
- Default link for button set to `#` to prevent errors when left blank
