<?php
// Pork Hunt JSON endpoint.
// GET: hunt list + chat + progress + recent hunt logs.
// POST (CSRF): action=log|undo|spot|logspot|lookup (login),
//   chat_poll - hunt-room dock: rooms list, incremental fetch,
//               presence heartbeat (logged out: Hunt HQ read-only)
//   chat_send - send a plain-text hunt-room message (login)
//   chat_create_room / chat_close_room - room housekeeping (login)
//   log     - quick-log a QSO into the shared awards qsos log
//   undo    - delete a hunt-logged QSO (owner-checked)
//   spot    - "Spot 'em" cluster relay only, no log entry
//   logspot - both, one tap (log first; spot only if log ok
//             or exact-dupe, so re-tapping can't double-log)
//   lookup  - roster prefill for manual entry
require_once __DIR__ . '/huntlog.php';
header('Content-Type: application/json');
$pdo = fphunt_db();
if (!$pdo) { echo json_encode(array('ok'=>false,'error'=>'no db')); exit; }
$user = fphunt_current_user($pdo);

function fphunt_api_state($pdo, $user) {
    $worked = fphunt_worked_sets($pdo, $user);
    list($hunt, $notes) = fphunt_hunt_list($pdo, $user, $worked);
    return array('ok' => true, 'logged_in' => (bool)$user,
        'csrf' => fphunt_csrf_token(),
        'hunt' => $hunt, 'notes' => $notes,
        'chat' => fphunt_chat_panel($pdo),
        'progress' => $user ? fphunt_progress($worked) : null,
        'has_log' => $worked['has_log'],
        'recent' => $user ? fphunt_recent_hunt_logs($pdo, $user) : array());
}
function fphunt_post($k, $d = '') {
    return isset($_POST[$k]) ? $_POST[$k] : $d;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!fphunt_csrf_ok(fphunt_post('csrf'))) {
        echo json_encode(array('ok'=>false,'status'=>'csrf',
            'error'=>'Form expired - refresh and try again.')); exit;
    }
    $action = fphunt_post('action');
    if ($action === 'chat_poll' || $action === 'chat_send'
        || $action === 'chat_create_room'
        || $action === 'chat_close_room') {
        $now = time();
        $avail = fphunt_chat_ensure($pdo, $now)
            && (bool)fphunt_chat_settings($pdo)['chat_enabled'];
        // Logged-out visitors read the default room only.
        $roomId = $user ? max(1, (int)fphunt_post('room', 1)) : 1;
        if ($action === 'chat_create_room') {
            list($status, $payload) = fphunt_chat_create_room($pdo,
                $user, fphunt_post('name'), fphunt_post('topic'), $now);
            echo json_encode(array(
                'ok'=>($status === 'created'), 'status'=>$status,
                'room'=>($status === 'created' ? $payload : null),
                'error'=>($status === 'created' ? null : $payload),
                'rooms'=>$user ? fphunt_chat_rooms($pdo, $now) : array()));
            exit;
        }
        if ($action === 'chat_close_room') {
            list($status, $msg) = fphunt_chat_close_room($pdo, $user,
                (int)fphunt_post('room'), $now);
            echo json_encode(array(
                'ok'=>($status === 'closed'), 'status'=>$status,
                'error'=>($status === 'closed' ? null : $msg),
                'message'=>($status === 'closed' ? $msg : null),
                'rooms'=>$user ? fphunt_chat_rooms($pdo, $now) : array()));
            exit;
        }
        if ($action === 'chat_send') {
            list($status, $payload) = fphunt_chat_send($pdo, $user,
                $roomId, fphunt_post('body'), $now);
            echo json_encode(array(
                'ok'=>($status === 'sent'), 'status'=>$status,
                'message'=>($status === 'sent' ? $payload : null),
                'error'=>($status === 'sent' ? null : $payload),
                'room_id'=>$roomId,
                'presence'=>fphunt_chat_presence($pdo, $roomId, $now),
                'rooms'=>$user ? fphunt_chat_rooms($pdo, $now) : array()));
            exit;
        }
        // chat_poll
        $room = $avail ? fphunt_chat_room($pdo, $roomId, $now) : null;
        if ($avail && !$room) { $roomId = 1;
            $room = fphunt_chat_room($pdo, 1, $now); }
        if ($user && $avail) fphunt_chat_heartbeat($pdo, $user,
            $roomId, !empty($_POST['active']), $now);
        $after = (int)fphunt_post('after');
        $msgs = $avail ? fphunt_chat_messages($pdo, $roomId, $after,
            200, $now) : array();
        $lastId = $after;
        foreach ($msgs as $m) $lastId = max($lastId, $m['id']);
        echo json_encode(array('ok'=>true,
            'available'=>$avail,
            'enabled'=>(bool)fphunt_chat_settings($pdo)['chat_enabled'],
            'logged_in'=>(bool)$user,
            'room'=>$room, 'room_id'=>$roomId,
            'rooms'=>$user ? fphunt_chat_rooms($pdo, $now) : array(),
            'can_close'=>$room && $user
                && !$room['is_default']
                && ($room['creator'] === $user['call']
                    || fphunt_chat_is_admin($pdo, $user)),
            'messages'=>$msgs, 'last_id'=>$lastId,
            'presence'=>fphunt_chat_presence($pdo, $roomId, $now)));
        exit;
    }
    if (!$user) {
        echo json_encode(array('ok'=>false,'status'=>'logged_out',
            'error'=>'Log in first.')); exit;
    }
    $now = time();
    if ($action === 'lookup') {
        echo json_encode(array('ok'=>true,
            'matches'=>fphunt_roster_lookup($pdo, fphunt_post('callsign'))));
        exit;
    }
    if ($action === 'undo') {
        list($status, $payload) = fphunt_undo_log($pdo, $user,
            (int)fphunt_post('qso_id'));
        $out = fphunt_api_state($pdo, $user);
        $out['status'] = $status; $out['result'] = $payload;
        $out['ok'] = ($status === 'undone');
        echo json_encode($out); exit;
    }
    if ($action === 'log' || $action === 'logspot') {
        $in = array(
            'callsign'=>fphunt_post('callsign'), 'fp'=>fphunt_post('fp'),
            'name'=>fphunt_post('name'), 'spc'=>fphunt_post('spc'),
            'country'=>fphunt_post('country'), 'khz'=>fphunt_post('khz'),
            'band'=>fphunt_post('band'), 'mode'=>fphunt_post('mode'),
            'rst_sent'=>fphunt_post('rst_sent','599'),
            'rst_rcvd'=>fphunt_post('rst_rcvd','599'),
            'qso_date'=>fphunt_post('qso_date', gmdate('Y-m-d',$now)),
            'utc'=>fphunt_post('utc', gmdate('Hi',$now)),
            'comment'=>fphunt_post('comment',fphunt_brand_word('name')),
            'confirmed'=>fphunt_post('confirmed'));
        list($status, $payload) = fphunt_log_qso($pdo, $user, $in, $now,
            !empty($_POST['confirm_same_day']));
        $out = fphunt_api_state($pdo, $user);
        $out['status'] = $status; $out['result'] = $payload;
        $out['ok'] = ($status === 'logged');
        if ($action === 'logspot'
            && ($status === 'logged' || $status === 'dupe_exact')) {
            list($sStatus, $sMsg) = fphunt_spot_em($pdo, $user, array(
                'callsign'=>fphunt_post('callsign'),
                'freq_khz'=>fphunt_post('khz'),
                'mode'=>fphunt_post('mode'),
                'fpn'=>fphunt_fpn(preg_replace('/\D/','',fphunt_post('fp'))),
                'state'=>fphunt_post('spc'), 'country'=>fphunt_post('country'),
                'comment'=>fphunt_post('spot_comment'),
                'heard'=>!empty($_POST['heard'])), $now);
            $out['spot_status'] = $sStatus;
            $out['spot_message'] = $sMsg;
            $out = array_merge($out, array(
                'hunt'=>fphunt_api_state($pdo,$user)['hunt']));
        }
        echo json_encode($out); exit;
    }
    if ($action === 'spot') {
        list($status, $msg) = fphunt_spot_em($pdo, $user, array(
            'callsign'=>fphunt_post('callsign'),
            'freq_khz'=>fphunt_post('khz'),
            'mode'=>fphunt_post('mode'),
            'fpn'=>fphunt_fpn(preg_replace('/\D/','',fphunt_post('fp'))),
            'state'=>fphunt_post('spc'), 'country'=>fphunt_post('country'),
            'comment'=>fphunt_post('spot_comment'),
            'heard'=>!empty($_POST['heard'])), $now);
        $out = fphunt_api_state($pdo, $user);
        $out['status'] = $status; $out['spot_message'] = $msg;
        $out['ok'] = in_array($status, array('sent','test_ok'), true);
        echo json_encode($out); exit;
    }
    echo json_encode(array('ok'=>false,'status'=>'bad_action',
        'error'=>'Unknown action.')); exit;
}
echo json_encode(fphunt_api_state($pdo, $user));
