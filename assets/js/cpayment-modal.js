(function () {
  "use strict";

  if (window.CPaymentWPModalLoaded) return;
  window.CPaymentWPModalLoaded = true;

  var cfg = window.CPayUCConfig || {};
  var apiOrigin = (cfg.apiOrigin || "https://cpayment.app").replace(/\/+$/, "");
  var activeOverlay = null;
  var activeReturnUrl = "";

  function closeOverlay() {
    if (!activeOverlay) return;
    if (activeOverlay.parentNode) {
      activeOverlay.parentNode.removeChild(activeOverlay);
    }
    activeOverlay = null;
    activeReturnUrl = "";
    document.body.style.overflow = "";
  }

  function openModalFrame(embedUrl, returnUrl) {
    closeOverlay();
    activeReturnUrl = returnUrl || "";

    var overlay = document.createElement("div");
    overlay.className = "cpay-uc-overlay";
    overlay.setAttribute("role", "dialog");
    overlay.setAttribute("aria-modal", "true");

    var container = document.createElement("div");
    container.className = "cpay-uc-modal-shell";

    var closeBtn = document.createElement("button");
    closeBtn.type = "button";
    closeBtn.className = "cpay-uc-modal-close";
    closeBtn.setAttribute("aria-label", cfg.i18nClose || "Close");
    closeBtn.innerHTML = "&times;";
    closeBtn.addEventListener("click", closeOverlay);

    var frame = document.createElement("iframe");
    frame.className = "cpay-uc-modal-iframe";
    frame.src = embedUrl;
    frame.setAttribute("allow", "clipboard-write; payment");

    container.appendChild(closeBtn);
    container.appendChild(frame);
    overlay.appendChild(container);

    overlay.addEventListener("click", function (ev) {
      if (ev.target === overlay) closeOverlay();
    });

    document.body.appendChild(overlay);
    document.body.style.overflow = "hidden";
    activeOverlay = overlay;
  }

  window.CPaymentWPOpenModal = openModalFrame;

  window.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && activeOverlay) {
      closeOverlay();
    }
  });

  window.addEventListener("message", function (event) {
    if (!activeOverlay) return;
    if (apiOrigin && event.origin !== apiOrigin) return;
    var msg = event.data;
    if (!msg || typeof msg !== "object") return;

    if (msg.type === "cpayment:close") {
      closeOverlay();
    } else if (msg.type === "cpayment:paid") {
      var target = activeReturnUrl;
      setTimeout(function () {
        closeOverlay();
        if (target) {
          window.location.href = target;
        } else {
          window.location.reload();
        }
      }, 900);
    }
  });

  // 1. Auto-open modal when redirected from an adapter in 'modal' checkout mode
  document.addEventListener("DOMContentLoaded", function () {
    var autoNode = document.getElementById("cpay-uc-auto-modal");
    if (autoNode) {
      var embedUrl = autoNode.getAttribute("data-embed-url");
      var returnUrl = autoNode.getAttribute("data-return-url") || "";
      if (embedUrl && embedUrl.indexOf(apiOrigin + "/") === 0) {
        if (window.history && window.history.replaceState) {
          var clean = new URL(window.location.href);
          clean.searchParams.delete("cpay_modal_url");
          clean.searchParams.delete("cpay_return");
          window.history.replaceState({}, document.title, clean.toString());
        }
        openModalFrame(embedUrl, returnUrl);
      }
    }
  });

  // 2. Delegated click handler for [cpayment_button], [cpayment_paywall], [cpayment_link] & .cpayment-trigger
  document.addEventListener("click", function (e) {
    var sessionBtn = e.target.closest ? e.target.closest(".cpay-uc-session-trigger") : null;
    if (sessionBtn) {
      e.preventDefault();
      if (sessionBtn.disabled) return;
      var spec = sessionBtn.getAttribute("data-cpay-spec");
      var mode = sessionBtn.getAttribute("data-cpay-mode") || cfg.defaultMode || "modal";
      var originalLabel = sessionBtn.textContent;
      sessionBtn.disabled = true;
      sessionBtn.textContent = cfg.i18nLoading || "Opening checkout...";

      fetch(cfg.sessionUrl, {
        method: "POST",
        credentials: "same-origin",
        headers: {
          "Content-Type": "application/json",
          "X-WP-Nonce": cfg.restNonce || "",
        },
        body: JSON.stringify({ spec: spec }),
      })
        .then(function (r) {
          return r.json().then(function (d) {
            return { ok: r.ok, data: d };
          });
        })
        .then(function (res) {
          sessionBtn.disabled = false;
          sessionBtn.textContent = originalLabel;
          if (!res.ok || !res.data || !res.data.checkoutUrl) {
            window.alert((res.data && res.data.error) || "Unable to start crypto checkout.");
            return;
          }
          if (mode === "redirect") {
            window.location.href = res.data.checkoutUrl;
          } else {
            openModalFrame(res.data.embedUrl || res.data.checkoutUrl + "?embed=1", res.data.returnUrl || "");
          }
        })
        .catch(function () {
          sessionBtn.disabled = false;
          sessionBtn.textContent = originalLabel;
          window.alert("Network error while connecting to checkout.");
        });
      return;
    }

    var linkBtn = e.target.closest ? e.target.closest(".cpayment-trigger, [data-cpay-slug]") : null;
    if (linkBtn) {
      var slug = linkBtn.getAttribute("data-cpay-slug");
      var linkMode = linkBtn.getAttribute("data-cpay-mode") || cfg.defaultMode || "modal";
      var ref = linkBtn.getAttribute("data-cpay-ref") || "";
      if (!slug) return;

      var baseUrl = apiOrigin + "/p/" + encodeURIComponent(slug);
      if (linkMode === "redirect") {
        return; // let natural href navigate
      }
      e.preventDefault();
      var embed = baseUrl + "?embed=1" + (ref ? "&ref=" + encodeURIComponent(ref) : "");
      openModalFrame(embed, "");
    }
  });
})();
