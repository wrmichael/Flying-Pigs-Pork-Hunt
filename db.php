<?php
// ============================================================
// Flying Pigs Pork Hunt - database, session, hunt logic.
// Read-only dashboard over the shared was.sqlite: awards log
// (qsos), chat (presence/messages), spot page (spots /
// external_spots). Creates NO tables of its own; every panel
// degrades gracefully when its source tables are absent.
// Shares FPSESSION SSO with awards/chat/spot. PHP 7.4+.
// ============================================================
require_once __DIR__ . '/config.php';
define('FPHUNT_SESSION_NAME', 'FPSESSION');

function fphunt_session_start() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name(FPHUNT_SESSION_NAME);
    session_set_cookie_params(0, '/', '', false, true);
    session_start();
}
function fphunt_db() {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $path = trim((string)FPHUNT_WAS_DB_PATH);
    if ($path === '' || !is_readable($path)) return null;
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    return $pdo;
}
function fphunt_table_exists(PDO $pdo, $table) {
    try {
        $s = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=:t");
        $s->execute(array(':t' => $table));
        return (bool)$s->fetch();
    } catch (Exception $e) { return false; }
}
function fphunt_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function fphunt_norm_call($c) {
    $c = strtoupper(trim((string)$c));
    if (substr($c, -3) === '/SK') $c = substr($c, 0, -3);
    return $c;
}
function fphunt_csrf_token() {
    fphunt_session_start();
    if (empty($_SESSION['fphunt_csrf'])) $_SESSION['fphunt_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['fphunt_csrf'];
}
function fphunt_csrf_ok($t) {
    fphunt_session_start();
    return !empty($_SESSION['fphunt_csrf']) && is_string($t)
        && hash_equals($_SESSION['fphunt_csrf'], $t);
}

// --- Identity (same pattern as spot page) --------------------
function fphunt_lookup_member(PDO $pdo, $call, $fpn) {
    if (!fphunt_table_exists($pdo, 'members')) return null;
    try {
        $s = $pdo->prepare("SELECT * FROM members WHERE callsign=:c AND fpn=:f");
        $s->execute(array(':c' => $call, ':f' => abs((int)$fpn)));
        $r = $s->fetch();
        return $r ? $r : null;
    } catch (Exception $e) { return null; }
}
function fphunt_current_user($pdo) {
    fphunt_session_start();
    if (!empty($_SESSION['fphunt_call'])) {
        return array('call' => $_SESSION['fphunt_call'],
            'fpn' => (int)$_SESSION['fphunt_fpn'],
            'is_javelina' => !empty($_SESSION['fphunt_javelina']),
            'name' => isset($_SESSION['fphunt_name']) ? $_SESSION['fphunt_name'] : '',
            'state' => isset($_SESSION['fphunt_state']) ? $_SESSION['fphunt_state'] : '');
    }
    if ($pdo && !empty($_SESSION['fp_user']) && is_array($_SESSION['fp_user'])
        && !empty($_SESSION['fp_user']['call'])) {
        $u = $_SESSION['fp_user'];
        $isJav = !empty($u['is_javelina']);
        $fpn = $isJav ? 0 : abs((int)(isset($u['fpn']) ? $u['fpn'] : 0));
        if (!$isJav && $fpn < 1) return null;
        $call = fphunt_norm_call($u['call']);
        $name = isset($u['name']) ? (string)$u['name'] : ''; $state = '';
        if (!$isJav) {
            $m = fphunt_lookup_member($pdo, $call, $fpn);
            if ($m) {
                if ((int)$m['is_sk'] === 1) return null;
                $name = $m['firstname']; $state = $m['state'];
            }
        }
        fphunt_set_session($call, $fpn, $isJav, $name, $state, false);
        return fphunt_current_user($pdo);
    }
    return null;
}
function fphunt_set_session($call, $fpn, $isJav, $name, $state, $regen = true) {
    fphunt_session_start();
    if ($regen) session_regenerate_id(true);
    $_SESSION['fphunt_call'] = $call;
    $_SESSION['fphunt_fpn'] = (int)$fpn;
    $_SESSION['fphunt_javelina'] = $isJav ? 1 : 0;
    $_SESSION['fphunt_name'] = (string)$name;
    $_SESSION['fphunt_state'] = (string)$state;
}
function fphunt_logout() {
    fphunt_session_start();
    unset($_SESSION['fphunt_call'], $_SESSION['fphunt_fpn'],
        $_SESSION['fphunt_javelina'], $_SESSION['fphunt_name'],
        $_SESSION['fphunt_state'], $_SESSION['fp_user']);
}
// Login vs awards users / Javelina chat_users (same as chat/spot).
function fphunt_try_login(PDO $pdo, $call, $password) {
    $call = fphunt_norm_call($call);
    if (!preg_match('/^[A-Z0-9]{1,3}[0-9][A-Z0-9]{0,3}(\/[A-Z0-9]{1,4})?$/', $call)
        || $password === '') {
        return array(null, 'Enter your callsign and your awards/chat password.');
    }
    if (fphunt_table_exists($pdo, 'users')) {
        try {
            $s = $pdo->prepare("SELECT * FROM users WHERE callsign=:c ORDER BY fp_number ASC");
            $s->execute(array(':c' => $call));
            foreach ($s->fetchAll() as $user) {
                if (!password_verify($password, $user['password_hash'])) continue;
                $m = fphunt_lookup_member($pdo, $call, (int)$user['fp_number']);
                if (!$m) continue;
                if ((int)$m['is_sk'] === 1)
                    return array(null, $call . ' is a Silent Key. 73 and rest easy.');
                fphunt_set_session($call, (int)$m['fpn'], false, $m['firstname'], $m['state']);
                $_SESSION['fp_user'] = array('call' => $call,
                    'fpn' => -abs((int)$m['fpn']), 'name' => $m['firstname'],
                    'email' => isset($user['email']) ? $user['email'] : '',
                    'is_javelina' => 0);
                return array(fphunt_current_user($pdo), '');
            }
        } catch (Exception $e) { /* fall through */ }
    }
    if (fphunt_table_exists($pdo, 'chat_users')) {
        try {
            $s = $pdo->prepare("SELECT * FROM chat_users WHERE callsign=:c");
            $s->execute(array(':c' => $call));
            $jav = $s->fetch();
            if ($jav && password_verify($password, $jav['password_hash'])) {
                fphunt_set_session($call, 0, true, '', '');
                $_SESSION['fp_user'] = array('call' => $call, 'fpn' => 0,
                    'name' => '', 'email' => isset($jav['email']) ? $jav['email'] : '',
                    'is_javelina' => 1);
                return array(fphunt_current_user($pdo), '');
            }
        } catch (Exception $e) { /* generic error below */ }
    }
    return array(null, 'Callsign or password not recognised. FP members use your awards/chat password; Javelina use your chat password.');
}

// --- Awards reference data (mirrors awards app rules) --------
function fphunt_us_states() {
    return array('AL','AK','AZ','AR','CA','CO','CT','DE','FL','GA','HI','ID',
        'IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT',
        'NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC',
        'SD','TN','TX','UT','VT','VA','WA','WV','WI','WY');
}
function fphunt_canonical_spc($spc) {
    $spc = strtoupper(trim((string)$spc));
    if ($spc === 'DC') return 'MD'; // club rule, as in awards
    return in_array($spc, fphunt_us_states(), true) ? $spc : '';
}
function fphunt_is_us_canada($country) {
    $c = strtolower(trim((string)$country));
    return in_array($c, array('united states','usa','u.s.a.','us','canada'), true);
}
function fphunt_dx_levels() {
    return array(array(10,'Piglet'), array(25,'Hog'),
                 array(50,'Boar'), array(100,'Flying Pig'));
}

// Member's worked sets from the awards log. owner_fpn is stored
// NEGATIVE in qsos (Javelina 0). Standard = qso_date >= cutoff;
// year = current calendar year, no cutoff (awards rules).
function fphunt_worked_sets(PDO $pdo, $user, $year = null) {
    $year = $year === null ? (int)gmdate('Y') : (int)$year;
    $out = array('states' => array(), 'states_year' => array(),
        'countries' => array(), 'fpns' => array(), 'calls' => array(),
        'has_log' => false, 'year' => $year);
    if (!$user || !fphunt_table_exists($pdo, 'qsos')) return $out;
    $out['has_log'] = true;
    $ownerFpn = $user['is_javelina'] ? 0 : -abs((int)$user['fpn']);
    $s = $pdo->prepare("SELECT callsign,qso_date,spc,country,fp FROM qsos
        WHERE owner_call=:c AND owner_fpn=:f");
    $s->execute(array(':c' => $user['call'], ':f' => $ownerFpn));
    foreach ($s->fetchAll() as $r) {
        $d = trim((string)$r['qso_date']);
        $validDate = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $std = $validDate && $d >= FPHUNT_COUNT_FROM;
        $yr = $validDate && (int)substr($d, 0, 4) === $year;
        $spc = fphunt_canonical_spc($r['spc']);
        if ($spc !== '') {
            if ($std) $out['states'][$spc] = true;
            if ($yr) $out['states_year'][$spc] = true;
        }
        $country = trim((string)$r['country']);
        if ($std && $country !== '' && !fphunt_is_us_canada($country))
            $out['countries'][strtolower($country)] = $country;
        $fp = (int)preg_replace('/\D/', '', (string)$r['fp']);
        if ($fp > 0) $out['fpns'][$fp] = true;
        $out['calls'][fphunt_norm_call($r['callsign'])] = true;
    }
    return $out;
}
function fphunt_progress($worked) {
    $states = fphunt_us_states();
    $conus = array_diff($states, array('AK','HI'));
    $needed = array_values(array_diff($states, array_keys($worked['states'])));
    $neededYear = array_values(array_diff($states, array_keys($worked['states_year'])));
    $dxCount = count($worked['countries']);
    $next = null;
    foreach (fphunt_dx_levels() as $lv) {
        if ($dxCount < $lv[0]) { $next = $lv; break; }
    }
    return array(
        'was' => count($worked['states']), 'was_needed' => $needed,
        'was_year' => count($worked['states_year']),
        'was_year_needed' => $neededYear, 'year' => $worked['year'],
        'conus' => count(array_intersect($conus, array_keys($worked['states']))),
        'dx' => $dxCount, 'dx_next' => $next,
        'pigs_worked' => count($worked['fpns']));
}

// --- Hunt list: Sty + Wild spots, cross-referenced -----------
function fphunt_qrz_country(PDO $pdo, $call) {
    if (!fphunt_table_exists($pdo, 'qrz_cache')) return '';
    try {
        $s = $pdo->prepare("SELECT country FROM qrz_cache WHERE callsign=:c");
        $s->execute(array(':c' => $call));
        $r = $s->fetch();
        return $r ? trim((string)$r['country']) : '';
    } catch (Exception $e) { return ''; }
}
// Returns [rows, notes[]]. Each row normalised + badged + scored.
function fphunt_hunt_list(PDO $pdo, $user, $worked, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $rows = array(); $notes = array();
    $hasSty = fphunt_table_exists($pdo, 'spots');
    $hasWild = fphunt_table_exists($pdo, 'external_spots');
    if (!$hasSty && !$hasWild) {
        $notes[] = 'Spotting page tables not found yet - install the spot page at /spot/ and piggies on the air will appear here.';
        return array(array(), $notes);
    }
    if ($hasSty) {
        $s = $pdo->prepare("SELECT * FROM spots WHERE ended_at IS NULL
            AND expires_at > :now ORDER BY updated_at DESC");
        $s->execute(array(':now' => $now));
        foreach ($s->fetchAll() as $r) {
            $rows[] = array('call' => fphunt_norm_call($r['callsign']),
                'fpn' => (int)$r['fpn'], 'name' => $r['name'],
                'state' => strtoupper(trim((string)$r['state'])),
                'freq' => (float)$r['freq_khz'], 'band' => $r['band'],
                'mode' => $r['mode'],
                'power' => $r['power_w'] === null ? null : (float)$r['power_w'],
                'comment' => $r['comment'], 'sources' => array('Sty'),
                'spotter' => '', 'snr' => null,
                'psk_rx' => 0, 'psk_snr' => null, 'psk_heard_by' => '',
                'age_min' => max(0, (int)round(($now - (int)$r['updated_at']) / 60)),
                'left_min' => max(0, (int)ceil(((int)$r['expires_at'] - $now) / 60)),
                'seen' => (int)$r['updated_at']);
        }
    } else {
        $notes[] = 'Sty self-spots unavailable (spot page not installed yet).';
    }
    if ($hasWild) {
        $since = $now - (int)FPHUNT_WILD_WINDOW_MIN * 60;
        $s = $pdo->prepare("SELECT * FROM external_spots
            WHERE last_seen >= :since ORDER BY last_seen DESC");
        $s->execute(array(':since' => $since));
        foreach ($s->fetchAll() as $r) {
            $srcRaw = strtolower((string)$r['source']);
            $src = $srcRaw === 'rbn' ? 'RBN'
                : ($srcRaw === 'psk' ? 'PSK' : 'Cluster');
            $isPsk = $srcRaw === 'psk';
            $rows[] = array('call' => fphunt_norm_call($r['callsign']),
                'fpn' => (int)$r['fpn'], 'name' => $r['name'],
                'state' => strtoupper(trim((string)$r['state'])),
                'freq' => (float)$r['freq_khz'], 'band' => $r['band'],
                'mode' => $r['mode'], 'power' => null,
                'comment' => $r['comment'], 'sources' => array($src),
                'spotter' => $isPsk ? '' : $r['spotter'],
                'snr' => (!$isPsk && $r['snr'] !== null) ? (int)$r['snr'] : null,
                'psk_rx' => $isPsk && isset($r['rx_count'])
                    ? (int)$r['rx_count'] : 0,
                'psk_snr' => ($isPsk && $r['snr'] !== null)
                    ? (int)$r['snr'] : null,
                'psk_heard_by' => $isPsk ? $r['spotter'] : '',
                'age_min' => max(0, (int)round(($now - (int)$r['last_seen']) / 60)),
                'left_min' => null, 'seen' => (int)$r['last_seen']);
        }
    } else {
        $notes[] = 'Wild (RBN/cluster/PSK) spots unavailable (spot page not installed yet).';
    }
    // Merge same piggie within ~1 kHz (Sty + Wild = one row).
    $merged = array();
    foreach ($rows as $r) {
        $hit = null;
        foreach ($merged as $i => $m) {
            if ($m['call'] !== $r['call']) continue;
            $df = abs($m['freq'] - $r['freq']);
            // Digital watering holes are ~3 kHz wide; PSK report
            // freq includes the audio offset, so digi rows merge
            // across the segment on the same band.
            $digi = fphunt_mode_class($m['mode']) === 'DIGI'
                || fphunt_mode_class($r['mode']) === 'DIGI'
                || in_array('PSK', $r['sources'], true)
                || in_array('PSK', $m['sources'], true);
            if ($df <= 1.0 || ($digi && $m['band'] === $r['band'] && $df <= 4.0)) {
                $hit = $i; break;
            }
        }
        if ($hit === null) { $merged[] = $r; continue; }
        $m = &$merged[$hit];
        $m['sources'] = array_values(array_unique(array_merge($m['sources'], $r['sources'])));
        // Specific mode (FT8) beats generic (FT8/FT4, DIGI).
        $generic = array('', 'FT8/FT4', 'DIGI', 'DIGITAL', 'DATA');
        if (in_array(strtoupper($m['mode']), $generic, true)
            && !in_array(strtoupper($r['mode']), $generic, true)) {
            $m['mode'] = $r['mode'];
        }
        if ($r['seen'] > $m['seen']) {
            $m['seen'] = $r['seen']; $m['age_min'] = $r['age_min'];
            $m['freq'] = $r['freq']; $m['band'] = $r['band'] ?: $m['band'];
            if ($r['mode'] !== ''
                && !in_array(strtoupper($r['mode']), $generic, true)) {
                $m['mode'] = $r['mode'];
            } elseif ($m['mode'] === '') {
                $m['mode'] = $r['mode'];
            }
        }
        if (!empty($r['psk_rx']) || $r['psk_heard_by'] !== '') {
            $m['psk_rx'] = $r['psk_rx'];
            $m['psk_snr'] = $r['psk_snr'];
            $m['psk_heard_by'] = $r['psk_heard_by'];
        }
        if ($m['power'] === null) $m['power'] = $r['power'];
        if ($m['comment'] === '') $m['comment'] = $r['comment'];
        if ($m['spotter'] === '') $m['spotter'] = $r['spotter'];
        if ($m['snr'] === null) $m['snr'] = $r['snr'];
        if ($m['left_min'] === null) $m['left_min'] = $r['left_min'];
        if ($m['name'] === '') $m['name'] = $r['name'];
        if ($m['state'] === '') $m['state'] = $r['state'];
        unset($m);
    }
    // Real-time hunt state: piggies this member just logged /
    // spotted from Pork Hunt (tables created lazily on write).
    $workedToday = array(); $spottedByYou = array();
    if ($user && fphunt_table_exists($pdo, 'hunt_logs')) {
        try {
            $since = strtotime(gmdate('Y-m-d', $now) . ' 00:00:00 UTC');
            $s = $pdo->prepare("SELECT callsign, MAX(created_at) AS t
                FROM hunt_logs WHERE owner_call=:oc AND created_at>=:since
                GROUP BY callsign");
            $s->execute(array(':oc'=>$user['call'], ':since'=>$since));
            foreach ($s->fetchAll() as $x) $workedToday[$x['callsign']] = (int)$x['t'];
        } catch (Exception $e) { /* badge only */ }
    }
    if ($user && fphunt_table_exists($pdo, 'hunt_spots')) {
        try {
            $s = $pdo->prepare("SELECT callsign, MAX(created_at) AS t
                FROM hunt_spots WHERE actor_call=:ac
                  AND status IN ('sent','test_ok') AND created_at>=:since
                GROUP BY callsign");
            $s->execute(array(':ac'=>$user['call'], ':since'=>$now - 3600));
            foreach ($s->fetchAll() as $x) $spottedByYou[$x['callsign']] = (int)$x['t'];
        } catch (Exception $e) { /* badge only */ }
    }
    // Cross-reference against the hunter's log.
    foreach ($merged as &$r) {
        $r['badges'] = array(); $r['score'] = 0;
        $r['is_you'] = $user && $r['call'] === $user['call']
            && ($user['is_javelina'] || $r['fpn'] === (int)$user['fpn']);
        $r['worked_at'] = isset($workedToday[$r['call']])
            ? $workedToday[$r['call']] : null;
        $r['spotted_at'] = isset($spottedByYou[$r['call']])
            ? $spottedByYou[$r['call']] : null;
        // Country for quick-log prefill (any viewer state).
        $spc0 = fphunt_canonical_spc($r['state']);
        $r['country'] = '';
        if ($spc0 === '' && $r['state'] !== '' && strlen($r['state']) > 2)
            $r['country'] = ucwords(strtolower($r['state']));
        if ($r['country'] === '') $r['country'] = fphunt_qrz_country($pdo, $r['call']);
        if ($user && $worked['has_log'] && !$r['is_you']) {
            $spc = fphunt_canonical_spc($r['state']);
            if ($spc !== '' && !isset($worked['states'][$spc])) {
                $r['badges'][] = array('needed-state', 'Needed state: ' . $spc);
                $r['score'] += 100;
            } elseif ($spc !== '' && !isset($worked['states_year'][$spc])) {
                $r['badges'][] = array('needed-year',
                    'Needed for WAS-' . $worked['year'] . ': ' . $spc);
                $r['score'] += 60;
            }
            $country = $r['country'];
            if ($country !== '' && !fphunt_is_us_canada($country)
                && !isset($worked['countries'][strtolower($country)])) {
                $r['badges'][] = array('needed-country', 'Needed country: ' . $country);
                $r['score'] += 80;
            }
            if ($r['fpn'] > 0 && !isset($worked['fpns'][$r['fpn']])
                && !isset($worked['calls'][$r['call']])) {
                $r['badges'][] = array('new-pig', 'New piggie for you');
                $r['score'] += 40;
            }
        }
        if ($r['worked_at'] !== null && !$r['is_you']) $r['score'] = -5;
        if ($r['is_you']) $r['score'] = -10;
    }
    unset($r);
    usort($merged, function ($a, $b) {
        if ($a['score'] !== $b['score']) return $b['score'] - $a['score'];
        return $b['seen'] - $a['seen'];
    });
    return array($merged, $notes);
}

// --- Chat panel ------------------------------------------------
function fphunt_chat_panel(PDO $pdo, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $out = array('available' => false, 'presence' => array(), 'messages' => array());
    if (!fphunt_table_exists($pdo, 'presence')
        && !fphunt_table_exists($pdo, 'messages')) return $out;
    $out['available'] = true;
    if (fphunt_table_exists($pdo, 'presence')) {
        $since = $now - (int)FPHUNT_PRESENCE_SECONDS;
        $s = $pdo->prepare("SELECT callsign,fpn,is_bot,is_javelina FROM presence
            WHERE last_seen >= :since ORDER BY is_bot ASC, callsign ASC");
        $s->execute(array(':since' => $since));
        $out['presence'] = $s->fetchAll();
    }
    if (fphunt_table_exists($pdo, 'messages')) {
        $s = $pdo->query("SELECT callsign,fpn,body,created_at FROM messages
            ORDER BY id DESC LIMIT 5");
        $out['messages'] = array_reverse($s->fetchAll());
    }
    return $out;
}
// Filter-chip class for a mode: 'CW' | 'SSB' (all voice) |
// 'DIGI' (FT8/FT4/PSK/RTTY/...) | '' (unknown, All only).
// Mirrors assets/mode-filter.js - keep in sync.
function fphunt_mode_class($mode) {
    $m = strtoupper(trim((string)$mode));
    if ($m === 'CW') return 'CW';
    if (in_array($m, array('SSB','USB','LSB','AM','FM'), true)) return 'SSB';
    if (in_array($m, array('FT8','FT4','FT2','PSK','PSK31','PSK63',
        'PSK125','RTTY','DIGI','DIGITAL','DATA','JS8','JT65','JT9',
        'MSK144','SSTV','OLIVIA','CONTESTIA','MFSK','FT8/FT4'), true)
        || strpos($m, 'PSK') === 0) return 'DIGI';
    return '';
}
function fphunt_age_text($ageMin, $leftMin) {
    if ($leftMin !== null) return $leftMin . ' min left';
    if ($ageMin <= 0) return 'just now';
    return $ageMin . ' min ago';
}

// --- Sty messenger dock (text only, no Morse) -----------------
// Same shared tables as the chat app (/chat/): messages
// (id, fpn POSITIVE, callsign, body, created_at) and presence
// (callsign PK, fpn, session_id, joined_at, last_seen,
// last_active, is_bot, is_javelina). There is no Morse flag
// column: a typed chat message is stored as plain body text
// and the chat page keys it in Morse for those who want that.
// Hunt-sent messages are therefore identical rows; the hunt
// side simply never plays Morse. Length/trim rules match the
// chat app exactly (trim, empty refused, 500-byte cap).
define('FPHUNT_CHAT_MAX_CHARS', 500);
define('FPHUNT_CHAT_HISTORY', 50);

function fphunt_chat_available(PDO $pdo) {
    return fphunt_table_exists($pdo, 'messages');
}
// Presence list (fresh heartbeats only), chat-panel shape.
function fphunt_chat_presence(PDO $pdo, $now = null) {
    $now = $now === null ? time() : (int)$now;
    if (!fphunt_table_exists($pdo, 'presence')) return array();
    try {
        $s = $pdo->prepare("SELECT callsign,fpn,is_bot,is_javelina
            FROM presence WHERE last_seen >= :since
            ORDER BY is_bot ASC, callsign ASC");
        $s->execute(array(':since' => $now - (int)FPHUNT_PRESENCE_SECONDS));
        return $s->fetchAll();
    } catch (Exception $e) { return array(); }
}
function fphunt_chat_shape($r) {
    return array(
        'id' => (int)$r['id'],
        'call' => $r['callsign'],
        'fpn' => (int)$r['fpn'],
        'body' => $r['body'],
        'created_at' => (int)$r['created_at'],
        'is_bot' => !empty($r['is_bot']),
        // fpn 0 = Javelina (or club station); presence flag wins.
        'is_javelina' => !empty($r['is_javelina'])
            || ((int)$r['fpn'] === 0 && $r['callsign'] !== 'W8PIG'),
    );
}
// Incremental fetch: $after = 0 returns the latest history
// page; otherwise messages with id > $after, oldest first.
function fphunt_chat_messages(PDO $pdo, $after = 0, $limit = 200) {
    if (!fphunt_chat_available($pdo)) return array();
    $after = max(0, (int)$after);
    $join = fphunt_table_exists($pdo, 'presence')
        ? "LEFT JOIN presence p ON p.callsign = m.callsign AND p.fpn = m.fpn"
        : "";
    $botCol = $join !== '' ? "p.is_bot, p.is_javelina" : "0 AS is_bot, 0 AS is_javelina";
    try {
        if ($after === 0) {
            $s = $pdo->prepare("SELECT m.id,m.callsign,m.fpn,m.body,
                m.created_at,$botCol FROM messages m $join
                ORDER BY m.id DESC LIMIT :n");
            $s->bindValue(':n', FPHUNT_CHAT_HISTORY, PDO::PARAM_INT);
            $s->execute();
            $rows = array_reverse($s->fetchAll());
        } else {
            $s = $pdo->prepare("SELECT m.id,m.callsign,m.fpn,m.body,
                m.created_at,$botCol FROM messages m $join
                WHERE m.id > :a ORDER BY m.id ASC LIMIT :n");
            $s->bindValue(':a', $after, PDO::PARAM_INT);
            $s->bindValue(':n', max(1, min(200, (int)$limit)), PDO::PARAM_INT);
            $s->execute();
            $rows = $s->fetchAll();
        }
    } catch (Exception $e) { return array(); }
    return array_map('fphunt_chat_shape', $rows);
}
// Heartbeat: a logged-in hunt viewer counts as present in the
// Sty, with the chat app's semantics (last_seen = browser
// open, last_active = real interaction). One seat per
// callsign: if another live session holds the seat (e.g. the
// chat open on their phone), hunt does NOT steal it - they
// are already shown present via that session, and stealing
// would boot their chat tab. Same session (same browser,
// FPSESSION) updates in place. Returns true if present.
function fphunt_chat_heartbeat(PDO $pdo, $user, $active = false,
                               $now = null, $sessionId = null) {
    if (!$user || !fphunt_table_exists($pdo, 'presence')) return false;
    $now = $now === null ? time() : (int)$now;
    if ($sessionId === null) {
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            fphunt_session_start();
        }
        $sessionId = session_id();
    }
    try {
        $s = $pdo->prepare("SELECT session_id,last_seen,is_bot
            FROM presence WHERE callsign = :c");
        $s->execute(array(':c' => $user['call']));
        $row = $s->fetch();
        if ($row && (int)$row['is_bot'] === 0
            && $row['session_id'] !== '' && $row['session_id'] !== $sessionId
            && ($now - (int)$row['last_seen']) < 120) {
            return true; // live seat elsewhere; don't steal it
        }
        $fpn = $user['is_javelina'] ? 0 : abs((int)$user['fpn']);
        if ($row) {
            $sql = $active
                ? "UPDATE presence SET fpn=:f, session_id=:s,
                     last_seen=:t, last_active=:t, is_bot=0, is_javelina=:j
                   WHERE callsign=:c"
                : "UPDATE presence SET fpn=:f, session_id=:s,
                     last_seen=:t, is_bot=0, is_javelina=:j
                   WHERE callsign=:c";
            $pdo->prepare($sql)->execute(array(':f'=>$fpn, ':s'=>$sessionId,
                ':t'=>$now, ':j'=>$user['is_javelina'] ? 1 : 0,
                ':c'=>$user['call']));
        } else {
            $pdo->prepare("INSERT INTO presence (callsign,fpn,session_id,
                joined_at,last_seen,last_active,is_bot,is_javelina)
                VALUES (:c,:f,:s,:t,:t,:t,0,:j)")
                ->execute(array(':c'=>$user['call'], ':f'=>$fpn,
                    ':s'=>$sessionId, ':t'=>$now,
                    ':j'=>$user['is_javelina'] ? 1 : 0));
        }
        return true;
    } catch (Exception $e) { return false; }
}
// Send a plain-text message exactly as the chat app stores a
// typed one. Returns [status, messageRowOrError].
function fphunt_chat_send(PDO $pdo, $user, $body, $now = null) {
    if (!$user) return array('logged_out', 'Log in to chat.');
    if (!fphunt_chat_available($pdo)) {
        return array('unavailable', 'Chat tables not found yet.');
    }
    $now = $now === null ? time() : (int)$now;
    $body = trim(str_replace("\0", '', (string)$body));
    if ($body === '') return array('empty', 'Type a message first.');
    if (strlen($body) > FPHUNT_CHAT_MAX_CHARS) {
        $body = substr($body, 0, FPHUNT_CHAT_MAX_CHARS);
    }
    $fpn = $user['is_javelina'] ? 0 : abs((int)$user['fpn']);
    try {
        $pdo->prepare("INSERT INTO messages (fpn,callsign,body,created_at)
            VALUES (:f,:c,:b,:t)")
            ->execute(array(':f'=>$fpn, ':c'=>$user['call'],
                ':b'=>$body, ':t'=>$now));
    } catch (Exception $e) {
        return array('error', 'Message could not be saved.');
    }
    $id = (int)$pdo->lastInsertId();
    fphunt_chat_heartbeat($pdo, $user, true, $now);
    return array('sent', fphunt_chat_shape(array(
        'id'=>$id, 'callsign'=>$user['call'], 'fpn'=>$fpn,
        'body'=>$body, 'created_at'=>$now,
        'is_bot'=>0, 'is_javelina'=>$user['is_javelina'] ? 1 : 0)));
}
