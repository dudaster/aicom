<?php
/**
 * Marks what is worth a look: calls with a higher risk than usual. Nothing is stopped. A marked call carries a
 * `needs_review` notice for the AI and AICOMBase, and the activity log shows the mark and the reason on the call and on
 * its session. What a call changed is read from the change journal, so it doesn't matter which tool made the change.
 */
defined( 'ABSPATH' ) || exit;

class AICOM_Review {

    const CODE = 'needs_review';

    /** Deletions in one session from which each one is marked. */
    const MANY = 10;

    /** Options that decide the site's address, look, code or who gets in. */
    private const OPTIONS = '/^(?:siteurl|home|admin_email|new_admin_email|users_can_register|default_role|active_plugins|template|stylesheet|\w*user_roles)$|^woocommerce_\w*(?:bacs|cheque|cod|paypal|ppcp|stripe|payment|gateway)\w*$/';

    private const SECRET = '/(?:secret|passw|token|private|salt|api_?key|auth_key|_key$|smtp)/i';

    /** Post types that hold code snippets. */
    private const CODE_TYPES = [ 'wpcode', 'elementor_snippet', 'custom-css-js', 'custom_css' ];

    /**
     * Why this call is worth a look, one line each; empty for an ordinary one.
     *
     * @param array|null $journal AICOM_Change_Journal::stop(), when the tool writes
     */
    public static function reasons( string $tool, array $args, array $result, ?array $journal, int $session_id ): array {
        $entries = $journal['entries'] ?? [];
        $code    = (string) ( $result['error']['code'] ?? '' );
        $out     = [];

        if ( $code !== '' && ! $entries ) {
            return $code === 'DENIED_SCOPE' && strpos( $tool, 'wp.users.' ) === 0
                ? [ 'Tried to change an account or role that can manage the site, without permission: ' . self::user( (int) ( $args['id'] ?? 0 ), (string) ( $args['user_login'] ?? '' ) ) ]
                : [];
        }

        foreach ( self::scripts( $entries ) as $line ) {
            $out[] = 'Script or iframe added: ' . $line;
        }
        $users   = [];
        $deleted = 0;
        foreach ( $entries as $e ) {
            $deleted += ( $e['op'] ?? '' ) === 'delete' || ( $e['k'] === 'post' && ( $e['a']['post_status'] ?? '' ) === 'trash' ) ? 1 : 0;
            if ( $e['k'] === 'option' && preg_match( self::OPTIONS, $e['name'] ) ) {
                $out[] = "Important setting changed: {$e['name']}";
            } elseif ( $e['k'] === 'user' || ( $e['k'] === 'meta' && $e['t'] === 'user' ) ) {
                $id           = (int) $e['id'];
                $users[ $id ] = ( $users[ $id ] ?? false ) || AICOM_Module_Users::manages_site( $id )
                    || ( $e['k'] === 'meta' && preg_match( '/capabilities$/', $e['key'] ) && AICOM_Module_Users::caps_manage_site( (array) maybe_unserialize( $e['b'][0] ?? '' ) ) );
            } elseif ( $e['k'] === 'post' && in_array( ( $e['a']['post_type'] ?? '' ) ?: get_post_type( (int) $e['id'] ), self::CODE_TYPES, true ) ) {
                $out[] = 'Code snippet changed: ' . self::where( $e );
            }
        }
        foreach ( array_keys( array_filter( $users ) ) as $id ) {
            $out[] = 'Account that can manage the site was created, changed or removed: ' . self::user( $id, (string) ( $args['user_login'] ?? '' ) );
        }

        $name = is_string( $args['option_name'] ?? null ) ? $args['option_name'] : '';
        if ( $tool === 'wp.options.get' && preg_match( self::SECRET, $name ) ) {
            $out[] = "A setting that may hold a password or key was read: $name";
        } elseif ( $tool === 'wp.options.set' && strpos( $name, 'aicom_' ) === 0 ) {
            $out[] = "AICOM's own setting changed: $name";
        } elseif ( strpos( $tool, 'wp.roles.' ) === 0 && $entries ) {
            $out[] = 'What a role can do was changed: ' . sanitize_key( (string) ( $args['slug'] ?? $args['role'] ?? '' ) );
        } elseif ( $tool === 'wp.plugins.update_all' ) {
            $out[] = 'Plugins were updated, which Undo does not put back';
        } elseif ( $tool === 'files.delete' ) {
            $out[] = 'File deleted: ' . wp_basename( (string) ( $args['path'] ?? '' ) );
        } elseif ( in_array( $tool, [ 'files.upload', 'media.upload' ], true ) && preg_match( '/\.(?:php\d*|phtml|phar|cgi|pl|js|html?|svg|htaccess|user\.ini)(?:\.|$)/i', (string) ( $args['filename'] ?? '' ) ) ) {
            $out[] = 'File that can hold code uploaded: ' . $args['filename'];
        }

        if ( $deleted ) {
            global $wpdb;
            $before = $session_id ? (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT COUNT(*) FROM {$wpdb->prefix}aicom_logs WHERE session_id = %d AND status = 'success' AND is_dry_run = 0 AND (tool_name LIKE %s OR tool_name LIKE %s)",
                $session_id, '%.delete', '%.trash'
            ) ) : 0;
            if ( max( $deleted, $before + 1 ) >= self::MANY ) {
                $out[] = 'Many deletions: ' . max( $deleted, $before + 1 ) . ( $deleted > $before ? ' items in one call' : ' in this session' );
            }
        }
        return array_slice( array_values( array_unique( array_map( static fn( $l ) => AICOM_Notices::plain( $l, AICOM_Notices::ITEM_MAX ), $out ) ) ), 0, AICOM_Notices::ITEMS_MAX );
    }

    /** The notice for the call's result; also told to AICOMBase when the call didn't come from it. */
    public static function notice( array $reasons, int $session_id ): array {
        $session = $session_id ? AICOM_Sessions::get( $session_id ) : null;
        if ( ( $session['source'] ?? '' ) !== 'aicombase' ) {
            AICOM_Base_Events::site_notice(
                'warn',
                self::CODE,
                __( 'An AI session did something with a higher risk than usual. Have a look at it in AICOM → Activity.', 'aicom' ),
                [ 'title' => __( 'Worth a look', 'aicom' ), 'items' => $reasons, 'category' => 'security' ]
            );
        }
        return AICOM_Notices::make( 'warn', self::CODE, 'Marked for review in the activity log, because the risk is higher than usual. Tell the person you work for what you did and why.', $reasons );
    }

    /** The reasons kept with a row of the activity log. */
    public static function of_log( array $row ): array {
        $json = (string) ( $row['result_summary_json'] ?? '' );
        $data = strpos( $json, '"' . self::CODE . '"' ) !== false ? json_decode( $json, true ) : null;
        return array_filter( (array) ( $data[ self::CODE ] ?? [] ), 'is_string' );
    }

    private static function user( int $id, string $login ): string {
        $u = $id ? get_userdata( $id ) : false;
        return $u ? "{$u->user_login} (#$id)" : ( $login !== '' ? sanitize_user( $login ) : "user #$id" );
    }

    // ── scripts and iframes ───────────────────────────────────────────────

    /**
     * @param array $entries of AICOM_Change_Journal::stop()
     * @return string[] one line for each new script or iframe: where, what, from which domain
     */
    private static function scripts( array $entries ): array {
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
        return array_slice( array_values( array_unique( $out ) ), 0, 20 );
    }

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
