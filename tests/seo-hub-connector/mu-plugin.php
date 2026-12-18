<?php
/**
 * Test-only helpers, loaded as a must-use plugin inside the Playground test
 * site. Never shipped: it lives outside plugins/.
 */

/*
 * GET /wp-json/seo-hub-test/v1/update-check
 * Feeds the updater a fixed set of GitHub releases and reports what
 * WordPress then offers as an update.
 */
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'seo-hub-test/v1',
			'/update-check',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'update_plugins' );
				},
				'callback'            => 'seo_hub_test_update_check',
			)
		);
		// The page's All in One SEO row and post meta mirror, to check what a write changed.
		register_rest_route(
			'seo-hub-test/v1',
			'/aioseo/(?P<id>\\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'callback'            => function ( WP_REST_Request $request ) {
					$id  = (int) $request['id'];
					$row = \AIOSEO\Plugin\Common\Models\Post::getPost( $id );
					return array(
						'title'            => $row->title,
						'description'      => $row->description,
						'robots_noindex'   => (bool) $row->robots_noindex,
						'og_title'         => $row->og_title,
						'meta_title'       => get_post_meta( $id, '_aioseo_title', true ),
						'meta_description' => get_post_meta( $id, '_aioseo_description', true ),
					);
				},
			)
		);
	}
);

function seo_hub_test_update_check() {
	$download = 'https://github.com/uptouchmedia/wp-plugins/releases/download/';
	$release  = function ( $tag, $assets, $extra = array() ) use ( $download ) {
		$list = array();
		foreach ( $assets as $name => $url ) {
			$list[] = array( 'name' => $name, 'browser_download_url' => $url ? $url : $download . $tag . '/' . $name );
		}
		return array_merge( array( 'tag_name' => $tag, 'draft' => false, 'prerelease' => false, 'assets' => $list ), $extra );
	};
	$ours = array( 'seo-hub-connector.zip' => null, 'seo-hub-connector.json' => null );

	// Page 1: 100 newer releases of another plugin, as in a busy monorepo.
	$page1 = array();
	for ( $i = 0; $i < 100; $i++ ) {
		$page1[] = $release( "other-plugin/v1.0.$i", array( 'other-plugin.zip' => null ) );
	}
	// Page 2: this plugin's releases, with the cases the updater must skip.
	// Versions sit far above the real one so an update is always due.
	$page2 = array(
		$release( 'seo-hub-connector/v90.9.0', $ours, array( 'draft' => true ) ),
		$release( 'seo-hub-connector/v90.8.0', $ours, array( 'prerelease' => true ) ),
		$release( 'seo-hub-connector/v90.7.0', array() ),
		$release( 'seo-hub-connector/v90.6.0', array( 'seo-hub-connector.zip' => 'https://example.test/seo-hub-connector.zip' ) ),
		$release( 'seo-hub-connector/v90.4.0', $ours, array( 'html_url' => 'https://example.test/90.4.0', 'body' => 'Notes' ) ),
		$release( 'seo-hub-connector/v90.3.5', $ours ),
	);
	$manifest = array( 'version' => '90.4.0', 'requires' => '5.8', 'requires_php' => '7.4', 'tested' => '6.9' );

	$api_calls      = 0;
	$manifest_calls = 0;
	$reply          = function ( $body ) {
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	$mock = function ( $pre, $args, $url ) use ( $page1, $page2, $manifest, $download, $reply, &$api_calls, &$manifest_calls ) {
		if ( 0 === strpos( $url, 'https://api.github.com/' ) ) {
			++$api_calls;
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			return $reply( '1' === ( isset( $query['page'] ) ? $query['page'] : '1' ) ? $page1 : $page2 );
		}
		if ( $download . 'seo-hub-connector/v90.4.0/seo-hub-connector.json' === $url ) {
			++$manifest_calls;
			return $reply( $manifest );
		}
		if ( false !== strpos( $url, 'api.wordpress.org' ) ) {
			return $reply( array( 'plugins' => array(), 'translations' => array(), 'no_update' => array() ) );
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $mock, 10, 3 );

	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-includes/update.php';
	delete_site_transient( Uptouch_Plugin_Updater::cache_key( 'seo-hub-connector' ) );
	delete_site_transient( 'update_plugins' );
	wp_update_plugins();
	remove_filter( 'pre_http_request', $mock, 10 );

	$basename  = plugin_basename( SEO_HUB_CONNECTOR_FILE );
	$transient = get_site_transient( 'update_plugins' );
	$offer     = isset( $transient->response[ $basename ] ) ? $transient->response[ $basename ] : null;
	$foreign   = apply_filters( 'update_plugins_github.com', false, array(), 'other-plugin/other-plugin.php', array() );

	return array(
		'installed'      => SEO_HUB_CONNECTOR_VERSION,
		'offered'        => $offer ? $offer->new_version : null,
		'package'        => $offer ? $offer->package : null,
		'requires_php'   => $offer && isset( $offer->requires_php ) ? $offer->requires_php : null,
		'foreign_result' => $foreign,
		'api_calls'      => $api_calls,
		'manifest_calls' => $manifest_calls,
	);
}

// Tells the connector Elementor is active, so it edits Elementor data for pages
// marked as built with it. (Firing Elementor's own "loaded" hook instead would make
// other plugins, such as All in One SEO, load their Elementor integrations and fail.)
add_filter( 'seo_hub_elementor_active', '__return_true' );

/*
 * GET /wp-json/seo-hub-test/v1/elementor/<id>
 * The page's Elementor data as stored, to check what a link write changed.
 */
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'seo-hub-test/v1',
			'/elementor/(?P<id>\\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'callback'            => function ( WP_REST_Request $request ) {
					return array( 'data' => json_decode( get_post_meta( (int) $request['id'], '_elementor_data', true ), true ) );
				},
			)
		);
	}
);
