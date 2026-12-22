<?php
/**
 * Speed check: what takes the time when this site is slow, for AICOMBase (inspection kind `performance`, PROTOCOL §7a).
 *
 * Loaded only on a site connected to AICOMBase: every caller asks AICOM_Base_State::is_connected() first. It runs when
 * AICOMBase asks (at most once in 12 hours) and says in its heartbeat answers that it reads the result. Connecting
 * allows it: the Connect card and the readme say what is sent. An administrator can turn it off on AICOM → AICOMBase,
 * and it stays off after a disconnect and a new connection.
 *
 * No visitor's request is ever measured. AICOM loads its own home page, up to three times, each with a one-time token
 * in a header; only the request that carries it loads the timing code (AICOM_Base_Speed_Probe), which leaves its
 * numbers in a transient. Sent: plugin and theme names with their times, counts, the page cache in use, the hosts of
 * outside services. Never sent: addresses, queries, option names, anything about visitors.
 */
defined( 'ABSPATH' ) || exit;

class AICOM_Base_Speed {

    const FEATURE = 'inspect.performance';
    const HEADER  = 'X-AICOM-Speed'; // read in aicom.php

    private const TRANSIENT = 'aicom_speed_'; // + the start of the token's hash; + '_s' for the numbers
    private const RUNS      = 3;
    private const TIMEOUT   = 15; // seconds, one page
    private const BUDGET    = 25; // seconds, all of them
    private const EVERY     = 12 * HOUR_IN_SECONDS;

    /** Slugs of plugins that may cache pages without AICOM being able to tell (an object cache doesn't). */
    private const MAYBE_CACHE = '/^(?!.*(?:redis|memcach|object-cache)).*(?:cach|varnish|nginx|cloudflare|breeze|hummingbird|swift-performance|nitropack|flying-press)/i';

    // ── on or off ───────────────────────────────────────────────────────────

    public static function allowed(): bool {
        wp_cache_delete( AICOM_Base_State::OPT_SPEED, 'options' ); // an administrator may have just turned it off in another request
        wp_cache_delete( 'notoptions', 'options' );
        return get_option( AICOM_Base_State::OPT_SPEED ) !== 'off';
    }

    public static function allow( bool $on ): void {
        if ( $on ) {
            delete_option( AICOM_Base_State::OPT_SPEED );
        } else {
            update_option( AICOM_Base_State::OPT_SPEED, 'off', false );
        }
    }

    /** Checked when AICOMBase asks, and again before each page is loaded. */
    private static function may_run(): bool {
        wp_cache_delete( AICOM_Base_State::OPT, 'options' );
        return AICOM_Base_State::is_connected()
            && ! AICOM_Base_State::is_paused()
            && AICOM_Base_Heartbeat::effective_lock() !== 'hard'
            && AICOM_Base_State::base_supports( self::FEATURE )
            && self::allowed();
    }

    /** Why the check is refused now, or '' when it can run. */
    public static function refusal(): string {
        if ( ! self::may_run() ) {
            return 'not_allowed';
        }
        return time() - (int) AICOM_Base_State::get( 'speed_checked_at', 0 ) < self::EVERY ? 'too_soon' : '';
    }

    // ── the check ─────────────────────────────────────────────────────────

    /** The inspection's result. What can't be told is null or left out, never guessed. */
    public static function collect(): array {
        AICOM_Base_State::update( [ 'speed_checked_at' => time() ] ); // before measuring: a run that dies isn't repeated at once
        $samples = self::measure();
        // As the home page sees them; from here only when it couldn't be loaded.
        $seen = $samples ? end( $samples ) : [ 'page_cache' => self::page_cache(), 'opcache' => self::opcache() ];
        return [
            'page_cache'      => $seen['page_cache'],
            'opcache_enabled' => $seen['opcache'],
            'autoload'        => self::autoload(),
            'sample'          => $samples ? self::summary( $samples ) : null,
        ];
    }

    /** Loads the home page up to RUNS times, one after the other. @return array[] what the probe measured each time */
    private static function measure(): array {
        $started = microtime( true );
        $url     = home_url( '/' );
        $samples = [];
        $hops    = 0;
        while ( count( $samples ) < self::RUNS ) {
            $left = self::BUDGET - ( microtime( true ) - $started );
            if ( $left < 1 || ! self::may_run() ) {
                break;
            }
            $token = bin2hex( random_bytes( 32 ) );
            $hash  = hash( 'sha256', $token );
            $name  = self::TRANSIENT . substr( $hash, 0, 16 );
            set_transient( $name, $hash, MINUTE_IN_SECONDS );
            $res = wp_remote_get( add_query_arg( 'aicom_speed', substr( $hash, -12 ), $url ), [ // a new address each time, so no page cache answers
                'timeout'     => min( self::TIMEOUT, $left ),
                'redirection' => 0, // the token works once: a redirect is followed below, with a new one
                'cookies'     => [],
                'headers'     => [ self::HEADER => $token ],
                'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter for requests to itself.
            ] );
            delete_transient( $name );
            if ( is_wp_error( $res ) ) {
                break; // the server doesn't let the site load itself, or the page takes too long
            }
            $code   = (int) wp_remote_retrieve_response_code( $res );
            $sample = self::take( $name . '_s', $code === 200 );
            if ( $code >= 300 && $code < 400 && $hops < 2 ) {
                $url = self::redirect_target( $res, $url );
                ++$hops;
                if ( $url !== '' ) {
                    continue;
                }
            }
            if ( $code !== 200 || ! $sample ) {
                break;
            }
            $samples[] = $sample;
        }
        return $samples;
    }

    /** Where a redirect leads, when that is still this site; else ''. */
    private static function redirect_target( array $res, string $from ): string {
        $to   = (array) wp_remote_retrieve_header( $res, 'location' );
        $to   = WP_Http::make_absolute_url( (string) end( $to ), $from );
        $host = static fn( string $u ): string => (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) );
        return in_array( wp_parse_url( $to, PHP_URL_SCHEME ), [ 'http', 'https' ], true ) && $host( $to ) === $host( $from ) ? $to : '';
    }

    /**
     * Reads and deletes what the probe left. It writes at the end of its request, which can be a moment after the page
     * arrived (hosts that send the page first and finish after), hence the short wait.
     */
    private static function take( string $name, bool $wait ): ?array {
        $until = microtime( true ) + ( $wait ? 2 : 0 );
        while ( true ) {
            if ( wp_using_ext_object_cache() ) {
                $sample = wp_cache_get( $name, 'transient', true );
            } else {
                foreach ( [ "_transient_$name", "_transient_timeout_$name", 'notoptions' ] as $key ) {
                    wp_cache_delete( $key, 'options' ); // written by another request
                }
                $sample = get_transient( $name );
            }
            if ( is_array( $sample ) ) {
                delete_transient( $name );
                return $sample;
            }
            if ( microtime( true ) >= $until ) {
                return null;
            }
            usleep( 100000 );
        }
    }

    // ── the measured request ──────────────────────────────────────────────

    /** Called while plugins load, for a request with the header: starts the probe when its token is good, once. */
    public static function open_probe( string $token ): void {
        if ( ! preg_match( '/^[0-9a-f]{64}$/', $token ) || ! self::allowed() ) {
            return;
        }
        $hash = hash( 'sha256', $token );
        $name = self::TRANSIENT . substr( $hash, 0, 16 );
        // Deleting it is the claim: of two requests with the same token, one gets it.
        if ( hash_equals( $hash, (string) get_transient( $name ) ) && delete_transient( $name ) ) {
            AICOM_Base_Speed_Probe::start( $name . '_s' );
        }
    }

    // ── what the site has ─────────────────────────────────────────────────

    /**
     * The page cache in WordPress and whether it really caches pages: the plugins AICOM_Cache_Buster knows, each asked
     * its own way. enabled null: can't tell (another plugin that may cache pages); false with no name: there is none.
     */
    public static function page_cache(): array {
        $on      = defined( 'WP_CACHE' ) && WP_CACHE;
        $drop_in = $on && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' );
        $found   = [];
        try {
            if ( has_action( 'litespeed_purge_all' ) ) { // its constant for "on, and the server can"
                $found['LiteSpeed Cache'] = defined( 'LITESPEED_ON' ) ? true : ( PHP_SAPI === 'cli' ? null : false );
            }
            if ( class_exists( 'WpFastestCache' ) ) {
                $o = json_decode( (string) get_option( 'WpFastestCache', '' ), true );
                $found['WP Fastest Cache'] = ! empty( $o['wpFastestCacheStatus'] );
            }
            if ( function_exists( 'wp_cache_clear_cache' ) ) {
                $found['WP Super Cache'] = isset( $GLOBALS['cache_enabled'] ) ? $on && $GLOBALS['cache_enabled'] : null;
            }
            if ( function_exists( 'rocket_clean_domain' ) ) { // no switch of its own: it caches through the drop-in
                $found['WP Rocket'] = $drop_in;
            }
            if ( class_exists( 'WPO_Page_Cache' ) ) {
                $found['WP-Optimize'] = method_exists( 'WPO_Page_Cache', 'is_enabled' ) ? (bool) WPO_Page_Cache::instance()->is_enabled() : null;
            }
            if ( defined( 'W3TC' ) ) {
                $found['W3 Total Cache'] = null;
                if ( method_exists( '\W3TC\Dispatcher', 'config' ) ) {
                    $found['W3 Total Cache'] = \W3TC\Dispatcher::config()->get_boolean( 'pgcache.enabled' );
                }
            }
        } catch ( \Throwable $e ) {
            return [ 'enabled' => null, 'name' => null ];
        }
        foreach ( [ true, null, false ] as $state ) {
            $name = array_search( $state, $found, true );
            if ( $name !== false ) {
                return [ 'enabled' => $state, 'name' => $name ];
            }
        }
        $active = array_merge( (array) get_option( 'active_plugins', [] ), is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) : [] );
        return [ 'enabled' => $drop_in || preg_grep( self::MAYBE_CACHE, $active ) ? null : false, 'name' => null ];
    }

    /** Whether OPcache works for the site's pages; null when PHP doesn't say. */
    public static function opcache(): ?bool {
        if ( PHP_SAPI === 'cli' || ! function_exists( 'opcache_get_status' ) || (string) ini_get( 'opcache.restrict_api' ) !== '' ) {
            return null;
        }
        $status = opcache_get_status( false );
        if ( is_array( $status ) && isset( $status['opcache_enabled'] ) ) {
            return (bool) $status['opcache_enabled'];
        }
        return ini_get( 'opcache.enable' ) ? null : false;
    }

    /** Size and number of the options WordPress loads on every page. */
    private static function autoload(): array {
        global $wpdb;
        $known  = 'wp_autoload_values_to_autoload'; // WordPress 6.6
        $values = function_exists( $known ) ? $known() : [ 'yes' ];
        $in     = implode( ',', array_fill( 0, count( $values ), '%s' ) );
        $row    = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(LENGTH(option_value)) AS bytes, COUNT(*) AS n FROM {$wpdb->options} WHERE autoload IN ($in)", $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        return [ 'bytes' => (int) ( $row->bytes ?? 0 ), 'count' => (int) ( $row->n ?? 0 ) ];
    }

    // ── summary ───────────────────────────────────────────────────────────

    /** Medians over the runs; what a run didn't have counts as 0 there. */
    private static function summary( array $samples ): array {
        $plugins = [];
        foreach ( self::medians( array_column( $samples, 'plugins' ) ) as $slug => $ms ) {
            $plugins[] = [ 'slug' => (string) $slug, 'name' => self::name_of( (string) $slug ), 'ms' => $ms ];
        }
        $http   = [];
        $counts = self::medians( array_column( $samples, 'http_count' ) );
        foreach ( self::medians( array_column( $samples, 'http_ms' ) ) as $host => $ms ) {
            $http[] = [ 'host' => (string) $host, 'ms' => $ms, 'count' => max( 1, $counts[ $host ] ?? 1 ) ];
        }
        $by = array_values( array_filter( array_column( $samples, 'session_by' ) ) );
        return [
            'runs'            => count( $samples ),
            'total_ms'        => self::median( array_column( $samples, 'total_ms' ) ),
            'queries'         => self::median( array_column( $samples, 'queries' ) ),
            'session_started' => in_array( true, array_column( $samples, 'session' ), true ),
            'session_by'      => $by ? self::name_of( $by[0] ) : null,
            'plugins'         => array_slice( $plugins, 0, 20 ),
            'http'            => array_slice( $http, 0, 10 ),
        ];
    }

    /** @param array[] $runs name => number, one list per run. @return array<string,int> the largest first, without zeros */
    private static function medians( array $runs ): array {
        $out = [];
        foreach ( array_keys( array_replace( [], ...$runs ) ) as $name ) {
            $out[ $name ] = self::median( array_map( static fn( array $r ) => $r[ $name ] ?? 0, $runs ) );
        }
        $out = array_filter( $out );
        arsort( $out );
        return $out;
    }

    private static function median( array $n ): int {
        sort( $n );
        $half = intdiv( count( $n ), 2 );
        return (int) round( count( $n ) % 2 ? $n[ $half ] : ( $n[ $half - 1 ] + $n[ $half ] ) / 2 );
    }

    /** The name people know a slug by: the plugin's or the theme's own. */
    private static function name_of( string $slug ): string {
        $name = $slug;
        if ( $slug === 'mu-plugins' ) {
            $name = 'Must-use plugins';
        } elseif ( strpos( $slug, 'theme:' ) === 0 ) {
            $theme = wp_get_theme( substr( $slug, 6 ) );
            $name  = $theme->exists() ? (string) $theme->get( 'Name' ) : substr( $slug, 6 );
        } else {
            if ( ! function_exists( 'get_plugins' ) ) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            foreach ( get_plugins() as $file => $data ) {
                if ( strtok( $file, '/' ) === $slug || $file === "$slug.php" ) {
                    $name = (string) $data['Name'];
                    if ( is_plugin_active( $file ) ) {
                        break; // a folder can hold several plugins
                    }
                }
            }
        }
        return mb_substr( trim( wp_strip_all_tags( $name ) ), 0, 80 );
    }
}
