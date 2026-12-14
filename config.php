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
// --- Brand: Pork Hunt (/hunt/) vs Flying Pig Chase (/chase/)
// One codebase, two folders (copy, symlink, or Apache rewrite
// from chase/ to hunt/). Brand auto-detects from the request
// URL path segment - REQUEST_URI first, so an internal rewrite
// (/chase/ serving hunt/ files, SCRIPT_NAME=/hunt/index.php)
// still brands as chase. Override in config.local.php:
// define('FPHUNT_BRAND','chase'); // or 'hunt', or 'auto'
fphunt_def('FPHUNT_BRAND','auto');
function fphunt_brand_detect($uri, $script, $override = null) {
    $o = strtolower(trim((string)$override));
    if ($o === 'hunt' || $o === 'chase') return $o;
    foreach (array($uri, $script) as $path) {
        $p = parse_url((string)$path, PHP_URL_PATH);
        if ($p === null || $p === false) $p = (string)$path;
        foreach (explode('/', strtolower($p)) as $seg) {
            if ($seg === 'chase' || $seg === 'hunt') return $seg;
        }
    }
    return 'hunt';
}
function fphunt_brand() {
    static $brand = null;
    if ($brand === null) {
        $brand = fphunt_brand_detect(
            isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '',
            isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '',
            FPHUNT_BRAND);
    }
    return $brand;
}
function fphunt_brand_dict($brand = null) {
    $brand = $brand === null ? fphunt_brand() : $brand;
    if ($brand === 'chase') {
        return array('brand'=>'chase','name'=>'Flying Pig Chase',
            'noun'=>'chase','Noun'=>'Chase','verb'=>'chase',
            'ing'=>'chasing','Ing'=>'Chasing','er'=>'chaser',
            'ers'=>'chasers','ed'=>'chased','hq'=>'Chase HQ',
            'other'=>'hunt','other_name'=>'Pork Hunt');
    }
    return array('brand'=>'hunt','name'=>'Pork Hunt',
        'noun'=>'hunt','Noun'=>'Hunt','verb'=>'hunt',
        'ing'=>'hunting','Ing'=>'Hunting','er'=>'hunter',
        'ers'=>'hunters','ed'=>'hunted','hq'=>'Hunt HQ',
        'other'=>'chase','other_name'=>'Flying Pig Chase');
}
function fphunt_brand_word($key, $brand = null) {
    $d = fphunt_brand_dict($brand);
    return isset($d[$key]) ? $d[$key] : $key;
}
// Swap hunt wording in OUR OWN literal strings (never user data:
// comments, room names and callsigns stay exactly as typed).
function fphunt_brand_text($text, $brand = null) {
    $brand = $brand === null ? fphunt_brand() : $brand;
    if ($brand !== 'chase') return $text;
    // Product name is not a plain hunt->chase swap.
    $text = preg_replace_callback('/\bpork hunt\b/i',
        function ($m) {
            if ($m[0] === strtoupper($m[0])) return 'FLYING PIG CHASE';
            if ($m[0][0] === strtoupper($m[0][0]))
                return 'Flying Pig Chase';
            return 'flying pig chase';
        }, (string)$text);
    $map = array('hunting'=>'chasing','hunters'=>'chasers',
        'hunter'=>'chaser','hunted'=>'chased','hunts'=>'chases',
        'hunt'=>'chase');
    return preg_replace_callback(
        '/\b(hunting|hunters|hunter|hunted|hunts|hunt)\b/i',
        function ($m) use ($map) {
            $w = $map[strtolower($m[1])];
            if ($m[1] === strtoupper($m[1])) return strtoupper($w);
            if ($m[1][0] === strtoupper($m[1][0]))
                return ucfirst($w);
            return $w;
        }, (string)$text);
}
// Default-room display name: factory "Hunt HQ" shows as
// "Chase HQ" under chase; an admin-renamed room is respected
// in both brands. User-created room names never swap.
function fphunt_brand_room_name($name, $isDefault, $brand = null) {
    if ($isDefault && in_array($name,
            array('Hunt HQ','Chase HQ'), true)) {
        return fphunt_brand_word('hq', $brand);
    }
    return $name;
}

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
// Admins (callsign + FP number, negative; a positive value
// in config.local.php also works - compared by magnitude),
// same list as
// awards/spot. Roster super/is_admin flag also grants admin
// (KF8FCC via roster), exactly like awards.
fphunt_def('FPHUNT_ADMINS', serialize(array(
    array('N8IE', -6),      // Dan, Trustee
    array('KB9BVN', -57),   // Brian, Contest Admin
    array('W0EB', -616),    // Jim, Editor
    array('AC9HP', -4286),  // Wayne, creator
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
// Transport 'telnet'|'dxsummit'|'spothole' (HTTPS web spots;
// see spot config.php). Normally set live on the spot page
// admin and inherited via spot_cluster_settings; this is the
// fallback.
fphunt_cluster_def('FPHUNT_CLUSTER_TRANSPORT','FPSPOT_CLUSTER_TRANSPORT','telnet');
fphunt_cluster_def('FPHUNT_DXSUMMIT_URL','FPSPOT_DXSUMMIT_URL','https://www.dxsummit.fi/api/v1/spots');
// Spothole (spothole.app) API: POST JSON spot with X-API-Key
// header; the key comes from M0TRT (Spothole) and is normally
// entered once on the spot page admin (spot_cluster_settings
// keys spothole_api_key / spothole_home_node /
// spothole_cluster_call / spothole_cluster_password, inherited
// by hunt). These constants are only the fallback - secrets
// belong in config.local.php, never in shipped files. The
// upstream Cluster credentials let Spothole re-post the spot
// to a DX cluster node; the credential callsign's base must
// match the spotter (de_call), so upstream works in fixed
// W8PIG spotter mode (SSID on the credential call is fine).
fphunt_cluster_def('FPHUNT_SPOTHOLE_URL','FPSPOT_SPOTHOLE_URL','https://spothole.app/api/v3/spot');
fphunt_cluster_def('FPHUNT_SPOTHOLE_API_KEY','FPSPOT_SPOTHOLE_API_KEY','');
fphunt_cluster_def('FPHUNT_SPOTHOLE_HOME_NODE','FPSPOT_SPOTHOLE_HOME_NODE','spothole.app:7300');
fphunt_cluster_def('FPHUNT_SPOTHOLE_CLUSTER_CALL','FPSPOT_SPOTHOLE_CLUSTER_CALL','W8PIG');
fphunt_cluster_def('FPHUNT_SPOTHOLE_CLUSTER_PASSWORD','FPSPOT_SPOTHOLE_CLUSTER_PASSWORD','');
// Host may carry an ssl:// or tls:// prefix for TLS-wrapped
// nodes (often port 443), inherited from the spot config as-is.
fphunt_cluster_def('FPHUNT_CLUSTER_HOST','FPSPOT_CLUSTER_HOST','');
fphunt_cluster_def('FPHUNT_CLUSTER_PORT','FPSPOT_CLUSTER_PORT',7300);
fphunt_cluster_def('FPHUNT_CLUSTER_CALL','FPSPOT_CLUSTER_CALL','W8PIG');
// Spotter mode 'fixed' (club call) vs 'member' (the hunter
// spotting logs in under their own call). Admins normally set
// this live on the spot page admin (spot_cluster_settings in
// the shared DB, read by huntlog.php); these constants are the
// fallback/defaults.
fphunt_cluster_def('FPHUNT_CLUSTER_SPOTTER_MODE','FPSPOT_CLUSTER_SPOTTER_MODE','fixed');
fphunt_cluster_def('FPHUNT_CLUSTER_PASSWORD','FPSPOT_CLUSTER_PASSWORD','');
fphunt_cluster_def('FPHUNT_CLUSTER_TEST_MODE','FPSPOT_CLUSTER_TEST_MODE',true);
fphunt_cluster_def('FPHUNT_CLUSTER_MIN_INTERVAL_MIN','FPSPOT_CLUSTER_MIN_INTERVAL_MIN',10);
// Callsigns exempt from BOTH relay guards (per-member rate
// limit and same-station repeat guard), comma-separated.
// DEBUGGING AID (2026-12-13): AC9HP exempt by default while
// the relay is brought up - re-spotting the same station
// repeatedly is the point of the test. Remove AC9HP / set
// '' (spot config.local.php FPSPOT_CLUSTER_RATE_EXEMPT, or
// FPHUNT_CLUSTER_RATE_EXEMPT here) once the relay is proven.
// Relay guards only; page spot rules still apply.
fphunt_cluster_def('FPHUNT_CLUSTER_RATE_EXEMPT','FPSPOT_CLUSTER_RATE_EXEMPT','AC9HP');
// TLS cert verification for ssl:// / tls:// hosts. Default
// false (self-signed node certs are common; spot data is
// public, risk is node impersonation). See spot config.php.
fphunt_cluster_def('FPHUNT_CLUSTER_TLS_VERIFY','FPSPOT_CLUSTER_TLS_VERIFY',false);
fphunt_cluster_def('FPHUNT_CLUSTER_CONNECT_TIMEOUT','FPSPOT_CLUSTER_CONNECT_TIMEOUT',5);
// Discord webhook relay (inherited from spot admin DB normally;
// webhook URL secret in config.local.php only, never shipped).
fphunt_cluster_def('FPHUNT_DISCORD_ENABLED','FPSPOT_DISCORD_ENABLED',false);
fphunt_cluster_def('FPHUNT_DISCORD_WEBHOOK_URL','FPSPOT_DISCORD_WEBHOOK_URL','');
fphunt_cluster_def('FPHUNT_DISCORD_EVENTS','FPSPOT_DISCORD_EVENTS','new_qsy');
fphunt_cluster_def('FPHUNT_CLUSTER_READ_TIMEOUT','FPSPOT_CLUSTER_READ_TIMEOUT',3);
