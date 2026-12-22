<?php
/**
 * Clear whatever caching plugin (if any) a site already has configured, after
 * an AI-driven write.
 *
 * Checked first: simulating WordPress's own "a plugin was updated" signal
 * (upgrader_process_complete) looked like an appealing one-hook-fits-all
 * shortcut, but doesn't hold up — none of the major cache plugins purge on
 * it by default (WP Fastest Cache and LiteSpeed Cache only do it behind a
 * setting that's off out of the box; W3 Total Cache and WP Super Cache don't
 * listen to it at all), and firing it with a fake/null $upgrader argument
 * actively crashes OTHER code that legitimately listens for it expecting a
 * real WP_Upgrader instance (confirmed: WooCommerce's own PluginInstaller
 * throws a TypeError on exactly that). So instead, this calls each cache
 * plugin's own documented "purge everything" entry point directly, detected
 * the same way AICOM_Module_Detector checks for WooCommerce/Elementor/etc.
 *
 * A detected plugin whose purge call fails anyway (e.g. it renamed or
 * removed the method between versions) is logged, never fatal — one
 * cache plugin's own update breaking things is not this tool call's problem,
 * but it shouldn't vanish silently either.
 */
defined( 'ABSPATH' ) || exit;

class AICOM_Cache_Buster {

    /** Post types shown on every page (a header, a footer, a popup, a menu), not at an address of their own. */
    const SITE_WIDE_TYPES = [ 'elementor_library', 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation', 'wp_global_styles' ];

    /** @return array<string,string> plugin label => error message, for any detected plugin whose purge call failed; empty when everything that ran succeeded. */
    public static function purge_all(): array {
        $problems = [];

        foreach ( self::detected_purgers() as $label => $purger ) {
            try {
                $purger['all']();
            } catch ( Throwable $e ) {
                $problems[ $label ] = $e->getMessage();
            }
        }

        if ( $problems ) {
            error_log( 'AICOM cache purge failed for: ' . wp_json_encode( $problems ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate: surfaces a cache plugin's own API change without touching the actual tool response.
        }

        // On multisite, a persistent object cache is shared network-wide —
        // flushing it here would wipe every other site on the network for
        // one site's purge call. Each page-cache plugin's own purge above
        // already scoped itself to this site; this is only the object-cache
        // flush, and only makes sense to do globally on a single-site install.
        if ( ! is_multisite() ) {
            wp_cache_flush();
        }

        return $problems;
    }

    /**
     * Which cached pages show a post, after a change to it visitors see: its own (as `purge` in a handler's _meta,
     * for the router), every page for a template or a block part, none while it isn't published.
     *
     * @return int[]|string [ post id ], 'all' or []
     */
    public static function pages_showing( int $post_id ) {
        if ( get_post_status( $post_id ) !== 'publish' ) {
            return [];
        }
        return in_array( get_post_type( $post_id ), self::SITE_WIDE_TYPES, true ) ? 'all' : [ $post_id ];
    }

    /**
     * After a change visitors see, its cached pages go, so nobody keeps seeing the old text and thinks the change
     * failed: these posts' pages where the cache plugin can purge one page, else its whole cache; null: the whole
     * site's (a menu, the site title). Page caches only — WordPress has already dropped what the change touched from
     * the object cache. The router runs it after the call's journal, so a cache plugin's own writes aren't part of Undo.
     *
     * @param int[]|null $post_ids
     * @return string[] the cache plugins purged
     */
    public static function purge_pages( ?array $post_ids ): array {
        $done     = [];
        $problems = [];
        foreach ( self::detected_purgers() as $label => $purger ) {
            if ( empty( $purger['pages'] ) ) {
                continue;
            }
            try {
                if ( $post_ids !== null && isset( $purger['post'] ) ) {
                    foreach ( $post_ids as $id ) {
                        $purger['post']( (int) $id );
                    }
                } else {
                    $purger['all']();
                }
                $done[] = $label;
            } catch ( Throwable $e ) {
                $problems[ $label ] = $e->getMessage();
            }
        }
        if ( $problems ) {
            error_log( 'AICOM page cache purge failed for: ' . wp_json_encode( $problems ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- same as purge_all().
        }
        return $done;
    }

    /**
     * Only plugins actually detected active — same style as AICOM_Module_Detector. Each: 'all' purges everything it
     * caches, 'post' one post's pages where the plugin has that, 'pages' whether it caches pages at all.
     *
     * @return array<string,array{all:callable,post?:callable,pages:bool}>
     */
    private static function detected_purgers(): array {
        $purgers = [];

        if ( has_action( 'litespeed_purge_all' ) ) {
            $purgers['LiteSpeed Cache'] = [
                'all'   => function () { do_action( 'litespeed_purge_all' ); },
                'post'  => function ( int $id ) { do_action( 'litespeed_purge_post', $id ); },
                'pages' => true,
            ];
        }

        if ( class_exists( 'WpFastestCache' ) ) {
            $purgers['WP Fastest Cache'] = [ 'all' => function () { do_action( 'wpfc_clear_all_cache' ); }, 'pages' => true ];
            if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
                $purgers['WP Fastest Cache']['post'] = function ( int $id ) { wpfc_clear_post_cache_by_id( $id ); };
            }
        }

        if ( defined( 'W3TC' ) ) {
            $purgers['W3 Total Cache'] = [ 'all' => function () { do_action( 'w3tc_flush_all' ); }, 'pages' => true ];
            if ( function_exists( 'w3tc_flush_post' ) ) {
                $purgers['W3 Total Cache']['post'] = function ( int $id ) { w3tc_flush_post( $id ); };
            }
        }

        if ( function_exists( 'wp_cache_clear_cache' ) ) {
            $purgers['WP Super Cache'] = [ 'all' => function () { wp_cache_clear_cache(); }, 'pages' => true ];
            if ( function_exists( 'wpsc_delete_post_cache' ) ) {
                $purgers['WP Super Cache']['post'] = function ( int $id ) { wpsc_delete_post_cache( $id ); };
            }
        }

        if ( function_exists( 'rocket_clean_domain' ) ) {
            $purgers['WP Rocket'] = [ 'all' => function () { rocket_clean_domain(); }, 'pages' => true ];
            if ( function_exists( 'rocket_clean_post' ) ) {
                $purgers['WP Rocket']['post'] = function ( int $id ) { rocket_clean_post( $id ); };
            }
        }

        if ( class_exists( 'WPO_Page_Cache' ) ) {
            $purgers['WP-Optimize'] = [ 'all' => function () { WPO_Page_Cache::instance()->purge(); }, 'pages' => true ];
            if ( method_exists( 'WPO_Page_Cache', 'delete_single_post_cache' ) ) {
                $purgers['WP-Optimize']['post'] = function ( int $id ) { WPO_Page_Cache::delete_single_post_cache( $id ); };
            }
        }

        if ( class_exists( 'autoptimizeCache' ) ) { // its CSS/JS, not pages: a text change doesn't need it
            $purgers['Autoptimize'] = [ 'all' => function () { autoptimizeCache::clearall(); }, 'pages' => false ];
        }

        return $purgers;
    }
}
