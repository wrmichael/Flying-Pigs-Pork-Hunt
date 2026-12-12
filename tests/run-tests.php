<?php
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
$user = array('call'=>'AC9HP','fpn'=>4286,'is_javelina'=>false,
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
ok(isset($w['fpns'][57]), 'worked FP numbers collected');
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

// Logged-out: public list, no badges, no scores.
$wOut = fphunt_worked_sets($pdo, null, 2026);
list($huntOut, ) = fphunt_hunt_list($pdo, null, $wOut, $now);
ok(count($huntOut) === 4, 'logged-out sees public hunt list');
$anyBadge = false; foreach ($huntOut as $r) if ($r['badges']) $anyBadge = true;
ok(!$anyBadge, 'logged-out gets no personal badges');

// Chat panel + degradation.
$pdo->exec("INSERT INTO presence VALUES ('KB9BVN',-57,'s1',$now,$now,$now,0,0)");
$pdo->exec("INSERT INTO presence VALUES ('W0EB',-616,'s2',$now," . ($now-3600) . ",$now,0,0)");
$pdo->exec("INSERT INTO messages (fpn,callsign,body,created_at)
    VALUES (-57,'KB9BVN','CQ OINK', $now)");
$chat = fphunt_chat_panel($pdo, $now);
ok($chat['available'] && count($chat['presence']) === 1, 'presence freshness filter');
ok(count($chat['messages']) === 1, 'recent chat messages');

$empty = new PDO('sqlite::memory:');
$empty->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$empty->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
list($h2, $n2) = fphunt_hunt_list($empty, $user,
    fphunt_worked_sets($empty, $user, 2026), $now);
ok($h2 === array() && count($n2) === 1, 'no spot tables: graceful note');
ok(fphunt_chat_panel($empty, $now)['available'] === false,
   'no chat tables: panel unavailable');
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
$other = array('call'=>'KB9BVN','fpn'=>57,'is_javelina'=>false,'name'=>'Brian','state'=>'IN');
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
$m = fphunt_roster_lookup($pdo, 'W4PIG');
ok(count($m)===1 && $m[0]['fpn']===2041 && $m[0]['state']==='KY',
   'roster lookup prefills FP#/state');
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
   === 'DX 7060.4 W4PIG FP 2041 QRP CW KY', 'spot command format');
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
    'min_interval'=>10,'connect_timeout'=>3,'read_timeout'=>2);
list($proc,$log) = start_mock('ok',17431);
list($st,$msg) = fphunt_spot_em($pdo,$user,array('callsign'=>'W4PIG',
    'freq_khz'=>7060.4,'mode'=>'CW','fpn'=>2041,'state'=>'KY','heard'=>1),
    $now,$cfg);
proc_close($proc);
$logText = file_exists($log) ? file_get_contents($log) : '';
ok($st==='sent', 'mock relay sent');
ok(strpos($logText,'GOT: W8PIG')!==false, 'mock got W8PIG login');
ok(strpos($logText,'GOT: DX 7060.4 W4PIG FP 2041 QRP CW KY')!==false,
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
// Spotted badge state on hunt list.
list($hunt3,) = fphunt_hunt_list($pdo,$user,fphunt_worked_sets($pdo,$user,2026),$now+300);
$ky3=null; foreach($hunt3 as $r) if($r['call']==='W4PIG') $ky3=$r;
ok($ky3 && $ky3['spotted_at'] !== null, 'spotted-by-you badge state');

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

// ============ Sty messenger dock backend ============
// Seed chat history: member, bot (presence-flagged), Javelina.
$pdo->exec("DELETE FROM messages");
$pdo->exec("INSERT INTO messages (fpn,callsign,body,created_at)
    VALUES (57,'KB9BVN','CQ OINK de Brian', $now-600),
           (616,'W0EB','bot-ish hello', $now-540),
           (0,'W9JAV','javelina here', $now-480)");
$pdo->exec("INSERT OR REPLACE INTO presence VALUES ('W0EB',616,'bot-sess',$now,$now,$now,1,0)");
$hist = fphunt_chat_messages($pdo, 0);
ok(count($hist) === 3, 'dock history fetch');
ok($hist[0]['call']==='KB9BVN' && $hist[0]['fpn']===57
   && !$hist[0]['is_bot'] && !$hist[0]['is_javelina'], 'member message shape');
ok($hist[1]['is_bot'], 'bot badge from presence');
ok($hist[2]['is_javelina'], 'javelina badge from fpn 0');
$inc = fphunt_chat_messages($pdo, $hist[1]['id']);
ok(count($inc) === 1 && $inc[0]['call'] === 'W9JAV', 'incremental since-id fetch');
// Send: exact chat-app row shape (positive fpn, plain body).
list($st,$msg) = fphunt_chat_send($pdo, $user, '  hello sty  ', $now);
$row = $pdo->query("SELECT * FROM messages WHERE id=".(int)$msg['id'])->fetch();
ok($st==='sent' && $row['callsign']==='AC9HP' && (int)$row['fpn']===4286
   && $row['body']==='hello sty' && (int)$row['created_at']===$now,
   'dock send stores chat-identical row');
$inc2 = fphunt_chat_messages($pdo, $hist[2]['id']);
ok(count($inc2)===1 && $inc2[0]['body']==='hello sty',
   'sent message visible incrementally (chat page sees it too)');
// Javelina send fpn 0; logged-out + empty + truncation.
list($st,$msgJ) = fphunt_chat_send($pdo, $jav, 'jav says hi', $now);
ok($st==='sent' && $msgJ['fpn']===0 && $msgJ['is_javelina'], 'javelina send');
list($st,) = fphunt_chat_send($pdo, null, 'hi', $now);
ok($st==='logged_out', 'logged-out cannot send');
list($st,) = fphunt_chat_send($pdo, $user, '   ', $now);
ok($st==='empty', 'empty message refused');
list($st,$msgL) = fphunt_chat_send($pdo, $user, str_repeat('x',600), $now);
ok($st==='sent' && strlen($msgL['body'])===500, '500-byte cap like chat app');
// Presence heartbeat: hunt viewer present; live seat elsewhere
// is not stolen; stale seat is taken over.
ok(fphunt_chat_heartbeat($pdo,$user,true,$now,'hunt-sess'), 'heartbeat present');
$pres = $pdo->query("SELECT * FROM presence WHERE callsign='AC9HP'")->fetch();
ok($pres && $pres['session_id']==='hunt-sess' && (int)$pres['fpn']===4286
   && (int)$pres['last_active']===$now, 'presence row written');
$pdo->exec("INSERT OR REPLACE INTO presence VALUES ('KB9BVN',57,'phone-sess',$now,$now,$now,0,0)");
$brian = array('call'=>'KB9BVN','fpn'=>57,'is_javelina'=>false,'name'=>'Brian','state'=>'IN');
fphunt_chat_heartbeat($pdo,$brian,true,$now+10,'desktop-sess');
$presB = $pdo->query("SELECT * FROM presence WHERE callsign='KB9BVN'")->fetch();
ok($presB['session_id']==='phone-sess', 'live seat not stolen');
fphunt_chat_heartbeat($pdo,$brian,true,$now+1000,'desktop-sess');
$presB = $pdo->query("SELECT * FROM presence WHERE callsign='KB9BVN'")->fetch();
ok($presB['session_id']==='desktop-sess', 'stale seat taken over');
$names = array_map(function($r){return $r['callsign'];},
    fphunt_chat_presence($pdo,$now+1000));
ok(in_array('KB9BVN',$names,true), 'presence list fresh only');
// Absent chat tables degrade gracefully.
ok(fphunt_chat_messages($empty,0) === array()
   && !fphunt_chat_available($empty), 'no messages table: dock unavailable');
list($st,) = fphunt_chat_send($empty,$user,'hi',$now);
ok($st==='unavailable', 'send with no chat tables: unavailable');
ok(fphunt_chat_heartbeat($empty,$user,true,$now,'s') === false,
   'heartbeat with no presence table: false, no crash');


echo "\n$pass passed, $fail failed\n";

exit($fail ? 1 : 0);
