/* =========================
   Have a Break – Have a Çay: nach dem Veranstaltungstag Hinweis zeigen
   und Anmeldung ausblenden. Benötigt aus main.js: berlinToday()
========================= */
(function () {
  "use strict";

  const EVENT_DATE = "2026-12-18";
  if (berlinToday() <= EVENT_DATE) return;

  const past = document.querySelector("[data-cay-past]");
  const signup = document.querySelector("[data-cay-signup]");
  if (past) past.hidden = false;
  if (signup) signup.hidden = true;
})();
