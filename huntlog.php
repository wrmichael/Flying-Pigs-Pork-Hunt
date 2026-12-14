<?php
// ============================================================
// Pork Hunt real-time logging + "Spot 'em" cluster relay.
//
// Logging writes to the shared awards log (qsos) with
// validation mirroring awards v4.8.0 exactly (fpwas_validate_qso
// / fpwas_validate_dx_qso / fpwas_insert_qso in the awards app),
// so a hunt-logged QSO is indistinguishable from an
// awards-logged one: owner_fpn negative (Javelina 0), fp stored
// negative, band required / freq optional kHz, RST rules incl.
// Digital dB -> 599, DC counts as MD, US/Canada country dropped
// on a WAS row, countable SPC = WAS row, country-only = DX row,
// neither = invalid. There is NO power column in qsos; power
// from the spot rides in the comment when present.
//
// Spotting reuses the spotting page's relay design/config
// (telnet DX command, DX Summit web spot, or Spothole API
// spot; spotter W8PIG in fixed mode or the hunter's own call
// in member mode, disabled + test mode by default, per-member
// 10-min rate limit, comment sanitised against telnet
// injection). Effective settings come from the
// spot page admin (spot_cluster_settings table in the shared
// DB) when present, else config constants mirrored in
// config.php / auto-read from ../spot/config.local.php.
// Spotting another station is normal cluster
// etiquette; the form still asks the member to affirm they
// actually heard/worked the station.
//
// Hunt creates two small tables of its own, lazily on first
// write only (page views stay read-only):
//   hunt_logs  - which qsos rows were logged from Pork Hunt
//                (recent list, undo, "Worked just now" badge)
//   hunt_spots - spot-'em relay log (rate limit, badge)
// ============================================================
require_once __DIR__ . '/db.php';

function fphunt_owner_fpn($user) {
    return $user['is_javelina'] ? 0 : fphunt_fpn($user['fpn']);
}
function fphunt_bands() {
    return array('160M','80M','60M','40M','30M','20M','17M','15M','12M','10M','6M');
}
function fphunt_band_edges() {
    return array('160M'=>array(1800,2000),'80M'=>array(3500,4000),
        '60M'=>array(5330,5405),'40M'=>array(7000,7300),
        '30M'=>array(10100,10150),'20M'=>array(14000,14350),
        '17M'=>array(18068,18168),'15M'=>array(21000,21450),
        '12M'=>array(24890,24990),'10M'=>array(28000,29700),
        '6M'=>array(50000,54000));
}
function fphunt_normalise_band($raw) {
    $b = preg_replace('/\s+/', '', strtoupper(trim((string)$raw)));
    if (preg_match('/^(\d+)M?$/', $b, $m)) $b = $m[1] . 'M';
    return in_array($b, fphunt_bands(), true) ? $b : '';
}
function fphunt_band_from_khz($khz) {
    if (!is_numeric($khz)) return '';
    $f = (float)$khz;
    foreach (fphunt_band_edges() as $band => $e) {
        if ($f >= $e[0] && $f <= $e[1]) return $band;
    }
    return '';
}
// Hunt/spot modes (CW, SSB, FT8...) -> awards modes.
function fphunt_map_mode($mode) {
    $m = strtoupper(trim((string)$mode));
    if ($m === 'CW' || $m === 'SSB' || $m === 'AM') return $m;
    if (in_array($m, array('DIGITAL','DIGI','FT8','FT4','FT2','PSK','PSK31',
        'PSK63','RTTY','JS8','JT65','JT9','MSK144','SSTV'), true)) return 'Digital';
    return $m === '' ? '' : ucfirst(strtolower($m));
}
function fphunt_valid_callsign($call) {
    return (bool)preg_match('/^[A-Z0-9]{1,3}[0-9][A-Z0-9]{0,3}(\/[A-Z0-9]{1,4})?$/', $call);
}
// Mirror of awards fpwas_parse_fp: returns negative digit
// string, '0' for zero (validator rejects), '' when blank.
function fphunt_parse_fp($raw) {
    $s = strtoupper(trim((string)$raw));
    $s = preg_replace('/^FP\s*#?\s*/', '', $s);
    $s = preg_replace('/^-\s*/', '', $s);
    $n = preg_replace('/\D/', '', $s);
    if ($n === '') return '';
    $n = (int)$n;
    return $n === 0 ? '0' : '-' . $n;
}
function fphunt_countable_spc($spc) {
    $spc = strtoupper(trim((string)$spc));
    if ($spc === 'DC') $spc = 'MD';
    return in_array($spc, fphunt_us_states(), true);
}

// Unified validation mirroring awards: countable SPC -> WAS
// row (fpwas_validate_qso), else country -> DX row
// (fpwas_validate_dx_qso), else invalid. Returns [$clean,$errs,$kind].
function fphunt_validate_qso($in) {
    $errs = array(); $c = array();
    $modes = array('CW','SSB','AM','Digital');
    $c['callsign'] = fphunt_norm_call(isset($in['callsign']) ? $in['callsign'] : '');
    if ($c['callsign'] === '' || !fphunt_valid_callsign($c['callsign']))
        $errs[] = 'Callsign does not look like a valid callsign.';
    $c['qso_date'] = trim(isset($in['qso_date']) ? $in['qso_date'] : '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $c['qso_date'])) {
        $errs[] = 'Date must be YYYY-MM-DD.';
    } else {
        list($y,$m,$d) = explode('-', $c['qso_date']);
        if (!checkdate((int)$m,(int)$d,(int)$y))
            $errs[] = 'Date is not a real calendar date.';
        elseif ($c['qso_date'] > gmdate('Y-m-d'))
            $errs[] = 'Date cannot be in the future.';
    }
    $c['utc'] = preg_replace('/\D/', '', isset($in['utc']) ? $in['utc'] : '');
    if (!preg_match('/^\d{4}$/', $c['utc'])
        || (int)substr($c['utc'],0,2) > 23 || (int)substr($c['utc'],2,2) > 59)
        $errs[] = 'UTC must be a 4-digit time, 0000-2359.';
    $modeRaw = strtoupper(trim(isset($in['mode']) ? $in['mode'] : ''));
    $isDigital = ($modeRaw === 'DIGITAL' || fphunt_map_mode($modeRaw) === 'Digital');
    foreach (array('rst_sent','rst_rcvd') as $f) {
        $raw = trim(isset($in[$f]) ? $in[$f] : '');
        if ($raw === '') $raw = '599';
        if ($isDigital && preg_match('/^[+-]?\d{1,2}$/', $raw)) {
            $c[$f] = '599'; continue;
        }
        $c[$f] = preg_replace('/\D/', '', $raw);
        if (!preg_match('/^[1-5][1-9][1-9]$/', $c[$f]))
            $errs[] = ($f === 'rst_sent' ? 'Sent RST' : 'Rcvd RST')
                . ' must be 3 digits, e.g. 599.';
    }
    $c['khz'] = trim(isset($in['khz']) ? $in['khz'] : '');
    $khzBad = false;
    if ($c['khz'] !== '' && (!is_numeric($c['khz'])
        || (float)$c['khz'] < 1000 || (float)$c['khz'] > 60000)) {
        $errs[] = 'Frequency must be between 1000 and 60000 kHz, or left blank.';
        $khzBad = true;
    }
    $c['band'] = fphunt_normalise_band(isset($in['band']) ? $in['band'] : '');
    if ($c['band'] === '' && !$khzBad) $c['band'] = fphunt_band_from_khz($c['khz']);
    if ($c['band'] === '' && !$khzBad) {
        $errs[] = $c['khz'] !== ''
            ? 'Frequency is outside the recognised bands (160m-6m) - pick the band instead.'
            : 'Band is required - pick a band (160M, 80M, 40M, 20M, ...) or enter a frequency the band can be worked out from.';
    }
    $c['mode'] = fphunt_map_mode(isset($in['mode']) ? $in['mode'] : '');
    if (!in_array($c['mode'], $modes, true))
        $errs[] = 'Mode must be CW, SSB, AM or Digital.';
    $c['name'] = strtoupper(trim(isset($in['name']) ? $in['name'] : ''));
    if (strlen($c['name']) > 30) $errs[] = 'Name is too long.';
    // Location classification, exactly as awards import does.
    $spcRaw = strtoupper(trim(isset($in['spc']) ? $in['spc'] : ''));
    $country = trim(isset($in['country']) ? $in['country'] : '');
    if (fphunt_countable_spc($spcRaw)) {
        $kind = 'was';
        $c['spc'] = $spcRaw; // DC stored as DC, counts as MD (awards)
        $c['country'] = $country;
        if (empty($errs) && fphunt_is_us_canada($c['country'])) $c['country'] = '';
    } elseif ($country !== '') {
        $kind = 'dx';
        $c['spc'] = '';
        $c['country'] = $country;
        if (strlen($c['country']) > 60) $errs[] = 'Country is too long.';
    } else {
        $kind = '';
        $c['spc'] = $spcRaw; $c['country'] = '';
        $errs[] = 'No usable state or country - a QSO needs a STATE (WAS) or a COUNTRY (DX).';
    }
    $c['fp'] = fphunt_parse_fp(isset($in['fp']) ? $in['fp'] : '');
    if ($c['fp'] !== '' && (abs((int)$c['fp']) < 1 || abs((int)$c['fp']) > 99999))
        $errs[] = 'FP# must be between -1 and -99999 (either sign accepted), or left blank.';
    $c['comment'] = trim(isset($in['comment']) ? $in['comment'] : '');
    if (strlen($c['comment']) > 200) $errs[] = 'Comment is too long.';
    $c['confirmed'] = !empty($in['confirmed']) ? 1 : 0;
    return array($c, $errs, $kind);
}

function fphunt_ensure_hunt_tables(PDO $pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS hunt_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        qso_id INTEGER NOT NULL,
        owner_call TEXT NOT NULL, owner_fpn INTEGER NOT NULL,
        callsign TEXT NOT NULL, created_at INTEGER NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hunt_spots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        actor_call TEXT NOT NULL, actor_fpn INTEGER NOT NULL,
        callsign TEXT NOT NULL, freq_khz REAL NOT NULL,
        mode TEXT NOT NULL DEFAULT '', comment TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '',
        command TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL)");
}

// What did this QSO count toward? Compare worked sets.
function fphunt_counts_message($before, $after, $c, $kind) {
    $parts = array();
    $p = fphunt_progress($after);
    foreach (array_keys($after['states']) as $st) {
        if (!isset($before['states'][$st]))
            $parts[] = $st . ' counts toward WAS (' . $p['was'] . '/50)';
    }
    foreach (array_keys($after['states_year']) as $st) {
        if (!isset($before['states_year'][$st])
            && !in_array($st . ' counts toward WAS (' . $p['was'] . '/50)', $parts, true))
            $parts[] = $st . ' counts toward WAS-' . $after['year']
                . ' (' . $p['was_year'] . '/50)';
        elseif (!isset($before['states_year'][$st]))
            $parts[count($parts)-1] .= ' + WAS-' . $after['year'];
    }
    foreach ($after['countries'] as $k => $name) {
        if (!isset($before['countries'][$k]))
            $parts[] = $name . ' counts toward DX (' . $p['dx'] . ' countries)';
    }
    if (!$parts) {
        $parts[] = $kind === 'dx'
            ? 'Logged to your DX log (' . $p['dx'] . ' countries)'
            : 'Logged - WAS ' . $p['was'] . '/50, WAS-' . $after['year']
              . ' ' . $p['was_year'] . '/50';
    }
    return implode('; ', $parts) . '.';
}

// Log one QSO. Returns [status, payload]:
//  logged | dupe_exact | confirm_same_day | invalid |
//  logged_out | no_log_table | own_call
// Exact dupe (owner/call/date/utc, awards import rule) blocks.
// Same piggie+band+day at a different time asks to confirm
// (second QSOs happen - different mode, sprint, etc.).
function fphunt_log_qso(PDO $pdo, $user, $in, $now = null, $confirmSameDay = false) {
    $now = $now === null ? time() : (int)$now;
    if (!$user) return array('logged_out', array('error' => 'Log in to log QSOs.'));
    if (!fphunt_table_exists($pdo, 'qsos'))
        return array('no_log_table', array('error' =>
            fphunt_brand_text('Awards log (qsos) not found - Pork Hunt is read-only until awards is installed.')));
    list($c, $errs, $kind) = fphunt_validate_qso($in);
    if ($c['callsign'] === $user['call'])
        return array('own_call', array('error' => 'That is your own callsign - no logging yourself, piggie.'));
    if ($errs) return array('invalid', array('errors' => $errs));
    $ownerFpn = fphunt_owner_fpn($user);
    $dup = $pdo->prepare("SELECT id FROM qsos WHERE owner_call=:oc
        AND owner_fpn=:of AND callsign=:call AND qso_date=:d AND utc=:u LIMIT 1");
    $dup->execute(array(':oc'=>$user['call'],':of'=>$ownerFpn,
        ':call'=>$c['callsign'],':d'=>$c['qso_date'],':u'=>$c['utc']));
    if ($dup->fetch())
        return array('dupe_exact', array('error' =>
            $c['callsign'] . ' ' . $c['qso_date'] . ' ' . $c['utc']
            . 'Z is already in your log (exact duplicate).'));
    if (!$confirmSameDay) {
        $same = $pdo->prepare("SELECT id,utc,mode FROM qsos WHERE owner_call=:oc
            AND owner_fpn=:of AND callsign=:call AND qso_date=:d AND band=:b LIMIT 1");
        $same->execute(array(':oc'=>$user['call'],':of'=>$ownerFpn,
            ':call'=>$c['callsign'],':d'=>$c['qso_date'],':b'=>$c['band']));
        $row = $same->fetch();
        if ($row)
            return array('confirm_same_day', array('error' =>
                'You already logged ' . $c['callsign'] . ' on ' . $c['band']
                . ' today (' . $row['utc'] . 'Z ' . $row['mode']
                . '). Log another QSO with them?'));
    }
    $before = fphunt_worked_sets($pdo, $user);
    $stmt = $pdo->prepare(
        "INSERT INTO qsos (owner_call, owner_fpn, callsign, qso_date, utc,
            rst_sent, rst_rcvd, khz, band, mode, name, spc, country, fp,
            comment, confirmed, created_at, updated_at)
         VALUES (:oc,:of,:call,:d,:u,:rs,:rr,:khz,:band,:mode,:name,:spc,
            :country,:fp,:com,:conf,:now,:now)");
    $stmt->execute(array(':oc'=>$user['call'],':of'=>$ownerFpn,
        ':call'=>$c['callsign'],':d'=>$c['qso_date'],':u'=>$c['utc'],
        ':rs'=>$c['rst_sent'],':rr'=>$c['rst_rcvd'],':khz'=>$c['khz'],
        ':band'=>$c['band'],':mode'=>$c['mode'],':name'=>$c['name'],
        ':spc'=>$c['spc'],':country'=>$c['country'],':fp'=>$c['fp'],
        ':com'=>$c['comment'],':conf'=>$c['confirmed'],':now'=>$now));
    $id = (int)$pdo->lastInsertId();
    try {
        fphunt_ensure_hunt_tables($pdo);
        $pdo->prepare("INSERT INTO hunt_logs (qso_id,owner_call,owner_fpn,callsign,created_at)
            VALUES (:q,:oc,:of,:call,:now)")
            ->execute(array(':q'=>$id,':oc'=>$user['call'],':of'=>$ownerFpn,
                ':call'=>$c['callsign'],':now'=>$now));
    } catch (Exception $e) { /* QSO logged; recent list just won't show it */ }
    $after = fphunt_worked_sets($pdo, $user);
    return array('logged', array('qso_id' => $id, 'kind' => $kind,
        'callsign' => $c['callsign'],
        'message' => 'Worked ' . $c['callsign'] . '! '
            . fphunt_counts_message($before, $after, $c, $kind)));
}

// Undo a hunt-logged QSO (owner-checked; only rows logged
// from Pork Hunt, so undo can't delete awards-entered QSOs).
function fphunt_undo_log(PDO $pdo, $user, $qsoId) {
    if (!$user) return array('logged_out', array('error' => 'Log in first.'));
    if (!fphunt_table_exists($pdo, 'qsos') || !fphunt_table_exists($pdo, 'hunt_logs'))
        return array('not_found', array('error' => fphunt_brand_text('That hunt log entry was not found.')));
    $ownerFpn = fphunt_owner_fpn($user);
    $s = $pdo->prepare("SELECT q.callsign FROM hunt_logs h
        JOIN qsos q ON q.id=h.qso_id
        WHERE h.qso_id=:q AND h.owner_call=:oc AND h.owner_fpn=:of
          AND q.owner_call=:oc AND q.owner_fpn=:of");
    $s->execute(array(':q'=>(int)$qsoId,':oc'=>$user['call'],':of'=>$ownerFpn));
    $row = $s->fetch();
    if (!$row) return array('not_found', array('error' =>
        fphunt_brand_text('That entry is not one of your hunt logs - nothing deleted.')));
    $pdo->prepare("DELETE FROM qsos WHERE id=:q AND owner_call=:oc AND owner_fpn=:of")
        ->execute(array(':q'=>(int)$qsoId,':oc'=>$user['call'],':of'=>$ownerFpn));
    $pdo->prepare("DELETE FROM hunt_logs WHERE qso_id=:q")
        ->execute(array(':q'=>(int)$qsoId));
    return array('undone', array('message' =>
        'Removed the ' . $row['callsign'] . ' QSO from your log.'));
}

// Today's hunt-logged QSOs (UTC day), newest first.
function fphunt_recent_hunt_logs(PDO $pdo, $user, $now = null) {
    $now = $now === null ? time() : (int)$now;
    if (!$user || !fphunt_table_exists($pdo, 'hunt_logs')
        || !fphunt_table_exists($pdo, 'qsos')) return array();
    $since = strtotime(gmdate('Y-m-d', $now) . ' 00:00:00 UTC');
    $s = $pdo->prepare("SELECT q.id,q.callsign,q.qso_date,q.utc,q.band,q.mode,
            q.spc,q.country,q.fp,h.created_at
        FROM hunt_logs h JOIN qsos q ON q.id=h.qso_id
        WHERE h.owner_call=:oc AND h.owner_fpn=:of AND h.created_at>=:since
        ORDER BY h.created_at DESC, h.id DESC LIMIT 20");
    $s->execute(array(':oc'=>$user['call'],':of'=>fphunt_owner_fpn($user),
        ':since'=>$since));
    $rows = $s->fetchAll();
    foreach ($rows as &$r) {
        // qsos.fp is stored negative; normalise any legacy row.
        $digits = preg_replace('/\D/', '', (string)$r['fp']);
        $r['fp'] = $digits === '' || (int)$digits === 0
            ? (string)$r['fp'] : '-' . (int)$digits;
    }
    unset($r);
    return $rows;
}

// Roster lookup for manual entry prefill. Living members only;
// returns list (a reissued call can have two living rows).
function fphunt_roster_lookup(PDO $pdo, $call) {
    $call = fphunt_norm_call($call);
    if (!fphunt_valid_callsign($call) || !fphunt_table_exists($pdo, 'members'))
        return array();
    try {
        $s = $pdo->prepare("SELECT fpn,callsign,firstname,state FROM members
            WHERE callsign=:c AND is_sk=0 ORDER BY ABS(fpn) ASC LIMIT 5");
        $s->execute(array(':c' => $call));
        $out = array();
        foreach ($s->fetchAll() as $r) {
            $state = strtoupper(trim((string)$r['state']));
            $country = '';
            if (!fphunt_countable_spc($state) && strlen($state) > 2)
                $country = ucwords(strtolower($state));
            if ($country === '') $country = fphunt_qrz_country($pdo, $call);
            $out[] = array('call'=>$r['callsign'],'fpn'=>fphunt_fpn($r['fpn']),
                'name'=>$r['firstname'],
                'state'=>fphunt_countable_spc($state) ? $state : '',
                'country'=>$country);
        }
        return $out;
    } catch (Exception $e) { return array(); }
}

// --- "Spot 'em" cluster relay (mirrors spot page) -------------
// Strip anything that could break out of a telnet line -
// identical to fpspot_sanitise_comment in the spot app.
function fphunt_sanitise_comment($s, $max = 80) {
    $s = preg_replace('/[\x00-\x1F\x7F]/', ' ', (string)$s);
    $s = str_replace(array('<','>','`'), '', $s);
    $s = preg_replace('/\s+/', ' ', trim($s));
    if (strlen($s) > $max) $s = rtrim(substr($s, 0, $max));
    return $s;
}
// Default cluster comment, e.g. "FP -2041 QRP CW KY" (~30 chars).
function fphunt_spot_comment($spot, $max = 30) {
    if (isset($spot['comment']) && trim((string)$spot['comment']) !== '')
        return substr(fphunt_sanitise_comment($spot['comment'], 60), 0, $max);
    $parts = array();
    if (!empty($spot['fpn'])) $parts[] = 'FP ' . fphunt_fpn($spot['fpn']);
    $parts[] = 'QRP';
    if (!empty($spot['mode'])) $parts[] = strtoupper(trim((string)$spot['mode']));
    if (!empty($spot['state'])) $parts[] = strtoupper(trim((string)$spot['state']));
    elseif (!empty($spot['country'])) $parts[] = trim((string)$spot['country']);
    return substr(fphunt_sanitise_comment(implode(' ', $parts), 60), 0, $max);
}
function fphunt_spot_command($spot) {
    return 'DX ' . number_format((float)$spot['freq_khz'], 1, '.', '')
        . ' ' . fphunt_norm_call($spot['callsign'])
        . ' ' . fphunt_spot_comment($spot);
}
// Effective relay settings, same precedence as the spot page:
// config constants are defaults, admin-saved rows in
// spot_cluster_settings (shared DB, edited on spot/admin.php)
// override them, and an explicit $override (tests) wins last.
// Hunt has no standalone DB of its own, so there is no second
// editor here - hunt/admin.php shows these read-only.
// Pasted secrets often carry surrounding whitespace/newlines.
// Trim on use (spot admin trims on save) and never let CR/LF
// reach a header line - a broken header block can make a
// server see an empty body (live Spothole 422, 2026-12-13).
function fphunt_secret_trim($v) { return trim((string)$v); }
function fphunt_secret_header_value($v) {
    return trim(str_replace(array("\r", "\n"), '', (string)$v));
}
function fphunt_cluster_cfg($override = null, $pdo = null) {
    $cfg = array('enabled'=>(bool)FPHUNT_CLUSTER_ENABLED,
        'transport'=>defined('FPHUNT_CLUSTER_TRANSPORT')
            && in_array(FPHUNT_CLUSTER_TRANSPORT,
                array('dxsummit','spothole'), true)
            ? FPHUNT_CLUSTER_TRANSPORT : 'telnet',
        'spothole_api_key'=>defined('FPHUNT_SPOTHOLE_API_KEY')
            ? fphunt_secret_trim(FPHUNT_SPOTHOLE_API_KEY) : '',
        'spothole_home_node'=>defined('FPHUNT_SPOTHOLE_HOME_NODE')
            && trim((string)FPHUNT_SPOTHOLE_HOME_NODE) !== ''
            ? trim((string)FPHUNT_SPOTHOLE_HOME_NODE)
            : 'spothole.app:7300',
        'spothole_cluster_call'=>defined('FPHUNT_SPOTHOLE_CLUSTER_CALL')
            ? fphunt_norm_call(FPHUNT_SPOTHOLE_CLUSTER_CALL) : 'W8PIG',
        'spothole_cluster_password'=>defined('FPHUNT_SPOTHOLE_CLUSTER_PASSWORD')
            ? fphunt_secret_trim(FPHUNT_SPOTHOLE_CLUSTER_PASSWORD) : '',
        'host'=>trim((string)FPHUNT_CLUSTER_HOST),
        'port'=>(int)FPHUNT_CLUSTER_PORT,
        'call'=>fphunt_norm_call(FPHUNT_CLUSTER_CALL),
        'fixed_call'=>fphunt_norm_call(FPHUNT_CLUSTER_CALL),
        'spotter_mode'=>defined('FPHUNT_CLUSTER_SPOTTER_MODE')
            && FPHUNT_CLUSTER_SPOTTER_MODE === 'member'
            ? 'member' : 'fixed',
        'password'=>(string)FPHUNT_CLUSTER_PASSWORD,
        'test_mode'=>(bool)FPHUNT_CLUSTER_TEST_MODE,
        'min_interval'=>(int)FPHUNT_CLUSTER_MIN_INTERVAL_MIN,
        'rate_exempt'=>defined('FPHUNT_CLUSTER_RATE_EXEMPT')
            ? (string)FPHUNT_CLUSTER_RATE_EXEMPT : 'AC9HP',
        'discord_enabled'=>defined('FPHUNT_DISCORD_ENABLED')
            ? (bool)FPHUNT_DISCORD_ENABLED : false,
        'discord_webhook_url'=>defined('FPHUNT_DISCORD_WEBHOOK_URL')
            ? fphunt_secret_trim(FPHUNT_DISCORD_WEBHOOK_URL) : '',
        'discord_events'=>defined('FPHUNT_DISCORD_EVENTS')
            ? (string)FPHUNT_DISCORD_EVENTS : 'new_qsy',
        'tls_verify'=>defined('FPHUNT_CLUSTER_TLS_VERIFY')
            ? (bool)FPHUNT_CLUSTER_TLS_VERIFY : false,
        'connect_timeout'=>(int)FPHUNT_CLUSTER_CONNECT_TIMEOUT,
        'read_timeout'=>(int)FPHUNT_CLUSTER_READ_TIMEOUT,
        'source'=>'config');
    if ($pdo && fphunt_table_exists($pdo, 'spot_cluster_settings')) {
        try {
            $keys = array('enabled','test_mode','transport','host','port',
                'spotter_mode','fixed_call','password',
                'min_interval','rate_exempt','tls_verify',
                'spothole_api_key','spothole_home_node',
                'spothole_cluster_call','spothole_cluster_password',
                'discord_enabled','discord_webhook_url',
                'discord_events');
            $overrode = false;
            foreach ($pdo->query("SELECT key,value FROM spot_cluster_settings")
                     as $r) {
                if (in_array($r['key'], $keys, true)) {
                    $cfg[$r['key']] = $r['value'];
                    $overrode = true;
                }
            }
            if ($overrode) $cfg['source'] = 'spot admin (DB)';
        } catch (Exception $e) { /* config defaults stand */ }
    }
    if (is_array($override)) $cfg = array_merge($cfg, $override);
    // Normalise types/ranges whatever the source was.
    foreach (array('enabled','test_mode','tls_verify',
                   'discord_enabled') as $k)
        $cfg[$k] = !empty($cfg[$k]) && $cfg[$k] !== '0';
    $cfg['discord_webhook_url'] = fphunt_secret_trim(
        isset($cfg['discord_webhook_url'])
            ? $cfg['discord_webhook_url'] : '');
    if (!fphunt_discord_valid_webhook_url($cfg['discord_webhook_url']))
        $cfg['discord_webhook_url'] = '';
    $cfg['discord_events'] = in_array(
        isset($cfg['discord_events']) ? (string)$cfg['discord_events'] : '',
        array('new','new_qsy','new_qsy_qrt'), true)
        ? (string)$cfg['discord_events'] : 'new_qsy';
    $cfg['transport'] = isset($cfg['transport'])
        && in_array($cfg['transport'],
            array('dxsummit','spothole'), true)
        ? $cfg['transport'] : 'telnet';
    // Spothole settings (secrets kept as-is, never displayed
    // or logged; admin shows set/not set only). An explicitly
    // blank cluster call stays blank (= no upstream); only a
    // blank home node falls back to the Spothole node.
    $cfg['spothole_api_key'] = isset($cfg['spothole_api_key'])
        ? fphunt_secret_trim($cfg['spothole_api_key']) : '';
    $cfg['spothole_home_node'] = isset($cfg['spothole_home_node'])
        && trim((string)$cfg['spothole_home_node']) !== ''
        ? trim((string)$cfg['spothole_home_node'])
        : 'spothole.app:7300';
    $cfg['spothole_cluster_call'] = isset($cfg['spothole_cluster_call'])
        ? fphunt_norm_call($cfg['spothole_cluster_call']) : '';
    $cfg['spothole_cluster_password'] =
        isset($cfg['spothole_cluster_password'])
        ? fphunt_secret_trim($cfg['spothole_cluster_password']) : '';
    $cfg['host'] = trim((string)$cfg['host']);
    $cfg['port'] = (int)$cfg['port'];
    if ($cfg['port'] < 1 || $cfg['port'] > 65535) $cfg['port'] = 7300;
    $cfg['spotter_mode'] = $cfg['spotter_mode'] === 'member'
        ? 'member' : 'fixed';
    if (isset($override['call']) && !isset($override['fixed_call']))
        $cfg['fixed_call'] = $override['call'];
    $cfg['fixed_call'] = fphunt_norm_call($cfg['fixed_call']);
    if (!fphunt_valid_callsign($cfg['fixed_call']))
        $cfg['fixed_call'] = 'W8PIG';
    $cfg['call'] = $cfg['fixed_call']; // back-compat alias
    $cfg['password'] = (string)$cfg['password'];
    $cfg['min_interval'] = max(0, min(1440, (int)$cfg['min_interval']));
    $clean = array();
    foreach (explode(',', (string)$cfg['rate_exempt']) as $entry) {
        $c = fphunt_norm_call($entry);
        if ($c !== '' && fphunt_valid_callsign($c)
            && !in_array($c, $clean, true)) $clean[] = $c;
    }
    $cfg['rate_exempt'] = implode(',', $clean);
    return $cfg;
}
// Who logs in to the node for this hunter under these settings?
function fphunt_cluster_login_call($cfg, $actorCall) {
    return $cfg['spotter_mode'] === 'member'
        ? fphunt_norm_call($actorCall)
        : fphunt_norm_call($cfg['fixed_call']);
}
// Is this actor exempt from the relay guards? $list is the
// comma-separated FPHUNT_CLUSTER_RATE_EXEMPT value (default
// 'AC9HP' while debugging; '' once proven - see config.php).
function fphunt_cluster_rate_exempt($callsign, $list) {
    $call = fphunt_norm_call($callsign);
    if ($call === '') return false;
    foreach (explode(',', (string)$list) as $entry) {
        if (fphunt_norm_call($entry) === $call) return true;
    }
    return false;
}
// TLS stream-context options for ssl:// / tls:// hosts:
// SNI + peer_name = bare hostname, without which virtual-
// hosted endpoints fail the handshake with an empty error
// ("failed: (0)", seen live 2026-12-13).
function fphunt_cluster_tls_context_options($host, $verify) {
    $bare = preg_replace('#^(ssl|tls)://#i', '', trim((string)$host));
    return array('ssl' => array(
        'SNI_enabled' => true,
        'peer_name' => $bare,
        'verify_peer' => (bool)$verify,
        'verify_peer_name' => (bool)$verify,
        'allow_self_signed' => !(bool)$verify,
    ));
}
// Open the cluster socket: plain hosts via fsockopen as
// before; ssl:// / tls:// via stream_socket_client with an
// SNI context. On failure returns false and sets $errDetail
// to a non-empty reason (warning + openssl_error_string()),
// never a bare "(0)".
function fphunt_cluster_connect($host, $port, $timeout, $verify, &$errDetail) {
    $errDetail = '';
    $errno = 0; $errstr = '';
    if (preg_match('#^(ssl|tls)://#i', (string)$host)) {
        $ctx = stream_context_create(
            fphunt_cluster_tls_context_options($host, $verify));
        $warning = '';
        set_error_handler(function ($no, $msg) use (&$warning) {
            $warning = $msg; return true;
        });
        $sock = stream_socket_client(
            trim((string)$host) . ':' . (int)$port,
            $errno, $errstr, max(1, (int)$timeout),
            STREAM_CLIENT_CONNECT, $ctx);
        restore_error_handler();
        if ($sock) return $sock;
        $sslErr = '';
        if (function_exists('openssl_error_string')) {
            while (($e = openssl_error_string()) !== false)
                $sslErr = $e;
        }
        $parts = array();
        if (trim((string)$errstr) !== '') $parts[] = trim($errstr);
        if ($warning !== '') $parts[] = $warning;
        if ($sslErr !== '') $parts[] = 'OpenSSL: ' . $sslErr;
        if (!$parts) $parts[] = 'TLS handshake failed (no detail from PHP/OpenSSL - check host, port and FPHUNT_CLUSTER_TLS_VERIFY)';
        $errDetail = implode('; ', $parts) . ' (' . $errno . ')';
        return false;
    }
    $sock = @fsockopen($host, $port, $errno, $errstr,
        max(1, (int)$timeout));
    if ($sock) return $sock;
    $errDetail = (trim((string)$errstr) !== '' ? trim($errstr)
        : 'connection failed (no detail from PHP)') . ' (' . $errno . ')';
    return false;
}
function fphunt_spot_log(PDO $pdo, $user, $spot, $status, $detail, $command, $now) {
    try {
        fphunt_ensure_hunt_tables($pdo);
        $pdo->prepare("INSERT INTO hunt_spots (actor_call,actor_fpn,callsign,
                freq_khz,mode,comment,status,detail,command,created_at)
            VALUES (:ac,:af,:call,:fq,:mode,:com,:st,:d,:cmd,:now)")
            ->execute(array(':ac'=>$user['call'],':af'=>fphunt_owner_fpn($user),
                ':call'=>fphunt_norm_call($spot['callsign']),
                ':fq'=>(float)$spot['freq_khz'],
                ':mode'=>isset($spot['mode']) ? $spot['mode'] : '',
                ':com'=>fphunt_spot_comment($spot), ':st'=>$status,
                ':d'=>substr((string)$detail,0,1200),
                ':cmd'=>substr((string)$command,0,200), ':now'=>$now));
    } catch (Exception $e) { /* relay result still reported */ }
    // Also mirror into the spot page's relay log (if installed)
    // so its admin view sees hunt spots too.
    if (fphunt_table_exists($pdo, 'spot_relay_log')) {
        try {
            $pdo->prepare("INSERT INTO spot_relay_log
                (spot_id,callsign,status,detail,command,created_at)
                VALUES (NULL,:c,:st,:d,:cmd,:now)")
                ->execute(array(':c'=>fphunt_norm_call($spot['callsign']),
                    ':st'=>$status,
                    ':d'=>substr(fphunt_brand_word('name') . ' spot by ' . $user['call'] . ': '
                        . (string)$detail, 0, 1200),
                    ':cmd'=>substr((string)$command,0,200), ':now'=>$now));
        } catch (Exception $e) { /* non-fatal */ }
    }
}
function fphunt_cluster_read_until($sock, $needle, $deadline) {
    $buf = '';
    while (microtime(true) < $deadline) {
        $chunk = @fread($sock, 2048);
        if ($chunk === false || $chunk === '') {
            if (feof($sock)) break;
            usleep(50000); continue;
        }
        $buf .= $chunk;
        if ($needle !== '' && stripos($buf, $needle) !== false) break;
        if (strlen($buf) > 8192) break;
    }
    return $buf;
}
// --- Session verification -----------------------------------
// A TCP connect proves nothing: a TLS/HTTP endpoint on port
// 443 accepts plain telnet bytes and silently drops them, and
// the relay used to claim test_ok/sent anyway (2026-12-13,
// dxc.funkerportal.de:443). So test_ok/sent now require
// evidence of a real cluster session: a login/callsign prompt,
// a welcome/hello banner, DXSpider/cluster wording, a
// set/name-style profile prompt, or a node prompt line.
function fphunt_cluster_session_evidence($text) {
    $text = (string)$text;
    if (trim($text) === '') return false;
    // Mostly-binary replies (TLS handshake garbage etc.) are
    // not a cluster greeting whatever bytes they contain.
    $len = strlen($text); $bad = 0;
    for ($i = 0; $i < $len; $i++) {
        $o = ord($text[$i]);
        if (($o < 32 && $o !== 9 && $o !== 10 && $o !== 13) || $o === 127) $bad++;
    }
    if ($len > 0 && $bad / $len > 0.15) return false;
    if (preg_match('/\b(login|log in|callsign|call sign|password|welcome|hello|dxspider|dx spider|cluster|node)\b/i', $text))
        return true;
    if (preg_match('/set\/(name|qth|qra|location|homenode|home)\b/i', $text))
        return true;
    if (preg_match('/\bDX de [A-Z0-9\/-]+\s*:/i', $text)) return true;
    // Node prompt, e.g. "W8PIG de WA9PIE-2 13-Dec-2026 1112Z dxspider >"
    // or a bare "WA9PIE-2>" at line end.
    if (preg_match('/(^|\n)[^\n]*\bde [A-Z0-9-]+\b[^\n]*>\s*$/im', $text)) return true;
    if (preg_match('/(^|\n)\s*[A-Z0-9][A-Z0-9-]{2,}>\s*$/im', $text)) return true;
    return false;
}
// Printable excerpt of a node reply for the relay log.
function fphunt_cluster_quote($text, $max = 140) {
    $q = fphunt_sanitise_comment((string)$text, $max);
    return $q === '' ? '(nothing printable)' : '"' . $q . '"';
}
// Read until $stopPattern matches (login prompt in the
// greeting phase; password prompt / hello / node prompt after
// login - stopping on the first banner chunk could miss a
// password prompt arriving in the next packet) or deadline.
function fphunt_cluster_read_session($sock, $deadline, $stopPattern) {
    $buf = '';
    while (microtime(true) < $deadline) {
        $chunk = @fread($sock, 2048);
        if ($chunk === false || $chunk === '') {
            if (feof($sock)) break;
            usleep(50000);
            continue;
        }
        $buf .= $chunk;
        if (preg_match($stopPattern, $buf)) break;
        if (strlen($buf) > 8192) break;
    }
    return $buf;
}
// Stop patterns for the two login phases.
function fphunt_cluster_greeting_stop() {
    return '/\\b(login|log in|callsign|call sign|password)\\b/i';
}
function fphunt_cluster_after_login_stop() {
    return '/(\\b(password|hello|welcome|dxspider|dx spider|not registered|login failed|access denied)\\b|set\\/(name|qth|qra|location|homenode|home)\\b|(^|\\n)[^\\n]*>\\s*$)/im';
}
// Does an echo look like our spot coming back? DX de line, or
// spotted callsign together with the frequency.
function fphunt_cluster_echo_is_spot($echo, $call, $freqKhz) {
    if (preg_match('/\bDX de [A-Z0-9\/-]+\s*:/i', (string)$echo)
        && stripos((string)$echo, $call) !== false) return true;
    $freq = number_format((float)$freqKhz, 1, '.', '');
    return stripos((string)$echo, $call) !== false
        && strpos((string)$echo, $freq) !== false;
}
function fphunt_cluster_echo_error($echo) {
    // Ignore other stations' spot lines streaming past; only
    // the node's own reply lines count as an error.
    $own = preg_replace('/^.*\bDX de [A-Z0-9\/-]+\s*:.*$/im', '', (string)$echo);
    return (bool)preg_match('/\b(error|invalid|reject(ed)?|not allowed|not permitted|not registered|unknown command|access denied|permission denied|read[- ]only|must register|please register)\b/i',
        $own);
}
// Read the post-DX echo for up to ~2s, stopping early on a
// spot echo or an error reply. Nodes that never echo simply
// time out here; the caller decides what that means.
function fphunt_cluster_read_echo($sock, $call, $freqKhz, $deadline) {
    $buf = '';
    while (microtime(true) < $deadline) {
        $chunk = @fread($sock, 2048);
        if ($chunk === false || $chunk === '') {
            if (feof($sock)) break;
            usleep(50000);
            continue;
        }
        $buf .= $chunk;
        if (fphunt_cluster_echo_error($buf)
            || fphunt_cluster_echo_is_spot($buf, $call, $freqKhz)) break;
        if (strlen($buf) > 8192) break;
    }
    return $buf;
}
// Failure detail when no cluster session could be verified.
function fphunt_cluster_no_session_detail($host, $port, $received) {
    $tlsHint = preg_match('#^(ssl|tls)://#i', (string)$host)
        ? 'check the host/port and that the node speaks telnet inside TLS'
        : 'endpoint may require TLS (try an ssl:// host, e.g. ssl://'
            . $host . ') or is not a cluster node';
    if (trim((string)$received) === '')
        return 'No greeting received from ' . $host . ':' . $port
            . ' - ' . $tlsHint . '; spot not sent.';
    return 'Unrecognised reply from ' . $host . ':' . $port
        . ' (no cluster greeting): ' . fphunt_cluster_quote($received)
        . ' - ' . $tlsHint . '; spot not sent.';
}

// --- DX Summit web-spot transport (mirrors spot page) --------
// POST JSON {de_call, dx_call, frequency (kHz string), info}
// to https://www.dxsummit.fi/api/v1/spots (verified from
// dxsummit.fi's own JS 2026-12-13); success = {"status":"ok"},
// other status = error message. Web spots propagate to the
// cluster network with a '-@' spotter suffix. Undocumented
// endpoint: rate limits still apply, UA identifies us, any
// surprise response logs failed/rejected, never sent.
// $cfg['http'] may inject a test callable:
// ($method,$url,$body,$headers,$timeout) -> [code, body, error].
function fphunt_dxsummit_url() {
    return defined('FPHUNT_DXSUMMIT_URL') && FPHUNT_DXSUMMIT_URL !== ''
        ? (string)FPHUNT_DXSUMMIT_URL
        : 'https://www.dxsummit.fi/api/v1/spots';
}
function fphunt_dxsummit_payload($spot, $deCall) {
    return array(
        'de_call' => fphunt_norm_call($deCall),
        'dx_call' => fphunt_norm_call($spot['callsign']),
        'frequency' => number_format((float)$spot['freq_khz'], 1, '.', ''),
        'info' => fphunt_spot_comment($spot, 60),
    );
}
// Generic HTTPS helper shared by DX Summit + Spothole
// (mirrors spot page). Prefer cURL when available: proper
// POST body with Content-Length. Stream-wrapper fallback
// also sends an explicit Content-Length - without one some
// servers (Spothole behind nginx, live 2026-12-13)
// authenticated but saw no body fields (422 'must be
// provided'). $cfg['http'] injection bypasses this in tests.
function fphunt_https_transport($curlAvailable = null) {
    if ($curlAvailable === null)
        $curlAvailable = function_exists('curl_init');
    return $curlAvailable ? 'curl' : 'stream';
}
function fphunt_http_prepare_headers($body, $headers,
        $forCurl = false) {
    $out = array();
    foreach ((array)$headers as $h) {
        $h = rtrim(str_replace(array("\r", "\n"), '', (string)$h));
        if ($h === '') continue;
        if (preg_match('/^(content-length|expect)\s*:/i', $h)) continue;
        $out[] = $h;
    }
    if ($body !== null)
        $out[] = 'Content-Length: ' . strlen((string)$body);
    if ($forCurl) $out[] = 'Expect:';
    return $out;
}
function fphunt_https_http_curl($method, $url, $body, $headers,
        $timeout) {
    $ch = curl_init($url);
    if ($ch === false)
        return array(0, '', 'HTTPS request failed (cURL init)');
    $timeout = max(1, (int)$timeout);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper((string)$method),
        CURLOPT_HTTPHEADER => fphunt_http_prepare_headers(
            $body, $headers, true),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
    ));
    if ($body !== null)
        curl_setopt($ch, CURLOPT_POSTFIELDS, (string)$body);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errNo = curl_errno($ch);
    $err = $errNo ? curl_error($ch) : '';
    curl_close($ch);
    if ($resp === false)
        return array($code, '', $err !== '' ? $err
            : 'HTTPS request failed (no detail from cURL)');
    return array($code, (string)$resp, '');
}
function fphunt_https_http_stream($method, $url, $body, $headers,
        $timeout) {
    $ctx = stream_context_create(array(
        'http' => array('method' => $method,
            'header' => implode("\r\n",
                fphunt_http_prepare_headers($body, $headers)),
            'content' => $body === null ? '' : (string)$body,
            'timeout' => max(1, (int)$timeout),
            'ignore_errors' => true),
        'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
    ));
    $warning = '';
    set_error_handler(function ($no, $msg) use (&$warning) {
        $warning = $msg; return true;
    });
    $resp = file_get_contents($url, false, $ctx);
    restore_error_handler();
    $code = 0;
    if (isset($http_response_header[0])
        && preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0], $m))
        $code = (int)$m[1];
    if ($resp === false)
        return array($code, '', $warning !== '' ? $warning
            : 'HTTPS request failed (no detail from PHP)');
    return array($code, $resp, '');
}
function fphunt_https_http($method, $url, $body, $headers, $timeout) {
    if (fphunt_https_transport() === 'curl')
        return fphunt_https_http_curl(
            $method, $url, $body, $headers, $timeout);
    return fphunt_https_http_stream(
        $method, $url, $body, $headers, $timeout);
}
function fphunt_dxsummit_http($method, $url, $body, $headers, $timeout) {
    return fphunt_https_http($method, $url, $body, $headers, $timeout);
}
function fphunt_dxsummit_headers($contentType = 'application/json') {
    // Browser-like headers (their own page sends Referer/Origin;
    // a bare script POST may be refused) + identifying UA.
    return array(
        'Content-Type: ' . $contentType,
        'Accept: application/json, text/plain, */*',
        'Referer: https://www.dxsummit.fi/',
        'Origin: https://www.dxsummit.fi',
        'User-Agent: FlyingPigsSpot/1.0 (Flying Pigs QRP Club spotting page; https://fpqrp.org/spot/)',
    );
}
// One POST attempt. Returns [code, body, error, statusField].
function fphunt_dxsummit_attempt($http, $payload, $formEncoded) {
    $body = $formEncoded ? http_build_query($payload)
                         : json_encode($payload);
    if ($body === false || $body === '')
        return array(0, '', 'JSON encoding failed ('
            . json_last_error_msg() . ')', '', true);
    list($code, $resp, $err) = call_user_func($http, 'POST',
        fphunt_dxsummit_url(), $body,
        fphunt_dxsummit_headers($formEncoded
            ? 'application/x-www-form-urlencoded'
            : 'application/json'), 8);
    $data = json_decode((string)$resp, true);
    $status = is_array($data) && isset($data['status'])
        ? (string)$data['status'] : '';
    return array((int)$code, (string)$resp, (string)$err, $status, false);
}
// Short quoted summary of one attempt for the relay log:
// HTTP code + sanitised/truncated body or transport error.
function fphunt_dxsummit_attempt_summary($label, $att) {
    list($code, $resp, $err, $status) = $att;
    $what = $err !== '' ? $err
        : ($resp !== '' ? $resp : '(empty body)');
    return $label . ' HTTP ' . ($code > 0 ? $code : '?') . ': '
        . fphunt_cluster_quote($what, 140);
}
// Returns [status, detail]: sent|rejected|failed.
function fphunt_dxsummit_submit($cfg, $spot, $deCall) {
    $http = isset($cfg['http']) && is_callable($cfg['http'])
        ? $cfg['http'] : 'fphunt_dxsummit_http';
    $payload = fphunt_dxsummit_payload($spot, $deCall);
    $att = fphunt_dxsummit_attempt($http, $payload, false);
    list($code, $resp, $err, $status) = $att;
    if (!empty($att[4]))
        return array('failed', 'DX Summit payload could not be '
            . 'encoded: ' . $err . '; spot not sent.');
    if ($code >= 200 && $code < 300 && $status === 'ok')
        return array('sent', 'Sent via DX Summit (dxsummit.fi) as '
            . $payload['de_call']
            . ' (web spot; propagates to the cluster network).');
    // A 4xx (or PHP's opaque "HTTP request failed!" on a
    // non-2xx) may mean the endpoint wants form encoding
    // rather than JSON - retry once form-encoded. Live
    // 2026-12-13: JSON POST died exactly that way while the
    // GET reachability check passed.
    $retryable = ($code >= 400 && $code < 500)
        || ($err !== '' && stripos($err, 'HTTP request failed') !== false);
    if ($retryable) {
        $att2 = fphunt_dxsummit_attempt($http, $payload, true);
        list($code2, $resp2, $err2, $status2) = $att2;
        if ($code2 >= 200 && $code2 < 300 && $status2 === 'ok')
            return array('sent', 'Sent via DX Summit (dxsummit.fi) as '
                . $payload['de_call'] . ' (form-encoded retry after '
                . fphunt_dxsummit_attempt_summary('JSON', $att)
                . '; web spot; propagates to the cluster network).');
        if ($status2 !== '' && $status2 !== 'ok')
            return array('rejected', 'DX Summit rejected the spot as '
                . $payload['de_call'] . ' (form-encoded retry): '
                . fphunt_cluster_quote($status2, 160) . ' ['
                . fphunt_dxsummit_attempt_summary('JSON', $att) . ']');
        return array('failed', 'DX Summit POST failed both encodings: '
            . fphunt_dxsummit_attempt_summary('JSON', $att) . '; '
            . fphunt_dxsummit_attempt_summary('form', $att2)
            . '; spot not sent.');
    }
    if ($err !== '' || $code === 0)
        return array('failed', 'DX Summit HTTPS POST failed: '
            . fphunt_dxsummit_attempt_summary('JSON', $att)
            . '; spot not sent.');
    if ($status !== '' && $status !== 'ok')
        return array('rejected', 'DX Summit rejected the spot as '
            . $payload['de_call'] . ': '
            . fphunt_cluster_quote($status, 160)
            . ' (HTTP ' . $code . ')');
    return array('failed', 'DX Summit answered '
        . fphunt_dxsummit_attempt_summary('JSON', $att)
        . ' with no recognisable status; spot not sent.');
}
// Test mode: validate payload + GET reachability only, NO post.
// Returns [status, detail]: test_ok|failed.
function fphunt_dxsummit_test($cfg, $spot, $deCall) {
    $http = isset($cfg['http']) && is_callable($cfg['http'])
        ? $cfg['http'] : 'fphunt_dxsummit_http';
    $payload = fphunt_dxsummit_payload($spot, $deCall);
    if (!fphunt_valid_callsign($payload['de_call'])
        || !fphunt_valid_callsign($payload['dx_call'])
        || (float)$payload['frequency'] <= 0)
        return array('failed', 'DX Summit payload would be invalid ('
            . 'de_call ' . $payload['de_call'] . ', dx_call '
            . $payload['dx_call'] . ', frequency '
            . $payload['frequency'] . '); no spot submitted.');
    list($code, $resp, $err) = call_user_func($http, 'GET',
        fphunt_dxsummit_url(), null, fphunt_dxsummit_headers(), 8);
    if ($err !== '' || $code === 0)
        return array('failed', 'DX Summit endpoint unreachable: '
            . fphunt_sanitise_comment($err !== '' ? $err
                : 'no HTTP response', 180) . '; no spot submitted.');
    if ($code >= 200 && $code < 500)
        return array('test_ok', 'DX Summit endpoint reachable (HTTP '
            . $code . '), payload valid as ' . $payload['de_call']
            . '; no spot submitted (test).');
    return array('failed', 'DX Summit endpoint answered HTTP ' . $code
        . '; no spot submitted.');
}
// --- Spothole transport (mirrors spot page) ------------------
// POST JSON to https://spothole.app/api/v3/spot (OpenAPI v3;
// v1 compat wraps body as {spot:body} -> spot.spot -> 422, do not use)
// verified 2026-12-13): {spot:{dx_call,de_call,freq (Hz),
// time (epoch),mode,comment,activities:['QRP']},
// handling:{upstream_providers:['Cluster'],
// upstream_credentials:{Cluster:{home_node,callsign,
// password}}}} with an X-API-Key header (key from M0TRT).
// Required: dx_call, de_call, freq, time. Mode enum CW, SSB,
// AM, FM, FT8, FT4, RTTY, DATA. 201 "OK" = sent; 401 (bad
// key) / 403 / 422 = rejected quoting the body; anything else
// = failed. Upstream Cluster credentials are included only
// when a cluster password is set AND the credential call's
// base matches de_call (SSID allowed) - in practice fixed
// W8PIG spotter mode; member mode spots go to Spothole only
// and the log detail says so honestly. The API key and
// cluster password are never displayed or logged.
// $cfg['http'] may inject a test callable, same signature as
// the DX Summit transport.
function fphunt_spothole_url() {
    return defined('FPHUNT_SPOTHOLE_URL') && FPHUNT_SPOTHOLE_URL !== ''
        ? (string)FPHUNT_SPOTHOLE_URL
        : 'https://spothole.app/api/v3/spot';
}
function fphunt_spothole_options_url() {
    $url = fphunt_spothole_url();
    return preg_match('#/spot$#', $url)
        ? preg_replace('#/spot$#', '/options', $url)
        : rtrim($url, '/') . '/options';
}
// Hunt/spot mode -> Spothole mode enum; '' = omit the field
// (mode is optional; an unmappable mode must not 422).
function fphunt_spothole_mode($mode) {
    $m = strtoupper(trim((string)$mode));
    if (in_array($m, array('CW','SSB','AM','FM','FT8','FT4','RTTY'), true))
        return $m;
    if ($m === 'LSB' || $m === 'USB') return 'SSB';
    if (in_array($m, array('DIGITAL','DIGI','DATA','PSK','PSK31',
        'PSK63','JS8','JT65','JT9','MSK144','FT8/FT4'), true))
        return 'DATA';
    return '';
}
// "FP -5173 QRP CW 5W PA" (power only when known), cap ~60.
function fphunt_spothole_comment($spot) {
    if (isset($spot['comment']) && trim((string)$spot['comment']) !== '')
        return fphunt_sanitise_comment($spot['comment'], 60);
    $parts = array();
    if (!empty($spot['fpn'])) $parts[] = 'FP ' . fphunt_fpn($spot['fpn']);
    $parts[] = 'QRP';
    $mode = fphunt_spothole_mode(isset($spot['mode']) ? $spot['mode'] : '');
    if ($mode !== '') $parts[] = $mode;
    elseif (!empty($spot['mode']))
        $parts[] = strtoupper(trim((string)$spot['mode']));
    $power = isset($spot['power']) ? $spot['power']
        : (isset($spot['power_w']) ? $spot['power_w'] : null);
    if (is_numeric($power) && (float)$power > 0) {
        $w = rtrim(rtrim(number_format((float)$power, 2, '.', ''), '0'), '.');
        $parts[] = $w . 'W';
    } elseif (is_string($power)
        && preg_match('/^(\d+(?:\.\d+)?)\s*W$/i', trim($power), $pm)
        && (float)$pm[1] > 0) {
        $parts[] = $pm[1] . 'W';
    }
    if (!empty($spot['state'])) $parts[] = strtoupper(trim((string)$spot['state']));
    elseif (!empty($spot['country'])) $parts[] = trim((string)$spot['country']);
    return fphunt_sanitise_comment(implode(' ', $parts), 60);
}
// Base callsign: strip SSID and any /suffix (W8PIG-1 -> W8PIG).
function fphunt_spothole_base_call($call) {
    $c = fphunt_norm_call($call);
    $c = preg_replace('#/.*$#', '', $c);
    return preg_replace('/-\d+$/', '', $c);
}
// Decide upstream Cluster handling for this spotter.
// Returns [included, note]: note explains either way for the
// relay log (never contains the password).
function fphunt_spothole_upstream($cfg, $deCall) {
    $credCall = isset($cfg['spothole_cluster_call'])
        ? fphunt_norm_call($cfg['spothole_cluster_call']) : '';
    $homeNode = isset($cfg['spothole_home_node'])
        ? trim((string)$cfg['spothole_home_node']) : '';
    if (!isset($cfg['spothole_cluster_password'])
        || fphunt_secret_trim($cfg['spothole_cluster_password']) === '')
        return array(false, 'Spothole only, no upstream Cluster '
            . '(upstream cluster password not set)');
    if ($credCall === '' || $homeNode === ''
        || fphunt_spothole_base_call($credCall)
            !== fphunt_spothole_base_call($deCall))
        return array(false, 'Spothole only, no upstream Cluster '
            . '(upstream credential call '
            . ($credCall === '' ? '(blank)' : $credCall)
            . ' does not match spotter ' . fphunt_norm_call($deCall)
            . ' - upstream needs fixed W8PIG spotter mode)');
    return array(true, 'upstream Cluster via ' . $homeNode
        . ' as ' . $credCall);
}
function fphunt_spothole_payload($cfg, $spot, $deCall, $now = null) {
    $inner = array(
        'dx_call' => fphunt_norm_call($spot['callsign']),
        'de_call' => fphunt_norm_call($deCall),
        'freq' => (int)round((float)$spot['freq_khz'] * 1000),
        'time' => $now === null ? time() : (int)$now,
        'comment' => fphunt_spothole_comment($spot),
        'activities' => array('QRP'),
    );
    $mode = fphunt_spothole_mode(isset($spot['mode']) ? $spot['mode'] : '');
    if ($mode !== '') $inner['mode'] = $mode;
    $payload = array('spot' => $inner);
    list($upstream, $note) = fphunt_spothole_upstream($cfg, $deCall);
    if ($upstream) {
        $payload['handling'] = array(
            'upstream_providers' => array('Cluster'),
            'upstream_credentials' => array('Cluster' => array(
                'home_node' => trim((string)$cfg['spothole_home_node']),
                'callsign' => fphunt_norm_call($cfg['spothole_cluster_call']),
                'password' => fphunt_secret_trim($cfg['spothole_cluster_password']),
            )),
        );
    }
    return array($payload, $upstream, $note);
}
function fphunt_spothole_headers($cfg) {
    $headers = array(
        'Content-Type: application/json',
        'Accept: application/json, text/plain, */*',
        'User-Agent: FlyingPigsSpot/1.0 (Flying Pigs QRP Club; https://fpqrp.org/)',
    );
    if (isset($cfg['spothole_api_key'])
        && fphunt_secret_header_value($cfg['spothole_api_key']) !== '')
        $headers[] = 'X-API-Key: '
            . fphunt_secret_header_value($cfg['spothole_api_key']);
    return $headers;
}
// Belt and braces: a quoted server body/error must never leak
// the API key or cluster password into the relay log.
function fphunt_spothole_scrub($text, $cfg) {
    foreach (array('spothole_api_key','spothole_cluster_password') as $k) {
        if (!isset($cfg[$k])) continue;
        foreach (array_unique(array((string)$cfg[$k],
                fphunt_secret_trim($cfg[$k]),
                fphunt_secret_header_value($cfg[$k]))) as $secret) {
            if ($secret !== '')
                $text = str_replace($secret, '(redacted)', (string)$text);
        }
    }
    return (string)$text;
}
function fphunt_spothole_http($method, $url, $body, $headers, $timeout) {
    // Same generic HTTPS helper as the DX Summit transport.
    return fphunt_dxsummit_http($method, $url, $body, $headers, $timeout);
}
// Diagnostic for a rejected spot: payload size + key names
// only (no values, no secrets).
function fphunt_spothole_payload_diag($payload, $body) {
    $spotKeys = isset($payload['spot']) && is_array($payload['spot'])
        ? implode(',', array_keys($payload['spot'])) : '';
    return ' [payload ' . strlen((string)$body) . ' bytes; keys '
        . implode(',', array_keys((array)$payload))
        . '; spot keys ' . $spotKeys . ']';
}

// Full sent payload for relay log: JSON verbatim except cluster
// password redacted by value and field pattern; API key is a
// header, never in payload. Truncated ~500 chars.
function fphunt_spothole_payload_log($json, $cfg) {
    $safe = fphunt_spothole_scrub((string)$json, $cfg);
    $safe = preg_replace('/"password"\s*:\s*"[^"]*"/',
        '"password":"[redacted]"', $safe);
    if (strlen($safe) > 500)
        $safe = substr($safe, 0, 500) . '...[truncated]';
    return ' [sent payload: ' . $safe . ']';
}
// Spothole replies JSON string: "OK" upstream success, or
// 201 "Warning - ... saved to Spothole only" upstream failure.
function fphunt_spothole_response_text($resp) {
    $d = json_decode(trim((string)$resp), true);
    if (is_string($d)) return trim($d);
    return trim(trim((string)$resp), '"');
}
// Returns [status, detail]: sent|rejected|failed.
function fphunt_spothole_submit($cfg, $spot, $deCall, $now = null) {
    if (!isset($cfg['spothole_api_key'])
        || fphunt_secret_header_value($cfg['spothole_api_key']) === '')
        return array('failed', 'Spothole API key not configured '
            . '(an admin enters the key from M0TRT in the spot page '
            . 'relay settings); spot not sent.');
    $http = isset($cfg['http']) && is_callable($cfg['http'])
        ? $cfg['http'] : 'fphunt_spothole_http';
    list($payload, $upstream, $note) =
        fphunt_spothole_payload($cfg, $spot, $deCall, $now);
    $json = json_encode($payload);
    if ($json === false || $json === '')
        return array('failed', 'Spothole payload could not be '
            . 'JSON-encoded (' . json_last_error_msg()
            . '); spot not sent.');
    list($code, $resp, $err) = call_user_func($http, 'POST',
        fphunt_spothole_url(), $json,
        fphunt_spothole_headers($cfg), 8);
    $code = (int)$code;
    $quote = fphunt_cluster_quote(
        fphunt_spothole_scrub($err !== '' ? $err : $resp, $cfg), 160);
    $respText = fphunt_spothole_response_text(
        fphunt_spothole_scrub($resp, $cfg));
    if ($code >= 200 && $code < 300
            && strcasecmp($respText, 'OK') === 0)
        return array('sent', 'Sent via Spothole (spothole.app) as '
            . $payload['spot']['de_call'] . ' (' . $note . ').'
            . ' [response: "OK"]'
            . fphunt_spothole_payload_log($json, $cfg));
    if ($code >= 200 && $code < 300)
        return array('failed', 'Spothole accepted the spot as '
            . $payload['spot']['de_call'] . ' but upstream failed: '
            . fphunt_cluster_quote($respText !== '' ? $respText
                : '(empty body)', 200)
            . ' [response: ' . fphunt_cluster_quote($respText, 200) . ']'
            . fphunt_spothole_payload_log($json, $cfg)
            . '; spot not sent to the cluster.');
    if (in_array($code, array(401, 403, 422), true))
        return array('rejected', 'Spothole rejected the spot as '
            . $payload['spot']['de_call'] . ' (HTTP ' . $code . '): '
            . $quote . fphunt_spothole_payload_diag($payload, $json)
            . fphunt_spothole_payload_log($json, $cfg)
            . '; spot not sent.');
    if ($err !== '' || $code === 0)
        return array('failed', 'Spothole HTTPS POST failed: '
            . $quote . '; spot not sent.');
    return array('failed', 'Spothole answered HTTP ' . $code . ': '
        . $quote . '; spot not sent.');
}
// Test mode: GET /api/v3/options reachability + key/credential
// presence only, NO post. Returns [status, detail]:
// test_ok|failed. Secrets are reported set/not set only.
function fphunt_spothole_test($cfg, $spot, $deCall, $now = null) {
    $http = isset($cfg['http']) && is_callable($cfg['http'])
        ? $cfg['http'] : 'fphunt_spothole_http';
    list($payload, $upstream, $note) =
        fphunt_spothole_payload($cfg, $spot, $deCall, $now);
    if (!fphunt_valid_callsign($payload['spot']['de_call'])
        || !fphunt_valid_callsign($payload['spot']['dx_call'])
        || $payload['spot']['freq'] <= 0)
        return array('failed', 'Spothole payload would be invalid ('
            . 'de_call ' . $payload['spot']['de_call'] . ', dx_call '
            . $payload['spot']['dx_call'] . ', freq '
            . $payload['spot']['freq'] . ' Hz); no spot submitted.');
    list($code, $resp, $err) = call_user_func($http, 'GET',
        fphunt_spothole_options_url(), null,
        fphunt_spothole_headers($cfg), 8);
    $code = (int)$code;
    if ($err !== '' || $code === 0)
        return array('failed', 'Spothole endpoint unreachable: '
            . fphunt_sanitise_comment(fphunt_spothole_scrub(
                $err !== '' ? $err : 'no HTTP response', $cfg), 180)
            . '; no spot submitted.');
    if ($code < 200 || $code >= 500)
        return array('failed', 'Spothole endpoint answered HTTP '
            . $code . '; no spot submitted.');
    $keySet = isset($cfg['spothole_api_key'])
        && fphunt_secret_header_value($cfg['spothole_api_key']) !== '';
    if (!$keySet)
        return array('failed', 'Spothole endpoint reachable (HTTP '
            . $code . ') but Spothole API key not configured '
            . '(an admin enters the key from M0TRT in the spot page '
            . 'relay settings); no spot submitted.');
    return array('test_ok', 'Spothole endpoint reachable (HTTP '
        . $code . '), API key set, payload valid as '
        . $payload['spot']['de_call'] . ' (' . $note
        . '); no spot submitted (test).');
}
// Spot another station. $spot: callsign, freq_khz, mode, fpn,
// state, country, comment, heard (etiquette affirmation).
// Returns [status, message]: sent|test_ok|disabled|
// rate_limited|rejected|failed|invalid|logged_out|own_call.
// test_ok/sent require a verified cluster session (see
// fphunt_cluster_session_evidence); a silent or TLS-garbage
// endpoint logs failed, never success. Host may carry an
// ssl:// or tls:// prefix (TLS-wrapped nodes, often :443),
// inherited from the spot page config when present.
// Never throws; no real node is contacted unless configured.

// --- Discord webhook relay (mirrors spot page) ---------------
// Spot 'em posts to the FP Discord channel webhook, settings
// inherited from spot_cluster_settings (edited on spot admin).
// Webhook URL is a secret: never displayed/logged, redacted
// from errors. allowed_mentions parse=[] - comments can never
// ping @everyone/@here/roles. Independent of cluster relay.
function fphunt_discord_valid_webhook_url($url) {
    $url = trim((string)$url);
    if ($url === '') return false;
    $p = parse_url($url);
    if (!$p || !isset($p['scheme'], $p['host'], $p['path']))
        return false;
    if (strtolower($p['scheme']) !== 'https') return false;
    if (!in_array(strtolower($p['host']), array('discord.com',
            'discordapp.com','canary.discord.com',
            'ptb.discord.com'), true)) return false;
    if (isset($p['user']) || isset($p['pass'])
        || isset($p['port']) || isset($p['query'])
        || isset($p['fragment'])) return false;
    return (bool)preg_match(
        '#^/api/webhooks/[0-9]+/[A-Za-z0-9._-]+/?$#', $p['path']);
}
function fphunt_discord_redact($text, $url) {
    $text = (string)$text;
    $url = trim((string)$url);
    if ($url !== '') $text = str_replace($url, '[webhook]', $text);
    return preg_replace(
        '#https://[a-z.]*discord(app)?\.com/api/webhooks/\S+#i',
        '[webhook]', $text);
}
function fphunt_discord_message($spot) {
    $who = fphunt_norm_call($spot['callsign']);
    $bits = array();
    if (!empty($spot['fpn']) && (int)$spot['fpn'] !== 0)
        $bits[] = 'FP ' . fphunt_fpn($spot['fpn']);
    if (!empty($spot['state']))
        $bits[] = strtoupper(trim((string)$spot['state']));
    elseif (!empty($spot['country']))
        $bits[] = trim((string)$spot['country']);
    if ($bits) $who .= ' (' . implode(', ', $bits) . ')';
    $freq = rtrim(rtrim(number_format(
        (float)$spot['freq_khz'], 1, '.', ''), '0'), '.');
    $line = "\xF0\x9F\x90\xB7 " . $who . ' on ' . $freq . ' kHz '
        . strtoupper(trim((string)$spot['mode']));
    if (isset($spot['power_w']) && $spot['power_w'] !== null
        && $spot['power_w'] !== '')
        $line .= ', ' . rtrim(rtrim(number_format(
            (float)$spot['power_w'], 1, '.', ''), '0'), '.') . 'W';
    $comment = fphunt_sanitise_comment(
        isset($spot['comment']) ? $spot['comment'] : '', 80);
    $comment = str_replace(array('\\','*','_','~','|'),
        array('\\\\','\\*','\\_','\\~','\\|'), $comment);
    if ($comment !== '') $line .= ' - ' . $comment;
    return $line . ' - https://fpqrp.org/spot/';
}
function fphunt_discord_payload($spot) {
    return array('username' => 'W8PIG Spots',
        'content' => fphunt_discord_message($spot),
        'allowed_mentions' => array('parse' => array()));
}
// Returns [status, message]: disabled/deduped/discord_sent/
// discord_failed. Dedupe identical message within 60s via
// hunt_spots + mirrored spot_relay_log. $http injectable:
// cfgOverride['_discord_http'] in tests.
function fphunt_discord_post(PDO $pdo, $user, $spot, $cfg,
        $now = null, $http = null) {
    $now = $now === null ? time() : (int)$now;
    $url = isset($cfg['discord_webhook_url'])
        ? fphunt_secret_trim($cfg['discord_webhook_url']) : '';
    if (empty($cfg['discord_enabled'])
        || !fphunt_discord_valid_webhook_url($url))
        return array('disabled', '');
    $payload = fphunt_discord_payload($spot);
    $command = 'DISCORD NEW ' . fphunt_norm_call($spot['callsign'])
        . ' ' . number_format((float)$spot['freq_khz'], 1, '.', '');
    // hunt_spots detail is exact; the spot_relay_log mirror is
    // prefixed, so dedupe against hunt_spots (spot page dedupes
    // its own identical rows in spot_relay_log).
    if (fphunt_table_exists($pdo, 'hunt_spots')) {
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM hunt_spots
                WHERE status='discord_sent' AND command=:cmd
                AND detail=:d AND created_at > :since");
            $stmt->execute(array(':cmd' => $command,
                ':d' => 'Discord: ' . $payload['content'],
                ':since' => $now - 60));
            if ((int)$stmt->fetchColumn() > 0)
                return array('deduped', '');
        } catch (Exception $e) { /* non-fatal */ }
    }
    if ($http === null)
        $http = isset($cfg['_discord_http']) ? $cfg['_discord_http']
            : 'fphunt_https_http';
    list($code, $resp, $err) = call_user_func($http, 'POST', $url,
        json_encode($payload),
        array('Content-Type: application/json',
            'User-Agent: FlyingPigsHunt/1.0 (https://fpqrp.org/hunt/)'),
        5);
    if ($code === 200 || $code === 204) {
        fphunt_spot_log($pdo, $user, $spot, 'discord_sent',
            'Discord: ' . $payload['content'], $command, $now);
        return array('discord_sent', 'Posted to Discord.');
    }
    $why = $err !== '' ? $err
        : ('HTTP ' . (int)$code . ' '
            . fphunt_sanitise_comment((string)$resp, 160));
    fphunt_spot_log($pdo, $user, $spot, 'discord_failed',
        'Discord post failed: ' . fphunt_discord_redact($why, $url),
        $command, $now);
    return array('discord_failed', '');
}

function fphunt_spot_em(PDO $pdo, $user, $spot, $now = null, $cfgOverride = null) {
    $now = $now === null ? time() : (int)$now;
    if (!$user) return array('logged_out', 'Log in to spot piggies.');
    $call = fphunt_norm_call(isset($spot['callsign']) ? $spot['callsign'] : '');
    if (!fphunt_valid_callsign($call))
        return array('invalid', 'Callsign does not look like a valid callsign.');
    if ($call === $user['call'])
        return array('own_call', 'That is you - spot yourself from the spotting page instead.');
    $freq = isset($spot['freq_khz']) ? (float)$spot['freq_khz'] : 0;
    if ($freq < 1000 || $freq > 148000)
        return array('invalid', 'Frequency must be in kHz (e.g. 7060).');
    if (empty($spot['heard']))
        return array('invalid', 'Please confirm you actually heard or worked '
            . $call . ' - cluster spots must be real reports.');
    $spot['callsign'] = $call; $spot['freq_khz'] = $freq;
    $command = fphunt_spot_command($spot);
    $cfg = fphunt_cluster_cfg($cfgOverride, $pdo);
    $loginCall = fphunt_cluster_login_call($cfg, $user['call']);
    if (!$cfg['enabled']
        || ($cfg['transport'] === 'telnet' && $cfg['host'] === '')) {
        fphunt_spot_log($pdo,$user,$spot,'disabled',
            'Cluster relay not enabled/configured.',$command,$now);
        list(, $discordMsg) = fphunt_discord_post(
            $pdo, $user, $spot, $cfg, $now);
        return array('disabled', 'Cluster relay is off - spot not sent. '
            . '(An admin enables it in the spot page relay settings; '
            . $call . ' is still on the ' . fphunt_brand_word('noun') . ' list here.)'
            . ($discordMsg !== '' ? ' ' . $discordMsg : ''));
    }
    // Rate limits: one relay per member per interval (spot page
    // rule), plus same-station repeat guard across members.
    // Exempt actors (FPHUNT_CLUSTER_RATE_EXEMPT, default AC9HP
    // while debugging) skip both relay guards.
    if (!fphunt_cluster_rate_exempt($user['call'],
            isset($cfg['rate_exempt']) ? $cfg['rate_exempt'] : '')
        && fphunt_table_exists($pdo, 'hunt_spots')) {
        $s = $pdo->prepare("SELECT MAX(created_at) FROM hunt_spots
            WHERE actor_call=:ac AND status IN ('sent','test_ok')");
        $s->execute(array(':ac'=>$user['call']));
        $last = $s->fetchColumn();
        if ($last !== false && $last !== null
            && ($now - (int)$last) < $cfg['min_interval'] * 60) {
            $wait = (int)ceil($cfg['min_interval'] - ($now-(int)$last)/60);
            fphunt_spot_log($pdo,$user,$spot,'rate_limited',
                'Relay held: actor rate limit.',$command,$now);
            return array('rate_limited', 'Cluster spot held for about ' . $wait
                . ' more minute' . ($wait===1?'':'s')
                . ' (one cluster spot per ' . $cfg['min_interval']
                . ' minutes keeps the cluster happy).');
        }
        $s = $pdo->prepare("SELECT MAX(created_at) FROM hunt_spots
            WHERE callsign=:c AND status='sent'");
        $s->execute(array(':c'=>$call));
        $last = $s->fetchColumn();
        if ($last !== false && $last !== null
            && ($now - (int)$last) < $cfg['min_interval'] * 60) {
            $wait = (int)ceil($cfg['min_interval'] - ($now-(int)$last)/60);
            fphunt_spot_log($pdo,$user,$spot,'rate_limited',
                'Relay held: same station spotted recently.',$command,$now);
            return array('rate_limited', $call . ' was already spotted to the '
                . 'cluster a few minutes ago - held for about ' . $wait
                . ' more minute' . ($wait===1?'':'s') . '.');
        }
    }
    if ($cfg['transport'] === 'dxsummit') {
        if ($cfg['test_mode']) {
            list($st, $detail) = fphunt_dxsummit_test($cfg, $spot, $loginCall);
            fphunt_spot_log($pdo,$user,$spot,$st,
                'Test mode: ' . $detail, $command, $now);
            return array($st, $st === 'test_ok'
                ? 'Cluster relay is in test mode - DX Summit reachable, '
                    . 'payload valid, but no spot was sent yet.'
                : 'DX Summit relay test failed - spot not sent. '
                    . 'An admin can check the relay log.');
        }
        list($st, $detail) = fphunt_dxsummit_submit($cfg, $spot, $loginCall);
        fphunt_spot_log($pdo,$user,$spot,$st,$detail,$command,$now);
        if ($st === 'sent') {
            list(, $discordMsg) = fphunt_discord_post(
                $pdo, $user, $spot, $cfg, $now);
            return array('sent', 'Spotted ' . $call . ' via DX Summit as '
                . $loginCall . ' - other piggies can '
                . fphunt_brand_word('verb') . ' them now. '
                . 'It should appear on DXWatch shortly.'
                . ($discordMsg !== '' ? ' ' . $discordMsg : ''));
        }
        if ($st === 'rejected')
            return array('rejected', 'DX Summit rejected the spot - '
                . 'not sent. An admin can check the relay log.');
        return array('failed', 'DX Summit relay failed - spot not sent. '
            . 'An admin can check the relay log.');
    }
    if ($cfg['transport'] === 'spothole') {
        if ($cfg['test_mode']) {
            list($st, $detail) = fphunt_spothole_test($cfg, $spot, $loginCall, $now);
            fphunt_spot_log($pdo,$user,$spot,$st,
                'Test mode: ' . $detail, $command, $now);
            return array($st, $st === 'test_ok'
                ? 'Cluster relay is in test mode - Spothole reachable, '
                    . 'API key set, payload valid, but no spot was sent yet.'
                : 'Spothole relay test failed - spot not sent. '
                    . 'An admin can check the relay log.');
        }
        list($st, $detail) = fphunt_spothole_submit($cfg, $spot, $loginCall, $now);
        fphunt_spot_log($pdo,$user,$spot,$st,$detail,$command,$now);
        if ($st === 'sent') {
            list(, $discordMsg) = fphunt_discord_post(
                $pdo, $user, $spot, $cfg, $now);
            return array('sent', 'Spotted ' . $call . ' via Spothole as '
                . $loginCall . ' - other piggies can '
                . fphunt_brand_word('verb') . ' them now. '
                . 'It should appear on DXWatch shortly.'
                . ($discordMsg !== '' ? ' ' . $discordMsg : ''));
        }
        if ($st === 'rejected')
            return array('rejected', 'Spothole rejected the spot - '
                . 'not sent. An admin can check the relay log.');
        return array('failed', 'Spothole relay failed - spot not sent. '
            . 'An admin can check the relay log.');
    }
    $errDetail = '';
    $sock = fphunt_cluster_connect($cfg['host'], $cfg['port'],
        $cfg['connect_timeout'],
        isset($cfg['tls_verify']) ? $cfg['tls_verify'] : false,
        $errDetail);
    if (!$sock) {
        fphunt_spot_log($pdo,$user,$spot,'failed',
            'Connect to '.$cfg['host'].':'.$cfg['port'].' failed: '.$errDetail,
            $command,$now);
        return array('failed', 'DX cluster relay failed to connect - spot not sent. '
            . 'An admin can check the relay log.');
    }
    stream_set_blocking($sock, false);
    $readSecs = max(1, $cfg['read_timeout']);
    try {
        // Greeting/login prompt/banner, or nothing until the
        // callsign is sent (some nodes). Either way, success
        // below requires recognisable cluster text - a silent
        // or TLS endpoint must not fake test_ok/sent.
        $greeting = fphunt_cluster_read_session($sock,microtime(true)+$readSecs,fphunt_cluster_greeting_stop());
        if (!fphunt_cluster_session_evidence($greeting))
            $greeting .= fphunt_cluster_read_session($sock,microtime(true)+1,fphunt_cluster_greeting_stop());
        fwrite($sock, $loginCall . "\r\n");
        $after = fphunt_cluster_read_session($sock,microtime(true)+$readSecs,fphunt_cluster_after_login_stop());
        if ($cfg['password'] !== '' && stripos($after,'password') !== false) {
            fwrite($sock, $cfg['password'] . "\r\n");
            $after .= fphunt_cluster_read_session($sock,microtime(true)+$readSecs,fphunt_cluster_after_login_stop());
        }
        $session = $greeting . $after;
        if (!fphunt_cluster_session_evidence($session)) {
            @fwrite($sock, "bye\r\n"); fclose($sock);
            fphunt_spot_log($pdo,$user,$spot,'failed',
                fphunt_cluster_no_session_detail($cfg['host'],$cfg['port'],$session),
                $command,$now);
            return array('failed', 'DX cluster relay could not verify a '
                . 'cluster session at '.$cfg['host'].':'.$cfg['port']
                . ' - spot not sent. An admin can check the relay log.');
        }
        if (preg_match('/\b(not registered|login failed|access denied|invalid callsign|unknown callsign|callsign is invalid|invalid.*callsign)\b/i',$after)) {
            @fwrite($sock, "bye\r\n"); fclose($sock);
            fphunt_spot_log($pdo,$user,$spot,'rejected',
                'Node refused login '.$loginCall.' at '
                .$cfg['host'].':'.$cfg['port'].': '
                .fphunt_cluster_quote($after),$command,$now);
            return array('rejected', 'DX cluster node refused the '
                . $loginCall . ' login - spot not sent. '
                . 'An admin can check the relay log.');
        }
        if ($cfg['test_mode']) {
            @fwrite($sock, "bye\r\n"); fclose($sock);
            fphunt_spot_log($pdo,$user,$spot,'test_ok',
                'Test mode: verified cluster session, logged in as '.$loginCall.' at '
                .$cfg['host'].':'.$cfg['port'].'; no spot sent.',$command,$now);
            return array('test_ok', 'Cluster relay is in test mode - cluster '
                . 'session verified, but no spot was sent to the cluster yet.');
        }
        fwrite($sock, $command . "\r\n");
        $echo = fphunt_cluster_read_echo($sock,$call,$freq,microtime(true)+2);
        @fwrite($sock, "bye\r\n"); fclose($sock);
        if (fphunt_cluster_echo_error($echo)) {
            fphunt_spot_log($pdo,$user,$spot,'rejected',
                'Node rejected the spot via '.$cfg['host'].':'.$cfg['port']
                .' as '.$loginCall.': '.fphunt_cluster_quote($echo,160),
                $command,$now);
            return array('rejected', 'DX cluster node rejected the spot - '
                . 'not sent. An admin can check the relay log.');
        }
        $detail = 'Sent via '.$cfg['host'].':'.$cfg['port'].' as '.$loginCall
            .' (verified cluster session'
            .(fphunt_cluster_echo_is_spot($echo,$call,$freq)
                ? ', spot echo received).' : ', no echo received).');
        fphunt_spot_log($pdo,$user,$spot,'sent',$detail,$command,$now);
        list(, $discordMsg) = fphunt_discord_post(
            $pdo, $user, $spot, $cfg, $now);
        return array('sent', 'Spotted ' . $call . ' to the DX cluster as '
            . $loginCall . ' - other piggies can ' . fphunt_brand_word('verb') . ' them now. '
            . 'It should appear on DXWatch shortly.'
            . ($discordMsg !== '' ? ' ' . $discordMsg : ''));
    } catch (Exception $e) {
        @fclose($sock);
        fphunt_spot_log($pdo,$user,$spot,'failed','Relay error: '.$e->getMessage(),$command,$now);
        return array('failed', 'DX cluster relay hit an error - spot not sent.');
    }
}
