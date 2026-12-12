// Morse "Listen" helpers for the hunt-room dock: pure
// functions, no DOM/audio - loaded by the page and unit-tested
// under node (tests/morse-test.js). The dock keys new messages
// as "DE CALLSIGN message" via WebAudio when Listen is on;
// text always stays visible (messenger first, no hiding).
(function (root) {
  var CODE = {
    A:'.-', B:'-...', C:'-.-.', D:'-..', E:'.', F:'..-.', G:'--.',
    H:'....', I:'..', J:'.---', K:'-.-', L:'.-..', M:'--', N:'-.',
    O:'---', P:'.--.', Q:'--.-', R:'.-.', S:'...', T:'-', U:'..-',
    V:'...-', W:'.--', X:'-..-', Y:'-.--', Z:'--..',
    '1':'.----', '2':'..---', '3':'...--', '4':'....-', '5':'.....',
    '6':'-....', '7':'--...', '8':'---..', '9':'----.', '0':'-----',
    '.':'.-.-.-', ',':'--..--', '?':'..--..', '/':'-..-.', '=':'-...-',
    '-':'-....-', '+':'.-.-.', '(': '-.--.', ')':'-.--.-',
    "'":'.----.', '"':'.-..-.', ':':'---...', ';':'-.-.-.',
    '!':'-.-.--', '@':'.--.-.', '&':'.-...'
  };
  // Text actually keyed for a chat message: DE + call + body,
  // uppercased, unsupported characters dropped to spaces.
  function messageText(call, body) {
    var text = 'DE ' + String(call || '') + ' ' + String(body || '');
    return text.toUpperCase().replace(/[^A-Z0-9.,?\/=\-+()'":;!@& ]/g, ' ')
      .replace(/\s+/g, ' ').trim();
  }
  function clampWpm(wpm) {
    wpm = Number(wpm) || 18;
    return Math.max(5, Math.min(40, Math.round(wpm)));
  }
  // Element list [{on, ms}] at PARIS timing: dit = 1200/wpm ms,
  // dah = 3, intra-char gap 1, letter gap 3, word gap 7.
  function textToElements(text, wpm) {
    var dit = 1200 / clampWpm(wpm);
    var els = [];
    var words = String(text || '').toUpperCase().split(/\s+/).filter(Boolean);
    words.forEach(function (word, wi) {
      if (wi > 0) els.push({on: false, ms: dit * 7});
      var chars = word.split('').filter(function (c) { return CODE[c]; });
      chars.forEach(function (c, ci) {
        if (ci > 0) els.push({on: false, ms: dit * 3});
        CODE[c].split('').forEach(function (e, ei) {
          if (ei > 0) els.push({on: false, ms: dit});
          els.push({on: true, ms: dit * (e === '-' ? 3 : 1)});
        });
      });
    });
    return els;
  }
  function durationMs(text, wpm) {
    return textToElements(text, wpm).reduce(function (sum, e) {
      return sum + e.ms;
    }, 0);
  }
  // Should this incoming message be keyed? Only when Listen is
  // on, it's not backlog from page load, and it's not our own.
  function shouldKey(msg, ctx) {
    if (!ctx || !ctx.listen || ctx.initial) return false;
    if (!msg || !msg.body) return false;
    if (ctx.ownCall && String(msg.call || '').toUpperCase()
        === String(ctx.ownCall).toUpperCase()) return false;
    return true;
  }
  var api = { CODE: CODE, messageText: messageText,
    clampWpm: clampWpm, textToElements: textToElements,
    durationMs: durationMs, shouldKey: shouldKey };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.FPMorse = api;
})(typeof window !== 'undefined' ? window : this);
