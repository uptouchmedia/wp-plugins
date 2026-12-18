<?php
/**
 * Plugin Name:       SEO Hub Connector
 * Plugin URI:        https://github.com/uptouchmedia/wp-plugins/tree/main/plugins/seo-hub-connector
 * Description:       Lets your SEO Hub dashboard read and update SEO titles, meta descriptions, image alt text and internal links. Works with Yoast SEO, Rank Math, SEOPress, The SEO Framework and All in One SEO, or outputs the tags itself when no SEO plugin is active.
 * Version:           0.7.0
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

define( 'SEO_HUB_CONNECTOR_VERSION', '0.7.0' );
define( 'SEO_HUB_CONNECTOR_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-uptouch-plugin-updater.php';
require_once __DIR__ . '/includes/internal-links.php';
( new Uptouch_Plugin_Updater(
	__FILE__,
	'seo-hub-connector',
	SEO_HUB_CONNECTOR_VERSION,
	'SEO Hub Connector',
	'Lets your SEO Hub dashboard read and update SEO titles, meta descriptions, image alt text and internal links.'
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
	switch ( seo_hub_seo_plugin() ) {
		case 'slimseo':
			return false;
		case 'aioseo':
			return seo_hub_aioseo_ready();
		default:
			return true;
	}
}

/*
 * All in One SEO keeps titles and descriptions in its own table
 * ({prefix}aioseo_posts), read through its Post model; the _aioseo_* post
 * meta is only a mirror. Writes change just the fields sent, the way its own
 * posts-list quick edit does: its savePost() resets every field left out on
 * some versions (robots, social, keyphrases), so it is not used here.
 */
function seo_hub_aioseo_ready() {
	return function_exists( 'aioseo' )
		&& class_exists( 'AIOSEO\Plugin\Common\Models\Post' )
		&& method_exists( 'AIOSEO\Plugin\Common\Models\Post', 'getPost' );
}

function seo_hub_aioseo_read( $post_id ) {
	$row = \AIOSEO\Plugin\Common\Models\Post::getPost( $post_id );
	return array(
		'title'       => (string) $row->title,
		'description' => (string) $row->description,
	);
}

/**
 * @param int   $post_id
 * @param array $values  Cleaned values by field ("title", "description"); '' clears.
 * @return true|WP_Error
 */
function seo_hub_aioseo_write( $post_id, $values ) {
	try {
		$row = \AIOSEO\Plugin\Common\Models\Post::getPost( $post_id );
		foreach ( $values as $field => $value ) {
			// Empty means "use All in One SEO's default for this post type".
			$row->$field = '' === $value ? null : $value;
		}
		$row->save();
		// Check by reading back, as older versions report no save errors. Only
		// set-or-cleared is compared: All in One SEO may tidy the text itself.
		$saved = \AIOSEO\Plugin\Common\Models\Post::getPost( $post_id );
		foreach ( $values as $field => $value ) {
			if ( ( '' === $value ) !== ( '' === (string) $saved->$field ) ) {
				return new WP_Error( 'seo_hub_aioseo_failed', 'All in One SEO did not save the ' . $field . '.', array( 'status' => 500 ) );
			}
		}
		foreach ( $values as $field => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $post_id, '_aioseo_' . $field );
			} else {
				update_post_meta( $post_id, '_aioseo_' . $field, wp_slash( $value ) );
			}
		}
		$meta = isset( aioseo()->meta->metaData ) ? aioseo()->meta->metaData : null;
		if ( $meta && method_exists( $meta, 'bustPostCache' ) ) {
			$meta->bustPostCache( $post_id );
		}
		do_action( 'aioseo_insert_post', $post_id ); // As All in One SEO does after its own saves.
	} catch ( \Throwable $e ) {
		return new WP_Error( 'seo_hub_aioseo_failed', 'All in One SEO could not save: ' . $e->getMessage(), array( 'status' => 500 ) );
	}
	return true;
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
	if ( 'aioseo' === seo_hub_seo_plugin() ) {
		// Without its model (an odd version), its post meta mirror is the best guess.
		$values = seo_hub_aioseo_ready() ? seo_hub_aioseo_read( $post_id ) : array(
			'title'       => (string) get_post_meta( $post_id, '_aioseo_title', true ),
			'description' => (string) get_post_meta( $post_id, '_aioseo_description', true ),
		);
	} else {
		$keys   = seo_hub_meta_keys();
		$values = array(
			'title'       => (string) get_post_meta( $post_id, $keys['title'], true ),
			'description' => (string) get_post_meta( $post_id, $keys['description'], true ),
		);
	}
	return array(
		'id'          => (int) $post_id,
		'seo_plugin'  => seo_hub_seo_plugin(),
		'title'       => $values['title'],
		'description' => $values['description'],
	);
}

/**
 * Identifies a picture at any size. For uploads it is the path under the
 * uploads folder ("2026/04/photo-300x200.jpg" gives "2026/04/photo.jpg"), so
 * a file with the same name from another month stays separate; other images
 * are keyed by host and path. Must match imageKey() in SEO Hub.
 */
function seo_hub_image_key( $src ) {
	$parts = wp_parse_url( (string) $src );
	$path  = strtolower( rawurldecode( isset( $parts['path'] ) ? $parts['path'] : '' ) );
	$at    = strpos( $path, '/wp-content/uploads/' );
	$key   = false !== $at
		? substr( $path, $at + strlen( '/wp-content/uploads/' ) )
		: strtolower( isset( $parts['host'] ) ? $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) : '' ) . $path;
	$key   = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/', '', $key );
	return preg_replace( '/-scaled(?=\.[a-z0-9]+$)/', '', $key );
}

/** Editing images inside post content needs WordPress 6.2's HTML tag processor. */
function seo_hub_image_alt_available() {
	return class_exists( 'WP_HTML_Tag_Processor' );
}

/**
 * Sets the alt text of one picture wherever it appears in a post's content.
 * An image with a "wp-image-ID" class matches only by that attachment ID;
 * other images match by file (see seo_hub_image_key). By default only fills
 * in missing alt text. Cover blocks are skipped: their alt text is kept in the
 * block's settings, and changing only the HTML would break the block.
 *
 * @return array|WP_Error
 */
/**
 * Where an image from the Media Library is still used, looking beyond what a
 * visitor sees: content and excerpts of every post, page and custom item in
 * any status including the trash (not revisions), post settings (featured
 * images, page-builder data such as Elementor's, galleries, custom fields),
 * site settings (logo, icon, theme and plugin settings, widgets), term images,
 * user settings and comments. It matches every file name the image has had
 * (scaled, edited), its ID in classes, block settings, shortcodes, lists and
 * serialized settings. It errs towards "used": a loose match only keeps an
 * image from being offered for deletion.
 *
 * Returns up to 10 places, each array( 'kind' => ..., 'label' => ... ).
 */
function seo_hub_media_usage( $id ) {
	global $wpdb;
	$id    = (int) $id;
	$found = array();

	// Every file name this image has had: the current one, the original before
	// WordPress scaled it, and earlier versions kept when it was edited. Each
	// becomes a stem ("2026/04/photo") that also matches the resized copies.
	$file = (string) get_post_meta( $id, '_wp_attached_file', true );
	if ( '' === $file ) {
		// Without a file name, uses by address cannot be found: never offer it for deletion.
		return array( array( 'kind' => 'unknown', 'label' => 'no file recorded for this image, so its uses cannot be checked' ) );
	}
	$base = wp_upload_dir()['basedir'];
	if ( 0 === strpos( $file, $base ) ) {
		$file = ltrim( substr( $file, strlen( $base ) ), '/' );
	}
	$dir   = dirname( $file );
	$dir   = '.' === $dir ? '' : $dir . '/';
	$names = array( basename( $file ) );
	$meta  = wp_get_attachment_metadata( $id );
	if ( is_array( $meta ) && ! empty( $meta['original_image'] ) ) {
		$names[] = $meta['original_image'];
	}
	$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
	if ( is_array( $backups ) ) {
		foreach ( $backups as $b ) {
			if ( ! empty( $b['file'] ) ) {
				$names[] = $b['file'];
			}
		}
	}
	$stems = array();
	foreach ( $names as $n ) {
		$n = preg_replace( '/\.[a-z0-9]+$/i', '', basename( $n ) );
		$n = preg_replace( '/(-e\d{13})?(-scaled)?(-\d+x\d+)?$/', '', $n );
		if ( strlen( $n ) >= 3 ) {
			$stems[ $dir . $n ] = true;
		}
	}

	// Addresses (every file name, also JSON-escaped) are distinctive: matched in any text.
	$addr = array();
	foreach ( array_keys( $stems ) as $stem ) {
		$addr[] = '%' . $wpdb->esc_like( $stem ) . '%';
		$addr[] = '%' . $wpdb->esc_like( str_replace( '/', '\/', $stem ) ) . '%';
	}
	$addr = array_values( array_unique( $addr ) );
	// The bare ID is not: plugins store small numbers everywhere. In content it is
	// matched only in image markup and shortcodes ...
	$content_ids = array();
	foreach ( array( 'wp-image-' . $id . '"', 'wp-image-' . $id . ' ', '"id":' . $id . ',', '"id":' . $id . '}', 'ids="' . $id . '"', 'ids="' . $id . ',', ',' . $id . '"', ', ' . $id . '"', ',' . $id . ',', ', ' . $id . ',', ' id="' . $id . '"', 'include="' . $id ) as $p ) {
		$content_ids[] = '%' . $wpdb->esc_like( $p ) . '%';
	}
	// ... and in settings only under image-like names, as the whole value, a list or a serialized value.
	$id_values = array( (string) $id, $id . ',%', '%,' . $id, '%,' . $id . ',%', '%' . $wpdb->esc_like( ';i:' . $id . ';' ) . '%', '%' . $wpdb->esc_like( 's:' . strlen( (string) $id ) . ':"' . $id . '";' ) . '%' );
	$imageish  = array( 'image', 'img', 'logo', 'icon', 'photo', 'picture', 'avatar', 'background', 'banner', 'thumbnail', 'gallery', 'media', 'attachment', 'cover', 'slide', 'hero' );
	// Inside any serialized setting: the ID as the value of a key ending in an image word or
	// "id", such as array( 'image_id' => 12 ) or array( 'custom_logo' => 12 ).
	$pairs = array();
	foreach ( array( 'image', 'img', 'logo', 'icon', 'photo', 'thumbnail', 'avatar', 'background', 'banner', 'gallery', 'attachment', 'media', 'id' ) as $w ) {
		$pairs[] = '%' . $wpdb->esc_like( $w . '";i:' . $id . ';' ) . '%';
		$pairs[] = '%' . $wpdb->esc_like( $w . '";s:' . strlen( (string) $id ) . ':"' . $id . '";' ) . '%';
	}
	$any       = function ( $column, $patterns ) {
		return array( '(' . implode( ' OR ', array_fill( 0, count( $patterns ), "$column LIKE %s" ) ) . ')', $patterns );
	};
	$named     = function ( $key_col, $val_col, $also = '' ) use ( $any, $imageish, $id_values, $wpdb ) {
		list( $k, $ka ) = $any( $key_col, array_map( function ( $w ) use ( $wpdb ) {
			return '%' . $wpdb->esc_like( $w ) . '%';
		}, $imageish ) );
		list( $v, $va ) = $any( $val_col, $id_values );
		return array( "(($k$also) AND $v)", array_merge( $ka, $va ) );
	};
	$add = function ( $kind, $label ) use ( &$found ) {
		$found[] = array( 'kind' => $kind, 'label' => $label );
	};
	// A field saved by Advanced Custom Fields: "_name" holds its field key.
	$acf = function ( $value ) {
		return is_string( $value ) && 0 === strpos( $value, 'field_' );
	};

	// 1. Content and excerpts of anything except revisions and other attachments; the trash
	//    counts too, since restoring a post would bring back a broken image.
	$pats            = array_merge( $addr, $content_ids );
	list( $c1, $a1 ) = $any( 'post_content', $pats );
	list( $c2, $a2 ) = $any( 'post_excerpt', $pats );
	$rows            = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT ID, post_title, post_type, post_status FROM {$wpdb->posts}
			 WHERE post_type NOT IN ('revision', 'attachment') AND post_status <> 'auto-draft' AND ($c1 OR $c2) LIMIT 10",
			array_merge( $a1, $a2 )
		)
	);
	foreach ( $rows as $r ) {
		$add( 'content', sprintf( '%s "%s" (%s)', $r->post_type, $r->post_title, $r->post_status ) );
	}

	// 2. Settings of posts and pages: featured image, galleries, page-builder data, image fields.
	list( $ca, $aa ) = $any( 'pm.meta_value', array_merge( $addr, $pairs ) );
	list( $cn, $an ) = $named( 'pm.meta_key', 'pm.meta_value' );
	$from            = "FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		WHERE pm.post_id <> %d AND p.post_type <> 'revision' AND p.post_status <> 'auto-draft'";
	$rows            = $wpdb->get_results(
		$wpdb->prepare( "SELECT p.ID, p.post_title, p.post_type, p.post_status, pm.meta_key $from AND ($ca OR $cn) LIMIT 10", array_merge( array( $id ), $aa, $an ) )
	);
	// A bare "12" under any other name counts only if it is an Advanced Custom Fields field.
	// Searched separately, so unrelated numbers cannot crowd out the certain matches above.
	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, p.post_type, p.post_status, pm.meta_key $from AND pm.meta_value = %s LIMIT 500", $id, (string) $id ) ) as $r ) {
		if ( count( $rows ) < 10 && $acf( get_post_meta( (int) $r->ID, '_' . $r->meta_key, true ) ) ) {
			$rows[] = $r;
		}
	}
	foreach ( $rows as $r ) {
		$what = '_thumbnail_id' === $r->meta_key ? 'featured image' : 'setting ' . $r->meta_key;
		$add( 'post_setting', sprintf( '%s "%s" (%s, %s)', $r->post_type, $r->post_title, $r->post_status, $what ) );
	}

	// 3. Site settings: logo, icon, theme settings, widgets, image settings of plugins.
	list( $ca, $aa ) = $any( 'option_value', array_merge( $addr, $pairs ) );
	list( $k, $ka )  = $any( 'option_name', array_map( function ( $w ) use ( $wpdb ) {
		return '%' . $wpdb->esc_like( $w ) . '%';
	}, $imageish ) );
	list( $v, $va )  = $any( 'option_value', $id_values );
	$not_temp        = array( $wpdb->esc_like( '_transient' ) . '%', $wpdb->esc_like( '_site_transient' ) . '%' );
	$names           = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options}
			 WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s
			   AND ($ca OR (($k OR option_name LIKE %s OR option_name LIKE %s) AND $v)
			        OR (option_name IN ('site_icon', 'site_logo') AND option_value = %s)) LIMIT 10",
			array_merge( $not_temp, $aa, $ka, array( $wpdb->esc_like( 'theme_mods_' ) . '%', $wpdb->esc_like( 'widget_' ) . '%' ), $va, array( (string) $id ) )
		)
	);
	// Fields on an ACF options page are saved as "options_x" with "_options_x" naming the field.
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value = %s LIMIT 200", $wpdb->esc_like( 'options_' ) . '%', (string) $id ) ) as $name ) {
		if ( count( $names ) < 10 && ! in_array( $name, $names, true ) && $acf( get_option( '_' . $name ) ) ) {
			$names[] = $name;
		}
	}
	foreach ( $names as $name ) {
		$add( 'site_setting', 'site setting ' . $name );
	}

	// 4. Images of categories and other terms.
	list( $ca, $aa ) = $any( 'tm.meta_value', array_merge( $addr, $pairs ) );
	list( $cn, $an ) = $named( 'tm.meta_key', 'tm.meta_value' );
	$rows            = $wpdb->get_results(
		$wpdb->prepare( "SELECT t.name, tm.meta_key FROM {$wpdb->termmeta} tm JOIN {$wpdb->terms} t ON t.term_id = tm.term_id WHERE $ca OR $cn LIMIT 10", array_merge( $aa, $an ) )
	);
	foreach ( $rows as $r ) {
		$add( 'term', sprintf( 'term "%s" (%s)', $r->name, $r->meta_key ) );
	}

	// 5. User settings (profile pictures from avatar plugins, for example).
	list( $ca, $aa ) = $any( 'meta_value', array_merge( $addr, $pairs ) );
	list( $cn, $an ) = $named( 'meta_key', 'meta_value' );
	$rows            = $wpdb->get_results(
		$wpdb->prepare( "SELECT user_id, meta_key FROM {$wpdb->usermeta} WHERE meta_key <> 'session_tokens' AND ($ca OR $cn) LIMIT 10", array_merge( $aa, $an ) )
	);
	foreach ( $rows as $r ) {
		$add( 'user_setting', sprintf( 'user #%d (%s)', $r->user_id, $r->meta_key ) );
	}

	// 6. Comments.
	list( $c, $a ) = $any( 'comment_content', array_merge( $addr, $content_ids ) );
	$n             = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE $c", $a ) );
	if ( $n ) {
		$add( 'comment', sprintf( '%d comment%s', $n, 1 === $n ? '' : 's' ) );
	}

	return array_slice( $found, 0, 10 );
}

function seo_hub_set_image_alt( $post_id, $alt, $attachment_id, $image_key, $overwrite ) {
	$post = get_post( $post_id );
	// Saving re-filters the whole content for users who may not post
	// unfiltered HTML; refuse rather than silently strip what an admin added.
	if ( ! current_user_can( 'unfiltered_html' ) && wp_kses_post( $post->post_content ) !== $post->post_content ) {
		return new WP_Error(
			'seo_hub_filtered_content',
			'This page contains HTML your WordPress user is not allowed to save, so changing it here could remove some of it. Set this alt text in the WordPress editor, or connect SEO Hub with an administrator account.',
			array( 'status' => 409 )
		);
	}
	$p       = new WP_HTML_Tag_Processor( $post->post_content );
	$counts  = array( 'matched' => 0, 'updated' => 0, 'skipped_cover' => 0 );
	$id_rule = $attachment_id ? '/(^|\s)wp-image-' . (int) $attachment_id . '(\s|$)/' : null;

	while ( $p->next_tag( array( 'tag_name' => 'img' ) ) ) {
		$class = (string) $p->get_attribute( 'class' );
		$src   = (string) $p->get_attribute( 'src' );
		$has_id = (bool) preg_match( '/(^|\s)wp-image-\d+(\s|$)/', $class );
		$match  = ( $has_id && $id_rule )
			? (bool) preg_match( $id_rule, $class )
			: ( '' !== $image_key && seo_hub_image_key( $src ) === $image_key );
		if ( ! $match ) {
			continue;
		}
		++$counts['matched'];
		if ( preg_match( '/(^|\s)wp-block-cover__image-background(\s|$)/', $class ) ) {
			++$counts['skipped_cover'];
			continue;
		}
		$current = $p->get_attribute( 'alt' );
		if ( ! $overwrite && is_string( $current ) && '' !== trim( $current ) ) {
			continue;
		}
		if ( is_string( $current ) && $current === $alt ) {
			continue; // Already right: no edit, no revision.
		}
		$p->set_attribute( 'alt', $alt );
		++$counts['updated'];
	}

	if ( $counts['updated'] > 0 ) {
		// Saved as a normal edit, so WordPress keeps a revision to go back to.
		$saved = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $p->get_updated_html() ),
			),
			true
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		seo_hub_purge( $post_id );
	}
	return array_merge( array( 'id' => (int) $post_id ), $counts );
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
						'features'   => array_merge( seo_hub_image_alt_available() ? array( 'image_alt' ) : array(), array( 'media_usage', 'internal_links' ) ),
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
						$values = array();
						foreach ( array( 'title', 'description' ) as $field ) {
							if ( null !== $request->get_param( $field ) ) {
								$values[ $field ] = seo_hub_clean_text( $request->get_param( $field ) );
							}
						}
						if ( ! $values ) {
							return seo_hub_read_meta( $post_id ); // Nothing to change.
						}
						if ( 'aioseo' === seo_hub_seo_plugin() ) {
							$saved = seo_hub_aioseo_write( $post_id, $values );
							if ( is_wp_error( $saved ) ) {
								return $saved;
							}
						} else {
							$keys = seo_hub_meta_keys();
							foreach ( $values as $field => $value ) {
								if ( '' === $value ) {
									delete_post_meta( $post_id, $keys[ $field ] );
								} else {
									update_post_meta( $post_id, $keys[ $field ], wp_slash( $value ) );
								}
							}
						}
						seo_hub_purge( $post_id );
						return seo_hub_read_meta( $post_id );
					},
				),
			)
		);

		register_rest_route(
			'seo-hub/v1',
			'/media-usage',
			array(
				'methods'             => 'POST',
				// Reading every post (including other people's drafts) needs editor rights.
				'permission_callback' => function () {
					return current_user_can( 'upload_files' ) && current_user_can( 'edit_others_posts' );
				},
				'args'                => array(
					'ids' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'integer', 'minimum' => 1 ),
						'maxItems' => 20,
					),
				),
				'callback'            => function ( WP_REST_Request $request ) {
					$out = array();
					foreach ( array_unique( array_map( 'intval', $request->get_param( 'ids' ) ) ) as $id ) {
						$post = get_post( $id );
						if ( ! $post || 'attachment' !== $post->post_type ) {
							$out[ $id ] = array( 'exists' => false, 'used' => false, 'where' => array() );
							continue;
						}
						$where      = seo_hub_media_usage( $id );
						$out[ $id ] = array( 'exists' => true, 'used' => (bool) $where, 'where' => $where );
					}
					return array( 'results' => $out );
				},
			)
		);

		register_rest_route(
			'seo-hub/v1',
			'/internal-link/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can_edit,
				'args'                => array(
					'phrase' => array( 'type' => 'string', 'required' => true ),
					'url'    => array( 'type' => 'string', 'required' => true ),
					'remove' => array( 'type' => 'boolean', 'default' => false ),
					'before' => array( 'type' => 'string', 'default' => '', 'maxLength' => 400 ),
					'after'  => array( 'type' => 'string', 'default' => '', 'maxLength' => 400 ),
				),
				'callback'            => function ( WP_REST_Request $request ) {
					return seo_hub_internal_link(
						(int) $request['id'],
						trim( (string) $request->get_param( 'phrase' ) ),
						trim( (string) $request->get_param( 'url' ) ),
						(bool) $request->get_param( 'remove' ),
						(string) $request->get_param( 'before' ),
						(string) $request->get_param( 'after' )
					);
				},
			)
		);

		register_rest_route(
			'seo-hub/v1',
			'/image-alt/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can_edit,
				'args'                => array(
					'alt'           => array( 'type' => 'string', 'required' => true ),
					'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'image_key'     => array( 'type' => 'string' ),
					'overwrite'     => array( 'type' => 'boolean', 'default' => false ),
				),
				'callback'            => function ( WP_REST_Request $request ) {
					if ( ! seo_hub_image_alt_available() ) {
						return new WP_Error(
							'seo_hub_needs_wp_6_2',
							'Setting alt text inside page content needs WordPress 6.2 or newer.',
							array( 'status' => 501 )
						);
					}
					$attachment_id = (int) $request->get_param( 'attachment_id' );
					$image_key     = strtolower( trim( (string) $request->get_param( 'image_key' ) ) );
					if ( ! $attachment_id && '' === $image_key ) {
						return new WP_Error( 'seo_hub_no_image', 'Say which image: attachment_id or image_key.', array( 'status' => 400 ) );
					}
					$alt = seo_hub_clean_text( $request->get_param( 'alt' ) );
					if ( '' === $alt && $request->get_param( 'overwrite' ) ) {
						return new WP_Error( 'seo_hub_empty_overwrite', 'Refusing to replace existing alt text with nothing.', array( 'status' => 400 ) );
					}
					return seo_hub_set_image_alt(
						(int) $request['id'],
						$alt,
						$attachment_id,
						$image_key,
						(bool) $request->get_param( 'overwrite' )
					);
				},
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
