<?php
/**
 * Import a prepared affiliate article into WordPress as a draft.
 *
 * @package SEO_Campaign_Hub\Admin
 */

namespace SEO_Campaign_Hub\Admin;

use SEO_Campaign_Hub\Services\ShortenerService;

defined( 'ABSPATH' ) || exit;

final class DraftImport {
    const PAGE = 'seo-campaign-hub-draft-import';
    const ACTION = 'sch_import_draft_bundle';
    const MAX_BUNDLE = 20 * 1024 * 1024;
    const MAX_IMAGE = 5 * 1024 * 1024;
    const MAX_HTML = 512 * 1024;

    private ShortenerService $shortener;

    public function __construct( ShortenerService $shortener ) {
        $this->shortener = $shortener;
    }

    public function add_menu(): void {
        add_submenu_page(
            'seo-campaign-hub',
            __( 'Draft Import', 'seo-campaign-hub' ),
            __( 'Draft Import', 'seo-campaign-hub' ),
            'manage_options',
            self::PAGE,
            [ $this, 'render' ]
        );
    }

    private function can_import(): bool {
        return current_user_can( 'manage_options' ) && current_user_can( 'edit_posts' ) && current_user_can( 'upload_files' );
    }

    public function render(): void {
        if ( ! $this->can_import() ) {
            return;
        }

        $key = 'sch_draft_import_' . get_current_user_id();
        $notice = get_transient( $key );
        delete_transient( $key );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Draft Import', 'seo-campaign-hub' ); ?></h1>
            <p><?php esc_html_e( 'Upload a draft bundle ZIP. SEO Campaign Hub will add its three images to the Media Library, create a short link for the affiliate buttons, and save the article as an unpublished WordPress draft.', 'seo-campaign-hub' ); ?></p>
            <?php if ( $notice ) : ?>
                <div class="notice <?php echo $notice['id'] ? 'notice-success' : 'notice-warning'; ?>"><p>
                    <?php echo esc_html( $notice['message'] ); ?>
                    <?php if ( $notice['id'] && current_user_can( 'edit_post', $notice['id'] ) ) : ?>
                        <a href="<?php echo esc_url( get_edit_post_link( $notice['id'], 'raw' ) ); ?>"><?php esc_html_e( 'Open draft', 'seo-campaign-hub' ); ?></a>
                    <?php endif; ?>
                </p></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
                <?php wp_nonce_field( self::ACTION ); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
                <p><label for="sch-draft-bundle"><?php esc_html_e( 'Draft bundle ZIP', 'seo-campaign-hub' ); ?></label>
                    <input type="file" id="sch-draft-bundle" name="draft_bundle" accept=".zip" required></p>
                <?php submit_button( __( 'Import as draft', 'seo-campaign-hub' ) ); ?>
            </form>
        </div>
        <?php
    }

    public function handle_upload(): void {
        if ( ! $this->can_import() ) {
            wp_die( esc_html__( 'You do not have permission to import drafts.', 'seo-campaign-hub' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( self::ACTION );

        $file = $_FILES['draft_bundle'] ?? [];
        if ( ! is_array( $file ) || ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK
            || ! is_string( $file['tmp_name'] ?? null ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
            $result = new \WP_Error( 'draft_upload', __( 'Choose a valid draft bundle ZIP and try again.', 'seo-campaign-hub' ) );
        } else {
            $result = $this->import( $file['tmp_name'] );
        }

        set_transient( 'sch_draft_import_' . get_current_user_id(), is_wp_error( $result )
            ? [ 'id' => 0, 'message' => $result->get_error_message() ]
            : [ 'id' => $result, 'message' => __( 'The draft is ready. Open it to check the Rank Math score if you use Rank Math.', 'seo-campaign-hub' ) ],
            5 * MINUTE_IN_SECONDS
        );
        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
        exit;
    }

    public function import( string $path ) {
        if ( ! $this->can_import() ) {
            return new \WP_Error( 'draft_permission', __( 'You do not have permission to import drafts.', 'seo-campaign-hub' ) );
        }
        if ( ! class_exists( '\ZipArchive' ) || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
            return new \WP_Error( 'draft_support', __( 'Draft Import requires WordPress 6.2 or newer and the PHP ZIP extension.', 'seo-campaign-hub' ) );
        }
        if ( ! is_file( $path ) || filesize( $path ) > self::MAX_BUNDLE ) {
            return new \WP_Error( 'draft_size', __( 'The draft ZIP must be under 20 MB.', 'seo-campaign-hub' ) );
        }

        $zip = new \ZipArchive();
        if ( $zip->open( $path, \ZipArchive::RDONLY ) !== true ) {
            return new \WP_Error( 'draft_zip', __( 'WordPress could not open this ZIP.', 'seo-campaign-hub' ) );
        }
        try {
            $bundle = $this->read_bundle( $zip );
            if ( is_wp_error( $bundle ) ) {
                return $bundle;
            }
            return $this->import_once( $bundle, $zip, hash_file( 'sha256', $path ) );
        } finally {
            $zip->close();
        }
    }

    private function read_bundle( \ZipArchive $zip ) {
        $manifest_json = $this->read_entry( $zip, 'manifest.json', 16 * 1024 );
        $html = $this->read_entry( $zip, 'draft.html', self::MAX_HTML );
        $manifest = is_string( $manifest_json ) ? json_decode( $manifest_json, true ) : null;
        if ( $zip->numFiles !== 5 || ! is_array( $manifest ) || ( $manifest['version'] ?? null ) !== 1 || ! $html ) {
            return new \WP_Error( 'draft_format', __( 'The bundle needs a version 1 manifest, draft.html and three image files at the ZIP root.', 'seo-campaign-hub' ) );
        }
        $bundle = [];
        foreach ( [ 'title', 'slug', 'seo_title', 'seo_description', 'focus_keyword', 'category', 'affiliate_url', 'short_slug' ] as $field ) {
            $value = $manifest[ $field ] ?? null;
            if ( ! is_string( $value ) || strlen( $value ) > 2048 || trim( $value ) === '' ) {
                return new \WP_Error( 'draft_manifest', __( 'The draft manifest is missing a required field.', 'seo-campaign-hub' ) );
            }
            $bundle[ $field ] = sanitize_text_field( $value );
        }

        $bundle['slug'] = sanitize_title( $bundle['slug'] );
        $bundle['short_slug'] = sanitize_title( $bundle['short_slug'] );
        $url = esc_url_raw( trim( $manifest['affiliate_url'] ), [ 'https' ] );
        $parsed = wp_parse_url( $url );
        if ( $bundle['slug'] === '' || strlen( $bundle['slug'] ) > 160 || $bundle['short_slug'] === '' || strlen( $bundle['short_slug'] ) > 70
            || ! filter_var( $url, FILTER_VALIDATE_URL ) || empty( $parsed['host'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
            return new \WP_Error( 'draft_link', __( 'Enter valid post and short-link slugs and a complete HTTPS affiliate URL.', 'seo-campaign-hub' ) );
        }
        $bundle['affiliate_url'] = $url;
        $bundle['tags'] = isset( $manifest['tags'] ) && is_array( $manifest['tags'] )
            ? array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_slice( $manifest['tags'], 0, 8 ) ) ) ) )
            : [];
        $bundle['offer_id'] = sanitize_text_field( $manifest['offer_id'] ?? '' );

        $bundle['photos'] = [];
        if ( ! isset( $manifest['images'] ) || ! is_array( $manifest['images'] ) || count( $manifest['images'] ) !== 3 ) {
            return new \WP_Error( 'draft_images', __( 'List exactly three photos and their alt text in the manifest.', 'seo-campaign-hub' ) );
        }
        foreach ( $manifest['images'] as $photo ) {
            $name = $photo['file'] ?? '';
            $alt = sanitize_text_field( $photo['alt'] ?? '' );
            if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,119}\.(?:webp|png|jpe?g)$/D', $name )
                || $alt === '' || strlen( $alt ) > 500 || isset( $bundle['photos'][ $name ] )
                || ! $this->is_entry( $zip, $name, self::MAX_IMAGE ) ) {
                return new \WP_Error( 'draft_image_file', __( 'Use three distinct, supported image files with descriptive alt text at the ZIP root.', 'seo-campaign-hub' ) );
            }
            $bundle['photos'][ $name ] = $alt;
        }

        $bundle['html'] = wp_kses_post( $html );
        $scan = new \WP_HTML_Tag_Processor( $bundle['html'] );
        $images = [];
        $buttons = 0;
        while ( $scan->next_tag() ) {
            if ( $scan->get_tag() === 'IMG' ) {
                $file = $scan->get_attribute( 'src' );
                if ( ! is_string( $file ) || ! isset( $bundle['photos'][ $file ] ) || isset( $images[ $file ] )
                    || $scan->get_attribute( 'srcset' ) !== null ) {
                    return new \WP_Error( 'draft_image_markup', __( 'Each draft image must use one packaged filename without an alternate source URL.', 'seo-campaign-hub' ) );
                }
                $images[ $file ] = true;
            } elseif ( $scan->get_tag() === 'A' && $scan->get_attribute( 'href' ) === '__SEO_HUB_SHORT_URL__' ) {
                if ( ! $scan->has_class( 'wp-block-button__link' ) ) {
                    return new \WP_Error( 'draft_cta_blocks', __( 'Use WordPress Button blocks for the affiliate calls to action.', 'seo-campaign-hub' ) );
                }
                $buttons++;
            }
        }
        if ( count( $images ) !== 3 || $buttons < 3 || $buttons > 5 ) {
            return new \WP_Error( 'draft_markup', __( 'The article must include all three images and between three and five SEO Hub button placeholders.', 'seo-campaign-hub' ) );
        }
        $bundle['button_count'] = $buttons;
        return $bundle;
    }

    private function is_entry( \ZipArchive $zip, string $name, int $max ): bool {
        $entry = $zip->statName( $name );
        return $entry && $entry['name'] === $name && $entry['size'] > 0 && $entry['size'] <= $max;
    }

    private function read_entry( \ZipArchive $zip, string $name, int $max ): ?string {
        if ( ! $this->is_entry( $zip, $name, $max ) ) {
            return null;
        }
        $data = $zip->getFromName( $name, $max + 1 );
        return is_string( $data ) && strlen( $data ) <= $max ? $data : null;
    }

    private function import_once( array $bundle, \ZipArchive $zip, string $fingerprint ) {
        global $wpdb;
        $lock = 'sch_draft_import_' . md5( DB_NAME . '|' . $wpdb->posts );
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== '1' ) {
            return new \WP_Error( 'draft_busy', __( 'Another draft import is running. Try again shortly.', 'seo-campaign-hub' ) );
        }

        try {
            $posts = get_posts( [
                'post_type' => 'post',
                'post_status' => [ 'draft', 'pending', 'publish', 'private', 'future', 'trash' ],
                'fields' => 'ids', 'posts_per_page' => 1,
                'meta_key' => '_sch_draft_bundle_hash', 'meta_value' => $fingerprint,
            ] );
            if ( $posts && get_post_status( $posts[0] ) === 'draft' && current_user_can( 'edit_post', $posts[0] ) ) {
                return (int) $posts[0];
            }
            if ( $posts || get_page_by_path( $bundle['slug'], OBJECT, 'post' ) || $this->find_existing_offer( $bundle ) ) {
                return new \WP_Error( 'draft_duplicate', __( 'A matching post already exists. Open it from Posts to avoid overwriting or duplicating it.', 'seo-campaign-hub' ) );
            }
            return $this->create_draft( $bundle, $zip, $fingerprint );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    private function find_existing_offer( array $bundle ): bool {
        if ( $bundle['offer_id'] === '' ) {
            return false;
        }
        return (bool) get_posts( [
            'post_type' => 'post', 'post_status' => [ 'draft', 'pending', 'publish', 'private', 'future', 'trash' ],
            'fields' => 'ids', 'posts_per_page' => 1, 'meta_key' => '_udaca_offer_id', 'meta_value' => $bundle['offer_id'],
        ] );
    }

    private function short_url( array $bundle ) {
        if ( ! get_option( 'seo_campaign_hub_enable_shortener', true ) ) {
            return new \WP_Error( 'draft_shortener_off', __( 'Enable URL Shortener before importing the draft.', 'seo-campaign-hub' ) );
        }
        $slug = $bundle['short_slug'];
        $entry = $this->shortener->get_link_by_slug( $slug );
        if ( $entry && $entry->destination_url !== $bundle['affiliate_url'] ) {
            return new \WP_Error( 'draft_shortener_conflict', __( 'That short-link slug is already in use for a different destination.', 'seo-campaign-hub' ) );
        }
        if ( ! $entry ) {
            $this->shortener->shorten_url( $bundle['affiliate_url'], $slug, [
                'title' => $bundle['title'], 'redirect_type' => '302', 'created_by' => get_current_user_id(),
            ] );
            $entry = $this->shortener->get_link_by_slug( $slug );
        }
        $expected = home_url( '/' . get_option( 'seo_campaign_hub_shortener_prefix', 'go' ) . '/' . $slug );
        if ( ! $entry || empty( $entry->is_active ) || ! empty( $entry->expires_at ) || $entry->short_url !== $expected
            || $entry->destination_url !== $bundle['affiliate_url'] ) {
            return new \WP_Error( 'draft_shortener', __( 'SEO Campaign Hub could not verify an active short link for this campaign.', 'seo-campaign-hub' ) );
        }
        return $expected;
    }

    private function create_draft( array $bundle, \ZipArchive $zip, string $fingerprint ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $attachments = [];
        $post_id = 0;
        $complete = false;
        try {
            foreach ( $bundle['photos'] as $name => $alt ) {
                $attachment = $this->upload_photo( $zip, $name, $alt );
                if ( is_wp_error( $attachment ) ) {
                    return $attachment;
                }
                $attachments[ $name ] = $attachment;
            }

            $short_url = $this->short_url( $bundle );
            if ( is_wp_error( $short_url ) ) {
                return $short_url;
            }

            $document = new \WP_HTML_Tag_Processor( $bundle['html'] );
            while ( $document->next_tag() ) {
                if ( $document->get_tag() === 'IMG' ) {
                    $name = (string) $document->get_attribute( 'src' );
                    $id = $attachments[ $name ];
                    $url = wp_get_attachment_url( $id );
                    if ( ! $url ) {
                        return new \WP_Error( 'draft_media_url', __( 'An uploaded image URL could not be found.', 'seo-campaign-hub' ) );
                    }
                    $document->set_attribute( 'src', $url );
                    $document->set_attribute( 'alt', $bundle['photos'][ $name ] );
                    $document->add_class( 'wp-image-' . $id );
                } elseif ( $document->get_tag() === 'A' && $document->get_attribute( 'href' ) === '__SEO_HUB_SHORT_URL__' ) {
                    $document->set_attribute( 'href', $short_url );
                    $document->set_attribute( 'rel', 'sponsored nofollow noopener' );
                }
            }

            $category = term_exists( $bundle['category'], 'category' ) ?: wp_insert_term( $bundle['category'], 'category' );
            if ( is_wp_error( $category ) ) {
                return $category;
            }

            $meta = [
                '_sch_draft_bundle_hash' => $fingerprint, '_sch_draft_affiliate_short_url' => $short_url,
                'rank_math_title' => $bundle['seo_title'], 'rank_math_description' => $bundle['seo_description'],
                'rank_math_focus_keyword' => $bundle['focus_keyword'],
                '_udaca_tracking_url' => $bundle['affiliate_url'], '_udaca_short_url' => $short_url,
            ];
            if ( $bundle['offer_id'] !== '' ) {
                $meta['_udaca_offer_id'] = $bundle['offer_id'];
            }
            $post = wp_insert_post( wp_slash( [
                'post_type' => 'post', 'post_status' => 'draft', 'post_author' => get_current_user_id(),
                'post_title' => $bundle['title'], 'post_name' => $bundle['slug'],
                'post_content' => $document->get_updated_html(), 'post_excerpt' => $bundle['seo_description'],
                'post_category' => [ (int) $category['term_id'] ], 'tags_input' => $bundle['tags'], 'meta_input' => $meta,
            ] ), true );
            if ( is_wp_error( $post ) || ! $post ) {
                return new \WP_Error( 'draft_save', __( 'WordPress could not save the draft.', 'seo-campaign-hub' ) );
            }
            $post_id = (int) $post;
            $saved = get_post_field( 'post_content', $post_id, 'raw' );
            if ( get_post_status( $post_id ) !== 'draft'
                || substr_count( $saved, 'href="' . esc_url( $short_url ) . '"' ) !== $bundle['button_count']
                || ! set_post_thumbnail( $post_id, reset( $attachments ) ) ) {
                return new \WP_Error( 'draft_verify', __( 'WordPress did not retain the draft status, affiliate buttons or featured image.', 'seo-campaign-hub' ) );
            }

            foreach ( $attachments as $attachment ) {
                $parent = wp_update_post( [ 'ID' => $attachment, 'post_parent' => $post_id ], true );
                if ( is_wp_error( $parent ) || ! $parent || strpos( $saved, 'wp-image-' . $attachment ) === false ) {
                    return new \WP_Error( 'draft_verify_images', __( 'WordPress did not retain all three attached images.', 'seo-campaign-hub' ) );
                }
            }
            $complete = true;
            return $post_id;
        } finally {
            if ( ! $complete ) {
                if ( $post_id ) {
                    wp_delete_post( $post_id, true );
                }
                foreach ( $attachments as $attachment ) {
                    wp_delete_attachment( $attachment, true );
                }
            }
        }
    }

    private function upload_photo( \ZipArchive $zip, string $name, string $alt ) {
        $image = $this->read_entry( $zip, $name, self::MAX_IMAGE );
        $size = $image !== null ? @getimagesizefromstring( $image ) : false;
        $expected = wp_check_filetype( $name )['type'];
        if ( ! $size || $size['mime'] !== $expected || $size[0] * $size[1] > 16000000 || ! wp_image_editor_supports( [ 'mime_type' => $expected ] ) ) {
            return new \WP_Error( 'draft_bad_image', __( 'One of the images is invalid or unsupported by WordPress.', 'seo-campaign-hub' ) );
        }
        $temp = wp_tempnam( $name );
        if ( ! $temp || file_put_contents( $temp, $image ) !== strlen( $image ) ) {
            if ( $temp ) {
                wp_delete_file( $temp );
            }
            return new \WP_Error( 'draft_temp', __( 'WordPress could not prepare an image for upload.', 'seo-campaign-hub' ) );
        }
        try {
            $attachment = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $temp ], 0, $alt );
        } finally {
            if ( file_exists( $temp ) ) {
                wp_delete_file( $temp );
            }
        }
        if ( is_wp_error( $attachment ) || ! $attachment ) {
            return new \WP_Error( 'draft_media', __( 'WordPress could not upload one of the bundle images.', 'seo-campaign-hub' ) );
        }
        update_post_meta( $attachment, '_wp_attachment_image_alt', wp_slash( $alt ) );
        if ( get_post_meta( $attachment, '_wp_attachment_image_alt', true ) !== $alt ) {
            wp_delete_attachment( $attachment, true );
            return new \WP_Error( 'draft_alt', __( 'WordPress could not store an image’s alt text.', 'seo-campaign-hub' ) );
        }
        return (int) $attachment;
    }
}
