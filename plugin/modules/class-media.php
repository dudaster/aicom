<?php
defined( 'ABSPATH' ) || exit;
/**
 * Media and Files Ops module.
 * Covers WordPress media library and controlled file operations.
 */
class AICOM_Module_Media extends AICOM_Module_Base {

    // Blocked file extensions (executable / dangerous)
    const BLOCKED_EXTENSIONS = [ 'php', 'phar', 'sh', 'bash', 'exe', 'bat', 'cmd', 'msi', 'dll', 'so', 'py', 'rb', 'pl', 'cgi', 'fcgi', 'asp', 'aspx', 'jsp', 'ini', 'config', 'htaccess', 'htpasswd' ];

    public function get_module_name(): string {
        return 'media';
    }

    public function register_tools(): void {
        $this->register( 'media.list', [
            'class'           => 'read',
            'required_scopes' => [ 'manage.media' ],
            'description'     => 'List media library items.',
            'input_schema'    => [
                'posts_per_page' => [ 'type' => 'integer', 'default' => 20 ],
                'paged'          => [ 'type' => 'integer', 'default' => 1 ],
                'search'         => [ 'type' => 'string' ],
            ],
            'handler'         => [ $this, 'handle_list' ],
        ] );

        $this->register( 'media.get', [
            'class'           => 'read',
            'required_scopes' => [ 'manage.media' ],
            'description'     => 'Get details for a media attachment.',
            'input_schema'    => [
                'id' => [ 'type' => 'integer', 'required' => true ],
            ],
            'handler'         => [ $this, 'handle_get' ],
        ] );

        $this->register( 'media.upload', [
            'class'            => 'write',
            'required_scopes'  => [ 'manage.media' ],
            'supports_dry_run' => true,
            'description'      => 'Upload a file from URL or base64 content to the media library.',
            'input_schema'     => [
                'url'            => [ 'type' => 'string', 'description' => 'Remote URL to download from. Required if base64_content is not provided.' ],
                'base64_content' => [ 'type' => 'string', 'description' => 'Base64-encoded file content. Required if url is not provided.' ],
                'filename'       => [ 'type' => 'string', 'required' => true ],
                'post_id'        => [ 'type' => 'integer' ],
            ],
            'handler'          => [ $this, 'handle_upload' ],
        ] );

        $this->register( 'media.update_meta', [
            'class'           => 'write',
            'required_scopes' => [ 'manage.media' ],
            'description'     => 'Update alt text, title, caption, or description of a media item.',
            'input_schema'    => [
                'id'          => [ 'type' => 'integer', 'required' => true ],
                'title'       => [ 'type' => 'string' ],
                'caption'     => [ 'type' => 'string' ],
                'description' => [ 'type' => 'string' ],
                'alt'         => [ 'type' => 'string' ],
            ],
            'handler'         => [ $this, 'handle_update_meta' ],
        ] );

        $this->register( 'media.attach_to_post', [
            'class'           => 'write',
            'required_scopes' => [ 'manage.media', 'write.wp.posts' ],
            'description'     => 'Attach a media item to a post.',
            'input_schema'    => [
                'id'      => [ 'type' => 'integer', 'required' => true ],
                'post_id' => [ 'type' => 'integer', 'required' => true ],
            ],
            'handler'         => [ $this, 'handle_attach_to_post' ],
        ] );

        $this->register( 'media.set_featured', [
            'class'           => 'write',
            'required_scopes' => [ 'manage.media', 'write.wp.posts' ],
            'description'     => 'Set a media item as the featured image for a post, or remove the featured image with id 0.',
            'input_schema'    => [
                'id'      => [ 'type' => 'integer', 'required' => true, 'description' => 'Media item ID; 0 removes the featured image.' ],
                'post_id' => [ 'type' => 'integer', 'required' => true ],
            ],
            'handler'         => [ $this, 'handle_set_featured' ],
        ] );

        $this->register( 'files.list', [
            'class'           => 'read',
            'required_scopes' => [ 'manage.files' ],
            'description'     => 'List files in an allowlisted directory.',
            'input_schema'    => [
                'path' => [ 'type' => 'string', 'required' => true, 'description' => 'Absolute path to the directory to list.' ],
            ],
            'handler'         => [ $this, 'handle_files_list' ],
        ] );

        $this->register( 'files.upload', [
            'class'           => 'write',
            'required_scopes' => [ 'manage.files' ],
            'description'     => 'Upload a file to an allowlisted directory.',
            'input_schema'    => [
                'path'           => [ 'type' => 'string', 'required' => true, 'description' => 'Absolute path to the target directory.' ],
                'filename'       => [ 'type' => 'string', 'required' => true ],
                'base64_content' => [ 'type' => 'string', 'required' => true, 'description' => 'Base64-encoded file content.' ],
            ],
            'handler'         => [ $this, 'handle_files_upload' ],
        ] );

        $this->register( 'files.delete', [
            'class'            => 'destructive',
            'required_scopes'  => [ 'manage.files' ],
            'requires_confirm' => true,
            'description'      => 'Delete a file from an allowlisted directory (requires confirm=true).',
            'input_schema'     => [
                'path'    => [ 'type' => 'string', 'required' => true, 'description' => 'Absolute path to the file to delete.' ],
                'confirm' => [ 'type' => 'boolean', 'required' => true, 'description' => 'Must be true to execute.' ],
            ],
            'handler'          => [ $this, 'handle_files_delete' ],
        ] );
    }

    // ── Media Handlers ────────────────────────────────────────────────────

    public function handle_list( array $args, array $key_record, bool $dry_run ): array {
        $query = new WP_Query( [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => max( 1, min( (int) ( $args['posts_per_page'] ?? 20 ), 100 ) ), // -1 would be "all"
            'paged'          => max( 1, (int) ( $args['paged'] ?? 1 ) ),
            's'              => sanitize_text_field( $args['search'] ?? '' ),
        ] );

        $items = [];
        foreach ( $query->posts as $post ) {
            $items[] = $this->attachment_summary( $post->ID );
        }

        return $this->ok( [ 'items' => $items, 'total' => (int) $query->found_posts ] );
    }

    public function handle_get( array $args, array $key_record, bool $dry_run ): array {
        $id = $this->require_int( $args, 'id' );
        if ( ! $id ) {
            return $this->err( 'MISSING_PARAM', 'Parameter id is required', 'validation_failed' );
        }

        $post = get_post( $id );
        if ( ! $post || $post->post_type !== 'attachment' ) {
            return $this->err( 'NOT_FOUND', "Media $id not found", 'error', 404 );
        }

        return $this->ok(
            $this->attachment_summary( $id ),
            [ 'target_type' => 'attachment', 'target_id' => $id ]
        );
    }

    public function handle_upload( array $args, array $key_record, bool $dry_run ): array {
        $url     = $args['url'] ?? null;
        $content = $args['base64_content'] ?? null;
        $name    = $this->require_string( $args, 'filename' );

        if ( ! $url && ! $content ) {
            return $this->err( 'MISSING_PARAM', 'Parameter url or base64_content is required', 'validation_failed' );
        }

        if ( $name && $this->is_blocked_extension( $name ) ) {
            return $this->err( 'BLOCKED_EXTENSION', 'Stopped: this file name has an extension a server could run or read as settings (such as php or htaccess). Images, documents, fonts, CSV, JSON and ZIP work. If it is only text, send it as .txt.', 'validation_failed', 400 );
        }

        if ( $dry_run ) {
            return $this->ok( [ 'dry_run' => true, 'would_upload' => $name ] );
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $attachment_id = null;

        if ( $url ) {
            // Validate URL to prevent SSRF
            if ( ! $this->is_safe_url( $url ) ) {
                return $this->err( 'INVALID_URL', 'URL must use http or https and must not target private or reserved addresses', 'validation_failed', 400 );
            }

            // Download from URL
            $tmp = download_url( $url );
            if ( is_wp_error( $tmp ) ) {
                return $this->err( 'DOWNLOAD_FAILED', 'Failed to download the requested file', 'error', 500 );
            }

            $file_array = [
                'name'     => $name ?: basename( $url ),
                'tmp_name' => $tmp,
            ];

            $attachment_id = media_handle_sideload( $file_array, (int) ( $args['post_id'] ?? 0 ) );
            wp_delete_file( $tmp );
        } elseif ( $content ) {
            // Decode base64 and sideload via a proper system temp file.
            $decoded = base64_decode( $content, true );
            if ( $decoded === false ) {
                return $this->err( 'INVALID_BASE64', 'Invalid base64 content', 'validation_failed' );
            }

            $filename = sanitize_file_name( $name ?: 'upload_' . time() );
            $tmp_file = wp_tempnam( $filename );

            if ( file_put_contents( $tmp_file, $decoded ) === false ) {
                wp_delete_file( $tmp_file );
                return $this->err( 'WRITE_FAILED', 'Failed to create temp file', 'error', 500 );
            }

            $attachment_id = media_handle_sideload(
                [ 'name' => $filename, 'tmp_name' => $tmp_file ],
                (int) ( $args['post_id'] ?? 0 )
            );
            wp_delete_file( $tmp_file );
        }

        if ( is_wp_error( $attachment_id ) ) {
            return $this->err( 'UPLOAD_FAILED', $attachment_id->get_error_message(), 'error', 500 );
        }

        return $this->ok(
            [ 'id' => $attachment_id, 'url' => wp_get_attachment_url( $attachment_id ) ],
            [ 'target_type' => 'attachment', 'target_id' => $attachment_id, 'summary' => [ 'uploaded' => true ] ]
        );
    }

    public function handle_update_meta( array $args, array $key_record, bool $dry_run ): array {
        $id = $this->require_int( $args, 'id' );
        if ( ! $id ) {
            return $this->err( 'MISSING_PARAM', 'Parameter id is required', 'validation_failed' );
        }

        $post = get_post( $id );
        if ( ! $post || $post->post_type !== 'attachment' ) {
            return $this->err( 'NOT_FOUND', "Media $id not found", 'error', 404 );
        }

        if ( $dry_run ) {
            return $this->ok( [ 'dry_run' => true, 'would_update_meta_for' => $id ] );
        }

        $post_data = [ 'ID' => $id ];
        if ( isset( $args['title'] ) )   $post_data['post_title'] = sanitize_text_field( $args['title'] );
        if ( isset( $args['caption'] ) ) $post_data['post_excerpt'] = sanitize_text_field( $args['caption'] );
        if ( isset( $args['description'] ) ) $post_data['post_content'] = sanitize_text_field( $args['description'] );

        if ( count( $post_data ) > 1 ) {
            wp_update_post( $post_data );
        }

        if ( isset( $args['alt'] ) ) {
            update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $args['alt'] ) );
        }

        return $this->ok(
            [ 'id' => $id, 'updated' => true ],
            [ 'target_type' => 'attachment', 'target_id' => $id ]
        );
    }

    public function handle_attach_to_post( array $args, array $key_record, bool $dry_run ): array {
        $id      = $this->require_int( $args, 'id' );
        $post_id = $this->require_int( $args, 'post_id' );

        if ( ! $id || ! $post_id ) {
            return $this->err( 'MISSING_PARAM', 'Parameters id and post_id are required', 'validation_failed' );
        }

        if ( $dry_run ) {
            return $this->ok( [ 'dry_run' => true, 'would_attach' => [ 'media_id' => $id, 'post_id' => $post_id ] ] );
        }

        $result = wp_update_post( [ 'ID' => $id, 'post_parent' => $post_id ], true );
        if ( is_wp_error( $result ) ) {
            return $this->err( 'WP_ERROR', $result->get_error_message(), 'error', 500 );
        }

        // Read-after-write: confirm the attachment's post_parent actually changed.
        $persisted_parent = (int) get_post_field( 'post_parent', $id );
        $verified          = $persisted_parent === $post_id;

        $data = [
            'id'        => $id,
            'post_id'   => $post_id,
            'attached'  => $verified,
            'requested' => [ 'post_parent' => $post_id ],
            'persisted' => [ 'post_parent' => $persisted_parent ],
            'verified'  => $verified,
        ];
        if ( ! $verified ) {
            $data['warning'] = "Attachment's post_parent is $persisted_parent after the write, not $post_id.";
        }

        return $this->ok( $data, [ 'target_type' => 'attachment', 'target_id' => $id ] );
    }

    public function handle_set_featured( array $args, array $key_record, bool $dry_run ): array {
        $id      = $this->require_int( $args, 'id' );
        $post_id = $this->require_int( $args, 'post_id' );

        // id 0 is a real value here: it removes the featured image.
        if ( $id === null || $id < 0 || ! $post_id ) {
            return $this->err( 'MISSING_PARAM', 'Parameters id and post_id are required (id 0 removes the featured image)', 'validation_failed' );
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            return $this->err( 'NOT_FOUND', "Post $post_id not found", 'error', 404 );
        }
        // The router's snapshot of the post refuses a post type outside the key's allowlist, so the write does too.
        if ( ! AICOM_Policy_Engine::check_post_type_allowlist( $key_record, $post->post_type ) ) {
            return $this->err( 'DENIED_ALLOWLIST', AICOM_Policy_Engine::limit_text( $key_record, 'post_types', $post->post_type ), 'denied_allowlist', 403 );
        }

        $previous_id = (int) get_post_thumbnail_id( $post_id );

        if ( $dry_run ) {
            return $this->ok( [
                'dry_run'            => true,
                'would_set_featured' => [ 'media_id' => $id, 'post_id' => $post_id, 'previous_featured_image_id' => $previous_id ],
            ] );
        }

        if ( $id ) {
            $success = set_post_thumbnail( $post_id, $id );
        } else {
            $success = $previous_id === 0 || delete_post_thumbnail( $post_id );
        }

        // Read-after-write: confirm the featured image actually stuck rather
        // than trusting set_post_thumbnail's boolean alone.
        $persisted_id = (int) get_post_thumbnail_id( $post_id );
        $verified     = $persisted_id === $id;

        if ( ! $success && ! $verified ) {
            return $this->err( 'WP_ERROR', $id ? 'Failed to set featured image' : 'Failed to remove featured image', 'error', 500 );
        }

        $data = [
            'post_id'                    => $post_id,
            'featured_image_id'          => $id,
            'previous_featured_image_id' => $previous_id,
            'updated'                    => $verified,
            'requested'                  => [ 'featured_image_id' => $id ],
            'persisted'                  => [ 'featured_image_id' => $persisted_id ],
            'verified'                   => $verified,
        ];
        if ( ! $verified ) {
            $data['warning'] = "Featured image is $persisted_id after the write, not $id.";
        }

        return $this->ok( $data, [ 'target_type' => 'post', 'target_id' => $post_id ] );
    }

    // ── File Handlers ─────────────────────────────────────────────────────

    public function handle_files_list( array $args, array $key_record, bool $dry_run ): array {
        $path = $this->require_string( $args, 'path' );
        if ( ! $path ) {
            return $this->err( 'MISSING_PARAM', 'Parameter path is required', 'validation_failed' );
        }

        if ( ! AICOM_Policy_Engine::check_file_path_allowlist( $key_record, $path ) ) {
            return $this->err( 'DENIED_ALLOWLIST', AICOM_Policy_Engine::limit_text( $key_record, 'file_paths', $path ), 'denied_allowlist', 403 );
        }

        if ( ! is_dir( $path ) ) {
            return $this->err( 'NOT_FOUND', "Directory not found: $path", 'error', 404 );
        }

        $files     = scandir( $path );
        $real_base = realpath( $path ) . '/';
        $result    = [];
        foreach ( $files as $file ) {
            if ( $file === '.' || $file === '..' ) {
                continue;
            }
            $full      = realpath( $path . '/' . $file );
            // Skip symlink escapes or paths that left the base directory.
            if ( $full === false || strpos( $full . ( is_dir( $full ) ? '/' : '' ), $real_base ) !== 0 ) {
                continue;
            }
            $result[] = [
                'name'     => $file,
                'is_dir'   => is_dir( $full ),
                'size'     => is_file( $full ) ? filesize( $full ) : null,
                'modified' => gmdate( 'Y-m-d H:i:s', filemtime( $full ) ),
            ];
        }

        return $this->ok( [ 'path' => $path, 'files' => $result ] );
    }

    public function handle_files_upload( array $args, array $key_record, bool $dry_run ): array {
        $path    = $this->require_string( $args, 'path' );
        $name    = $this->require_string( $args, 'filename' );
        $content = $args['base64_content'] ?? null;

        if ( ! $path || ! $name || ! $content ) {
            return $this->err( 'MISSING_PARAM', 'Parameters path, filename, and base64_content are required', 'validation_failed' );
        }

        if ( ! AICOM_Policy_Engine::check_file_path_allowlist( $key_record, $path ) ) {
            return $this->err( 'DENIED_ALLOWLIST', AICOM_Policy_Engine::limit_text( $key_record, 'file_paths', $path ), 'denied_allowlist', 403 );
        }

        // Hard-block writes to the plugin directory — plugin folders are deleted on
        // upgrade, and any data stored there is publicly accessible.
        $real_path       = realpath( $path ) ?: $path;
        $real_plugin_dir = rtrim( realpath( WP_PLUGIN_DIR ) ?: WP_PLUGIN_DIR, '/' ) . '/';
        if ( strpos( rtrim( $real_path, '/' ) . '/', $real_plugin_dir ) === 0 ) {
            return $this->err( 'DENIED_PLUGIN_DIR', 'Stopped: files in the plugins folder are lost when a plugin updates, and can be opened by anyone. Use a folder under wp-content/uploads, or media.upload.', 'validation_failed', 400 );
        }

        if ( $this->is_blocked_extension( $name ) ) {
            return $this->err( 'BLOCKED_EXTENSION', 'Stopped: this file name has an extension a server could run or read as settings (such as php or htaccess). Images, documents, fonts, CSV, JSON and ZIP work. If it is only text, send it as .txt.', 'validation_failed', 400 );
        }

        if ( $dry_run ) {
            return $this->ok( [ 'dry_run' => true, 'would_upload' => "$path/$name" ] );
        }

        $decoded = base64_decode( $content, true );
        if ( $decoded === false ) {
            return $this->err( 'INVALID_BASE64', 'Invalid base64 content', 'validation_failed' );
        }

        $filepath = rtrim( $path, '/' ) . '/' . sanitize_file_name( $name );
        AICOM_Change_Journal::before_file( $filepath ); // what was there (or that nothing was), for Undo
        $written  = file_put_contents( $filepath, $decoded );

        if ( $written === false ) {
            return $this->err( 'WRITE_FAILED', 'Failed to write file', 'error', 500 );
        }

        return $this->ok(
            [ 'path' => $filepath, 'size' => $written, 'uploaded' => true ],
            [ 'target_type' => 'file', 'target_id' => $filepath, 'summary' => [ 'bytes' => $written ] ]
        );
    }

    public function handle_files_delete( array $args, array $key_record, bool $dry_run ): array {
        $filepath = $this->require_string( $args, 'path' );
        if ( ! $filepath ) {
            return $this->err( 'MISSING_PARAM', 'Parameter path is required', 'validation_failed' );
        }

        if ( ! AICOM_Policy_Engine::check_file_path_allowlist( $key_record, $filepath ) ) {
            return $this->err( 'DENIED_ALLOWLIST', AICOM_Policy_Engine::limit_text( $key_record, 'file_paths', $filepath ), 'denied_allowlist', 403 );
        }

        if ( ! file_exists( $filepath ) ) {
            return $this->err( 'NOT_FOUND', "File not found: $filepath", 'error', 404 );
        }

        if ( is_dir( $filepath ) ) {
            return $this->err( 'IS_DIRECTORY', 'Cannot delete a directory via this tool', 'validation_failed' );
        }

        if ( $dry_run ) {
            return $this->ok( [ 'dry_run' => true, 'would_delete_file' => $filepath ] );
        }

        wp_delete_file( $filepath );
        if ( file_exists( $filepath ) ) {
            return $this->err( 'DELETE_FAILED', "Failed to delete: $filepath", 'error', 500 );
        }

        return $this->ok(
            [ 'path' => $filepath, 'deleted' => true ],
            [ 'target_type' => 'file', 'target_id' => $filepath ]
        );
    }

    // ── Private Helpers ───────────────────────────────────────────────────

    private function attachment_summary( int $id ): array {
        $post = get_post( $id );
        return [
            'id'          => $id,
            'title'       => $post->post_title ?? '',
            'filename'    => basename( get_attached_file( $id ) ),
            'url'         => wp_get_attachment_url( $id ),
            'mime_type'   => get_post_mime_type( $id ),
            'alt'         => get_post_meta( $id, '_wp_attachment_image_alt', true ),
            'caption'     => $post->post_excerpt ?? '',
            'description' => $post->post_content ?? '',
            'date'        => $post->post_date ?? '',
        ];
    }

    private function is_blocked_extension( string $filename ): bool {
        // The name as it will be written, and every part after a dot.
        foreach ( [ $filename, sanitize_file_name( $filename ) ] as $name ) {
            foreach ( array_slice( explode( '.', strtolower( $name ) ), 1 ) as $ext ) {
                $ext = trim( $ext, " \t\n\r\0\x0B_" );
                if ( in_array( $ext, self::BLOCKED_EXTENSIONS, true ) || preg_match( '/^(?:php\d*|phps|pht|phtml|phtm|shtml?)$/', $ext ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    private function is_safe_url( string $url ): bool {
        $parsed = wp_parse_url( $url );
        if ( ! $parsed ) {
            return false;
        }
        if ( ! in_array( strtolower( $parsed['scheme'] ?? '' ), [ 'http', 'https' ], true ) ) {
            return false;
        }
        $host = $parsed['host'] ?? '';
        if ( ! $host ) {
            return false;
        }
        // Resolve hostname to IP to block private/loopback/reserved ranges.
        $ip = gethostbyname( $host );
        return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) !== false;
    }
}
