(function (blocks, element, blockEditor, components) {
  var el = element.createElement;
  var InspectorControls = blockEditor.InspectorControls;
  var PanelBody = components.PanelBody;
  var TextControl = components.TextControl;
  var SelectControl = components.SelectControl;

  blocks.registerBlockType("outlawcode/crypto-checkout", {
    title: "Outlawcode Crypto Checkout",
    icon: "money-alt",
    category: "widgets",
    attributes: {
      title: { type: "string", default: "Digital Pass" },
      amount: { type: "string", default: "29" },
      currency: { type: "string", default: "USD" },
      label: { type: "string", default: "Pay with Crypto" },
      mode: { type: "string", default: "default" },
      slug: { type: "string", default: "" },
    },
    edit: function (props) {
      var attrs = props.attributes;
      return el(
        element.Fragment,
        null,
        el(
          InspectorControls,
          null,
          el(
            PanelBody,
            { title: "CPayment Checkout Settings", initialOpen: true },
            el(TextControl, {
              label: "Item / Membership Title",
              value: attrs.title,
              onChange: function (v) { props.setAttributes({ title: v }); },
            }),
            el(TextControl, {
              label: "Amount",
              value: attrs.amount,
              onChange: function (v) { props.setAttributes({ amount: v }); },
            }),
            el(TextControl, {
              label: "Currency (USD, VND, EUR, JPY...)",
              value: attrs.currency,
              onChange: function (v) { props.setAttributes({ currency: v }); },
            }),
            el(TextControl, {
              label: "Or Hosted Payment Link Slug (optional)",
              value: attrs.slug,
              help: "Leave blank to charge the Amount above, or enter an existing CPayment link slug.",
              onChange: function (v) { props.setAttributes({ slug: v }); },
            }),
            el(TextControl, {
              label: "Button Text",
              value: attrs.label,
              onChange: function (v) { props.setAttributes({ label: v }); },
            }),
            el(SelectControl, {
              label: "Checkout Display Mode",
              value: attrs.mode,
              options: [
                { label: "Plugin Default (Modal / Redirect)", value: "default" },
                { label: "In-Page Modal Overlay", value: "modal" },
                { label: "Hosted Page Redirect", value: "redirect" },
              ],
              onChange: function (v) { props.setAttributes({ mode: v }); },
            })
          )
        ),
        el(
          "div",
          { style: { padding: "12px 0" } },
          el(
            "span",
            {
              style: {
                display: "inline-flex",
                alignItems: "center",
                gap: "8px",
                background: "#121211",
                color: "#FFFFFF",
                padding: "11px 22px",
                borderRadius: "999px",
                fontWeight: 700,
                fontSize: "14px",
              },
            },
            attrs.label + (attrs.slug ? " (" + attrs.slug + ")" : " · " + attrs.amount + " " + attrs.currency)
          )
        )
      );
    },
    save: function () {
      return null; // Dynamic server-side rendered block
    },
  });
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components);
