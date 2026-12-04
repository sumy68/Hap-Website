/* =========================
   Veranstaltungen aus veranstaltungen.json (Seiten-Root)
   Benötigt aus main.js: SITE_BASE, berlinToday()
========================= */
(function () {
  "use strict";

  const ISO_DATE = /^\d{4}-\d{2}-\d{2}$/;
  const HAS_SCHEME = /^[a-z][a-z0-9+.-]*:/i;
  const HTTP_LINK = /^https?:\/\//i;
  const NBSP = " ";

  const list = document.querySelector("[data-ev-list]");
  const empty = document.querySelector("[data-ev-empty]");
  const emptyText = document.querySelector("[data-ev-empty-text]");
  if (!list || !empty) return;

  /* Kein Umbruch in Preisen, Uhrzeiten und PLZ + Ort */
  function keepTogether(text) {
    return String(text)
      .replace(/(\d) (€|Uhr)/g, `$1${NBSP}$2`)
      .replace(/(\d{5}) (?=\S)/g, `$1${NBSP}`)
      .replace(/ ([–-]) (?=\d)/g, `${NBSP}$1${NBSP}`)
      .replace(/(str\.|straße|Str\.) (?=\d)/g, `$1${NBSP}`)
      .replace(/ · /g, `${NBSP}· `);
  }

  function dateParts(iso) {
    const [y, m, d] = iso.split("-").map(Number);
    const date = new Date(Date.UTC(y, m - 1, d, 12));
    const fmt = (opts) =>
      new Intl.DateTimeFormat("de-DE", { timeZone: "UTC", ...opts }).format(date);
    return {
      day: String(d),
      monthYear: fmt({ month: "long", year: "numeric" }),
      weekday: fmt({ weekday: "long" }),
      label: fmt({ weekday: "long", day: "numeric", month: "long", year: "numeric" }),
    };
  }

  /* Pfade wie "/workshop/" relativ zur Seiten-Basis auflösen (Domain-Root und GitHub-Vorschau) */
  function resolveLink(value) {
    const link = String(value || "").trim();
    if (!link || link.startsWith("//")) return null;
    if (HAS_SCHEME.test(link)) return HTTP_LINK.test(link) ? link : null;
    return new URL(link.replace(/^\/+/, ""), SITE_BASE).href;
  }

  function isValid(ev) {
    return ev && typeof ev.titel === "string" && ev.titel.trim() && ISO_DATE.test(ev.datum || "");
  }

  function isUpcoming(ev, today) {
    const until = ISO_DATE.test(ev.anzeigen_bis || "") ? ev.anzeigen_bis : ev.datum;
    return today <= until;
  }

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }

  function metaRow(label, value) {
    if (!value) return null;
    const row = el("div");
    row.append(el("dt", "", label), el("dd", "", keepTogether(value)));
    return row;
  }

  function renderCard(ev) {
    const parts = dateParts(ev.datum);
    const card = el("article", "pillar ev-card");

    const bild = resolveLink(ev.bild);
    if (bild) {
      const img = el("img", "ev-card__img");
      img.src = bild;
      img.alt = `${ev.titel} – Veranstaltung von HappINess e. V. in Ingolstadt`;
      img.loading = "lazy";
      img.decoding = "async";
      card.append(img);
    }

    const date = el("p", "ev-date");
    const time = el("time");
    time.dateTime = ev.datum;
    time.setAttribute("aria-label", parts.label);
    const rest = el("span", "ev-date__rest");
    rest.append(parts.monthYear, el("br"), parts.weekday);
    time.append(el("span", "ev-date__day", parts.day), rest);
    date.append(time);
    card.append(date, el("h3", "ev-card__name", ev.titel));
    if (ev.untertitel) card.append(el("p", "ev-card__sub", ev.untertitel));

    const meta = el("dl", "ev-meta");
    [
      metaRow("Uhrzeit", ev.uhrzeit),
      metaRow("Ort", ev.ort),
      metaRow("Referent", ev.referent),
      metaRow("Preis", ev.preis_text),
    ]
      .filter(Boolean)
      .forEach((row) => meta.append(row));
    card.append(meta);

    const href = resolveLink(ev.link);
    if (href) {
      const cta = el("a", "btn btn-primary ev-card__cta", "Details und Anmeldung");
      cta.href = href;
      cta.setAttribute("aria-label", `Details und Anmeldung: ${ev.titel}`);
      card.append(cta);
    }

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
      const res = await fetch(new URL("veranstaltungen.json", SITE_BASE), { cache: "no-cache" });
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      const data = await res.json();
      if (!Array.isArray(data)) throw new Error("veranstaltungen.json ist keine Liste");

      const today = berlinToday();
      const upcoming = data
        .filter(isValid)
        .filter((ev) => isUpcoming(ev, today))
        .sort((a, b) => a.datum.localeCompare(b.datum));

      if (!upcoming.length) return showEmpty();

      list.replaceChildren(...upcoming.map(renderCard));
      list.hidden = false;
      empty.hidden = true;
    } catch (err) {
      console.error("Veranstaltungen konnten nicht geladen werden:", err);
      showEmpty("Die Termine konnten gerade nicht geladen werden. Bitte versuche es später noch einmal.");
    }
  }

  init();
})();
