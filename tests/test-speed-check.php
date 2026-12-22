<?php
/**
 * Speed check (inspection `performance`): on and off, limits, what is measured and who is charged, what is never loaded.
 *
 * Measures the local site for real, through its web server: loopbacks go to http://localhost/ inside the container.
 * Adds two small plugins for the time of the test (they do nothing in anyone else's request) and restores everything.
 *
 * Run: docker compose exec -T wp php /var/www/html/wp-content/plugins/aicom/tests/test-speed-check.php --allow-root
 */
if ( PHP_SAPI !== 'cli' ) { exit; } // never from the web
define( 'DOING_AJAX', true );
$_SERVER['HTTP_HOST']   = 'localhost:8080';
$_SERVER['REQUEST_URI'] = '/';
require_once '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_set_current_user( 1 );

$pass = $fail = 0;
function ok( string $label, bool $cond, string $debug = '' ): void {
    global $pass, $fail;
    $cond ? $pass++ : $fail++;
    echo $cond ? "  [PASS] $label\n" : "  [FAIL] $label" . ( $debug !== '' ? " — $debug" : '' ) . "\n";
}
function section( string $n ): void { echo "\n== $n ==\n"; }

// ── snapshot, fixtures ────────────────────────────────────────────────────
$snap  = [];
foreach ( [ AICOM_Base_State::OPT, AICOM_Base_State::OPT_SPEED, AICOM_Base_Identity::OPT_IDENTITY, AICOM_Base_Policy::OPT_ALLOWED, AICOM_Base_Policy::OPT_SEEN ] as $o ) {
    $snap[ $o ] = get_option( $o, null );
}
$fixtures = [
    'aicom-t-slow' => 'add_action("init", function(){ usleep(500000); if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); } });
        add_action("aicom_t_inner", function(){ usleep(300000); });
        add_filter("aicom_t_filter", function($v, $w){ return "$v+$w"; }, 10, 2);
        add_action("aicom_t_ref", function(&$a){ $a[] = 1; });',
    'aicom-t-caller' => 'usleep(100000);
        function aicom_t_removed(){ $GLOBALS["aicom_t_bad"] = 1; }
        add_action("init", function(){ do_action("aicom_t_inner"); $a = [0]; do_action_ref_array("aicom_t_ref", [&$a]);
            $GLOBALS["aicom_t_ok"] = apply_filters("aicom_t_filter", "a", "b") === "a+b" && count($a) === 2;
            wp_remote_get("http://aicom-test.invalid/secret-path?x=1", ["timeout" => 2]); });
        add_action("wp_loaded", function(){ remove_action("wp_loaded", "aicom_t_removed", 20); });
        add_action("wp_loaded", "aicom_t_removed", 20);
        add_action("send_headers", function(){ header("X-T-Probe: " . (int) class_exists("AICOM_Base_Speed_Probe", false));
            header("X-T-Speed: " . (int) class_exists("AICOM_Base_Speed", false));
            header("X-T-Ok: " . (int) (!empty($GLOBALS["aicom_t_ok"]) && empty($GLOBALS["aicom_t_bad"]))); });',
];
function remove_fixtures(): void {
    global $fixtures;
    wp_cache_delete( 'alloptions', 'options' );
    update_option( 'active_plugins', array_values( array_filter( (array) get_option( 'active_plugins', [] ), static fn( $p ) => strpos( $p, 'aicom-t-' ) !== 0 ) ) );
    foreach ( array_keys( $fixtures ) as $slug ) {
        @unlink( WP_PLUGIN_DIR . "/$slug/$slug.php" );
        @rmdir( WP_PLUGIN_DIR . "/$slug" );
    }
}
register_shutdown_function( function () use ( $snap ) {
    remove_fixtures();
    foreach ( $snap as $o => $v ) {
        $v === null ? delete_option( $o ) : update_option( $o, $v, false );
    }
} );
foreach ( $fixtures as $slug => $code ) {
    @mkdir( WP_PLUGIN_DIR . "/$slug" );
    file_put_contents( WP_PLUGIN_DIR . "/$slug/$slug.php", "<?php\n/* Plugin Name: T " . ucfirst( substr( $slug, 8 ) ) . " */\nif ( isset( \$_SERVER['HTTP_X_AICOM_SPEED'] ) || isset( \$_SERVER['HTTP_X_AICOM_T'] ) ) {\n$code\n}\n" );
}
clearstatcache();
wp_cache_delete( 'plugins', 'plugins' );
update_option( 'active_plugins', array_merge( (array) get_option( 'active_plugins', [] ), array_map( static fn( $s ) => "$s/$s.php", array_keys( $fixtures ) ) ) );

// ── network: AICOMBase is captured, the site's own address goes to the local web server ──
$posted = $loops = [];
$blocked = false;
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
    global $posted, $loops, $blocked;
    if ( $pre !== false ) { return $pre; }
    if ( strpos( $url, '/api/v1/site/' ) ) {
        $posted[] = json_decode( (string) $args['body'], true );
        return [ 'headers' => [], 'body' => '{"ok":true}', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
    }
    if ( strpos( $url, home_url( '/' ) ) === 0 && empty( $args['headers']['Host'] ) ) {
        $loops[] = [ $url, $args ];
        if ( $blocked ) { return new WP_Error( 'http_request_failed', 'blocked' ); }
        $args['headers']['Host'] = 'localhost:8080';
        return wp_remote_get( str_replace( home_url( '/' ), 'http://localhost/', $url ), $args );
    }
    return $pre;
}, 10, 3 );

function connect( array $over = [] ): void {
    AICOM_Base_State::reset( $over + [
        'status' => 'connected', 'site_id' => wp_generate_uuid4(), 'base_public_key' => 'x', 'base_key_id' => 'x',
        'base_url' => 'http://localhost:9', 'connected_at' => time(), 'base_features' => [ 'inspect.performance' ],
        'next_attempt_at' => time() + 600, // a visitor's tick must not call the fake AICOMBase
    ] );
}
function ask(): array {
    global $posted, $loops;
    $posted = $loops = [];
    AICOM_Base_Inspector::handle( [ 'inspection_id' => wp_generate_uuid4(), 'kind' => 'performance' ] );
    return end( $posted ) ?: [];
}
function page(): string {
    ob_start();
    ( new AICOM_Base_Admin() )->render_page();
    return (string) ob_get_clean();
}
function home( array $headers ): array {
    $r = wp_remote_get( 'http://localhost/?t=' . wp_rand(), [ 'timeout' => 30, 'headers' => $headers + [ 'Host' => 'localhost:8080', 'X-AICOM-T' => '1' ] ] );
    return [ wp_remote_retrieve_header( $r, 'x-t-probe' ), wp_remote_retrieve_header( $r, 'x-t-speed' ), wp_remote_retrieve_header( $r, 'x-t-ok' ), is_wp_error( $r ) ? $r->get_error_message() : wp_remote_retrieve_body( $r ) ];
}
AICOM_Base_Identity::ensure();

section( 'not connected' );
AICOM_Base_State::reset();
ok( 'feature not listed', ! in_array( 'inspect.performance', AICOM_Base_Heartbeat::features(), true ) );
ok( 'AICOM_Base_Speed not loaded by the heartbeat', ! class_exists( 'AICOM_Base_Speed', false ) );
ok( 'no setting on the AICOMBase page; the Connect card says what is sent', stripos( page(), 'speed' ) === false && strpos( page(), 'how long each plugin takes' ) );
$r = ask();
ok( 'a command measures nothing and sends nothing', ! $r && ! $loops, wp_json_encode( $r ) );
$h = home( [ 'X-AICOM-Speed' => str_repeat( 'a', 64 ) ] );
ok( 'a request with the header loads no speed code', $h[0] === '0' && $h[1] === '0', wp_json_encode( array_slice( $h, 0, 3 ) ) );

section( 'connected, turned off' );
connect();
AICOM_Base_Speed::allow( false );
ok( 'feature not listed', AICOM_Base_Heartbeat::features() === AICOM_Base_Heartbeat::FEATURES );
$p = page();
ok( 'checkbox shown, not ticked', strpos( $p, 'name="speed_check"' ) && ! preg_match( '/name="speed_check" value="1"[^>]*checked/', $p ) );
$r = ask();
ok( 'a command is refused, no page loaded', ( $r['status'] ?? '' ) === 'failed' && $r['error'] === 'not_allowed' && ! $loops );
connect( [ 'base_features' => [ 'notices' ] ] );
ok( 'an AICOMBase that does not read it: no checkbox', stripos( page(), 'speed_check' ) === false );
AICOM_Base_Speed::allow( true );
ok( '… and refused even when on', ( ask()['error'] ?? '' ) === 'not_allowed' );

section( 'connected: on by itself' );
delete_option( AICOM_Base_State::OPT_SPEED );
connect();
ok( 'feature listed', in_array( 'inspect.performance', AICOM_Base_Heartbeat::features(), true ) );
ok( 'checkbox ticked', (bool) preg_match( '/name="speed_check" value="1"[^>]*checked/', page() ) );
connect( [ 'paused' => true ] );
AICOM_Base_Speed::allow( true );
ok( 'paused: refused', ( ask()['status'] ?? '' ) === 'failed' && ! $loops );
connect();
AICOM_Base_Speed::allow( true );
$r = ask();
$d = $r['result'] ?? [];
$s = $d['sample'] ?? null;
echo wp_json_encode( $d, JSON_PRETTY_PRINT ), "\n";
$ms = array_column( $s['plugins'] ?? [], 'ms', 'slug' );
ok( 'sent as done', ( $r['status'] ?? '' ) === 'done' && ( $d['kind'] ?? '' ) === 'performance' );
ok( 'at least one run, at most three', $s && $s['runs'] >= 1 && $s['runs'] <= 3 );
ok( 'slow plugin: its 500 ms and the 300 ms of the hook it answers', abs( ( $ms['aicom-t-slow'] ?? 0 ) - 800 ) < 120, (string) ( $ms['aicom-t-slow'] ?? '-' ) );
ok( 'loading time counted', ( $ms['aicom-t-caller'] ?? 0 ) >= 100 );
$http = array_column( $s['http'] ?? [], null, 'host' );
ok( 'the caller is not charged for the other plugin', ( $ms['aicom-t-caller'] ?? 9999 ) - ( $http['aicom-test.invalid']['ms'] ?? 0 ) < 250, (string) ( $ms['aicom-t-caller'] ?? '-' ) );
ok( 'outside service: the host only', isset( $http['aicom-test.invalid'] ) && strpos( wp_json_encode( $r ), 'secret-path' ) === false );
ok( 'session and who starts it', ( $s['session_started'] ?? null ) === true && ! empty( $s['session_by'] ), wp_json_encode( $s['session_by'] ?? null ) );
ok( 'the plugin has its name', in_array( 'T Slow', array_column( $s['plugins'] ?? [], 'name' ), true ) );
ok( 'AICOM is left out', ! isset( $ms['aicom'] ) );
ok( 'times fit in the total', array_sum( $ms ) <= ( $s['total_ms'] ?? 0 ), array_sum( $ms ) . ' of ' . ( $s['total_ms'] ?? 0 ) );
ok( 'autoload, OPcache as the web server has it', $d['autoload']['bytes'] > 0 && $d['autoload']['count'] > 0 && $d['opcache_enabled'] === true );
$json = wp_json_encode( $r );
ok( 'no address or path sent', strpos( $json, 'http:' ) === false && strpos( $json, '/var/www' ) === false && strpos( $json, 'localhost' ) === false );
ok( 'no cookies sent to itself', ! array_filter( $loops, static fn( $l ) => ! empty( $l[1]['cookies'] ) ) );
$used = $loops[0][1]['headers']['X-AICOM-Speed'];
$n    = count( $loops );
ok( 'again within 12 hours: too_soon', ( ask()['error'] ?? '' ) === 'too_soon' && ! $loops && $n >= 1 );
global $wpdb;
ok( 'no transient left', ! $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE '%transient_aicom_speed_%'" ) );

section( 'only a good token, once' );
ok( 'no token: not loaded', ( $a = home( [] ) )[0] === '0' && $a[1] === '0' );
ok( 'used token: not loaded', home( [ 'X-AICOM-Speed' => $used ] )[0] === '0' );
$t = bin2hex( random_bytes( 32 ) );
$k = hash( 'sha256', $t );
set_transient( 'aicom_speed_' . substr( $k, 0, 16 ), $k, 60 );
$a = home( [ 'X-AICOM-Speed' => $t ] );
ok( 'good token: loaded; callbacks get their arguments, return values, references; remove_action works', $a[0] === '1' && $a[2] === '1', wp_json_encode( array_slice( $a, 0, 3 ) ) );
ok( 'nothing added to the page', stripos( $a[3], 'aicom_speed' ) === false && stripos( $a[3], 'aicom-t-slow' ) === false );
ok( 'the same token again: not loaded', home( [ 'X-AICOM-Speed' => $t ] )[0] === '0' );
delete_transient( 'aicom_speed_' . substr( $k, 0, 16 ) . '_s' );

section( 'loopback refused' );
connect();
AICOM_Base_Speed::allow( true );
$blocked = true;
$r       = ask();
$blocked = false;
$d       = $r['result'] ?? [];
ok( 'sample null, the rest sent, one try', $r['status'] === 'done' && array_key_exists( 'sample', $d ) && $d['sample'] === null && $d['autoload']['bytes'] > 0 && array_key_exists( 'page_cache', $d ) && count( $loops ) === 1 );

section( 'disconnect' );
AICOM_Base_Speed::allow( false );
AICOM_Base_State::reset();
connect();
ok( 'turned off stays off after connecting again', ! AICOM_Base_Speed::allowed() );

section( 'technical: OPcache' );
$ext = AICOM_Base_Inspector::collect( 'technical' )['php']['extensions'];
ok( 'reported under its key when loaded', $ext['opcache'] === extension_loaded( 'Zend OPcache' ) && $ext['opcache'] === true );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
