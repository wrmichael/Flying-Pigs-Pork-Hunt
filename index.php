<?php
require_once __DIR__ . '/huntlog.php';
$pdo = fphunt_db();
$error = ''; $notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!fphunt_csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $error = 'Form expired - try again.';
    } elseif (isset($_POST['logout'])) {
        fphunt_logout(); $notice = 'Logged out. 73!';
    } elseif (isset($_POST['login'])) {
        if (!$pdo) {
            $error = 'Club database not found - check FPHUNT_WAS_DB_PATH in config.local.php.';
        } else {
            list($u, $error) = fphunt_try_login($pdo,
                isset($_POST['callsign']) ? $_POST['callsign'] : '',
                isset($_POST['password']) ? $_POST['password'] : '');
            if ($u) $notice = 'Welcome to the ' . fphunt_brand_word('noun') . ', ' . $u['call'] . '!';
        }
    }
}
$user = fphunt_current_user($pdo);
$worked = $pdo ? fphunt_worked_sets($pdo, $user)
    : array('states'=>array(),'states_year'=>array(),'countries'=>array(),
            'fpns'=>array(),'calls'=>array(),'has_log'=>false,'year'=>(int)gmdate('Y'));
$progress = fphunt_progress($worked);
list($hunt, $huntNotes) = $pdo ? fphunt_hunt_list($pdo, $user, $worked)
    : array(array(), array('Club database not found - check FPHUNT_WAS_DB_PATH.'));
$chat = $pdo ? fphunt_chat_panel($pdo)
    : array('available'=>false,'enabled'=>true,'presence'=>array(),
            'messages'=>array(),'rooms'=>array(),
            'room_name'=>fphunt_brand_room_name(FPHUNT_CHAT_ROOM_NAME, true));
$roomName = $chat['room_name'];
$isAdmin = $pdo && $user && fphunt_chat_is_admin($pdo, $user);
$recent = $user ? fphunt_recent_hunt_logs($pdo, $user) : array();
$neededCount = 0;
foreach ($hunt as $r) if ($r['score'] > 0) $neededCount++;
function hunt_table($hunt, $user) {
    if (!$hunt) {
        echo '<p class="empty">No piggies on the air right now. '
           . fphunt_brand_text('Spot yourself and start the hunt!') . '</p>';
        return;
    }
    echo '<div class="table-wrap"><table class="spots hunt"><thead><tr>'
       . '<th>Callsign</th><th class="num col-fp">FP#</th><th class="col-name">Name</th><th>State</th>'
       . '<th class="num">Freq kHz</th><th>Band</th><th>Mode</th><th>Where</th>'
       . '<th>Why ' . fphunt_brand_word('verb') . '</th><th class="num">When</th>'
       . ($user ? '<th>' . fphunt_brand_word('Noun') . '</th>' : '') . '</tr></thead><tbody>';
    foreach ($hunt as $r) {
        $cls = $r['score'] >= 100 ? ' class="hot"'
             : ($r['score'] > 0 ? ' class="warm"' : '');
        echo '<tr' . $cls . '><td class="call">' . fphunt_h($r['call'])
           . ($r['is_you'] ? ' <span class="badge">you</span>' : '') . '</td>'
           . '<td class="num col-fp">' . ($r['fpn'] ? fphunt_fpn($r['fpn']) : '-') . '</td>'
           . '<td class="col-name">' . fphunt_h($r['name']) . '</td>'
           . '<td>' . fphunt_h($r['state']) . '</td>'
           . '<td class="num freq">' . number_format($r['freq'], 1, '.', '') . '</td>'
           . '<td>' . fphunt_h($r['band']) . '</td>'
           . '<td>' . fphunt_h($r['mode']) . '</td><td>';
        foreach ($r['sources'] as $src) {
            echo '<span class="badge src-' . strtolower($src) . '">'
               . fphunt_h($src) . '</span> ';
        }
        if ($r['spotter'] !== '') echo '<span class="dim">de ' . fphunt_h($r['spotter']) . '</span>';
        if ($r['snr'] !== null) echo ' <span class="dim">' . (int)$r['snr'] . ' dB</span>';
        if (!empty($r['psk_rx']) || $r['psk_heard_by'] !== '') {
            echo '<span class="dim">heard by ' . max(1, (int)$r['psk_rx']);
            if ($r['psk_snr'] !== null) {
                echo ', best ' . ($r['psk_snr'] > 0 ? '+' : '')
                   . (int)$r['psk_snr'] . ' dB';
                if ($r['psk_heard_by'] !== '')
                    echo ' (' . fphunt_h($r['psk_heard_by']) . ')';
            }
            echo '</span>';
        }
        echo '</td><td>';
        if ($r['badges']) {
            foreach ($r['badges'] as $b) {
                echo '<span class="badge ' . fphunt_h($b[0]) . '">'
                   . fphunt_h($b[1]) . '</span> ';
            }
        } elseif (!empty($r['worked_at'])) {
            echo '<span class="badge worked">Worked ✓ just now</span>';
        } elseif ($r['is_you']) {
            echo '<span class="dim">' . fphunt_brand_text("that's you - happy hunting!") . '</span>';
        } elseif ($user) {
            echo '<span class="dim">worked / no award need</span>';
        } else {
            echo '<span class="dim">log in to see your needs</span>';
        }
        if ($r['comment'] !== '')
            echo '<div class="comment">' . fphunt_h($r['comment']) . '</div>';
        echo '</td><td class="num nowrap">'
           . fphunt_h(fphunt_age_text($r['age_min'], $r['left_min'])) . '</td>';
        if ($user) {
            echo '<td class="nowrap hunt-actions">';
            if (!$r['is_you']) {
                $data = htmlspecialchars(json_encode($r), ENT_QUOTES, 'UTF-8');
                echo '<button type="button" class="mini primary log-btn" data-row="'
                   . $data . '">Log it</button> '
                   . '<button type="button" class="mini spot-btn" data-row="'
                   . $data . '">Spot \'em</button>';
                if ($r['worked_at']) echo ' <span class="badge worked">Worked ✓</span>';
                if ($r['spotted_at']) echo ' <span class="badge spotted">Spotted ✓ '
                   . gmdate('H:i', $r['spotted_at']) . 'Z</span>';
            }
            echo '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
function progress_bar($label, $n, $of) {
    $pct = $of > 0 ? min(100, (int)round($n * 100 / $of)) : 0;
    echo '<div class="prog"><span class="prog-label">' . fphunt_h($label)
       . '</span><span class="bar"><span class="fill" style="width:'
       . $pct . '%"></span></span><span class="prog-num">' . $n . '/'
       . $of . '</span></div>';
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo fphunt_brand_word('name'); ?> - Flying Pigs QRP Club</title>
<link rel="stylesheet" href="assets/hunt.css">
<link rel="icon" type="image/svg+xml" href="assets/flying-pigs-logo.svg"></head><body>
<header class="banner"><img class="banner-logo" src="assets/flying-pigs-logo.svg" alt="Flying Pigs International QRP Club">
<div class="banner-text"><h1><?php echo fphunt_brand_word('name'); ?></h1>
<p class="tagline">Who's on the air, and who do <em>you</em> still need?</p></div>
<a class="btn home-link" href="<?php echo fphunt_h(FPHUNT_HOME_URL); ?>">← Flying Pigs home</a>
<button type="button" class="about-btn" id="aboutBtn">About</button></header>

<?php if ($notice) echo '<p class="notice">' . fphunt_h($notice) . '</p>'; ?>
<?php if ($error) echo '<p class="error">' . fphunt_h($error) . '</p>'; ?>

<section class="panel top-panel">
<?php if ($user): ?>
  <div class="who"><?php echo fphunt_brand_word('Ing'); ?> as <strong><?php echo fphunt_h($user['call']); ?></strong>
  <?php echo $user['is_javelina'] ? '<span class="badge">Javelina</span>'
      : 'FP ' . fphunt_fpn($user['fpn']); ?>
  <?php if ($user['name']) echo ' - ' . fphunt_h($user['name']); ?>
  </div>
  <div class="actions">
    <a class="btn primary" href="<?php echo fphunt_h(FPHUNT_SPOT_URL); ?>">📍 Spot yourself</a>
    <a class="btn" href="<?php echo fphunt_h(FPHUNT_CHAT_URL); ?>">💬 The Sty chat</a>
    <a class="btn" href="<?php echo fphunt_h(FPHUNT_AWARDS_URL); ?>">🏆 Awards</a>
    <?php if ($isAdmin): ?><a class="btn" href="admin.php">⚙️ <?php echo fphunt_brand_word('Noun'); ?> admin</a><?php endif; ?>
    <form method="post" class="inline">
      <input type="hidden" name="csrf" value="<?php echo fphunt_h(fphunt_csrf_token()); ?>">
      <button type="submit" name="logout" value="1">Log out</button></form>
  </div>
<?php else: ?>
  <h2>Log in to <?php echo fphunt_brand_word('verb'); ?></h2>
  <p class="fineprint">Same login as awards/chat. Logged in, the <?php echo fphunt_brand_word('noun'); ?> list
  flags piggies in states and countries you still need. Just looking?
  The list below is public.</p>
  <form method="post" class="grid login-grid">
    <input type="hidden" name="csrf" value="<?php echo fphunt_h(fphunt_csrf_token()); ?>">
    <label>Callsign <input name="callsign" autocomplete="username" required></label>
    <label>Password <input name="password" type="password"
      autocomplete="current-password" required></label>
    <button type="submit" name="login" value="1" class="primary">Log in</button>
  </form>
<?php endif; ?>
</section>

<section class="panel hero">
  <h2>🎯 On the air now
  <span class="count" id="huntCount"><?php echo count($hunt); ?> piggie<?php echo count($hunt) === 1 ? '' : 's'; ?>
  <?php if ($user && $neededCount) echo '- ' . $neededCount . ' worth ' . fphunt_brand_word('ing') . ' for you'; ?></span></h2>
  <div id="modeChips" class="chips filter-chips" role="group" aria-label="Filter by mode">
    <button type="button" data-mode="" class="chip active">All modes</button>
    <button type="button" data-mode="CW" class="chip">CW</button>
    <button type="button" data-mode="SSB" class="chip">SSB</button>
    <button type="button" data-mode="DIGI" class="chip">FT8 / Digi</button>
  </div>
  <div id="bandChips" class="chips filter-chips" role="group" aria-label="Filter by band"></div>
  <?php foreach ($huntNotes as $n)
      echo '<p class="fineprint">' . fphunt_h($n) . '</p>'; ?>
  <div id="huntList"><?php hunt_table($hunt, $user); ?></div>
  <p class="fineprint">Sty = spotted themselves on the
  <a href="<?php echo fphunt_h(FPHUNT_SPOT_URL); ?>">spotting page</a>;
  Wild = heard by RBN skimmers, spotted on the DX cluster, or
  heard on FT8/FT4 by PSK Reporter receivers.
  Data provided by HamQTH.com and PSKReporter.info. Refreshes every
  <?php echo (int)FPHUNT_POLL_SECONDS; ?> seconds.</p>
</section>


<?php if ($user): ?>
<section class="panel manual-panel">
  <h2>✏️ Log / spot someone</h2>
  <p class="fineprint">Worked or heard a piggie who isn't on the list?
  Enter them here - roster lookup fills FP#/name/state for Flying Pigs,
  non-members welcome too. Log it, spot 'em for the other <?php echo fphunt_brand_word('ers'); ?>, or both.</p>
  <form id="manualForm" class="grid hunt-form">
    <label>Callsign <input name="callsign" id="manualCall" autocomplete="off"
      placeholder="callsign" required></label>
    <label>FP# <input name="fp" inputmode="numeric" placeholder="-4286"></label>
    <label>Name <input name="name"></label>
    <label>State <input name="spc" maxlength="2" placeholder="ST"></label>
    <label>Country <input name="country" placeholder="DX only"></label>
    <label>Freq kHz <input name="khz" inputmode="decimal" placeholder="kHz"></label>
    <label>Band <select name="band"><option value="">from freq</option>
      <?php foreach (fphunt_bands() as $b) echo '<option>' . $b . '</option>'; ?></select></label>
    <label>Mode <select name="mode"><option>CW</option><option>SSB</option>
      <option>AM</option><option>FT8</option><option>FT4</option>
      <option>Digital</option></select></label>
    <label>RST sent <input name="rst_sent" value="599"></label>
    <label>RST rcvd <input name="rst_rcvd" value="599"></label>
    <label>Date UTC <input name="qso_date" type="date"
      value="<?php echo gmdate('Y-m-d'); ?>"></label>
    <label>Time UTC <input name="utc" value="<?php echo gmdate('Hi'); ?>"></label>
    <label class="wide">Comment <input name="comment" value="<?php echo fphunt_brand_word('name'); ?>"></label>
    <label class="wide">Cluster spot comment (blank = auto)
      <input name="spot_comment" placeholder="FP -2041 QRP CW KY"></label>
    <label class="wide check"><input type="checkbox" name="heard" value="1">
      I actually heard / worked this station (required to spot)</label>
    <div class="wide hunt-buttons">
      <button type="button" class="primary" data-hunt-action="log">Log it</button>
      <button type="button" data-hunt-action="spot">Spot 'em</button>
      <button type="button" data-hunt-action="logspot">Log + Spot</button>
      <span class="fineprint" id="manualHint"></span>
    </div>
  </form>
</section>

<section class="panel" id="recentPanel">
  <h2>🧺 Logged this <?php echo fphunt_brand_word('noun'); ?> <span class="count">today (UTC)</span></h2>
  <div id="recentList"><?php
    if (!$recent) echo '<p class="empty">' . fphunt_brand_text('Nothing logged from Pork Hunt yet today. Go get one!') . '</p>';
    else {
      echo '<ul class="recent">';
      foreach ($recent as $q) {
        echo '<li><strong>' . fphunt_h($q['callsign']) . '</strong> '
           . fphunt_h($q['band']) . ' ' . fphunt_h($q['mode']) . ' '
           . fphunt_h($q['spc'] !== '' ? $q['spc'] : $q['country']) . ' '
           . '<span class="dim">' . fphunt_h($q['utc']) . 'Z</span> '
           . '<button type="button" class="mini danger undo-btn" data-qso-id="'
           . (int)$q['id'] . '">Undo</button></li>';
      }
      echo '</ul>';
    } ?></div>
</section>
<?php endif; ?>

<div class="columns">
<section class="panel">
  <h2>🏆 Your <?php echo fphunt_brand_word('noun'); ?> progress</h2>
  <?php if (!$user): ?>
    <p class="empty">Log in and your WAS / DX progress shows here,
    with the states you still need.</p>
  <?php elseif (!$worked['has_log']): ?>
    <p class="empty">No awards log found yet - start one on the
    <a href="<?php echo fphunt_h(FPHUNT_AWARDS_URL); ?>">awards page</a>.</p>
  <?php else: ?><div id="progressBody">
    <?php progress_bar('WAS', $progress['was'], 50); ?>
    <?php progress_bar('WAS-' . $progress['year'], $progress['was_year'], 50); ?>
    <?php progress_bar('CONUS', $progress['conus'], 48); ?>
    <?php if ($progress['dx_next']): ?>
      <?php progress_bar('DX to ' . $progress['dx_next'][1],
          $progress['dx'], $progress['dx_next'][0]); ?>
    <?php else: ?>
      <?php progress_bar('DX Flying Pig', $progress['dx'], 100); ?>
    <?php endif; ?>
    <p class="fineprint"><?php echo $progress['pigs_worked']; ?> Flying Pigs worked.</p>
    <?php if ($progress['was_needed']): ?>
      <p class="fineprint">Still need:</p>
      <div class="chips"><?php foreach ($progress['was_needed'] as $st)
          echo '<span class="chip">' . fphunt_h($st) . '</span>'; ?></div>
    <?php else: ?><p class="notice">All 50 states - WAS complete! 🎉</p><?php endif; ?>
  </div><?php endif; ?>
  <p><a href="<?php echo fphunt_h(FPHUNT_AWARDS_URL); ?>">Open the awards page →</a></p>
</section>

<section class="panel">
  <h2>💬 <?php echo fphunt_h($roomName); ?> chat</h2>
  <div id="chatPanel">
  <?php if (!$chat['enabled']): ?>
    <p class="empty"><?php echo fphunt_brand_word('Noun'); ?> chat is switched off right now.</p>
  <?php elseif (!$chat['available']): ?>
    <p class="empty"><?php echo fphunt_brand_word('Noun'); ?> chat unavailable right now.</p>
  <?php elseif ($chat['presence']): ?>
    <div class="chips"><?php foreach ($chat['presence'] as $p) {
        echo '<span class="chip">' . fphunt_h($p['callsign']);
        if (!empty($p['is_javelina'])) echo ' <span class="badge">Javelina</span>';
        echo '</span>'; } ?></div>
  <?php else: ?><p class="empty">Nobody in <?php echo fphunt_h($roomName); ?> right now.</p><?php endif; ?>
  </div>
  <p class="fineprint"><?php echo fphunt_brand_word('name'); ?> has its own chat rooms in the
  messenger dock (bottom of the screen) - plain text, with an
  optional Morse <strong>Listen</strong> toggle. The Sty Morse
  chat is a separate room.</p>
  <p><a href="<?php echo fphunt_h(FPHUNT_CHAT_URL); ?>">Join the Sty Morse chat →</a></p>
</section>
</div>

<section class="panel wap">
  <h2>🐖 Worked All Pigs</h2>
  <p>The classic WAP log lives on its own page for now - it merges
  into the awards page later.</p>
  <p><a class="btn" href="<?php echo fphunt_h(FPHUNT_WAP_URL); ?>">Open WAP →</a></p>
</section>

<footer><a href="<?php echo fphunt_h(FPHUNT_HOME_URL); ?>">Flying Pigs home</a> ·
Flying Pigs International QRP Club · W8PIG ·
<a href="<?php echo fphunt_h(FPHUNT_SPOT_URL); ?>">Spot</a> ·
<a href="<?php echo fphunt_h(FPHUNT_CHAT_URL); ?>">Chat</a> ·
<a href="<?php echo fphunt_h(FPHUNT_AWARDS_URL); ?>">Awards</a> ·
Prefer “<?php echo fphunt_brand_word('other'); ?>”?
<a href="../<?php echo fphunt_brand_word('other'); ?>/"><?php echo fphunt_brand_word('other_name'); ?></a></footer>



<?php if ($chat['enabled']): ?>
<div id="chatDock" class="chat-dock closed">
  <button type="button" id="dockBar" class="dock-bar" aria-expanded="false">
    <span class="dock-title">🐷 <span id="dockRoomTitle"><?php echo fphunt_h($roomName); ?></span></span>
    <span id="dockPresence" class="dock-presence"></span>
    <span id="dockUnread" class="dock-unread" hidden></span>
    <span id="dockToggle" class="dock-toggle" aria-hidden="true">▲</span>
  </button>
  <div id="dockBody" class="dock-body" hidden>
    <div class="dock-head">
      <?php if ($user): ?>
      <select id="dockRoom" class="dock-room" aria-label="Chat room">
        <option value="1"><?php echo fphunt_h($roomName); ?></option>
      </select>
      <button type="button" id="dockNewRoom" class="mini"
        title="Create a room">＋ Room</button>
      <?php else: ?>
      <span class="dock-who"><?php echo fphunt_h($roomName); ?> (log in for more rooms)</span>
      <?php endif; ?>
      <button type="button" id="dockListen" class="mini dock-listen"
        aria-pressed="false" title="Key new messages in Morse">🔇 Listen</button>
      <button type="button" id="dockClose" class="mini" aria-label="Minimize chat">—</button>
    </div>
    <div id="dockListenBar" class="dock-listen-bar" hidden>
      <label>Speed <input type="range" id="dockWpm" min="5" max="40"
        step="1" value="18"> <span id="dockWpmVal">18</span> WPM</label>
      <span class="fineprint">new messages key as DE CALLSIGN…</span>
    </div>
    <?php if ($user): ?>
    <form id="dockCreateForm" class="dock-create" hidden>
      <input id="dockNewName" maxlength="40" autocomplete="off"
        placeholder="Room name - e.g. 40m CW, FT8 watering hole, Sprint tonight"
        aria-label="New room name">
      <input id="dockNewTopic" maxlength="80" autocomplete="off"
        placeholder="Topic (optional)" aria-label="New room topic">
      <div class="dock-create-btns">
        <button type="submit" class="primary mini">Create room</button>
        <button type="button" class="mini" id="dockCreateCancel">Cancel</button>
        <button type="button" class="mini danger" id="dockCloseRoom" hidden>Close this room</button>
      </div>
    </form>
    <?php endif; ?>
    <div class="dock-subhead">
      <span id="dockWho" class="dock-who"></span>
      <a href="<?php echo fphunt_h(FPHUNT_CHAT_URL); ?>" class="dock-full">Sty Morse chat →</a>
    </div>
    <div id="dockMsgs" class="dock-msgs" aria-live="polite"></div>
    <?php if ($user): ?>
    <form id="dockForm" class="dock-form">
      <input id="dockInput" maxlength="500" autocomplete="off"
             placeholder="Message… (Enter to send)" aria-label="Chat message">
      <button type="submit" class="primary">Send</button>
    </form>
    <?php else: ?>
    <p class="dock-login fineprint">Log in at the top of the page to chat
    and see other rooms. Reading <?php echo fphunt_h($roomName); ?>
    is public; sending needs your awards/chat login.</p>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="toast" id="toast" hidden></div>

<div class="splash modal-wrap" id="huntModal" hidden><div class="splash-card modal-card">
  <h2 id="modalTitle">Log it</h2>
  <p class="splash-tag" id="modalSub"></p>
  <form id="modalForm" class="grid hunt-form">
    <label>Callsign <input name="callsign" required></label>
    <label>FP# <input name="fp" inputmode="numeric" placeholder="-4286"></label>
    <label>Name <input name="name"></label>
    <label>State <input name="spc" maxlength="2"></label>
    <label>Country <input name="country" placeholder="DX only"></label>
    <label>Freq kHz <input name="khz" inputmode="decimal"></label>
    <label>Band <select name="band"><option value="">from freq</option>
      <?php foreach (fphunt_bands() as $b) echo '<option>' . $b . '</option>'; ?></select></label>
    <label>Mode <select name="mode"><option>CW</option><option>SSB</option>
      <option>AM</option><option>FT8</option><option>FT4</option>
      <option>Digital</option></select></label>
    <label>RST sent <input name="rst_sent" value="599"></label>
    <label>RST rcvd <input name="rst_rcvd" value="599"></label>
    <label>Date UTC <input name="qso_date" type="date"></label>
    <label>Time UTC <input name="utc"></label>
    <label class="wide">Comment <input name="comment" value="<?php echo fphunt_brand_word('name'); ?>"></label>
    <label class="wide">Cluster spot comment (blank = auto)
      <input name="spot_comment"></label>
    <label class="wide check"><input type="checkbox" name="heard" value="1">
      I actually heard / worked this station (required to spot)</label>
    <p class="error wide" id="modalError" hidden></p>
    <div class="wide hunt-buttons">
      <button type="button" class="primary" data-hunt-action="log">Log it</button>
      <button type="button" data-hunt-action="spot">Spot 'em</button>
      <button type="button" data-hunt-action="logspot">Log + Spot</button>
      <button type="button" id="modalCancel">Cancel</button>
    </div>
  </form>
</div></div>

<div class="splash" id="splash" hidden><div class="splash-card">
  <img class="splash-logo" src="assets/flying-pigs-logo.svg" alt="Flying Pigs International QRP Club">
  <h2><?php echo fphunt_brand_word('name'); ?></h2>
  <p class="splash-tag">The Flying Pigs <?php echo fphunt_brand_word('ing'); ?> page</p>
  <p><strong>On the air now</strong> mashes the spotting page's two
  lists - piggies who spotted themselves in the Sty, and piggies
  heard in the Wild by RBN skimmers and the DX cluster - into one
  <?php echo fphunt_brand_word('noun'); ?> list.</p>
  <p>Log in (same login as awards/chat) and <?php echo fphunt_brand_word('name'); ?> cross-checks
  every piggie against <strong>your</strong> awards log: needed
  states, needed countries, and piggies you've never worked float
  to the top with badges. A piggie in a state you need, on
  7.060 right now - that's the <?php echo fphunt_brand_word('noun'); ?>.</p>
  <p>Worked one? Hit <strong>Log it</strong> right on their row - it
  lands in your awards log and your progress updates on the spot.
  <strong>Spot 'em</strong> sends them to the DX cluster so other
  piggies can <?php echo fphunt_brand_word('verb'); ?> them too. Heard or worked someone who isn't
  listed? Use the Log / spot someone panel.</p>
  <p>Your WAS/DX progress is below, and the chat dock rides along
  at the bottom of the screen wherever you scroll. <?php echo fphunt_brand_word('name'); ?> has
  its own chat rooms - <?php echo fphunt_h($roomName); ?>
  plus rooms members create (40m CW, Sprint tonight...) - plain
  text, with an optional Morse <strong>Listen</strong> toggle if
  you want new messages keyed. The Sty Morse chat is a separate
  room, linked from the dock. Spot yourself from the spotting
  page so other <?php echo fphunt_brand_word('ers'); ?> can find you.</p>
  <button type="button" class="primary splash-btn" id="splashBtn">Start <?php echo fphunt_brand_word('ing'); ?></button>
</div></div>
<script>window.FPHUNT_POLL=<?php echo (int)FPHUNT_POLL_SECONDS; ?>;
window.FPHUNT_CSRF=<?php echo json_encode(fphunt_csrf_token()); ?>;
window.FPHUNT_LOGGED_IN=<?php echo $user ? 'true' : 'false'; ?>;
window.FPHUNT_USER_CALL=<?php echo json_encode($user ? $user['call'] : ''); ?>;
window.FPHUNT_ROOM_NAME=<?php echo json_encode($roomName); ?>;
window.FPHUNT_BRAND=<?php echo json_encode(fphunt_brand_dict()); ?>;</script>
<script src="assets/mode-filter.js"></script>
<script src="assets/morse.js"></script>
<script src="assets/hunt.js"></script>
</body></html>
