"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const html = fs.readFileSync(path.join(__dirname, "../src/Widgets/ClinikoForm/templates/returning-patient-screen.phtml"), "utf8");
const script = new vm.Script(html.match(/<script>([\s\S]+)<\/script>/)[1]);
const tick = () => new Promise((resolve) => setImmediate(resolve));

function element() {
  const events = {};
  return {
    dataset: {}, children: [], value: "", hidden: true,
    classList: { add() {}, remove() {}, toggle() {}, contains: () => false },
    querySelector: () => null,
    querySelectorAll: () => [],
    contains: () => false,
    attributes: {},
    setAttribute(name, value) { this.attributes[name] = String(value); },
    getAttribute(name) { return this.attributes[name] ?? null; },
    hasAttribute(name) { return name in this.attributes; },
    getBoundingClientRect: () => ({ top: 0 }),
    addEventListener: (name, callback) => { events[name] = callback; },
    click: () => events.click(),
    append(...children) { this.children.push(...children); },
    appendChild(child) { this.append(child); },
    replaceChildren() { this.children = []; },
    get childElementCount() { return this.children.length; },
    checkValidity: () => true,
    focus() {},
  };
}

function screen({ type = "Telehealth", hash = "", prefill, setup } = {}) {
  const root = element();
  root.dataset.esHprPageId = type === "Telehealth" ? "102" : "101";
  const fields = new Map();
  const find = (name) => {
    if (!fields.has(name)) fields.set(name, element());
    return fields.get(name);
  };
  root.querySelector = (selector) => find(selector.slice(13, -1));
  // Buttons rendered inside the saved-details review.
  const previewFields = new Map();
  const preview = (name) => {
    if (!previewFields.has(name)) previewFields.set(name, element());
    return previewFields.get(name);
  };
  find("preview").querySelector = (selector) => {
    const name = selector.match(/^\[data-es-hpr-([\w-]+)\]$/)?.[1];
    return name ? preview(name) : null;
  };
  find("copy").textContent = JSON.stringify({
    welcome_title: "Welcome to booking", choices_title: "Choose a service", continue: "Keep {current_appointment_type}",
    rebook: "Rebook {appointment_type}", review_title: "Confirm your saved details",
  });
  const events = [];
  const listeners = {};
  const timers = [];
  const stages = [];
  const choice = { label: "Spontan", url: "https://example.test/spontan/#es_rebooking_token=verified" };
  const window = {
    location: new URL(`https://example.test/${type.toLowerCase()}/${hash}`),
    history: { replaceState: (_state, _title, url) => { window.location = new URL(url); } },
    requestAnimationFrame: (callback) => callback(),
    scrollY: 0,
    scrolls: [],
    scrollTo(options) { this.scrolls.push(options.top); this.scrollY = options.top; },
    getComputedStyle: () => ({ marginTop: "0px" }),
    setTimeout: (callback) => timers.push(callback),
    addEventListener: (event, callback) => { listeners[event] = callback; },
    formHandlerData: {
      module_name: type, patient_form_template_id: "6",
      submission_template: { content: { sections: [{ name: "Details", questions: [
        { name: "Current question", type: "text", required: true },
        { name: "New question", type: "text", required: true },
        { name: "Patient Consent", type: "checkboxes", answers: [{ value: "I agree" }] },
      ] }] } },
    },
    ClinikoHeadlessBridge: {
      hideShell: () => events.push(["hide"]),
      showShell: () => events.push(["show"]),
      goToFirstStep: async () => events.push(["continue"]),
      setPatientAnswers() {},
    },
    ClinikoPatientHistoryAccess: {
      config: { rebooking_hash_key: "es_rebooking_token" },
      getToken: () => "",
      setChallengeToken() {},
      requestRebookingCode: async (email) => {
        events.push(["request", email]);
        return { response: { ok: true }, result: { ok: true, challenge_token: "challenge" } };
      },
      verifyCode: async (email, code, challenge) => {
        events.push(["verify", email, code, challenge]);
        return { response: { ok: true }, result: { ok: true, choices: [choice] } };
      },
      loadRebookingPrefill: async (token, pageId) => {
        events.push(["prefill", token, pageId]);
        return { response: { ok: true }, result: { ok: true, data: prefill } };
      },
    },
    onPatientRetrieveData: (event) => { if (event.phase === "prefillLoaded") events.push(["loaded", JSON.stringify(event.data)]); },
  };
  const document = {
    readyState: "complete",
    createElement: element,
    getElementById: () => null,
    documentElement: null,
    getElementsByClassName: () => [],
    addEventListener() {},
    dispatchEvent: (event) => { if (event.type === "es:returning-patient:stage") stages.push(event.detail.stage); },
    querySelectorAll: (selector) => selector.includes("data-es-hpr-widget") ? [root] : [{}],
  };
  class CustomEvent { constructor(name, options = {}) { this.type = name; this.detail = options.detail; } }
  setup?.(window, events);
  // Advance only the screen's clock so a ten-second wait finishes immediately.
  const clock = { now: Date.now() };
  const FakeDate = class extends Date { static now() { return clock.now; } };
  const quiet = { ...console, warn() {}, error() {} };
  script.runInNewContext({ window, document, URL, URLSearchParams, CustomEvent, Date: FakeDate, console: quiet });
  const advance = async (seconds) => {
    for (let i = 0; i < seconds; i++) {
      clock.now += 1000;
      timers.splice(0).forEach((callback) => callback());
      await tick();
    }
  };
  return { root, window, find, events, choice, listeners, stages, advance, preview };
}

(async () => {
  const origin = screen();
  await tick();
  assert.equal(origin.find("title").textContent, "Welcome to booking");
  // The patient scrolled 600px down the page; the screen starts at the top of the page.
  origin.window.scrollY = 600;
  origin.root.getBoundingClientRect = () => ({ top: -origin.window.scrollY });
  origin.find("no").click();
  assert.deepEqual(origin.window.scrolls, [0], "a new step starts at the top of the screen");
  origin.find("email").value = "patient@example.test";
  origin.find("send").click();
  await tick();
  assert.equal(origin.root.dataset.esHprStage, "code");
  origin.find("code").value = "123456";
  origin.find("verify").click();
  await tick();
  assert.equal(origin.root.dataset.esHprStage, "choices");
  assert.equal(origin.find("choices").children[0].href, origin.choice.url);
  assert.equal(origin.find("choices").children[0].getAttribute("aria-label"), "Rebook Spontan");
  assert.equal(origin.find("choices").children[0].children[0].textContent, "Spontan");
  assert.equal(origin.find("continue").textContent, "Keep Telehealth");
  origin.find("continue").click();
  assert.equal(origin.root.hidden, true);
  assert.equal(origin.window.location.pathname, "/telehealth/");
  assert.deepEqual(origin.events.slice(-2), [["show"], ["continue"]]);

  const prefill = {
    latest_form: { patient_form_template_id: "6" },
    prefill: { patient: {}, content: { sections: [{ name: "Details", questions: [
      { name: "Current question", type: "text", answer: "Saved answer" },
      { name: "Old question", type: "text", answer: "Old answer" },
      { name: "Patient Consent", type: "checkboxes", answers: [{ value: "I agree", selected: true }] },
    ] }] } },
  };
  const target = screen({ type: "Spontan", hash: "#es_rebooking_token=verified", prefill });
  await tick();
  assert.equal(target.window.location.hash, "");
  assert.equal(target.root.dataset.esHprStage, "preview");
  assert.deepEqual(target.events.find(([event]) => event === "prefill"), ["prefill", "verified", "101"]);
  const loaded = JSON.parse(target.events.find(([event]) => event === "loaded")[1]);
  assert.equal(loaded.latest_form, null);
  const questions = loaded.prefill.content.sections[0].questions;
  assert.deepEqual(questions.map((question) => question.name), ["Current question", "New question", "Patient Consent"]);
  assert.equal(questions[0].answer, "Saved answer");
  assert.equal(questions[1].answer, "");
  assert.equal(questions[2].answers[0].selected, false);

  const samePage = screen({ type: "Spontan", prefill });
  await tick();
  samePage.window.location.hash = "es_rebooking_token=verified";
  samePage.listeners.hashchange();
  await tick();
  assert.equal(samePage.root.dataset.esHprStage, "preview");
  assert.equal(samePage.window.location.hash, "");
  // A missing booking shell must not keep a new patient from the form.
  const unconnected = screen({ setup: (window) => { delete window.ClinikoHeadlessBridge; } });
  await tick();
  unconnected.find("yes").click();
  assert.equal(unconnected.root.hidden, true);
  await unconnected.advance(12);
  assert.equal(unconnected.root.hidden, true);
  assert.deepEqual(unconnected.stages, ["prompt", "closed"]);

  // A refused resend keeps the code the patient already received.
  const resend = screen();
  await tick();
  resend.find("no").click();
  resend.find("email").value = "patient@example.test";
  resend.find("send").click();
  await tick();
  assert.equal(resend.find("resend").disabled, true);
  await resend.advance(30);
  assert.equal(resend.find("resend").disabled, false);
  resend.window.ClinikoPatientHistoryAccess.requestRebookingCode = async () => ({
    response: { ok: false, status: 429 }, result: { message: "Use the most recent one" },
  });
  resend.find("back-to-email").click();
  resend.find("send").click();
  await tick();
  assert.equal(resend.root.dataset.esHprStage, "code");
  resend.find("code").value = "123456";
  resend.find("verify").click();
  await tick();
  assert.deepEqual(resend.events.filter(([event]) => event === "verify").at(-1), ["verify", "patient@example.test", "123456", "challenge"]);

  // A shared email asks who is booking and sends the same code with the answer.
  const shared = screen();
  await tick();
  const answers = [
    [true, 200, { ok: true, identity_required: true, choices: [] }],
    [false, 403, { ok: false, reason: "identity_mismatch", message: "No match" }],
    [true, 200, { ok: true, choices: [shared.choice] }],
  ];
  const sent = [];
  shared.window.ClinikoPatientHistoryAccess.verifyCode = async (...args) => {
    sent.push(args);
    const [ok, status, result] = answers.shift();
    return { response: { ok, status }, result };
  };
  shared.find("no").click();
  shared.find("email").value = "family@example.test";
  shared.find("send").click();
  await tick();
  shared.find("code").value = "123456";
  shared.find("verify").click();
  await tick();
  assert.equal(shared.root.dataset.esHprStage, "identity");
  shared.find("identity-confirm").click();
  await tick();
  assert.equal(sent.length, 1);
  shared.find("first-name").value = " Ana ";
  shared.find("last-name").value = "Test";
  shared.find("birth-date").value = "31/02/2012";
  shared.find("identity-confirm").click();
  await tick();
  assert.equal(sent.length, 1, "An impossible date must not be sent");
  shared.find("birth-date").value = "09/03/2012";
  shared.find("identity-confirm").click();
  await tick();
  assert.equal(shared.root.dataset.esHprStage, "identity");
  shared.find("identity-confirm").click();
  await tick();
  assert.deepEqual(JSON.parse(JSON.stringify(sent.at(-1))), ["family@example.test", "123456", "challenge",
    { first_name: "Ana", last_name: "Test", date_of_birth: "2012-03-09" }]);
  assert.equal(shared.root.dataset.esHprStage, "choices");
  assert.equal(shared.find("birth-date").value, "");

  // A temporary failure offers a retry with the same one-time link token.
  let failures = 1;
  const retry = screen({ type: "Spontan", hash: "#es_rebooking_token=verified", prefill, setup: (window) => {
    const load = window.ClinikoPatientHistoryAccess.loadRebookingPrefill;
    window.ClinikoPatientHistoryAccess.loadRebookingPrefill = (...args) =>
      failures-- > 0 ? Promise.resolve({ response: { ok: false, status: 503 }, result: {} }) : load(...args);
  } });
  await tick();
  assert.equal(retry.root.dataset.esHprStage, "email");
  retry.find("status").children[0].children[1].click();
  await tick();
  assert.equal(retry.root.dataset.esHprStage, "preview");

  // connect() works without a bridge and receives the confirmed details.
  for (const [mode, expected] of [["calendar", "appointment"], ["next_available", "payment"]]) {
    const calls = [];
    const connected = screen({ type: "Spontan", hash: "#es_rebooking_token=verified",
      prefill: { prefill: { patient: { first_name: "Ana", appointment_start: "2026-01-01" }, content: { sections: [] } } },
      setup: (window) => {
        delete window.ClinikoHeadlessBridge;
        window.formHandlerData.appointment_time_selection = mode;
        window.formHandlerData.submission_template.content.sections = [];
      } });
    connected.window.ClinikoReturningPatient.connect({
      show: () => calls.push("show"), hide: () => calls.push("hide"),
      applyDetails: async ({ patient }) => { calls.push(`details:${patient.first_name}:${patient.appointment_start}`); },
      goToAppointment: () => { calls.push("appointment"); },
      openPayment: () => { calls.push("payment"); },
    });
    await tick();
    assert.equal(connected.window.ClinikoReturningPatient.getStage(), "preview");
    calls.length = 0;
    connected.preview("update").click();
    await tick();
    assert.deepEqual(calls, ["details:Ana:", "show", expected]);
    assert.equal(connected.window.ClinikoReturningPatient.getStage(), "closed");
    connected.window.ClinikoReturningPatient.open();
    assert.equal(connected.root.hidden, false);
  }
  console.log("Returning patient screen tests passed.");
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
