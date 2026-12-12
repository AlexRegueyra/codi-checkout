(function () {
  var i18n = (window.wp && window.wp.i18n) || { __: function (t) { return t; }, sprintf: function (f) { var a = [].slice.call(arguments, 1); return f.replace(/%[sd]/g, function () { return a.shift(); }); } };
  var __ = i18n.__;
  var sprintf = i18n.sprintf;
  var cfg = window.CODI;
  var statusEl = document.getElementById('codi-status');
  var timerEl = document.getElementById('codi-timer');
  if (!cfg || !statusEl) return;

  var base = cfg.ajaxUrl;
  var qs = 'order_id=' + cfg.orderId + '&key=' + encodeURIComponent(cfg.key);
  var done = false;
  var money = function (n) { return '$' + Number(n).toFixed(2); };

  function renderParts(data) {
    var parts = data.parts || [];
    if (!parts.length) return;
    parts.forEach(function (p) {
      var el = document.querySelector('.codi-part[data-part="' + p.part + '"]');
      if (!el) return;
      el.classList.toggle('is-paid', !!p.paid);
      el.querySelector('.codi-part-state').textContent = p.paid ? __('✓ Paid', 'codi-checkout') : __('Pending', 'codi-checkout');
    });
    var paid = parts.filter(function (p) { return p.paid; }).length;
    var bar = document.getElementById('codi-bar');
    if (bar) bar.style.width = Math.min(100, (Number(data.paidTotal) / Number(data.amount)) * 100) + '%';
    if (data.status !== 'PAID') {
      /* translators: 1: people who paid, 2: total people, 3: amount paid, 4: total amount */
      statusEl.textContent = sprintf(__('%1$s of %2$s have paid · %3$s of %4$s', 'codi-checkout'), paid, parts.length, money(data.paidTotal), money(data.amount));
    }
  }

  function poll() {
    if (done) return;
    fetch(base + '?action=codi_status&' + qs, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        var d = res && res.data;
        if (!d) return;
        renderParts(d);
        var cancel = document.getElementById('codi-cancel');
        if (cancel && Number(d.paidTotal) > 0) cancel.remove();
        var resplit = document.querySelector('.codi-parts ~ #codi-split');
        if (resplit && Number(d.paidTotal) > 0) resplit.remove();
        if (d.status === 'REVIEW') { // paid, but the store changed the total: the page explains it
          done = true;
          location.reload();
        } else if (d.status === 'PAID') {
          done = true;
          document.cookie = cookie + 0;
          document.getElementById('codi-box').classList.add('codi-paid');
          statusEl.textContent = __('Payment complete! Your order is confirmed.', 'codi-checkout');
          setTimeout(function () { location.reload(); }, 2500);
        } else if (d.status === 'PARTIAL' && !(d.parts || []).length) {
          /* translators: 1: amount received, 2: total amount */
          statusEl.textContent = sprintf(__('We received %1$s of %2$s. The rest is still pending.', 'codi-checkout'), money(d.paidTotal), money(d.amount));
        }
      })
      .catch(function () {})
      .finally(function () { if (!done) setTimeout(poll, 3000); });
  }

  function tick() {
    if (done || !cfg.expiresAt || !timerEl) return;
    var left = cfg.expiresAt - Math.floor(Date.now() / 1000);
    if (left <= 0) {
      showRenew();
      return;
    }
    /* translators: %s: remaining time as m:ss */
    timerEl.textContent = sprintf(__('Expires in %s', 'codi-checkout'), Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0'));
    setTimeout(tick, 1000);
  }

  // ---- Expired QR: offer a fresh one on the same order
  function showRenew() {
    timerEl.textContent = __('Your code expired.', 'codi-checkout') + ' ';
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'button codi-renew';
    var split = !!document.querySelector('.codi-parts');
    var label = split ? __('New QR codes for who hasn’t paid', 'codi-checkout') : __('Generate a new QR', 'codi-checkout');
    btn.textContent = label;
    btn.addEventListener('click', function () {
      btn.disabled = true;
      btn.textContent = __('Generating…', 'codi-checkout');
      fetch(base, { method: 'POST', credentials: 'same-origin',
        body: new URLSearchParams(qs + '&action=codi_renew') })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res.success) return location.reload();
          timerEl.textContent = (res.data && res.data.message) || __('Could not generate a new QR.', 'codi-checkout');
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = label;
        });
    });
    timerEl.appendChild(btn);
    document.querySelectorAll('.codi-qr').forEach(function (img) { img.style.opacity = '.2'; });
  }

  // ---- "Pagar entre varios" form
  var form = document.getElementById('codi-split-form');
  if (form) {
    var nSel = document.getElementById('codi-split-n');
    var phonesBox = document.getElementById('codi-split-phones');
    var eachEl = document.getElementById('codi-split-each');
    var errEl = document.getElementById('codi-split-error');

    var drawPhones = function () {
      var n = Number(nSel.value);
      var cents = Math.round(cfg.total * 100);
      var each = Math.floor(cents / n);
      /* translators: %s: amount the last person pays */
      eachEl.textContent = money(each / 100) + (cents % n ? ' ' + sprintf(__('(the last person pays %s)', 'codi-checkout'), money((each + cents - each * n) / 100)) : '');
      var prev = Array.prototype.map.call(phonesBox.querySelectorAll('input'), function (i) { return i.value; });
      phonesBox.innerHTML = '';
      for (var i = 0; i < n; i++) {
        var input = document.createElement('input');
        input.type = 'tel';
        input.inputMode = 'numeric';
        input.pattern = '[0-9]{10}';
        input.maxLength = 10;
        /* translators: %d: person number */
        input.placeholder = sprintf(__('Person %d: mobile (10 digits, optional)', 'codi-checkout'), i + 1);
        input.value = prev[i] || '';
        input.setAttribute('aria-label', sprintf(__('Mobile number for person %d', 'codi-checkout'), i + 1));
        phonesBox.appendChild(input);
      }
    };
    nSel.addEventListener('change', drawPhones);
    drawPhones();

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      errEl.textContent = '';
      var btn = form.querySelector('button');
      btn.disabled = true;
      btn.textContent = __('Creating payment requests…', 'codi-checkout');
      var body = new URLSearchParams(qs + '&action=codi_split&parts=' + nSel.value);
      phonesBox.querySelectorAll('input').forEach(function (i) { body.append('phones[]', i.value.trim()); });
      fetch(base, { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res.success) return location.reload();
          errEl.textContent = (res.data && res.data.message) || __('Could not split the payment.', 'codi-checkout');
          btn.disabled = false;
          btn.textContent = __('Split the payment', 'codi-checkout');
        })
        .catch(function () {
          errEl.textContent = __('Connection error. Please try again.', 'codi-checkout');
          btn.disabled = false;
          btn.textContent = __('Split the payment', 'codi-checkout');
        });
    });
  }

  // Remember this pending payment so every store page can link back to it (see wp_footer bar).
  var cookie = 'codi_pending=' + cfg.orderId + '.' + cfg.key + '; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '') + '; max-age=';
  document.cookie = cookie + 86400;
  var cancelLink = document.querySelector('#codi-cancel a');
  if (cancelLink) cancelLink.addEventListener('click', function () { document.cookie = cookie + 0; });

  poll();
  tick();
})();
