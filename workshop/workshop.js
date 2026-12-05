/* =========================
   Workshop-Seite: Preis nach Datum, Anmeldestatus, Flyer, Formular, Zahlungsart
   Der Server (status.php) hat Vorrang; ohne PHP (z. B. GitHub-Vorschau)
   rechnet die Seite mit denselben Daten selbst.
========================= */
(() => {
  const WORKSHOP = {
    priceEarly: 139.5,
    priceRegular: 155,
    earlyUntil: "2026-12-13", // einschließlich
    closeFrom: "2026-12-24", // ab diesem Tag geschlossen
    maxUploadBytes: 10 * 1024 * 1024,
  };

  const $ = (sel) => document.querySelector(sel);

  function berlinToday() {
    // en-CA liefert YYYY-MM-DD
    return new Intl.DateTimeFormat("en-CA", {
      timeZone: "Europe/Berlin",
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
    }).format(new Date());
  }

  function euro(amount) {
    return (
      amount.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + " €"
    );
  }

  function formatDate(iso) {
    const [y, m, d] = iso.split("-");
    return `${d}.${m}.${y}`;
  }

  function localStatus() {
    const today = berlinToday();
    const isEarly = today <= WORKSHOP.earlyUntil;
    return {
      state: today >= WORKSHOP.closeFrom ? "closed" : "open",
      tariff: isEarly ? "frueh" : "regulaer",
      price: isEarly ? WORKSHOP.priceEarly : WORKSHOP.priceRegular,
      price_regular: WORKSHOP.priceRegular,
      early_until: WORKSHOP.earlyUntil,
      flyer: null, // unbekannt -> per Bild-Test prüfen
    };
  }

  async function fetchStatus() {
    try {
      const res = await fetch("status.php", { cache: "no-store" });
      if (!res.ok) return null;
      const type = res.headers.get("content-type") || "";
      if (!type.includes("application/json")) return null;
      const data = await res.json();
      return data && ["open", "full", "closed"].includes(data.state) ? data : null;
    } catch {
      return null;
    }
  }

  function renderPrice(status) {
    const priceEl = $("[data-ws-price]");
    const noteEl = $("[data-ws-price-note]");
    if (!priceEl || !noteEl) return;

    priceEl.textContent = euro(status.price);
    if (status.tariff === "frueh") {
      noteEl.innerHTML = `<strong>10&nbsp;% Frühbucherrabatt bei Anmeldung bis <span class="nowrap">${formatDate(status.early_until)}</span></strong> – danach <span class="nowrap">${euro(status.price_regular)}</span>`;
    } else {
      noteEl.textContent = "Regulärer Preis";
    }
  }

  function renderState(state) {
    if (state === "open") return;
    const closed = $("[data-ws-closed]");
    const open = $("[data-ws-open]");
    const cta = $("[data-ws-cta]");
    if (!closed || !open) return;

    const full = state === "full";
    $("[data-ws-closed-title]").textContent = full ? "Ausgebucht" : "Anmeldung geschlossen";
    $("[data-ws-closed-text]").textContent = full
      ? "Leider sind alle Plätze für den Workshop vergeben."
      : "Die Online-Anmeldung für den Workshop ist geschlossen.";
    closed.hidden = false;
    open.hidden = true;
    if (cta) {
      cta.textContent = full ? "Ausgebucht" : "Anmeldung geschlossen";
    }
  }

  function showFlyer(known) {
    const figure = $("[data-ws-flyer]");
    const img = figure && figure.querySelector("img[data-src]");
    if (!img || known === false) return;

    img.addEventListener("load", () => {
      figure.hidden = false;
    }, { once: true });
    img.addEventListener("error", () => figure.remove(), { once: true });
    img.src = img.dataset.src;
  }

  function initForm() {
    const form = $("[data-ws-form]");
    if (!form) return;

    form.querySelectorAll('input[type="file"]').forEach((input) => {
      input.addEventListener("change", () => {
        const file = input.files && input.files[0];
        input.setCustomValidity(
          file && file.size > WORKSHOP.maxUploadBytes ? "Die Datei ist größer als 10 MB." : ""
        );
        input.reportValidity();
      });
    });

    form.addEventListener("submit", (event) => {
      if (!form.checkValidity()) return;
      const button = form.querySelector("[data-ws-submit]");
      if (button.disabled) {
        event.preventDefault(); // Doppelklick: nicht zweimal absenden
        return;
      }
      button.disabled = true;
      button.textContent = "Wird gesendet …";
    });

    // Zurück-Navigation aus dem Cache: Button wieder freigeben
    window.addEventListener("pageshow", () => {
      const button = form.querySelector("[data-ws-submit]");
      button.disabled = false;
      button.textContent = "Verbindlich anmelden";
    });
  }

  /** PayPal nur anbieten, wenn der Server es meldet; sonst Überweisung vorauswählen */
  function renderPayment(paypalAvailable) {
    const option = $("[data-ws-pay-paypal]");
    const transfer = $("[data-ws-pay-transfer]");
    if (!option || !transfer) return;
    const radio = option.querySelector("input");
    option.hidden = !paypalAvailable;
    radio.disabled = !paypalAvailable;
    if (!paypalAvailable) {
      radio.checked = false;
      transfer.checked = true;
    }
  }

  async function init() {
    initForm();
    const local = localStatus();
    renderPrice(local);
    renderState(local.state);

    const server = await fetchStatus();
    const status = server || local;
    renderPrice(status);
    renderState(status.state);
    showFlyer(server ? Boolean(server.flyer) : null);
    renderPayment(Boolean(server && server.paypal));
  }

  init();
})();
