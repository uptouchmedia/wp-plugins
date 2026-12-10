<?php
/**
 * Plugin Name:       SEO Hub Connector
 * Plugin URI:        https://github.com/uptouchmedia/wp-plugins/tree/main/plugins/seo-hub-connector
 * Description:       Lets your SEO Hub dashboard read and update SEO titles and meta descriptions. Works with Yoast SEO, Rank Math, SEOPress and The SEO Framework, or outputs the tags itself when no SEO plugin is active.
 * Version:           0.3.0
 * Requires at least: 5.8
 * Requires PHP:      7.2
 * Author:            Uptouch Media
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI:        https://github.com/uptouchmedia/wp-plugins
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SEO_HUB_CONNECTOR_VERSION', '0.3.0' );
define( 'SEO_HUB_CONNECTOR_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-uptouch-plugin-updater.php';
( new Uptouch_Plugin_Updater(
	__FILE__,
	'seo-hub-connector',
	SEO_HUB_CONNECTOR_VERSION,
	'SEO Hub Connector',
	'Lets your SEO Hub dashboard read and update SEO titles and meta descriptions.'
) )->register();

/** Which SEO plugin stores the title and description on this site. */
function seo_hub_seo_plugin() {
	if ( defined( 'WPSEO_VERSION' ) ) {
		return 'yoast';
	}
	if ( defined( 'RANK_MATH_VERSION' ) ) {
		return 'rankmath';
	}
	if ( defined( 'SEOPRESS_VERSION' ) ) {
		return 'seopress';
	}
	if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
		return 'seoframework';
	}
	if ( defined( 'AIOSEO_VERSION' ) ) {
		return 'aioseo';
	}
	if ( defined( 'SLIM_SEO_VER' ) ) {
		return 'slimseo';
	}
	return 'none';
}

/**
 * False when an SEO plugin is active whose storage this connector does not
 * write to yet. Nothing is written or printed then, so tags are never doubled.
 */
function seo_hub_supported() {
	return ! in_array( seo_hub_seo_plugin(), array( 'aioseo', 'slimseo' ), true );
}

/** Tell page-cache plugins that this post's HTML has changed. */
function seo_hub_purge( $post_id ) {
	clean_post_cache( $post_id );
	if ( function_exists( 'rocket_clean_post' ) ) {
		rocket_clean_post( $post_id );
	}
	if ( function_exists( 'w3tc_flush_post' ) ) {
		w3tc_flush_post( $post_id );
	}
	if ( function_exists( 'wp_cache_post_change' ) ) {
		wp_cache_post_change( $post_id );
	}
	if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
		wpfc_clear_post_cache_by_id( $post_id );
	}
	do_action( 'litespeed_purge_post', $post_id );
	do_action( 'seo_hub_meta_updated', $post_id );
}

/**
 * Plain one-line text. Unlike sanitize_text_field() this keeps "%xx"
 * sequences, which SEO plugins use for variables such as %%sitename%%.
 */
function seo_hub_clean_text( $value ) {
	// Protect a "<" that does not start a tag (as in "I <3 cakes") from strip_tags.
	$value = wp_pre_kses_less_than( wp_check_invalid_utf8( (string) $value ) );
	// Stored as plain text: SEO plugins and the fallback output escape it when printing.
	$value = wp_specialchars_decode( wp_strip_all_tags( $value, true ), ENT_QUOTES );
	return trim( preg_replace( '/\s+/u', ' ', $value ) );
}

function seo_hub_meta_keys() {
	switch ( seo_hub_seo_plugin() ) {
		case 'yoast':
			return array( 'title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc' );
		case 'rankmath':
			return array( 'title' => 'rank_math_title', 'description' => 'rank_math_description' );
		case 'seopress':
			return array( 'title' => '_seopress_titles_title', 'description' => '_seopress_titles_desc' );
		case 'seoframework':
			return array( 'title' => '_genesis_title', 'description' => '_genesis_description' );
		default:
			return array( 'title' => '_seo_hub_title', 'description' => '_seo_hub_description' );
	}
}

function seo_hub_read_meta( $post_id ) {
	$keys = seo_hub_meta_keys();
	return array(
		'id'          => (int) $post_id,
		'seo_plugin'  => seo_hub_seo_plugin(),
		'title'       => (string) get_post_meta( $post_id, $keys['title'], true ),
		'description' => (string) get_post_meta( $post_id, $keys['description'], true ),
	);
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'seo-hub/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'callback'            => function () {
					return array(
						'version'    => SEO_HUB_CONNECTOR_VERSION,
						'supported'  => seo_hub_supported(),
						'seo_plugin' => seo_hub_seo_plugin(),
					);
				},
			)
		);

		$can_edit = function ( WP_REST_Request $request ) {
			$post = get_post( (int) $request['id'] );
			if ( ! $post ) {
				// Say "not found" only to users who could edit posts anyway.
				return current_user_can( 'edit_posts' )
					? new WP_Error( 'rest_post_invalid_id', 'Invalid post ID.', array( 'status' => 404 ) )
					: false;
			}
			return current_user_can( 'edit_post', $post->ID );
		};

		register_rest_route(
			'seo-hub/v1',
			'/meta/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $can_edit,
					'callback'            => function ( WP_REST_Request $request ) {
						return seo_hub_read_meta( (int) $request['id'] );
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $can_edit,
					'args'                => array(
						'title'       => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
					),
					'callback'            => function ( WP_REST_Request $request ) {
						$post_id = (int) $request['id'];
						if ( ! seo_hub_supported() ) {
							return new WP_Error(
								'seo_hub_unsupported',
								'This site uses an SEO plugin that SEO Hub cannot write to yet. Edit the title and description in WordPress.',
								array( 'status' => 409 )
							);
						}
						$keys = seo_hub_meta_keys();
						foreach ( array( 'title', 'description' ) as $field ) {
							if ( null === $request->get_param( $field ) ) {
								continue;
							}
							$value = seo_hub_clean_text( $request->get_param( $field ) );
							if ( '' === $value ) {
								delete_post_meta( $post_id, $keys[ $field ] );
							} else {
								update_post_meta( $post_id, $keys[ $field ], wp_slash( $value ) );
							}
						}
						seo_hub_purge( $post_id );
						return seo_hub_read_meta( $post_id );
					},
				),
			)
		);
	}
);

/*
 * Fallback output, used only when no SEO plugin is active: print the stored
 * title and meta description on single posts and pages.
 */
add_filter(
	'pre_get_document_title',
	function ( $title ) {
		if ( 'none' !== seo_hub_seo_plugin() || ! is_singular() ) {
			return $title;
		}
		$custom = get_post_meta( get_queried_object_id(), '_seo_hub_title', true );
		return $custom ? esc_html( $custom ) : $title;
	},
	20
);

add_action(
	'wp_head',
	function () {
		if ( 'none' !== seo_hub_seo_plugin() || ! is_singular() ) {
			return;
		}
		$description = get_post_meta( get_queried_object_id(), '_seo_hub_description', true );
		if ( $description ) {
			printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $description ) );
		}
	},
	1
);
