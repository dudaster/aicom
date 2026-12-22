<?php
/**
 * HTML an AI writes into places printed as they are (Elementor settings, post meta, ECS styles). Scripts and iframes are
 * saved, and script_added says so (AICOM_Script_Watch). Where they are not allowed (see blocked_by()) they are taken out
 * and the rest is kept, video and map embeds from YouTube, Vimeo and Google Maps included (EMBEDS).
 * Texts that were already there stay as they are, so sending a page back with one change doesn't break the rest.
 */
defined( 'ABSPATH' ) || exit;

class AICOM_Html {

    /** On multisite: set by a network administrator (AICOM → Safety), for every site in the network. */
    const NETWORK_OPTION = 'aicom_network_allow_scripts';

    /** What keeps scripts and iframes from being saved with this key: '' (nothing), 'key', 'network' or 'site'. */
    public static function blocked_by( array $key_record ): string {
        if ( AICOM_Policy_Engine::no_scripts( $key_record ) ) {
            return 'key';
        }
        if ( is_multisite() && ! get_site_option( self::NETWORK_OPTION ) ) {
            return 'network';
        }
        return defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML ? 'site' : '';
    }

    public static function unfiltered( array $key_record ): bool {
        return self::blocked_by( $key_record ) === '';
    }

    /**
     * $value with every text in it cleaned, however deep, inside JSON too.
     *
     * @param mixed $value
     * @param mixed $current what is stored there now
     * @param array $removed what was taken out, for notice(); empty when nothing was
     * @param string $name   the setting or meta key it goes in
     */
    public static function clean( $value, array $key_record, $current = null, ?array &$removed = null, string $name = '' ) {
        $removed = (array) $removed;
        if ( self::unfiltered( $key_record ) ) {
            return $value;
        }
        $known = [];
        self::collect( $current, $known );
        return self::walk( $value, $known, $removed, $name );
    }

    /**
     * For `notices`: what was taken out, why, and what to do instead.
     *
     * @param string[] $removed from clean()
     */
    public static function notice( array $removed, array $key_record ): array {
        $removed = array_values( array_unique( $removed ) );
        $why     = [
            'key'     => 'This API key is set not to save them; the site admin can change that in AICOM → API Keys.',
            'network' => 'On this network a network administrator has to allow them first, in AICOM → Safety.',
            'site'    => 'This site turns them off for everyone, with DISALLOW_UNFILTERED_HTML in wp-config.php.',
        ][ self::blocked_by( $key_record ) ] ?? '';
        $instead = in_array( self::FRAMES, $removed, true )
            ? ' Embeds from YouTube (/embed/), Vimeo (player.vimeo.com/video/) and Google Maps (Share → Embed a map) are kept; for another site use a link.'
            : ' For a form or an interactive part use an Elementor widget made for it.';
        return AICOM_Notices::make( 'warn', 'html_filtered', 'Some code was taken out and the rest was saved. ' . $why . $instead, $removed );
    }

    private static function walk( $v, array $known, array &$removed, string $name, int $depth = 0 ) {
        if ( is_array( $v ) ) {
            foreach ( $v as $k => $item ) {
                $v[ $k ] = self::walk( $item, $known, $removed, is_int( $k ) ? $name : (string) $k, $depth );
            }
            return $v;
        }
        if ( ! is_string( $v ) || isset( $known[ md5( $v ) ] ) ) {
            return $v;
        }
        $data = $depth < 4 ? self::json( $v ) : null;
        if ( $data !== null ) {
            $clean = self::walk( $data, $known, $removed, $name, $depth + 1 );
            return $clean === $data ? $v : (string) wp_json_encode( $clean );
        }
        return self::text( $v, $removed, $name );
    }

    private const FRAMES = 'an iframe from another address';

    /** Addresses an iframe may show, whole: https, exactly these hosts, only their embed pages. */
    private const EMBEDS = [
        '~^https://(?:www\.)?youtube(?:-nocookie)?\.com/embed/[\w-]+/?(?:[?#][^\s"\'<>\\\\]*)?$~iD',
        '~^https://player\.vimeo\.com/video/\d+(?:/\w+)?/?(?:[?#][^\s"\'<>\\\\]*)?$~iD',
        '~^https://www\.google\.com/maps/embed(?:/v1/(?:place|view|directions|streetview|search))?\?[^\s"\'<>\\\\]+$~iD',
    ];

    private static function text( string $s, array &$removed, string $name ): string {
        // Only where an address goes: "JavaScript: a guide" is a fine title.
        $plain = (string) preg_replace( '/[\x00-\x20]+/', '', html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( preg_match( '/url|link|href|src/i', $name ) && preg_match( '/^(?:javascript:|vbscript:|data:text\/html)/i', $plain ) ) {
            $removed[] = 'an address that runs code (javascript:)';
            return '';
        }
        if ( strpos( $s, '<' ) === false ) {
            return $s; // no tag can come out of it; "A & B" stays as written
        }
        // With their content, or it would show up as text on the page. Whatever this leaves still goes through kses.
        $clean = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $s );
        $clean = wp_kses( $clean, self::allowed() );
        $clean = self::keep_embeds( $clean );
        $bare  = static fn( string $h ): string => (string) preg_replace( '/[\s"\'\/;]+/', '', html_entity_decode( $h, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( $bare( $clean ) !== $bare( $s ) ) { // not only &amp; for & and other quotes
            $before = count( $removed );
            foreach ( [ '#<script\b#i' => 'a script', '#<style\b#i' => 'a style block', '#<(?:form|input|select|button)\b#i' => 'form fields', '#<[^>]*\son\w+\s*=#i' => 'event handlers (onclick and the like)' ] as $re => $label ) {
                if ( preg_match_all( $re, $s ) > preg_match_all( $re, $clean ) ) {
                    $removed[] = $label;
                }
            }
            if ( preg_match_all( '#<iframe\b#i', $s ) > preg_match_all( '#<iframe\b#i', $clean ) ) {
                $removed[] = self::FRAMES;
            }
            if ( count( $removed ) === $before ) {
                $removed[] = 'HTML tags or attributes WordPress doesn\'t allow in posts';
            }
        }
        return $clean;
    }

    /** What wp_kses_post() allows, and iframes; keep_embeds() then decides which. */
    private static function allowed(): array {
        $all  = wp_kses_allowed_html( 'post' );
        $attr = [ 'src', 'width', 'height', 'title', 'style', 'class', 'id', 'loading', 'allow', 'allowfullscreen', 'webkitallowfullscreen', 'mozallowfullscreen', 'referrerpolicy', 'frameborder', 'scrolling', 'marginheight', 'marginwidth', 'align', 'aria-label', 'aria-hidden', 'tabindex' ];
        $all['iframe'] = array_fill_keys( $attr, true );
        return $all;
    }

    /** $html comes from wp_kses(): whole tags, quoted values without "<" or ">". Keeps the iframes of EMBEDS, empty inside. */
    private static function keep_embeds( string $html ): string {
        if ( stripos( $html, '<iframe' ) === false ) {
            return (string) preg_replace( '#</iframe[^>]*>#i', '', $html );
        }
        $kept = [];
        $html = (string) preg_replace_callback( '#<iframe\b([^>]*)>.*?</iframe[^>]*>#is', static function ( array $m ) use ( &$kept ): string {
            $src = preg_match_all( '#(?:^|\s)src\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $m[1], $s, PREG_SET_ORDER ) === 1 ? html_entity_decode( $s[0][2] ?? $s[0][1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
            foreach ( self::EMBEDS as $re ) {
                if ( preg_match( $re, $src ) ) {
                    $kept[] = '<iframe' . rtrim( $m[1], " /" ) . '></iframe>';
                    return '<iframe>'; // its place
                }
            }
            return '';
        }, $html );
        // A tag left without its pair would hide the rest of the page.
        $parts = preg_split( '#<iframe>#', $html );
        $out   = '';
        foreach ( $parts as $i => $part ) {
            $out .= ( $i ? array_shift( $kept ) : '' ) . preg_replace( '#</?iframe[^>]*>#i', '', $part );
        }
        return $out;
    }

    private static function collect( $v, array &$known, int $depth = 0 ): void {
        if ( is_array( $v ) ) {
            foreach ( $v as $item ) {
                self::collect( $item, $known, $depth );
            }
        } elseif ( is_string( $v ) && $v !== '' ) {
            $known[ md5( $v ) ] = true;
            $data               = $depth < 4 ? self::json( $v ) : null;
            if ( $data !== null ) {
                self::collect( $data, $known, $depth + 1 );
            }
        }
    }

    private static function json( string $s ): ?array {
        if ( ! preg_match( '/^\s*[\[{]/', $s ) ) {
            return null;
        }
        $data = json_decode( $s, true );
        return is_array( $data ) ? $data : null;
    }
}
