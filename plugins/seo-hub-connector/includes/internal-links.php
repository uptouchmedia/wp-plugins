<?php
/**
 * Adds (or takes back) a link from one page to another on the same site, on
 * words already in the page's text: in a paragraph, list or table, never in a
 * heading, button, existing link, code, shortcode, web address or HTML comment
 * (where blocks keep their settings). When SEO Hub sends the text around the
 * words, only the place with that text is used, so the link goes where the
 * owner saw it. Works on the post's content, or on Elementor's Text Editor
 * widgets for pages built with Elementor.
 *
 * The HTML functions here use no WordPress state, so they can be tested alone.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Elements whose text must not get a link. */
function seo_hub_link_skip_tags() {
	return array( 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'button', 'script', 'style', 'code', 'pre', 'textarea', 'select', 'option', 'label', 'title', 'svg', 'noscript', 'template', 'iframe', 'object', 'summary', 'caption', 'legend' );
}

/** Words SEO Hub may turn into a link: letters, numbers, spaces, hyphens and apostrophes, 2 to 80 characters. */
function seo_hub_valid_phrase( $phrase ) {
	return is_string( $phrase )
		&& strlen( $phrase ) <= 200
		&& (bool) preg_match( "/^[\\p{L}\\p{N}](?:[\\p{L}\\p{N}\\s'\\x{2019}-]*[\\p{L}\\p{N}])?$/u", $phrase )
		&& mb_strlen( $phrase, 'UTF-8' ) >= 2
		&& mb_strlen( $phrase, 'UTF-8' ) <= 80;
}

/**
 * A pattern for the words as they may be written in stored HTML: any case,
 * any run of spaces, non-breaking spaces or hyphens between words, straight or
 * curly apostrophes, and an optional plural "s" or "es" on the last word. Not
 * when joined to an address or file name ("/office-cleaning-guide/").
 */
function seo_hub_phrase_pattern( $phrase ) {
	$space = '(?:\s|&nbsp;|&#160;|\x{00A0}|-)+';
	$apos  = "(?:'|\\x{2019}|&\\#8217;|&\\#039;|&\\#39;|&rsquo;|&apos;)";
	$words = preg_split( '/\s+/u', trim( $phrase ) );
	$parts = array();
	foreach ( $words as $w ) {
		$q       = preg_quote( $w, '/' );
		$q       = preg_replace( "/'|\\x{2019}/u", $apos, $q );
		$parts[] = $q;
	}
	$parts[ count( $parts ) - 1 ] .= '(?:e?s)?';
	return '/(?<![\p{L}\p{N}\/._-])' . implode( $space, $parts ) . '(?![\p{L}\p{N}\/_-])/iu';
}

/** True when the HTML or JSON already links to the address (with or without a trailing slash). */
function seo_hub_links_to( $text, $url ) {
	$base = rtrim( $url, '/' );
	$alts = array( $base, str_replace( '/', '\\/', $base ) );
	foreach ( $alts as $u ) {
		if ( preg_match( '/href=\\\\?["\']' . preg_quote( $u, '/' ) . '(?:\\\\?\/)?\\\\?["\'#?]/i', $text ) ) {
			return true;
		}
	}
	return false;
}

/** Letters and numbers only, lower-cased: for comparing text however it is spaced, quoted or marked up. */
function seo_hub_squash( $text ) {
	$text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return mb_strtolower( (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', $text ), 'UTF-8' );
}

/**
 * Splits HTML into tags and comments (odd indexes) and text (even indexes),
 * with each piece's offset, and says for each text piece whether it is inside
 * an element that must not get a link. Quoted attribute values may contain ">".
 *
 * @return array{0: string[], 1: bool[], 2: int[]}
 */
function seo_hub_html_pieces( $html ) {
	$pieces  = preg_split( '/(<!--.*?-->|<[a-zA-Z\/!](?:"[^"]*"|\'[^\']*\'|[^\'">])*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
	$skip    = seo_hub_link_skip_tags();
	$depth   = array();
	$allowed = array();
	$offsets = array();
	$at      = 0;
	foreach ( $pieces as $i => $piece ) {
		$offsets[ $i ] = $at;
		$at           += strlen( $piece );
		if ( 1 === $i % 2 ) {
			if ( preg_match( '/^<(\/?)([a-zA-Z][a-zA-Z0-9-]*)/', $piece, $m ) ) {
				$name = strtolower( $m[2] );
				if ( in_array( $name, $skip, true ) ) {
					if ( '/' === $m[1] ) {
						$depth[ $name ] = max( 0, ( isset( $depth[ $name ] ) ? $depth[ $name ] : 0 ) - 1 );
					} elseif ( ! preg_match( '/^<[a-zA-Z][a-zA-Z0-9-]*\/>$|(\s|["\'])\/>$/', $piece ) ) {
						// Only an explicit "/>" closes at once; "<a href=http://x/>" is an opening tag.
						$depth[ $name ] = ( isset( $depth[ $name ] ) ? $depth[ $name ] : 0 ) + 1;
					}
				}
			}
			$allowed[ $i ] = false;
			continue;
		}
		$allowed[ $i ] = 0 === array_sum( $depth );
	}
	return array( $pieces, $allowed, $offsets );
}

/**
 * Wraps the words in a link: at the place whose surrounding text matches
 * $before / $after when given (either side may be cut short or empty), else
 * at the first place they appear in linkable text.
 *
 * @return array{html: string, text: string}|null|false Null when the words are not in linkable text;
 *   false when they are, but not with that surrounding text.
 */
function seo_hub_html_add_link( $html, $phrase, $href, $before = '', $after = '' ) {
	list( $pieces, $allowed, $offsets ) = seo_hub_html_pieces( $html );
	$pattern                            = seo_hub_phrase_pattern( $phrase );
	// Shortcodes hold settings, not text (even across tags, as in [button text="<b>x</b>"]),
	// and web addresses must stay whole.
	$blocked = array();
	if ( preg_match_all( '/\[[^\[\]]*\]|[^\s<>"\']*(?:https?:\/\/|www\.)[^\s<>"\']*/i', $html, $sc, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $sc[0] as $s ) {
			$blocked[] = array( $s[1], $s[1] + strlen( $s[0] ) );
		}
	}
	// The text before and after each piece, for matching the place the owner saw.
	$want_before = mb_substr( seo_hub_squash( $before ), -12, null, 'UTF-8' );
	$want_after  = mb_substr( seo_hub_squash( $after ), 0, 12, 'UTF-8' );
	$check       = '' !== $want_before || '' !== $want_after;
	$plain       = array();
	if ( $check ) {
		foreach ( $pieces as $i => $piece ) {
			$plain[ $i ] = 1 === $i % 2 ? '' : seo_hub_squash( $piece );
		}
	}
	$seen = false;
	foreach ( $pieces as $i => $text ) {
		if ( ! $allowed[ $i ] || '' === trim( $text ) ) {
			continue;
		}
		if ( ! preg_match_all( $pattern, $text, $found, PREG_OFFSET_CAPTURE ) ) {
			continue;
		}
		foreach ( $found[0] as $f ) {
			$start = $f[1];
			$end   = $start + strlen( $f[0] );
			foreach ( $blocked as $b ) {
				if ( $offsets[ $i ] + $start < $b[1] && $offsets[ $i ] + $end > $b[0] ) {
					continue 2;
				}
			}
			$seen = true;
			if ( $check ) {
				$prev = implode( '', array_slice( $plain, max( 0, $i - 12 ), min( $i, 12 ) ) ) . seo_hub_squash( substr( $text, 0, $start ) );
				$next = seo_hub_squash( substr( $text, $end ) ) . implode( '', array_slice( $plain, $i + 1, 12 ) );
				$ok_b = '' === $want_before || mb_substr( $prev, -mb_strlen( $want_before, 'UTF-8' ), null, 'UTF-8' ) === $want_before;
				$ok_a = '' === $want_after || mb_substr( $next, 0, mb_strlen( $want_after, 'UTF-8' ), 'UTF-8' ) === $want_after;
				// Both sides must agree, unless one was given empty.
				if ( ! $ok_b || ! $ok_a ) {
					continue;
				}
			}
			$pieces[ $i ] = substr( $text, 0, $start ) . '<a href="' . $href . '">' . $f[0] . '</a>' . substr( $text, $end );
			return array( 'html' => implode( '', $pieces ), 'text' => $f[0] );
		}
	}
	return $seen ? false : null;
}

/**
 * Removes a link to $href whose text is just those words (however the editor
 * has since added attributes such as rel or target). The words stay.
 *
 * @return string|null Null when there is no such link.
 */
function seo_hub_html_remove_link( $html, $phrase, $href ) {
	$raw     = html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$hrefs   = array_unique( array( preg_quote( $href, '/' ), preg_quote( $raw, '/' ), preg_quote( esc_html( $raw ), '/' ) ) );
	$pattern = '/<a\s(?:"[^"]*"|\'[^\']*\'|[^\'">])*?\bhref=(["\'])(?:' . implode( '|', $hrefs ) . ')\1(?:"[^"]*"|\'[^\']*\'|[^\'">])*>([^<]*)<\/a>/i';
	if ( ! preg_match_all( $pattern, $html, $found, PREG_OFFSET_CAPTURE ) ) {
		return null;
	}
	$words = seo_hub_phrase_pattern( $phrase );
	foreach ( $found[0] as $k => $f ) {
		$inner = $found[2][ $k ][0];
		if ( preg_match( $words, $inner, $m ) && $m[0] === $inner ) {
			return substr( $html, 0, $f[1] ) . $inner . substr( $html, $f[1] + strlen( $f[0] ) );
		}
	}
	return null;
}

/** True when the page is built with Elementor and Elementor is running, so its data, not the post content, is what visitors see. */
function seo_hub_elementor_built( $post_id ) {
	/**
	 * Whether Elementor is running. Filterable so tests can say so without
	 * firing Elementor's own hooks, which other plugins act on.
	 */
	$active = (bool) apply_filters( 'seo_hub_elementor_active', did_action( 'elementor/loaded' ) > 0 );
	return $active && 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true );
}

/**
 * Applies $edit to the HTML of each Elementor Text Editor widget in turn until
 * one returns a change. Returns the edit's result; null when none matched,
 * false when the words were found only with other text around them.
 */
function seo_hub_elementor_edit( &$elements, $edit ) {
	$seen = false;
	foreach ( $elements as &$el ) {
		if ( ! is_array( $el ) ) {
			continue;
		}
		if ( isset( $el['widgetType'] ) && 'text-editor' === $el['widgetType'] && isset( $el['settings']['editor'] ) && is_string( $el['settings']['editor'] ) ) {
			$result = $edit( $el['settings']['editor'] );
			if ( false === $result ) {
				$seen = true;
			} elseif ( null !== $result ) {
				$el['settings']['editor'] = is_array( $result ) ? $result['html'] : $result;
				return $result;
			}
		}
		if ( isset( $el['elements'] ) && is_array( $el['elements'] ) ) {
			$result = seo_hub_elementor_edit( $el['elements'], $edit );
			if ( false === $result ) {
				$seen = true;
			} elseif ( null !== $result ) {
				return $result;
			}
		}
	}
	unset( $el );
	return $seen ? false : null;
}

/** True when the address is on this site (www. or not). */
function seo_hub_same_site( $url ) {
	$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$home   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	return in_array( $scheme, array( 'http', 'https' ), true ) && '' !== $host && preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $home );
}

/**
 * Adds or removes a link in a post. $before / $after: the text around the
 * words where the link should go, as SEO Hub showed it (optional).
 *
 * @return array|WP_Error
 */
function seo_hub_internal_link( $post_id, $phrase, $url, $remove, $before = '', $after = '' ) {
	$post = get_post( $post_id );
	$href = esc_url( $url );
	if ( ! seo_hub_valid_phrase( $phrase ) ) {
		return new WP_Error( 'seo_hub_bad_phrase', 'The link text must be 2 to 80 letters, numbers, spaces, hyphens or apostrophes.', array( 'status' => 400 ) );
	}
	if ( '' === $href || ! seo_hub_same_site( $url ) ) {
		return new WP_Error( 'seo_hub_not_internal', 'The link must point to a page on this site.', array( 'status' => 400 ) );
	}
	if ( untrailingslashit( get_permalink( $post ) ) === untrailingslashit( $url ) ) {
		return new WP_Error( 'seo_hub_self_link', 'A page should not link to itself.', array( 'status' => 400 ) );
	}
	$edit = $remove
		? function ( $html ) use ( $phrase, $href ) {
			return seo_hub_html_remove_link( $html, $phrase, $href );
		}
		: function ( $html ) use ( $phrase, $href, $before, $after ) {
			return seo_hub_html_add_link( $html, $phrase, $href, $before, $after );
		};

	if ( seo_hub_elementor_built( $post_id ) ) {
		$raw  = get_post_meta( $post_id, '_elementor_data', true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : null );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'seo_hub_elementor_unreadable', 'This page\'s Elementor data could not be read. Add the link in Elementor.', array( 'status' => 409 ) );
		}
		if ( ! $remove && seo_hub_links_to( is_string( $raw ) ? $raw : wp_json_encode( $data ), $url ) ) {
			return new WP_Error( 'seo_hub_already_linked', 'This page already links to that page.', array( 'status' => 409 ) );
		}
		$result = seo_hub_elementor_edit( $data, $edit );
		if ( ! is_array( $result ) && ! is_string( $result ) ) {
			return seo_hub_link_not_found( $remove, true, false === $result );
		}
		$json = wp_json_encode( $data );
		if ( ! is_string( $json ) || '' === $json ) {
			return new WP_Error( 'seo_hub_elementor_unwritable', 'This page\'s Elementor data could not be saved. Add the link in Elementor.', array( 'status' => 500 ) );
		}
		update_post_meta( $post_id, '_elementor_data', wp_slash( $json ) );
		// Elementor caches this page's rendered widgets and CSS; drop only this page's copies.
		delete_post_meta( $post_id, '_elementor_element_cache' );
		delete_post_meta( $post_id, '_elementor_css' );
		delete_post_meta( $post_id, '_elementor_page_assets' );
		seo_hub_purge( $post_id );
		return array( 'id' => (int) $post_id, 'where' => 'elementor', 'text' => is_array( $result ) ? $result['text'] : $phrase, 'removed' => (bool) $remove );
	}

	// Saving re-filters the whole content for users who may not post
	// unfiltered HTML; refuse rather than silently strip what an admin added.
	if ( ! current_user_can( 'unfiltered_html' ) && wp_kses_post( $post->post_content ) !== $post->post_content ) {
		return new WP_Error(
			'seo_hub_filtered_content',
			'This page contains HTML your WordPress user is not allowed to save, so changing it here could remove some of it. Add the link in the WordPress editor, or connect SEO Hub with an administrator account.',
			array( 'status' => 409 )
		);
	}
	if ( ! $remove && seo_hub_links_to( $post->post_content, $url ) ) {
		return new WP_Error( 'seo_hub_already_linked', 'This page already links to that page.', array( 'status' => 409 ) );
	}
	$result = $edit( $post->post_content );
	if ( ! is_array( $result ) && ! is_string( $result ) ) {
		return seo_hub_link_not_found( $remove, false, false === $result );
	}
	// Saved as a normal edit, so WordPress keeps a revision to go back to.
	$saved = wp_update_post(
		array(
			'ID'           => $post_id,
			'post_content' => wp_slash( is_array( $result ) ? $result['html'] : $result ),
		),
		true
	);
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	seo_hub_purge( $post_id );
	return array( 'id' => (int) $post_id, 'where' => 'content', 'text' => is_array( $result ) ? $result['text'] : $phrase, 'removed' => (bool) $remove );
}

function seo_hub_link_not_found( $remove, $elementor, $elsewhere ) {
	if ( $remove ) {
		return new WP_Error( 'seo_hub_link_not_found', 'That link is no longer on the page as SEO Hub added it (it may have been edited or removed already).', array( 'status' => 404 ) );
	}
	if ( $elsewhere ) {
		return new WP_Error(
			'seo_hub_context_not_found',
			'Those words are in the page, but not in that sentence where SEO Hub can edit it (the sentence may come from a reusable block, pattern or shortcode, or the page changed since the last sync). Sync and try again, or add the link in the editor.',
			array( 'status' => 404 )
		);
	}
	return new WP_Error(
		'seo_hub_text_not_found',
		$elementor
			? 'Those words are not in a Text Editor widget SEO Hub can edit on this page (they may be in a heading, button, existing link or template, or split by formatting such as bold). Add the link in Elementor.'
			: 'Those words are not in text SEO Hub can edit on this page (they may be in a heading, button, existing link, template or widget, or split by formatting such as bold). Add the link in the WordPress editor.',
		array( 'status' => 404 )
	);
}
