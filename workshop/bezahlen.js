/* =========================
   Zahlungsseite: PayPal-Buttons (JS SDK) bzw. Test-Zahlung im Dry-Run.
   Betrag kommt nie aus dem Browser: create-order.php rechnet ihn selbst.
========================= */
(() => {
  const box = document.querySelector("[data-ws-pay]");
  if (!box) return;

  const msg = box.querySelector("[data-ws-pay-msg]");
  const buttons = box.querySelector("[data-ws-paypal-buttons]");
  const link = { id: box.dataset.id, t: box.dataset.t };

  function show(text, isError) {
    msg.textContent = text;
    msg.hidden = false;
    msg.classList.toggle("is-error", Boolean(isError));
  }

  async function post(url, data) {
    const res = await fetch(url, {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify(data),
      credentials: "same-origin",
    });
    let body = {};
    try {
      body = await res.json();
    } catch {
      body = {};
    }
    return { ok: res.ok, body };
  }

  async function createOrder() {
    const { ok, body } = await post("create-order.php", link);
    if (!ok || !body.orderID) {
      throw new Error(body.message || "Die Zahlung konnte nicht gestartet werden.");
    }
    return body.orderID;
  }

  /** @returns {Promise<"done"|"restart"|"failed">} */
  async function capture(orderID) {
    show("Zahlung wird bestätigt …");
    const { body } = await post("capture-order.php", { ...link, orderID });
    if (body.ok && body.redirect) {
      window.location.assign(body.redirect);
      return "done";
    }
    if (body.restart) {
      show(body.message || "Die Zahlungsquelle wurde abgelehnt. Bitte wähle eine andere.", true);
      return "restart";
    }
    show(body.message || "Die Zahlung konnte nicht bestätigt werden. Bitte melde dich bei uns.", true);
    return "failed";
  }

  function initPaypal() {
    if (!window.paypal || typeof window.paypal.Buttons !== "function") {
      show("PayPal konnte nicht geladen werden. Bitte lade die Seite neu oder versuche es später erneut.", true);
      return;
    }
    window.paypal
      .Buttons({
        style: { layout: "vertical", shape: "pill", label: "pay" },
        createOrder: () => createOrder(),
        onApprove: async (data, actions) => {
          const result = await capture(data.orderID);
          if (result === "restart") return actions.restart();
          return undefined;
        },
        onCancel: () => {
          show("Zahlung abgebrochen. Du kannst es jederzeit erneut versuchen – deine Anmeldung bleibt gespeichert.", true);
        },
        onError: (err) => {
          console.error("PayPal:", err);
          show((err && err.message) || "Bei der Zahlung ist ein Fehler aufgetreten. Bitte versuche es erneut.", true);
        },
      })
      .render(buttons)
      .catch((err) => {
        console.error("PayPal-Buttons:", err);
        show("PayPal konnte nicht geladen werden. Bitte versuche es später erneut.", true);
      });
  }

  function initMock() {
    const button = box.querySelector("[data-ws-mock-pay]");
    if (!button) return;
    button.addEventListener("click", async () => {
      button.disabled = true;
      try {
        const orderID = await createOrder();
        const result = await capture(orderID);
        if (result !== "done") button.disabled = false;
      } catch (err) {
        show(err.message, true);
        button.disabled = false;
      }
    });
  }

  if (box.dataset.mode === "mock") {
    initMock();
  } else {
    initPaypal();
  }
})();
