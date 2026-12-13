<?php
// ============================================================
// Flying Pigs Pork Hunt - database, session, hunt logic.
// Dashboard over the shared was.sqlite: awards log (qsos),
// spot page (spots / external_spots), plus Pork Hunt's own
// chat rooms (hunt_rooms/hunt_messages/hunt_presence, lazy).
// Every panel degrades gracefully when its tables are absent
// or the DB is read-only.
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
// FP numbers are NEGATIVE everywhere (Wayne, 2026-12-13):
// displayed, session/API, hunt chat presence/messages, and
// the awards log (owner_fpn / qsos.fp, already negative).
// Javelina/club = 0. Inputs of either sign normalise via
// -abs(); roster/spot rows of either sign match by ABS.
function fphunt_fpn($v) { return -abs((int)$v); }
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
        // Roster fpn sign varies by source; match magnitude.
        $s = $pdo->prepare("SELECT * FROM members WHERE callsign=:c AND ABS(fpn)=CAST(:f AS INTEGER)");
        $s->execute(array(':c' => $call, ':f' => abs((int)$fpn)));
        $r = $s->fetch();
        return $r ? $r : null;
    } catch (Exception $e) { return null; }
}
function fphunt_current_user($pdo) {
    fphunt_session_start();
    if (!empty($_SESSION['fphunt_call'])) {
        $sessFpn = !empty($_SESSION['fphunt_javelina']) ? 0
            : fphunt_fpn(isset($_SESSION['fphunt_fpn'])
                ? $_SESSION['fphunt_fpn'] : 0);
        $_SESSION['fphunt_fpn'] = $sessFpn; // migrate legacy +
        return array('call' => $_SESSION['fphunt_call'],
            'fpn' => $sessFpn,
            'is_javelina' => !empty($_SESSION['fphunt_javelina']),
            'name' => isset($_SESSION['fphunt_name']) ? $_SESSION['fphunt_name'] : '',
            'state' => isset($_SESSION['fphunt_state']) ? $_SESSION['fphunt_state'] : '');
    }
    if ($pdo && !empty($_SESSION['fp_user']) && is_array($_SESSION['fp_user'])
        && !empty($_SESSION['fp_user']['call'])) {
        $u = $_SESSION['fp_user'];
        $isJav = !empty($u['is_javelina']);
        $fpn = $isJav ? 0 : fphunt_fpn(isset($u['fpn']) ? $u['fpn'] : 0);
        if (!$isJav && $fpn === 0) return null;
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
    $_SESSION['fphunt_fpn'] = $isJav ? 0 : fphunt_fpn($fpn);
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
                    'fpn' => fphunt_fpn($m['fpn']), 'name' => $m['firstname'],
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
    $ownerFpn = $user['is_javelina'] ? 0 : fphunt_fpn($user['fpn']);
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
        if ($fp > 0) $out['fpns'][-$fp] = true; // negative keys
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
                'fpn' => fphunt_fpn($r['fpn']), 'name' => $r['name'],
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
                'fpn' => fphunt_fpn($r['fpn']), 'name' => $r['name'],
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
            && ($user['is_javelina']
                || $r['fpn'] === fphunt_fpn($user['fpn']));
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
            if ($r['fpn'] !== 0 && !isset($worked['fpns'][$r['fpn']])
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

// --- Chat panel (slim, in page flow) --------------------------
// Hunt HQ presence summary; the dock does the real chatting.
function fphunt_chat_panel(PDO $pdo, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $out = array('available' => false, 'enabled' => true,
                 'presence' => array(), 'messages' => array(),
                 'rooms' => array(),
                 'room_name' => fphunt_chat_room_name($pdo));
    if (!fphunt_chat_ensure($pdo, $now)) return $out;
    $out['enabled'] = (bool)fphunt_chat_settings($pdo)['chat_enabled'];
    if (!$out['enabled']) return $out;
    $out['available'] = true;
    $out['presence'] = fphunt_chat_presence($pdo, 1, $now);
    $msgs = fphunt_chat_messages($pdo, 1, 0, 5, $now);
    $out['messages'] = array_slice($msgs, -5);
    $out['rooms'] = fphunt_chat_rooms($pdo, $now);
    return $out;
}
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

// --- Hunt chat rooms (own rooms, NOT the Sty Morse chat) ----
// Pork Hunt's dock is its own multi-room text messenger in the
// shared was.sqlite: hunt_rooms / hunt_messages /
// hunt_presence, created lazily on first use. Default room
// (id 1, FPHUNT_CHAT_ROOM_NAME, "Hunt HQ") always exists and
// cannot be closed. Logged-in members create public rooms
// (no passwords/private rooms in v1); logged-out visitors
// read Hunt HQ only. Presence = the room you're viewing.
// Messages older than the retention setting (default 7
// days) are pruned; idle non-default rooms auto-archive
// after the archive setting (default 7 days, hidden, room
// data retained) - both via throttled housekeeping on poll.
// Admins adjust these on admin.php (hunt_settings table).
// Creator
// or a club admin can close a room sooner. The Sty Morse
// chat (/chat/) is a separate room, linked from the dock.
define('FPHUNT_CHAT_MAX_CHARS', 500);
define('FPHUNT_CHAT_HISTORY', 50);
define('FPHUNT_ROOM_NAME_MAX', 40);
define('FPHUNT_ROOM_TOPIC_MAX', 80);

function fphunt_chat_column_exists(PDO $pdo, $table, $col) {
    try {
        foreach ($pdo->query("PRAGMA table_info($table)") as $r) {
            if ($r['name'] === $col) return true;
        }
    } catch (Exception $e) {}
    return false;
}
// Create/seed hunt chat tables. Returns false when the DB is
// read-only/absent so the dock degrades instead of crashing.
// Handles a pre-room hunt_messages/hunt_presence defensively
// (adds room_id); the Sty-dock version never deployed, so in
// practice this is a fresh install.
function fphunt_chat_ensure(PDO $pdo, $now = null) {
    static $done = array();
    $key = spl_object_hash($pdo);
    if (isset($done[$key])) return $done[$key];
    $now = $now === null ? time() : (int)$now;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS hunt_rooms (
            id INTEGER PRIMARY KEY, name TEXT NOT NULL,
            name_key TEXT NOT NULL UNIQUE, topic TEXT NOT NULL DEFAULT '',
            creator_call TEXT NOT NULL DEFAULT '',
            created_at INTEGER NOT NULL, last_activity INTEGER NOT NULL,
            archived INTEGER NOT NULL DEFAULT 0,
            is_default INTEGER NOT NULL DEFAULT 0)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS hunt_messages (
            id INTEGER PRIMARY KEY, room_id INTEGER NOT NULL DEFAULT 1,
            fpn INTEGER NOT NULL DEFAULT 0, callsign TEXT NOT NULL,
            is_javelina INTEGER NOT NULL DEFAULT 0,
            body TEXT NOT NULL, created_at INTEGER NOT NULL)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS hunt_presence (
            callsign TEXT PRIMARY KEY, room_id INTEGER NOT NULL DEFAULT 1,
            fpn INTEGER NOT NULL DEFAULT 0,
            is_javelina INTEGER NOT NULL DEFAULT 0,
            session_id TEXT NOT NULL DEFAULT '',
            joined_at INTEGER NOT NULL, last_seen INTEGER NOT NULL,
            last_active INTEGER NOT NULL)");
        if (!fphunt_chat_column_exists($pdo, 'hunt_messages', 'room_id')) {
            $pdo->exec("ALTER TABLE hunt_messages
                ADD COLUMN room_id INTEGER NOT NULL DEFAULT 1");
        }
        if (!fphunt_chat_column_exists($pdo, 'hunt_presence', 'room_id')) {
            $pdo->exec("ALTER TABLE hunt_presence
                ADD COLUMN room_id INTEGER NOT NULL DEFAULT 1");
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_hunt_messages_room
            ON hunt_messages(room_id, id)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS hunt_settings (
            key TEXT PRIMARY KEY, value TEXT NOT NULL)");
        // Seed the default room (id 1). If a room with that name
        // somehow exists under another id, leave it; id 1 wins
        // as the default by is_default flag below.
        $s = $pdo->prepare("INSERT OR IGNORE INTO hunt_rooms
            (id,name,name_key,topic,creator_call,created_at,
             last_activity,archived,is_default)
            VALUES (1,:n,:k,'','',:t,:t,0,1)");
        $roomName = fphunt_chat_settings($pdo)['room_name'];
        $s->execute(array(':n'=>$roomName,
            ':k'=>fphunt_room_name_key($roomName),
            ':t'=>$now));
        // One-time sign migration for hunt-owned chat rows
        // written before FP numbers went negative (guarded
        // existence check; steady state stays read-only).
        foreach (array('hunt_presence', 'hunt_messages') as $t) {
            if ($pdo->query("SELECT 1 FROM $t WHERE fpn > 0 LIMIT 1")->fetch()) {
                $pdo->exec("UPDATE $t SET fpn = -ABS(fpn) WHERE fpn > 0");
            }
        }
        $done[$key] = true;
    } catch (Exception $e) {
        $done[$key] = false;
    }
    return $done[$key];
}
function fphunt_chat_available(PDO $pdo) {
    return fphunt_table_exists($pdo, 'hunt_rooms')
        && fphunt_table_exists($pdo, 'hunt_messages');
}

// --- Hunt chat settings (admin-adjustable, hunt_settings) ---
// Factory defaults come from config.php constants; admins
// override live on admin.php. Bounds enforced on read+write.
function fphunt_chat_setting_bounds() {
    return array(
        'archive_days'   => array(1, 90),
        'retention_days' => array(1, 90),
        'max_rooms'      => array(1, 20),
        'cooldown_min'   => array(0, 1440),
        'max_msg_bytes'  => array(100, 2000),
    );
}
function fphunt_chat_setting_defaults() {
    return array(
        'archive_days'   => (int)FPHUNT_ROOM_ARCHIVE_DAYS,
        'retention_days' => (int)FPHUNT_CHAT_RETENTION_DAYS,
        'max_rooms'      => (int)FPHUNT_ROOM_MAX_PER_CREATOR,
        'cooldown_min'   => (int)FPHUNT_ROOM_CREATE_COOLDOWN_MIN,
        'max_msg_bytes'  => (int)FPHUNT_CHAT_MAX_BYTES,
        'chat_enabled'   => FPHUNT_CHAT_ENABLED ? 1 : 0,
        'room_name'      => FPHUNT_CHAT_ROOM_NAME,
    );
}
function fphunt_chat_settings(PDO $pdo, $forceReload = false) {
    static $cache = array();
    $key = spl_object_hash($pdo);
    if (!$forceReload && isset($cache[$key])) return $cache[$key];
    $out = fphunt_chat_setting_defaults();
    if (fphunt_table_exists($pdo, 'hunt_settings')) {
        try {
            foreach ($pdo->query("SELECT key,value FROM hunt_settings")
                     as $r) {
                if (array_key_exists($r['key'], $out)) {
                    $out[$r['key']] = $r['value'];
                }
            }
        } catch (Exception $e) {}
    }
    foreach (fphunt_chat_setting_bounds() as $k => $b) {
        $out[$k] = max($b[0], min($b[1], (int)$out[$k]));
    }
    $out['chat_enabled'] = !empty($out['chat_enabled'])
        && $out['chat_enabled'] !== '0' ? 1 : 0;
    $name = fphunt_room_clean_name($out['room_name']);
    $out['room_name'] = $name !== '' ? $name : FPHUNT_CHAT_ROOM_NAME;
    $cache[$key] = $out;
    return $out;
}
function fphunt_chat_room_name(PDO $pdo) {
    return fphunt_brand_room_name(
        fphunt_chat_settings($pdo)['room_name'], true);
}
// Save settings (admin only). $in: partial key=>value map;
// unknown keys ignored, numbers clamped to bounds, room name
// sanitised + applied to the default room row. Immediate.
function fphunt_chat_save_settings(PDO $pdo, $user, $in, $now = null) {
    if (!$user) return array('logged_out', 'Log in first.');
    if (!fphunt_chat_is_admin($pdo, $user)) {
        return array('forbidden', 'Admins only.');
    }
    $now = $now === null ? time() : (int)$now;
    if (!fphunt_chat_ensure($pdo, $now)) {
        return array('unavailable', 'Chat tables unavailable (read-only DB?).');
    }
    $cur = fphunt_chat_settings($pdo);
    $next = $cur;
    foreach (fphunt_chat_setting_bounds() as $k => $b) {
        if (isset($in[$k]) && is_numeric($in[$k])) {
            $next[$k] = max($b[0], min($b[1], (int)$in[$k]));
        }
    }
    if (isset($in['chat_enabled'])) {
        $next['chat_enabled'] = !empty($in['chat_enabled'])
            && $in['chat_enabled'] !== '0' ? 1 : 0;
    }
    if (isset($in['room_name'])) {
        $name = fphunt_room_clean_name($in['room_name']);
        if ($name === '') {
            return array('bad_name', 'Default room name needs 2-'
                . FPHUNT_ROOM_NAME_MAX . ' plain characters.');
        }
        $next['room_name'] = $name;
    }
    try {
        if ($next['room_name'] !== $cur['room_name']) {
            $s = $pdo->prepare("SELECT id FROM hunt_rooms
                WHERE name_key=:k AND archived=0 AND id<>1");
            $s->execute(array(':k'=>fphunt_room_name_key($next['room_name'])));
            if ($s->fetch()) {
                return array('duplicate', 'Another active room is '
                    . 'already named "' . $next['room_name'] . '".');
            }
            $pdo->prepare("UPDATE hunt_rooms SET name=:n, name_key=:k
                WHERE id=1")->execute(array(':n'=>$next['room_name'],
                ':k'=>fphunt_room_name_key($next['room_name'])));
        }
        $stmt = $pdo->prepare("INSERT INTO hunt_settings (key,value)
            VALUES (:k,:v) ON CONFLICT(key) DO UPDATE SET value=:v");
        foreach ($next as $k => $v) {
            $stmt->execute(array(':k'=>$k, ':v'=>(string)$v));
        }
    } catch (Exception $e) {
        return array('error', 'Settings could not be saved.');
    }
    fphunt_chat_settings($pdo, true);
    // New retention/archive windows apply right away.
    fphunt_chat_housekeeping($pdo, $now, true);
    return array('saved', 'Chat settings saved.');
}
// Opportunistic housekeeping, throttled to hourly via a
// hunt_settings stamp: archive idle rooms, prune messages
// past retention, drop day-old presence rows.
function fphunt_chat_housekeeping(PDO $pdo, $now = null, $force = false) {
    $now = $now === null ? time() : (int)$now;
    if (!fphunt_chat_available($pdo)
        || !fphunt_table_exists($pdo, 'hunt_settings')) return false;
    try {
        if (!$force) {
            $s = $pdo->prepare("SELECT value FROM hunt_settings
                WHERE key='_last_housekeeping'");
            $s->execute();
            $r = $s->fetch();
            if ($r && (int)$r['value'] > $now - 3600) return false;
        }
        $set = fphunt_chat_settings($pdo);
        $cut = $now - $set['archive_days'] * 86400;
        $fresh = $now - (int)FPHUNT_PRESENCE_SECONDS;
        $stale = $pdo->prepare("SELECT id,name_key FROM hunt_rooms
            WHERE is_default=0 AND archived=0 AND last_activity < :cut
              AND id NOT IN (SELECT room_id FROM hunt_presence
                             WHERE last_seen >= :fresh)");
        $stale->execute(array(':cut'=>$cut, ':fresh'=>$fresh));
        foreach ($stale->fetchAll() as $r) {
            $pdo->prepare("UPDATE hunt_rooms SET archived=1,
                name_key=:k WHERE id=:id")
                ->execute(array(':k'=>$r['name_key'] . '#archived#'
                    . (int)$r['id'], ':id'=>(int)$r['id']));
            $pdo->prepare("UPDATE hunt_presence SET room_id=1
                WHERE room_id=:id")->execute(array(':id'=>(int)$r['id']));
        }
        $pdo->prepare("DELETE FROM hunt_messages
            WHERE created_at < :cut")
            ->execute(array(':cut'=>$now - $set['retention_days'] * 86400));
        $pdo->prepare("DELETE FROM hunt_presence
            WHERE last_seen < :cut")
            ->execute(array(':cut'=>$now - 86400));
        $pdo->prepare("INSERT INTO hunt_settings (key,value)
            VALUES ('_last_housekeeping',:v)
            ON CONFLICT(key) DO UPDATE SET value=:v")
            ->execute(array(':v'=>(string)$now));
        return true;
    } catch (Exception $e) { return false; }
}
function fphunt_room_name_key($name) {
    return strtolower(trim(preg_replace('/\s+/', ' ', (string)$name)));
}
// Sanitise a room name: plain text, collapsed spaces, capped.
// Returns '' when unusable.
function fphunt_room_clean_name($name) {
    $name = trim(preg_replace('/\s+/', ' ',
        str_replace("\0", '', (string)$name)));
    $name = trim(preg_replace('/[<>\x00-\x1F\x7F]/u', '', $name));
    if (strlen($name) > FPHUNT_ROOM_NAME_MAX) {
        $name = rtrim(substr($name, 0, FPHUNT_ROOM_NAME_MAX));
    }
    return strlen($name) >= 2 ? $name : '';
}
function fphunt_room_clean_topic($topic) {
    $topic = trim(preg_replace('/\s+/', ' ',
        str_replace("\0", '', (string)$topic)));
    $topic = trim(preg_replace('/[<>\x00-\x1F\x7F]/u', '', $topic));
    if (strlen($topic) > FPHUNT_ROOM_TOPIC_MAX) {
        $topic = rtrim(substr($topic, 0, FPHUNT_ROOM_TOPIC_MAX));
    }
    return $topic;
}
function fphunt_chat_is_admin(PDO $pdo, $user) {
    // Same identity as awards/spot: config callsign+FP# pairs,
    // or the roster super/is_admin flag (KF8FCC via roster).
    if (!$user || $user['is_javelina']) return false;
    foreach (unserialize(FPHUNT_ADMINS) as $pair) {
        if ($pair[0] === $user['call']
            && abs((int)$pair[1]) === abs((int)$user['fpn'])) return true;
    }
    $m = fphunt_lookup_member($pdo, $user['call'], $user['fpn']);
    if (!$m) return false;
    return (isset($m['is_admin']) && (int)$m['is_admin'] === 1)
        || (isset($m['super']) && (int)$m['super'] === 1);
}
// List active rooms with presence count + latest message id
// (client derives per-room unread from its last-read ids).
// Idle-room archiving happens in throttled housekeeping.
function fphunt_chat_rooms(PDO $pdo, $now = null) {
    $now = $now === null ? time() : (int)$now;
    if (!fphunt_chat_ensure($pdo, $now)) return array();
    fphunt_chat_housekeeping($pdo, $now);
    try {
        $fresh = $now - (int)FPHUNT_PRESENCE_SECONDS;
        $s = $pdo->prepare("SELECT r.id,r.name,r.topic,r.creator_call,
                r.is_default,r.last_activity,
                (SELECT COUNT(*) FROM hunt_presence p
                  WHERE p.room_id=r.id AND p.last_seen >= :fresh)
                    AS presence_count,
                COALESCE((SELECT MAX(m.id) FROM hunt_messages m
                  WHERE m.room_id=r.id),0) AS last_msg_id
            FROM hunt_rooms r WHERE r.archived=0
            ORDER BY r.is_default DESC, r.last_activity DESC, r.name ASC");
        $s->execute(array(':fresh'=>$fresh));
        $rooms = array();
        foreach ($s->fetchAll() as $r) {
            $rooms[] = array('id'=>(int)$r['id'],
                'name'=>fphunt_brand_room_name($r['name'],
                    (bool)(int)$r['is_default']),
                'topic'=>$r['topic'], 'creator'=>$r['creator_call'],
                'is_default'=>(bool)(int)$r['is_default'],
                'presence_count'=>(int)$r['presence_count'],
                'last_msg_id'=>(int)$r['last_msg_id']);
        }
        return $rooms;
    } catch (Exception $e) { return array(); }
}
function fphunt_chat_room(PDO $pdo, $roomId, $now = null) {
    foreach (fphunt_chat_rooms($pdo, $now) as $r) {
        if ($r['id'] === (int)$roomId) return $r;
    }
    return null;
}
// Create a public room. Returns [status, roomOrError].
function fphunt_chat_create_room(PDO $pdo, $user, $name, $topic,
                                 $now = null) {
    if (!$user) return array('logged_out', 'Log in to create a room.');
    $now = $now === null ? time() : (int)$now;
    if (!fphunt_chat_ensure($pdo, $now)) {
        return array('unavailable', 'Chat is unavailable right now.');
    }
    $name = fphunt_room_clean_name($name);
    if ($name === '') {
        return array('bad_name', 'Room name needs 2-'
            . FPHUNT_ROOM_NAME_MAX . ' plain characters.');
    }
    $topic = fphunt_room_clean_topic($topic);
    $set = fphunt_chat_settings($pdo);
    if (!$set['chat_enabled']) {
        return array('disabled', fphunt_brand_text('Hunt chat is switched off right now.'));
    }
    try {
        $s = $pdo->prepare("SELECT id FROM hunt_rooms
            WHERE name_key=:k AND archived=0");
        $s->execute(array(':k'=>fphunt_room_name_key($name)));
        if ($s->fetch()) {
            return array('duplicate', 'A room named "' . $name
                . '" already exists - join that one.');
        }
        $s = $pdo->prepare("SELECT COUNT(*) AS n,
                COALESCE(MAX(created_at),0) AS last_created
            FROM hunt_rooms WHERE creator_call=:c AND archived=0
              AND is_default=0");
        $s->execute(array(':c'=>$user['call']));
        $r = $s->fetch();
        if ((int)$r['n'] >= $set['max_rooms']) {
            return array('rate_limit', 'You already have '
                . $set['max_rooms']
                . ' active rooms - close one first.');
        }
        $cool = $set['cooldown_min'] * 60;
        if ($cool > 0 && (int)$r['last_created'] > $now - $cool
            && (int)$r['last_created'] <= $now) {
            return array('rate_limit', 'Slow down a touch - one new '
                . 'room every ' . $set['cooldown_min'] . ' minutes.');
        }
        $pdo->prepare("INSERT INTO hunt_rooms
            (name,name_key,topic,creator_call,created_at,
             last_activity,archived,is_default)
            VALUES (:n,:k,:t,:c,:now,:now,0,0)")
            ->execute(array(':n'=>$name,
                ':k'=>fphunt_room_name_key($name), ':t'=>$topic,
                ':c'=>$user['call'], ':now'=>$now));
        $id = (int)$pdo->lastInsertId();
    } catch (Exception $e) {
        return array('error', 'Room could not be created.');
    }
    return array('created', fphunt_chat_room($pdo, $id, $now));
}
// Close (archive) a room: creator or admin; default room
// undeletable. Data retained, name freed. [status, message]
function fphunt_chat_close_room(PDO $pdo, $user, $roomId, $now = null) {
    if (!$user) return array('logged_out', 'Log in first.');
    $now = $now === null ? time() : (int)$now;
    if (!fphunt_chat_ensure($pdo, $now)) {
        return array('unavailable', 'Chat is unavailable right now.');
    }
    try {
        $s = $pdo->prepare("SELECT * FROM hunt_rooms WHERE id=:id");
        $s->execute(array(':id'=>(int)$roomId));
        $room = $s->fetch();
        if (!$room || (int)$room['archived'] === 1) {
            return array('not_found', 'That room is already gone.');
        }
        if ((int)$room['is_default'] === 1 || (int)$room['id'] === 1) {
            return array('default', fphunt_chat_room_name($pdo)
                . ' is the home room - it cannot be closed.');
        }
        if ($room['creator_call'] !== $user['call']
            && !fphunt_chat_is_admin($pdo, $user)) {
            return array('forbidden',
                'Only the room creator or a club admin can close it.');
        }
        $pdo->prepare("UPDATE hunt_rooms SET archived=1, name_key=:k
            WHERE id=:id")
            ->execute(array(':k'=>$room['name_key'] . '#archived#'
                . (int)$room['id'], ':id'=>(int)$room['id']));
        // Anyone viewing it falls back to Hunt HQ next poll.
        $pdo->prepare("UPDATE hunt_presence SET room_id=1
            WHERE room_id=:id")->execute(array(':id'=>(int)$room['id']));
    } catch (Exception $e) {
        return array('error', 'Room could not be closed.');
    }
    return array('closed', 'Room "' . $room['name'] . '" closed.');
}
// Presence list for one room (fresh heartbeats only).
function fphunt_chat_presence(PDO $pdo, $roomId = 1, $now = null) {
    $now = $now === null ? time() : (int)$now;
    if (!fphunt_table_exists($pdo, 'hunt_presence')) return array();
    try {
        $s = $pdo->prepare("SELECT callsign,fpn,is_javelina
            FROM hunt_presence WHERE room_id=:r AND last_seen >= :since
            ORDER BY callsign ASC");
        $s->execute(array(':r'=>(int)$roomId,
            ':since'=>$now - (int)FPHUNT_PRESENCE_SECONDS));
        $out = array();
        foreach ($s->fetchAll() as $r) {
            $out[] = array('callsign'=>$r['callsign'],
                'fpn'=>fphunt_fpn($r['fpn']),
                'is_javelina'=>(bool)(int)$r['is_javelina'],
                'is_bot'=>false);
        }
        return $out;
    } catch (Exception $e) { return array(); }
}
function fphunt_chat_shape($r) {
    return array(
        'id' => (int)$r['id'],
        'room_id' => isset($r['room_id']) ? (int)$r['room_id'] : 1,
        'call' => $r['callsign'],
        'fpn' => fphunt_fpn($r['fpn']),
        'body' => $r['body'],
        'created_at' => (int)$r['created_at'],
        'is_bot' => false,
        'is_javelina' => !empty($r['is_javelina'])
            || ((int)$r['fpn'] === 0 && $r['callsign'] !== 'W8PIG'),
    );
}
// Incremental fetch for one room: $after = 0 returns the
// latest history page; otherwise id > $after, oldest first.
// Only the retention window is shown.
function fphunt_chat_messages(PDO $pdo, $roomId = 1, $after = 0,
                              $limit = 200, $now = null) {
    if (!fphunt_table_exists($pdo, 'hunt_messages')) return array();
    $now = $now === null ? time() : (int)$now;
    $after = max(0, (int)$after);
    $since = $now - fphunt_chat_settings($pdo)['retention_days'] * 86400;
    try {
        if ($after === 0) {
            $n = $limit > 0 && $limit < FPHUNT_CHAT_HISTORY
                ? (int)$limit : FPHUNT_CHAT_HISTORY;
            $s = $pdo->prepare("SELECT id,room_id,callsign,fpn,
                is_javelina,body,created_at FROM hunt_messages
                WHERE room_id=:r AND created_at >= :since
                ORDER BY id DESC LIMIT :n");
            $s->bindValue(':r', (int)$roomId, PDO::PARAM_INT);
            $s->bindValue(':since', $since, PDO::PARAM_INT);
            $s->bindValue(':n', $n, PDO::PARAM_INT);
            $s->execute();
            $rows = array_reverse($s->fetchAll());
        } else {
            $s = $pdo->prepare("SELECT id,room_id,callsign,fpn,
                is_javelina,body,created_at FROM hunt_messages
                WHERE room_id=:r AND id > :a AND created_at >= :since
                ORDER BY id ASC LIMIT :n");
            $s->bindValue(':r', (int)$roomId, PDO::PARAM_INT);
            $s->bindValue(':a', $after, PDO::PARAM_INT);
            $s->bindValue(':since', $since, PDO::PARAM_INT);
            $s->bindValue(':n', max(1, min(200, (int)$limit)),
                PDO::PARAM_INT);
            $s->execute();
            $rows = $s->fetchAll();
        }
    } catch (Exception $e) { return array(); }
    return array_map('fphunt_chat_shape', $rows);
}
// Heartbeat: present in the room being viewed (one room per
// member; switching rooms moves the seat). No Sty seat is
// touched - hunt rooms are separate from /chat/.
function fphunt_chat_heartbeat(PDO $pdo, $user, $roomId = 1,
                               $active = false, $now = null,
                               $sessionId = null) {
    if (!$user) return false;
    $now = $now === null ? time() : (int)$now;
    if (!fphunt_chat_ensure($pdo, $now)) return false;
    if (!fphunt_chat_room($pdo, (int)$roomId, $now)) $roomId = 1;
    if ($sessionId === null) {
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            fphunt_session_start();
        }
        $sessionId = session_id();
    }
    $fpn = $user['is_javelina'] ? 0 : fphunt_fpn($user['fpn']);
    try {
        $s = $pdo->prepare("SELECT joined_at FROM hunt_presence
            WHERE callsign=:c");
        $s->execute(array(':c'=>$user['call']));
        $row = $s->fetch();
        if ($row) {
            $sql = $active
                ? "UPDATE hunt_presence SET room_id=:r, fpn=:f,
                     is_javelina=:j, session_id=:s, last_seen=:t,
                     last_active=:t WHERE callsign=:c"
                : "UPDATE hunt_presence SET room_id=:r, fpn=:f,
                     is_javelina=:j, session_id=:s, last_seen=:t
                   WHERE callsign=:c";
            $pdo->prepare($sql)->execute(array(':r'=>(int)$roomId,
                ':f'=>$fpn, ':j'=>$user['is_javelina'] ? 1 : 0,
                ':s'=>$sessionId, ':t'=>$now, ':c'=>$user['call']));
        } else {
            $pdo->prepare("INSERT INTO hunt_presence
                (callsign,room_id,fpn,is_javelina,session_id,
                 joined_at,last_seen,last_active)
                VALUES (:c,:r,:f,:j,:s,:t,:t,:t)")
                ->execute(array(':c'=>$user['call'],
                    ':r'=>(int)$roomId, ':f'=>$fpn,
                    ':j'=>$user['is_javelina'] ? 1 : 0,
                    ':s'=>$sessionId, ':t'=>$now));
        }
        return true;
    } catch (Exception $e) { return false; }
}
// Send a plain-text message to a room. [status, rowOrError]
function fphunt_chat_send(PDO $pdo, $user, $roomId, $body, $now = null) {
    if (!$user) return array('logged_out', 'Log in to chat.');
    $now = $now === null ? time() : (int)$now;
    if (!fphunt_chat_ensure($pdo, $now)) {
        return array('unavailable', 'Chat is unavailable right now.');
    }
    $set = fphunt_chat_settings($pdo);
    if (!$set['chat_enabled']) {
        return array('disabled', fphunt_brand_text('Hunt chat is switched off right now.'));
    }
    if (!fphunt_chat_room($pdo, (int)$roomId, $now)) {
        return array('not_found', 'That room is gone - back to '
            . fphunt_chat_room_name($pdo) . '.');
    }
    $body = trim(str_replace("\0", '', (string)$body));
    if ($body === '') return array('empty', 'Type a message first.');
    if (strlen($body) > $set['max_msg_bytes']) {
        $body = substr($body, 0, $set['max_msg_bytes']);
    }
    $fpn = $user['is_javelina'] ? 0 : fphunt_fpn($user['fpn']);
    try {
        $pdo->prepare("INSERT INTO hunt_messages
            (room_id,fpn,callsign,is_javelina,body,created_at)
            VALUES (:r,:f,:c,:j,:b,:t)")
            ->execute(array(':r'=>(int)$roomId, ':f'=>$fpn,
                ':c'=>$user['call'],
                ':j'=>$user['is_javelina'] ? 1 : 0,
                ':b'=>$body, ':t'=>$now));
        $pdo->prepare("UPDATE hunt_rooms SET last_activity=:t
            WHERE id=:r")->execute(array(':t'=>$now,
                ':r'=>(int)$roomId));
    } catch (Exception $e) {
        return array('error', 'Message could not be saved.');
    }
    $id = (int)$pdo->lastInsertId();
    fphunt_chat_heartbeat($pdo, $user, (int)$roomId, true, $now);
    return array('sent', fphunt_chat_shape(array(
        'id'=>$id, 'room_id'=>(int)$roomId, 'callsign'=>$user['call'],
        'fpn'=>$fpn, 'body'=>$body, 'created_at'=>$now,
        'is_javelina'=>$user['is_javelina'] ? 1 : 0)));
}
