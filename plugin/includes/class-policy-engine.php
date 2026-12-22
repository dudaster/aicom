<?php
defined( 'ABSPATH' ) || exit;
/**
 * Policy Engine: lock × tool-class permission matrix + allowlist checks.
 *
 * Lock Permission Matrix (SPEC Table 6):
 *   hard_locked  → only 'public'
 *   soft_locked  → 'public', 'discovery', 'read'
 *   unlocked     → all classes
 */
class AICOM_Policy_Engine {

    // ── Lock Matrix ───────────────────────────────────────────────────────

    private static function allowed_classes( string $effective_lock ): array {
        switch ( $effective_lock ) {
            case 'hard_locked':
                return [ 'public' ];
            case 'soft_locked':
                return AICOM_Tool_Registry::READ_ONLY_CLASSES;
            default:
                return AICOM_Tool_Registry::ALL_CLASSES;
        }
    }

    public static function is_tool_allowed_by_lock( string $tool_class, string $effective_lock ): bool {
        return in_array( $tool_class, self::allowed_classes( $effective_lock ), true );
    }

    // ── Confirm Flag ──────────────────────────────────────────────────────

    /**
     * Destructive/admin_sensitive tools require arguments.confirm === true.
     */
    public static function check_confirm_flag( array $tool_meta, array $arguments ): bool {
        if ( ! $tool_meta['requires_confirm'] ) {
            return true;
        }
        return isset( $arguments['confirm'] ) && $arguments['confirm'] === true;
    }

    // ── Allowlist Checks (delegate to key restrictions_json) ──────────────

    /** Types that are not content: writing one changes the site's settings, design, menus or code. */
    private const NOT_CONTENT = [
        'customize_changeset', 'custom_css', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'nav_menu_item',
        'revision', 'oembed_cache', 'user_request', 'wp_font_family', 'wp_font_face',
        'wpcode', 'elementor_snippet', 'custom-css-js', // code snippets of WPCode, Elementor Pro, Simple Custom CSS and JS
    ];

    /** Whether the post tools may write this type: one people edit in wp-admin or see on the site. */
    public static function is_content_type( string $post_type ): bool {
        $type = get_post_type_object( $post_type );
        return $type && ( $type->public || $type->show_ui ) && ! in_array( $post_type, self::NOT_CONTENT, true );
    }

    public static function check_post_type_allowlist( array $key_record, string $post_type ): bool {
        $r = self::restrictions( $key_record );
        return empty( $r['post_types'] ) || in_array( $post_type, $r['post_types'], true );
    }

    public static function check_taxonomy_allowlist( array $key_record, string $taxonomy ): bool {
        $r = self::restrictions( $key_record );
        return empty( $r['taxonomies'] ) || in_array( $taxonomy, $r['taxonomies'], true );
    }

    public static function check_meta_key_allowlist( array $key_record, string $meta_key ): bool {
        $r = self::restrictions( $key_record );
        return empty( $r['meta_keys'] ) || in_array( $meta_key, $r['meta_keys'], true );
    }

    /** WordPress's own secret keys, when wp-config.php doesn't have them. */
    private const SECRET_OPTIONS = [ 'auth_key', 'auth_salt', 'secure_auth_key', 'secure_auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secret_key', 'secret' ];

    /** Options the option tools never read or write, whatever the key: AICOM's own, temporary data, active plugins, roles. */
    public static function is_protected_option( string $option ): bool {
        $name = strtolower( trim( $option ) );
        // The database compares names more loosely than PHP (case, accents, invisible characters): only plain names pass.
        return ! preg_match( '/^[\x21-\x7e]+(?: +[\x21-\x7e]+)*$/D', $name )
            || preg_match( '/^(?:aicom_|_transient_|_site_transient_)|user_roles$/', $name )
            || in_array( $name, array_merge( [ 'active_plugins', 'active_sitewide_plugins' ], self::SECRET_OPTIONS ), true );
    }

    public static function check_option_allowlist( array $key_record, string $option_key ): bool {
        $r = self::restrictions( $key_record );
        return empty( $r['options'] ) || in_array( $option_key, $r['options'], true );
    }

    /**
     * File path: default DENY unless path starts with an allowlisted directory.
     */
    public static function check_file_path_allowlist( array $key_record, string $path ): bool {
        $r         = self::restrictions( $key_record );
        $allowlist = $r['file_paths'] ?? [];

        if ( empty( $allowlist ) ) {
            return false; // Deny by default
        }

        // Reject non-existent paths — can't safely verify containment without a canonical path.
        $real = realpath( $path );
        if ( $real === false ) {
            return false;
        }

        foreach ( $allowlist as $allowed ) {
            $allowed_dir = rtrim( realpath( $allowed ) ?: $allowed, '/' ) . '/';
            if ( strpos( rtrim( $real, '/' ) . '/', $allowed_dir ) === 0 ) {
                return true;
            }
        }

        return false;
    }

    public static function check_language_allowlist( array $key_record, string $lang ): bool {
        $r = self::restrictions( $key_record );
        return empty( $r['languages'] ) || in_array( $lang, $r['languages'], true );
    }

    public static function is_dry_run_only( array $key_record ): bool {
        $r = self::restrictions( $key_record );
        return ! empty( $r['dry_run_only'] );
    }

    /**
     * When true, tools/list omits parameter schemas for this key (full
     * details still available on demand via tools/search / tools/describe).
     * For small/local models that get overwhelmed or blow their context on
     * a full ~100-tool schema dump; opt-in per key so capable models keep
     * seeing everything up front, unchanged.
     */
    /** "Don't save scripts and iframes" on the key. */
    public static function no_scripts( array $key_record ): bool {
        return ! empty( self::restrictions( $key_record )['no_scripts'] );
    }

    public static function compact_tools( array $key_record ): bool {
        $r = self::restrictions( $key_record );
        return ! empty( $r['compact_tools'] );
    }

    // ── What a refusal says: what was stopped, why, what to do instead ────

    /** @param string $kind a key of restrictions_json; @param string $what the item it is about, e.g. "#12" */
    public static function limit_text( array $key_record, string $kind, string $value, string $what = '' ): string {
        $names = [ 'post_types' => 'post types', 'taxonomies' => 'taxonomies', 'meta_keys' => 'custom fields', 'options' => 'options', 'languages' => 'languages', 'file_paths' => 'folders' ];
        $list  = (array) ( self::restrictions( $key_record )[ $kind ] ?? [] );
        if ( ! $list ) { // only folders are closed until some are allowed
            return "Stopped: no folder is allowed for this API key, so file tools don't work with it. For images and documents use media.upload, or ask the site admin to add the folder to File Paths on this key (AICOM → API Keys).";
        }
        return sprintf(
            'Stopped: %s%s is outside this API key\'s limits. It may only work with these %s: %s. Use one of those, or ask the site admin to add it under Resource Restrictions on this key (AICOM → API Keys).',
            $what !== '' ? "$what is \"" : '"',
            $value . '"' . ( $what !== '' ? ', which' : '' ),
            $names[ $kind ],
            implode( ', ', $list )
        );
    }

    /** For a type is_content_type() refuses. */
    public static function content_type_text( string $post_type ): string {
        if ( ! get_post_type_object( $post_type ) ) {
            return "Stopped: post type \"$post_type\" doesn't exist here. wp.post_types.list shows the ones that do.";
        }
        $instead = [
            'nav_menu_item'    => 'Use the wp.menus.* tools for menus.',
            'elementor_snippet' => 'Code snippets are added by the site admin in Elementor → Custom Code.',
        ][ $post_type ] ?? 'The site admin can change it in wp-admin (Appearance, or the plugin it belongs to). Posts, pages and other content types work here.';
        return "Stopped: \"$post_type\" holds site settings, design or code, not content, so the post tools don't write it. $instead";
    }

    // ── Private Helpers ───────────────────────────────────────────────────

    private static function restrictions( array $key_record ): array {
        return json_decode( $key_record['restrictions_json'] ?? '{}', true ) ?: [];
    }
}
