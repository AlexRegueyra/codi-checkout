(function () {
  var registry = window.wc && window.wc.wcBlocksRegistry;
  var settings = (window.wc && window.wc.wcSettings && window.wc.wcSettings.getSetting('codi_data', {})) || {};
  if (!registry) return;
  var el = window.wp.element.createElement;
  var __ = window.wp.i18n.__;
  var decode = window.wp.htmlEntities.decodeEntities;
  var title = decode(settings.title || __('Pay with CoDi', 'codi-checkout'));

  var Content = function () {
    return el('div', { className: 'codi-blocks-desc' },
      el('p', null, decode(settings.description || '')),
      el('p', { style: { fontSize: '.85em', color: '#6b7280' } }, __('No fees · Confirmed in seconds · Paying as a group? You can split the bill.', 'codi-checkout'))
    );
  };
  var Label = function () {
    return el('span', { style: { fontWeight: 600 } }, title);
  };

  registry.registerPaymentMethod({
    name: 'codi',
    label: el(Label),
    content: el(Content),
    edit: el(Content),
    canMakePayment: function () { return true; },
    ariaLabel: title,
    supports: { features: settings.supports || ['products'] },
  });
})();
