<?php
/**
 * Scripts and iframes a tool call added: found by comparing what the change journal read before and after, so every
 * write tool is covered. The call's result carries a `script_added` notice (page and source domain), the activity log
 * keeps it, and wp-admin shows it until someone dismisses it — unless AICOMBase ran the call and shows it itself.
 */
defined( 'ABSPATH' ) || exit;

class AICOM_Script_Watch {

    const CODE   = 'script_added';
    const OPTION = 'aicom_script_notices';

    private const MAX_KEPT  = 20;
    private const MAX_ITEMS = 50;

    /**
     * @param array $entries of AICOM_Change_Journal::stop()
     * @return string[] one line for each new script or iframe: where, what, from which domain
     */
    public static function added( array $entries ): array {
        $out = [];
        foreach ( $entries as $e ) {
            $made  = ( $e['op'] ?? '' ) === 'create' && in_array( $e['k'], [ 'post', 'term', 'user', 'comment' ], true );
            $after = $made ? self::whole( $e['k'], (int) $e['id'] ) : ( $e['a'] ?? null );
            if ( $e['k'] === 'file' || $after === null ) {
                continue;
            }
            $new = self::scan( $after );
            if ( $new ) {
                $new = array_diff_key( $new, self::scan( $made ? null : ( $e['b'] ?? null ) ) );
            }
            foreach ( $new as $what ) {
                $out[] = self::where( $e ) . ': ' . $what;
            }
        }
        return array_slice( array_values( array_unique( $out ) ), 0, self::MAX_ITEMS );
    }

    /** Tells the owner; returns the notice for the call's result. */
    public static function report( array $items, string $tool, string $key_label ): array {
        $n = AICOM_Notices::make(
            'warn',
            self::CODE,
            'This change added a script or iframe, which runs in the browser of everyone who opens the page. Tell the person you work for what it is and where it comes from. Restore session takes it out again.',
            $items
        );
        if ( AICOM_Base_Executor::$running && AICOM_Base_State::base_supports( 'notices' ) ) {
            return $n;
        }
        $session = (int) AICOM_Tool_Router::$current_session_id;
        $kept    = self::kept();
        array_unshift( $kept, [ 'id' => wp_generate_password( 12, false ), 'at' => time(), 'tool' => $tool, 'key' => $key_label, 'session' => $session, 'items' => $items ] );
        update_option( self::OPTION, array_slice( $kept, 0, self::MAX_KEPT ), false );

        AICOM_Base_Events::site_notice(
            'warn',
            self::CODE,
            __( 'AI added a script or iframe to this site.', 'aicom' ),
            [
                'title'      => __( 'Script or iframe added', 'aicom' ),
                'items'      => $items,
                'category'   => 'security',
                'session_id' => $session ? AICOM_Sessions::base_id_of( $session ) : '',
            ]
        );
        return $n;
    }

    // ── wp-admin ──────────────────────────────────────────────────────────

    public static function kept(): array {
        $kept = get_option( self::OPTION, [] );
        return is_array( $kept ) ? $kept : [];
    }

    /** The scripts and iframes a row of the activity log is about. */
    public static function in_log( array $row ): array {
        $summary = strpos( (string) ( $row['result_summary_json'] ?? '' ), self::CODE ) !== false ? json_decode( $row['result_summary_json'], true ) : null;
        return array_filter( (array) ( $summary[ self::CODE ] ?? [] ), 'is_string' );
    }

    /** Forget one notice, those of a restored session, or (both empty) all of them. */
    public static function forget( string $id = '', int $session = 0 ): void {
        $left = $id === '' && ! $session ? [] : array_values( array_filter(
            self::kept(),
            static fn( $n ) => ! ( ( $id !== '' && ( $n['id'] ?? '' ) === $id ) || ( $session && (int) ( $n['session'] ?? 0 ) === $session ) )
        ) );
        $left ? update_option( self::OPTION, $left, false ) : delete_option( self::OPTION );
    }

    public static function admin_notice(): void {
        $kept = current_user_can( 'manage_options' ) ? self::kept() : [];
        if ( ! $kept ) {
            return;
        }
        echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'AICOM: AI added a script or iframe to this site', 'aicom' ) . '</strong><br>'
            . esc_html__( 'It runs in the browser of everyone who opens the page. If you did not ask for it, undo it with Restore session.', 'aicom' ) . '</p><ul style="list-style:disc;margin-left:20px">';
        foreach ( array_slice( $kept, 0, 5 ) as $n ) {
            foreach ( array_slice( (array) $n['items'], 0, 5 ) as $item ) {
                echo '<li>' . esc_html( $item ) . ' <span class="description">(' . esc_html( $n['tool'] . ', ' . $n['key'] . ', ' . wp_date( 'Y-m-d H:i', (int) $n['at'] ) ) . ')</span></li>';
            }
        }
        echo '</ul>';
        $total = array_sum( array_map( static fn( $n ) => count( (array) $n['items'] ), $kept ) );
        $shown = array_sum( array_map( static fn( $n ) => min( 5, count( (array) $n['items'] ) ), array_slice( $kept, 0, 5 ) ) );
        if ( $total > $shown ) {
            /* translators: %d: how many more scripts or iframes were added */
            echo '<p>' . esc_html( sprintf( __( 'And %d more, in the activity log.', 'aicom' ), $total - $shown ) ) . '</p>';
        }
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aicom_script_seen">';
        wp_nonce_field( 'aicom_script_seen' );
        echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=aicom-audit-logs&tab=sessions' ) ) . '">' . esc_html__( 'See the sessions', 'aicom' ) . '</a> '
            . '<button class="button">' . esc_html__( 'Dismiss', 'aicom' ) . '</button></p></form></div>';
    }

    public static function handle_seen(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'aicom' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( 'aicom_script_seen' );
        self::forget();
        wp_safe_redirect( wp_get_referer() ?: admin_url() );
        exit;
    }

    // ── finding them ──────────────────────────────────────────────────────

    /** What visitors may get from something the call made. */
    private static function whole( string $kind, int $id ): array {
        $post = $kind === 'post' ? get_post( $id ) : null;
        $term = $kind === 'term' ? get_term( $id ) : null;
        return [
            $post ? [ $post->post_title, $post->post_content, $post->post_excerpt ] : [],
            $term instanceof WP_Term ? $term->description : '',
            (array) get_metadata( $kind, $id ),
        ];
    }

    /** @return array<string,string> what it is => how to say it */
    private static function scan( $v, int $depth = 0 ): array {
        if ( is_object( $v ) ) {
            $v = (array) $v;
        }
        if ( is_array( $v ) ) {
            $out = [];
            foreach ( $v as $item ) {
                $out += self::scan( $item, $depth );
            }
            return $out;
        }
        if ( ! is_string( $v ) || $depth > 6 || ! preg_match( '/<|\\\\u003c|script:/i', $v ) ) {
            return [];
        }
        if ( is_serialized( $v ) ) {
            $data = @unserialize( trim( $v ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- no objects are made.
            if ( is_array( $data ) || is_object( $data ) || is_string( $data ) ) {
                return self::scan( $data, $depth + 1 );
            }
        }
        if ( preg_match( '/^\s*[\[{"]/', $v ) ) {
            $data = json_decode( $v, true );
            if ( is_array( $data ) || is_string( $data ) ) {
                return self::scan( $data, $depth + 1 );
            }
        }
        $out = [];
        preg_match_all( '#<script\b([^>]*)>(.*?)(?:</script|$)#is', $v, $m, PREG_SET_ORDER );
        foreach ( $m as [ , $attrs, $body ] ) {
            $type = strtolower( self::attr( $attrs, 'type' ) );
            if ( preg_match( '#^application/(?:ld\+)?json$#', $type ) ) {
                continue; // data (schema.org), nothing runs
            }
            $src = self::attr( $attrs, 'src' );
            $out[ 'script|' . ( $src !== '' ? $src : md5( trim( $body ) ) ) ] = $src !== '' ? 'script from ' . self::host( $src ) : 'inline script' . self::hosts_in( $body );
        }
        preg_match_all( '#<(iframe|object|embed)\b([^>]*)#i', $v, $m, PREG_SET_ORDER );
        foreach ( $m as [ , $tag, $attrs ] ) {
            $doc = self::attr( $attrs, 'srcdoc' );
            $src = '';
            foreach ( [ 'src', 'data-src', 'data' ] as $name ) { // data-src: lazy loading
                $src = $src !== '' ? $src : self::attr( $attrs, $name );
            }
            $out[ "frame|$src|" . md5( $doc ) ] = strtolower( $tag ) . ( $doc !== '' ? ' with its own code' . self::hosts_in( $doc ) : ( $src !== '' ? ' from ' . self::host( $src ) : ' without an address' ) );
        }
        preg_match_all( '#<[a-z][^>]*?[\s"\'/](on[a-z]{3,})\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', (string) preg_replace( '#(<script\b[^>]*>).*?</script#is', '$1</script', $v ), $m, PREG_SET_ORDER );
        foreach ( $m as [ , $name, $code ] ) {
            $out[ 'on|' . md5( strtolower( $name ) . $code ) ] = 'inline script in ' . strtolower( $name ) . self::hosts_in( $code );
        }
        if ( preg_match_all( '/(?:^\s*|(?:href|src|action)\s*=\s*["\']?\s*)((?:java|vb)script:[^"\'>]*)/i', html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $m ) ) {
            foreach ( $m[1] as $code ) {
                if ( preg_match( '/^\w+:\s*\S*[(=;]/', $code ) ) { // "JavaScript: a guide" is a title
                    $out[ 'url|' . md5( $code ) ] = 'script in a link' . self::hosts_in( $code );
                }
            }
        }
        return $out;
    }

    private static function attr( string $attrs, string $name ): string {
        return preg_match( '#(?:^|[\s"\'/])' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $attrs, $m ) ? trim( html_entity_decode( end( $m ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
    }

    private static function host( string $url ): string {
        $host = (string) wp_parse_url( $url, PHP_URL_HOST );
        if ( $host !== '' ) {
            return strtolower( $host );
        }
        return preg_match( '/^(data|blob|javascript):/i', $url, $m ) ? strtolower( $m[1] ) . ': (code in the address itself)' : 'this site (' . AICOM_Notices::plain( $url, 80 ) . ')';
    }

    private static function hosts_in( string $code ): string {
        preg_match_all( '#(?:https?:)?//([a-z0-9-]+(?:\.[a-z0-9-]+)+)#i', stripslashes( $code ), $m );
        $hosts = array_slice( array_unique( array_map( 'strtolower', $m[1] ) ), 0, 3 );
        return $hosts ? ' that mentions ' . implode( ', ', $hosts ) : '';
    }

    private static function where( array $e ): string {
        $kind = $e['k'] === 'meta' ? $e['t'] : $e['k'];
        $id   = (int) ( $e['id'] ?? 0 );
        if ( $kind === 'post' ) {
            $post = get_post( $id );
            return $post ? '"' . AICOM_Notices::plain( $post->post_title !== '' ? $post->post_title : __( '(no title)', 'aicom' ), 80 ) . "\" ({$post->post_type} #$id)" : "post #$id";
        }
        if ( $kind === 'option' ) {
            return "site setting {$e['name']}";
        }
        return $kind === 'x' ? "{$e['tbl']} #{$e['id']}" : "$kind #$id";
    }
}
