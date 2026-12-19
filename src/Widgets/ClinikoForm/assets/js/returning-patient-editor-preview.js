(function () {
  const rootSelector = "[data-es-hpr-widget][data-es-hpr-editor][data-es-hpr-container-class]";
  const configSelector = "[data-es-hpr-editor-container-class]";
  const hiddenTargets = new Map();
  let activeTargets = new Set();

  function syncConfiguredContainers() {
    const nextTargets = new Set();
    const configs = [];

    document.querySelectorAll(rootSelector).forEach((root) => {
      configs.push({
        className: String(root.dataset.esHprContainerClass || "").trim(),
        root,
      });
    });
    document.querySelectorAll(configSelector).forEach((config) => {
      configs.push({
        className: String(config.dataset.esHprEditorContainerClass || "").trim(),
        root: config,
      });
    });

    configs.forEach(({ className, root }) => {
      if (!className || /\s/.test(className)) return;

      Array.from(document.getElementsByClassName(className)).forEach((container) => {
        if (container === root || root.contains(container) || container.contains(root)) return;
        nextTargets.add(container);
      });
    });

    activeTargets.forEach((container) => {
      if (nextTargets.has(container) || !hiddenTargets.has(container)) return;
      const original = hiddenTargets.get(container);
      if (original.value) {
        container.style.setProperty("display", original.value, original.priority);
      } else {
        container.style.removeProperty("display");
      }
      hiddenTargets.delete(container);
    });

    nextTargets.forEach((container) => {
      if (!hiddenTargets.has(container)) {
        hiddenTargets.set(container, {
          value: container.style.getPropertyValue("display"),
          priority: container.style.getPropertyPriority("display"),
        });
      }
      container.style.setProperty("display", "none", "important");
    });

    activeTargets = nextTargets;
  }

  function start() {
    syncConfiguredContainers();

    if (!document.documentElement || !window.MutationObserver) return;
    const observer = new MutationObserver(syncConfiguredContainers);
    observer.observe(document.documentElement, {
      subtree: true,
      childList: true,
      attributes: true,
      attributeFilter: [
        "class",
        "data-es-hpr-container-class",
        "data-es-hpr-editor-container-class",
      ],
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start, { once: true });
  } else {
    start();
  }
})();
