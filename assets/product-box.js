/* List & Sync box on the WooCommerce product page. Data from the item REST route. */
(function () {
  var B = window.LAVACARDS_LS_BOXDATA;
  var root = document.getElementById('lsy-box');
  if (!B || !root) return;
  var D = null;
  var BOX = window.LAVACARDS_LS_BOX = window.LAVACARDS_LS_BOX || {};
  BOX.ext = BOX.ext || [];   // add-ons: { section(item, data) -> html, click(act, button, item) }

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function money(v) { return v == null ? '–' : '$' + Number(v).toFixed(2); }
  function ago(t) {
    if (!t) return 'never';
    var s = Math.max(0, (D ? D.now : Date.now() / 1000) - t);
    if (s < 90) return 'just now';
    if (s < 5400) return Math.round(s / 60) + ' min ago';
    if (s < 129600) return Math.round(s / 3600) + ' h ago';
    return Math.round(s / 86400) + ' d ago';
  }
  function label(s) { return (D && D.shops[s] && D.shops[s].label) || s; }
  function api(method, path, data) {
    var url = B.api + path, opt = { method: method, credentials: 'same-origin', headers: { 'X-WP-Nonce': B.nonce } };
    if (method === 'GET' && data) url += (url.indexOf('?') < 0 ? '?' : '&') + new URLSearchParams(data).toString();
    if (method !== 'GET') { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(data || {}); }
    return fetch(url, opt).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (!r.ok) throw new Error((j && j.message) || ('Something went wrong (' + r.status + ').'));
        return j;
      });
    });
  }
  BOX.api = api; BOX.esc = esc; BOX.money = money; BOX.label = label;
  BOX.data = function () { return D; };
  BOX.refresh = load;
  BOX.redraw = function () { if (D) draw(); };

  function status(it) {
    var notes = [];
    Object.keys(it.refs).forEach(function (s) { if (it.refs[s].note) notes.push(label(s) + ': ' + it.refs[s].note); });
    if (notes.length) return '<span class="lsy-box-bad">' + esc(notes.join(' · ')) + '</span>';
    if (it.waiting) return '<span class="lsy-box-wait">Taking ' + it.waiting + ' off ' + esc(label(D.master)) + '…</span>';
    if (it.dirty) return '<span class="lsy-box-wait">Updating at the next check…</span>';
    var t = 0; Object.keys(it.refs).forEach(function (s) { t = Math.max(t, it.refs[s].synced || 0); });
    return '<span class="lsy-box-ok">In sync</span> <span class="lsy-box-muted">' + esc(ago(t)) + '</span>';
  }

  function item(it, title) {
    var h = '<div class="lsy-box-item">' + (title ? '<p class="lsy-box-title">' + esc(title) + '</p>' : '');
    if (!it.linked) {
      h += '<p class="lsy-box-muted">Not linked to Whatnot.</p><p><a href="' + esc(B.page) + '">Link it on the List &amp; Sync page</a></p>';
      BOX.ext.forEach(function (x) { if (x.section) h += x.section(it, D) || ''; });
      return h + '<p class="lsy-box-muted" data-msg></p></div>';
    }
    h += '<p>' + status(it) + '</p><table><thead><tr><th>Shop</th><th>Stock</th><th>Price</th></tr></thead><tbody>';
    Object.keys(it.refs).sort(function (x, y) { return (y === D.master) - (x === D.master); }).forEach(function (s) {
      var r = it.refs[s];
      h += '<tr><td>' + esc(label(s)) + (s === D.master ? ' <span class="lsy-box-muted">(master)</span>' : '') +
        (r.url ? '<br><a href="' + esc(r.url) + '" target="_blank" rel="noopener">Open in Whatnot ↗</a>' : '') + '</td>' +
        '<td>' + (r.qty == null ? '–' : esc(r.qty)) + (r.hold ? '<br><span class="lsy-box-muted">holds back ' + esc(r.hold) + '</span>' : '') + '</td>' +
        '<td>' + money(s === D.master && it.price != null ? it.price : r.price) + '</td></tr>';
    });
    h += '</tbody></table>';

    var sh = Object.keys(it.sales || {});
    h += '<div class="lsy-box-sec"><b>Sales</b>';
    if (!sh.length) h += '<span class="lsy-box-muted">No sales since it was linked.</span>';
    else sh.forEach(function (s) {
      var x = it.sales[s];
      h += '<div>' + esc(label(s)) + ': <b>' + x.d30 + '</b> in 30 days · ' + x.all + ' in all <span class="lsy-box-muted">(last ' + esc(ago(x.last)) + ')</span></div>';
    });
    h += '</div>';

    Object.keys(it.refs).forEach(function (s) {
      if (s === D.master) return;
      var r = it.refs[s], def = (D.rules[s] && D.rules[s].buffer) || 0;
      h += '<div class="lsy-box-sec"><b>Hold back on ' + esc(label(s)) + '</b><div class="lsy-box-row">' +
        '<input type="number" min="0" step="1" data-hold="' + esc(s) + '" value="' + (r.own ? esc(r.hold) : '') + '" placeholder="' + esc(def) + '">' +
        '<button type="button" class="button" data-a="hold" data-shop="' + esc(s) + '">Save</button></div>' +
        '<span class="lsy-box-muted">Units kept off ' + esc(label(s)) + ' for this product. Empty = the shop\'s setting (' + esc(def) + ').</span></div>';
    });

    BOX.ext.forEach(function (x) { if (x.section) h += x.section(it, D) || ''; });

    h += '<div class="lsy-box-acts"><button type="button" class="button" data-a="check">Check now</button>' +
      '<button type="button" class="button" data-a="used" title="Opened on stream, damaged or kept: takes 1 off every shop">−1 used in a break</button>' +
      '<button type="button" class="button-link lsy-box-bad" data-a="unlink">Unlink</button></div><p class="lsy-box-muted" data-msg></p>';

    if (it.log && it.log.length) {
      h += '<div class="lsy-box-sec"><b>Activity</b><ul class="lsy-box-log">';
      it.log.forEach(function (l) { h += '<li>' + esc(l.msg) + '<small>' + esc(ago(l.at)) + '</small></li>'; });
      h += '</ul></div>';
    }
    return h + '</div>';
  }

  function draw() {
    if (!B.saved) { root.innerHTML = '<p class="lsy-box-muted">Save the product first, then link it or list it on Whatnot.</p>'; return; }
    if (!B.refs.length) { root.innerHTML = '<p class="lsy-box-muted">Nothing to sync for this product type.</p>'; return; }
    var h = '';
    D.items.forEach(function (it, n) { h += item(it, B.refs[n] ? B.refs[n].title : ''); });
    h += '<p class="lsy-box-muted">' + (D.every >= 120 ? 'Checked every ' + Math.round(D.every / 60) + ' min' : 'Checked every minute') + '. Last check ' + esc(ago(D.checked)) + '.</p>';
    root.innerHTML = h;
  }

  function load() {
    if (!B.saved || !B.refs.length) { draw(); return Promise.resolve(); }
    return api('GET', 'item', { shop: 'woo', refs: B.refs.map(function (r) { return r.ref; }).join(',') })
      .then(function (j) { D = j; draw(); })
      .catch(function (e) { root.innerHTML = '<p class="lsy-box-bad">' + esc(e.message) + '</p>'; });
  }

  root.addEventListener('click', function (e) {
    var b = e.target.closest('[data-a]');
    if (!b) return;
    e.preventDefault();
    var wrap = b.closest('.lsy-box-item'), n = Array.prototype.indexOf.call(root.querySelectorAll('.lsy-box-item'), wrap), it = D && D.items[n];
    if (!it) return;
    var msg = wrap.querySelector('[data-msg]');
    function say(t, bad) { if (msg) { msg.textContent = t; msg.className = bad ? 'lsy-box-bad' : 'lsy-box-muted'; } }
    var a = b.dataset.a, done = function () { return load(); }, fail = function (er) { b.disabled = false; say(er.message, true); };
    if (a === 'check') { b.disabled = true; say('Checking…'); api('POST', 'run', { full: true }).then(done).catch(fail); }
    else if (a === 'used') { if (confirm('Take 1 off every shop for this product (used in a break, damaged or kept)?')) { b.disabled = true; api('POST', 'used', { id: it.id, qty: 1 }).then(done).catch(fail); } }
    else if (a === 'unlink') { if (confirm('Unlink this product? Its listings stay as they are, but stop syncing.')) { b.disabled = true; api('POST', 'unlink', { id: it.id }).then(done).catch(fail); } }
    else if (a === 'hold') {
      var v = wrap.querySelector('[data-hold="' + b.dataset.shop + '"]').value;
      b.disabled = true; api('POST', 'hold', { id: it.id, shop: b.dataset.shop, qty: v }).then(done).catch(fail);
    } else {
      BOX.ext.forEach(function (x) { if (x.click) x.click(a, b, it, say); });
    }
  });
  // Enter in a box field must not submit the product form.
  root.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); } });

  load();
})();
