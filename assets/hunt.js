// Pork Hunt: splash + polling + real-time log / spot-'em.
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
    if (['CW','SSB','AM'].indexOf(m) >= 0) return m;
    if (['FT8','FT4','FT2','PSK','PSK31','PSK63','RTTY','DIGI','DIGITAL','JS8']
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

  // --- rendering ---------------------------------------------
  function renderHunt(data) {
    var el = document.getElementById('huntList');
    if (!el) return;
    if (!data.hunt.length) {
      el.innerHTML = '<p class="empty">No piggies on the air right now. '
        + 'Spot yourself and start the hunt!</p>';
      return;
    }
    var h = '<div class="table-wrap"><table class="spots hunt"><thead><tr>'
      + '<th>Callsign</th><th class="num col-fp">FP#</th><th class="col-name">Name</th><th>State</th>'
      + '<th class="num">Freq kHz</th><th>Band</th><th>Mode</th><th>Where</th>'
      + '<th>Why hunt</th><th class="num">When</th>'
      + (data.logged_in ? '<th>Hunt</th>' : '') + '</tr></thead><tbody>';
    data.hunt.forEach(function (r) {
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
    var h = '';
    if (data.chat.presence.length) {
      h += '<div class="chips">';
      data.chat.presence.forEach(function (p) {
        h += '<span class="chip">' + esc(p.callsign);
        if (+p.is_bot) h += ' <span class="badge">BOT</span>';
        else if (+p.is_javelina) h += ' <span class="badge">Javelina</span>';
        h += '</span>';
      });
      h += '</div>';
    } else {
      h += '<p class="empty">Nobody in the Sty right now.</p>';
    }
    if (data.chat.messages.length) {
      h += '<ul class="chatlog">';
      data.chat.messages.forEach(function (m) {
        var t = new Date(m.created_at * 1000);
        h += '<li><strong>' + esc(m.callsign) + '</strong> ' + esc(m.body)
          + ' <span class="dim">' + ('0' + t.getUTCHours()).slice(-2) + ':'
          + ('0' + t.getUTCMinutes()).slice(-2) + 'Z</span></li>';
      });
      h += '</ul>';
    }
    el.innerHTML = h;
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

  // Exposed for sample-screen rendering / debugging.
  window.FPHUNT = {openModal: openModal, showToast: showToast,
    applyState: applyState};
})();
