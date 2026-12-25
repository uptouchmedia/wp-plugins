<?php
/**
 * Review and send.
 *
 * Sending twice is the mistake that cannot be undone, so: a database lock admits one request at a
 * time, the Resend draft ID is saved before anything goes out, and after an unclear failure the
 * plugin asks Resend what happened before it will try again.
 *
 * Post meta: _updp_broadcast (Resend ID), _updp_state (sending|scheduled|sent), _updp_when (UTC timestamp).
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_menu', function () {
	add_submenu_page( '', __( 'Review and send', 'uptouch-dispatch' ), '', 'edit_others_posts', 'updp-review', 'updp_review_page' );
} );

// WordPress finds no title for a screen that is not in the menu.
add_action( 'load-admin_page_updp-review', function () {
	$GLOBALS['title'] = __( 'Review and send', 'uptouch-dispatch' );
} );

function updp_state_label( $id ) {
	$when = (int) get_post_meta( $id, '_updp_when', true );
	$date = $when ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $when ) : '';
	switch ( get_post_meta( $id, '_updp_state', true ) ) {
		case 'sent':
			/* translators: %s: date and time */
			return sprintf( __( 'Sent %s', 'uptouch-dispatch' ), $date );
		case 'scheduled':
			/* translators: %s: date and time */
			return $when > time() ? sprintf( __( 'Scheduled for %s', 'uptouch-dispatch' ), $date ) : sprintf( __( 'Was due %s', 'uptouch-dispatch' ), $date );
		case 'sending':
			return __( 'Not finished. Open Review and send to check', 'uptouch-dispatch' );
	}
	return __( 'Draft', 'uptouch-dispatch' );
}

/** Take the lock for one newsletter. INSERT IGNORE on the unique option name is atomic. */
function updp_lock( $id ) {
	global $wpdb;
	$name = 'updp_lock_' . (int) $id;
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS SIGNED) < %d", $name, time() - 5 * MINUTE_IN_SECONDS ) );
	return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, (string) time() ) );
}

function updp_unlock( $id ) {
	global $wpdb;
	$wpdb->delete( $wpdb->options, array( 'option_name' => 'updp_lock_' . (int) $id ) );
}

function updp_clear_state( $id ) {
	foreach ( array( '_updp_broadcast', '_updp_state', '_updp_when' ) as $key ) {
		delete_post_meta( $id, $key );
	}
}

/** Refresh for the review screen. Leaves an unfinished send alone while another request holds the lock. */
function updp_refresh_state_for_view( $id ) {
	if ( updp_is_copy() ) {
		return true;
	}
	if ( 'sending' !== get_post_meta( $id, '_updp_state', true ) ) {
		return updp_refresh_state( $id );
	}
	if ( ! updp_lock( $id ) ) {
		return true;
	}
	wp_cache_delete( $id, 'post_meta' );
	$result = updp_refresh_state( $id );
	updp_unlock( $id );
	return $result;
}

/** Settle newsletters whose scheduled time has passed, and sends that were cut short. */
function updp_refresh_unfinished() {
	$ids = get_posts( array(
		'post_type'   => 'updp_newsletter',
		'post_status' => 'any',
		'numberposts' => 10,
		'fields'      => 'ids',
		'orderby'     => 'rand',
		'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery
			'relation' => 'OR',
			array( 'key' => '_updp_state', 'value' => 'sending' ),
			array(
				array( 'key' => '_updp_state', 'value' => 'scheduled' ),
				array( 'key' => '_updp_when', 'value' => time(), 'compare' => '<', 'type' => 'NUMERIC' ),
			),
		),
	) );
	foreach ( $ids as $id ) {
		updp_refresh_state_for_view( $id );
	}
}

/** Bring the saved state in line with Resend. The caller holds the lock if the state is "sending". Returns an error only when Resend cannot say. */
function updp_refresh_state( $id ) {
	$state = get_post_meta( $id, '_updp_state', true );
	if ( ! in_array( $state, array( 'sending', 'scheduled' ), true ) ) {
		return true;
	}
	$b = updp_api( 'GET', '/broadcasts/' . rawurlencode( get_post_meta( $id, '_updp_broadcast', true ) ) );
	if ( is_wp_error( $b ) ) {
		if ( 404 === updp_error_status( $b ) ) {
			if ( (int) get_post_meta( $id, '_updp_when', true ) < time() - HOUR_IN_SECONDS ) {
				// Its time has passed. It may have gone out from another Resend account, so do not offer it again.
				return new WP_Error( 'updp_unknown', __( 'Resend does not know this newsletter, so it may have gone out from another Resend account. To send it anyway, copy it into a new newsletter.', 'uptouch-dispatch' ) );
			}
			updp_clear_state( $id ); // Deleted in Resend before it went out: only unsent ones can be deleted.
			return true;
		}
		return $b;
	}
	$status = $b['status'] ?? '';
	if ( 'draft' === $status ) {
		// Not sent. Delete the leftover so it can never go out next to a second attempt.
		$gone = updp_api( 'DELETE', '/broadcasts/' . rawurlencode( $b['id'] ) );
		if ( is_wp_error( $gone ) && 404 !== updp_error_status( $gone ) ) {
			return $gone;
		}
		updp_clear_state( $id );
	} elseif ( 'scheduled' === $status ) {
		update_post_meta( $id, '_updp_state', 'scheduled' );
		if ( ! empty( $b['scheduled_at'] ) && strtotime( $b['scheduled_at'] ) ) {
			update_post_meta( $id, '_updp_when', strtotime( $b['scheduled_at'] ) );
		}
	} elseif ( $status ) {
		update_post_meta( $id, '_updp_state', 'sent' );
		$sent = ! empty( $b['sent_at'] ) ? strtotime( $b['sent_at'] ) : 0;
		if ( $sent || ! get_post_meta( $id, '_updp_when', true ) ) {
			update_post_meta( $id, '_updp_when', $sent ? $sent : time() );
		}
	} else {
		return new WP_Error( 'updp_status', __( 'Resend did not report a status for this newsletter.', 'uptouch-dispatch' ) );
	}
	return true;
}

/**
 * Send now, or at a UTC timestamp.
 *
 * @return true|WP_Error
 */
function updp_send_newsletter( $post, $when = 0 ) {
	$missing = updp_missing( true );
	if ( $missing ) {
		return new WP_Error( 'updp_setup', __( 'Finish the settings first:', 'uptouch-dispatch' ) . ' ' . implode( ', ', $missing ) . '.' );
	}
	if ( '' === updp_newsletter_subject( $post ) || '' === trim( wp_strip_all_tags( $post->post_content, true ) . ( strpos( $post->post_content, '<img' ) !== false ? 'x' : '' ) ) ) {
		return new WP_Error( 'updp_empty', __( 'Add a subject and some content first.', 'uptouch-dispatch' ) );
	}
	if ( ! updp_lock( $post->ID ) ) {
		return new WP_Error( 'updp_locked', __( 'This newsletter is already being sent.', 'uptouch-dispatch' ) );
	}
	wp_cache_delete( $post->ID, 'post_meta' );
	$result = updp_send_locked( $post, $when );
	updp_unlock( $post->ID );
	return $result;
}

function updp_send_locked( $post, $when ) {
	$checked = updp_refresh_state( $post->ID );
	if ( is_wp_error( $checked ) ) {
		/* translators: %s: error message */
		return new WP_Error( 'updp_unclear', sprintf( __( 'An earlier attempt did not finish, and Resend cannot confirm whether it went out (%s). Nothing was sent now. Try again shortly.', 'uptouch-dispatch' ), $checked->get_error_message() ) );
	}
	if ( get_post_meta( $post->ID, '_updp_state', true ) ) {
		return new WP_Error( 'updp_done', __( 'This newsletter was already sent or scheduled.', 'uptouch-dispatch' ) );
	}

	$s    = updp_settings();
	$body = array(
		'segment_id' => $s['segment_id'],
		'topic_id'   => $s['topic_id'],
		'from'       => updp_from(),
		'subject'    => updp_newsletter_subject( $post ),
		'name'       => updp_newsletter_subject( $post ),
		'html'       => updp_newsletter_html( $post ),
	);
	if ( $s['reply_to'] ) {
		$body['reply_to'] = $s['reply_to'];
	}
	// This only makes a draft in Resend. If it fails, nothing has gone out.
	$draft = updp_api( 'POST', '/broadcasts', $body );
	if ( is_wp_error( $draft ) ) {
		return $draft;
	}
	if ( empty( $draft['id'] ) ) {
		return new WP_Error( 'updp_api', __( 'Resend sent an unexpected reply. Nothing was sent.', 'uptouch-dispatch' ) );
	}
	update_post_meta( $post->ID, '_updp_broadcast', $draft['id'] );
	update_post_meta( $post->ID, '_updp_when', $when ? $when : time() );
	update_post_meta( $post->ID, '_updp_state', 'sending' );

	$sent = updp_api( 'POST', '/broadcasts/' . rawurlencode( $draft['id'] ) . '/send', $when ? array( 'scheduled_at' => gmdate( 'Y-m-d\TH:i:s.000\Z', $when ) ) : new stdClass() );
	if ( is_wp_error( $sent ) ) {
		$status = updp_error_status( $sent );
		if ( $status >= 400 && $status < 500 ) {
			updp_clear_state( $post->ID ); // Refused outright, so it did not go out.
			updp_api( 'DELETE', '/broadcasts/' . rawurlencode( $draft['id'] ) ); // Tidy up; nothing depends on it.
			return $sent;
		}
		// Timeout or server error: it may have gone out. Leave the state for the next check.
		/* translators: %s: error message */
		return new WP_Error( 'updp_unclear', sprintf( __( 'Resend did not confirm the send (%s). It may have gone out. Reload this page to check before you try again.', 'uptouch-dispatch' ), $sent->get_error_message() ) );
	}
	update_post_meta( $post->ID, '_updp_state', $when ? 'scheduled' : 'sent' );
	return true;
}

function updp_cancel_newsletter( $id ) {
	if ( updp_is_copy() ) {
		return new WP_Error( 'updp_copy', __( 'This looks like a copy of the live site. Cancel the schedule there.', 'uptouch-dispatch' ) );
	}
	$b = get_post_meta( $id, '_updp_broadcast', true );
	if ( 'scheduled' !== get_post_meta( $id, '_updp_state', true ) || ! $b ) {
		return new WP_Error( 'updp_state', __( 'This newsletter is not scheduled.', 'uptouch-dispatch' ) );
	}
	$res = updp_api( 'DELETE', '/broadcasts/' . rawurlencode( $b ) );
	if ( is_wp_error( $res ) ) {
		updp_refresh_state( $id );
		return $res;
	}
	updp_clear_state( $id );
	return true;
}

/** Trashing or deleting a scheduled newsletter would leave it scheduled in Resend, so make them cancel first. */
function updp_keep_scheduled( $trash, $post ) {
	if ( ! updp_is_copy() && 'updp_newsletter' === $post->post_type && 'scheduled' === get_post_meta( $post->ID, '_updp_state', true ) && (int) get_post_meta( $post->ID, '_updp_when', true ) > time() ) {
		wp_die( esc_html__( 'This newsletter is scheduled. Cancel the schedule on its Review and send screen first.', 'uptouch-dispatch' ), '', array( 'back_link' => true, 'response' => 409 ) );
	}
	return $trash;
}
add_filter( 'pre_trash_post', 'updp_keep_scheduled', 10, 2 );
add_filter( 'pre_delete_post', 'updp_keep_scheduled', 10, 2 );

add_action( 'admin_post_updp_send', function () {
	$id = (int) ( $_POST['post'] ?? 0 );
	check_admin_referer( 'updp_send_' . $id );
	$post = get_post( $id );
	if ( ! $post || 'updp_newsletter' !== $post->post_type || 'trash' === $post->post_status || ! current_user_can( 'edit_others_posts' ) || ! current_user_can( 'edit_post', $id ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'uptouch-dispatch' ), 403 );
	}

	$do = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
	$ok = '';
	if ( 'test' === $do ) {
		$to  = sanitize_email( wp_unslash( $_POST['test_to'] ?? '' ) );
		$res = is_email( $to ) ? updp_api( 'POST', '/emails', array(
			'from'    => updp_from(),
			'to'      => array( $to ),
			'subject' => '[Test] ' . updp_newsletter_subject( $post ),
			'html'    => updp_newsletter_html( $post, true ),
		) ) : new WP_Error( 'updp_email', __( 'Enter a valid test address.', 'uptouch-dispatch' ) );
		/* translators: %s: email address */
		$ok = sprintf( __( 'Test sent to %s.', 'uptouch-dispatch' ), $to );
	} elseif ( 'cancel' === $do ) {
		$res = updp_cancel_newsletter( $id );
		$ok  = __( 'Schedule cancelled. Nothing will go out.', 'uptouch-dispatch' );
	} elseif ( in_array( $do, array( 'send', 'schedule' ), true ) && ( $_POST['version'] ?? '' ) !== updp_content_version( $post ) ) {
		$res = new WP_Error( 'updp_changed', __( 'The newsletter changed since you opened this screen. Check the preview below, then send.', 'uptouch-dispatch' ) );
	} elseif ( 'send' === $do ) {
		$res = empty( $_POST['confirm'] ) ? new WP_Error( 'updp_confirm', __( 'Tick the box to confirm before sending.', 'uptouch-dispatch' ) ) : updp_send_newsletter( $post );
		$ok  = __( 'Your newsletter is on its way.', 'uptouch-dispatch' );
	} elseif ( 'schedule' === $do ) {
		$date = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', sanitize_text_field( wp_unslash( $_POST['when'] ?? '' ) ), wp_timezone() );
		if ( ! $date || $date->getTimestamp() < time() + 60 ) {
			$res = new WP_Error( 'updp_when', __( 'Pick a time in the future.', 'uptouch-dispatch' ) );
		} else {
			$res = updp_send_newsletter( $post, $date->getTimestamp() );
		}
		$ok = __( 'Newsletter scheduled.', 'uptouch-dispatch' );
	} else {
		$res = new WP_Error( 'updp_do', __( 'Unknown action.', 'uptouch-dispatch' ) );
	}

	if ( is_wp_error( $res ) ) {
		updp_flash( 'error', $res->get_error_message() );
	} else {
		updp_flash( 'success', $ok );
	}
	wp_safe_redirect( updp_review_url( $id ) );
	exit;
} );

/** Changes whenever the email would, so what goes out is what was previewed. */
function updp_content_version( $post ) {
	return md5( updp_from() . updp_newsletter_html( $post ) );
}

function updp_review_page() {
	$post = get_post( (int) ( $_GET['post'] ?? 0 ) );
	if ( ! $post || 'updp_newsletter' !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
		wp_die( esc_html__( 'Newsletter not found.', 'uptouch-dispatch' ) );
	}
	$checked = updp_refresh_state_for_view( $post->ID );
	$state   = get_post_meta( $post->ID, '_updp_state', true );
	$missing = updp_missing( true );
	$s       = updp_settings();
	$subject = updp_newsletter_subject( $post );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Review and send', 'uptouch-dispatch' ); ?></h1>
		<?php updp_show_flash(); ?>
		<?php if ( is_wp_error( $checked ) ) : ?>
			<div class="notice notice-warning"><p><?php echo esc_html( __( 'Could not check this newsletter’s status in Resend:', 'uptouch-dispatch' ) . ' ' . $checked->get_error_message() ); ?></p></div>
		<?php endif; ?>
		<?php if ( $missing ) : ?>
			<div class="notice notice-warning"><p><?php echo esc_html( __( 'Still needed before you can send:', 'uptouch-dispatch' ) . ' ' . implode( ', ', $missing ) . '.' ); ?> <a href="<?php echo esc_url( updp_settings_url() ); ?>"><?php esc_html_e( 'Open settings', 'uptouch-dispatch' ); ?></a></p></div>
		<?php endif; ?>
		<?php foreach ( $state ? array() : updp_content_warnings( $post ) as $warning ) : ?>
			<div class="notice notice-warning"><p><?php echo esc_html( $warning ); ?></p></div>
		<?php endforeach; ?>
		<style>.updp-review{display:flex;flex-wrap:wrap;gap:24px;align-items:flex-start;margin-top:16px}.updp-review iframe{flex:1 1 480px;min-width:0;height:75vh;border:1px solid #c3c4c7;background:#fff}.updp-review form{flex:0 1 320px;background:#fff;border:1px solid #c3c4c7;padding:4px 20px 20px}.updp-review input[type=email],.updp-review input[type=datetime-local]{width:100%;margin:4px 0 8px}</style>
		<p><strong><?php esc_html_e( 'Subject:', 'uptouch-dispatch' ); ?></strong> <?php echo esc_html( $subject ? $subject : __( '(none)', 'uptouch-dispatch' ) ); ?><br>
		<strong><?php esc_html_e( 'From:', 'uptouch-dispatch' ); ?></strong> <?php echo esc_html( updp_from() ); ?><br>
		<strong><?php esc_html_e( 'Status:', 'uptouch-dispatch' ); ?></strong> <?php echo esc_html( updp_state_label( $post->ID ) ); ?></p>
		<p><a class="button" href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php esc_html_e( 'Back to editor', 'uptouch-dispatch' ); ?></a>
		<?php if ( $state ) : ?><a class="button" href="https://resend.com/broadcasts" target="_blank" rel="noopener"><?php esc_html_e( 'See results in Resend', 'uptouch-dispatch' ); ?></a><?php endif; ?></p>
		<div class="updp-review">
			<iframe sandbox="" title="<?php esc_attr_e( 'Email preview', 'uptouch-dispatch' ); ?>" srcdoc="<?php echo htmlspecialchars( updp_newsletter_html( $post, true ), ENT_QUOTES, 'UTF-8' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>"></iframe>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="updp_send">
				<input type="hidden" name="post" value="<?php echo (int) $post->ID; ?>">
				<input type="hidden" name="version" value="<?php echo esc_attr( updp_content_version( $post ) ); ?>">
				<?php wp_nonce_field( 'updp_send_' . $post->ID ); ?>
				<h2><?php esc_html_e( 'Send a test', 'uptouch-dispatch' ); ?></h2>
				<label for="updp-test"><?php esc_html_e( 'To', 'uptouch-dispatch' ); ?></label>
				<input type="email" id="updp-test" name="test_to" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>">
				<button class="button" name="do" value="test"><?php esc_html_e( 'Send test', 'uptouch-dispatch' ); ?></button>
				<?php if ( 'scheduled' === $state ) : ?>
					<h2><?php esc_html_e( 'Scheduled', 'uptouch-dispatch' ); ?></h2>
					<p><?php esc_html_e( 'Edits you make now are not included. To change it, cancel, edit, then schedule again.', 'uptouch-dispatch' ); ?></p>
					<button class="button" name="do" value="cancel"><?php esc_html_e( 'Cancel schedule', 'uptouch-dispatch' ); ?></button>
				<?php elseif ( ! $state && ! $missing ) : ?>
					<h2><?php esc_html_e( 'Schedule', 'uptouch-dispatch' ); ?></h2>
					<label for="updp-when">
						<?php
						/* translators: %s: time zone */
						printf( esc_html__( 'Date and time (%s)', 'uptouch-dispatch' ), esc_html( wp_timezone_string() ) );
						?>
					</label>
					<input type="datetime-local" id="updp-when" name="when">
					<button class="button" name="do" value="schedule"><?php esc_html_e( 'Schedule', 'uptouch-dispatch' ); ?></button>
					<h2><?php esc_html_e( 'Send now', 'uptouch-dispatch' ); ?></h2>
					<p><label><input type="checkbox" name="confirm" value="1">
						<?php
						/* translators: %s: brand name */
						printf( esc_html__( 'Send to everyone subscribed to %s. This cannot be undone.', 'uptouch-dispatch' ), esc_html( $s['brand'] ) );
						?>
					</label></p>
					<button class="button button-primary" name="do" value="send"><?php esc_html_e( 'Send newsletter', 'uptouch-dispatch' ); ?></button>
				<?php endif; ?>
			</form>
		</div>
	</div>
	<?php
}
