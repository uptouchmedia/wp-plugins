<?php
/** Keeps an installation working: upgrades, copies of the site, and problems the owner should hear about. */

defined( 'ABSPATH' ) || exit;

/**
 * Activation does not run when a plugin updates itself or a site is migrated, so check on every
 * admin visit, and before anything that uses the table. Each step is safe to repeat.
 */
function updp_upgrade() {
	if ( ! wp_next_scheduled( 'updp_hourly' ) ) {
		wp_schedule_event( time() + 300, 'hourly', 'updp_hourly' );
	}
	if ( UPDP_VERSION === get_option( 'updp_version' ) ) {
		return;
	}
	// One request upgrades. Others that arrive meanwhile wait for it, because they need the new table.
	for ( $try = 0; ! updp_lock( -1 ); $try++ ) {
		if ( $try >= 20 ) {
			return;
		}
		usleep( 250000 );
	}
	if ( UPDP_VERSION !== updp_saved_version() ) {
		updp_upgrade_locked();
	}
	updp_unlock( -1 );
}
add_action( 'admin_init', 'updp_upgrade' );

/** The version another request may have just saved, past this request's own cache. */
function updp_saved_version() {
	global $wpdb;
	wp_cache_delete( 'updp_version', 'options' );
	return $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'updp_version'" );
}

function updp_upgrade_locked() {
	if ( ! updp_install_table() || ! updp_install_import_table() ) {
		return; // The version stays old, so the next call tries again.
	}
	if ( get_option( 'updp_settings' ) && ! get_option( 'updp_live_site' ) ) {
		updp_set_live_site();
	}
	// Up to 0.2.0, sent and scheduled newsletters stayed drafts.
	foreach ( get_posts( array( 'post_type' => 'updp_newsletter', 'post_status' => array( 'draft', 'pending', 'private' ), 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_updp_state' ) ) as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery
		updp_sync_post_status( $id );
	}
	update_option( 'updp_version', UPDP_VERSION, false );
}

/** The site's address without scheme or "www.", so switching to https does not look like a move. */
function updp_site_address() {
	return strtolower( preg_replace( '#^https?://(www\.)?#i', '', untrailingslashit( get_option( 'home' ) ) ) );
}

function updp_set_live_site() {
	update_option( 'updp_live_site', updp_site_address(), false );
}

/**
 * True on a staging or backup copy. It has the live site's key and list, so without this check
 * it could email real subscribers.
 */
function updp_is_copy() {
	$live = get_option( 'updp_live_site' );
	return $live && updp_site_address() !== $live;
}

/** Remember the latest problem that happened while nobody was looking. */
function updp_note_problem( $message ) {
	update_option( 'updp_problem', array( time(), mb_substr( $message, 0, 250 ) ), false );
}

/** Remember that the site-wide signup limit was reached. Later successes do not clear this one. */
function updp_note_limit( $limit ) {
	$last = get_option( 'updp_limit_hit' );
	if ( ! is_array( $last ) || $last[0] < time() - MINUTE_IN_SECONDS ) {
		update_option( 'updp_limit_hit', array( time(), $limit ), false );
	}
}

function updp_clear_problem() {
	if ( get_option( 'updp_problem' ) ) {
		delete_option( 'updp_problem' );
	}
}

add_action( 'admin_notices', function () {
	$screen = get_current_screen();
	if ( ! current_user_can( 'manage_options' ) || ! $screen || ( 'dashboard' !== $screen->id && false === strpos( $screen->id, 'updp' ) ) ) {
		return;
	}
	$link = ' <a href="' . esc_url( updp_settings_url() ) . '">' . esc_html__( 'Newsletter settings', 'uptouch-dispatch' ) . '</a>';
	if ( updp_is_copy() ) {
		/* translators: %s: site address */
		echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( 'Newsletters are paused here, because this looks like a copy of %s. If this is now the live site, say so in the settings.', 'uptouch-dispatch' ), get_option( 'updp_live_site' ) ) ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}
	$problem = get_option( 'updp_problem' );
	if ( is_array( $problem ) ) {
		/* translators: 1: time span such as "2 hours", 2: error message */
		echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'Newsletter signups had a problem %1$s ago: %2$s The plugin retries every hour.', 'uptouch-dispatch' ), human_time_diff( $problem[0] ), rtrim( $problem[1], '.' ) . '.' ) ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}
	$import = updp_import_info();
	if ( 'paused' === $import['state'] && $import['error'] ) {
		/* translators: %s: error message */
		echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'The subscriber import stopped: %s', 'uptouch-dispatch' ), $import['error'] ) ) . ' <a href="' . esc_url( updp_import_url() ) . '">' . esc_html__( 'Open the import', 'uptouch-dispatch' ) . '</a></p></div>';
	}
	$hit = get_option( 'updp_limit_hit' );
	if ( is_array( $hit ) && $hit[0] > time() - WEEK_IN_SECONDS ) {
		/* translators: 1: time span such as "2 hours", 2: number of emails */
		echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( 'The newsletter signup form reached its limit of %2$d confirmation emails in an hour, %1$s ago. People who signed up after that were asked to try again later, and no email was sent to them. This can be a busy day or someone misusing the form.', 'uptouch-dispatch' ), human_time_diff( $hit[0] ), $hit[1] ) ) . '</p></div>';
	}
} );

/**
 * Ask Resend whether this site's setup will work.
 *
 * @return true|WP_Error
 */
function updp_check_connection() {
	$s = updp_settings();
	foreach ( array( 'segment' => $s['segment_id'], 'topic' => $s['topic_id'] ) as $what => $id ) {
		$res = updp_api( 'GET', '/' . $what . 's/' . rawurlencode( $id ) );
		if ( is_wp_error( $res ) ) {
			/* translators: 1: "segment" or "topic", 2: error message */
			return new WP_Error( 'updp_check', sprintf( __( 'Resend could not find this site’s %1$s: %2$s', 'uptouch-dispatch' ), $what, $res->get_error_message() ) );
		}
	}
	$domains = updp_api( 'GET', '/domains?limit=100' );
	if ( is_wp_error( $domains ) ) {
		return $domains;
	}
	$domain = strtolower( substr( strrchr( $s['from_email'], '@' ), 1 ) );
	$found  = false;
	foreach ( $domains['data'] ?? array() as $d ) {
		if ( strtolower( $d['name'] ?? '' ) === $domain ) {
			$found = true;
			if ( in_array( $d['status'] ?? '', array( 'not_started', 'pending', 'failed' ), true ) ) {
				/* translators: %s: domain */
				return new WP_Error( 'updp_check', sprintf( __( '%s is in Resend but not verified yet, so email from it will be refused.', 'uptouch-dispatch' ), $domain ) );
			}
		}
	}
	if ( ! $found && empty( $domains['has_more'] ) ) {
		/* translators: %s: domain */
		return new WP_Error( 'updp_check', sprintf( __( 'The From address uses %s, which is not one of your domains in Resend.', 'uptouch-dispatch' ), $domain ) );
	}
	return true;
}

/** Things worth fixing before a newsletter goes out. They do not block sending. */
function updp_content_warnings( $post ) {
	$html = updp_newsletter_html( $post );
	$out  = array();
	if ( strlen( $html ) > 100000 ) {
		$out[] = __( 'This email is over 100 KB. Gmail cuts long emails short, which can hide the unsubscribe link. Shorten it.', 'uptouch-dispatch' );
	}
	preg_match_all( '/\{{2,}[^{}]*\}{2,}/', $html, $m );
	foreach ( array_unique( $m[0] ) as $tag ) {
		if ( ! preg_match( '/^\{\{\{(contact\.[a-z0-9_]+(\|[^{}]*)?|RESEND_UNSUBSCRIBE_URL)\}\}\}$/', $tag ) ) {
			/* translators: %s: the placeholder as typed */
			$out[] = sprintf( __( '%s will not be filled in. Placeholders look like {{{contact.first_name|there}}}.', 'uptouch-dispatch' ), $tag );
		}
	}
	if ( in_array( updp_import_info()['state'], array( 'running', 'paused' ), true ) ) {
		$out[] = __( 'The subscriber import is not finished. People who are not added yet will not get this newsletter.', 'uptouch-dispatch' );
	}
	$p = new WP_HTML_Tag_Processor( updp_render_content( $post->post_content ) );
	while ( $p->next_tag( 'a' ) ) {
		if ( in_array( trim( (string) $p->get_attribute( 'href' ) ), array( '', '#' ), true ) ) {
			$out[] = __( 'A button or link does not go anywhere. Add its address in the editor.', 'uptouch-dispatch' );
			break;
		}
	}
	return $out;
}

/** Whether an address belongs to a "range/bits" block. */
function updp_ip_in( $ip, $range ) {
	list( $net, $bits ) = explode( '/', $range );
	$ip  = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- false for anything that is not an IP.
	$net = inet_pton( $net );
	if ( false === $ip || strlen( $ip ) !== strlen( $net ) ) {
		return false;
	}
	$bytes = intdiv( (int) $bits, 8 );
	$rest  = (int) $bits % 8;
	if ( substr( $ip, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
		return false;
	}
	return ! $rest || ( ord( $ip[ $bytes ] ) >> ( 8 - $rest ) ) === ( ord( $net[ $bytes ] ) >> ( 8 - $rest ) );
}

/**
 * The visitor's address. Behind Cloudflare every visitor seems to come from Cloudflare, and the
 * real address is in a header. That header is believed only when Cloudflare sent the request.
 * Ranges: https://www.cloudflare.com/ips/
 */
function updp_client_ip() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
		$cloudflare = array(
			'103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '104.16.0.0/13', '104.24.0.0/14',
			'108.162.192.0/18', '131.0.72.0/22', '141.101.64.0/18', '162.158.0.0/15', '172.64.0.0/13',
			'173.245.48.0/20', '188.114.96.0/20', '190.93.240.0/20', '197.234.240.0/22', '198.41.128.0/17',
			'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
			'2a06:98c0::/29', '2c0f:f248::/32',
		);
		foreach ( $cloudflare as $range ) {
			if ( updp_ip_in( $ip, $range ) ) {
				$real = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
				$ip   = filter_var( $real, FILTER_VALIDATE_IP ) ? $real : $ip;
				break;
			}
		}
	}
	return apply_filters( 'updp_client_ip', $ip );
}
