<?php
/**
 * Test: "where else is this text?" (AICOMBase brief "Elementor texts inside lists", part 2, 2026-12-05).
 *
 * site.find_text finds a text where the site keeps it — Elementor widgets (inside lists too), post content, titles,
 * menu items, widgets, the site title and tagline — and a text change says where the old text still appears
 * (text.still_elsewhere). A change visitors see purges its cached pages.
 * Run: docker compose exec -T wp php wp-content/plugins/aicom/tests/test-find-text.php
 */
if ( PHP_SAPI !== 'cli' ) { exit; } // never from the web

define( 'DOING_AJAX', true );
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require_once '/var/www/html/wp-load.php';
wp_set_current_user( 1 );

global $wpdb;
$pass = 0;
$fail = 0;

function ok( string $label, bool $cond, string $detail = '' ): void {
    global $pass, $fail;
    if ( $cond ) { echo "  ✓ $label\n"; $pass++; } else { echo "  ✗ $label" . ( $detail ? " → $detail" : '' ) . "\n"; $fail++; }
}
function tool( string $name, array $args ): array {
    $r = AICOM_Tool_Router::dispatch( json_encode( [ 'jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => [ 'name' => $name, 'arguments' => $args ], 'id' => 1 ] ), '2025-06-18' );
    return $r['result']['structuredContent'] ?? $r['result'] ?? $r;
}
function as_key( array $key ): void {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $key['plain_key'];
}
function of( array $r, string $where ): array {
    return array_values( array_filter( (array) ( $r['items'] ?? [] ), static fn( $i ) => $i['where'] === $where ) );
}
/** A notice's text and items in one string. */
function said( array $r, string $code ): string {
    $out = '';
    foreach ( (array) ( $r['notices'] ?? [] ) as $n ) {
        if ( ( $n['code'] ?? '' ) === $code ) {
            $out .= $n['text'] . ' | ' . implode( ' | ', (array) ( $n['items'] ?? [] ) ) . "\n";
        }
    }
    return $out;
}
function elementor_page( string $title, string $status, array $settings_by_widget ): int {
    $id       = wp_insert_post( [ 'post_type' => 'page', 'post_title' => $title, 'post_status' => $status, 'post_content' => 'Fallback copy' ] );
    $elements = [];
    foreach ( $settings_by_widget as $wid => [ $type, $settings ] ) {
        $elements[] = [ 'id' => $wid, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => [] ];
    }
    update_post_meta( $id, '_elementor_edit_mode', 'builder' );
    update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( [ [ 'id' => 'c' . $id, 'elType' => 'container', 'settings' => [], 'elements' => $elements ] ] ) ) );
    return $id;
}

// Page caches: a stand-in for WP Rocket, which says what it was asked to purge.
$purged = [];
if ( ! function_exists( 'rocket_clean_domain' ) ) {
    function rocket_clean_domain() { global $purged; $purged[] = 'all'; }
    function rocket_clean_post( $id ) { global $purged; $purged[] = (int) $id; }
}

if ( ! AICOM_Module_Detector::is_elementor_active() ) {
    echo "Elementor is not active — nothing to test.\n";
    exit( 1 );
}

$all_key  = AICOM_Auth::create_key( 'Find Text Test', [ 'read.wp', 'write.wp.posts', 'manage.elementor', 'manage.menus', 'manage.wordpress.settings' ] );
$wp_key   = AICOM_Auth::create_key( 'Find Text Test (no Elementor)', [ 'read.wp' ] );
$keys     = [ $all_key, $wp_key ];
$m        = 'Zq' . wp_rand( 10000, 99999 ); // this run's own words, so the shared database's content doesn't answer
$num      = wp_rand( 10000, 99999 );
$old_tag  = get_option( 'blogdescription' );
$old_sb   = get_option( 'sidebars_widgets' );
$old_wt   = get_option( 'widget_text' );
$made     = [];

$contact = $made[] = elementor_page( "Contact $m", 'publish', [
    'l1' . $num => [ 'icon-list', [ 'icon_list' => [
        [ 'text' => "Sediul central: Str. $m nr.$num, Iași, etaj 2", 'selected_icon' => [ 'value' => 'fas fa-map', 'library' => 'fa-solid' ], 'link' => [ 'url' => "https://maps.example.com/?q=$num" ], '_id' => 'it11it1' ],
        [ 'text' => '0722 111 222', '_id' => 'it22it2' ],
    ] ] ],
    'x1' . $num => [ 'acme-card', [ 'acme_slot' => "ref-$m-$num" ] ], // a widget nobody knows, a field that doesn't read as text
] );
$home    = $made[] = wp_insert_post( [ 'post_type' => 'page', 'post_title' => "Home $m", 'post_status' => 'publish', 'post_content' => "<p>Adresa:&nbsp;Str. $m\n nr.$num, Iași</p><p>Old$m Co &amp; Partners</p><p>Tag$m line</p>" ] );
$draft   = $made[] = wp_insert_post( [ 'post_type' => 'page', 'post_title' => "Draft Str. $m nr.$num, Iași", 'post_status' => 'draft' ] );
$trashed = $made[] = wp_insert_post( [ 'post_type' => 'page', 'post_title' => "Trashed Str. $m nr.$num, Iași", 'post_status' => 'publish' ] );
wp_trash_post( $trashed );
$header  = $made[] = elementor_page( "Header $m", 'publish', [ 'hd' . $num => [ 'heading', [ 'title' => "Sună: $m 0722" ] ] ] );
set_post_type( $header, 'elementor_library' );
update_post_meta( $header, '_elementor_template_type', 'header' );
wp_save_post_revision( $home ); // a revision has the same text: never listed
$menu    = wp_create_nav_menu( "Menu $m" );
$item    = wp_update_nav_menu_item( $menu, 0, [ 'menu-item-title' => "Old$m Co & Partners", 'menu-item-url' => 'https://example.com/', 'menu-item-status' => 'publish', 'menu-item-type' => 'custom' ] );
$wt      = (array) $old_wt;
$wt[990001] = [ 'title' => "Program $m", 'text' => "<p>Str. $m<br>nr.$num, Iași</p>", 'filter' => true, 'visual' => true ];
update_option( 'widget_text', $wt );
$sb      = (array) $old_sb;
$sb['aicom-test-sidebar'] = [ 'text-990001' ];
update_option( 'sidebars_widgets', $sb );
update_option( 'blogdescription', "Tag$m line" );

as_key( $all_key );
echo "\n══ site.find_text ══\n";
$r  = tool( 'site.find_text', [ 'text' => "STR. $m   NR.$num" ] );
$el = of( $r, 'elementor' );
ok( 'an Elementor list item, with what it takes to change it', count( $el ) === 1 && $el[0]['post_id'] === $contact && $el[0]['widget_id'] === "l1$num" && $el[0]['field'] === 'icon_list.0.text'
    && $el[0]['item_id'] === 'it11it1' && $el[0]['widget_type'] === 'icon-list' && $el[0]['status'] === 'publish' && $el[0]['post_type'] === 'page' && $el[0]['text'] === "Sediul central: Str. $m nr.$num, Iași, etaj 2", wp_json_encode( $r ) );
$pc = of( $r, 'post_content' );
ok( 'post content: &nbsp; and a line break are whitespace, case doesn\'t matter, HTML left out', count( $pc ) === 1 && $pc[0]['post_id'] === $home && ( $pc[0]['partial'] ?? false ) === true, wp_json_encode( $pc ) );
ok( 'not the Elementor page\'s fallback post_content', ! array_filter( $pc, static fn( $i ) => $i['post_id'] === $contact ) );
$ids = array_column( (array) $r['items'], 'post_id' );
ok( 'a draft, as status draft', (bool) array_filter( of( $r, 'post_title' ), static fn( $i ) => $i['post_id'] === $draft && $i['status'] === 'draft' ), wp_json_encode( of( $r, 'post_title' ) ) );
ok( 'never the trash, nor a revision', ! in_array( $trashed, $ids, true ) && ! array_filter( (array) $r['items'], static fn( $i ) => ( $i['post_type'] ?? '' ) === 'revision' ) );
$w = of( $r, 'widget' );
ok( 'a widget\'s text', count( $w ) === 1 && $w[0]['widget_id'] === 'text-990001' && $w[0]['sidebar'] === 'aicom-test-sidebar' && $w[0]['field'] === 'text', wp_json_encode( $w ) );
ok( 'count and truncated', $r['count'] === count( $r['items'] ) && $r['truncated'] === false );

$r = tool( 'site.find_text', [ 'text' => "old$m co &amp; partners" ] );
$mi = of( $r, 'menu_item' );
ok( 'a menu item: & and &amp; are the same', count( $mi ) === 1 && $mi[0]['menu_id'] === $menu && $mi[0]['item_id'] === $item && $mi[0]['field'] === 'title' && $mi[0]['menu_name'] === "Menu $m", wp_json_encode( $r ) );
$r = tool( 'site.find_text', [ 'text' => "Tag$m" ] );
ok( 'the tagline', (bool) array_filter( of( $r, 'site' ), static fn( $i ) => $i['field'] === 'blogdescription' ), wp_json_encode( $r ) );
$r = tool( 'site.find_text', [ 'text' => "$m 0722" ] );
$h = of( $r, 'elementor' );
ok( 'an Elementor header template, with its type', count( $h ) === 1 && $h[0]['post_id'] === $header && ( $h[0]['template_type'] ?? '' ) === 'header' && $h[0]['post_type'] === 'elementor_library', wp_json_encode( $r ) );
$r = tool( 'site.find_text', [ 'text' => "ref-$m-$num" ] );
ok( 'any field of a widget nobody knows (get_texts lists only what reads as text)', ( of( $r, 'elementor' )[0]['field'] ?? '' ) === 'acme_slot', wp_json_encode( $r ) );
$r = tool( 'site.find_text', [ 'text' => $m, 'limit' => 2 ] );
ok( 'limit, and truncated when there is more', $r['count'] === 2 && $r['truncated'] === true, wp_json_encode( [ $r['count'] ?? null, $r['truncated'] ?? null ] ) );
$r = tool( 'site.find_text', [ 'text' => "%$m%" ] );
ok( '% and _ are only characters, not patterns', ( $r['count'] ?? -1 ) === 0, wp_json_encode( $r ) );
$r = tool( 'site.find_text', [ 'text' => ' ab ' ] );
ok( 'fewer than 3 characters: refused', ! empty( $r['isError'] ), wp_json_encode( $r ) );
$long = str_repeat( 'Lorem ipsum dolor sit amet. ', 20 ) . "Mid$m point. " . str_repeat( 'Consectetur adipiscing elit. ', 20 );
$made[] = wp_insert_post( [ 'post_type' => 'post', 'post_title' => 'Long', 'post_status' => 'publish', 'post_content' => $long ] );
$r = tool( 'site.find_text', [ 'text' => "Mid$m" ] );
$s = of( $r, 'post_content' )[0]['text'] ?? '';
ok( 'a snippet of at most 160 characters around the match, … where cut', mb_strlen( $s ) <= 160 && strpos( $s, "Mid$m point" ) !== false && mb_substr( $s, 0, 1 ) === '…' && mb_substr( $s, -1 ) === '…', $s );

as_key( $wp_key );
$r = tool( 'site.find_text', [ 'text' => "Str. $m nr.$num" ] );
ok( 'without read.elementor: no Elementor places, and it says so', ! of( $r, 'elementor' ) && of( $r, 'post_content' ) && strpos( (string) ( $r['not_searched'] ?? '' ), 'read.elementor' ) !== false, wp_json_encode( $r ) );
ok( 'heartbeat announces site.find_text', in_array( 'site.find_text', AICOM_Base_Heartbeat::FEATURES, true ) );

echo "\n══ After a text change: where the old text still appears ══\n";
as_key( $all_key );
$sid    = (int) ( tool( 'session.open', [ 'name' => 'Still elsewhere', 'description' => 'Change texts, see where the old ones still are' ] )['session_id'] ?? 0 );
$purged = [];
$r      = tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $contact, 'updates' => [ [ 'widget_id' => "l1$num", 'field' => 'icon_list.0.text', 'text' => "Sediul central: Str. $m nr. 117, Iași, etaj 2" ] ] ] );
$n      = said( $r, 'text.still_elsewhere' );
ok( 'Elementor: the changed word with its neighbours, “M nr.N, Iași”, still appears — Home\'s content, the draft\'s title, the widget', strpos( $n, "“{$m} nr.{$num}, Iași” still appears in" ) !== false && strpos( $n, "Home $m (page $home), content" ) !== false
    && strpos( $n, "(page $draft, draft), title" ) !== false && strpos( $n, 'widget text-990001 in sidebar aicom-test-sidebar' ) !== false, $n . wp_json_encode( $r['notices'] ?? null ) );
ok( '... not the place just changed, not the trash', strpos( $n, "(page $contact)" ) === false && strpos( $n, "Trashed $m" ) === false, $n );
ok( '... and the page\'s cache is purged, that page only', ( $r['cache_purged'] ?? null ) === [ 'WP Rocket' ] && $purged === [ $contact ], wp_json_encode( [ $r['cache_purged'] ?? null, $purged ] ) );
ok( '... undo still complete', ( $r['undo']['complete'] ?? null ) === true, wp_json_encode( $r['undo'] ?? null ) );

$purged = [];
$r = tool( 'wp.posts.update', [ 'id' => $home, 'post_content' => "<p>Adresa: Str. $m nr. 117, Iași</p><p>Old$m Co &amp; Partners</p><p>Tag$m line</p>" ] );
$n = said( $r, 'text.still_elsewhere' );
ok( 'wp.posts.update: the same phrase still in the draft\'s title and the widget', strpos( $n, "“{$m} nr.{$num}, Iași” still appears in" ) !== false && strpos( $n, "(page $draft, draft), title" ) !== false && strpos( $n, "(page $home)" ) === false, $n );
ok( '... cache of that page purged', $purged === [ $home ], wp_json_encode( $purged ) );

$purged = [];
$r = tool( 'wp.menus.items.update', [ 'menu_id' => $menu, 'item_id' => $item, 'title' => "New$m Co & Partners" ] );
$n = said( $r, 'text.still_elsewhere' );
ok( 'wp.menus.items.update: the whole old label still on Home', strpos( $n, "“Old{$m} Co & Partners” still appears in 1 other place: Home $m (page $home), content." ) !== false, $n . wp_json_encode( $r ) );
ok( '... a menu is on every page: the whole cache', $purged === [ 'all' ] && ( $r['cache_purged'] ?? null ) === [ 'WP Rocket' ], wp_json_encode( $purged ) );

$purged = [];
$r = tool( 'wp.options.set', [ 'option_name' => 'blogdescription', 'option_value' => 'Slogan line', 'confirm' => true ] );
$n = said( $r, 'text.still_elsewhere' );
ok( 'wp.options.set blogdescription: the whole old tagline still on Home', strpos( $n, "“Tag{$m} line” still appears in 1 other place: Home $m (page $home), content." ) !== false, $n . wp_json_encode( $r ) );
ok( '... the whole cache', $purged === [ 'all' ] );

$purged = [];
$r = tool( 'elementor.widget.update_field', [ 'post_id' => $header, 'widget_id' => "hd$num", 'field' => 'title', 'value' => "Sună: $m 0733" ] );
ok( 'a header template is on every page: the whole cache', $purged === [ 'all' ], wp_json_encode( $purged ) );
$purged = [];
$r = tool( 'wp.posts.update', [ 'id' => $draft, 'post_title' => "Draft Str. $m nr. 117" ] );
ok( 'a draft: nothing to purge', $purged === [] && ! isset( $r['cache_purged'] ), wp_json_encode( $purged ) );
$r = tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $contact, 'dry_run' => true, 'updates' => [ [ 'widget_id' => "l1$num", 'field' => 'icon_list.1.text', 'text' => '0' ] ] ] );
ok( 'a dry run: no purge, no notice', $purged === [] && ! isset( $r['notices'] ) && ! isset( $r['cache_purged'] ), wp_json_encode( $r ) );
$r = tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $contact, 'updates' => [ [ 'widget_id' => "l1$num", 'field' => 'icon_list.1.text', 'text' => "0722 111 333" ] ] ] );
ok( 'a text that appears nowhere else: no notice', ! said( $r, 'text.still_elsewhere' ), wp_json_encode( $r['notices'] ?? null ) );
tool( 'session.close', [] );

echo "\n══ What changed, in a few words ══\n";
$p = static fn( $a, $b ) => AICOM_Text_Finder::changed_phrases( $a, $b );
ok( 'a short text is looked for whole', $p( 'Ion Popescu', 'Ion Ionescu' ) === [ 'Ion Popescu' ] && $p( 'Str. Lalelelor nr.114, Iași', 'Str. Lalelelor nr. 117, Iași' ) === [ 'Str. Lalelelor nr.114, Iași' ] && $p( 'Tel 0722 111 222', 'Tel 0722 111 333' ) === [ 'Tel 0722 111 222' ] );
ok( 'a longer one: the changed words with the unchanged word on each side', $p( 'Sediu: Str. Protopopescu, nr.114, clădirea B, etaj 2', 'Sediu: Str. Protopopescu, nr. 117, clădirea B, etaj 2' ) === [ 'Protopopescu, nr.114, clădirea' ], wp_json_encode( $p( 'Sediu: Str. Protopopescu, nr.114, clădirea B, etaj 2', 'Sediu: Str. Protopopescu, nr. 117, clădirea B, etaj 2' ) ) );
ok( 'two edits far apart: two phrases', $p( 'Adresa noastră este nr.114 și telefonul este 0722 111 222 mereu', 'Adresa noastră este nr.117 și telefonul este 0744 111 222 mereu' ) === [ 'este nr.114 și', 'este 0722 111' ], wp_json_encode( $p( 'Adresa noastră este nr.114 și telefonul este 0722 111 222 mereu', 'Adresa noastră este nr.117 și telefonul este 0744 111 222 mereu' ) ) );
ok( 'words only added, or only the case changed: nothing to look for', $p( 'Despre noi', 'Despre noi și echipa' ) === [] && $p( 'Despre Noi', 'despre noi' ) === [] );
ok( 'a word too short to tell ("old" is in "bold"): not looked for', $p( 'old', 'new text' ) === [] && $p( 'Old Co', 'New Co' ) === [ 'Old Co' ], wp_json_encode( $p( 'Old Co', 'New Co' ) ) );
ok( 'the notice says to check before changing', strpos( $n, 'check' ) !== false, $n );

// Cleanup
foreach ( $made as $id ) {
    wp_delete_post( $id, true );
}
wp_delete_nav_menu( $menu );
update_option( 'blogdescription', $old_tag );
update_option( 'sidebars_widgets', $old_sb );
$old_wt === false ? delete_option( 'widget_text' ) : update_option( 'widget_text', $old_wt );
foreach ( $keys as $k ) {
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}aicom_backups WHERE api_key_id = %d", $k['id'] ) );
    $wpdb->delete( $wpdb->prefix . 'aicom_sessions', [ 'api_key_id' => $k['id'] ] );
    AICOM_Auth::revoke_key( $k['id'] );
}

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
