/* =========================
   Bildungsprogramm: Sprachumschalter für den Flyer (Tabs, Pfeiltasten/Home/End)
========================= */
(() => {
  const tablist = document.querySelector("[data-bp-tabs]");
  if (!tablist) return;
  const tabs = Array.from(tablist.querySelectorAll("[role='tab']"));

  const select = (tab, focus) => {
    tabs.forEach((t) => {
      const active = t === tab;
      t.setAttribute("aria-selected", String(active));
      t.tabIndex = active ? 0 : -1;
      const panel = document.getElementById(t.getAttribute("aria-controls"));
      if (panel) panel.hidden = !active;
    });
    if (focus) tab.focus();
  };

  tabs.forEach((tab, i) => {
    tab.addEventListener("click", () => select(tab, false));
    tab.addEventListener("keydown", (e) => {
      const keys = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 };
      if (!(e.key in keys)) return;
      e.preventDefault();
      select(tabs[(keys[e.key] + tabs.length) % tabs.length], true);
    });
  });
})();
