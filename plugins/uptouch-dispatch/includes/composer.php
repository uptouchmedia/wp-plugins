<?php
/** Newsletters are written in the block editor. */

defined( 'ABSPATH' ) || exit;

add_action( 'init', function () {
	register_post_type( 'updp_newsletter', array(
		'labels'       => array(
			'name'          => __( 'Newsletters', 'uptouch-dispatch' ),
			'singular_name' => __( 'Newsletter', 'uptouch-dispatch' ),
			'add_new'       => __( 'New newsletter', 'uptouch-dispatch' ),
			'add_new_item'  => __( 'New newsletter', 'uptouch-dispatch' ),
			'edit_item'     => __( 'Edit newsletter', 'uptouch-dispatch' ),
			'not_found'     => __( 'No newsletters yet.', 'uptouch-dispatch' ),
		),
		'public'       => false,
		'show_ui'      => true,
		'show_in_rest' => true,
		'menu_icon'    => 'dashicons-email-alt',
		'supports'     => array( 'title', 'editor', 'custom-fields', 'revisions' ),
		'map_meta_cap' => true,
		// Sending happens on the review screen. Without this, "Publish" in the editor would look like "Send".
		'capabilities' => array( 'publish_posts' => 'do_not_allow' ),
	) );
	register_post_meta( 'updp_newsletter', '_updp_preview', array(
		'type'              => 'string',
		'single'            => true,
		'show_in_rest'      => true,
		'sanitize_callback' => 'sanitize_text_field',
		'auth_callback'     => function ( $allowed, $key, $post_id ) {
			return current_user_can( 'edit_post', $post_id );
		},
	) );
} );

/** Only blocks that survive in an email. */
add_filter( 'allowed_block_types_all', function ( $allowed, $context ) {
	if ( empty( $context->post ) || 'updp_newsletter' !== $context->post->post_type ) {
		return $allowed;
	}
	return array( 'core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/image', 'core/buttons', 'core/button', 'core/quote', 'core/separator', 'core/spacer' );
}, 10, 2 );

add_action( 'enqueue_block_editor_assets', function () {
	$screen = get_current_screen();
	if ( ! $screen || 'updp_newsletter' !== $screen->post_type ) {
		return;
	}
	wp_enqueue_script( 'updp-editor', UPDP_URL . 'assets/editor.js', array( 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-core-data' ), UPDP_VERSION, true );
	wp_localize_script( 'updp-editor', 'updpEditor', array( 'reviewUrl' => admin_url( 'admin.php?page=updp-review&post=' ) ) );
	wp_add_inline_style( 'wp-edit-post', '.editor-post-publish-button__button{display:none!important}' );
} );

add_filter( 'enter_title_here', function ( $text, $post ) {
	return 'updp_newsletter' === $post->post_type ? __( 'Email subject', 'uptouch-dispatch' ) : $text;
}, 10, 2 );

function updp_review_url( $post_id ) {
	return admin_url( 'admin.php?page=updp-review&post=' . (int) $post_id );
}

add_filter( 'post_row_actions', function ( $actions, $post ) {
	if ( 'updp_newsletter' === $post->post_type && 'trash' !== $post->post_status && current_user_can( 'edit_others_posts' ) ) {
		$actions['updp_review'] = '<a href="' . esc_url( updp_review_url( $post->ID ) ) . '">' . esc_html__( 'Review and send', 'uptouch-dispatch' ) . '</a>';
	}
	if ( 'post' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password && current_user_can( 'edit_others_posts' ) ) {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=updp_from_post&post=' . $post->ID ), 'updp_from_post_' . $post->ID );
		$actions['updp_from_post'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Make newsletter', 'uptouch-dispatch' ) . '</a>';
	}
	return $actions;
}, 10, 2 );

/** Start a newsletter draft from a published post. */
add_action( 'admin_post_updp_from_post', function () {
	$id = (int) ( $_GET['post'] ?? 0 );
	check_admin_referer( 'updp_from_post_' . $id );
	$post = get_post( $id );
	if ( ! $post || 'publish' !== $post->post_status || $post->post_password || ! current_user_can( 'edit_others_posts' ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'uptouch-dispatch' ), 403 );
	}
	$content = '';
	$img     = get_the_post_thumbnail_url( $post, 'large' );
	if ( $img ) {
		$content .= '<!-- wp:image --><figure class="wp-block-image"><img src="' . esc_url( $img ) . '" alt="' . esc_attr( get_post_meta( get_post_thumbnail_id( $post ), '_wp_attachment_image_alt', true ) ) . '"/></figure><!-- /wp:image -->' . "\n\n";
	}
	$intro    = has_excerpt( $post ) ? $post->post_excerpt : wp_trim_words( wp_strip_all_tags( excerpt_remove_blocks( strip_shortcodes( $post->post_content ) ) ), 60 );
	$content .= '<!-- wp:paragraph --><p>' . esc_html( wp_specialchars_decode( wp_strip_all_tags( $intro ), ENT_QUOTES ) ) . '</p><!-- /wp:paragraph -->' . "\n\n";
	$content .= '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html__( 'Read more', 'uptouch-dispatch' ) . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';

	$new = wp_insert_post( wp_slash( array(
		'post_type'    => 'updp_newsletter',
		'post_status'  => 'draft',
		'post_title'   => $post->post_title,
		'post_content' => $content,
	) ), true );
	if ( is_wp_error( $new ) ) {
		wp_die( esc_html( $new->get_error_message() ) );
	}
	wp_safe_redirect( get_edit_post_link( $new, 'raw' ) );
	exit;
} );

add_filter( 'manage_updp_newsletter_posts_columns', function ( $cols ) {
	return array( 'cb' => $cols['cb'], 'title' => __( 'Subject', 'uptouch-dispatch' ), 'updp_state' => __( 'Status', 'uptouch-dispatch' ), 'date' => $cols['date'] );
} );
add_action( 'manage_updp_newsletter_posts_custom_column', function ( $col, $id ) {
	if ( 'updp_state' === $col ) {
		echo esc_html( updp_state_label( $id ) );
	}
}, 10, 2 );
