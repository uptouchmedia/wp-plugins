<?php
/**
 * Local signups. This table records who asked, who confirmed and when. Resend holds the live
 * list, including unsubscribes.
 *
 * Anyone can type anyone's address into the form, so a request waits in the pending_ columns.
 * first_name, source and requested_at take its values only when the owner of the address confirms.
 */

defined( 'ABSPATH' ) || exit;

const UPDP_TOKEN_DAYS = 7;

function updp_table() {
	global $wpdb;
	return $wpdb->prefix . 'updp_signups';
}

/** Create the table or bring it up to date. Returns whether it is ready. */
function updp_install_table() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta(
		'CREATE TABLE ' . updp_table() . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		email varchar(191) NOT NULL,
		first_name varchar(100) NOT NULL DEFAULT '',
		status varchar(20) NOT NULL DEFAULT 'pending',
		token_hash varchar(64) NOT NULL DEFAULT '',
		source varchar(500) NOT NULL DEFAULT '',
		requested_at datetime NOT NULL,
		confirmed_at datetime NULL,
		synced tinyint(1) NOT NULL DEFAULT 0,
		sync_error varchar(255) NOT NULL DEFAULT '',
		pending_name varchar(100) NOT NULL DEFAULT '',
		pending_source varchar(500) NOT NULL DEFAULT '',
		pending_at datetime NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY email (email),
		KEY token_hash (token_hash)
		) " . $wpdb->get_charset_collate() . ';'
	);
	// phpcs:disable WordPress.DB.PreparedSQL
	if ( ! $wpdb->get_var( 'SHOW COLUMNS FROM ' . updp_table() . " LIKE 'pending_at'" ) ) {
		return false;
	}
	// Up to 0.1.1 a request was kept in the main columns. Links already sent must keep working.
	return false !== $wpdb->query( 'UPDATE ' . updp_table() . " SET pending_name = first_name, pending_source = source, pending_at = requested_at WHERE pending_at IS NULL AND (status = 'pending' OR token_hash <> '')" );
	// phpcs:enable
}

/**
 * Limits are rows in the options table holding "<end of the window><six digits of count>" as one
 * number, so that a single UPDATE both checks and counts. Requests arriving together cannot slip
 * past, and the window does not grow while requests keep coming.
 */
function updp_limit_row( $what ) {
	return 'updp_rl_' . md5( $what );
}

/** Whether a limit is used up already, without counting. */
function updp_limit_reached( $what, $limit ) {
	global $wpdb;
	$value = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", updp_limit_row( $what ) ) );
	return $value >= time() * 1000000 && $value % 1000000 >= $limit;
}

/** Count an event and say whether it is still within the limit. */
function updp_within_limit( $what, $limit, $seconds ) {
	global $wpdb;
	$row   = updp_limit_row( $what );
	$fresh = ( time() + $seconds ) * 1000000;
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $row, (string) $fresh ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS SIGNED) < %d", (string) $fresh, $row, time() * 1000000 ) );
	return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS SIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS SIGNED) %% 1000000 < %d", $row, $limit ) );
}

/** One connection owns a whole /64 of IPv6 addresses, so those count as one visitor. */
function updp_visitor_key( $ip ) {
	$bytes = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- false for anything that is not an IP.
	if ( false === $bytes || 16 !== strlen( $bytes ) ) {
		return $ip;
	}
	if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $bytes, 0, 12 ) ) {
		return inet_ntop( substr( $bytes, 12 ) ); // ::ffff:a.b.c.d is an IPv4 address.
	}
	return bin2hex( substr( $bytes, 0, 8 ) ) . '/64';
}

/** A first name as it may appear in an email: short, plain, and without placeholder brackets. */
function updp_clean_name( $name ) {
	return mb_substr( trim( str_replace( array( '{', '}' ), '', sanitize_text_field( $name ) ) ), 0, 60 );
}

/** The page a signup came from, if it is on this site, without the query string or fragment. */
function updp_clean_source( $source ) {
	$url  = wp_parse_url( trim( (string) $source ) );
	$bare = function ( $host ) {
		return preg_replace( '/^www\./', '', strtolower( (string) $host ) );
	};
	if ( ! is_array( $url ) || empty( $url['host'] ) || ! in_array( strtolower( $url['scheme'] ?? '' ), array( 'http', 'https' ), true ) || $bare( $url['host'] ) !== $bare( wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
		return '';
	}
	return mb_substr( esc_url_raw( $url['scheme'] . '://' . $url['host'] . ( isset( $url['port'] ) ? ':' . $url['port'] : '' ) . ( $url['path'] ?? '/' ) ), 0, 500 );
}

/**
 * Handle a signup request.
 *
 * The caller shows the same message whether or not the address is already known, so the form
 * cannot be used to find out who is subscribed.
 *
 * @return true|WP_Error
 */
function updp_signup( $email, $first_name, $source ) {
	global $wpdb;
	$email      = strtolower( trim( sanitize_email( $email ) ) );
	$first_name = updp_clean_name( $first_name );
	if ( ! is_email( $email ) || strlen( $email ) > 191 ) {
		return new WP_Error( 'updp_email', __( 'Please enter a valid email address.', 'uptouch-dispatch' ) );
	}
	if ( updp_missing() ) {
		return new WP_Error( 'updp_setup', __( 'Signups are not open yet. Please try again later.', 'uptouch-dispatch' ) );
	}
	updp_upgrade();

	// Generous, because phones on one mobile network and people at one event share an address.
	if ( ! updp_within_limit( 'ip' . updp_visitor_key( updp_client_ip() ), 60, HOUR_IN_SECONDS ) ) {
		return new WP_Error( 'updp_busy', __( 'Too many signups from your connection. Please try again in an hour.', 'uptouch-dispatch' ) );
	}
	// Looked at before the limit per address, so that a refusal here gives every address the same
	// answer and does not use up its three tries. Counted after it, so only emails count.
	$site_limit = max( 0, min( 999999, (int) apply_filters( 'updp_signup_emails_per_hour', 200 ) ) );
	$site_busy  = new WP_Error( 'updp_site_busy', __( 'We are getting a lot of signups right now. Please try again later.', 'uptouch-dispatch' ) );
	if ( ! $site_limit || updp_limit_reached( 'site', $site_limit ) ) {
		updp_note_limit( $site_limit );
		return $site_busy;
	}
	// Stops the form being used to flood someone else's inbox.
	if ( ! updp_within_limit( 'mail' . $email, 3, DAY_IN_SECONDS ) ) {
		return true;
	}
	if ( ! updp_within_limit( 'site', $site_limit, HOUR_IN_SECONDS ) ) {
		updp_note_limit( $site_limit );
		return $site_busy;
	}

	// IGNORE: the same address may be signing up in another request at this moment.
	$now = current_time( 'mysql', true );
	// phpcs:disable WordPress.DB.PreparedSQL
	$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . updp_table() . " (email, status, requested_at) VALUES (%s, 'pending', %s)", $email, $now ) );
	// Two open requests with different names: one of them may be a stranger's, so keep neither.
	// One statement, so requests at the same moment cannot miss each other. HEX compares exactly.
	// pending_at comes last, because MySQL uses the new value of a column in the parts after it.
	$saved = $wpdb->query( $wpdb->prepare(
		'UPDATE ' . updp_table() . " SET pending_name = CASE WHEN pending_at IS NULL THEN %s WHEN HEX(pending_name) = %s THEN pending_name ELSE '' END, pending_source = %s, pending_at = %s WHERE email = %s",
		$first_name,
		strtoupper( bin2hex( $first_name ) ),
		updp_clean_source( $source ),
		$now,
		$email
	) );
	$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . updp_table() . ' WHERE email = %s', $email ) );
	// phpcs:enable
	if ( false === $saved || ! $row ) {
		updp_note_problem( __( 'A signup could not be saved in the database', 'uptouch-dispatch' ) );
		return new WP_Error( 'updp_db', __( 'Something went wrong. Please try again.', 'uptouch-dispatch' ) );
	}

	$sent = updp_confirm_by_email( $row );
	if ( is_wp_error( $sent ) && ! updp_is_temporary( $sent ) ) {
		return new WP_Error( 'updp_mail', __( 'We could not send a confirmation email to that address. Please check it and try again.', 'uptouch-dispatch' ) );
	}
	return true;
}

/**
 * Email the confirmation link, and record the outcome.
 *
 * The token stays the same until it is used, so when someone signs up twice, the link in either
 * email works. A row with both a token and an error is one the hourly job tries again.
 */
function updp_confirm_by_email( $row ) {
	global $wpdb;
	$token = hash_hmac( 'sha256', $row->id . '|' . $row->email . '|' . $row->confirmed_at, wp_salt( 'auth' ) );
	$wpdb->update( updp_table(), array( 'token_hash' => hash( 'sha256', $token ), 'sync_error' => '' ), array( 'id' => $row->id ) );
	$sent = updp_send_confirmation( $row->email, $token );
	if ( ! is_wp_error( $sent ) ) {
		updp_clear_problem();
		return true;
	}
	$change = array( 'sync_error' => mb_substr( $sent->get_error_message(), 0, 250 ) );
	if ( updp_is_temporary( $sent ) ) {
		updp_note_problem( $sent->get_error_message() );
	} else {
		$change['token_hash'] = '';
	}
	$wpdb->update( updp_table(), $change, array( 'id' => $row->id ) );
	return $sent;
}

function updp_send_confirmation( $email, $token ) {
	$s    = updp_settings();
	$url  = add_query_arg( 'updp_confirm', $token, home_url( '/' ) );
	/* translators: %s: brand name */
	$ask  = sprintf( __( 'Confirm your subscription to %s', 'uptouch-dispatch' ), $s['brand'] );
	$body = '<p style="margin:0 0 18px;">' . esc_html( $ask ) . '.</p><p style="margin:0 0 18px;">' . updp_button( $url, __( 'Confirm subscription', 'uptouch-dispatch' ) ) . '</p>';
	$foot = esc_html__( 'If you did not ask for this, ignore this email and you will not be added.', 'uptouch-dispatch' );
	$mail = array(
		'from'    => updp_from(),
		'to'      => array( $email ),
		'subject' => $ask,
		'html'    => updp_layout( $ask, $body, $foot ),
		'text'    => $ask . ":\n" . $url . "\n\n" . wp_strip_all_tags( $foot ),
	);
	if ( $s['reply_to'] ) {
		$mail['reply_to'] = $s['reply_to'];
	}
	return updp_api( 'POST', '/emails', $mail );
}

/**
 * The confirmation page. Opening the link only shows a button; the POST confirms. Mail security
 * scanners open links by themselves, and that must not count as consent.
 */
add_action( 'template_redirect', function () {
	if ( ! isset( $_GET['updp_confirm'] ) || ! is_string( $_GET['updp_confirm'] ) ) {
		return;
	}
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true ); // Understood by the common page cache plugins.
	}
	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	updp_upgrade();
	global $wpdb;
	$token = sanitize_text_field( wp_unslash( $_GET['updp_confirm'] ) );
	$since = gmdate( 'Y-m-d H:i:s', time() - UPDP_TOKEN_DAYS * DAY_IN_SECONDS );
	// phpcs:ignore WordPress.DB.PreparedSQL
	$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . updp_table() . ' WHERE token_hash = %s AND pending_at > %s', hash( 'sha256', $token ), $since ) );
	$brand = updp_settings()['brand'];

	if ( ! $row ) {
		updp_message_page( __( 'This link has expired or was already used', 'uptouch-dispatch' ), __( 'If you already confirmed, you are all set. Otherwise, please sign up again.', 'uptouch-dispatch' ), '', 410 );
	}
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		/* translators: 1: email address, 2: first name */
		$who = '' !== $row->pending_name ? sprintf( __( '%1$s, first name: %2$s', 'uptouch-dispatch' ), $row->email, $row->pending_name ) : $row->email;
		/* translators: %s: brand name */
		updp_message_page( sprintf( __( 'Join the %s newsletter?', 'uptouch-dispatch' ), $brand ), $who, '<form method="post"><button type="submit">' . esc_html__( 'Yes, subscribe me', 'uptouch-dispatch' ) . '</button></form>' );
	}
	updp_accept_request( $row );
	/* translators: %s: brand name */
	updp_message_page( __( 'You are subscribed', 'uptouch-dispatch' ), sprintf( __( 'Thank you. The next %s newsletter will come to your inbox.', 'uptouch-dispatch' ), $brand ) );
}, 0 );

/** The owner of the address confirmed: the waiting request becomes the record. */
function updp_accept_request( $row ) {
	global $wpdb;
	// phpcs:disable WordPress.DB.PreparedSQL
	// The order matters: MySQL uses the new value of a column in the parts after it. A confirmed
	// or imported person who signs up again without a name keeps the one they had.
	$wpdb->query( $wpdb->prepare(
		'UPDATE ' . updp_table() . " SET first_name = CASE WHEN status <> 'pending' AND pending_name = '' THEN first_name ELSE pending_name END,
		source = pending_source, requested_at = pending_at, status = 'confirmed', confirmed_at = %s, token_hash = '', synced = 0, sync_error = '',
		pending_name = '', pending_source = '', pending_at = NULL WHERE id = %d AND token_hash = %s AND pending_at IS NOT NULL",
		current_time( 'mysql', true ),
		$row->id,
		$row->token_hash
	) );
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . updp_table() . ' WHERE id = %d', $row->id ) );
	// phpcs:enable
	if ( $row && 'confirmed' === $row->status ) {
		updp_sync_row( $row ); // On failure the hourly job tries again.
	}
}

/** A small standalone page, so it looks right under any theme. $action is trusted HTML. */
function updp_message_page( $title, $text, $action = '', $status = 200 ) {
	$accent = updp_settings()['accent'];
	status_header( $status );
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title><style>'
		. 'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f4f4f4;color:#222;font:17px/1.6 system-ui,sans-serif}main{background:#fff;border-radius:10px;padding:40px;margin:20px;max-width:440px;text-align:center}h1{font-size:25px;line-height:1.3;margin:0 0 12px}p{margin:0 0 24px;overflow-wrap:anywhere}'
		. 'button{font:inherit;font-weight:600;border:0;border-radius:6px;padding:13px 26px;cursor:pointer;background:' . esc_attr( $accent ) . ';color:' . esc_attr( updp_contrast( $accent ) ) . '}a{color:#444}</style></head><body><main><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $text ) . '</p>'
		. $action // phpcs:ignore WordPress.Security.EscapeOutput
		. ( $action ? '' : '<a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Back to the site', 'uptouch-dispatch' ) . '</a>' ) . '</main></body></html>';
	exit;
}

function updp_sync_row( $row ) {
	global $wpdb;
	$res = updp_sync_contact( $row->email, $row->first_name );
	$change = array( 'synced' => is_wp_error( $res ) ? 0 : 1 );
	if ( '' === $row->token_hash ) {
		// Otherwise sync_error belongs to a newer request: with a token, it means "email it again".
		$change['sync_error'] = is_wp_error( $res ) ? mb_substr( $res->get_error_message(), 0, 250 ) : '';
	}
	$wpdb->update( updp_table(), $change, array( 'id' => $row->id ) );
	if ( is_wp_error( $res ) ) {
		updp_note_problem( $res->get_error_message() );
	} else {
		updp_clear_problem();
	}
	return $res;
}

/** The hourly job. One run at a time, and none on a copy of the site. */
function updp_run_hourly() {
	if ( updp_is_copy() || ! updp_lock( 0 ) ) {
		return;
	}
	updp_upgrade();
	updp_retry_signups();
	updp_refresh_unfinished();
	updp_import_hourly();
	updp_unlock( 0 );
}

/** Finish what failed earlier, and forget people who never confirmed. */
function updp_retry_signups() {
	global $wpdb;
	$ago = function ( $days ) {
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	};
	// phpcs:disable WordPress.DB.PreparedSQL
	// Random order, so a few addresses that always fail cannot hold up the rest.
	$jobs = array(
		'updp_sync_row'         => $wpdb->get_results( 'SELECT * FROM ' . updp_table() . " WHERE status = 'confirmed' AND synced = 0 ORDER BY RAND() LIMIT 25" ),
		'updp_confirm_by_email' => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . updp_table() . " WHERE token_hash <> '' AND sync_error <> '' AND pending_at > %s ORDER BY RAND() LIMIT 25", $ago( 3 ) ) ),
	);
	foreach ( $jobs as $job => $rows ) {
		foreach ( $rows as $row ) {
			$res = $job( $row );
			if ( is_wp_error( $res ) && updp_is_temporary( $res ) ) {
				break; // Resend is unreachable or refusing us, so the rest would fail too.
			}
		}
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . updp_table() . " WHERE status = 'pending' AND COALESCE(pending_at, requested_at) < %s", $ago( 30 ) ) );
	// A confirmed or imported subscriber stays. Only the newer request that nobody confirmed is dropped.
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . updp_table() . " SET token_hash = '', pending_name = '', pending_source = '', pending_at = NULL WHERE status <> 'pending' AND pending_at < %s", $ago( 30 ) ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS SIGNED) < %d", $wpdb->esc_like( 'updp_rl_' ) . '%', time() * 1000000 ) );
	// phpcs:enable
}
add_action( 'updp_hourly', 'updp_run_hourly' );

add_action( 'admin_post_updp_retry_sync', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'uptouch-dispatch' ), 403 );
	}
	check_admin_referer( 'updp_retry_sync' );
	updp_run_hourly();
	wp_safe_redirect( admin_url( 'edit.php?post_type=updp_newsletter&page=updp-subscribers' ) );
	exit;
} );

function updp_subscribers_page() {
	global $wpdb;
	$per  = 50;
	$page = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
	// phpcs:disable WordPress.DB.PreparedSQL
	$total     = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . updp_table() );
	$confirmed = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . updp_table() . " WHERE status = 'confirmed'" );
	$imported  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . updp_table() . " WHERE status = 'imported'" );
	$unsynced  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . updp_table() . " WHERE status = 'confirmed' AND synced = 0" );
	$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . updp_table() . " ORDER BY CASE WHEN status = 'pending' THEN COALESCE(pending_at, requested_at) ELSE requested_at END DESC, id DESC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ) );
	// phpcs:enable
	?>
	<div class="wrap">
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Subscribers', 'uptouch-dispatch' ); ?></h1>
		<a class="page-title-action" href="<?php echo esc_url( updp_import_url() ); ?>"><?php esc_html_e( 'Add subscribers', 'uptouch-dispatch' ); ?></a>
		<p>
			<?php
			/* translators: 1: confirmed signups, 2: imported people, 3: waiting signups */
			printf( esc_html__( '%1$d confirmed, %2$d imported, %3$d waiting to confirm.', 'uptouch-dispatch' ), (int) $confirmed, (int) $imported, (int) ( $total - $confirmed - $imported ) );
			echo ' ' . esc_html__( 'This is the signup record for this site. Unsubscribes are kept in Resend and are respected on every send.', 'uptouch-dispatch' );
			?>
		</p>
		<?php if ( $unsynced ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php
				/* translators: %d: number of people */
				printf( esc_html__( '%d confirmed people are not in Resend yet. The plugin retries every hour.', 'uptouch-dispatch' ), (int) $unsynced );
				?>
				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=updp_retry_sync' ), 'updp_retry_sync' ) ); ?>"><?php esc_html_e( 'Retry now', 'uptouch-dispatch' ); ?></a>
			</p></div>
		<?php endif; ?>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Email', 'uptouch-dispatch' ); ?></th><th><?php esc_html_e( 'First name', 'uptouch-dispatch' ); ?></th><th><?php esc_html_e( 'Status', 'uptouch-dispatch' ); ?></th><th><?php esc_html_e( 'Signed up', 'uptouch-dispatch' ); ?></th><th><?php esc_html_e( 'From page', 'uptouch-dispatch' ); ?></th></tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'No signups yet. Add the signup form to a page to start.', 'uptouch-dispatch' ); ?></td></tr>
			<?php endif; ?>
			<?php
			foreach ( $rows as $r ) :
				$waiting = 'pending' === $r->status && $r->pending_at;
				$labels  = array( 'confirmed' => __( 'Confirmed', 'uptouch-dispatch' ), 'imported' => __( 'Imported', 'uptouch-dispatch' ) );
				?>
				<tr>
					<td><?php echo esc_html( $r->email ); ?></td>
					<td><?php echo esc_html( $waiting ? $r->pending_name : $r->first_name ); ?></td>
					<td><?php echo esc_html( $labels[ $r->status ] ?? __( 'Waiting to confirm', 'uptouch-dispatch' ) ); ?>
						<?php if ( $r->sync_error ) : ?><br><small><?php echo esc_html( $r->sync_error ); ?></small><?php endif; ?></td>
					<td><?php echo esc_html( get_date_from_gmt( $waiting ? $r->pending_at : $r->requested_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
					<td><?php echo esc_html( $waiting ? $r->pending_source : $r->source ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<div class="tablenav"><div class="tablenav-pages"><?php echo wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => max( 1, (int) ceil( $total / $per ) ) ) ) ); ?></div></div>
	</div>
	<?php
}
