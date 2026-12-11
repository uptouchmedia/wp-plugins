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
	$row                 = \AIOSEO\Plugin\Common\Models\Post::getPost( $page_id );
	$row->robots_default = false;
	$row->robots_noindex = true;
	$row->og_title       = 'KEEP-OG-TITLE';
	$row->save();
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

list( $admin_pw ) = WP_Application_Passwords::create_new_application_password( $admin->ID, array( 'name' => 'ci' ) );
list( $sub_pw )   = WP_Application_Passwords::create_new_application_password( $sub_id, array( 'name' => 'ci' ) );

$uploads = wp_upload_dir();
wp_mkdir_p( $uploads['basedir'] );
file_put_contents(
	$uploads['basedir'] . '/seo-hub-test.json',
	wp_json_encode( array( 'admin_pw' => $admin_pw, 'sub_pw' => $sub_pw, 'page_id' => $page_id, 'page_url' => get_permalink( $page_id ), 'att_id' => $att_id, 'img_post' => $img_post ) )
);
echo 'setup done';
