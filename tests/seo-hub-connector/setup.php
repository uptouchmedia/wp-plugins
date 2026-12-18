<?php
/*
 * Runs once inside the Playground test site (blueprint runPHP step): creates a
 * page, a subscriber, and application passwords, and writes them where the
 * test script can fetch them.
 */
require_once '/wordpress/wp-load.php';

$admin   = get_user_by( 'login', 'admin' );
$sub_id  = wp_insert_user( array( 'user_login' => 'sub', 'user_pass' => wp_generate_password(), 'role' => 'subscriber', 'user_email' => 'sub@example.test' ) );
$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Celebration Cakes', 'post_content' => '<p>Fresh cakes baked daily.</p>' ) );

// With All in One SEO, give the page other settings that a title or
// description write must leave alone.
if ( function_exists( 'aioseo' ) && class_exists( 'AIOSEO\\Plugin\\Common\\Models\\Post' ) ) {
	// All in One SEO 5.0.7+ creates a post's first row with INSERT ... ON DUPLICATE KEY
	// UPDATE ... LAST_INSERT_ID(), which Playground's SQLite database cannot run (MySQL can).
	// Create the row plainly, so every save below is an update, as on a site in use.
	global $wpdb;
	$now = gmdate( 'Y-m-d H:i:s' );
	$wpdb->insert( $wpdb->prefix . 'aioseo_posts', array( 'post_id' => $page_id, 'created' => $now, 'updated' => $now ) );
	$row                 = \AIOSEO\Plugin\Common\Models\Post::getPost( $page_id );
	$row->robots_default = false;
	$row->robots_noindex = true;
	$row->og_title       = 'KEEP-OG-TITLE';
	$row->save();
	// 5.0.1+ records the database's answer when a save fails.
	$aioseo_error = isset( $row->lastError ) ? (string) $row->lastError : '';
}

// An image attachment and a post that uses it in several ways, for the alt text endpoint.
$uploads_url = wp_upload_dir()['baseurl'];
$att_id      = wp_insert_attachment(
	array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Cake photo', 'post_status' => 'inherit', 'guid' => $uploads_url . '/cake-photo.jpg' ),
	'cake-photo.jpg'
);
$img_post = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'Image test',
		'post_content' => implode(
			"\n",
			array(
				'<!-- wp:image {"id":' . $att_id . '} --><figure class="wp-block-image size-large"><img src="' . $uploads_url . '/cake-photo-1024x768.jpg" alt="" class="wp-image-' . $att_id . '"/></figure><!-- /wp:image -->',
				'<!-- wp:image --><figure class="wp-block-image"><img src="https://cdn.example.test/img/Sale-Banner-300x200.png"/></figure><!-- /wp:image -->',
				'<!-- wp:image {"id":' . $att_id . '} --><figure class="wp-block-image"><img src="' . $uploads_url . '/cake-photo.jpg" alt="Keep this" class="wp-image-' . $att_id . '"/></figure><!-- /wp:image -->',
				'<!-- wp:cover {"id":' . $att_id . '} --><div class="wp-block-cover"><img class="wp-block-cover__image-background wp-image-' . $att_id . '" alt="" src="' . $uploads_url . '/cake-photo.jpg"/></div><!-- /wp:cover -->',
				'<!-- wp:paragraph --><p>Unrelated <img src="' . $uploads_url . '/other.jpg" alt=""/></p><!-- /wp:paragraph -->',
				// Same file name, another upload month, another attachment: must never match.
				'<!-- wp:image --><figure class="wp-block-image"><img src="' . $uploads_url . '/2025/01/cake-photo.jpg" alt="" class="wp-image-' . ( $att_id + 1000 ) . '"/></figure><!-- /wp:image -->',
			)
		),
	)
);

// Images for the media-usage endpoint: one used nowhere, and one each used only
// as a featured image, only in a draft, only inside page-builder data, and only as the site icon.
$mk = function ( $file ) {
	return wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => $file, 'post_status' => 'inherit' ), '2026/03/' . $file );
};
$unused   = $mk( 'lonely-photo.jpg' );
$featured = $mk( 'feature-photo.jpg' );
$in_draft = $mk( 'draft-photo-scaled.jpg' );
$builder  = $mk( 'builder-photo.jpg' );
$icon     = $mk( 'icon-photo.png' );
set_post_thumbnail( $page_id, $featured );
wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft with image', 'post_content' => '<p><img src="' . $uploads_url . '/2026/03/draft-photo-768x512.jpg" alt=""/></p>' ) );
update_post_meta( $page_id, '_elementor_data', wp_slash( wp_json_encode( array( array( 'settings' => array( 'image' => array( 'url' => $uploads_url . '/2026/03/builder-photo.jpg' ) ) ) ) ) ) );
update_option( 'site_icon', $icon );
// Uses found only by ID or by an old file name.
$gallery  = $mk( 'gallery-photo.jpg' );
$edited   = $mk( 'edited-photo-e1712345678901.jpg' );
$serial   = $mk( 'menu-photo.jpg' );
$excerpt  = $mk( 'excerpt-photo.jpg' );
$no_file  = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'no file', 'post_status' => 'inherit' ) );
wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Classic gallery', 'post_content' => '[gallery ids="' . ( $gallery + 5000 ) . ', ' . $gallery . '"]' ) );
wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Before the edit', 'post_content' => '<p><img src="' . $uploads_url . '/2026/03/edited-photo-300x200.jpg" alt=""/></p>' ) );
update_post_meta( $page_id, 'mega_menu_item', array( 'image_id' => $serial ) );
wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Excerpt', 'post_content' => 'Text', 'post_excerpt' => '<img src="' . $uploads_url . '/2026/03/excerpt-photo.jpg"/>' ) );
// A number that happens to equal an image's ID, in settings that have nothing to do with images.
$numbered = $mk( 'numbered-photo.jpg' );
update_post_meta( $page_id, 'seo_score', (string) $numbered );
update_option( 'some_plugin_limit', (string) $numbered );
update_option( 'some_plugin_settings', array( 'items' => $numbered, 'list' => array( $numbered => 'x' ) ) );
// An Advanced Custom Fields image field: "hero" holds the ID, "_hero" names the field.
$acf = $mk( 'acf-photo.jpg' );
update_post_meta( $page_id, 'hero', (string) $acf );
update_post_meta( $page_id, '_hero', 'field_6512abc' );
$media = compact( 'unused', 'featured', 'in_draft', 'builder', 'icon', 'gallery', 'edited', 'serial', 'excerpt', 'no_file', 'numbered', 'acf' );

// Posts for the internal-link endpoint: one with block content, and one built with Elementor.
$link_post = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'Link test',
		'post_content' => '<!-- wp:heading --><h2>Celebration cakes</h2><!-- /wp:heading --><!-- wp:paragraph --><p>We bake <strong>fresh</strong> celebration cakes to order.</p><!-- /wp:paragraph -->',
	)
);
$el_post = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Elementor test', 'post_content' => '<p>Old copy</p>' ) );
update_post_meta( $el_post, '_elementor_edit_mode', 'builder' );
update_post_meta(
	$el_post,
	'_elementor_data',
	wp_slash( wp_json_encode( array( array( 'elements' => array( array( 'widgetType' => 'heading', 'settings' => array( 'title' => 'Celebration cakes' ) ), array( 'widgetType' => 'text-editor', 'settings' => array( 'editor' => '<p>Ask about our celebration cakes.</p>' ) ) ) ) ) ) )
);

list( $admin_pw ) = WP_Application_Passwords::create_new_application_password( $admin->ID, array( 'name' => 'ci' ) );
list( $sub_pw )   = WP_Application_Passwords::create_new_application_password( $sub_id, array( 'name' => 'ci' ) );

$uploads = wp_upload_dir();
wp_mkdir_p( $uploads['basedir'] );
file_put_contents(
	$uploads['basedir'] . '/seo-hub-test.json',
	wp_json_encode( array( 'admin_pw' => $admin_pw, 'sub_pw' => $sub_pw, 'page_id' => $page_id, 'page_url' => get_permalink( $page_id ), 'att_id' => $att_id, 'img_post' => $img_post, 'aioseo_error' => isset( $aioseo_error ) ? $aioseo_error : '', 'link_post' => $link_post, 'el_post' => $el_post, 'media' => $media ) )
);
echo 'setup done';
