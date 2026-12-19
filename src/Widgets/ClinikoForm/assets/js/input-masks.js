const clinikoInputMasks = new Map([
  ["patient[phone]", "0000 000 000"],
  ["patient[post_code]", "0000"],
  ["patient[medicare]", "0000 00000 0"],
  ["patient[medicare_reference_number]", "0"],
]);
const clinikoMaskedInputs = new WeakSet();

document.addEventListener("focusin", async ({ target }) => {
  if (target.tagName !== "INPUT" || clinikoMaskedInputs.has(target)) return;
  const mask = clinikoInputMasks.get(target.name);
  if (!mask) return;

  clinikoMaskedInputs.add(target);
  try {
    if (typeof window.IMask !== "function") {
      await loadClinikoFormScript("https://unpkg.com/imask");
    }
    if (target.isConnected) window.IMask(target, { mask });
  } catch (error) {
    clinikoMaskedInputs.delete(target);
    console.error("Could not load the Cliniko input masks:", error);
  }
});
