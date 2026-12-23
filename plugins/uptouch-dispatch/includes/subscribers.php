<?php
/**
 * Local signups. This table records who asked, who confirmed and when. Resend holds the live
 * list, including unsubscribes.
 */

defined( 'ABSPATH' ) || exit;

const UPDP_TOKEN_DAYS = 7;

function updp_table() {
	global $wpdb;
	return $wpdb->prefix . 'updp_signups';
}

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
		PRIMARY KEY  (id),
		UNIQUE KEY email (email),
		KEY token_hash (token_hash)
		) " . $wpdb->get_charset_collate() . ';'
	);
}

/** Count an event and say whether it is still within the limit. */
function updp_within_limit( $what, $limit, $seconds ) {
	$key   = 'updp_rl_' . md5( $what );
	$count = (int) get_transient( $key );
	if ( $count >= $limit ) {
		return false;
	}
	set_transient( $key, $count + 1, $seconds );
	return true;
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
	$first_name = mb_substr( trim( str_replace( array( '{', '}' ), '', sanitize_text_field( $first_name ) ) ), 0, 60 );
	if ( ! is_email( $email ) || strlen( $email ) > 191 ) {
		return new WP_Error( 'updp_email', __( 'Please enter a valid email address.', 'uptouch-dispatch' ) );
	}
	if ( updp_missing() ) {
		return new WP_Error( 'updp_setup', __( 'Signups are not open yet. Please try again later.', 'uptouch-dispatch' ) );
	}

	// Behind a proxy such as Cloudflare, use the filter to supply the visitor's real address.
	$ip = apply_filters( 'updp_client_ip', isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
	if ( ! updp_within_limit( 'ip' . $ip, 20, HOUR_IN_SECONDS ) ) {
		return new WP_Error( 'updp_busy', __( 'Too many signups from your connection. Please try again in an hour.', 'uptouch-dispatch' ) );
	}
	// Stops the form being used to flood someone else's inbox.
	if ( ! updp_within_limit( 'mail' . $email, 3, DAY_IN_SECONDS ) ) {
		return true;
	}

	$token = wp_generate_password( 40, false );
	$row   = array(
		'token_hash'   => hash( 'sha256', $token ),
		'source'       => mb_substr( esc_url_raw( $source ), 0, 500 ),
		'requested_at' => current_time( 'mysql', true ),
	);
	if ( $first_name ) {
		$row['first_name'] = $first_name;
	}
	// phpcs:ignore WordPress.DB.PreparedSQL
	$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . updp_table() . ' WHERE email = %s', $email ) );
	$ok = $id
		? $wpdb->update( updp_table(), $row, array( 'id' => $id ) )
		: $wpdb->insert( updp_table(), $row + array( 'email' => $email, 'status' => 'pending' ) );
	if ( false === $ok ) {
		return new WP_Error( 'updp_db', __( 'Something went wrong. Please try again.', 'uptouch-dispatch' ) );
	}

	$sent = updp_send_confirmation( $email, $token );
	if ( is_wp_error( $sent ) ) {
		$wpdb->update( updp_table(), array( 'sync_error' => mb_substr( $sent->get_error_message(), 0, 250 ) ), array( 'email' => $email ) );
		return new WP_Error( 'updp_mail', __( 'We could not send the confirmation email. Please try again later.', 'uptouch-dispatch' ) );
	}
	return true;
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
	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	global $wpdb;
	$token = sanitize_text_field( wp_unslash( $_GET['updp_confirm'] ) );
	$since = gmdate( 'Y-m-d H:i:s', time() - UPDP_TOKEN_DAYS * DAY_IN_SECONDS );
	// phpcs:ignore WordPress.DB.PreparedSQL
	$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . updp_table() . ' WHERE token_hash = %s AND requested_at > %s', hash( 'sha256', $token ), $since ) );
	$brand = updp_settings()['brand'];

	if ( ! $row ) {
		updp_message_page( __( 'This link has expired or was already used', 'uptouch-dispatch' ), __( 'If you already confirmed, you are all set. Otherwise, please sign up again.', 'uptouch-dispatch' ), '', 410 );
	}
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		/* translators: %s: brand name */
		updp_message_page( sprintf( __( 'Join the %s newsletter?', 'uptouch-dispatch' ), $brand ), $row->email, '<form method="post"><button type="submit">' . esc_html__( 'Yes, subscribe me', 'uptouch-dispatch' ) . '</button></form>' );
	}
	$wpdb->update(
		updp_table(),
		array( 'status' => 'confirmed', 'confirmed_at' => current_time( 'mysql', true ), 'token_hash' => '', 'synced' => 0 ),
		array( 'id' => $row->id )
	);
	updp_sync_row( $row ); // On failure the hourly job tries again.
	/* translators: %s: brand name */
	updp_message_page( __( 'You are subscribed', 'uptouch-dispatch' ), sprintf( __( 'Thank you. The next %s newsletter will come to your inbox.', 'uptouch-dispatch' ), $brand ) );
} );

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
	$wpdb->update(
		updp_table(),
		array( 'synced' => is_wp_error( $res ) ? 0 : 1, 'sync_error' => is_wp_error( $res ) ? mb_substr( $res->get_error_message(), 0, 250 ) : '' ),
		array( 'id' => $row->id )
	);
	return $res;
}

/** Retry failed syncs, and forget people who never confirmed. */
function updp_run_hourly() {
	global $wpdb;
	// phpcs:disable WordPress.DB.PreparedSQL
	$rows = $wpdb->get_results( 'SELECT * FROM ' . updp_table() . " WHERE status = 'confirmed' AND synced = 0 ORDER BY id LIMIT 25" );
	foreach ( $rows as $row ) {
		updp_sync_row( $row );
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . updp_table() . " WHERE status = 'pending' AND requested_at < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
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
	$unsynced  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . updp_table() . " WHERE status = 'confirmed' AND synced = 0" );
	$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . updp_table() . ' ORDER BY requested_at DESC, id DESC LIMIT %d OFFSET %d', $per, ( $page - 1 ) * $per ) );
	// phpcs:enable
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Subscribers', 'uptouch-dispatch' ); ?></h1>
		<p>
			<?php
			/* translators: 1: confirmed signups, 2: waiting signups */
			printf( esc_html__( '%1$d confirmed, %2$d waiting to confirm.', 'uptouch-dispatch' ), (int) $confirmed, (int) ( $total - $confirmed ) );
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
			<?php foreach ( $rows as $r ) : ?>
				<tr>
					<td><?php echo esc_html( $r->email ); ?></td>
					<td><?php echo esc_html( $r->first_name ); ?></td>
					<td><?php echo 'confirmed' === $r->status ? esc_html__( 'Confirmed', 'uptouch-dispatch' ) : esc_html__( 'Waiting to confirm', 'uptouch-dispatch' ); ?>
						<?php if ( $r->sync_error ) : ?><br><small><?php echo esc_html( $r->sync_error ); ?></small><?php endif; ?></td>
					<td><?php echo esc_html( get_date_from_gmt( $r->requested_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
					<td><?php echo esc_html( $r->source ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<div class="tablenav"><div class="tablenav-pages"><?php echo wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => max( 1, (int) ceil( $total / $per ) ) ) ) ); ?></div></div>
	</div>
	<?php
}
