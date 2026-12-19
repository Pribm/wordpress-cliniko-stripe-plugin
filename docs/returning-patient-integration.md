# Returning patient integration

The booking widget renders the returning-patient screen and runs the whole flow: email, six-digit code, appointment choices, and saved-details review. Your headless form only has to show itself and accept the saved details.

## Setup

1. In the booking widget, set **Form type** to headless and turn on **Content > Onboarding > Enable Returning Patient Access**.
2. Enter your form container's CSS class in **Headless container class to toggle**. The plugin hides that container while the screen is open.
3. Turn on **Use this page for returning patients** below **Appointment Type**, then publish the page.
4. Connect your form (below). The Elementor editor lists any setup step that is still missing.

Use one booking widget per page.

## Connect your form

Place this after the booking widget on the page:

```html
<script>
  window.ClinikoReturningPatient?.connect({
    applyDetails({ patient, sections }) {
      myForm.fill(patient, sections);
    },
    goToStart: () => myForm.goTo("first"),
    goToAppointment: () => myForm.goTo("calendar"),
  });
</script>
```

`ClinikoReturningPatient` is undefined when the screen is not on the page, for example when logged-in patients skip it. Keep the `?.`.

Every method is optional and may be async.

| Method | Called when | Without it |
| --- | --- | --- |
| `applyDetails({ patient, sections, appointment })` | The patient confirmed their saved details. Return `false` if you could not use them. | Details are written to `window.clinikoHeadlessPayload` and `es:headless:payload-updated` is dispatched. |
| `goToStart()` | A new patient continues to the form. | Your form is only shown. |
| `goToAppointment()` | Details are applied and the patient must choose a time (calendar mode). | Your form is only shown. |
| `openPayment()` | Details are applied and the widget uses the next available time. Return `false` if payment could not open. | The plugin's `#payment_form` is shown. |
| `closePayment()` / `isPaymentOpen()` | The patient goes back from payment to the review. | `#payment_form` is hidden or checked. |
| `show()` / `hide()` | The screen closes or opens. | Only the container class is toggled. |
| `setPatient(patch)` | The email typed on the screen should be carried into the form. | It is written to `window.clinikoHeadlessPayload`. |

`applyDetails` is required if your page defines `window.clinikoGetHeadlessPayload()`, because the plugin cannot write to a computed payload.

Saved appointment times are always cleared, so the patient must pick a new one. Consent answers are never carried over.

## Shared email addresses

Cliniko allows several patients to use one email address. The code is sent whenever the address matches a patient. If it belongs to more than one person, the screen then asks for first name, last name and date of birth (the `identity` stage) and only opens the matching patient's bookings. Case, accents, spaces and punctuation in names are ignored.

- The email contains the code but no booking links, because other people can read it.
- Records with the same name and date of birth are treated as one person.
- The date of birth is typed and shown as dd/mm/yyyy. The API receives `yyyy-mm-dd`.
- A record without a date of birth in Cliniko cannot be matched. The patient can still continue as a new booking.
- After 10 failed matches, the address must wait an hour.
- The older code request with `appointment_type_id` cannot ask who is booking. For a shared address it sends a note instead of a code or link, so saved details cannot be opened from it.

The code request replies the same way, and takes the same time, whether or not the email matched. Where PHP runs under FastCGI or LiteSpeed, the lookup and email happen after the reply is sent. Elsewhere every request is held to at least 3 seconds.

## Emails

Edit the wording and branding of the code, saved-link and shared-address emails in **Account Builders > Emails**, which has a live preview and can send you a test. To change them for one booking page, open the booking widget in Elementor, turn on **Use different emails on this page** in **Patient Emails**, and save the page. Blank fields keep the Account Builders wording. The screen sends its page ID with the code request; the wording itself is always read from the saved page.

## Control the screen

```js
ClinikoReturningPatient.open();      // Show the welcome screen again
ClinikoReturningPatient.close();     // Hide it and show your form
ClinikoReturningPatient.getStage();  // prompt, email, code, identity, choices, loading, preview or closed

document.addEventListener("es:returning-patient:stage", (event) => {
  console.log(event.detail.stage);   // Never contains patient details
});
```

## Existing integrations

Shells that define `window.ClinikoHeadlessBridge` keep working without changes. `connect()` takes priority when both are present. `window.onPatientRetrieveData` is still called for the `ready`, `prefillLoaded`, `beforeApply`, and `afterApply` phases.

If nothing is connected, the plugin waits up to 10 seconds for a bridge, uses the defaults above, and logs a console warning. Patients can always continue to the form.
