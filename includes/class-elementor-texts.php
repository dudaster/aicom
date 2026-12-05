<?php
/**
 * The texts of an Elementor page, each with the path that changes it.
 *
 * get_texts lists every text a visitor may read in a widget: the plain fields it always listed (title, editor,
 * button_text…), and the texts inside lists and deeper settings — an Icon List's items, tabs, accordions, slides, form
 * fields, third-party widgets' own field names — as a dot path into the widget's settings: `icon_list.0.text`. The same
 * path changes only that value. An item of a list has its own `_id` from Elementor (`item_id`):
 * `icon_list[item_id=a1b2c3d].text`, or item_id next to the path, finds the item wherever it is in its list now.
 *
 * Live on puzzleeducenter.ro, 2026-12-05: the Contact page's address sat in an Icon List, get_texts listed only the
 * plain fields, and the AI changed the address on Home only. Generic on purpose, with the same paths as AICOMBase's
 * list_texts it replaces (feature `elementor.list_paths`): widgets nobody listed here are read the same way.
 */
defined( 'ABSPATH' ) || exit;

class AICOM_Elementor_Texts {

    /** Fields listed at an element's top level since the start, on any element. */
    const FLAT = [ 'title', 'text', 'editor', 'html', 'caption', 'description', 'button_text', 'link_text' ];

    /** Field names that hold text people read, at any depth: a phone number in an Icon List is text too. */
    const TEXT_FIELDS = [
        'title', 'text', 'editor', 'html', 'caption', 'description', 'button_text', 'link_text',
        'tab_title', 'tab_content', 'content', 'name', 'heading', 'label', 'placeholder', 'price', 'subtitle',
        'item_description', 'field_label', 'testimonial_content', 'testimonial_name', 'testimonial_job', 'alert_title',
        'alert_description', 'inner_text', 'prefix', 'suffix', 'before_text', 'after_text', 'highlighted_text',
        'rotating_text', 'title_text', 'description_text', 'title_text_a', 'title_text_b', 'description_text_a',
        'description_text_b', 'success_message', 'error_message',
    ];

    /** Names that read like text (show_title is not: its value is "yes", see readable()). */
    const TEXTY = '/(?:^|_)(?:text|title|heading|description|content|label|caption|subtitle|message|name|phone|tel|telephone|mobile|address|email|hours|schedule|number)(?:_[a-z0-9])?$/';

    /** Settings that are never text, and everything under them: a link, an icon, an image, a style. */
    const NOT_TEXT = '/(?:^|_)(?:font_family|format|css|class|classes|id|ids|type|tag|url|link|icon|image|color|animation|selector|attributes|size|align|position|width|height)$/';

    /** Settings that hold no text for visitors: Elementor AI's own notes ("ai": {"generator": "websitePlanner"}). */
    const NOT_CONTENT = [ 'ai' ];

    const MAX_DEPTH = 8;

    /**
     * Every text of an Elementor tree: [{widget_id, widget_type, field, text, item_id?, dynamic?}], in page order.
     * `dynamic: true`: a dynamic tag shows something else in its place.
     *
     * $all: every string a widget keeps, not only what reads as text — for a search, where the text sought is what
     * tells: a widget nobody has seen, with its own field names, still can't hide it. Links, icons, images and styles
     * are left out either way.
     */
    public static function extract( array $elements, bool $all = false ): array {
        $texts = [];
        self::walk( $elements, $texts, $all );
        return $texts;
    }

    private static function walk( array $elements, array &$texts, bool $all ): void {
        foreach ( $elements as $el ) {
            if ( ! is_array( $el ) ) {
                continue;
            }
            $id       = (string) ( $el['id'] ?? 'unknown' );
            $type     = (string) ( $el['widgetType'] ?? $el['elType'] ?? 'unknown' );
            $settings = is_array( $el['settings'] ?? null ) ? $el['settings'] : [];

            foreach ( self::FLAT as $field ) {
                if ( isset( $settings[ $field ] ) && is_string( $settings[ $field ] ) && $settings[ $field ] !== '' ) {
                    $texts[] = self::entry( $id, $type, $field, $settings[ $field ], '', $settings, $field );
                }
            }
            if ( ( $el['elType'] ?? '' ) === 'widget' ) {
                foreach ( $settings as $k => $v ) {
                    $k = (string) $k;
                    if ( $k === '' || $k[0] === '_' || in_array( $k, self::NOT_CONTENT, true ) || ( in_array( $k, self::FLAT, true ) && is_string( $v ) ) ) {
                        continue; // Elementor's own (_id, __globals__, __dynamic__…), or listed above
                    }
                    self::dig( $id, $type, $v, [ $k ], '', $settings, $texts, $all );
                }
            }
            if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
                self::walk( $el['elements'], $texts, $all );
            }
        }
    }

    /** $holder: the array $val sits in (for its __dynamic__). */
    private static function dig( string $id, string $type, $val, array $path, string $item_id, array $holder, array &$texts, bool $all ): void {
        $key  = (string) end( $path );
        $name = ctype_digit( $key ) && count( $path ) > 1 ? (string) $path[ count( $path ) - 2 ] : $key; // a list of strings: its name
        if ( is_string( $val ) ) {
            $any = trim( $val ) !== '' && ( in_array( $name, self::TEXT_FIELDS, true ) || ! preg_match( self::NOT_TEXT, $name ) );
            if ( $all ? $any : self::readable( $name, $val ) ) {
                $texts[] = self::entry( $id, $type, implode( '.', $path ), $val, $item_id, $holder, $key );
            }
            return;
        }
        if ( ! is_array( $val ) || count( $path ) >= self::MAX_DEPTH || preg_match( self::NOT_TEXT, $name ) ) {
            return;
        }
        $is_list = $val === [] || array_keys( $val ) === range( 0, count( $val ) - 1 );
        foreach ( $val as $k => $v ) {
            $k = (string) $k;
            if ( $k === '' || $k[0] === '_' || in_array( $k, self::NOT_CONTENT, true ) ) {
                continue;
            }
            $sub = ( $is_list && is_array( $v ) && is_string( $v['_id'] ?? null ) ) ? $v['_id'] : $item_id;
            self::dig( $id, $type, $v, array_merge( $path, [ $k ] ), $sub, $val, $texts, $all );
        }
    }

    private static function entry( string $id, string $type, string $field, string $text, string $item_id, array $holder, string $key ): array {
        $e = [ 'widget_id' => $id, 'widget_type' => $type, 'field' => $field, 'text' => $text ];
        if ( $item_id !== '' ) {
            $e['item_id'] = $item_id;
        }
        if ( ! empty( $holder['__dynamic__'][ $key ] ) ) {
            $e['dynamic'] = true;
        }
        return $e;
    }

    /** Whether a setting's value reads as text a visitor sees — not a URL, colour, id, class or a keyword like "yes". */
    private static function readable( string $name, string $s ): bool {
        $v = trim( $s );
        if ( $v === '' || preg_match( '/^(?:https?:|mailto:|tel:|#[0-9a-f]{3,8}$|rgba?\(|hsla?\(|var\(|\{|\[)/i', $v ) ) {
            return false;
        }
        if ( in_array( $name, self::TEXT_FIELDS, true ) ) {
            return true;
        }
        if ( preg_match( self::NOT_TEXT, $name ) ) {
            return false;
        }
        if ( preg_match( self::TEXTY, $name ) ) { // a phone number in a field called phone is text; "yes", "600" aren't
            return ! preg_match( '/^[a-z][a-z0-9_-]*$/', $v ) && ( preg_match( '/\p{L}/u', $v ) || preg_match_all( '/\d/', $v ) >= 6 );
        }
        if ( ! preg_match( '/\p{L}/u', $v ) ) {
            return false;
        }
        // Any other field: words with spaces (a sentence, an address) — not a single keyword or a list of CSS classes;
        // or one word written for people: "Iași", "Contact" (Elementor's own values are lowercase keywords).
        $words = preg_split( '/\s+/', $v );
        if ( count( $words ) === 1 ) {
            return mb_strlen( $v ) >= 2 && preg_match( "/^\\p{L}[\\p{L}\\p{M}'’.-]*$/u", $v ) && preg_match( '/\p{Lu}|[^\x00-\x7F]/u', $v ); // not "2026-05-06T10:44"
        }
        foreach ( $words as $w ) {
            if ( ! preg_match( '/^[a-z0-9]+[-_][a-z0-9_-]*$/', $w ) && ! ( preg_match( '/^[a-z]+$/', $w ) && strlen( $w ) <= 3 ) ) {
                return true;
            }
        }
        return false; // "fas fa-check", "elementor-button btn"
    }

    // ── paths ─────────────────────────────────────────────────────────────

    /** A path: "title", "icon_list.0.text", "icon_list[item_id=a1b2c3d].text". */
    public static function is_path( string $field ): bool {
        return strpos( $field, '.' ) !== false || strpos( $field, '[' ) !== false;
    }

    /**
     * The keys a path follows in a widget's settings, to a value that is there: "icon_list.0.text" → ['icon_list', 0,
     * 'text']. An item named by its _id — "[item_id=…]" in the path, or $item_id for the innermost item the path names
     * by number — is looked up in its list, so the path still works after the list was reordered. Null and $why when the
     * path leads nowhere.
     */
    public static function resolve( array $settings, string $path, string $item_id, ?string &$why = null ): ?array {
        $seg = '[A-Za-z0-9_-]+(?:\[item_id=[A-Za-z0-9_-]+\])?';
        if ( ! preg_match( "/^$seg(?:\.$seg)*$/", $path ) ) {
            $why = "\"$path\" is not a field path (e.g. \"icon_list.0.text\" or \"icon_list[item_id=a1b2c3d].text\")";
            return null;
        }
        $parts = [];
        foreach ( explode( '.', $path ) as $p ) {
            if ( preg_match( '/^(.+)\[item_id=(.+)\]$/', $p, $m ) ) {
                $parts[] = [ $m[1], null ];
                $parts[] = [ null, $m[2] ]; // the item with that _id in the list before
            } else {
                $parts[] = [ $p, null ];
            }
        }
        if ( $item_id !== '' ) { // the innermost item named by its number is the one with this _id
            for ( $i = count( $parts ) - 1; $i > 0; $i-- ) {
                if ( $parts[ $i ][0] !== null && ctype_digit( $parts[ $i ][0] ) ) {
                    $parts[ $i ] = [ null, $item_id ];
                    break;
                }
            }
        }
        $at   = $settings;
        $keys = [];
        foreach ( $parts as [ $key, $id ] ) {
            if ( ! is_array( $at ) ) {
                $why = "no field $path in this widget";
                return null;
            }
            if ( $id !== null ) {
                $key = null;
                foreach ( $at as $k => $item ) {
                    if ( is_array( $item ) && ( $item['_id'] ?? null ) === $id ) {
                        $key = $k;
                        break;
                    }
                }
                if ( $key === null ) {
                    $why = "no item $id in this list any more (read the page again with elementor.page.get_texts)";
                    return null;
                }
            } elseif ( ctype_digit( $key ) ) {
                $key = (int) $key;
            }
            if ( ! array_key_exists( $key, $at ) ) {
                $why = "no field $path in this widget";
                return null;
            }
            $keys[] = $key;
            $at     = $at[ $key ];
        }
        return $keys;
    }

    /** The value the keys lead to, or null. */
    public static function get( array $settings, array $keys ) {
        foreach ( $keys as $k ) {
            if ( ! is_array( $settings ) || ! array_key_exists( $k, $settings ) ) {
                return null;
            }
            $settings = $settings[ $k ];
        }
        return $settings;
    }

    public static function set( array &$settings, array $keys, $value ): void {
        $at = &$settings;
        foreach ( $keys as $k ) {
            $at = &$at[ $k ];
        }
        $at = $value;
    }
}
