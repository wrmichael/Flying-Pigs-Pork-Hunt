<?php
// Pork Hunt admin: hunt chat settings. Same admin identity
// as awards/spot (config callsign+FP# pairs, or roster
// super/is_admin flag). Settings live in hunt_settings and
// take effect immediately.
require_once __DIR__ . '/huntlog.php';
$pdo = fphunt_db();
$user = fphunt_current_user($pdo);
if (!$pdo || !$user || !fphunt_chat_is_admin($pdo, $user)) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
       . '<title>' . fphunt_brand_word('name') . ' Admin</title>'
       . '<link rel="stylesheet" href="assets/hunt.css"></head><body>'
       . '<section class="panel"><h2>⚙️ ' . fphunt_brand_word('name') . ' Admin</h2>'
       . '<p>Admins only. '
       . ($user ? 'Your callsign is not on the club admin list.'
                : 'Log in on the <a href="./">' . fphunt_brand_word('name') . ' page</a> first '
                  . '(same login as awards/chat), then come back.')
       . '</p><p><a href="./">← Back to ' . fphunt_brand_word('name') . '</a></p>'
       . '</section></body></html>';
    exit;
}
$notice = ''; $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!fphunt_csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $error = 'Form expired - try again.';
    } else {
        $in = array(
            'archive_days'   => isset($_POST['archive_days']) ? $_POST['archive_days'] : null,
            'retention_days' => isset($_POST['retention_days']) ? $_POST['retention_days'] : null,
            'max_rooms'      => isset($_POST['max_rooms']) ? $_POST['max_rooms'] : null,
            'cooldown_min'   => isset($_POST['cooldown_min']) ? $_POST['cooldown_min'] : null,
            'max_msg_bytes'  => isset($_POST['max_msg_bytes']) ? $_POST['max_msg_bytes'] : null,
            'chat_enabled'   => isset($_POST['chat_enabled']) ? 1 : 0,
            'room_name'      => isset($_POST['room_name']) ? $_POST['room_name'] : null,
        );
        list($status, $msg) = fphunt_chat_save_settings($pdo, $user, $in);
        if ($status === 'saved') $notice = $msg; else $error = $msg;
    }
}
$set = fphunt_chat_settings($pdo, true);
$rooms = fphunt_chat_rooms($pdo);
function admin_field($label, $name, $value, $min, $max, $hint) {
    echo '<label>' . fphunt_h($label)
       . ' <input type="number" name="' . $name . '" value="'
       . (int)$value . '" min="' . $min . '" max="' . $max . '">'
       . '<span class="fineprint">' . fphunt_h($hint) . '</span></label>';
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo fphunt_brand_word('name'); ?> Admin - Flying Pigs QRP Club</title>
<link rel="stylesheet" href="assets/hunt.css">
<link rel="icon" type="image/svg+xml" href="assets/flying-pigs-logo.svg"></head><body>
<header class="banner"><img class="banner-logo" src="assets/flying-pigs-logo.svg" alt="Flying Pigs International QRP Club">
<div class="banner-text"><h1><?php echo fphunt_brand_word('name'); ?> Admin</h1>
<p class="tagline"><?php echo fphunt_brand_word('Noun'); ?> chat settings - changes apply immediately.</p></div>
<a class="btn home-link" href="./">← <?php echo fphunt_brand_word('name'); ?></a></header>

<?php if ($notice) echo '<p class="notice">' . fphunt_h($notice) . '</p>'; ?>
<?php if ($error) echo '<p class="error">' . fphunt_h($error) . '</p>'; ?>

<details class="panel admin-collapse" data-panel="chat-settings" open>
  <summary><h2>💬 <?php echo fphunt_brand_word('Noun'); ?> chat rooms</h2></summary>
  <form method="post" class="grid hunt-form">
    <input type="hidden" name="csrf" value="<?php echo fphunt_h(fphunt_csrf_token()); ?>">
    <label>Default room name
      <input name="room_name" maxlength="40"
        value="<?php echo fphunt_h($set['room_name']); ?>">
      <span class="fineprint">The home room everyone lands in. Factory “Hunt HQ” shows as “Chase HQ” on the chase page; rename it and both pages use your name.</span></label>
    <?php admin_field('Room idle archive (days)', 'archive_days',
        $set['archive_days'], 1, 90,
        'Rooms with no messages/presence this long leave the list (data kept).'); ?>
    <?php admin_field('Message retention (days)', 'retention_days',
        $set['retention_days'], 1, 90,
        'Older messages are pruned (deleted) by housekeeping.'); ?>
    <?php admin_field('Max active rooms per creator', 'max_rooms',
        $set['max_rooms'], 1, 20, 'Spam guard.'); ?>
    <?php admin_field('Room creation cooldown (minutes)', 'cooldown_min',
        $set['cooldown_min'], 0, 1440, '0 = no cooldown.'); ?>
    <?php admin_field('Max message length (bytes)', 'max_msg_bytes',
        $set['max_msg_bytes'], 100, 2000, 'Longer messages are trimmed.'); ?>
    <label class="check wide"><input type="checkbox" name="chat_enabled"
      value="1"<?php echo $set['chat_enabled'] ? ' checked' : ''; ?>>
      <?php echo fphunt_brand_word('Noun'); ?> chat enabled (uncheck = kill switch: dock hidden, sending off)</label>
    <div class="wide hunt-buttons">
      <button type="submit" class="primary">Save settings</button>
      <span class="fineprint">Archive/prune housekeeping runs
      opportunistically on chat poll (hourly at most), and
      immediately when settings are saved.</span>
    </div>
  </form>
</details>


<details class="panel admin-collapse" data-panel="relay-settings" open>
  <summary><h2>📡 DX cluster relay (&ldquo;Spot &rsquo;em&rdquo;)</h2></summary>
  <?php $relay = fphunt_cluster_cfg(null, $pdo); ?>
  <p>Relay is <strong><?php echo $relay['enabled'] ? 'enabled' : 'disabled'; ?></strong>
  <?php if ($relay['transport'] === 'dxsummit'): ?>
    &middot; via DX Summit web spot (HTTPS)
    &middot; spotter: <?php echo $relay['spotter_mode'] === 'member'
        ? 'each member under their own call'
        : 'fixed ' . fphunt_h($relay['fixed_call']); ?>
    <?php echo $relay['test_mode'] ? '&middot; TEST MODE (no spots sent)' : ''; ?>
  <?php elseif ($relay['transport'] === 'spothole'): ?>
    &middot; via Spothole API (spothole.app, HTTPS)
    &middot; spotter: <?php echo $relay['spotter_mode'] === 'member'
        ? 'each member under their own call'
        : 'fixed ' . fphunt_h($relay['fixed_call']); ?>
    <?php echo $relay['test_mode'] ? '&middot; TEST MODE (no spots sent)' : ''; ?>
    &middot; API key <?php echo trim((string)$relay['spothole_api_key']) !== '' ? 'set' : 'not set'; ?>
    &middot; upstream Cluster: <?php echo fphunt_h($relay['spothole_home_node']); ?>
    as <?php echo $relay['spothole_cluster_call'] !== ''
        ? fphunt_h($relay['spothole_cluster_call']) : '(blank)'; ?>,
    cluster password <?php echo trim((string)$relay['spothole_cluster_password']) !== '' ? 'set' : 'not set'; ?>
    (upstream only when the credential call matches the spotter -
    fixed <?php echo fphunt_h($relay['fixed_call']); ?> mode; member
    mode spots go to Spothole only)
  <?php elseif ($relay['host'] !== ''): ?>
    &middot; <?php echo fphunt_h($relay['host']); ?>:<?php echo (int)$relay['port']; ?>
    &middot; spotter: <?php echo $relay['spotter_mode'] === 'member'
        ? 'each member under their own call'
        : 'fixed ' . fphunt_h($relay['fixed_call']); ?>
    <?php echo $relay['test_mode'] ? '&middot; TEST MODE (login only, no spots sent)' : ''; ?>
  <?php endif; ?>
  &middot; rate limit <?php echo (int)$relay['min_interval']; ?> min
  <?php if ($relay['rate_exempt'] !== ''): ?>
    (exempt: <?php echo fphunt_h($relay['rate_exempt']); ?>)
  <?php endif; ?>
  <?php if ($relay['transport'] === 'telnet'): ?>
  &middot; password <?php echo $relay['password'] !== '' ? 'set' : 'not set'; ?>
  <?php endif; ?>
  &middot; source: <?php echo fphunt_h($relay['source']); ?></p>
  <p>Discord webhook relay: <strong><?php echo !empty($relay['discord_enabled']) ? 'enabled' : 'disabled'; ?></strong>
  &middot; webhook URL <?php echo trim((string)$relay['discord_webhook_url']) !== '' ? 'set' : 'not set'; ?>
  &middot; events: <?php echo fphunt_h($relay['discord_events']); ?>
  (edited on the spot page admin, inherited here)</p>
  <p class="fineprint">Read-only here on purpose: relay settings are
  edited once, on the
  <a href="<?php echo fphunt_h(rtrim(FPHUNT_SPOT_URL, '/') . '/admin.php'); ?>">spotting page admin</a>
  (transport telnet/DX Summit/Spothole, host, port, spotter mode,
  Spothole API key + upstream Cluster credentials, test connection),
  stored in the shared
  database, and inherited by <?php echo fphunt_brand_word('name'); ?>
  automatically - so the two pages can never drift apart.</p>
</details>

<section class="panel">
  <h2>Rooms right now</h2>
  <?php if (!$rooms): ?><p class="empty">No rooms yet.</p>
  <?php else: ?><ul class="recent">
  <?php foreach ($rooms as $r): ?>
    <li><strong><?php echo fphunt_h($r['name']); ?></strong>
    <?php if ($r['is_default']) echo '<span class="badge">default</span>'; ?>
    <?php if ($r['topic']) echo ' - ' . fphunt_h($r['topic']); ?>
    <span class="dim"><?php echo (int)$r['presence_count']; ?> here<?php
      if ($r['creator']) echo ' · created by ' . fphunt_h($r['creator']); ?></span></li>
  <?php endforeach; ?></ul><?php endif; ?>
  <p class="fineprint">Admins can close any room from the dock
  (＋ Room → Close this room). The default room cannot be closed.</p>
</section>

<script>
// Collapsible settings panels: native <details>, open/closed
// remembered per panel. Default open (markup) on first visit;
// without JS they still collapse/expand, just unremembered.
document.querySelectorAll('details.admin-collapse').forEach(function (d) {
  var key = 'fphunt_admin_panel_' + d.getAttribute('data-panel');
  try {
    var saved = localStorage.getItem(key);
    if (saved !== null) d.open = saved === '1';
  } catch (e) {}
  d.addEventListener('toggle', function () {
    try { localStorage.setItem(key, d.open ? '1' : '0'); } catch (e) {}
  });
});
</script>
<footer><a href="<?php echo fphunt_h(FPHUNT_HOME_URL); ?>">Flying Pigs home</a> ·
Flying Pigs International QRP Club · W8PIG ·
<a href="./"><?php echo fphunt_brand_word('name'); ?></a> ·
<a href="<?php echo fphunt_h(FPHUNT_SPOT_URL); ?>">Spot</a> ·
<a href="<?php echo fphunt_h(FPHUNT_CHAT_URL); ?>">Chat</a> ·
<a href="<?php echo fphunt_h(FPHUNT_AWARDS_URL); ?>">Awards</a></footer>
</body></html>
