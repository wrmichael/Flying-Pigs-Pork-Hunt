// Pork Hunt: splash + polling + real-time log / spot-'em +
// mode/band filters + Sty messenger dock (text only, no Morse).
(function () {
  var splash = document.getElementById('splash');
  var KEY = 'fphunt_splash_seen';
  function showSplash() { if (splash) splash.hidden = false; }
  function hideSplash() {
    if (splash) splash.hidden = true;
    try { localStorage.setItem(KEY, '1'); } catch (e) {}
  }
  var seen = false;
  try { seen = localStorage.getItem(KEY) === '1'; } catch (e) {}
  if (!seen) showSplash();
  var btn = document.getElementById('splashBtn');
  if (btn) btn.addEventListener('click', hideSplash);
  var about = document.getElementById('aboutBtn');
  if (about) about.addEventListener('click', showSplash);

  var modal = document.getElementById('huntModal');
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && splash && !splash.hidden) hideSplash();
    if (e.key === 'Escape') { hideSplash(); closeModal(); }
  });

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
  }
  function ageText(r) {
    if (r.left_min !== null && r.left_min !== undefined) return r.left_min + ' min left';
    return r.age_min <= 0 ? 'just now' : r.age_min + ' min ago';
  }
  function utcNow() {
    var d = new Date();
    return {date: d.toISOString().slice(0, 10),
      time: ('0' + d.getUTCHours()).slice(-2) + ('0' + d.getUTCMinutes()).slice(-2)};
  }
  function mapMode(m) {
    m = String(m || '').toUpperCase();
    if (['CW','SSB','AM','FT8','FT4'].indexOf(m) >= 0) return m;
    if (['FT2','PSK','PSK31','PSK63','RTTY','DIGI','DIGITAL','JS8']
        .indexOf(m) >= 0) return 'Digital';
    return 'CW';
  }

  // --- toast -------------------------------------------------
  var toastTimer = null;
  function showToast(html, sticky) {
    var t = document.getElementById('toast');
    if (!t) return;
    t.innerHTML = html + ' <button type="button" class="mini" id="toastClose">×</button>';
    t.hidden = false;
    document.getElementById('toastClose').addEventListener('click', hideToast);
    if (toastTimer) clearTimeout(toastTimer);
    if (!sticky) toastTimer = setTimeout(hideToast, 15000);
  }
  function hideToast() {
    var t = document.getElementById('toast');
    if (t) t.hidden = true;
  }

  // --- mode/band filters (persisted) --------------------------
  var modeFilter = '', bandFilter = '', lastHuntData = null;
  try {
    modeFilter = localStorage.getItem('fphunt_filter_mode') || '';
    bandFilter = localStorage.getItem('fphunt_filter_band') || '';
  } catch (e) {}
  function rowMatches(r) {
    if (bandFilter && r.band !== bandFilter) return false;
    if (modeFilter && !(window.FPModeFilter
        && window.FPModeFilter.matchesMode(r.mode, modeFilter))) return false;
    return true;
  }
  function renderBandChips(rows) {
    var el = document.getElementById('bandChips');
    if (!el) return;
    var bands = [];
    rows.forEach(function (r) {
      if (r.band && bands.indexOf(r.band) < 0) bands.push(r.band);
    });
    if (bandFilter && bands.indexOf(bandFilter) < 0) bands.push(bandFilter);
    var order = ['160M','80M','60M','40M','30M','20M','17M','15M','12M','10M','6M','2M'];
    bands.sort(function (a, b) { return order.indexOf(a) - order.indexOf(b); });
    el.innerHTML = [''].concat(bands).map(function (b) {
      return '<button type="button" class="chip'
        + (b === bandFilter ? ' active' : '') + '" data-band="' + esc(b)
        + '">' + (b || 'All bands') + '</button>';
    }).join('');
    el.querySelectorAll('.chip').forEach(function (chip) {
      chip.addEventListener('click', function () {
        bandFilter = chip.getAttribute('data-band') || '';
        try { localStorage.setItem('fphunt_filter_band', bandFilter); } catch (e) {}
        if (lastHuntData) renderHunt(lastHuntData);
      });
    });
  }
  document.querySelectorAll('#modeChips .chip').forEach(function (chip) {
    if ((chip.getAttribute('data-mode') || '') === modeFilter) {
      document.querySelectorAll('#modeChips .chip').forEach(function (c) {
        c.classList.remove('active');
      });
      chip.classList.add('active');
    }
    chip.addEventListener('click', function () {
      document.querySelectorAll('#modeChips .chip').forEach(function (c) {
        c.classList.remove('active');
      });
      chip.classList.add('active');
      modeFilter = chip.getAttribute('data-mode') || '';
      try { localStorage.setItem('fphunt_filter_mode', modeFilter); } catch (e) {}
      if (lastHuntData) renderHunt(lastHuntData);
    });
  });

  // --- rendering ---------------------------------------------
  function renderHunt(data) {
    var el = document.getElementById('huntList');
    if (!el) return;
    lastHuntData = data;
    renderBandChips(data.hunt);
    var rows = data.hunt.filter(rowMatches);
    var countEl = document.getElementById('huntCount');
    if (countEl) {
      var needed = rows.filter(function (r) { return r.score > 0; }).length;
      var txt = rows.length + ' piggie' + (rows.length === 1 ? '' : 's');
      if ((modeFilter || bandFilter) && rows.length !== data.hunt.length) {
        txt += ' of ' + data.hunt.length;
      }
      if (data.logged_in && needed) txt += ' - ' + needed + ' worth hunting for you';
      countEl.textContent = txt;
    }
    if (!data.hunt.length) {
      el.innerHTML = '<p class="empty">No piggies on the air right now. '
        + 'Spot yourself and start the hunt!</p>';
      return;
    }
    if (!rows.length) {
      el.innerHTML = '<p class="empty">No piggies match that filter right now - '
        + data.hunt.length + ' on the air in other modes/bands. '
        + 'Tap All modes / All bands to see everyone.</p>';
      return;
    }
    var h = '<div class="table-wrap"><table class="spots hunt"><thead><tr>'
      + '<th>Callsign</th><th class="num col-fp">FP#</th><th class="col-name">Name</th><th>State</th>'
      + '<th class="num">Freq kHz</th><th>Band</th><th>Mode</th><th>Where</th>'
      + '<th>Why hunt</th><th class="num">When</th>'
      + (data.logged_in ? '<th>Hunt</th>' : '') + '</tr></thead><tbody>';
    rows.forEach(function (r) {
      var cls = r.score >= 100 ? ' class="hot"' : (r.score > 0 ? ' class="warm"' : '');
      h += '<tr' + cls + '><td class="call">' + esc(r.call)
        + (r.is_you ? ' <span class="badge">you</span>' : '') + '</td>'
        + '<td class="num col-fp">' + (r.fpn > 0 ? r.fpn : '-') + '</td>'
        + '<td class="col-name">' + esc(r.name) + '</td><td>' + esc(r.state) + '</td>'
        + '<td class="num freq">' + Number(r.freq).toFixed(1) + '</td>'
        + '<td>' + esc(r.band) + '</td><td>' + esc(r.mode) + '</td><td>';
      r.sources.forEach(function (s) {
        h += '<span class="badge src-' + s.toLowerCase() + '">' + esc(s) + '</span> ';
      });
      if (r.spotter) h += '<span class="dim">de ' + esc(r.spotter) + '</span>';
      if (r.snr !== null && r.snr !== undefined)
        h += ' <span class="dim">' + r.snr + ' dB</span>';
      if (r.psk_rx || r.psk_heard_by) {
        h += '<span class="dim">heard by ' + (r.psk_rx || 1);
        if (r.psk_snr !== null && r.psk_snr !== undefined) {
          h += ', best ' + (r.psk_snr > 0 ? '+' : '') + r.psk_snr + ' dB';
          if (r.psk_heard_by) h += ' (' + esc(r.psk_heard_by) + ')';
        }
        h += '</span>';
      }
      h += '</td><td>';
      if (r.badges.length) {
        r.badges.forEach(function (b) {
          h += '<span class="badge ' + esc(b[0]) + '">' + esc(b[1]) + '</span> ';
        });
      } else if (r.worked_at) {
        h += '<span class="badge worked">Worked ✓ just now</span>';
      } else {
        h += '<span class="dim">' + (r.is_you ? "that's you - happy hunting!"
          : data.logged_in ? 'worked / no award need'
          : 'log in to see your needs') + '</span>';
      }
      if (r.comment) h += '<div class="comment">' + esc(r.comment) + '</div>';
      h += '</td><td class="num nowrap">' + esc(ageText(r)) + '</td>';
      if (data.logged_in) {
        h += '<td class="nowrap hunt-actions">';
        if (!r.is_you) {
          var dataAttr = esc(JSON.stringify(r));
          h += '<button type="button" class="mini primary log-btn" data-row="'
            + dataAttr + '">Log it</button> '
            + '<button type="button" class="mini spot-btn" data-row="'
            + dataAttr + '">Spot \'em</button>';
          if (r.worked_at) h += ' <span class="badge worked">Worked ✓</span>';
          if (r.spotted_at) {
            var t = new Date(r.spotted_at * 1000);
            h += ' <span class="badge spotted">Spotted ✓ '
              + ('0' + t.getUTCHours()).slice(-2) + ':'
              + ('0' + t.getUTCMinutes()).slice(-2) + 'Z</span>';
          }
        }
        h += '</td>';
      }
      h += '</tr>';
    });
    el.innerHTML = h + '</tbody></table></div>';
    bindRowButtons(el);
  }
  function progBar(label, n, of) {
    var pct = of > 0 ? Math.min(100, Math.round(n * 100 / of)) : 0;
    return '<div class="prog"><span class="prog-label">' + esc(label)
      + '</span><span class="bar"><span class="fill" style="width:' + pct
      + '%"></span></span><span class="prog-num">' + n + '/' + of + '</span></div>';
  }
  function renderProgress(data) {
    var el = document.getElementById('progressBody');
    if (!el || !data.progress) return;
    var p = data.progress;
    var h = progBar('WAS', p.was, 50)
      + progBar('WAS-' + p.year, p.was_year, 50)
      + progBar('CONUS', p.conus, 48)
      + (p.dx_next ? progBar('DX to ' + p.dx_next[1], p.dx, p.dx_next[0])
                   : progBar('DX Flying Pig', p.dx, 100))
      + '<p class="fineprint">' + p.pigs_worked + ' Flying Pigs worked.</p>';
    if (p.was_needed.length) {
      h += '<p class="fineprint">Still need:</p><div class="chips">'
        + p.was_needed.map(function (st) {
            return '<span class="chip">' + esc(st) + '</span>'; }).join('')
        + '</div>';
    } else {
      h += '<p class="notice">All 50 states - WAS complete! 🎉</p>';
    }
    el.innerHTML = h;
  }
  function renderRecent(data) {
    var el = document.getElementById('recentList');
    if (!el || !data.recent) return;
    if (!data.recent.length) {
      el.innerHTML = '<p class="empty">Nothing logged from Pork Hunt yet today. Go get one!</p>';
      return;
    }
    el.innerHTML = '<ul class="recent">' + data.recent.map(function (q) {
      return '<li><strong>' + esc(q.callsign) + '</strong> ' + esc(q.band)
        + ' ' + esc(q.mode) + ' ' + esc(q.spc || q.country)
        + ' <span class="dim">' + esc(q.utc) + 'Z</span> '
        + '<button type="button" class="mini danger undo-btn" data-qso-id="'
        + q.id + '">Undo</button></li>';
    }).join('') + '</ul>';
    bindUndo(el);
  }
  function renderChat(data) {
    var el = document.getElementById('chatPanel');
    if (!el || !data.chat.available) return;
    if (!data.chat.presence.length) {
      el.innerHTML = '<p class="empty">Nobody in the Sty right now.</p>';
      return;
    }
    el.innerHTML = '<div class="chips">'
      + data.chat.presence.map(function (p) {
          var h = '<span class="chip">' + esc(p.callsign);
          if (+p.is_bot) h += ' <span class="badge">BOT</span>';
          else if (+p.is_javelina) h += ' <span class="badge">Javelina</span>';
          return h + '</span>';
        }).join('')
      + '</div>';
  }
  function applyState(data) {
    if (!data || data.hunt === undefined) return;
    renderHunt(data); renderChat(data);
    renderProgress(data); renderRecent(data);
    if (data.csrf) window.FPHUNT_CSRF = data.csrf;
  }

  // --- API ----------------------------------------------------
  function post(fields) {
    var body = new URLSearchParams();
    Object.keys(fields).forEach(function (k) { body.set(k, fields[k]); });
    body.set('csrf', window.FPHUNT_CSRF || '');
    return fetch('api.php', {method: 'POST', credentials: 'same-origin',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: body.toString()}).then(function (r) { return r.json(); });
  }
  function formFields(form) {
    var f = {};
    new FormData(form).forEach(function (v, k) { f[k] = v; });
    if (!f.heard) f.heard = '';
    return f;
  }

  // --- modal --------------------------------------------------
  var modalRow = null;
  function fillForm(form, r) {
    var now = utcNow();
    var set = function (name, v) {
      var el = form.elements[name];
      if (el) el.value = v == null ? '' : v;
    };
    set('callsign', r.call || '');
    set('fp', r.fpn > 0 ? r.fpn : '');
    set('name', r.name || '');
    set('spc', (r.state && r.state.length === 2) ? r.state : '');
    set('country', r.country || '');
    set('khz', r.freq ? Number(r.freq).toFixed(1).replace(/\.0$/, '') : '');
    set('band', r.band || '');
    set('mode', mapMode(r.mode));
    set('rst_sent', '599'); set('rst_rcvd', '599');
    set('qso_date', now.date); set('utc', now.time);
    var comment = 'Pork Hunt';
    if (r.power) comment += ' ' + r.power + 'W';
    set('comment', comment);
    set('spot_comment', '');
    if (form.elements.heard) form.elements.heard.checked = false;
  }
  function openModal(r, focusAction) {
    modalRow = r;
    var form = document.getElementById('modalForm');
    fillForm(form, r);
    document.getElementById('modalTitle').textContent =
      (focusAction === 'spot' ? 'Spot ' : 'Log ') + r.call;
    document.getElementById('modalSub').textContent =
      [r.name, r.state || r.country, Number(r.freq).toFixed(1) + ' kHz',
       r.band, r.mode].filter(Boolean).join(' · ');
    var err = document.getElementById('modalError');
    err.hidden = true; err.textContent = '';
    modal.hidden = false;
    var first = form.elements[focusAction === 'spot' ? 'spot_comment' : 'rst_rcvd'];
    if (first) first.focus();
  }
  function closeModal() { if (modal) modal.hidden = true; }
  var cancel = document.getElementById('modalCancel');
  if (cancel) cancel.addEventListener('click', closeModal);
  if (modal) modal.addEventListener('click', function (e) {
    if (e.target === modal) closeModal();
  });

  function bindRowButtons(root) {
    root.querySelectorAll('.log-btn').forEach(function (b) {
      b.addEventListener('click', function () {
        openModal(JSON.parse(b.getAttribute('data-row')), 'log');
      });
    });
    root.querySelectorAll('.spot-btn').forEach(function (b) {
      b.addEventListener('click', function () {
        openModal(JSON.parse(b.getAttribute('data-row')), 'spot');
      });
    });
  }
  function bindUndo(root) {
    root.querySelectorAll('.undo-btn').forEach(function (b) {
      b.addEventListener('click', function () {
        post({action: 'undo', qso_id: b.getAttribute('data-qso-id')})
          .then(function (data) {
            applyState(data);
            showToast(esc(data.result && data.result.message
              || data.result && data.result.error || 'Undone.'));
          }).catch(function () { showToast('Undo failed - try again.'); });
      });
    });
  }
  bindRowButtons(document);
  bindUndo(document);

  // --- submit log / spot / both -------------------------------
  function submitHunt(form, action, confirmSameDay) {
    var fields = formFields(form);
    fields.action = action;
    if (confirmSameDay) fields.confirm_same_day = '1';
    return post(fields).then(function (data) {
      if (data.status === 'confirm_same_day') {
        if (window.confirm(data.result.error)) {
          return submitHunt(form, action, true);
        }
        return data;
      }
      applyState(data);
      var msgs = [];
      if (data.result && data.result.message) msgs.push(esc(data.result.message));
      if (data.result && data.result.error) msgs.push(esc(data.result.error));
      if (data.result && data.result.errors)
        msgs.push(data.result.errors.map(esc).join('<br>'));
      if (data.spot_message) msgs.push(esc(data.spot_message));
      if (data.error && !msgs.length) msgs.push(esc(data.error));
      var ok = data.ok || data.status === 'logged';
      if (ok && form.id === 'modalForm') closeModal();
      var html = msgs.join('<br>');
      if (data.status === 'logged' && data.result && data.result.qso_id) {
        html += ' <button type="button" class="mini danger" id="toastUndo"'
          + ' data-qso-id="' + data.result.qso_id + '">Undo</button>';
        if (action === 'log') {
          html += ' <button type="button" class="mini" id="toastSpot">'
            + 'Spot them for the other piggies?</button>';
        }
      }
      if (html) showToast(html, data.status === 'logged');
      var undo = document.getElementById('toastUndo');
      if (undo) undo.addEventListener('click', function () {
        post({action: 'undo', qso_id: undo.getAttribute('data-qso-id')})
          .then(function (d) {
            applyState(d);
            showToast(esc(d.result.message || d.result.error || 'Undone.'));
          });
      });
      var spotBtn = document.getElementById('toastSpot');
      if (spotBtn) spotBtn.addEventListener('click', function () {
        hideToast();
        // Reopen the same piggie in spot mode; heard is true -
        // they just worked them.
        if (modalRow) {
          openModal(modalRow, 'spot');
          var mf = document.getElementById('modalForm');
          if (mf.elements.heard) mf.elements.heard.checked = true;
        }
      });
      // Inline error in modal for validation failures.
      if (!ok && form.id === 'modalForm' && msgs.length) {
        var err = document.getElementById('modalError');
        err.innerHTML = msgs.join('<br>'); err.hidden = false;
      }
      return data;
    }).catch(function () {
      showToast('Network hiccup - nothing saved. Try again.');
    });
  }
  document.querySelectorAll('[data-hunt-action]').forEach(function (b) {
    b.addEventListener('click', function () {
      var form = b.closest('form');
      submitHunt(form, b.getAttribute('data-hunt-action'), false);
    });
  });

  // --- manual roster lookup -----------------------------------
  var manualCall = document.getElementById('manualCall');
  if (manualCall) {
    manualCall.addEventListener('change', function () {
      var call = manualCall.value.trim().toUpperCase();
      if (!call) return;
      post({action: 'lookup', callsign: call}).then(function (data) {
        var hint = document.getElementById('manualHint');
        var form = document.getElementById('manualForm');
        if (data.matches && data.matches.length) {
          var m = data.matches[0];
          if (!form.elements.fp.value) form.elements.fp.value = m.fpn;
          if (!form.elements.name.value) form.elements.name.value = m.name;
          if (!form.elements.spc.value) form.elements.spc.value = m.state;
          if (!form.elements.country.value) form.elements.country.value = m.country;
          if (hint) hint.textContent = '🐷 Flying Pig FP-' + m.fpn
            + (data.matches.length > 1
              ? ' (note: ' + data.matches.length + ' roster rows for this call)' : '');
        } else if (hint) {
          hint.textContent = 'Not in the roster - non-member, that is fine.';
        }
      }).catch(function () {});
    });
  }

  function poll() {
    fetch('api.php', {credentials: 'same-origin'})
      .then(function (r) { return r.json(); })
      .then(function (data) { if (data.ok) applyState(data); })
      .catch(function () { /* keep last render */ });
  }
  var secs = window.FPHUNT_POLL || 30;
  setInterval(poll, secs * 1000);


  // --- Sty messenger dock (text only, no Morse) --------------
  // Fixed dock over the shared chat tables: messages sent here
  // appear in /chat/ and vice versa. Incremental polling
  // (since-id): ~5s open, ~20s closed (unread badge only).
  var dock = document.getElementById('chatDock');
  if (dock) {
    var dockBar = document.getElementById('dockBar');
    var dockBody = document.getElementById('dockBody');
    var dockMsgs = document.getElementById('dockMsgs');
    var dockUnreadEl = document.getElementById('dockUnread');
    var dockPresenceEl = document.getElementById('dockPresence');
    var dockWhoEl = document.getElementById('dockWho');
    var dockOpen = false;
    try { dockOpen = localStorage.getItem('fphunt_dock_open') === '1'; } catch (e) {}
    var dockLastId = 0, dockUnread = 0, dockLoaded = false;
    var dockTimer = null, dockActive = false;
    function dockAtBottom() {
      return dockMsgs.scrollHeight - dockMsgs.scrollTop
        - dockMsgs.clientHeight < 40;
    }
    function dockScrollBottom() { dockMsgs.scrollTop = dockMsgs.scrollHeight; }
    function dockBadge() {
      dockUnreadEl.hidden = dockUnread === 0;
      dockUnreadEl.textContent = dockUnread > 99 ? '99+' : dockUnread;
    }
    function dockSetOpen(open, focus) {
      dockOpen = open;
      dock.classList.toggle('closed', !open);
      dockBody.hidden = !open;
      dockBar.setAttribute('aria-expanded', open ? 'true' : 'false');
      document.getElementById('dockToggle').textContent = open ? '▼' : '▲';
      try { localStorage.setItem('fphunt_dock_open', open ? '1' : '0'); } catch (e) {}
      if (open) {
        dockUnread = 0; dockBadge();
        dockScrollBottom();
        var input = document.getElementById('dockInput');
        if (focus && input) input.focus();
      }
      dockSchedule();
    }
    function dockPresenceText(presence) {
      var names = (presence || []).map(function (p) { return p.callsign; });
      dockPresenceEl.textContent = names.length
        ? names.length + ' here' : 'quiet right now';
      dockWhoEl.textContent = names.length
        ? 'In the Sty: ' + names.join(', ') : 'Nobody in the Sty yet';
      dockWhoEl.title = dockWhoEl.textContent;
    }
    function dockAppend(msgs, initial) {
      if (!msgs.length) {
        if (initial && !dockLoaded) {
          dockMsgs.innerHTML = '<p class="empty">No messages yet - say oink!</p>';
        }
        return;
      }
      if (!dockLoaded) dockMsgs.innerHTML = '';
      var stick = initial || (dockOpen && dockAtBottom());
      var fresh = 0;
      msgs.forEach(function (m) {
        if (m.id <= dockLastId && dockLoaded) return;
        dockLastId = Math.max(dockLastId, m.id);
        fresh++;
        var t = new Date(m.created_at * 1000);
        var when = ('0' + t.getUTCHours()).slice(-2) + ':'
          + ('0' + t.getUTCMinutes()).slice(-2) + 'Z';
        var badges = '';
        if (m.is_bot) badges = ' <span class="badge">BOT</span>';
        else if (m.is_javelina) badges = ' <span class="badge">Javelina</span>';
        else if (m.fpn > 0) badges = ' <span class="dim">FP-' + m.fpn + '</span>';
        var div = document.createElement('div');
        div.className = 'dock-msg';
        div.innerHTML = '<span class="who">' + esc(m.call) + '</span>' + badges
          + ' <span class="when">' + when + '</span><br>' + esc(m.body);
        dockMsgs.appendChild(div);
      });
      dockLoaded = true;
      if (stick) {
        dockScrollBottom();
        if (dockOpen) { dockUnread = 0; dockBadge(); }
      } else if (fresh && !initial) {
        dockUnread += fresh; dockBadge();
      }
    }
    function dockPoll() {
      post({action: 'chat_poll', after: dockLastId,
            active: dockActive ? '1' : ''})
        .then(function (data) {
          dockActive = false;
          if (!data.ok) return;
          if (!data.available) {
            dockMsgs.innerHTML = '<p class="empty">Chat tables not found yet.</p>';
            dockPresenceEl.textContent = 'unavailable';
            dockLoaded = true;
            return;
          }
          dockPresenceText(data.presence);
          dockAppend(data.messages || [], dockLastId === 0);
        })
        .catch(function () { /* keep last render */ })
        .then(dockSchedule);
    }
    function dockSchedule() {
      if (dockTimer) clearTimeout(dockTimer);
      var delay = document.hidden ? 30000 : (dockOpen ? 5000 : 20000);
      dockTimer = setTimeout(dockPoll, delay);
    }
    dockBar.addEventListener('click', function () { dockSetOpen(!dockOpen, true); });
    document.getElementById('dockClose').addEventListener('click', function () {
      dockSetOpen(false, false);
    });
    dockMsgs.addEventListener('scroll', function () {
      if (dockOpen && dockAtBottom() && dockUnread) {
        dockUnread = 0; dockBadge();
      }
    });
    dock.addEventListener('pointerdown', function () { dockActive = true; });
    var dockForm = document.getElementById('dockForm');
    if (dockForm) {
      dockForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var input = document.getElementById('dockInput');
        var body = input.value.trim();
        if (!body) return;
        input.value = '';
        dockActive = true;
        post({action: 'chat_send', body: body}).then(function (data) {
          if (data.ok && data.message) {
            dockAppend([data.message], false);
            dockScrollBottom();
          } else {
            input.value = body;
            showToast(esc(data.error || 'Message not sent.'));
          }
          dockPoll();
        }).catch(function () {
          input.value = body;
          showToast('Network hiccup - message not sent.');
        });
      });
    }
    dockSetOpen(dockOpen, false);
    dockPoll();
  }

  // Exposed for sample-screen rendering / debugging.
  window.FPHUNT = {openModal: openModal, showToast: showToast,
    applyState: applyState};
})();
