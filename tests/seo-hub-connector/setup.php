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

list( $admin_pw ) = WP_Application_Passwords::create_new_application_password( $admin->ID, array( 'name' => 'ci' ) );
list( $sub_pw )   = WP_Application_Passwords::create_new_application_password( $sub_id, array( 'name' => 'ci' ) );

$uploads = wp_upload_dir();
wp_mkdir_p( $uploads['basedir'] );
file_put_contents(
	$uploads['basedir'] . '/seo-hub-test.json',
	wp_json_encode( array( 'admin_pw' => $admin_pw, 'sub_pw' => $sub_pw, 'page_id' => $page_id, 'page_url' => get_permalink( $page_id ) ) )
);
echo 'setup done';
