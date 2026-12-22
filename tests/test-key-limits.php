<?php
/**
 * What a key can do with one permission: the ordinary use works, and nothing beyond it.
 * Run: docker compose exec -T wp php -d opcache.jit=0 -d memory_limit=1024M /aicom-tests/test-key-limits.php --allow-root
 */
if ( PHP_SAPI !== 'cli' ) { exit; } // never from the web
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '203.0.113.77';
require_once '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$pass = $fail = 0;
$keys = $posts = $users = [];
$tag  = 'aicomt' . wp_rand( 1000, 9999 );

function ok( string $label, bool $cond, $detail = '' ): void {
    global $pass, $fail;
    $cond ? $pass++ : $fail++;
    echo $cond ? "  [PASS] $label\n" : "  [FAIL] $label → " . substr( is_string( $detail ) ? $detail : wp_json_encode( $detail ), 0, 400 ) . "\n";
}
function as_key( array $scopes ): void {
    global $keys;
    $k = AICOM_Auth::create_key( 'Key limits test', $scopes );
    $keys[] = (int) $k['id'];
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $k['plain_key'];
    tool( 'session.open', [ 'name' => 'Key limits', 'description' => 'Check what one permission reaches' ] );
}
function tool( string $name, array $args ): array {
    $r = AICOM_Tool_Router::dispatch( wp_json_encode( [ 'jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => [ 'name' => $name, 'arguments' => $args ], 'id' => 1 ] ), '2025-06-18' );
    return $r['result']['structuredContent'] ?? $r['result'] ?? $r;
}
function code( array $r ): string { return (string) ( $r['error']['data']['code'] ?? $r['error']['code'] ?? '' ); }
function mkuser( string $role ): int {
    global $users, $tag;
    $id = wp_insert_user( [ 'user_login' => $tag . count( $users ), 'user_email' => $tag . count( $users ) . '@example.org', 'user_pass' => wp_generate_password(), 'role' => $role ] );
    $users[] = $id;
    return $id;
}
function meta( int $id, string $key ) { wp_cache_delete( $id, 'post_meta' ); return get_post_meta( $id, $key, true ); }

echo "\n== WooCommerce settings ==\n";
if ( AICOM_Module_Detector::is_woocommerce_active() ) {
    as_key( [ 'read.woocommerce' ] );
    $r = tool( 'wc.settings.get', [ 'key' => 'woocommerce_currency' ] );
    ok( 'get reads the currency', ( $r['value'] ?? null ) === get_option( 'woocommerce_currency' ), $r );
    foreach ( [ 'admin_email', 'woocommerce_bacs_settings', 'woocommerce_stripe_settings', 'aicom_db_version' ] as $o ) {
        ok( "get refuses $o", code( $r = tool( 'wc.settings.get', [ 'key' => $o ] ) ) === 'DENIED_SETTING', $r );
    }
    as_key( [ 'manage.woocommerce.settings' ] );
    $city = get_option( 'woocommerce_store_city' );
    $r    = tool( 'wc.settings.set', [ 'key' => 'woocommerce_store_city', 'value' => 'Test City', 'confirm' => true ] );
    ok( 'set changes the city', get_option( 'woocommerce_store_city' ) === 'Test City', $r );
    update_option( 'woocommerce_store_city', $city );
    $before = get_option( 'default_role' );
    ok( 'set refuses default_role', code( $r = tool( 'wc.settings.set', [ 'key' => 'default_role', 'value' => 'editor', 'confirm' => true ] ) ) === 'DENIED_SETTING' && get_option( 'default_role' ) === $before, $r );
} else {
    echo "  WooCommerce is not active: skipped\n";
}

echo "\n== Users ==\n";
$admin = mkuser( 'administrator' );
$sub   = mkuser( 'subscriber' );
as_key( [ 'manage.users' ] );
$r       = tool( 'wp.users.create', [ 'user_login' => $tag . 'new', 'user_email' => $tag . 'new@example.org', 'role' => 'author' ] );
$users[] = (int) ( $r['id'] ?? 0 );
ok( 'creates an author', isset( $r['id'] ) && get_userdata( $r['id'] )->roles === [ 'author' ], $r );
$r = tool( 'wp.users.update', [ 'id' => $sub, 'first_name' => 'Ana' ] );
ok( 'updates a subscriber', get_user_meta( $sub, 'first_name', true ) === 'Ana', $r );
$r = tool( 'wp.users.set_role', [ 'id' => $sub, 'role' => 'contributor', 'confirm' => true ] );
ok( 'makes a subscriber a contributor', get_userdata( $sub )->roles === [ 'contributor' ], $r );
$r = tool( 'wp.users.create', [ 'user_login' => $tag . 'adm', 'user_email' => $tag . 'adm@example.org', 'role' => 'administrator', 'confirm' => true ] );
ok( 'cannot create an administrator', code( $r ) === 'DENIED_SCOPE' && ! username_exists( $tag . 'adm' ), $r );
$mail = get_userdata( $admin )->user_email;
$r    = tool( 'wp.users.update', [ 'id' => $admin, 'user_email' => 'other@example.org', 'confirm' => true ] );
clean_user_cache( $admin );
ok( "cannot change an administrator's email", code( $r ) === 'DENIED_SCOPE' && get_userdata( $admin )->user_email === $mail, $r );
foreach ( [ 'set_role', 'add_role' ] as $t ) {
    $r = tool( "wp.users.$t", [ 'id' => $sub, 'role' => 'administrator', 'confirm' => true ] );
    clean_user_cache( $sub );
    ok( "$t cannot give administrator", code( $r ) === 'DENIED_SCOPE' && ! in_array( 'administrator', get_userdata( $sub )->roles, true ), $r );
}
ok( 'remove_role cannot take administrator', code( $r = tool( 'wp.users.remove_role', [ 'id' => $admin, 'role' => 'administrator', 'confirm' => true ] ) ) === 'DENIED_SCOPE', $r );
ok( 'add_role refuses a role that does not exist', code( $r = tool( 'wp.users.add_role', [ 'id' => $sub, 'role' => 'manage_options' ] ) ) === 'INVALID_ROLE', $r );
as_key( [ 'delete.users' ] );
ok( 'delete.users cannot delete an administrator', code( $r = tool( 'wp.users.delete', [ 'id' => $admin, 'confirm' => true ] ) ) === 'DENIED_SCOPE' && get_userdata( $admin ), $r );
as_key( [ 'manage.users', 'manage.roles' ] );
ok( 'with manage.roles: asks for confirm', code( $r = tool( 'wp.users.update', [ 'id' => $admin, 'first_name' => 'Dan' ] ) ) === 'CONFIRM_REQUIRED', $r );
$r = tool( 'wp.users.update', [ 'id' => $admin, 'first_name' => 'Dan', 'confirm' => true ] );
ok( '... and then changes the administrator', get_user_meta( $admin, 'first_name', true ) === 'Dan', $r );

echo "\n== HTML in Elementor and custom fields ==\n";
$bad  = '<p onclick="x()">Hi <strong>all</strong></p><script>x()</script><iframe src="https://example.org"></iframe>';
$page = $posts[] = wp_insert_post( [ 'post_type' => 'page', 'post_title' => $tag, 'post_status' => 'draft' ] );
$tree = [ [ 'id' => 'a1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => 'Old', 'link' => [ 'url' => 'https://example.org' ] ], 'elements' => [] ],
    [ 'id' => 'b2', 'elType' => 'widget', 'widgetType' => 'html', 'settings' => [ 'html' => '<script>own()</script>' ], 'elements' => [] ] ];
$put  = static function () use ( $page, $tree ) { update_post_meta( $page, '_elementor_data', wp_slash( wp_json_encode( $tree ) ) ); update_post_meta( $page, '_elementor_edit_mode', 'builder' ); };
$el   = static fn( int $i ) => json_decode( meta( $page, '_elementor_data' ), true )[ $i ]['settings'];
$put();
if ( AICOM_Module_Detector::is_elementor_active() ) {
    as_key( [ 'read.wp', 'manage.elementor' ] );
    $r = tool( 'elementor.widget.update_field', [ 'post_id' => $page, 'widget_id' => 'a1', 'field' => 'editor', 'value' => '<p class="x">A &amp; B <a href="https://example.org">link</a></p>' ] );
    ok( 'update_field writes ordinary HTML as it is, without a notice', $el( 0 )['editor'] === '<p class="x">A &amp; B <a href="https://example.org">link</a></p>' && empty( $r['notices'] ), $r );
    $r = tool( 'elementor.widget.update_field', [ 'post_id' => $page, 'widget_id' => 'a1', 'field' => 'editor', 'value' => $bad ] );
    ok( 'update_field keeps the text, drops the script, and says so', strpos( $el( 0 )['editor'], '<strong>all</strong>' ) && ! preg_match( '/<script|<iframe|onclick/', $el( 0 )['editor'] ) && ( $r['notices'][0]['code'] ?? '' ) === 'html_filtered', $r );
    $r = tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $page, 'updates' => [ [ 'widget_id' => 'a1', 'field' => 'editor', 'text' => $bad . '2' ] ] ] );
    ok( 'bulk_update_texts too', ! preg_match( '/<script|<iframe|onclick/', $el( 0 )['editor'] ) && in_array( 'html_filtered', array_column( $r['notices'] ?? [], 'code' ), true ), $r );
    tool( 'elementor.widget.update_field', [ 'post_id' => $page, 'widget_id' => 'a1', 'field' => 'link', 'value' => [ 'url' => "java\tscript:alert(1)" ] ] );
    ok( 'no javascript: address', $el( 0 )['link']['url'] === '', $el( 0 ) );
    tool( 'elementor.widget.update_field', [ 'post_id' => $page, 'widget_id' => 'a1', 'field' => 'editor', 'value' => 'JavaScript: a guide, 1 < 2' ] );
    ok( '"JavaScript: a guide" is only text', strpos( $el( 0 )['editor'], 'JavaScript: a guide' ) === 0, $el( 0 ) );
    ok( "the page's own script widget is untouched", $el( 1 )['html'] === '<script>own()</script>', $el( 1 ) );
    if ( ! is_multisite() && ! ( defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML ) ) {
        as_key( [ 'read.wp', 'manage.elementor', AICOM_Html::SCOPE ] );
        tool( 'elementor.widget.update_field', [ 'post_id' => $page, 'widget_id' => 'a1', 'field' => 'editor', 'value' => $bad ] );
        ok( 'with the extra permission the script stays', $el( 0 )['editor'] === $bad, $el( 0 ) );
    }
} else {
    echo "  Elementor is not active: only custom fields\n";
}
$put();
as_key( [ 'manage.meta' ] );
$new                          = $tree;
$new[0]['settings']['editor'] = $bad;
$r = tool( 'wp.meta.set', [ 'post_id' => $page, 'meta_key' => '_elementor_data', 'meta_value' => wp_json_encode( $new ) ] );
ok( 'meta.set of _elementor_data: the new script goes, the old one stays', ! preg_match( '/<script|<iframe|onclick/', $el( 0 )['editor'] ) && $el( 1 )['html'] === '<script>own()</script>' && ! empty( $r['notices'] ) && ( $r['verified'] ?? false ), $r );
tool( 'wp.meta.set_many', [ 'post_id' => $page, 'meta' => [ 'aicomt_a' => $bad, 'aicomt_b' => [ 'x' => [ $bad ] ], 'aicomt_c' => 'A & B "q" \\ 5' ] ] );
ok( 'set_many: texts and lists cleaned', ! preg_match( '/<script|<iframe|onclick/', meta( $page, 'aicomt_a' ) . meta( $page, 'aicomt_b' )['x'][0] ), get_post_meta( $page ) );
ok( '... an ordinary value is stored as it is', meta( $page, 'aicomt_c' ) === 'A & B "q" \\ 5', meta( $page, 'aicomt_c' ) );

echo "\n== Post types ==\n";
as_key( [ 'write.wp.posts' ] );
$name = get_option( 'blogname' );
foreach ( [ 'post', 'page' ] as $t ) {
    $r       = tool( 'wp.posts.create', [ 'post_type' => $t, 'post_title' => $tag ] );
    $posts[] = (int) ( $r['id'] ?? 0 );
    ok( "creates a $t", ! empty( $r['id'] ), $r );
}
foreach ( [ 'customize_changeset', 'custom_css', 'wp_template', 'wp_template_part', 'wp_global_styles', 'nav_menu_item', 'no_such_type' ] as $t ) {
    $r = tool( 'wp.posts.create', [ 'post_type' => $t, 'post_title' => $tag, 'post_status' => 'publish', 'post_content' => '{"blogname":{"value":"Changed","type":"option","user_id":1}}' ] );
    ok( "refuses $t", code( $r ) === 'DENIED_POST_TYPE', $r );
}
$css = $posts[] = wp_insert_post( [ 'post_type' => 'custom_css', 'post_title' => $tag, 'post_content' => 'a{}', 'post_status' => 'draft' ] );
ok( 'update refuses them too', code( $r = tool( 'wp.posts.update', [ 'id' => $css, 'post_content' => 'b{}' ] ) ) === 'DENIED_POST_TYPE', $r );
ok( 'the site name is unchanged', get_option( 'blogname' ) === $name );

echo "\n== Batches and refused requests ==\n";
$logs  = $wpdb->prefix . 'aicom_logs';
$count = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $logs WHERE remote_ip = '203.0.113.77' AND api_key_id IS NULL" );
$item  = static fn( int $i ): array => [ 'jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => $i ];
$send  = static fn( array $b ): array => AICOM_Tool_Router::dispatch( wp_json_encode( $b ), '2025-06-18' );
$clear = static function () { foreach ( [ 'auth_failed', 'rate_limited', 'blocked_soft_lock', 'blocked_hard_lock' ] as $s ) { delete_transient( 'aicom_anon_' . md5( '203.0.113.77|' . $s ) ); } };
$r = $send( [ $item( 1 ), $item( 2 ) ] );
ok( 'a batch with a key works', count( $r ) === 2 && isset( $r[1]['result'] ), $r );
ok( 'more than 20 are refused', code( $r = $send( array_map( $item, range( 1, 21 ) ) ) ) === 'INVALID_REQUEST', $r );
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer aicom_00000000_' . str_repeat( '0', 40 );
$clear();
$r = $send( array_map( $item, range( 1, 20 ) ) );
ok( 'a batch with a wrong key stops at the first', count( $r ) === 1 && $count() === 1, $r );
unset( $_SERVER['HTTP_AUTHORIZATION'] );
$clear();
$n = $count();
$r = $send( array_map( $item, range( 1, 20 ) ) );
ok( 'a batch without a key: one answer, one log row', code( $r ) === 'AUTH_FAILED' && $count() === $n + 1, $r );
for ( $i = 0; $i < 10; $i++ ) { $r = tool( 'wp.posts.list', [ 'search' => 'secret-text' ] ); }
ok( 'ten more: refused, no new row', code( $r ) === 'AUTH_FAILED' && $count() === $n + 1, $count() );
ok( 'nothing they sent is kept', ! $wpdb->get_var( "SELECT 1 FROM $logs WHERE remote_ip = '203.0.113.77' AND api_key_id IS NULL AND params_json IS NOT NULL LIMIT 1" ) );
$soft = static fn() => 1;
add_filter( 'pre_option_aicom_soft_lock', $soft );
$n = $count();
tool( 'wp.posts.create', [ 'post_title' => 'secret-text' ] );
tool( 'wp.posts.create', [ 'post_title' => 'secret-text' ] );
remove_filter( 'pre_option_aicom_soft_lock', $soft );
ok( 'under a lock: one row, without what they sent', $count() === $n + 1 && ! $wpdb->get_var( "SELECT 1 FROM $logs WHERE remote_ip = '203.0.113.77' AND api_key_id IS NULL AND params_json IS NOT NULL LIMIT 1" ), $count() - $n );
// The cleanup works on a copy of the table: the real one has rows this test did not make.
$copy = $wpdb->prefix . 'aicom_logs_t';
$wpdb->query( "DROP TABLE IF EXISTS $copy" );
$wpdb->query( "CREATE TABLE $copy LIKE $logs" );
$prop = new ReflectionProperty( 'AICOM_Audit_Logger', 'table' );
$prop->setAccessible( true );
$real = $prop->getValue();
$prop->setValue( null, $copy );
$ins = static function ( int $days, ?int $key, string $status ) use ( $wpdb, $copy ): int {
    $wpdb->insert( $copy, [ 'request_id' => wp_generate_uuid4(), 'remote_ip' => '203.0.113.77', 'tool_name' => 'x', 'module' => 'x', 'status' => $status, 'http_status' => 200, 'api_key_id' => $key, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ] );
    return (int) $wpdb->insert_id;
};
$gone = [ $ins( 181, 1, 'success' ), $ins( 31, null, 'auth_failed' ) ];
$stay = [ $ins( 179, 1, 'success' ), $ins( 31, 1, 'auth_failed' ), $ins( 29, null, 'auth_failed' ) ];
$ids  = static fn(): array => array_map( 'intval', $wpdb->get_col( "SELECT id FROM $copy ORDER BY id" ) );
add_filter( 'aicom_log_retention_days', '__return_zero' );
AICOM_Audit_Logger::cleanup();
ok( 'retention 0 keeps every row', count( $ids() ) === 5, $ids() );
remove_filter( 'aicom_log_retention_days', '__return_zero' );
AICOM_Audit_Logger::cleanup();
ok( 'cleanup: only rows past 180 days, or 30 without a key', $ids() === $stay, $ids() );
$prop->setValue( null, $real );
$wpdb->query( "DROP TABLE $copy" );
ok( 'the daily job runs it', has_action( 'aicom_cleanup_backups', [ 'AICOM_Audit_Logger', 'cleanup' ] ) !== false );

// Leave nothing behind.
foreach ( array_filter( $posts ) as $id ) { wp_delete_post( $id, true ); }
foreach ( array_filter( $users ) as $id ) { wp_delete_user( $id ); }
$in = implode( ',', $keys );
$wpdb->query( "DELETE FROM {$wpdb->prefix}aicom_sessions WHERE api_key_id IN ($in)" );
$wpdb->query( "DELETE FROM {$wpdb->prefix}aicom_backups WHERE api_key_id IN ($in)" );
$wpdb->query( "DELETE FROM {$wpdb->prefix}aicom_api_keys WHERE id IN ($in)" );
$wpdb->query( "DELETE FROM $logs WHERE remote_ip = '203.0.113.77'" );
AICOM_Tool_Router::clear_rate_limit( '203.0.113.77' );
$clear();
echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
