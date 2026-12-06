/* =========================
   Projekte aus projekte.json (Seiten-Root)
   Felder: titel, beschreibung, link (Pflicht); bild, bild_alt, anzeigen (optional, false blendet aus)
   Benötigt aus main.js: SITE_BASE
========================= */
(function () {
  "use strict";

  const HAS_SCHEME = /^[a-z][a-z0-9+.-]*:/i;
  const HTTP_LINK = /^https?:\/\//i;

  const list = document.querySelector("[data-pj-list]");
  const empty = document.querySelector("[data-pj-empty]");
  const emptyText = document.querySelector("[data-pj-empty-text]");
  if (!list || !empty) return;

  /* Pfade wie "/projekte/x/" relativ zur Seiten-Basis auflösen (Domain-Root und GitHub-Vorschau) */
  function resolveLink(value) {
    const link = String(value || "").trim();
    if (!link || link.startsWith("//")) return null;
    if (HAS_SCHEME.test(link)) return HTTP_LINK.test(link) ? link : null;
    return new URL(link.replace(/^\/+/, ""), SITE_BASE).href;
  }

  function isValid(pj) {
    return (
      pj &&
      pj.anzeigen !== false &&
      typeof pj.titel === "string" &&
      pj.titel.trim() &&
      resolveLink(pj.link)
    );
  }

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }

  function renderCard(pj) {
    const href = resolveLink(pj.link);
    const card = el("article", "pillar ev-card ev-card--linked pj-card");

    const bild = resolveLink(pj.bild);
    if (bild) {
      /* Klick aufs Bild läuft über das Karten-Overlay */
      const img = el("img", "ev-card__img");
      img.src = bild;
      img.alt = typeof pj.bild_alt === "string" && pj.bild_alt.trim()
        ? pj.bild_alt.trim()
        : `${pj.titel} – Projekt von HappINess e. V. in Ingolstadt`;
      img.loading = "lazy";
      img.decoding = "async";
      const frame = el("div", "ev-card__imglink");
      frame.append(img);
      card.append(frame);
    }

    const name = el("h2", "ev-card__name");
    const titleLink = el("a", "ev-card__link", pj.titel.trim());
    titleLink.href = href;
    name.append(titleLink);
    card.append(name);

    if (typeof pj.beschreibung === "string" && pj.beschreibung.trim()) {
      card.append(el("p", "ev-card__sub", pj.beschreibung.trim()));
    }

    const cta = el("a", "btn btn-primary ev-card__cta", "Mehr erfahren");
    cta.href = href;
    cta.setAttribute("aria-label", `Mehr erfahren: ${pj.titel.trim()}`);
    card.append(cta);

    const item = el("li");
    item.append(card);
    return item;
  }

  function showEmpty(message) {
    if (message && emptyText) emptyText.textContent = message;
    list.hidden = true;
    empty.hidden = false;
  }

  async function init() {
    try {
      const res = await fetch(new URL("projekte.json", SITE_BASE), { cache: "no-cache" });
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      const data = await res.json();
      if (!Array.isArray(data)) throw new Error("projekte.json ist keine Liste");

      const projects = data.filter(isValid);
      if (!projects.length) return showEmpty();

      list.replaceChildren(...projects.map(renderCard));
      list.hidden = false;
      empty.hidden = true;
    } catch (err) {
      console.error("Projekte konnten nicht geladen werden:", err);
      showEmpty("Die Projekte konnten gerade nicht geladen werden. Bitte versuche es später noch einmal.");
    }
  }

  init();
})();
