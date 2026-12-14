<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
// Pork Hunt tests: cross-reference logic + graceful degradation.
// php tests/run-tests.php
error_reporting(E_ALL);
define('FPHUNT_WAS_DB_PATH', sys_get_temp_dir() . '/fphunt-test-none.sqlite');
require_once dirname(__DIR__) . '/huntlog.php';
$pass = 0; $fail = 0;
function ok($cond, $name) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "ok - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}
function test_db() {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec("CREATE TABLE members (id INTEGER PRIMARY KEY, fpn INTEGER,
        callsign TEXT, firstname TEXT, state TEXT, is_sk INTEGER, is_admin INTEGER)");
    $pdo->exec("CREATE TABLE qsos (id INTEGER PRIMARY KEY, owner_call TEXT,
        owner_fpn INTEGER, callsign TEXT, qso_date TEXT, utc TEXT,
        rst_sent TEXT, rst_rcvd TEXT, khz TEXT, band TEXT, mode TEXT,
        name TEXT, spc TEXT, country TEXT, fp TEXT, comment TEXT,
        confirmed INTEGER, created_at INTEGER, updated_at INTEGER)");
    $pdo->exec("CREATE TABLE spots (id INTEGER PRIMARY KEY, callsign TEXT,
        fpn INTEGER, name TEXT, state TEXT, is_javelina INTEGER,
        freq_khz REAL, band TEXT, mode TEXT, power_w REAL, comment TEXT,
        duration_min INTEGER, spotted_at INTEGER, updated_at INTEGER,
        expires_at INTEGER, ended_at INTEGER)");
    $pdo->exec("CREATE TABLE external_spots (id INTEGER PRIMARY KEY,
        dedupe_key TEXT, callsign TEXT, fpn INTEGER, name TEXT, state TEXT,
        source TEXT, freq_khz REAL, band TEXT, mode TEXT, spotter TEXT,
        snr INTEGER, comment TEXT, spotted_at INTEGER, last_seen INTEGER,
        rx_count INTEGER NOT NULL DEFAULT 0)");
    $pdo->exec("CREATE TABLE presence (callsign TEXT PRIMARY KEY, fpn INTEGER,
        session_id TEXT, joined_at INTEGER, last_seen INTEGER,
        last_active INTEGER, is_bot INTEGER, is_javelina INTEGER)");
    $pdo->exec("CREATE TABLE messages (id INTEGER PRIMARY KEY, fpn INTEGER,
        callsign TEXT, body TEXT, created_at INTEGER)");
    $pdo->exec("CREATE TABLE spot_relay_log (id INTEGER PRIMARY KEY,
        spot_id INTEGER, callsign TEXT, status TEXT, detail TEXT,
        command TEXT, created_at INTEGER)");
    $pdo->exec("CREATE TABLE qrz_cache (callsign TEXT PRIMARY KEY, state TEXT,
        name TEXT, country TEXT, fetched_at INTEGER)");
    return $pdo;
}
$now = strtotime('2026-12-12 18:00:00 UTC');
$pdo = test_db();
$user = array('call'=>'AC9HP','fpn'=>-4286,'is_javelina'=>false,
              'name'=>'Wayne','state'=>'IN');
// Wayne's log: IN + OH standard (after cutoff), KY only BEFORE
// cutoff (does not count standard, counts WAS-2026? no - 2025),
// DC counts as MD, one DX country worked (Germany), FP-57 worked.
$ins = $pdo->prepare("INSERT INTO qsos (owner_call,owner_fpn,callsign,
    qso_date,utc,rst_sent,rst_rcvd,khz,band,mode,spc,country,fp,created_at,updated_at)
    VALUES ('AC9HP',-4286,:c,:d,'1200','599','599','','40M','CW',:s,:ct,:fp,0,0)");
foreach (array(
    array('KB9BVN','2026-12-10','IN','','-57'),
    array('N8IE','2026-12-11','OH','','-6'),
    array('W4XYZ','2025-06-01','KY','',''),
    array('K3ABC','2026-12-09','DC','',''),
    array('DL1ABC','2026-12-10','','Germany',''),
    array('VE3XYZ','2026-12-10','','Canada',''), // Canada is not DX
) as $q) $ins->execute(array(':c'=>$q[0],':d'=>$q[1],':s'=>$q[2],':ct'=>$q[3],':fp'=>$q[4]));

$w = fphunt_worked_sets($pdo, $user, 2026);
ok(isset($w['states']['IN']) && isset($w['states']['OH']), 'standard states counted');
ok(!isset($w['states']['KY']), 'pre-cutoff QSO does not count standard');
ok(isset($w['states']['MD']), 'DC counts as MD');
ok(isset($w['countries']['germany']) && !isset($w['countries']['canada']),
   'DX countries, Canada excluded');
ok(isset($w['fpns'][-57]) && isset($w['fpns'][-6]),
   'worked FP numbers collected as negative keys');
$p = fphunt_progress($w);
ok($p['was'] === 3 && $p['conus'] === 3, 'progress WAS/CONUS counts');
ok(in_array('KY', $p['was_needed'], true), 'KY still needed');
ok($p['dx'] === 1 && $p['dx_next'][0] === 10, 'DX next level Piglet');

// Spots: KY piggie in Sty (needed state), IN piggie Wild (worked
// state, new pig), DL piggie Wild via qrz country (needed country,
// state blank), Wayne himself, expired spot, stale wild spot.
$pdo->exec("INSERT INTO qrz_cache VALUES ('DL2PIG','','','France',0)");
$sp = $pdo->prepare("INSERT INTO spots (callsign,fpn,name,state,is_javelina,
    freq_khz,band,mode,power_w,comment,duration_min,spotted_at,updated_at,expires_at,ended_at)
    VALUES (:c,:f,:n,:s,0,:fq,:b,'CW',5,:cm,30,:t,:t,:e,NULL)");
$sp->execute(array(':c'=>'W4PIG',':f'=>1001,':n'=>'Karl',':s'=>'KY',':fq'=>7060.0,
    ':b'=>'40M',':cm'=>'CQ FP',':t'=>$now-300,':e'=>$now+1200));
$sp->execute(array(':c'=>'AC9HP',':f'=>4286,':n'=>'Wayne',':s'=>'IN',':fq'=>7030.0,
    ':b'=>'40M',':cm'=>'',':t'=>$now-120,':e'=>$now+1500));
$sp->execute(array(':c'=>'K9OLD',':f'=>1002,':n'=>'Old',':s'=>'WY',':fq'=>7062.0,
    ':b'=>'40M',':cm'=>'',':t'=>$now-3600,':e'=>$now-60)); // expired
$ex = $pdo->prepare("INSERT INTO external_spots (dedupe_key,callsign,fpn,name,
    state,source,freq_khz,band,mode,spotter,snr,comment,spotted_at,last_seen)
    VALUES (:k,:c,:f,:n,:s,:src,:fq,:b,'CW',:sp,:snr,'',:t,:t)");
$ex->execute(array(':k'=>'a',':c'=>'W9PIG',':f'=>1003,':n'=>'Ivy',':s'=>'IN',
    ':src'=>'rbn',':fq'=>14060.0,':b'=>'20M',':sp'=>'W3LPL-#',':snr'=>18,':t'=>$now-240));
$ex->execute(array(':k'=>'b',':c'=>'DL2PIG',':f'=>1004,':n'=>'Hans',':s'=>'',
    ':src'=>'cluster',':fq'=>14062.0,':b'=>'20M',':sp'=>'OK1ABC',':snr'=>null,':t'=>$now-180));
// Same KY piggie also heard by RBN 0.4 kHz away -> merge.
$ex->execute(array(':k'=>'c',':c'=>'W4PIG',':f'=>1001,':n'=>'Karl',':s'=>'KY',
    ':src'=>'rbn',':fq'=>7060.4,':b'=>'40M',':sp'=>'N2WQ-#',':snr'=>12,':t'=>$now-60));
$ex->execute(array(':k'=>'d',':c'=>'K7STALE',':f'=>1005,':n'=>'Sue',':s'=>'NV',
    ':src'=>'rbn',':fq'=>7061.0,':b'=>'40M',':sp'=>'X-#',':snr'=>9,':t'=>$now-3600));

list($hunt, $notes) = fphunt_hunt_list($pdo, $user, $w, $now);
$calls = array_map(function($r){ return $r['call']; }, $hunt);
ok(count($hunt) === 4, 'expired + stale spots excluded, merge applied');
ok($calls[0] === 'W4PIG', 'needed-state piggie sorted first');
$ky = $hunt[0];
ok(in_array('Sty', $ky['sources'], true) && in_array('RBN', $ky['sources'], true),
   'Sty+Wild merged with both badges');
$badgeTypes = array_map(function($b){ return $b[0]; }, $ky['badges']);
ok(in_array('needed-state', $badgeTypes, true), 'needed-state badge');
ok(in_array('new-pig', $badgeTypes, true), 'new-pig badge');
$byCall = array(); foreach ($hunt as $r) $byCall[$r['call']] = $r;
$dlBadges = array_map(function($b){ return $b[0]; }, $byCall['DL2PIG']['badges']);
ok(in_array('needed-country', $dlBadges, true), 'needed-country badge via QRZ cache');
$inBadges = array_map(function($b){ return $b[0]; }, $byCall['W9PIG']['badges']);
ok(!in_array('needed-state', $inBadges, true)
   && in_array('new-pig', $inBadges, true), 'worked state: new-pig only');
ok($byCall['AC9HP']['is_you'] && $calls[count($calls)-1] === 'AC9HP',
   'own spot flagged and sorted last');
ok($byCall['W4PIG']['fpn'] === -1001 && $byCall['AC9HP']['fpn'] === -4286
   && $byCall['W9PIG']['fpn'] === -1003,
   'hunt rows fpn negative (legacy positive spot rows)');

// Logged-out: public list, no badges, no scores.
$wOut = fphunt_worked_sets($pdo, null, 2026);
list($huntOut, ) = fphunt_hunt_list($pdo, null, $wOut, $now);
ok(count($huntOut) === 4, 'logged-out sees public hunt list');
$anyBadge = false; foreach ($huntOut as $r) if ($r['badges']) $anyBadge = true;
ok(!$anyBadge, 'logged-out gets no personal badges');

// (Hunt chat rooms tested at the end; Sty tables seeded in
// test_db prove isolation there.)
$empty = new PDO('sqlite::memory:');
$empty->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$empty->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
list($h2, $n2) = fphunt_hunt_list($empty, $user,
    fphunt_worked_sets($empty, $user, 2026), $now);
ok($h2 === array() && count($n2) === 1, 'no spot tables: graceful note');
ok(fphunt_worked_sets($empty, $user, 2026)['has_log'] === false,
   'no qsos table: has_log false');


// ============ Real-time hunt logging ============
// Log the needed-state KY piggie from the hunt list.
list($st, $res) = fphunt_log_qso($pdo, $user, array(
    'callsign'=>'W4PIG','fp'=>'1001','name'=>'Karl','spc'=>'KY',
    'country'=>'','khz'=>'7060','band'=>'40M','mode'=>'CW',
    'rst_sent'=>'599','rst_rcvd'=>'579','qso_date'=>'2026-12-12',
    'utc'=>'1805','comment'=>'Pork Hunt 5W'), $now);
ok($st === 'logged', 'hunt log KY piggie');
ok(strpos($res['message'], 'KY counts toward WAS') !== false,
   'counts message names WAS');
$row = $pdo->query("SELECT * FROM qsos WHERE id=" . (int)$res['qso_id'])->fetch();
ok($row['owner_call']==='AC9HP' && (int)$row['owner_fpn']===-4286,
   'owner + negative owner_fpn');
ok($row['fp']==='-1001' && $row['spc']==='KY' && $row['country']===''
   && $row['band']==='40M' && $row['khz']==='7060' && $row['mode']==='CW',
   'fp negative, spc/band/khz stored awards-style');
$w2 = fphunt_worked_sets($pdo, $user, 2026);
ok(isset($w2['states']['KY']), 'KY now worked');
list($hunt2,) = fphunt_hunt_list($pdo, $user, $w2, $now);
$ky2 = null; foreach ($hunt2 as $r) if ($r['call']==='W4PIG') $ky2=$r;
$bt = array_map(function($b){return $b[0];}, $ky2['badges']);
ok(!in_array('needed-state',$bt,true) && $ky2['worked_at'] !== null,
   'needed badge clears, worked-just-now set');
// Exact dupe blocked; same piggie/band/day asks to confirm.
list($st,) = fphunt_log_qso($pdo, $user, array('callsign'=>'W4PIG','fp'=>'1001',
    'spc'=>'KY','khz'=>'7060','band'=>'40M','mode'=>'CW',
    'qso_date'=>'2026-12-12','utc'=>'1805'), $now);
ok($st === 'dupe_exact', 'exact dupe blocked');
list($st,) = fphunt_log_qso($pdo, $user, array('callsign'=>'W4PIG','fp'=>'1001',
    'spc'=>'KY','khz'=>'7061','band'=>'40M','mode'=>'SSB',
    'qso_date'=>'2026-12-12','utc'=>'1900'), $now);
ok($st === 'confirm_same_day', 'same piggie/band/day confirm prompt');
list($st,$res2) = fphunt_log_qso($pdo, $user, array('callsign'=>'W4PIG','fp'=>'1001',
    'spc'=>'KY','khz'=>'7061','band'=>'40M','mode'=>'SSB',
    'qso_date'=>'2026-12-12','utc'=>'1900'), $now, true);
ok($st === 'logged', 'confirmed second QSO logs');
// Validation rejects (awards rules).
foreach (array(
    array(array('callsign'=>'BAD!!','spc'=>'KY','band'=>'40M','mode'=>'CW',
        'qso_date'=>'2026-12-12','utc'=>'1800'), 'bad callsign rejected'),
    array(array('callsign'=>'W4PIG','spc'=>'KY','band'=>'40M','mode'=>'CW',
        'rst_sent'=>'999','qso_date'=>'2026-12-12','utc'=>'1800'), 'bad RST rejected'),
    array(array('callsign'=>'W4PIG','spc'=>'KY','khz'=>'999','mode'=>'CW',
        'qso_date'=>'2026-12-12','utc'=>'1800'), 'freq out of range rejected'),
    array(array('callsign'=>'W4PIG','spc'=>'','country'=>'','band'=>'40M',
        'mode'=>'CW','qso_date'=>'2026-12-12','utc'=>'1800'), 'no state/country rejected'),
    array(array('callsign'=>'W4PIG','spc'=>'KY','band'=>'40M','mode'=>'FM',
        'qso_date'=>'2026-12-12','utc'=>'1800'), 'bad mode rejected'),
    array(array('callsign'=>'AC9HP','spc'=>'IN','band'=>'40M','mode'=>'CW',
        'qso_date'=>'2026-12-12','utc'=>'1800'), 'own callsign rejected'),
) as $case) {
    list($st,) = fphunt_log_qso($pdo, $user, $case[0], $now, true);
    ok($st === 'invalid' || $st === 'own_call', $case[1]);
}
// Digital dB RST -> 599, mode mapped, DX row.
list($st,$resD) = fphunt_log_qso($pdo, $user, array('callsign'=>'DL2PIG',
    'fp'=>'1004','name'=>'Hans','spc'=>'','country'=>'France','khz'=>'14074',
    'mode'=>'FT8','rst_sent'=>'-07','rst_rcvd'=>'+03',
    'qso_date'=>'2026-12-12','utc'=>'1810','comment'=>'Pork Hunt'), $now);
$rowD = $pdo->query("SELECT * FROM qsos WHERE id=".(int)$resD['qso_id'])->fetch();
ok($st==='logged' && $rowD['mode']==='Digital' && $rowD['rst_sent']==='599'
   && $rowD['spc']==='' && $rowD['country']==='France' && $rowD['band']==='20M',
   'FT8 -> Digital, dB RST stored 599, DX row, band from freq');
ok(strpos($resD['message'],'France counts toward DX') !== false,
   'DX counts message');
// US country dropped on WAS row.
list(,$resU) = fphunt_log_qso($pdo, $user, array('callsign'=>'K7PIG','fp'=>'',
    'spc'=>'NV','country'=>'United States','band'=>'40M','mode'=>'CW',
    'qso_date'=>'2026-12-12','utc'=>'1820'), $now);
$rowU = $pdo->query("SELECT * FROM qsos WHERE id=".(int)$resU['qso_id'])->fetch();
ok($rowU['country']==='' && $rowU['spc']==='NV', 'US country dropped on WAS row');
// Logged-out + no qsos table.
list($st,) = fphunt_log_qso($pdo, null, array('callsign'=>'W4PIG'), $now);
ok($st === 'logged_out', 'logged-out cannot log');
list($st,) = fphunt_log_qso($empty, $user, array('callsign'=>'W4PIG'), $now);
ok($st === 'no_log_table', 'no qsos table: read-only message');
// Recent list + undo (owner-checked).
$recent = fphunt_recent_hunt_logs($pdo, $user, $now);
ok(count($recent) === 4, 'recent hunt logs today');
$other = array('call'=>'KB9BVN','fpn'=>-57,'is_javelina'=>false,'name'=>'Brian','state'=>'IN');
list($st,) = fphunt_undo_log($pdo, $other, $res['qso_id']);
ok($st === 'not_found', 'undo by non-owner refused');
list($st,) = fphunt_undo_log($pdo, $user, $res2['qso_id']);
ok($st === 'undone', 'undo own hunt log');
ok(!$pdo->query("SELECT id FROM qsos WHERE id=".(int)$res2['qso_id'])->fetch(),
   'undone QSO deleted');
// Javelina logs with owner_fpn 0 (awards behaviour).
$jav = array('call'=>'W9JAV','fpn'=>0,'is_javelina'=>true,'name'=>'','state'=>'');
list($st,$resJ) = fphunt_log_qso($pdo, $jav, array('callsign'=>'W4PIG',
    'fp'=>'1001','spc'=>'KY','band'=>'40M','mode'=>'CW',
    'qso_date'=>'2026-12-12','utc'=>'1830'), $now);
$rowJ = $pdo->query("SELECT * FROM qsos WHERE id=".(int)$resJ['qso_id'])->fetch();
ok($st==='logged' && (int)$rowJ['owner_fpn']===0, 'Javelina logs, owner_fpn 0');

// ============ Manual entry + roster lookup ============
$pdo->exec("INSERT INTO members VALUES (1,2041,'W4PIG','Karl','KY',0,0)");
$pdo->exec("INSERT INTO members VALUES (2,999,'K9SK','Old','WY',1,0)");
$pdo->exec("INSERT INTO members VALUES (3,-3000,'K8PIG','Neg','OH',0,0)");
$m = fphunt_roster_lookup($pdo, 'W4PIG');
ok(count($m)===1 && $m[0]['fpn']===-2041 && $m[0]['state']==='KY',
   'roster lookup prefills negative FP# (positive roster row)');
$mNeg = fphunt_roster_lookup($pdo, 'K8PIG');
ok(count($mNeg)===1 && $mNeg[0]['fpn']===-3000,
   'roster lookup negative FP# (negative roster row)');
ok(fphunt_parse_fp('2041') === '-2041'
   && fphunt_parse_fp('-2041') === '-2041'
   && fphunt_parse_fp('FP -2041') === '-2041'
   && fphunt_parse_fp('') === '',
   'manual FP input either sign stored negative, no double neg');
ok(fphunt_roster_lookup($pdo,'K9SK') === array(), 'SK excluded from lookup');
ok(fphunt_roster_lookup($pdo,'W1AW') === array(), 'non-member lookup empty');
// Manual non-member log.
list($st,$resM) = fphunt_log_qso($pdo, $user, array('callsign'=>'W1AW',
    'fp'=>'','name'=>'Hiram','spc'=>'CT','band'=>'40M','mode'=>'CW',
    'qso_date'=>'2026-12-12','utc'=>'1840','comment'=>'Pork Hunt'), $now);
ok($st==='logged', 'manual non-member log');

// ============ Spot 'em relay ============
ok(fphunt_spot_command(array('callsign'=>'W4PIG','freq_khz'=>7060.4,
    'fpn'=>2041,'mode'=>'CW','state'=>'KY','comment'=>''))
   === 'DX 7060.4 W4PIG FP -2041 QRP CW KY', 'spot command FP negative');
ok(fphunt_spot_command(array('callsign'=>'W4PIG','freq_khz'=>7060.4,
    'fpn'=>-2041,'mode'=>'CW','state'=>'KY','comment'=>''))
   === 'DX 7060.4 W4PIG FP -2041 QRP CW KY', 'spot command no double negation');
ok(strpos(fphunt_spot_command(array('callsign'=>'W4PIG','freq_khz'=>7060,
    'mode'=>'CW','comment'=>"hi\r\nDX 1 EVIL")), "\n") === false,
   'telnet injection stripped from comment');
// Disabled by default: clear message, nothing sent.
list($st,$msg) = fphunt_spot_em($pdo, $user, array('callsign'=>'W4PIG',
    'freq_khz'=>7060,'mode'=>'CW','fpn'=>2041,'state'=>'KY','heard'=>1), $now);
ok($st==='disabled' && strpos($msg,'relay is off')!==false,
   'disabled relay messaging');
// Etiquette affirmation + own call + logged-out.
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'W4PIG',
    'freq_khz'=>7060,'mode'=>'CW'), $now);
ok($st==='invalid', 'heard affirmation required');
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'AC9HP',
    'freq_khz'=>7060,'mode'=>'CW','heard'=>1), $now);
ok($st==='own_call', 'cannot spot yourself via hunt');
list($st,) = fphunt_spot_em($pdo,null,array('callsign'=>'W4PIG',
    'freq_khz'=>7060,'mode'=>'CW','heard'=>1), $now);
ok($st==='logged_out', 'logged-out cannot spot');
// Mock cluster: real send + rate limits (local mock only).
function start_mock($mode,$port) {
    $log = sys_get_temp_dir() . '/fphunt-mock-' . $mode . '-' . $port . '.log';
    @unlink($log);
    $proc = proc_open(array(PHP_BINARY, __DIR__.'/mock-cluster.php',
        (string)$port, $mode, $log),
        array(0=>array('pipe','r'),1=>array('file',$log.'.out','a'),
              2=>array('file',$log.'.out','a')), $pipes);
    for ($i=0;$i<50;$i++) {
        if (file_exists($log) && strpos(file_get_contents($log),'READY')!==false) break;
        usleep(100000);
    }
    return array($proc,$log);
}
$cfg = array('enabled'=>true,'host'=>'127.0.0.1','port'=>17431,
    'call'=>'W8PIG','password'=>'','test_mode'=>false,
    'min_interval'=>10,'rate_exempt'=>'','tls_verify'=>false,
    'connect_timeout'=>3,'read_timeout'=>2);
list($proc,$log) = start_mock('ok',17431);
list($st,$msg) = fphunt_spot_em($pdo,$user,array('callsign'=>'W4PIG',
    'freq_khz'=>7060.4,'mode'=>'CW','fpn'=>2041,'state'=>'KY','heard'=>1),
    $now,$cfg);
proc_close($proc);
$logText = file_exists($log) ? file_get_contents($log) : '';
ok($st==='sent', 'mock relay sent');
ok(strpos($logText,'GOT: W8PIG')!==false, 'mock got W8PIG login');
ok(strpos($logText,'GOT: DX 7060.4 W4PIG FP -2041 QRP CW KY')!==false,
   'mock got DX command');
ok((int)$pdo->query("SELECT COUNT(*) FROM spot_relay_log WHERE status='sent'")
    ->fetchColumn() === 1, 'mirrored to spot relay log');
// Spot-only creates no qsos row.
$qBefore = (int)$pdo->query("SELECT COUNT(*) FROM qsos")->fetchColumn();
list($st,) = fphunt_spot_em($pdo,$other,array('callsign'=>'N8IE',
    'freq_khz'=>7032,'mode'=>'CW','fpn'=>6,'state'=>'OH','heard'=>1),
    $now,$cfg); // no mock listening now -> failed, still no log row
ok((int)$pdo->query("SELECT COUNT(*) FROM qsos")->fetchColumn() === $qBefore,
   'spot-only creates no qsos row');
// Actor rate limit: Wayne spots again immediately.
list($st,$msg) = fphunt_spot_em($pdo,$user,array('callsign'=>'N8IE',
    'freq_khz'=>7032,'mode'=>'CW','fpn'=>6,'state'=>'OH','heard'=>1),
    $now+60,$cfg);
ok($st==='rate_limited', 'actor rate limit held');
// Same-station guard: Brian tries to spot W4PIG right after Wayne did.
list($st,) = fphunt_spot_em($pdo,$other,array('callsign'=>'W4PIG',
    'freq_khz'=>7060,'mode'=>'CW','fpn'=>2041,'state'=>'KY','heard'=>1),
    $now+120,$cfg);
ok($st==='rate_limited', 'same-station repeat guard');
// Rate-exempt actor (AC9HP debugging default): both guards
// skipped - Wayne re-spots the SAME station immediately.
$cfgExempt = $cfg; $cfgExempt['rate_exempt']='AC9HP';
$cfgExempt['port']=17438;
list($proc,$log) = start_mock('ok',17438);
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'W4PIG',
    'freq_khz'=>7060,'mode'=>'CW','fpn'=>2041,'state'=>'KY','heard'=>1),
    $now+180,$cfgExempt);
proc_close($proc);
ok($st==='sent', 'rate-exempt AC9HP skips actor + same-station guards');
// Non-exempt actor still held by same-station guard after that.
list($st,) = fphunt_spot_em($pdo,$other,array('callsign'=>'W4PIG',
    'freq_khz'=>7060,'mode'=>'CW','fpn'=>2041,'state'=>'KY','heard'=>1),
    $now+240,$cfgExempt);
ok($st==='rate_limited', 'non-exempt still held when exempt list set');
// Exempt-list parsing + TLS context unit checks.
ok(fphunt_cluster_rate_exempt('AC9HP','AC9HP'), 'exempt: AC9HP listed');
ok(fphunt_cluster_rate_exempt('ac9hp','AC9HP, KB9BVN'),
   'exempt: case-insensitive, multi-entry');
ok(!fphunt_cluster_rate_exempt('KB9BVN','AC9HP'), 'exempt: Brian not listed');
ok(!fphunt_cluster_rate_exempt('AC9HP',''), 'exempt: empty list, nobody');
$tlsOpts = fphunt_cluster_tls_context_options('ssl://dxc.example.org', false);
ok($tlsOpts['ssl']['SNI_enabled']===true
   && $tlsOpts['ssl']['peer_name']==='dxc.example.org'
   && $tlsOpts['ssl']['verify_peer']===false
   && $tlsOpts['ssl']['allow_self_signed']===true,
   'tls ctx: SNI + bare peer_name, verify off');
$tlsOptsV = fphunt_cluster_tls_context_options('tls://dxc.example.org', true);
ok($tlsOptsV['ssl']['verify_peer']===true
   && $tlsOptsV['ssl']['verify_peer_name']===true
   && $tlsOptsV['ssl']['allow_self_signed']===false,
   'tls ctx: verify on when configured');
// Test mode messaging via mock.
$cfgTest = $cfg; $cfgTest['test_mode']=true; $cfgTest['port']=17432;
list($proc,$log) = start_mock('ok',17432);
list($st,$msg) = fphunt_spot_em($pdo,$other,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+3600,$cfgTest);
proc_close($proc);
$logText = file_exists($log) ? file_get_contents($log) : '';
ok($st==='test_ok' && strpos($msg,'test mode')!==false
   && strpos($logText,'GOT: DX ')===false,
   'test mode: login only, no spot sent, clear message');
// Silent endpoint in test mode: failed, never test_ok.
$cfgHang = $cfgTest; $cfgHang['port']=17433;
list($proc,$log) = start_mock('hang',17433);
list($st,$msg) = fphunt_spot_em($pdo,$other,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+7200,$cfgHang);
proc_terminate($proc); proc_close($proc);
ok($st==='failed', 'silent endpoint test mode = failed, not test_ok');
// TLS-garbage endpoint: failed with TLS hint in the log detail.
$cfgGarbage = $cfg; $cfgGarbage['port']=17434;
list($proc,$log) = start_mock('garbage',17434);
list($st,$msg) = fphunt_spot_em($pdo,$other,array('callsign'=>'N8IE',
    'freq_khz'=>7032,'mode'=>'CW','fpn'=>6,'state'=>'OH','heard'=>1),
    $now+7300,$cfgGarbage);
proc_close($proc);
ok($st==='failed', 'TLS-garbage endpoint = failed');
ok(strpos((string)$pdo->query("SELECT detail FROM hunt_spots ORDER BY id DESC LIMIT 1")
    ->fetchColumn(), 'ssl://') !== false, 'garbage detail hints at ssl://');
// Node rejects the spot: rejected, reply quoted.
$cfgReject = $cfg; $cfgReject['port']=17435;
list($proc,$log) = start_mock('reject',17435);
list($st,$msg) = fphunt_spot_em($pdo,$other,array('callsign'=>'N8IE',
    'freq_khz'=>7032,'mode'=>'CW','fpn'=>6,'state'=>'OH','heard'=>1),
    $now+7400,$cfgReject);
proc_close($proc);
ok($st==='rejected', 'node error reply = rejected');
// Not-registered login: rejected.
$cfgNr = $cfg; $cfgNr['port']=17436;
list($proc,$log) = start_mock('notregistered',17436);
list($st,$msg) = fphunt_spot_em($pdo,$other,array('callsign'=>'N8IE',
    'freq_khz'=>7032,'mode'=>'CW','fpn'=>6,'state'=>'OH','heard'=>1),
    $now+7500,$cfgNr);
proc_close($proc);
ok($st==='rejected', 'not-registered login = rejected');
// Verified session, no echo: sent, detail says so.
$cfgNoecho = $cfg; $cfgNoecho['port']=17437;
list($proc,$log) = start_mock('noecho',17437);
list($st,$msg) = fphunt_spot_em($pdo,$other,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+7600,$cfgNoecho);
proc_close($proc);
ok($st==='sent', 'verified session, no echo = sent');
ok(strpos((string)$pdo->query("SELECT detail FROM hunt_spots ORDER BY id DESC LIMIT 1")
    ->fetchColumn(), 'no echo received') !== false, 'no-echo detail is honest');
// Session-evidence unit checks.
ok(fphunt_cluster_session_evidence("Welcome\r\nlogin: "), 'evidence: login prompt');
ok(!fphunt_cluster_session_evidence("HTTP/1.1 403 Forbidden\r\nServer: nginx\r\n\r\n"),
   'no evidence: HTTP 403');
ok(!fphunt_cluster_session_evidence(''), 'no evidence: silence');
// Spotted badge state on hunt list.
list($hunt3,) = fphunt_hunt_list($pdo,$user,fphunt_worked_sets($pdo,$user,2026),$now+300);
$ky3=null; foreach($hunt3 as $r) if($r['call']==='W4PIG') $ky3=$r;
ok($ky3 && $ky3['spotted_at'] !== null, 'spotted-by-you badge state');


// --- Relay settings inheritance from spot admin (shared DB) ---
$cfgDb0 = fphunt_cluster_cfg(null, $pdo);
ok($cfgDb0['source'] === 'config' && $cfgDb0['spotter_mode'] === 'fixed',
   'no DB settings: config defaults, fixed mode');
$pdo->exec("CREATE TABLE IF NOT EXISTS spot_cluster_settings (
    key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '',
    updated_at INTEGER NOT NULL DEFAULT 0,
    updated_by TEXT NOT NULL DEFAULT '')");
$stmtSet = $pdo->prepare("INSERT INTO spot_cluster_settings (key,value)
    VALUES (:k,:v) ON CONFLICT(key) DO UPDATE SET value=:v");
foreach (array('enabled'=>'1','test_mode'=>'0','host'=>'127.0.0.1',
    'port'=>'17439','spotter_mode'=>'member','fixed_call'=>'W8PIG',
    'password'=>'','min_interval'=>'10','rate_exempt'=>'AC9HP',
    'tls_verify'=>'0') as $k=>$v)
    $stmtSet->execute(array(':k'=>$k, ':v'=>$v));
$cfgDb = fphunt_cluster_cfg(null, $pdo);
ok($cfgDb['source'] === 'spot admin (DB)' && $cfgDb['enabled']
   && $cfgDb['port'] === 17439 && $cfgDb['spotter_mode'] === 'member',
   'DB settings override hunt config constants');
ok(fphunt_cluster_login_call($cfgDb, 'AC9HP') === 'AC9HP',
   'member mode login is the hunter');
ok(fphunt_cluster_login_call(
       fphunt_cluster_cfg(array('spotter_mode'=>'fixed'), $pdo), 'AC9HP')
   === 'W8PIG', 'fixed mode login is club call; override beats DB');
// Spot 'em with NO override uses inherited member settings.
list($proc,$log) = start_mock('ok',17439);
list($st,$msg) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+8000);
proc_close($proc);
$logText = file_exists($log) ? file_get_contents($log) : '';
ok($st==='sent' && strpos($logText,'GOT: AC9HP')!==false,
   'inherited member mode: hunter login sent spot');
ok(strpos((string)$pdo->query("SELECT detail FROM hunt_spots ORDER BY id DESC LIMIT 1")
    ->fetchColumn(), 'as AC9HP') !== false,
   'hunt log detail records actual login call');
$pdo->exec("DELETE FROM spot_cluster_settings");
ok(fphunt_cluster_cfg(null, $pdo)['source'] === 'config',
   'settings reset: back to config defaults');
// --- DX Summit transport via cfg override: mock HTTP only ---
$dxCalls = array();
$cfgDx = array_merge($cfg, array('transport'=>'dxsummit',
    'spotter_mode'=>'member','host'=>'','rate_exempt'=>'AC9HP',
    'http'=>function ($m,$u,$b,$h,$t) use (&$dxCalls) {
        $dxCalls[] = array($m,$b);
        return array(200, '{"status":"ok"}', '');
    }));
list($st,$msg) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+9000,$cfgDx);
$dxBody = json_decode($dxCalls[0][1], true);
ok($st==='sent' && strpos($msg,'via DX Summit as AC9HP')!==false,
   'dxsummit spot em sent as hunter');
ok($dxCalls[0][0]==='POST' && $dxBody['de_call']==='AC9HP'
   && $dxBody['dx_call']==='K3TEA' && $dxBody['frequency']==='10116.0'
   && strpos($dxBody['info'],'FP -5173')===0,
   'dxsummit payload shape');
$cfgDxRej = $cfgDx;
$cfgDxRej['http'] = function ($m,$u,$b,$h,$t) {
    return array(200, '{"status":"Bad callsign"}', ''); };
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+9100,$cfgDxRej);
ok($st==='rejected', 'dxsummit error status = rejected');
$cfgDx500 = $cfgDx;
$cfgDx500['http'] = function ($m,$u,$b,$h,$t) {
    return array(500, 'oops', ''); };
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+9200,$cfgDx500);
ok($st==='failed', 'dxsummit HTTP 500 = failed');
$cfgDxDown = $cfgDx;
$cfgDxDown['http'] = function ($m,$u,$b,$h,$t) {
    return array(0, '', 'Connection timed out'); };
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+9300,$cfgDxDown);
ok($st==='failed', 'dxsummit timeout = failed');
$dxCalls = array();
$cfgDxRetry = $cfgDx;
$cfgDxRetry['http'] = function ($m,$u,$b,$h,$t) use (&$dxCalls) {
    $dxCalls[] = array($b, implode(' ', $h));
    return count($dxCalls) === 1
        ? array(403, '<html>Forbidden</html>', '')
        : array(200, '{"status":"ok"}', ''); };
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+9350,$cfgDxRetry);
ok($st==='sent' && count($dxCalls)===2
   && strpos($dxCalls[1][0],'de_call=AC9HP')!==false
   && strpos($dxCalls[1][1],'application/x-www-form-urlencoded')!==false
   && strpos($dxCalls[0][1],'Referer: https://www.dxsummit.fi/')!==false,
   'dxsummit 403 JSON then form ok = sent noting form retry');
$cfgDxBothBad = $cfgDx;
$cfgDxBothBad['http'] = function ($m,$u,$b,$h,$t) {
    return strpos(implode(' ', $h), 'form-urlencoded') !== false
        ? array(400, 'bad form', '') : array(403, 'no json here', ''); };
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+9360,$cfgDxBothBad);
$dxDetail = $pdo->query("SELECT detail FROM hunt_spots
    ORDER BY id DESC LIMIT 1")->fetchColumn();
ok($st==='failed' && strpos($dxDetail,'JSON HTTP 403')!==false
   && strpos($dxDetail,'no json here')!==false
   && strpos($dxDetail,'form HTTP 400')!==false
   && strpos($dxDetail,'bad form')!==false,
   'dxsummit both encodings fail = failed quoting both');
$dxCalls = array();
$cfgDxTest = $cfgDx; $cfgDxTest['test_mode'] = true;
$cfgDxTest['http'] = function ($m,$u,$b,$h,$t) use (&$dxCalls) {
    $dxCalls[] = $m; return array(200, '[]', ''); };
list($st,$msg) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+9400,$cfgDxTest);
ok($st==='test_ok' && $dxCalls===array('GET'),
   'dxsummit test mode: GET only, no post');
// Transport inherited from spot admin DB rows.
$stmtSet->execute(array(':k'=>'transport', ':v'=>'dxsummit'));
ok(fphunt_cluster_cfg(null, $pdo)['transport'] === 'dxsummit',
   'transport inherited from spot admin settings');
$pdo->exec("DELETE FROM spot_cluster_settings");
// --- Spothole transport via cfg override: mock HTTP only ---
// Fixed W8PIG spotter + upstream credentials (SSID call):
// handling block included, secrets never in the log detail.
$shCalls = array();
$cfgSh = array_merge($cfg, array('transport'=>'spothole',
    'spotter_mode'=>'fixed','fixed_call'=>'W8PIG','host'=>'',
    'rate_exempt'=>'AC9HP',
    'spothole_api_key'=>'test-api-key',
    'spothole_home_node'=>'spothole.app:7300',
    'spothole_cluster_call'=>'W8PIG-1',
    'spothole_cluster_password'=>'test-cluster-pw',
    'http'=>function ($m,$u,$b,$h,$t) use (&$shCalls) {
        $shCalls[] = array($m,$u,$b,implode(' ', $h));
        return array(201, 'OK', '');
    }));
list($st,$msg) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA',
    'power'=>5,'heard'=>1), $now+9500,$cfgSh);
$shBody = json_decode($shCalls[0][2], true);
$shDetail = (string)$pdo->query("SELECT detail FROM hunt_spots
    ORDER BY id DESC LIMIT 1")->fetchColumn();
ok($st==='sent' && strpos($msg,'via Spothole as W8PIG')!==false,
   'spothole spot em sent as fixed W8PIG');
ok($shCalls[0][0]==='POST'
   && $shCalls[0][1]==='https://spothole.app/api/v3/spot'
   && strpos($shCalls[0][3],'X-API-Key: test-api-key')!==false,
   'spothole POSTs to API with X-API-Key header');
ok($shBody['spot']['dx_call']==='K3TEA'
   && $shBody['spot']['de_call']==='W8PIG'
   && $shBody['spot']['freq']===10116000
   && $shBody['spot']['time']===$now+9500
   && $shBody['spot']['mode']==='CW'
   && $shBody['spot']['activities']===array('QRP')
   && $shBody['spot']['comment']==='FP -5173 QRP CW 5W PA',
   'spothole payload shape (Hz, epoch, QRP, comment)');
ok($shBody['handling']['upstream_providers']===array('Cluster')
   && $shBody['handling']['upstream_credentials']['Cluster']
       === array('home_node'=>'spothole.app:7300',
           'callsign'=>'W8PIG-1','password'=>'test-cluster-pw'),
   'spothole upstream Cluster credentials included (SSID ok)');
ok(strpos($shDetail,'upstream Cluster via spothole.app:7300 as W8PIG-1')!==false
   && strpos($shDetail,'test-cluster-pw')===false
   && strpos($shDetail,'test-api-key')===false,
   'spothole log detail honest, secrets never logged');
// Member mode: de_call is the hunter, credential call W8PIG-1
// does not match -> Spothole only, no handling block.
$shCalls = array();
$cfgShMember = $cfgSh; $cfgShMember['spotter_mode'] = 'member';
list($st,$msg) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>14074,'mode'=>'Digital','fpn'=>5173,'state'=>'PA',
    'heard'=>1), $now+9600,$cfgShMember);
$shBody = json_decode($shCalls[0][2], true);
$shDetail = (string)$pdo->query("SELECT detail FROM hunt_spots
    ORDER BY id DESC LIMIT 1")->fetchColumn();
ok($st==='sent' && strpos($msg,'via Spothole as AC9HP')!==false
   && $shBody['spot']['de_call']==='AC9HP'
   && $shBody['spot']['mode']==='DATA'
   && !isset($shBody['handling'])
   && strpos($shDetail,'Spothole only, no upstream Cluster')!==false
   && strpos($shDetail,'does not match spotter AC9HP')!==false,
   'spothole member mode: hunter de_call, DATA mode, no upstream');
// No upstream password: Spothole only even in fixed mode.
$shCalls = array();
$cfgShNoPw = $cfgSh; $cfgShNoPw['spothole_cluster_password'] = '';
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+9700,$cfgShNoPw);
$shBody = json_decode($shCalls[0][2], true);
$shDetail = (string)$pdo->query("SELECT detail FROM hunt_spots
    ORDER BY id DESC LIMIT 1")->fetchColumn();
ok($st==='sent' && !isset($shBody['handling'])
   && strpos($shDetail,'upstream cluster password not set')!==false,
   'spothole no upstream password: Spothole only, honest detail');
// Missing API key: failed, no HTTP call at all.
$shCalls = array();
$cfgShNoKey = $cfgSh; $cfgShNoKey['spothole_api_key'] = '';
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+9800,$cfgShNoKey);
$shDetail = (string)$pdo->query("SELECT detail FROM hunt_spots
    ORDER BY id DESC LIMIT 1")->fetchColumn();
ok($st==='failed' && $shCalls===array()
   && strpos($shDetail,'Spothole API key not configured')!==false,
   'spothole missing API key = failed, no POST');
// 401/422 = rejected quoting body; 500/timeout = failed.
foreach (array(array(401,'Invalid API key','rejected'),
    array(422,'freq is invalid','rejected'),
    array(500,'oops','failed')) as $i=>$case) {
    $cfgShCase = $cfgSh;
    $cfgShCase['http'] = function ($m,$u,$b,$h,$t) use ($case) {
        return array($case[0], $case[1], ''); };
    list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
        'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
        $now+9900+$i*100,$cfgShCase);
    $shDetail = (string)$pdo->query("SELECT detail FROM hunt_spots
        ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok($st===$case[2] && strpos($shDetail,'HTTP '.$case[0])!==false
       && strpos($shDetail,$case[1])!==false,
       'spothole HTTP '.$case[0].' = '.$case[2].' quoting body');
}
$cfgShDown = $cfgSh;
$cfgShDown['http'] = function ($m,$u,$b,$h,$t) {
    return array(0, '', 'Connection timed out'); };
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+10200,$cfgShDown);
ok($st==='failed', 'spothole timeout = failed');
// Test mode: GET /options only, no POST, key/creds presence.
$shCalls = array();
$cfgShTest = $cfgSh; $cfgShTest['test_mode'] = true;
$cfgShTest['http'] = function ($m,$u,$b,$h,$t) use (&$shCalls) {
    $shCalls[] = array($m,$u); return array(200, '{}', ''); };
list($st,$msg) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+10300,$cfgShTest);
$shDetail = (string)$pdo->query("SELECT detail FROM hunt_spots
    ORDER BY id DESC LIMIT 1")->fetchColumn();
ok($st==='test_ok'
   && $shCalls===array(array('GET','https://spothole.app/api/v3/options'))
   && strpos($shDetail,'API key set')!==false
   && strpos($shDetail,'upstream Cluster via spothole.app:7300')!==false
   && strpos($shDetail,'test-api-key')===false
   && strpos($shDetail,'test-cluster-pw')===false,
   'spothole test mode: GET options only, presence, no secrets');
// Test mode without a key: reachable but failed, still no POST.
$shCalls = array();
$cfgShTestNoKey = $cfgShTest; $cfgShTestNoKey['spothole_api_key'] = '';
$cfgShTestNoKey['http'] = function ($m,$u,$b,$h,$t) use (&$shCalls) {
    $shCalls[] = $m; return array(200, '{}', ''); };
list($st,) = fphunt_spot_em($pdo,$user,array('callsign'=>'K3TEA',
    'freq_khz'=>10116,'mode'=>'CW','fpn'=>5173,'state'=>'PA','heard'=>1),
    $now+10400,$cfgShTestNoKey);
$shDetail = (string)$pdo->query("SELECT detail FROM hunt_spots
    ORDER BY id DESC LIMIT 1")->fetchColumn();
ok($st==='failed' && $shCalls===array('GET')
   && strpos($shDetail,'Spothole API key not configured')!==false,
   'spothole test mode missing key = failed, GET only');
// Mode mapping + comment units.
ok(fphunt_spothole_mode('LSB')==='SSB'
   && fphunt_spothole_mode('FT8')==='FT8'
   && fphunt_spothole_mode('RTTY')==='RTTY'
   && fphunt_spothole_mode('SSTV')===''
   && fphunt_spothole_base_call('W8PIG-1')==='W8PIG',
   'spothole mode enum + base call mapping');

// --- Spothole 422 regression (2026-12-13): body must arrive ---
ok(fphunt_https_transport(true)==='curl'
   && fphunt_https_transport(false)==='stream',
   'https transport selection curl/stream');
$prepBody = '{"spot":{"dx_call":"K3TEA"}}';
$prep = fphunt_http_prepare_headers($prepBody, array(
    'Content-Type: application/json',
    "X-API-Key: padded-key\r\nInjected: nope",
    'Content-Length: 999'), true);
ok(in_array('Content-Length: '.strlen($prepBody), $prep, true)
   && !in_array('Content-Length: 999', $prep, true)
   && in_array('Expect:', $prep, true)
   && strpos(implode("\n", $prep), "\r")===false,
   'http headers: exact Content-Length, stale dropped, CR/LF stripped');
ok(strpos(implode(' ', fphunt_http_prepare_headers(
       null, array('Accept: application/json'))),
       'Content-Length')===false,
   'http headers: GET body null has no Content-Length');
$sh422Calls = array();
$cfg422 = $cfgSh;
$cfg422['spothole_api_key'] = "  key-422\r\n";
$cfg422['spothole_cluster_password'] = " pw-422 \n";
$cfg422['http'] = function ($m,$u,$b,$h,$t) use (&$sh422Calls) {
    $sh422Calls[] = array($m,$u,$b,$h);
    return array(422, "Error - 'time', 'dx_call', 'freq' and "
        . "'de_call' must be provided as a minimum.", '');
};
list($st422,$detail422) = fphunt_spothole_submit($cfg422,
    array('callsign'=>'K3TEA','freq_khz'=>10116,'mode'=>'CW',
        'fpn'=>5173,'state'=>'PA','power'=>5),
    'W8PIG', $now+10500);
$body422 = json_decode($sh422Calls[0][2], true);
ok($st422==='rejected' && is_array($body422)
   && $body422['spot']['dx_call']==='K3TEA'
   && $body422['spot']['de_call']==='W8PIG'
   && $body422['spot']['freq']===10116000
   && $body422['spot']['time']===$now+10500
   && $body422['handling']['upstream_credentials']['Cluster']
       ['password']==='pw-422',
   'spothole 422 mock: body JSON has required spot fields');
ok(in_array('X-API-Key: key-422', $sh422Calls[0][3], true)
   && strpos($detail422, 'payload '.strlen($sh422Calls[0][2])
       .' bytes; keys spot,handling; spot keys dx_call,de_call,'
       .'freq,time,comment,activities,mode')!==false
   && strpos($detail422,'key-422')===false
   && strpos($detail422,'pw-422')===false,
   'spothole 422 mock: trimmed key header, diag logged, no secrets');
$shJsonCalls = 0;
// 201 Warning = upstream failed, not sent; payload logged redacted
$cfgWarn = $cfgSh;
$cfgWarn['http'] = function ($m,$u,$b,$h,$t) {
    return array(201, '"Warning - cluster login failed. The spot was saved to Spothole only."', ''); };
list($stWarn,$detailWarn) = fphunt_spothole_submit($cfgWarn,
    array('callsign'=>'K3TEA','freq_khz'=>10116,'mode'=>'CW',
        'fpn'=>5173,'state'=>'PA'), 'W8PIG', $now+10500);
ok($stWarn==='failed' && strpos($detailWarn,'Warning')!==false
   && strpos($detailWarn,'sent payload')!==false
   && strpos($detailWarn,'"password":"[redacted]"')!==false
   && strpos($detailWarn,'test-cluster-pw')===false
   && strpos($detailWarn,'test-api-key')===false,
   'spothole 201 Warning = failed, payload logged redacted');
$cfgOk = $cfgSh;
$cfgOk['http'] = function ($m,$u,$b,$h,$t) {
    return array(201, '"OK"', ''); };
list($stOk,$detailOk) = fphunt_spothole_submit($cfgOk,
    array('callsign'=>'K3TEA','freq_khz'=>10116,'mode'=>'CW',
        'fpn'=>5173,'state'=>'PA'), 'W8PIG', $now+10550);
ok($stOk==='sent' && strpos($detailOk,'[response: "OK"]')!==false
   && strpos($detailOk,'sent payload')!==false,
   'spothole 201 "OK" = sent with response+payload logged');
$cfgJson = $cfgSh;
$cfgJson['spothole_cluster_password'] = "\xB1\x31";
$cfgJson['http'] = function ($m,$u,$b,$h,$t) use (&$shJsonCalls) {
    $shJsonCalls++; return array(201,'OK',''); };
list($stJson,$detailJson) = fphunt_spothole_submit($cfgJson,
    array('callsign'=>'K3TEA','freq_khz'=>10116,'mode'=>'CW',
        'fpn'=>5173,'state'=>'PA'), 'W8PIG', $now+10600);
ok($stJson==='failed' && $shJsonCalls===0
   && strpos($detailJson,'JSON-encoded')!==false,
   'spothole json_encode failure = failed, no POST');
$dxJsonCalls = 0;
$cfgDxJson = $cfgDx;
$cfgDxJson['http'] = function ($m,$u,$b,$h,$t) use (&$dxJsonCalls) {
    $dxJsonCalls++; return array(200,'{"status":"ok"}',''); };
list($stDxJson,$detailDxJson) = fphunt_dxsummit_submit($cfgDxJson,
    array('callsign'=>'K3TEA','freq_khz'=>10116,'mode'=>'CW',
        'fpn'=>5173,'state'=>"\xB1\x31"), 'W8PIG');
ok($stDxJson==='failed' && $dxJsonCalls===0
   && strpos($detailDxJson,'could not be encoded')!==false,
   'dxsummit json_encode failure = failed, no POST');
// Spothole settings inherited from spot admin DB rows.
foreach (array('transport'=>'spothole',
    'spothole_api_key'=>'db-key',
    'spothole_home_node'=>'node.example:7300',
    'spothole_cluster_call'=>'W8PIG-2',
    'spothole_cluster_password'=>'db-pw') as $k=>$v)
    $stmtSet->execute(array(':k'=>$k, ':v'=>$v));
$cfgShDb = fphunt_cluster_cfg(null, $pdo);
ok($cfgShDb['transport']==='spothole'
   && $cfgShDb['spothole_api_key']==='db-key'
   && $cfgShDb['spothole_home_node']==='node.example:7300'
   && $cfgShDb['spothole_cluster_call']==='W8PIG-2'
   && $cfgShDb['spothole_cluster_password']==='db-pw',
   'spothole settings inherited from spot admin settings');
$pdo->exec("DELETE FROM spot_cluster_settings");


// ============ PSK Reporter rows + mode filters ============
ok(fphunt_mode_class('CW') === 'CW' && fphunt_mode_class('LSB') === 'SSB'
   && fphunt_mode_class('FT8') === 'DIGI' && fphunt_mode_class('FT4') === 'DIGI'
   && fphunt_mode_class('PSK31') === 'DIGI' && fphunt_mode_class('RTTY') === 'DIGI'
   && fphunt_mode_class('') === '', 'mode classification for chips');
// FT8 piggie heard via PSK Reporter in a needed state (WV),
// plus a cluster DIGI spot 2.5 kHz away that must merge.
$pdo->prepare("INSERT INTO external_spots (dedupe_key,callsign,fpn,name,
    state,source,freq_khz,band,mode,spotter,snr,comment,spotted_at,last_seen,rx_count)
    VALUES ('p1','W8FT8',3001,'Fran','WV','psk',14075.4,'20M','FT8',
            'K1ABC',-7,'',:t,:t,14)")
    ->execute(array(':t'=>$now-180));
$pdo->prepare("INSERT INTO external_spots (dedupe_key,callsign,fpn,name,
    state,source,freq_khz,band,mode,spotter,snr,comment,spotted_at,last_seen)
    VALUES ('p2','W8FT8',3001,'Fran','WV','cluster',14072.9,'20M','FT8/FT4',
            'N0XYZ',NULL,'digi',:t,:t)")
    ->execute(array(':t'=>$now-240));
list($huntPsk,) = fphunt_hunt_list($pdo,$user,fphunt_worked_sets($pdo,$user,2026),$now);
$ft8 = null; $ft8Count = 0;
foreach ($huntPsk as $r) if ($r['call']==='W8FT8') { $ft8=$r; $ft8Count++; }
ok($ft8Count === 1, 'PSK + cluster digi rows merge across watering hole');
ok($ft8 && in_array('PSK',$ft8['sources'],true)
   && in_array('Cluster',$ft8['sources'],true), 'PSK badge source present');
ok($ft8 && $ft8['mode'] === 'FT8', 'specific FT8 mode wins over FT8/FT4');
ok($ft8 && $ft8['psk_rx'] === 14 && $ft8['psk_snr'] === -7
   && $ft8['psk_heard_by'] === 'K1ABC', 'heard-by count + best SNR carried');
$ft8Badges = array_map(function($b){return $b[0];}, $ft8['badges']);
ok(in_array('needed-state',$ft8Badges,true), 'FT8 piggie needed-state badge');
ok(fphunt_map_mode('FT8') === 'Digital', 'FT8 log prefill maps to Digital');

// ============ Hunt chat rooms + settings ============
// Own rooms, NOT the Sty: seed Sty tables with a message and
// prove hunt chat ignores them entirely.
$pdo->exec("DELETE FROM messages");
$pdo->exec("INSERT INTO messages (fpn,callsign,body,created_at)
    VALUES (57,'KB9BVN','sty only message', $now)");
$pdo->exec("INSERT OR REPLACE INTO presence VALUES ('KB9BVN',57,'sty-sess',$now,$now,$now,0,0)");
$rooms = fphunt_chat_rooms($pdo, $now);
ok(count($rooms) === 1 && $rooms[0]['name'] === 'Hunt HQ'
   && $rooms[0]['is_default'], 'default room Hunt HQ seeded');
ok(fphunt_chat_messages($pdo, 1, 0, 200, $now) === array(),
   'Sty messages do not leak into hunt rooms');
ok(fphunt_chat_presence($pdo, 1, $now) === array(),
   'Sty presence does not leak into hunt rooms');
$panel = fphunt_chat_panel($pdo, $now);
ok($panel['available'] && $panel['enabled']
   && $panel['room_name'] === 'Hunt HQ', 'chat panel Hunt HQ');
// Settings defaults.
$set = fphunt_chat_settings($pdo);
ok($set['archive_days'] === 7 && $set['retention_days'] === 7
   && $set['max_rooms'] === 3 && $set['cooldown_min'] === 0
   && $set['max_msg_bytes'] === 500 && $set['chat_enabled'] === 1
   && $set['room_name'] === 'Hunt HQ', 'settings defaults (7/7/3/0/500/on)');
// Send to Hunt HQ: member + Javelina shapes, isolation.
list($st,$msg) = fphunt_chat_send($pdo, $user, 1, '  hello HQ  ', $now);
ok($st === 'sent' && $msg['body'] === 'hello HQ' && $msg['room_id'] === 1
   && $msg['fpn'] === -4286 && !$msg['is_javelina'], 'send to Hunt HQ, fpn negative');
ok((int)$pdo->query("SELECT fpn FROM hunt_messages WHERE id=" . (int)$msg['id'])->fetchColumn() === -4286,
   'hunt message stored negative');
list($st,$msgJ) = fphunt_chat_send($pdo, $jav, 1, 'jav here', $now);
ok($st === 'sent' && $msgJ['fpn'] === 0 && $msgJ['is_javelina'],
   'javelina send, badge shape');
$hist = fphunt_chat_messages($pdo, 1, 0, 200, $now);
ok(count($hist) === 2, 'HQ history fetch');
$inc = fphunt_chat_messages($pdo, 1, $hist[0]['id'], 200, $now);
ok(count($inc) === 1 && $inc[0]['call'] === 'W9JAV',
   'incremental since-id fetch');
list($st,) = fphunt_chat_send($pdo, null, 1, 'hi', $now);
ok($st === 'logged_out', 'logged-out cannot send');
list($st,) = fphunt_chat_send($pdo, $user, 1, '   ', $now);
ok($st === 'empty', 'empty message refused');
list($st,$msgL) = fphunt_chat_send($pdo, $user, 1, str_repeat('x',600), $now);
ok($st === 'sent' && strlen($msgL['body']) === 500, '500-byte cap default');
list($st,) = fphunt_chat_send($pdo, $user, 999, 'hi', $now);
ok($st === 'not_found', 'send to missing room refused');
// Create rooms: name/topic sanitised, duplicate case-insensitive.
$brian = array('call'=>'KB9BVN','fpn'=>-57,'is_javelina'=>false,'name'=>'Brian','state'=>'IN');
list($st,$room40) = fphunt_chat_create_room($pdo, $brian,
    '  40m   CW ', 'sprint <b>tonight</b>', $now);
ok($st === 'created' && $room40['name'] === '40m CW'
   && $room40['topic'] === 'sprint btonight/b'
   && $room40['creator'] === 'KB9BVN', 'create room, sanitised');
list($st,) = fphunt_chat_create_room($pdo, $user, '40M cw', '', $now);
ok($st === 'duplicate', 'duplicate room name refused (case-insensitive)');
list($st,) = fphunt_chat_create_room($pdo, null, 'Nope Room', '', $now);
ok($st === 'logged_out', 'logged-out cannot create rooms');
list($st,) = fphunt_chat_create_room($pdo, $user, 'x', '', $now);
ok($st === 'bad_name', 'too-short room name refused');
// Room isolation: message + presence stay in their room.
list($st,$msg40) = fphunt_chat_send($pdo, $brian, $room40['id'],
    'anyone on 7060?', $now);
ok($st === 'sent', 'send to created room');
ok(count(fphunt_chat_messages($pdo, 1, 0, 200, $now)) === 3
   && count(fphunt_chat_messages($pdo, $room40['id'], 0, 200, $now)) === 1,
   'messages isolated per room');
fphunt_chat_heartbeat($pdo, $brian, $room40['id'], true, $now, 'b-sess');
fphunt_chat_heartbeat($pdo, $user, 1, true, $now, 'w-sess');
$namesHQ = array_map(function($r){return $r['callsign'];},
    fphunt_chat_presence($pdo, 1, $now));
$names40 = array_map(function($r){return $r['callsign'];},
    fphunt_chat_presence($pdo, $room40['id'], $now));
ok($namesHQ === array('AC9HP','W9JAV') && $names40 === array('KB9BVN'),
   'presence isolated per room');
// Switching rooms moves the seat.
fphunt_chat_heartbeat($pdo, $brian, 1, true, $now+5, 'b-sess');
ok(fphunt_chat_presence($pdo, $room40['id'], $now+5) === array()
   && count(fphunt_chat_presence($pdo, 1, $now+5)) === 3,
   'switching rooms moves presence seat');
// Room list: presence counts + last_msg_id for unread.
$rooms = fphunt_chat_rooms($pdo, $now+5);
$byId = array(); foreach ($rooms as $r) $byId[$r['id']] = $r;
ok($byId[1]['presence_count'] === 3
   && $byId[$room40['id']]['last_msg_id'] === $msg40['id'],
   'room list presence count + last_msg_id (unread source)');
// Rate limit: max active rooms per creator (default 3).
fphunt_chat_create_room($pdo, $brian, 'FT8 watering hole', '', $now);
fphunt_chat_create_room($pdo, $brian, 'Sprint tonight', '', $now);
list($st,) = fphunt_chat_create_room($pdo, $brian, 'One too many', '', $now);
ok($st === 'rate_limit', 'max 3 active rooms per creator');
// Close permissions: stranger no, creator yes, default never,
// admin (config pair) yes for someone else's room.
$dan = array('call'=>'N8IE','fpn'=>6,'is_javelina'=>false,'name'=>'Dan','state'=>'OH');
list($st,) = fphunt_chat_close_room($pdo, $dan, $room40['id'], $now);
ok($st === 'closed', 'admin can close another member room');
list($st,) = fphunt_chat_close_room($pdo, $user, 1, $now);
ok($st === 'default', 'default room undeletable');
$sprint = null;
foreach (fphunt_chat_rooms($pdo, $now) as $r) {
    if ($r['name'] === 'Sprint tonight') $sprint = $r;
}
$eric = array('call'=>'KF8FCC','fpn'=>-5200,'is_javelina'=>false,'name'=>'Eric','state'=>'MI');
$pdo->exec("INSERT OR IGNORE INTO members (fpn,callsign,firstname,state,is_sk,is_admin)
    VALUES (5200,'KF8FCC','Eric','MI',0,1)");
ok(fphunt_chat_is_admin($pdo, $eric),
   'roster is_admin grants admin (negative user, positive roster)');
ok(fphunt_chat_is_admin($pdo, $dan),
   'config admin pair matches positive user vs negative config');
$pres = fphunt_chat_presence($pdo, 1, $now);
$presFpn = array(); foreach ($pres as $pr) $presFpn[$pr['callsign']] = $pr['fpn'];
ok(isset($presFpn['AC9HP']) && $presFpn['AC9HP'] === -4286,
   'chat presence fpn negative');
ok(!fphunt_chat_is_admin($pdo, $jav), 'javelina never admin');
$stranger = array('call'=>'W1XYZ','fpn'=>-9999,'is_javelina'=>false,'name'=>'','state'=>'');
list($st,) = fphunt_chat_close_room($pdo, $stranger, $sprint['id'], $now);
ok($st === 'forbidden', 'stranger cannot close a room');
list($st,) = fphunt_chat_close_room($pdo, $brian, $sprint['id'], $now);
ok($st === 'closed', 'creator can close own room');
// Closed room name can be reused; closed room leaves list.
list($st,$room40b) = fphunt_chat_create_room($pdo, $brian, '40m CW', '', $now);
ok($st === 'created', 'closed room name reusable');
// Settings: non-admin blocked, admin saves, bounds clamped,
// persistence + immediate effect (rename, max bytes, cooldown).
list($st,) = fphunt_chat_save_settings($pdo, $stranger,
    array('archive_days'=>3), $now);
ok($st === 'forbidden', 'non-admin cannot save settings');
list($st,) = fphunt_chat_save_settings($pdo, null,
    array('archive_days'=>3), $now);
ok($st === 'logged_out', 'logged-out cannot save settings');
list($st,$msgS) = fphunt_chat_save_settings($pdo, $user, array(
    'archive_days'=>999, 'retention_days'=>0, 'max_rooms'=>2,
    'cooldown_min'=>10, 'max_msg_bytes'=>120,
    'room_name'=>'The Hunt HQ'), $now);
$set = fphunt_chat_settings($pdo);
ok($st === 'saved' && $set['archive_days'] === 90
   && $set['retention_days'] === 1 && $set['max_rooms'] === 2
   && $set['cooldown_min'] === 10 && $set['max_msg_bytes'] === 120
   && $set['room_name'] === 'The Hunt HQ',
   'settings saved, bounds clamped');
ok(fphunt_chat_room($pdo, 1, $now)['name'] === 'The Hunt HQ',
   'default room renamed live');
list($st,$msgCap) = fphunt_chat_send($pdo, $user, 1,
    str_repeat('y', 300), $now);
ok($st === 'sent' && strlen($msgCap['body']) === 120,
   'max message bytes setting applies immediately');
// Cooldown: Brian created 40m CW at $now; next create refused.
list($st,) = fphunt_chat_create_room($pdo, $brian, 'Cooldown test', '', $now+60);
ok($st === 'rate_limit', 'creation cooldown setting applies');
// Restore sane settings for housekeeping tests.
fphunt_chat_save_settings($pdo, $user, array(
    'archive_days'=>7, 'retention_days'=>7, 'max_rooms'=>3,
    'cooldown_min'=>0, 'max_msg_bytes'=>500,
    'room_name'=>'Hunt HQ'), $now);
// Housekeeping: 7-day idle archive + message prune, backdated.
list($st,$oldRoom) = fphunt_chat_create_room($pdo, $user,
    'Old timers', '', $now - 8*86400);
$pdo->exec("UPDATE hunt_rooms SET last_activity=" . ($now - 8*86400)
    . " WHERE id=" . (int)$oldRoom['id']);
$pdo->prepare("INSERT INTO hunt_messages
    (room_id,fpn,callsign,is_javelina,body,created_at)
    VALUES (1,57,'KB9BVN',0,'ancient',:t)")
    ->execute(array(':t'=>$now - 8*86400));
$pdo->prepare("INSERT INTO hunt_messages
    (room_id,fpn,callsign,is_javelina,body,created_at)
    VALUES (1,57,'KB9BVN',0,'recent enough',:t)")
    ->execute(array(':t'=>$now - 6*86400));
fphunt_chat_housekeeping($pdo, $now, true);
$names = array_map(function($r){return $r['name'];},
    fphunt_chat_rooms($pdo, $now));
ok(!in_array('Old timers', $names, true),
   'room idle 8 days auto-archived (7-day setting)');
$bodies = array_map(function($m){return $m['body'];},
    fphunt_chat_messages($pdo, 1, 0, 200, $now));
ok(!in_array('ancient', $bodies, true)
   && in_array('recent enough', $bodies, true),
   'messages past 7-day retention pruned, newer kept');
$left = (int)$pdo->query("SELECT COUNT(*) FROM hunt_messages
    WHERE body='ancient'")->fetchColumn();
ok($left === 0, 'pruned message row actually deleted');
// Housekeeping throttled: second non-forced run is a no-op.
ok(fphunt_chat_housekeeping($pdo, $now+60) === false,
   'housekeeping throttled hourly');
// Kill switch: dock disabled, send/create refused, panel off.
fphunt_chat_save_settings($pdo, $user, array('chat_enabled'=>0), $now);
list($st,) = fphunt_chat_send($pdo, $user, 1, 'anyone?', $now);
ok($st === 'disabled', 'kill switch blocks sending');
list($st,) = fphunt_chat_create_room($pdo, $user, 'Nope', '', $now);
ok($st === 'disabled', 'kill switch blocks room creation');
$panel = fphunt_chat_panel($pdo, $now);
ok(!$panel['enabled'] && !$panel['available'],
   'kill switch hides dock (panel disabled)');
fphunt_chat_save_settings($pdo, $user, array('chat_enabled'=>1), $now);
ok(fphunt_chat_panel($pdo, $now)['available'], 'chat re-enabled');
// Read-only DB degradation: tables cannot be created.
$roPath = sys_get_temp_dir() . '/fphunt-ro-' . getmypid() . '.sqlite';
@unlink($roPath);
$ro = new PDO('sqlite:' . $roPath);
$ro->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ro->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$ro->exec("CREATE TABLE dummy (id INTEGER)");
$ro = null; chmod($roPath, 0444);
$ro = new PDO('sqlite:' . $roPath);
$ro->exec('PRAGMA query_only = ON'); // root ignores file perms
$ro->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ro->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
ok(fphunt_chat_ensure($ro, $now) === false
   && fphunt_chat_messages($ro, 1, 0, 200, $now) === array()
   && fphunt_chat_rooms($ro, $now) === array(),
   'read-only DB: chat degrades, no crash');
list($st,) = fphunt_chat_send($ro, $user, 1, 'hi', $now);
ok($st === 'unavailable', 'read-only DB: send unavailable');
$ro = null; chmod($roPath, 0644); @unlink($roPath);
// Fresh writable DB: lazy creation + seed on first use.
ok(fphunt_chat_ensure($empty, $now) === true
   && count(fphunt_chat_rooms($empty, $now)) === 1,
   'fresh DB: hunt chat tables lazy-created, HQ seeded');

// --- Brand: /hunt/ Pork Hunt vs /chase/ Flying Pig Chase ---
ok(fphunt_brand_detect('/hunt/','/hunt/index.php','auto') === 'hunt',
   'brand: /hunt/ is hunt');
ok(fphunt_brand_detect('/chase/','/chase/index.php','auto') === 'chase',
   'brand: /chase/ is chase');
// Apache rewrite: URL stays /chase/, files served from hunt/.
ok(fphunt_brand_detect('/chase/api.php','/hunt/api.php','auto') === 'chase',
   'brand: rewrite REQUEST_URI wins over SCRIPT_NAME');
ok(fphunt_brand_detect('/chase/','/hunt/index.php','hunt') === 'hunt'
   && fphunt_brand_detect('/hunt/','/hunt/index.php','chase') === 'chase'
   && fphunt_brand_detect('/other/','/index.php','bogus') === 'hunt',
   'brand: config override wins, bogus falls back to hunt');
ok(fphunt_brand_word('name','chase') === 'Flying Pig Chase'
   && fphunt_brand_word('other_name','hunt') === 'Flying Pig Chase'
   && fphunt_brand_word('hq','chase') === 'Chase HQ'
   && fphunt_brand_word('name','hunt') === 'Pork Hunt'
   && fphunt_brand_word('other_name','chase') === 'Pork Hunt',
   'brand: name/HQ words (Flying Pig Chase, Chase HQ kept)');
ok(fphunt_brand_text('Pork Hunt: happy hunting, hunters! '
       . 'HUNT list, hunted piggies, hunter\'s log', 'chase')
   === 'Flying Pig Chase: happy chasing, chasers! '
       . 'CHASE list, chased piggies, chaser\'s log',
   'brand: text swap case/plural/possessive');
ok(fphunt_brand_text('Pork Hunt hunting', 'hunt')
   === 'Pork Hunt hunting'
   && fphunt_brand_text("Pork Hunt's own rooms", 'chase')
       === "Flying Pig Chase's own rooms"
   && strpos(fphunt_brand_text('Pork Hunt', 'chase'),
       'Pork Chase') === false,
   'brand: hunt unchanged; chase name/possessive, no Pork Chase');
ok(fphunt_brand_room_name('Hunt HQ', true, 'chase') === 'Chase HQ'
   && fphunt_brand_room_name('Hunt HQ', true, 'hunt') === 'Hunt HQ'
   && fphunt_brand_room_name('The Pigpen', true, 'chase') === 'The Pigpen'
   && fphunt_brand_room_name('Hunt HQ', false, 'chase') === 'Hunt HQ',
   'brand: factory HQ swaps, admin/user room names respected');
$idx = file_get_contents(dirname(__DIR__) . '/index.php');
$js = file_get_contents(dirname(__DIR__) . '/assets/hunt.js');
ok(strpos($idx, "fphunt_brand_word('name')") !== false
   && strpos($idx, '<h1>Pork Hunt</h1>') === false
   && strpos($idx, 'window.FPHUNT_BRAND') !== false,
   'brand: index renders brand name + passes dict to JS');
ok(strpos($js, "fetch('api.php'") !== false
   && strpos($idx, 'href="assets/hunt.css"') !== false
   && strpos($idx, 'href="admin.php"') !== false,
   'brand: relative api/asset/admin paths stay in-folder');
ok(file_exists(dirname(__DIR__) . '/chase-htaccess.txt'),
   'brand: chase rewrite htaccess shipped');


// Admin settings panels collapsible (<details> + localStorage);
// rooms-right-now stays a plain visible section.
$adminHtml = file_get_contents(dirname(__DIR__) . '/admin.php');
ok(strpos($adminHtml, '<details class="panel admin-collapse" data-panel="chat-settings" open>') !== false
   && strpos($adminHtml, 'data-panel="relay-settings" open>') !== false
   && substr_count($adminHtml, '</details>') === 2,
   'admin chat+relay panels collapsible, default open');
ok(strpos($adminHtml, "'fphunt_admin_panel_'") !== false
   && strpos($adminHtml, "addEventListener('toggle'") !== false,
   'admin collapse state remembered per panel');
ok(strpos($adminHtml, '<section class="panel">' . "\n  <h2>Rooms right now</h2>") !== false,
   'admin rooms panel not collapsible');


// Discord webhook relay (mock HTTP via cfgOverride hook)
$dcUrl = 'https://discord.com/api/webhooks/123456789/test-token_ABC-123';
ok(fphunt_discord_valid_webhook_url($dcUrl)
   && !fphunt_discord_valid_webhook_url('https://evil.example/x'),
   'discord webhook URL validation (hunt)');
$dcSpot = array('callsign'=>'K3TEA','fpn'=>-5173,'state'=>'PA',
    'freq_khz'=>7030.1,'mode'=>'CW','comment'=>'CQ @everyone');
$dcPayload = fphunt_discord_payload($dcSpot);
ok($dcPayload['username'] === 'W8PIG Spots'
   && $dcPayload['allowed_mentions'] === array('parse'=>array())
   && strpos($dcPayload['content'],
       'K3TEA (FP -5173, PA) on 7030.1 kHz CW') !== false,
   'discord payload: mentions disabled, format (hunt)');
$dcCalls = array();
$dcHttp = function($m,$u,$b,$h,$t) use (&$dcCalls) {
    $dcCalls[] = array($m,$u,$b); return array(204,'',''); };
$dcCfg = fphunt_cluster_cfg(array('discord_enabled'=>true,
    'discord_webhook_url'=>$dcUrl,'discord_events'=>'new_qsy',
    '_discord_http'=>$dcHttp), $pdo);
ok($dcCfg['discord_enabled'] === true
   && $dcCfg['discord_webhook_url'] === $dcUrl,
   'discord settings inherited/normalised (hunt)');
list($dcSt) = fphunt_discord_post($pdo,$user,$dcSpot,$dcCfg,
    $now + 300000);
ok($dcSt === 'discord_sent' && count($dcCalls) === 1
   && strpos($dcCalls[0][2], '"allowed_mentions":{"parse":[]}') !== false,
   'discord post sent via mock webhook (hunt)');
list($dcSt2) = fphunt_discord_post($pdo,$user,$dcSpot,$dcCfg,
    $now + 300030);
ok($dcSt2 === 'deduped' && count($dcCalls) === 1,
   'discord dedupe identical within 60s (hunt)');
$dcOff = $dcCfg; $dcOff['discord_enabled'] = false;
list($dcSt3) = fphunt_discord_post($pdo,$user,$dcSpot,$dcOff,
    $now + 300100);
ok($dcSt3 === 'disabled' && count($dcCalls) === 1,
   'discord disabled = no post (hunt)');
$dcFail = $dcCfg;
$dcFail['_discord_http'] = function($m,$u,$b,$h,$t) use ($dcUrl) {
    return array(404, 'unknown ' . $dcUrl, ''); };
$dcSpot2 = $dcSpot; $dcSpot2['freq_khz'] = 14060;
list($dcSt4) = fphunt_discord_post($pdo,$user,$dcSpot2,$dcFail,
    $now + 300200);
$dcLog = '';
if (fphunt_table_exists($pdo,'spot_relay_log'))
    $dcLog = (string)$pdo->query("SELECT detail FROM spot_relay_log
        WHERE status='discord_failed' ORDER BY id DESC LIMIT 1")
        ->fetchColumn();
ok($dcSt4 === 'discord_failed'
   && strpos($dcLog, 'test-token') === false,
   'discord failure logged, webhook redacted (hunt)');
// Spot 'em with cluster off still posts to Discord
$dcCalls2 = array();
list($dcSt5, $dcMsg5) = fphunt_spot_em($pdo,$user,
    array('callsign'=>'N8IE','freq_khz'=>3560,'mode'=>'CW',
        'fpn'=>-6,'state'=>'OH','comment'=>'','heard'=>true),
    $now + 300300,
    array('enabled'=>false,'discord_enabled'=>true,
        'discord_webhook_url'=>$dcUrl,
        '_discord_http'=>function($m,$u,$b,$h,$t) use (&$dcCalls2) {
            $dcCalls2[] = $b; return array(204,'',''); }));
ok($dcSt5 === 'disabled' && count($dcCalls2) === 1
   && strpos($dcMsg5, 'Posted to Discord') !== false,
   'spot-em cluster off still posts Discord (hunt)');


echo "\n$pass passed, $fail failed\n";

exit($fail ? 1 : 0);
