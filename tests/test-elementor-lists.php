<?php
/**
 * Test: Elementor texts inside lists (AICOMBase brief "Elementor texts inside lists", 2026-12-05).
 *
 * Live on puzzleeducenter.ro: the Contact page's address was an item of an Icon List, get_texts didn't list it, and
 * the AI changed the address on Home only. Now get_texts lists every text of a widget — inside lists, deeper settings,
 * a widget nobody listed — with its path ("icon_list.0.text"), and the update tools change only that value.
 * Run: docker compose exec -T wp php wp-content/plugins/aicom/tests/test-elementor-lists.php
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
function raw( int $id ): string {
    global $wpdb;
    return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_elementor_data'", $id ) );
}
/** The page's texts by "widget_id field". */
function texts( int $id ): array {
    $r = tool( 'elementor.page.get_texts', [ 'post_id' => $id ] );
    $t = [];
    foreach ( (array) ( $r['texts'] ?? [] ) as $e ) {
        $t[ $e['widget_id'] . ' ' . $e['field'] ] = $e;
    }
    return $t;
}

if ( ! AICOM_Module_Detector::is_elementor_active() ) {
    echo "Elementor is not active — nothing to test.\n";
    exit( 1 );
}

$key = AICOM_Auth::create_key( 'Elementor Lists Test', [ 'read.wp', 'write.wp.posts', 'manage.elementor' ] );
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $key['plain_key'];

$tree = [ [ 'id' => 'c000001', 'elType' => 'container', 'settings' => [ 'content_width' => 'boxed' ], 'elements' => [
    [ 'id' => 'h000001', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'Contact', 'title_size' => 'default', 'typography_font_family' => 'Open Sans', 'ai' => [ 'generator' => 'websitePlanner' ] ], 'elements' => [] ],
    [ 'id' => 'l000001', 'elType' => 'widget', 'widgetType' => 'icon-list', 'settings' => [ 'view' => 'traditional', 'icon_list' => [
        [ 'text' => 'Str. Lalelelor nr.114, Iași', 'selected_icon' => [ 'value' => 'fas fa-map-marker-alt', 'library' => 'fa-solid' ], 'link' => [ 'url' => 'https://maps.example.com/?q=114', 'is_external' => 'on', 'nofollow' => '', 'custom_attributes' => '' ], '_id' => 'aa11aa1' ],
        [ 'text' => '0722 111 222', 'selected_icon' => [ 'value' => 'fas fa-phone', 'library' => 'fa-solid' ], 'link' => [ 'url' => 'tel:0722111222' ], '_id' => 'bb22bb2' ],
        [ 'text' => 'L–V 09:00–17:00', '_id' => 'cc33cc3', '__dynamic__' => [] ],
        [ 'text' => 'Fallback', '_id' => 'dd44dd4', '__dynamic__' => [ 'text' => '[elementor-tag id="x" name="site-title" settings="%7B%7D"]' ] ],
    ] ], 'elements' => [] ],
    [ 'id' => 't000001', 'elType' => 'widget', 'widgetType' => 'tabs', 'settings' => [ 'tabs' => [
        [ 'tab_title' => 'Program', 'tab_content' => '<p>Luni–Vineri</p>', '_id' => 'ta11ta1' ],
        [ 'tab_title' => 'Adresa', 'tab_content' => '<p>Str. Lalelelor nr.114</p>', '_id' => 'tb22tb2' ],
    ] ], 'elements' => [] ],
    [ 'id' => 'a000001', 'elType' => 'widget', 'widgetType' => 'accordion', 'settings' => [ 'tabs' => [
        [ 'tab_title' => 'Unde suntem?', 'tab_content' => 'La nr.114', '_id' => 'ac11ac1' ],
    ], 'selected_icon' => [ 'value' => 'fas fa-plus', 'library' => 'fa-solid' ] ], 'elements' => [] ],
    // A widget from a plugin nobody listed here, with field names of its own.
    [ 'id' => 'x000001', 'elType' => 'widget', 'widgetType' => 'acme-contact-card', 'settings' => [
        'address_text' => 'Iași', 'company' => 'Puzzle Edu', 'phone_number' => '0232 000 000', 'show_title' => 'yes',
        'card_css_classes' => 'card big', 'cta' => [ 'label' => 'Sună acum', 'link' => [ 'url' => 'tel:0232000000' ] ],
        'conditions' => [ [ 'from' => '2026-05-06T10:44', '_id' => 'xx11xx1' ] ], 'title_typography_font_weight' => '600', 'slides_number' => '3',
    ], 'elements' => [] ],
] ] ];
$page = wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'AICOM Elementor lists test', 'post_status' => 'draft' ] );
update_post_meta( $page, '_elementor_edit_mode', 'builder' );
update_post_meta( $page, '_elementor_data', wp_slash( wp_json_encode( $tree ) ) );
$original = raw( $page );

echo "\n══ get_texts lists the texts inside lists ══\n";
$t = texts( $page );
ok( 'each Icon List item, with its path and item_id', ( $t['l000001 icon_list.0.text']['text'] ?? '' ) === 'Str. Lalelelor nr.114, Iași' && ( $t['l000001 icon_list.0.text']['item_id'] ?? '' ) === 'aa11aa1'
    && ( $t['l000001 icon_list.1.text']['text'] ?? '' ) === '0722 111 222' && isset( $t['l000001 icon_list.2.text'] ), wp_json_encode( array_keys( $t ) ) );
ok( 'widget_type is the widget\'s', ( $t['l000001 icon_list.0.text']['widget_type'] ?? '' ) === 'icon-list' );
ok( 'an item a dynamic tag replaces says so', ( $t['l000001 icon_list.3.text']['dynamic'] ?? false ) === true && ! isset( $t['l000001 icon_list.2.text']['dynamic'] ) );
ok( 'tabs: titles and contents', ( $t['t000001 tabs.1.tab_title']['text'] ?? '' ) === 'Adresa' && ( $t['t000001 tabs.1.tab_content']['item_id'] ?? '' ) === 'tb22tb2' );
ok( 'accordion items', ( $t['a000001 tabs.0.tab_content']['text'] ?? '' ) === 'La nr.114' );
ok( 'plain fields as before', ( $t['h000001 title'] ?? null ) === [ 'widget_id' => 'h000001', 'widget_type' => 'heading', 'field' => 'title', 'text' => 'Contact' ] );
ok( 'a widget nobody listed: its own fields — one word, a phone, words, a label deeper in', ( $t['x000001 address_text']['text'] ?? '' ) === 'Iași' && isset( $t['x000001 phone_number'], $t['x000001 company'], $t['x000001 cta.label'] ), wp_json_encode( array_keys( $t ) ) );
$noise = array_values( array_filter( array_keys( $t ), static fn( $k ) => preg_match( '/title_size|font_family|ai\.|font_weight|selected_icon|link|view|show_title|css_classes|conditions|slides_number|content_width/', $k ) ) );
ok( 'no settings that aren\'t text: Elementor AI\'s notes, sizes, fonts, icons, links, switches, classes, dates', ! $noise, wp_json_encode( $noise ) );
$d = AICOM_Tool_Registry::get( 'elementor.page.get_texts' )['description'];
ok( 'the descriptions say so', strpos( $d, 'icon_list.0.text' ) !== false && strpos( AICOM_Tool_Registry::get( 'elementor.page.bulk_update_texts' )['description'], 'icon_list.0.text' ) !== false
    && strpos( AICOM_Tool_Registry::get( 'elementor.widget.update_field' )['description'], 'icon_list[item_id=' ) !== false );
ok( 'heartbeat announces elementor.list_paths', in_array( 'elementor.list_paths', AICOM_Base_Heartbeat::FEATURES, true ) );

echo "\n══ Changing one text inside a list ══\n";
$sid = (int) ( tool( 'session.open', [ 'name' => 'Elementor lists', 'description' => 'Change texts inside lists, then undo' ] )['session_id'] ?? 0 );
$r   = tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $page, 'updates' => [ [ 'widget_id' => 'l000001', 'field' => 'icon_list.0.text', 'item_id' => 'aa11aa1', 'text' => 'Str. Lalelelor nr. 117, Iași' ] ] ] );
$expect = $tree;
$expect[0]['elements'][1]['settings']['icon_list'][0]['text'] = 'Str. Lalelelor nr. 117, Iași';
ok( 'success, verified', ( $r['results'][0]['success'] ?? false ) === true && ( $r['verified'] ?? false ) === true, wp_json_encode( $r ) );
ok( 'only that text changed: everything else byte for byte (icon, link, other items)', raw( $page ) === wp_json_encode( $expect ), substr( raw( $page ), 0, 300 ) );
ok( 'undo complete', ( $r['undo']['complete'] ?? null ) === true, wp_json_encode( $r['undo'] ?? null ) );

// Someone reorders the list: the item_id still finds the phone.
$moved = $expect;
$il    = &$moved[0]['elements'][1]['settings']['icon_list'];
[ $il[0], $il[1] ] = [ $il[1], $il[0] ];
unset( $il );
update_post_meta( $page, '_elementor_data', wp_slash( wp_json_encode( $moved ) ) );
$r = tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $page, 'updates' => [ [ 'widget_id' => 'l000001', 'field' => 'icon_list.1.text', 'item_id' => 'bb22bb2', 'text' => '0722 333 444' ] ] ] );
$moved[0]['elements'][1]['settings']['icon_list'][0]['text'] = '0722 333 444';
ok( 'after a reorder, item_id changes the right item (and says where it is now)', raw( $page ) === wp_json_encode( $moved ) && ( $r['results'][0]['path'] ?? '' ) === 'icon_list.0.text', wp_json_encode( $r['results'] ?? $r ) );
$r = tool( 'elementor.widget.update_field', [ 'post_id' => $page, 'widget_id' => 't000001', 'field' => 'tabs[item_id=tb22tb2].tab_title', 'value' => 'Adresă' ] );
$moved[0]['elements'][2]['settings']['tabs'][1]['tab_title'] = 'Adresă';
ok( 'update_field takes a path with [item_id=…]', ( $r['verified'] ?? false ) === true && raw( $page ) === wp_json_encode( $moved ) && ( $r['path'] ?? '' ) === 'tabs.1.tab_title', wp_json_encode( $r ) );
$r = tool( 'elementor.widget.update_field', [ 'post_id' => $page, 'widget_id' => 'x000001', 'field' => 'cta.label', 'value' => 'Sună-ne' ] );
$moved[0]['elements'][4]['settings']['cta']['label'] = 'Sună-ne';
ok( 'and a path in a widget nobody listed', raw( $page ) === wp_json_encode( $moved ), wp_json_encode( $r ) );
$r = tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $page, 'updates' => [ [ 'widget_id' => 'h000001', 'field' => 'title', 'text' => 'Contactează-ne' ] ] ] );
$moved[0]['elements'][0]['settings']['title'] = 'Contactează-ne';
ok( 'a plain field still works as before', ( $r['results'][0] ?? null ) === [ 'widget_id' => 'h000001', 'field' => 'title', 'success' => true ] && raw( $page ) === wp_json_encode( $moved ), wp_json_encode( $r ) );

echo "\n══ What isn't there is refused, and nothing changes ══\n";
$before = raw( $page );
$r = tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $page, 'updates' => [
    [ 'widget_id' => 'l000001', 'field' => 'icon_list.9.text', 'text' => 'x' ],
    [ 'widget_id' => 'l000001', 'field' => 'icon_list.0.text', 'item_id' => 'zz99zz9', 'text' => 'x' ],
    [ 'widget_id' => 'l000001', 'field' => 'icon_list.0.selected_icon', 'text' => 'x' ],
    [ 'widget_id' => 'l000001', 'field' => 'icon_list.0.text.more', 'text' => 'x' ],
    [ 'widget_id' => 'l000001', 'field' => 'icon_list..text', 'text' => 'x' ],
    [ 'widget_id' => 'nope123', 'field' => 'icon_list.0.text', 'text' => 'x' ],
] ] );
$reasons = array_column( (array) ( $r['results'] ?? [] ), 'reason' );
ok( 'each one fails with its reason', count( $reasons ) === 6 && ! in_array( true, array_column( $r['results'], 'success' ), true )
    && strpos( $reasons[1], 'no item zz99zz9' ) !== false && strpos( $reasons[2], 'not a text' ) !== false && strpos( $reasons[4], 'not a field path' ) !== false, wp_json_encode( $reasons ) );
ok( '... and the page is as it was (no save)', raw( $page ) === $before && ! isset( $r['verified'] ) );
$r = tool( 'elementor.widget.update_field', [ 'post_id' => $page, 'widget_id' => 'l000001', 'field' => 'icon_list.7.text', 'value' => 'x' ] );
ok( 'update_field: a path that leads nowhere is an error', ! empty( $r['isError'] ) && raw( $page ) === $before, wp_json_encode( $r ) );
$r = tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $page, 'dry_run' => true, 'updates' => [ [ 'widget_id' => 'l000001', 'field' => 'icon_list.0.text', 'text' => 'dry' ] ] ] );
ok( 'a dry run changes nothing', raw( $page ) === $before && ( $r['results'][0]['success'] ?? false ) === true, wp_json_encode( $r ) );
tool( 'session.close', [] );

echo "\n══ Undo: the page comes back byte for byte ══\n";
AICOM_Admin::$restore_report = [ 'kept' => [], 'failed' => [] ];
// The reorder above was "a person's" edit, made after the first change: put the page as the AI left it before it.
AICOM_Admin::do_restore_session( $sid );
ok( 'Restore session puts back what the AI changed; the person\'s reorder in between is kept, as reported', ! AICOM_Admin::$restore_report['failed'], wp_json_encode( AICOM_Admin::$restore_report ) );

// A clean round trip: read → change one item → restore → identical _elementor_data.
update_post_meta( $page, '_elementor_data', wp_slash( $original ) );
$sid = (int) ( tool( 'session.open', [ 'name' => 'Round trip', 'description' => 'One item, then undo' ] )['session_id'] ?? 0 );
texts( $page );
tool( 'elementor.page.bulk_update_texts', [ 'post_id' => $page, 'updates' => [
    [ 'widget_id' => 'l000001', 'field' => 'icon_list.0.text', 'item_id' => 'aa11aa1', 'text' => 'Str. Nouă 1' ],
    [ 'widget_id' => 't000001', 'field' => 'tabs.0.tab_content', 'text' => '<p>Luni–Sâmbătă</p>' ],
    [ 'widget_id' => 'a000001', 'field' => 'tabs.0.tab_title', 'text' => 'Unde ne găsiți?' ],
] ] );
ok( 'changed', raw( $page ) !== $original );
tool( 'session.close', [] );
AICOM_Admin::$restore_report = [ 'kept' => [], 'failed' => [] ];
AICOM_Admin::do_restore_session( $sid );
ok( 'icon list, tabs and accordion: identical _elementor_data after Restore session', raw( $page ) === $original, substr( raw( $page ), 0, 200 ) );
ok( '... with nothing kept or failed', ! AICOM_Admin::$restore_report['kept'] && ! AICOM_Admin::$restore_report['failed'], wp_json_encode( AICOM_Admin::$restore_report ) );

// Cleanup
wp_delete_post( $page, true );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}aicom_backups WHERE api_key_id = %d", $key['id'] ) );
$wpdb->delete( $wpdb->prefix . 'aicom_sessions', [ 'api_key_id' => $key['id'] ] );
AICOM_Auth::revoke_key( $key['id'] );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
