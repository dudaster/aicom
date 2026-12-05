<?php
/**
 * Where a text appears on the site, in the places it is kept: pages, posts and templates (their content, title and
 * excerpt; for a page built with Elementor, its widgets — a header, a footer, a popup too), menu items, widgets, the
 * site title and tagline. Each place comes with what it takes to change it.
 *
 * Two uses: the site.find_text tool, and after a tool replaced a text, a notice when the old one still appears
 * elsewhere (still_elsewhere()). On puzzleeducenter.ro, 2026-12-05, an AI changed an address on Home and missed the
 * Contact page; this notice would have named it. The search reads only the database where the content is kept — no
 * request to the public site.
 *
 * Only those content stores are read: never other options, user meta or post meta (they may hold keys and
 * passwords). A plain substring match, case-insensitive; `&` and `&amp;`, and any run of whitespace, count as the same.
 * No pattern from the input reaches the database, only escaped LIKE words to narrow the posts read. At most 50 places,
 * 160-character snippets and a time budget: what was found by then comes back with truncated: true.
 */
defined( 'ABSPATH' ) || exit;

class AICOM_Text_Finder {

    const MAX     = 50;
    const SNIPPET = 160;
    const BUDGET  = 5.0;  // seconds, for site.find_text
    const NOTICE_BUDGET = 3.0; // seconds in all, for the notices after a change
    const STATUSES      = [ 'publish', 'future', 'draft', 'pending', 'private' ];

    /**
     * @param array $o limit (1..50), elementor (bool: read Elementor pages' widgets — the key may), post_type_ok
     *                 (callable: may the key read this post type), deadline (microtime)
     * @return array{items:array,truncated:bool,elementor_not_searched:int}
     */
    public static function find( string $text, array $o = [] ): array {
        $o += [ 'limit' => self::MAX, 'elementor' => true, 'post_type_ok' => null, 'deadline' => microtime( true ) + self::BUDGET ];
        $limit  = max( 1, min( self::MAX, (int) $o['limit'] ) );
        $needle = self::plain( $text );
        $out    = [ 'items' => [], 'truncated' => false, 'elementor_not_searched' => 0 ];
        if ( mb_strlen( $needle ) < 3 ) {
            return $out;
        }

        // Returns false when the list is full (one more found: truncated).
        $add = static function ( array $item, string $value ) use ( &$out, $needle, $limit ): bool {
            $plain = self::plain( $value );
            $pos   = mb_stripos( $plain, $needle );
            if ( $pos === false ) {
                return true;
            }
            if ( count( $out['items'] ) >= $limit ) {
                $out['truncated'] = true;
                return false;
            }
            $item['text'] = self::snippet( $plain, $pos, mb_strlen( $needle ) );
            if ( $item['text'] !== $value ) {
                $item['partial'] = true; // cut, or its HTML left out: read the whole value before replacing it
            }
            $out['items'][] = $item;
            return true;
        };

        // The site title and tagline.
        foreach ( [ 'blogname', 'blogdescription' ] as $opt ) {
            if ( ! $add( [ 'where' => 'site', 'field' => $opt ], (string) get_option( $opt, '' ) ) ) {
                return $out;
            }
        }

        global $wpdb;
        $words = self::like_words( $needle );

        // Menu items with a label of their own (one without shows its page's title, found as that page's title).
        $sql  = "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'nav_menu_item' AND post_status = 'publish'" . self::like_sql( 'post_title', $words ) . ' ORDER BY ID LIMIT 500';
        $rows = $wpdb->get_results( $words ? $wpdb->prepare( $sql, self::like_args( $words ) ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
        foreach ( (array) $rows as $r ) {
            $menu = wp_get_object_terms( (int) $r->ID, 'nav_menu' );
            $menu = ( ! is_wp_error( $menu ) && $menu ) ? $menu[0] : null;
            $item = [ 'where' => 'menu_item', 'menu_id' => $menu ? (int) $menu->term_id : 0, 'menu_name' => $menu ? $menu->name : '', 'item_id' => (int) $r->ID, 'field' => 'title' ];
            if ( ! $add( $item, (string) $r->post_title ) ) {
                return $out;
            }
        }

        // Widgets in the sidebars visitors see: their title and text only (a widget may keep an API key elsewhere).
        foreach ( (array) wp_get_sidebars_widgets() as $sidebar => $ids ) {
            if ( $sidebar === 'wp_inactive_widgets' || ! is_array( $ids ) ) {
                continue;
            }
            foreach ( $ids as $wid ) {
                if ( ! preg_match( '/^(.+)-(\d+)$/', (string) $wid, $m ) ) {
                    continue;
                }
                $instance = ( (array) get_option( 'widget_' . $m[1], [] ) )[ (int) $m[2] ] ?? null;
                foreach ( [ 'title', 'text', 'content' ] as $f ) {
                    if ( is_array( $instance ) && is_string( $instance[ $f ] ?? null ) && ! $add( [ 'where' => 'widget', 'sidebar' => (string) $sidebar, 'widget_id' => (string) $wid, 'field' => $f ], $instance[ $f ] ) ) {
                        return $out;
                    }
                }
            }
        }

        // Posts, pages and templates: published ones first.
        $types = self::post_types( $o['post_type_ok'] );
        if ( ! $types ) {
            return $out;
        }
        $builder = AICOM_Module_Detector::is_elementor_active();
        $match   = [];
        foreach ( [ 'post_title', 'post_content', 'post_excerpt' ] as $col ) {
            $match[] = '(' . ( $words ? implode( ' AND ', array_fill( 0, count( $words ), "p.$col LIKE %s" ) ) : '1=1' ) . ')';
        }
        $args = [];
        foreach ( $match as $unused ) {
            $args = array_merge( $args, self::like_args( $words ) );
        }
        if ( $builder && $words ) {
            $match[] = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_elementor_data' AND " . implode( ' AND ', array_fill( 0, count( $words ), 'm.meta_value LIKE %s' ) ) . ')';
            $args    = array_merge( $args, self::like_args( $words ) );
        }
        $in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
        $st   = implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) );
        $sql  = "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type IN ($in) AND p.post_status IN ($st) AND (" . implode( ' OR ', $match ) . ") ORDER BY (p.post_status = 'publish') DESC, p.ID ASC LIMIT 2000";
        $ids  = $wpdb->get_col( $wpdb->prepare( $sql, array_merge( $types, self::STATUSES, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery

        foreach ( $ids as $id ) {
            if ( microtime( true ) > $o['deadline'] ) {
                $out['truncated'] = true;
                return $out;
            }
            $p = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_title, post_type, post_status, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( ! $p ) {
                continue;
            }
            $meta = $builder ? $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_elementor_edit_mode', '_elementor_data', '_elementor_template_type')", $id ), OBJECT_K ) : []; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $post = [ 'post_id' => (int) $p->ID, 'post_title' => (string) $p->post_title, 'post_type' => (string) $p->post_type, 'status' => (string) $p->post_status ];
            if ( isset( $meta['_elementor_template_type'] ) ) {
                $post['template_type'] = (string) $meta['_elementor_template_type']->meta_value;
            }
            if ( ! $add( [ 'where' => 'post_title' ] + $post + [ 'field' => 'post_title' ], (string) $p->post_title )
                || ! $add( [ 'where' => 'post_excerpt' ] + $post + [ 'field' => 'post_excerpt' ], (string) $p->post_excerpt ) ) {
                return $out;
            }
            $tree = ( isset( $meta['_elementor_data'] ) && ( $meta['_elementor_edit_mode']->meta_value ?? '' ) === 'builder' ) ? json_decode( (string) $meta['_elementor_data']->meta_value, true ) : null;
            if ( ! is_array( $tree ) ) { // visitors see post_content
                if ( ! $add( [ 'where' => 'post_content' ] + $post + [ 'field' => 'post_content' ], (string) $p->post_content ) ) {
                    return $out;
                }
                continue;
            }
            if ( ! $o['elementor'] ) {
                $out['elementor_not_searched']++;
                continue;
            }
            foreach ( AICOM_Elementor_Texts::extract( $tree, true ) as $t ) {
                $item = [ 'where' => 'elementor' ] + $post + array_intersect_key( $t, array_flip( [ 'widget_id', 'widget_type', 'field', 'item_id' ] ) );
                if ( ! $add( $item, $t['text'] ) ) {
                    return $out;
                }
            }
        }
        return $out;
    }

    /**
     * After a tool replaced texts: a notice for each old text that still appears elsewhere — "at most a few words around
     * what changed", so a changed house number is looked for as "nr.114", not as the whole address.
     *
     * @param array $changes [ ['old' => string, 'new' => string, 'place' => the changed place, as find() gives one] ]
     * @return array notices (AICOM_Notices)
     */
    public static function still_elsewhere( array $changes, array $key_record ): array {
        if ( ! $changes || ! AICOM_Auth::check_scopes( $key_record, [ 'read.wp' ] ) ) {
            return [];
        }
        $phrases = [];
        foreach ( $changes as $c ) {
            foreach ( self::changed_phrases( self::plain( (string) $c['old'] ), self::plain( (string) $c['new'] ) ) as $old ) {
                $k = mb_strtolower( $old );
                if ( ! isset( $phrases[ $k ] ) ) {
                    $phrases[ $k ] = [ 'old' => $old, 'here' => [] ];
                }
                $phrases[ $k ]['here'][ self::place_key( $c['place'] ) ] = true;
            }
        }

        $deadline = microtime( true ) + self::NOTICE_BUDGET;
        $notices  = [];
        foreach ( array_slice( $phrases, 0, 5 ) as $p ) {
            if ( microtime( true ) > $deadline ) {
                break;
            }
            $found = self::find( $p['old'], [
                'limit'        => 20,
                'elementor'    => AICOM_Auth::check_scopes( $key_record, [ 'read.elementor' ] ),
                'post_type_ok' => static function ( string $type ) use ( $key_record ): bool { return AICOM_Policy_Engine::check_post_type_allowlist( $key_record, $type ); },
                'deadline'     => $deadline,
            ] );
            $whole = '/(?<![\p{L}\p{N}])' . preg_quote( $p['old'], '/' ) . '(?![\p{L}\p{N}])/iu';
            $left  = array_values( array_filter( $found['items'], static function ( array $i ) use ( $p, $whole ): bool {
                if ( isset( $p['here'][ self::place_key( $i ) ] ) ) {
                    return false; // the place just changed (its new text still has the old words in it)
                }
                return (bool) preg_match( $whole, $i['text'] ); // not inside another word: "nr.114" in "nr.1145" is another text
            } ) );
            if ( $left ) {
                $notices[] = self::notice( $p['old'], $left, $found['truncated'] );
            }
        }
        return $notices;
    }

    private static function notice( string $old, array $places, bool $more ): array {
        $n = count( $places );
        if ( $n === 1 && ! $more ) {
            return AICOM_Notices::make( 'warn', 'text.still_elsewhere', sprintf( '“%s” still appears in 1 other place: %s. It has the same words: check that it is the same thing before changing it.', $old, self::label( $places[0] ) ) );
        }
        $text  = sprintf( '“%s” still appears in %s%d other places, listed below. They have the same words: check each is the same thing before changing it. site.find_text gives each with what it takes to change it.', $old, $more ? 'at least ' : '', $n );
        $items = array_map( static function ( array $i ): string { return self::label( $i ) . ': “' . $i['text'] . '”'; }, $places );
        return AICOM_Notices::make( 'warn', 'text.still_elsewhere', $text, $items );
    }

    /** A place for a person or an AI: "Contact (page 75), widget 3f2a1b icon_list.0.text". */
    private static function label( array $i ): string {
        if ( isset( $i['post_id'] ) ) {
            $kind = ! empty( $i['template_type'] ) ? $i['template_type'] . ' template' : $i['post_type'];
            $post = sprintf( '%s (%s %d%s)', $i['post_title'] !== '' ? $i['post_title'] : '(no title)', $kind, $i['post_id'], $i['status'] !== 'publish' ? ', ' . $i['status'] : '' );
        }
        switch ( $i['where'] ) {
            case 'elementor':
                return "$post, widget {$i['widget_id']} {$i['field']}";
            case 'post_content':
                return "$post, content";
            case 'post_title':
                return "$post, title";
            case 'post_excerpt':
                return "$post, excerpt";
            case 'menu_item':
                return sprintf( 'menu “%s” (menu %d), item %d', $i['menu_name'], $i['menu_id'], $i['item_id'] );
            case 'widget':
                return "widget {$i['widget_id']} in sidebar {$i['sidebar']}, {$i['field']}";
            default:
                return $i['field'] === 'blogname' ? 'site title (Settings, General)' : 'tagline (Settings, General)';
        }
    }

    /** What tells one place from another. */
    public static function place_key( array $i ): string {
        return implode( '|', [ $i['where'] ?? '', $i['post_id'] ?? $i['menu_id'] ?? '', $i['widget_id'] ?? $i['item_id'] ?? '', $i['field'] ?? '' ] );
    }

    // ── what changed ──────────────────────────────────────────────────────

    /**
     * The old words a change replaced, each run with the unchanged word before and after it — a short text (up to 6
     * words) whole: the phrases to look for. Word by word, so two separate edits in a long text are two phrases. A
     * phrase still too weak to search alone — a bare number — takes more neighbours; one that stays weak ("old") isn't
     * looked for. Words only added: nothing old to look for.
     *
     * @return string[]
     */
    public static function changed_phrases( string $old, string $new ): array {
        $a  = $old === '' ? [] : explode( ' ', $old );
        $b  = $new === '' ? [] : explode( ' ', $new );
        $na = count( $a );
        $nb = count( $b );
        $p  = 0;
        while ( $p < $na && $p < $nb && mb_strtolower( $a[ $p ] ) === mb_strtolower( $b[ $p ] ) ) {
            $p++;
        }
        $s = 0;
        while ( $s < $na - $p && $s < $nb - $p && mb_strtolower( $a[ $na - 1 - $s ] ) === mb_strtolower( $b[ $nb - 1 - $s ] ) ) {
            $s++;
        }
        $ma = array_slice( $a, $p, $na - $p - $s );
        $mb = array_slice( $b, $p, $nb - $p - $s );
        if ( ! $ma ) {
            return [];
        }
        $runs = ( count( $ma ) <= 200 && count( $mb ) <= 200 ) ? self::runs( $ma, $mb ) : [ [ 0, count( $ma ) ] ];
        $out  = [];
        foreach ( $runs as [ $i, $j ] ) {
            $phrase = self::phrase( $a, $p + $i, $p + $j );
            if ( $phrase !== null ) {
                $out[ mb_strtolower( $phrase ) ] = $phrase;
            }
            if ( count( $out ) >= 3 ) {
                break;
            }
        }
        return array_values( $out );
    }

    /** The runs of $a's words not in $b, a longest common subsequence apart: [[from, to]]. */
    private static function runs( array $a, array $b ): array {
        $la = array_map( 'mb_strtolower', $a );
        $lb = array_map( 'mb_strtolower', $b );
        $n  = count( $a );
        $m  = count( $b );
        $l  = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
        for ( $i = $n - 1; $i >= 0; $i-- ) {
            for ( $j = $m - 1; $j >= 0; $j-- ) {
                $l[ $i ][ $j ] = $la[ $i ] === $lb[ $j ] ? $l[ $i + 1 ][ $j + 1 ] + 1 : max( $l[ $i + 1 ][ $j ], $l[ $i ][ $j + 1 ] );
            }
        }
        $runs  = [];
        $start = null;
        $i     = 0;
        $j     = 0;
        while ( $i < $n || $j < $m ) {
            if ( $i < $n && $j < $m && $la[ $i ] === $lb[ $j ] ) {
                if ( $start !== null ) {
                    $runs[] = [ $start, $i ];
                    $start  = null;
                }
                $i++;
                $j++;
            } elseif ( $j < $m && ( $i >= $n || $l[ $i ][ $j + 1 ] >= $l[ $i + 1 ][ $j ] ) ) {
                $j++; // a word put in
            } else {
                $start = $start ?? $i;
                $i++;
            }
        }
        if ( $start !== null ) {
            $runs[] = [ $start, $n ];
        }
        return $runs;
    }

    /**
     * $words[$i..$j) as a phrase to look for, with its unchanged neighbours, so it finds the same text and not every text
     * that shares a word (anconav.ehot.ro, 2026-12-05: "Ion Popescu" → "Ion Ionescu" looked for "Popescu" and listed
     * Maria, Mihai and Valentin Popescu). More neighbours while it's still too weak alone; null when it stays so.
     */
    private static function phrase( array $words, int $i, int $j ): ?string {
        $n = count( $words );
        if ( $n <= 6 ) { // a short text is looked for whole: "Ion Popescu", not every "Popescu"
            $i = 0;
            $j = $n;
        } else { // the changed words with the unchanged word on each side: "Protopopescu, nr.114, clădirea"
            $j = min( $j, $i + 8, $n );
            $i = max( 0, $i - 1 );
            $j = min( $n, $j + 1 );
        }
        $numeric = static function ( string $w ): bool { return preg_match( '/\d/', $w ) && ! preg_match( '/\p{L}/u', $w ); };
        $s       = self::trim_punct( implode( ' ', array_slice( $words, $i, $j - $i ) ) );
        for ( $k = 0; $k < 3 && ! self::specific( $s ); $k++ ) {
            // A number takes its other groups first ("0722 111 222"), then the word before ("nr. 114"), else after ("120 lei").
            if ( $i > 0 && $numeric( $words[ $i - 1 ] ) ) {
                $i--;
            } elseif ( $j < $n && $numeric( $words[ $j ] ) ) {
                $j++;
            } elseif ( $i > 0 ) {
                $i--;
            } elseif ( $j < $n ) {
                $j++;
            } else {
                break;
            }
            $s = self::trim_punct( implode( ' ', array_slice( $words, $i, $j - $i ) ) );
        }
        return self::specific( $s ) ? $s : null; // "old" alone would be found in "bold", "Golden"…
    }

    /** Enough to look for alone: a word or two ("nr.114", "Old Co"), or a whole number ("0722 111 222") — not "114". */
    private static function specific( string $s ): bool {
        return ( preg_match( '/\p{L}/u', $s ) && preg_match_all( '/[\p{L}\p{N}]/u', $s ) >= 4 ) || preg_match_all( '/\d/', $s ) >= 7;
    }

    private static function trim_punct( string $s ): string {
        return (string) preg_replace( '/^[\s\p{P}]+|[\s\p{P}]+$/u', '', $s );
    }

    // ── text ──────────────────────────────────────────────────────────────

    /** Text as people read it: no tags, entities decoded (&amp; is &), any whitespace one space. */
    public static function plain( string $s ): string {
        if ( preg_match( '#<[a-z/!]#i', $s ) ) {
            // A paragraph or a line break between two words still keeps them apart.
            $s = (string) preg_replace( '#<(?:br|hr)\b[^>]*>|</(?:p|div|li|h[1-6]|td|th|tr|ul|ol|blockquote|figcaption|button)>#i', ' ', $s );
            $s = wp_strip_all_tags( $s );
        }
        $s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return trim( (string) preg_replace( '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]+/u', ' ', $s ) );
    }

    /** Up to 160 characters of $plain around the match, … where it was cut. */
    private static function snippet( string $plain, int $pos, int $len ): string {
        $n = mb_strlen( $plain );
        if ( $n <= self::SNIPPET ) {
            return $plain;
        }
        $start = max( 0, min( $pos - intdiv( self::SNIPPET - $len, 2 ), $n - self::SNIPPET ) );
        $s     = mb_substr( $plain, $start, self::SNIPPET );
        if ( $start > 0 ) {
            $s = '…' . mb_substr( $s, 1 );
        }
        if ( $start + self::SNIPPET < $n ) {
            $s = mb_substr( $s, 0, -1 ) . '…';
        }
        return $s;
    }

    // ── narrowing the posts read ─────────────────────────────────────────

    /**
     * Words of the text that are kept as they are in every store — ASCII letters and digits: not turned into entities
     * in HTML, nor into \u escapes in Elementor's JSON. The longest few, to narrow the rows read with LIKE; none when
     * the text has none, and then every post is read, within the time budget.
     */
    private static function like_words( string $needle ): array {
        preg_match_all( '/[A-Za-z0-9]+/', $needle, $m );
        $w = array_values( array_unique( $m[0] ) );
        usort( $w, static function ( $x, $y ) { return strlen( $y ) - strlen( $x ); } );
        $long = array_values( array_filter( $w, static function ( $x ) { return strlen( $x ) >= 3; } ) );
        if ( $long ) {
            return array_slice( $long, 0, 3 );
        }
        return ( $w && strlen( $w[0] ) >= 2 ) ? [ $w[0] ] : [];
    }

    private static function like_sql( string $col, array $words ): string {
        return $words ? ' AND ' . implode( ' AND ', array_fill( 0, count( $words ), "$col LIKE %s" ) ) : '';
    }

    private static function like_args( array $words ): array {
        global $wpdb;
        return array_map( static function ( $w ) use ( $wpdb ) { return '%' . $wpdb->esc_like( $w ) . '%'; }, $words );
    }

    /** Post types visitors may see — public ones, Elementor templates, block templates — that the key may read. */
    private static function post_types( $ok ): array {
        $types = array_merge( array_values( get_post_types( [ 'public' => true ] ) ), [ 'elementor_library', 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation' ] );
        $types = array_diff( array_unique( $types ), [ 'attachment', 'nav_menu_item' ] );
        return array_values( array_filter( $types, static function ( $t ) use ( $ok ) { return post_type_exists( $t ) && ( ! $ok || $ok( $t ) ); } ) );
    }
}
