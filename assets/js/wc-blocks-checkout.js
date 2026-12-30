(function () {
  "use strict";
  if (
    !window.wc ||
    !window.wc.wcBlocksRegistry ||
    !window.wc.wcSettings ||
    !window.wp ||
    !window.wp.element
  ) {
    return;
  }

  var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
  var getSetting = window.wc.wcSettings.getSetting;
  var createElement = window.wp.element.createElement;
  var decodeEntities =
    window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities
      ? window.wp.htmlEntities.decodeEntities
      : function (s) {
          return s;
        };

  var settings = getSetting("cpayment_data", {});
  var label = decodeEntities(settings.title || "Pay with Crypto (CPayment)");
  var desc = decodeEntities(
    settings.description ||
      "Instant direct-to-wallet crypto settlement across EVM, Tron, Solana, Bitcoin & Lightning."
  );

  var Content = function () {
    return createElement("div", { style: { fontSize: "13px", lineHeight: 1.5 } }, desc);
  };

  registerPaymentMethod({
    name: "cpayment",
    label: createElement("span", { style: { fontWeight: 700 } }, label),
    content: createElement(Content, null),
    edit: createElement(Content, null),
    canMakePayment: function () {
      return true;
    },
    ariaLabel: label,
    supports: {
      features: settings.supports || ["products"],
    },
  });
})();
