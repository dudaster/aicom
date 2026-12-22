<?php
/**
 * HTML an AI writes into places printed as they are (Elementor settings, post meta): scripts, event handlers, iframes
 * and forms are taken out, as WordPress does for users without unfiltered_html — unless the key holds that permission.
 * Texts that were already there stay as they are, so sending a page back with one change doesn't break the rest.
 */
defined( 'ABSPATH' ) || exit;

class AICOM_Html {

    const SCOPE = 'write.unfiltered_html';

    /** On multisite and with DISALLOW_UNFILTERED_HTML WordPress refuses it to a site's administrators too. */
    public static function unfiltered( array $key_record ): bool {
        return ! is_multisite()
            && ! ( defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML )
            && AICOM_Auth::check_scopes( $key_record, [ self::SCOPE ] );
    }

    /**
     * $value with every text in it cleaned, however deep, inside JSON too.
     *
     * @param mixed $value
     * @param mixed $current what is stored there now
     * @param bool  $removed set to true when something was taken out
     * @param string $name   the setting or meta key it goes in
     */
    public static function clean( $value, array $key_record, $current = null, ?bool &$removed = null, string $name = '' ) {
        $removed = (bool) $removed;
        if ( self::unfiltered( $key_record ) ) {
            return $value;
        }
        $known = [];
        self::collect( $current, $known );
        return self::walk( $value, $known, $removed, $name );
    }

    /** For `notices`, when something was taken out. */
    public static function notice(): array {
        return [
            'level' => 'warn',
            'code'  => 'html_filtered',
            'text'  => 'Scripts, iframes, forms or event handlers were taken out of the HTML before saving. To keep them, the site admin has to allow "' . self::SCOPE . '" on this API key.',
        ];
    }

    private static function walk( $v, array $known, bool &$removed, string $name, int $depth = 0 ) {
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

    private static function text( string $s, bool &$removed, string $name ): string {
        // Only where an address goes: "JavaScript: a guide" is a fine title.
        $plain = (string) preg_replace( '/[\x00-\x20]+/', '', html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( preg_match( '/url|link|href|src/i', $name ) && preg_match( '/^(?:javascript:|vbscript:|data:text\/html)/i', $plain ) ) {
            $removed = true;
            return '';
        }
        if ( strpos( $s, '<' ) === false ) {
            return $s; // no tag can come out of it; "A & B" stays as written
        }
        $clean = wp_kses_post( $s );
        $bare  = static fn( string $h ): string => (string) preg_replace( '/[\s"\'\/;]+/', '', html_entity_decode( $h, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( $bare( $clean ) !== $bare( $s ) ) { // not only &amp; for & and other quotes
            $removed = true;
        }
        return $clean;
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
