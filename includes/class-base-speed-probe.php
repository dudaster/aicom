<?php
/**
 * The speed check's timing code. Loaded only in AICOM's own request for the home page, after AICOM_Base_Speed took its
 * one-time token — never in a visitor's request. The numbers go to a transient, not into the page or its headers.
 *
 * A plugin's time is its loading plus its callbacks, on every hook, each counted without what other callbacks took
 * inside it (a stack), so a plugin that fires a hook isn't charged for those who answer. Callbacks are replaced by a
 * timed copy just before their hook runs, under the same key, so remove_action() still finds them. What can't be told
 * apart is left out rather than put on someone else: plugins loaded before AICOM (their loading), a theme's templates,
 * callbacks that take an argument by reference. A plugin that calls another's function directly, without a hook, is
 * charged for it: PHP doesn't tell.
 */
defined( 'ABSPATH' ) || exit;

class AICOM_Base_Speed_Probe {

    /** The transient the numbers go to. */
    private static string $into = '';

    /** @var array<string,int> owner => nanoseconds */
    private static array $took = [];

    /** Callbacks running now: [ owner, started at, taken by callbacks inside it ]. */
    private static array $stack = [];

    /** Taken so far by callbacks that weren't inside another. */
    private static int $callbacks = 0;

    /** When the plugin (or theme) loading now began, and $callbacks at that moment. */
    private static array $mark = [ 0, 0 ];

    /** The outside request being waited for: [ host, started at ]. */
    private static ?array $waiting = null;
    private static array $http_ns    = [];
    private static array $http_count = [];

    private static bool $session       = false;
    private static ?string $session_by = null;

    /** Folder => what lives there, for owner(). */
    private static array $roots  = [];
    private static array $owners = [];

    public static function start( string $into ): void {
        self::$into    = $into;
        self::$session = self::session_on();
        foreach ( [ 'mu' => WPMU_PLUGIN_DIR, 'plugin' => WP_PLUGIN_DIR, 'theme' => get_theme_root() ] as $kind => $dir ) {
            foreach ( array_filter( [ $dir, realpath( $dir ) ] ) as $d ) { // PHP reports files by their real path
                self::$roots[ trailingslashit( wp_normalize_path( $d ) ) ] = $kind;
            }
        }
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name cache plugins agreed on: this copy of the page isn't for anyone.
        }

        add_action( 'all', [ __CLASS__, 'wrap' ] );
        foreach ( [ 'network_plugin_loaded', 'plugin_loaded' ] as $hook ) {
            add_action( $hook, [ __CLASS__, 'plugin_loaded' ], PHP_INT_MIN );
            add_action( $hook, [ __CLASS__, 'mark' ], PHP_INT_MAX );
        }
        add_action( 'muplugins_loaded', [ __CLASS__, 'mark' ], PHP_INT_MAX ); // between a network's plugins and the site's
        add_action( 'setup_theme', [ __CLASS__, 'mark' ], PHP_INT_MAX );
        add_action( 'after_setup_theme', [ __CLASS__, 'theme_loaded' ], PHP_INT_MIN );
        add_filter( 'pre_http_request', [ __CLASS__, 'http_starts' ], PHP_INT_MAX, 3 );
        add_action( 'http_api_debug', [ __CLASS__, 'http_ends' ], PHP_INT_MIN, 0 );
        add_action( 'shutdown', [ __CLASS__, 'unwind' ], PHP_INT_MIN );
        add_action( 'shutdown', [ __CLASS__, 'finish' ], 2 ); // WordPress sends what is still buffered at 1
        self::mark();
    }

    // ── loading ───────────────────────────────────────────────────────────

    public static function mark(): void {
        self::$mark = [ hrtime( true ), self::$callbacks ];
    }

    /** What loaded since the mark was $owner; callbacks that ran meanwhile are counted on their own. */
    private static function loaded( string $owner ): void {
        self::charge( $owner, hrtime( true ) - self::$mark[0] - ( self::$callbacks - self::$mark[1] ) );
        self::watch_session( $owner );
    }

    public static function plugin_loaded( $file ): void {
        self::loaded( self::owner( (string) $file ) );
    }

    public static function theme_loaded(): void {
        self::loaded( 'theme:' . get_stylesheet() );
    }

    // ── callbacks ─────────────────────────────────────────────────────────

    /** Before a hook runs (WordPress's 'all'): its callbacks not seen yet are replaced by timed ones. */
    public static function wrap( $hook ): void {
        global $wp_filter;
        $h = $wp_filter[ $hook ] ?? null;
        if ( ! $h instanceof WP_Hook ) {
            return;
        }
        foreach ( $h->callbacks as $priority => $callbacks ) {
            foreach ( $callbacks as $key => $cb ) {
                if ( isset( $cb['aicom_seen'] ) ) {
                    continue;
                }
                $cb['aicom_seen'] = true;
                $owner            = self::owner_of( $cb['function'] );
                if ( $owner !== '' ) {
                    $cb['function'] = self::timed( $cb['function'], $owner, $hook );
                }
                $h->callbacks[ $priority ][ $key ] = $cb;
            }
        }
    }

    /** The same callback — arguments, return value, exceptions — with its time counted. */
    private static function timed( $callback, string $owner, string $hook ): Closure {
        return static function ( ...$args ) use ( $callback, $owner, $hook ) {
            self::$stack[] = [ $owner, hrtime( true ), 0 ];
            try {
                return call_user_func_array( $callback, $args );
            } finally {
                self::leave();
                self::watch_session( $owner );
                self::wrap( $hook ); // it may have added callbacks that run later on this same hook
            }
        };
    }

    private static function leave(): void {
        [ $owner, $started, $inside ] = array_pop( self::$stack );
        $took = hrtime( true ) - $started;
        self::charge( $owner, $took - $inside );
        if ( self::$stack ) {
            self::$stack[ count( self::$stack ) - 1 ][2] += $took;
        } else {
            self::$callbacks += $took;
        }
    }

    private static function charge( string $owner, int $ns ): void {
        if ( $owner !== '' ) {
            self::$took[ $owner ] = ( self::$took[ $owner ] ?? 0 ) + max( 0, $ns );
        }
    }

    // ── whose is it ───────────────────────────────────────────────────────

    /** The plugin or theme a callback belongs to; '' for WordPress's own and for one that can't be timed. */
    private static function owner_of( $callback ): string {
        try {
            if ( is_string( $callback ) && strpos( $callback, '::' ) ) {
                $callback = explode( '::', $callback, 2 );
            }
            if ( is_array( $callback ) ) {
                if ( $callback[0] === __CLASS__ ) {
                    return '';
                }
                $of   = new ReflectionClass( $callback[0] ); // the object's class, not where an inherited method was written
                $call = $of->hasMethod( $callback[1] ) ? $of->getMethod( $callback[1] ) : null; // null: __call()
            } elseif ( is_object( $callback ) && ! $callback instanceof Closure ) {
                $of   = new ReflectionClass( $callback );
                $call = $of->getMethod( '__invoke' );
            } else {
                $of   = new ReflectionFunction( $callback );
                $call = $of;
            }
        } catch ( ReflectionException $e ) {
            return '';
        }
        foreach ( $call ? $call->getParameters() : [] as $param ) {
            if ( $param->isPassedByReference() ) {
                return ''; // a timed copy would hand it a value, and what it writes there would be lost
            }
        }
        return self::owner( (string) $of->getFileName() );
    }

    /** A file's plugin folder, 'mu-plugins' or 'theme:<folder>'; '' for anything else. */
    private static function owner( string $file ): string {
        if ( ! isset( self::$owners[ $file ] ) ) {
            $path = wp_normalize_path( $file );
            foreach ( (array) ( $GLOBALS['wp_plugin_paths'] ?? [] ) as $dir => $real ) { // plugins that are symlinks
                if ( strpos( $path, trailingslashit( $real ) ) === 0 ) {
                    $path = $dir . substr( $path, strlen( $real ) );
                }
            }
            self::$owners[ $file ] = '';
            foreach ( self::$roots as $root => $kind ) {
                if ( strpos( $path, $root ) === 0 ) {
                    $folder = basename( (string) strtok( substr( $path, strlen( $root ) ), '/' ), '.php' );
                    self::$owners[ $file ] = [ 'mu' => 'mu-plugins', 'plugin' => $folder, 'theme' => "theme:$folder" ][ $kind ];
                    break;
                }
            }
        }
        return self::$owners[ $file ];
    }

    // ── sessions ──────────────────────────────────────────────────────────

    private static function session_on(): bool {
        return function_exists( 'session_status' ) && session_status() === PHP_SESSION_ACTIVE;
    }

    /** After $owner ran: a session that wasn't there before is its doing. */
    private static function watch_session( string $owner ): void {
        if ( ! self::$session && self::session_on() ) {
            self::$session    = true;
            self::$session_by = $owner;
        }
    }

    // ── outside services ──────────────────────────────────────────────────

    /** Last on pre_http_request: a request nothing answered in WordPress's place is about to leave. */
    public static function http_starts( $pre, $args, $url ) {
        self::$waiting = $pre === false ? [ self::outside_host( (string) $url ), hrtime( true ) ] : null;
        return $pre;
    }

    public static function http_ends(): void {
        if ( self::$waiting && self::$waiting[0] !== '' ) {
            [ $host, $started ]         = self::$waiting;
            self::$http_ns[ $host ]    = ( self::$http_ns[ $host ] ?? 0 ) + hrtime( true ) - $started;
            self::$http_count[ $host ] = ( self::$http_count[ $host ] ?? 0 ) + 1;
        }
        self::$waiting = null;
    }

    /** An address's host; '' for this site and for the server's own network. */
    private static function outside_host( string $url ): string {
        $host_of = static fn( string $u ): string => (string) preg_replace( '/^www\./', '', strtolower( trim( (string) wp_parse_url( $u, PHP_URL_HOST ), '[]' ) ) );
        $host    = $host_of( $url );
        if ( in_array( $host, [ $host_of( home_url() ), $host_of( site_url() ) ], true ) ) {
            return '';
        }
        $public = filter_var( $host, FILTER_VALIDATE_IP )
            ? filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE )
            : strpos( $host, '.' );
        return $public ? $host : '';
    }

    // ── the end ───────────────────────────────────────────────────────────

    /** A callback that ended the request (it printed the page and called exit) is still running here. */
    public static function unwind(): void {
        while ( self::$stack ) {
            self::watch_session( self::$stack[ count( self::$stack ) - 1 ][0] );
            self::leave();
        }
    }

    public static function finish(): void {
        remove_action( 'all', [ __CLASS__, 'wrap' ] );
        $ms      = static fn( int $ns ): float => round( $ns / 1e6, 2 );
        $started = (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? $GLOBALS['timestart'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- PHP's own clock, cast to a number.
        unset( self::$took[ self::owner( AICOM_DIR . 'aicom.php' ) ] );
        set_transient( self::$into, [
            'total_ms'   => round( ( microtime( true ) - $started ) * 1000, 2 ),
            'queries'    => (int) get_num_queries(),
            'session'    => self::$session,
            'session_by' => self::$session_by,
            'plugins'    => array_map( $ms, self::$took ),
            'http_ms'    => array_map( $ms, self::$http_ns ),
            'http_count' => self::$http_count,
            'page_cache' => AICOM_Base_Speed::page_cache(),
            'opcache'    => AICOM_Base_Speed::opcache(),
        ], MINUTE_IN_SECONDS );
    }
}
