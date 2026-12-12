<?php
// Flying Pigs Pork Hunt - configuration.
// Install as public_html/hunt/ next to awards/, chat/, spot/.
// Server-only overrides go in config.local.php (never shipped).
if (file_exists(__DIR__ . '/config.local.php')) require __DIR__ . '/config.local.php';
function fphunt_def($n,$v){ if(!defined($n)) define($n,$v); }
// Shared awards database: roster, users, qsos (awards log),
// chat presence/messages, spot tables - all read here.
fphunt_def('FPHUNT_WAS_DB_PATH', dirname(__DIR__) . '/fpwas-data/was.sqlite');
fphunt_def('FPHUNT_HOME_URL','https://fpqrp.org/');
fphunt_def('FPHUNT_AWARDS_URL','/awards/');
fphunt_def('FPHUNT_CHAT_URL','/chat/');
fphunt_def('FPHUNT_SPOT_URL','/spot/');
fphunt_def('FPHUNT_WAP_URL','/wap/');
fphunt_def('FPHUNT_POLL_SECONDS',30);
// Must match awards FPWAS_COUNT_FROM (standard-award cutoff).
fphunt_def('FPHUNT_COUNT_FROM','2026-12-08');
// Wild spots shown this many minutes (match spot page).
fphunt_def('FPHUNT_WILD_WINDOW_MIN',30);
// Hunt-room presence considered "here" this many seconds.
fphunt_def('FPHUNT_PRESENCE_SECONDS',180);

// --- Hunt chat rooms (own rooms, NOT the Sty Morse chat) ----
// The dock is Pork Hunt's own multi-room text messenger.
// These constants are only the factory defaults: club admins
// adjust them live on hunt/admin.php (stored in the
// hunt_settings table, takes effect immediately).
fphunt_def('FPHUNT_CHAT_ROOM_NAME','Hunt HQ');
// Messages older than this are pruned (rows deleted).
fphunt_def('FPHUNT_CHAT_RETENTION_DAYS',7);
// Non-default rooms idle this long auto-archive (hidden,
// data retained). Creator/admin can close a room sooner.
fphunt_def('FPHUNT_ROOM_ARCHIVE_DAYS',7);
// Spam guard: max active created rooms per member + cooldown
// between creations (minutes, 0 = none).
fphunt_def('FPHUNT_ROOM_MAX_PER_CREATOR',3);
fphunt_def('FPHUNT_ROOM_CREATE_COOLDOWN_MIN',0);
fphunt_def('FPHUNT_CHAT_MAX_BYTES',500);
fphunt_def('FPHUNT_CHAT_ENABLED',true);
// Admins (callsign + positive FP number), same list as
// awards/spot. Roster super/is_admin flag also grants admin
// (KF8FCC via roster), exactly like awards.
fphunt_def('FPHUNT_ADMINS', serialize(array(
    array('N8IE', 6),      // Dan, Trustee
    array('KB9BVN', 57),   // Brian, Contest Admin
    array('W0EB', 616),    // Jim, Editor
    array('AC9HP', 4286),  // Wayne, creator
)));

// --- DX cluster relay ("Spot 'em") ---------------------------
// Same relay design/defaults as the spotting page: DISABLED by
// default, test mode = connect+login only (no spot sent),
// spotter = club call W8PIG, one relay per member per 10 min.
// If the spot page sits beside hunt/ (public_html/spot/) and
// has a config.local.php, its FPSPOT_CLUSTER_* settings are
// picked up automatically so the two pages can never drift
// apart silently. hunt/config.local.php (loaded above) wins
// over the spot page's; anything still unset falls back to
// the spot page's shipped defaults below. Keep in sync with
// spot/config.php if those defaults ever change.
if (!defined('FPHUNT_CLUSTER_ENABLED')
    && file_exists(dirname(__DIR__) . '/spot/config.local.php')) {
    require_once dirname(__DIR__) . '/spot/config.local.php';
}
function fphunt_cluster_def($name, $spotName, $value) {
    if (!defined($name)) {
        define($name, defined($spotName) ? constant($spotName) : $value);
    }
}
fphunt_cluster_def('FPHUNT_CLUSTER_ENABLED','FPSPOT_CLUSTER_ENABLED',false);
fphunt_cluster_def('FPHUNT_CLUSTER_HOST','FPSPOT_CLUSTER_HOST','');
fphunt_cluster_def('FPHUNT_CLUSTER_PORT','FPSPOT_CLUSTER_PORT',7300);
fphunt_cluster_def('FPHUNT_CLUSTER_CALL','FPSPOT_CLUSTER_CALL','W8PIG');
fphunt_cluster_def('FPHUNT_CLUSTER_PASSWORD','FPSPOT_CLUSTER_PASSWORD','');
fphunt_cluster_def('FPHUNT_CLUSTER_TEST_MODE','FPSPOT_CLUSTER_TEST_MODE',true);
fphunt_cluster_def('FPHUNT_CLUSTER_MIN_INTERVAL_MIN','FPSPOT_CLUSTER_MIN_INTERVAL_MIN',10);
fphunt_cluster_def('FPHUNT_CLUSTER_CONNECT_TIMEOUT','FPSPOT_CLUSTER_CONNECT_TIMEOUT',5);
fphunt_cluster_def('FPHUNT_CLUSTER_READ_TIMEOUT','FPSPOT_CLUSTER_READ_TIMEOUT',3);
