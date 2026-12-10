"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const html = fs.readFileSync(path.join(__dirname, "../returningPatientCustomCode.html"), "utf8");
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
    setAttribute() {},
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

function screen({ type = "Telehealth", hash = "", prefill } = {}) {
  const root = element();
  root.dataset.esHprPageId = type === "Telehealth" ? "102" : "101";
  const fields = new Map();
  const find = (name) => {
    if (!fields.has(name)) fields.set(name, element());
    return fields.get(name);
  };
  root.querySelector = (selector) => find(selector.slice(13, -1));
  find("copy").textContent = JSON.stringify({
    welcome_title: "Welcome to booking", choices_title: "Choose a service", continue: "Keep {current_appointment_type}",
    rebook: "Rebook {appointment_type}", review_title: "Confirm your saved details",
  });
  const events = [];
  const listeners = {};
  const choice = { label: "Spontan", url: "https://example.test/spontan/#es_rebooking_token=verified" };
  const window = {
    location: new URL(`https://example.test/${type.toLowerCase()}/${hash}`),
    history: { replaceState: (_state, _title, url) => { window.location = new URL(url); } },
    requestAnimationFrame: (callback) => callback(),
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
    addEventListener() {},
    querySelectorAll: (selector) => selector.includes("data-es-hpr-widget") ? [root] : [{}],
  };
  script.runInNewContext({ window, document, URL, URLSearchParams, console });
  return { root, window, find, events, choice, listeners };
}

(async () => {
  const origin = screen();
  await tick();
  assert.equal(origin.find("title").textContent, "Welcome to booking");
  origin.find("no").click();
  origin.find("email").value = "patient@example.test";
  origin.find("send").click();
  await tick();
  assert.equal(origin.root.dataset.esHprStage, "code");
  origin.find("code").value = "123456";
  origin.find("verify").click();
  await tick();
  assert.equal(origin.root.dataset.esHprStage, "choices");
  assert.equal(origin.find("choices").children[0].href, origin.choice.url);
  assert.equal(origin.find("choices").children[0].textContent, "Rebook Spontan");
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
  console.log("Returning patient screen tests passed.");
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
