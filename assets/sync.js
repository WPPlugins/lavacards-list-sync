/* Lava App – List & Sync tab. Draws everything from window.LAVACARDS_LS.state; talks to /wp-json/lavacards-list-sync/v1/. */
(function () {
  'use strict';
  var B = window.LAVACARDS_LS, S = B.state;
  var L = { open: false, loading: false, msg: '', err: '', master: [], other: [], rows: [], q: '', showAll: false, skip: { nophoto: 0, other: 0 } };
  var logMore = false;

  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function label(shop) { return (S.shops[shop] && S.shops[shop].label) || shop; }
  function master() { return S.settings.master; }
  function others() { return Object.keys(S.shops).filter(function (s) { return s !== master(); }); }
  function money(v) { return v == null ? '' : '$' + Number(v).toFixed(2); }
  function ago(t) {
    if (!t) return 'never';
    var d = Math.max(0, Math.round((S.now || Date.now() / 1000) - t));
    if (d < 60) return 'just now';
    if (d < 3600) return Math.round(d / 60) + ' min ago';
    if (d < 86400) return Math.round(d / 3600) + ' h ago';
    return Math.round(d / 86400) + ' d ago';
  }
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
  function setState(j) { if (j && j.settings) { S = j; draw(); } return j; }
  function busy(btn, on, text) {
    if (!btn) return;
    if (on) { btn.dataset.t = btn.textContent; btn.disabled = true; if (text) btn.textContent = text; }
    else { btn.disabled = false; if (btn.dataset.t) btn.textContent = btn.dataset.t; }
  }
  function flash(id, text, bad) { var el = $(id); if (el) { el.textContent = text || ''; el.className = 'la-small lsy-msg' + (bad ? ' lsy-bad' : ''); } }

  // Add-ons (price rules) plug in here: { draw(), cell(link, shop), click(act, button), change(target) }.
  var UI = window.LAVACARDS_LS_UI = window.LAVACARDS_LS_UI || {};
  UI.ext = UI.ext || [];
  UI.esc = esc; UI.label = label; UI.master = master; UI.others = others; UI.money = money;
  UI.api = api; UI.setState = setState; UI.busy = busy; UI.flash = flash;
  UI.state = function () { return S; };
  UI.redraw = function () { draw(); };

  /* ------------------------------------------------------------ shops */
  function drawShops() {
    var h = '<div class="la-card"><h3>1. Your shops</h3><div class="lsy-shops">';
    Object.keys(S.shops).forEach(function (shop) {
      var s = S.shops[shop], pill;
      if (!s.connected) pill = '<span class="lsy-pill lsy-off">Not connected</span>';
      else if (s.error) pill = '<span class="lsy-pill lsy-err">Problem</span>';
      else pill = '<span class="lsy-pill lsy-on">Connected</span>';
      h += '<div class="lsy-shop"><div class="lsy-shop-head"><b>' + esc(s.label) + '</b>' + pill + (shop === master() ? '<span class="lsy-pill lsy-master">Master</span>' : '') + '</div>';
      if (s.error) h += '<div class="la-alert la-alert-err">' + esc(s.error) + '</div>';
      if (shop === 'woo' && s.local) {
        h += '<p class="la-small">This shop: ' + esc(s.site) + '. Sales here are picked up the moment they happen.</p>';
      } else if (shop === 'woo') {
        if (s.connected) {
          h += '<p class="la-small">' + esc(s.site) + ' · <button type="button" class="lsy-link" data-act="woo-off">Disconnect</button></p>';
        } else {
          h += '<div class="lsy-form"><label>Shop address<input id="lsy-wurl" placeholder="https://yourshop.com" autocomplete="off"></label>' +
            '<label>Consumer key<input id="lsy-wck" placeholder="ck_…" autocomplete="off"></label>' +
            '<label>Consumer secret<input id="lsy-wcs" type="password" placeholder="cs_…" autocomplete="off"></label>' +
            '<button type="button" class="la-btn" data-act="woo-on">Connect WooCommerce</button><p class="la-small" id="lsy-wmsg"></p>' +
            '<p class="la-small">In your WordPress admin: <b>WooCommerce → Settings → Advanced → REST API → Add key</b>. Give it a name like "lava.cards", set Permissions to <b>Read/Write</b>, then copy both keys here. They\'re stored encrypted.</p></div>';
        }
      } else if (shop === 'whatnot' && B.host === 'site') {
        if (s.connected) {
          h += '<p class="la-small">Connected with your Whatnot access token. It needs <b>Read</b> for Orders and <b>Write</b> for Inventory. Only Buy It Now listings can be synced. · <button type="button" class="lsy-link" data-act="wn-off">Disconnect</button></p>';
        } else {
          h += '<div class="lsy-form"><label>Whatnot access token<input id="lsy-wnkey" type="password" placeholder="Paste your token" autocomplete="off"></label>' +
            '<button type="button" class="la-btn" data-act="wn-on">Connect Whatnot</button><p class="la-small" id="lsy-wnmsg"></p>' +
            '<p class="la-small">Make a token in your Whatnot seller account with <b>Read</b> for Orders and <b>Write</b> for Inventory' + (B.tokenHelp ? ' (<a href="' + esc(B.tokenHelp) + '" target="_blank" rel="noopener">how</a>)' : '') + '. It\'s stored encrypted on this site and only sent to Whatnot.</p></div>';
        }
      } else if (shop === 'whatnot') {
        if (s.connected) {
          h += '<p class="la-small">Using the Whatnot key from your <a href="' + esc(B.account) + '">Account tab</a>. For List &amp; Sync it needs <b>Read</b> for Orders and <b>Write</b> for Inventory. Only Buy It Now listings can be synced.</p>';
        } else {
          h += '<p class="la-small">' + esc(s.why) + ' <a href="' + esc(B.account) + '">Go to the Account tab</a>.</p>';
        }
      }
      h += '</div>';
    });
    h += '</div><div class="lsy-mastersel"><b>Master shop</b> <span class="la-small">where your real stock count lives</span><div class="lsy-radios">';
    Object.keys(S.shops).forEach(function (shop) {
      h += '<label><input type="radio" name="lsy-master" value="' + esc(shop) + '"' + (shop === master() ? ' checked' : '') + '> ' + esc(label(shop)) + '</label>';
    });
    h += '</div></div></div>';
    $('lsy-shops').innerHTML = h;
  }

  /* ------------------------------------------------------------ stock buffer */
  function drawPrices() {
    var h = '<div class="la-card"><h3>2. Stock buffer</h3>';
    others().forEach(function (shop) {
      var r = S.settings.rules[shop];
      h += '<div class="lsy-rule" data-shop="' + esc(shop) + '"><b>' + esc(label(shop)) + '</b>' +
        '<div class="lsy-grid"><label>Hold back<input type="number" min="0" step="1" data-k="buffer" value="' + esc(r.buffer) + '"></label></div>' +
        '<p class="la-small">Keeps that many units off ' + esc(label(shop)) + ', so a last unit can\'t sell twice between checks.</p></div>';
    });
    h += '<button type="button" class="la-btn" data-act="rules">Save</button> <span class="la-small" id="lsy-rmsg"></span></div>';
    $('lsy-prices').innerHTML = h;
  }
  function readRules() {
    var rules = {};
    document.querySelectorAll('#lsy-prices .lsy-rule').forEach(function (box) {
      var shop = box.dataset.shop, r = {};
      box.querySelectorAll('[data-k]').forEach(function (el) { r[el.dataset.k] = el.value; });
      rules[shop] = r;
    });
    return rules;
  }

  /* ------------------------------------------------------------ linked products */
  function status(l) {
    var notes = [];
    Object.keys(l.refs).forEach(function (shop) { if (l.refs[shop].note) notes.push(label(shop) + ': ' + l.refs[shop].note); });
    if (notes.length) return '<span class="lsy-bad">' + esc(notes.join(' · ')) + '</span>';
    if (l.waiting) return '<span class="lsy-wait">Taking ' + l.waiting + ' off ' + esc(label(master())) + '…</span>';
    if (l.dirty) return '<span class="lsy-wait">Updating…</span>';
    var t = 0; Object.keys(l.refs).forEach(function (s) { t = Math.max(t, l.refs[s].synced || 0); });
    return '<span class="lsy-ok">In sync</span> <span class="la-small">' + esc(ago(t)) + '</span>';
  }
  function drawProducts() {
    var m = master(), os = others();
    var h = '<div class="la-card"><div class="lsy-head"><h3>3. Linked products <span class="la-small">(' + S.links.length + ')</span></h3><div class="lsy-acts">' +
      '<button type="button" class="la-btn la-btn-ghost lsy-sm" data-act="check">Check now</button>' +
      '<button type="button" class="la-btn lsy-sm" data-act="linker">' + (L.open ? 'Close linker' : 'Link products') + '</button></div></div>' +
      '<p class="la-small">Last checked ' + esc(ago(S.checked)) + '. <span id="lsy-cmsg"></span></p>';
    if (!S.links.length) {
      h += '<p class="la-sub">Nothing linked yet. Connect both shops above, then press <b>Link products</b>. We suggest matches by SKU and title.</p></div>';
      $('lsy-products').innerHTML = h;
      return;
    }
    h += '<div class="lsy-tablewrap"><table class="lsy-table"><thead><tr><th>Product</th><th>' + esc(label(m)) + ' <span class="la-small">master</span></th>';
    os.forEach(function (s) { h += '<th>' + esc(label(s)) + '</th>'; });
    h += '<th>Status</th><th></th></tr></thead><tbody>';
    S.links.forEach(function (l) {
      var mr = l.refs[m];
      h += '<tr><td class="lsy-c-title"><b>' + esc(l.title) + '</b>' + (l.sku ? '<br><span class="la-small">SKU ' + esc(l.sku) + '</span>' : '') + '</td>';
      h += '<td data-l="' + esc(label(m)) + ' (master)">' + (mr ? (l.qty == null ? '–' : esc(l.qty)) + (l.price != null ? '<br><span class="la-small">' + money(l.price) + '</span>' : '') : '<span class="lsy-bad">not linked</span>') + '</td>';
      os.forEach(function (s) {
        var r = l.refs[s];
        if (!r) { h += '<td data-l="' + esc(label(s)) + '">–</td>'; return; }
        h += '<td data-l="' + esc(label(s)) + '">' + (r.qty == null ? '–' : esc(r.qty));
        UI.ext.forEach(function (x) { if (x.cell) h += x.cell(l, s); });
        h += '</td>';
      });
      h += '<td data-l="Status">' + status(l) + '</td><td class="lsy-row-acts">' +
        '<button type="button" class="la-btn la-btn-ghost lsy-xs" data-act="used" data-id="' + l.id + '" title="Opened on stream, damaged or kept: takes 1 off every shop">−1 used in a break</button>' +
        '<button type="button" class="lsy-link" data-act="unlink" data-id="' + l.id + '">Unlink</button></td></tr>';
    });
    h += '</tbody></table></div></div>';
    $('lsy-products').innerHTML = h;
  }

  /* ------------------------------------------------------------ linker */
  function norm(s) { return String(s || '').toLowerCase().replace(/&amp;/g, '&').replace(/[^a-z0-9]+/g, ' ').trim(); }
  function loadAll(shop, into) {
    var page = '';
    function next() {
      return api('GET', 'catalog', { shop: shop, page: page }).then(function (j) {
        (j.items || []).forEach(function (it) { into.push(it); });
        if (j.skipped) { L.skip.nophoto += j.skipped.nophoto || 0; L.skip.other += j.skipped.other || 0; }
        L.msg = 'Loading ' + label(shop) + '… ' + into.length + ' listings' + (L.skip.nophoto ? ' (skipped ' + L.skip.nophoto + ' show and break items)' : '');
        drawLinker();
        if (j.next) { page = j.next; return next(); }
      });
    }
    return next();
  }
  function buildRows() {
    var bySku = {}, byTitle = {}, used = {};
    L.other.forEach(function (o, i) {
      if (o.linked) return;
      if (o.sku) (bySku[o.sku.toLowerCase()] = bySku[o.sku.toLowerCase()] || []).push(i);
      (byTitle[norm(o.title)] = byTitle[norm(o.title)] || []).push(i);
    });
    function take(list) { if (!list) return -1; for (var k = 0; k < list.length; k++) { if (!used[list[k]]) { used[list[k]] = 1; return list[k]; } } return -1; }
    L.rows = [];
    L.master.forEach(function (mi) {
      if (mi.linked) return;
      var pick = -1, how = '';
      if (mi.sku) { pick = take(bySku[mi.sku.toLowerCase()]); if (pick >= 0) how = 'SKU'; }
      if (pick < 0) { pick = take(byTitle[norm(mi.title)]); if (pick >= 0) how = 'title'; }
      L.rows.push({ m: mi, pick: pick, how: how, on: pick >= 0 && mi.tracked });
    });
    L.rows.sort(function (a, b) { return (b.pick >= 0) - (a.pick >= 0) || a.m.title.localeCompare(b.m.title); });
  }
  function openLinker() {
    var m = master(), o = others()[0];
    if (!S.shops[m].connected || !S.shops[o].connected) { L.open = true; L.err = 'Connect both shops first.'; drawLinker(); drawProducts(); return; }
    L = { open: true, loading: true, msg: 'Loading…', err: '', master: [], other: [], rows: [], q: '', showAll: false, skip: { nophoto: 0, other: 0 } };
    drawProducts(); drawLinker();
    loadAll(m, L.master).then(function () { return loadAll(o, L.other); }).then(function () {
      L.loading = false; L.msg = ''; buildRows(); drawLinker();
    }).catch(function (e) { L.loading = false; L.err = e.message; drawLinker(); });
  }
  function optionsFor(row, idx) {
    var h = '<option value="-1">— pick a ' + esc(label(others()[0])) + ' listing —</option>';
    L.other.forEach(function (o, i) {
      if (o.linked) return;
      h += '<option value="' + i + '"' + (i === row.pick ? ' selected' : '') + '>' + esc(o.title) + (o.sku ? ' · ' + esc(o.sku) : '') + (o.qty != null ? ' · ' + o.qty + ' in stock' : '') + '</option>';
    });
    return h;
  }
  function drawLinker() {
    var box = $('lsy-linker');
    if (!L.open) { box.innerHTML = ''; return; }
    var m = master(), o = others()[0];
    var h = '<div class="la-card lsy-linker"><h3>Link products</h3>';
    if (L.err) h += '<div class="la-alert la-alert-err">' + esc(L.err) + '</div>';
    if (L.loading) { h += '<p class="la-sub">' + esc(L.msg) + '</p><p class="la-small">Whatnot lets us read about 2 listings a second, so a big shop takes a minute. Show items, giveaways and break spots (no photo) are skipped.</p></div>'; box.innerHTML = h; return; }
    if (!L.rows.length && !L.err) { h += '<p class="la-sub">Everything on ' + esc(label(m)) + ' is already linked.</p></div>'; box.innerHTML = h; return; }
    var q = norm(L.q), shown = 0, ticked = L.rows.filter(function (r) { return r.on && r.pick >= 0; }).length;
    h += '<p class="la-small">Each ' + esc(label(m)) + ' listing on the left, with our best match on ' + esc(label(o)) + '. Tick the ones that are the same product, fix any wrong picks, then link. <b>Linking sets ' + esc(label(o)) + '\'s stock to ' + esc(label(m)) + '\'s count</b> in a minute or two.</p>' +
      (L.skip && (L.skip.nophoto || L.skip.other) ? '<p class="la-small">Not shown from Whatnot: ' + [L.skip.nophoto ? L.skip.nophoto + ' show, giveaway and break items (no photo)' : '', L.skip.other ? L.skip.other + ' listing' + (L.skip.other === 1 ? '' : 's') + ' another sync already manages (external ID starting "woo-")' : ''].filter(Boolean).join('; ') + '.</p>' : '') +
      '<div class="lsy-head"><input id="lsy-q" class="lsy-q" placeholder="Search" value="' + esc(L.q) + '"><label class="la-small"><input type="checkbox" id="lsy-all"' + (L.showAll ? ' checked' : '') + '> Show listings with no match</label></div>' +
      '<div class="lsy-tablewrap"><table class="lsy-table lsy-ltable"><thead><tr><th></th><th>' + esc(label(m)) + '</th><th>' + esc(label(o)) + '</th></tr></thead><tbody>';
    L.rows.forEach(function (r, i) {
      if (!L.showAll && r.pick < 0 && !r.touched) return;
      if (q && norm(r.m.title + ' ' + r.m.sku).indexOf(q) < 0) return;
      if (shown++ >= 300) return;
      var dis = !r.m.tracked;
      h += '<tr' + (dis ? ' class="lsy-dim"' : '') + '><td><input type="checkbox" data-row="' + i + '"' + (r.on && r.pick >= 0 ? ' checked' : '') + (dis ? ' disabled' : '') + '></td>' +
        '<td><b>' + esc(r.m.title) + '</b><br><span class="la-small">' + (r.m.sku ? 'SKU ' + esc(r.m.sku) + ' · ' : '') + (r.m.tracked ? r.m.qty + ' in stock' : 'Stock not tracked: turn on "Manage stock" for it in ' + esc(label(m))) + '</span></td>' +
        '<td><select data-pick="' + i + '"' + (dis ? ' disabled' : '') + '>' + optionsFor(r, i) + '</select>' + (r.how ? '<br><span class="la-small">matched by ' + r.how + '</span>' : '') + '</td></tr>';
    });
    if (!shown) h += '<tr><td colspan="3" class="la-small">No suggested matches' + (L.showAll ? '' : '. Tick "Show listings with no match" to pick them by hand') + '.</td></tr>';
    h += '</tbody></table></div>' + (shown > 300 ? '<p class="la-small">Showing the first 300: search to narrow it down.</p>' : '') +
      '<div class="lsy-acts"><button type="button" class="la-btn" data-act="dolink"' + (ticked ? '' : ' disabled') + '>Link ' + ticked + ' ticked</button><span class="la-small" id="lsy-lmsg"></span></div></div>';
    box.innerHTML = h;
  }
  function doLink(btn) {
    var m = master(), o = others()[0], links = [];
    L.rows.forEach(function (r) {
      if (!r.on || r.pick < 0 || !r.m.tracked) return;
      var refs = {}; refs[m] = r.m.ref; refs[o] = L.other[r.pick].ref;
      links.push({ title: r.m.title, sku: r.m.sku || L.other[r.pick].sku || '', refs: refs });
    });
    if (!links.length) return;
    busy(btn, true, 'Linking…');
    api('POST', 'link', { links: links }).then(function (j) {
      L.open = false; setState(j);
      flash('lsy-cmsg', 'Linked ' + j.made + '.' + (j.failed && j.failed.length ? ' Not linked: ' + j.failed.join(' ') : ''), j.failed && j.failed.length);
    }).catch(function (e) { busy(btn, false); flash('lsy-lmsg', e.message, true); });
  }

  /* ------------------------------------------------------------ activity + admin */
  function drawLog() {
    var icon = { sale: '🛒', info: '•', ok: '✅', warn: '⚠️', error: '❌' };
    var rows = S.log.slice(0, logMore ? 60 : 12);
    var h = '<div class="la-card"><h3>Activity</h3>';
    if (!rows.length) h += '<p class="la-sub">Nothing yet. Sales, stock changes and problems show up here.</p>';
    else {
      h += '<ul class="lsy-log">';
      rows.forEach(function (r) { h += '<li class="lsy-l-' + esc(r.level) + '"><span class="lsy-ic">' + (icon[r.level] || '•') + '</span><span>' + esc(r.msg) + '</span><small>' + esc(ago(r.at)) + '</small></li>'; });
      h += '</ul>';
      if (S.log.length > 12) h += '<button type="button" class="lsy-link la-small" data-act="logmore">' + (logMore ? 'Show less' : 'Show more') + '</button>';
    }
    $('lsy-log').innerHTML = h + '</div>';
  }
  function drawAdmin() {
    if (!S.admin) { $('lsy-admin').innerHTML = ''; return; }
    var every = S.every || 60;
    if (B.host === 'site' && every > 60) {
      var next = S.admin.last ? S.admin.last + every - S.now : 0;
      $('lsy-admin').innerHTML = '<div class="la-card lsy-admin"><h3>Scheduled check</h3><p class="la-small">This site has set List &amp; Sync to check both shops every ' + Math.round(every / 60) + ' min while it gets visits. ' +
        (S.admin.last ? 'Last check ' + esc(ago(S.admin.last)) + (next > 60 ? ', next in about ' + Math.round(next / 60) + ' min' : ', next one is due') + '.' : 'No check yet.') +
        ' Use <b>Check now</b> any time, for example straight after a show.</p></div>';
      return;
    }
    var late = S.admin.last && S.now - S.admin.last > 300;
    $('lsy-admin').innerHTML = (B.host === 'site'
      ? '<div class="la-card lsy-admin"><h3>The minute check</h3><p class="la-small">WooCommerce runs the check every minute, but only while your site gets visits. Sales in this shop are always picked up straight away; for Whatnot sales on a quiet site, point a free cron service (for example cron-job.org, every 1 minute) or your host\'s cron at this URL:</p>'
      : '<div class="la-card lsy-admin"><h3>Admin: the minute check</h3><p class="la-small">One URL checks every member with linked products. WordPress\'s own scheduler only runs on visits, so point cron-job.org (every 1 minute) or SiteGround\'s Cron Jobs at it:</p>') +
      '<input class="lsy-url" readonly value="' + esc(S.admin.tick) + '" onclick="this.select()"><p class="la-small">' + (S.admin.last ? 'Last run over all members: ' + esc(ago(S.admin.last)) + '.' : 'No run yet.') + (late ? ' <b>More than 5 minutes ago: set up the cron URL.</b>' : '') + '</p></div>';
  }

  function draw() { drawShops(); drawPrices(); UI.ext.forEach(function (x) { if (x.draw) x.draw(); }); drawProducts(); drawLinker(); drawLog(); drawAdmin(); }

  /* ------------------------------------------------------------ events */
  document.getElementById('lsy').addEventListener('click', function (e) {
    var b = e.target.closest('[data-act]');
    if (!b) return;
    var act = b.dataset.act, id = b.dataset.id;
    if (act === 'wn-on') {
      busy(b, true, 'Checking…');
      api('POST', 'whatnot', { key: $('lsy-wnkey').value })
        .then(setState).catch(function (er) { busy(b, false); flash('lsy-wnmsg', er.message, true); });
    } else if (act === 'wn-off') {
      if (confirm('Disconnect Whatnot? Its products stop syncing until you connect it again.')) api('POST', 'whatnot-off').then(setState);
    } else if (act === 'woo-on') {
      busy(b, true, 'Checking…');
      api('POST', 'woo', { url: $('lsy-wurl').value, ck: $('lsy-wck').value, cs: $('lsy-wcs').value })
        .then(setState).catch(function (er) { busy(b, false); flash('lsy-wmsg', er.message, true); });
    } else if (act === 'woo-off') {
      if (confirm('Disconnect WooCommerce? Its products stop syncing until you connect it again.')) api('POST', 'woo-off').then(setState);
    } else if (act === 'rules') {
      busy(b, true, 'Saving…');
      api('POST', 'settings', { rules: readRules() }).then(function (j) { setState(j); flash('lsy-rmsg', 'Saved.'); }).catch(function (er) { busy(b, false); flash('lsy-rmsg', er.message, true); });
    } else if (act === 'check') {
      busy(b, true, 'Checking…');
      api('POST', 'run', { full: true }).then(function (j) {
        setState(j); var r = j.result || {};
        flash('lsy-cmsg', 'Checked: ' + r.sales + ' new sale' + (r.sales === 1 ? '' : 's') + ', ' + r.pushed + ' listing' + (r.pushed === 1 ? '' : 's') + ' updated' + (r.fixed ? ', ' + r.fixed + ' corrected' : '') + (r.errors ? ', ' + r.errors + ' problem' + (r.errors === 1 ? '' : 's') + ' (see Activity)' : '') + '.', r.errors);
      }).catch(function (er) { busy(b, false); flash('lsy-cmsg', er.message, true); });
    } else if (act === 'linker') {
      if (L.open) { L.open = false; drawLinker(); drawProducts(); } else openLinker();
    } else if (act === 'dolink') {
      doLink(b);
    } else if (act === 'unlink') {
      if (confirm('Unlink this product? Its listings stay as they are, but stop syncing.')) api('POST', 'unlink', { id: id }).then(setState);
    } else if (act === 'used') {
      if (confirm('Take 1 off every shop for this product (used in a break, damaged or kept)?')) { busy(b, true, '…'); api('POST', 'used', { id: id, qty: 1 }).then(setState).catch(function (er) { busy(b, false); alert(er.message); }); }
    } else if (act === 'logmore') {
      logMore = !logMore; drawLog();
    } else {
      UI.ext.forEach(function (x) { if (x.click) x.click(act, b); });
    }
  });
  document.getElementById('lsy').addEventListener('change', function (e) {
    var t = e.target;
    if (t.name === 'lsy-master') {
      var to = t.value;
      if (S.links.length && !confirm('Make ' + label(to) + ' the master? On the next check, every other shop is set to ' + label(to) + '\'s stock count.')) { drawShops(); return; }
      api('POST', 'settings', { master: to }).then(function (j) { L.open = false; setState(j); });
    } else if (t.dataset.row !== undefined) {
      L.rows[+t.dataset.row].on = t.checked; drawLinker();
    } else if (t.dataset.pick !== undefined) {
      var r = L.rows[+t.dataset.pick]; r.pick = +t.value; r.how = ''; r.on = r.pick >= 0; r.touched = true; drawLinker();
    } else if (t.id === 'lsy-all') {
      L.showAll = t.checked; drawLinker();
    } else {
      UI.ext.forEach(function (x) { if (x.change) x.change(t); });
    }
  });
  document.getElementById('lsy').addEventListener('input', function (e) {
    if (e.target.id === 'lsy-q') {
      L.q = e.target.value;
      clearTimeout(L.t);
      L.t = setTimeout(function () { var pos = e.target.selectionStart; drawLinker(); var q = $('lsy-q'); if (q) { q.focus(); q.setSelectionRange(pos, pos); } }, 250);
    }
  });

  // Keep the page fresh while it's open (not while the linker is open: it would lose picks).
  setInterval(function () {
    if (document.hidden || L.open) return;
    api('GET', 'state').then(setState).catch(function () {});
  }, 60000);

  draw();
})();
