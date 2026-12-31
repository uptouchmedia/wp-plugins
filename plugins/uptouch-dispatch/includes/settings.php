<?php
/** Settings screen. */

defined( 'ABSPATH' ) || exit;

function updp_settings() {
	return wp_parse_args(
		(array) get_option( 'updp_settings', array() ),
		array(
			'brand'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'from_email' => '',
			'reply_to'   => '',
			'logo'       => '',
			'accent'     => '#1a1a1a',
			'address'    => '',
			'segment_id' => '',
			'topic_id'   => '',
		)
	);
}

/** "Name <address>", with characters that would break the header removed. */
function updp_from() {
	$s = updp_settings();
	return trim( str_replace( array( '<', '>', '"', ',', "\r", "\n" ), '', $s['brand'] ) ) . ' <' . $s['from_email'] . '>';
}

/** What still has to be filled in before mail can go out. */
function updp_missing( $for_newsletter = false ) {
	$s       = updp_settings();
	$missing = array();
	if ( updp_is_copy() ) {
		$missing[] = __( 'confirmation that this is the live site', 'uptouch-dispatch' );
	}
	if ( ! updp_api_key() ) {
		$missing[] = __( 'Resend API key', 'uptouch-dispatch' );
	}
	if ( ! is_email( $s['from_email'] ) ) {
		$missing[] = __( 'From address', 'uptouch-dispatch' );
	}
	if ( ! $s['segment_id'] || ! $s['topic_id'] ) {
		$missing[] = __( 'segment and topic', 'uptouch-dispatch' );
	}
	if ( $for_newsletter && '' === trim( $s['address'] ) ) {
		$missing[] = __( 'postal address', 'uptouch-dispatch' );
	}
	return $missing;
}

add_action( 'admin_menu', function () {
	$parent = 'edit.php?post_type=updp_newsletter';
	add_submenu_page( $parent, __( 'Subscribers', 'uptouch-dispatch' ), __( 'Subscribers', 'uptouch-dispatch' ), 'manage_options', 'updp-subscribers', 'updp_subscribers_page' );
	add_submenu_page( $parent, __( 'Import subscribers', 'uptouch-dispatch' ), __( 'Import', 'uptouch-dispatch' ), 'manage_options', 'updp-import', 'updp_import_page' );
	add_submenu_page( $parent, __( 'Newsletter settings', 'uptouch-dispatch' ), __( 'Settings', 'uptouch-dispatch' ), 'manage_options', 'updp-settings', 'updp_settings_page' );
} );

function updp_settings_url( $args = array() ) {
	return add_query_arg( $args, admin_url( 'edit.php?post_type=updp_newsletter&page=updp-settings' ) );
}

/** One-off admin notice for the current user, shown after a redirect. */
function updp_flash( $type, $message ) {
	set_transient( 'updp_flash_' . get_current_user_id(), array( $type, $message ), 60 );
}

function updp_show_flash() {
	$flash = get_transient( 'updp_flash_' . get_current_user_id() );
	if ( $flash ) {
		delete_transient( 'updp_flash_' . get_current_user_id() );
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $flash[0] ), esc_html( $flash[1] ) );
	}
}

add_action( 'admin_post_updp_save_settings', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'uptouch-dispatch' ), 403 );
	}
	check_admin_referer( 'updp_settings' );

	$in  = wp_unslash( $_POST );
	$old = updp_settings();
	$new = array(
		'brand'      => sanitize_text_field( $in['brand'] ?? '' ) ?: $old['brand'],
		'from_email' => sanitize_email( $in['from_email'] ?? '' ),
		'reply_to'   => sanitize_email( $in['reply_to'] ?? '' ),
		'logo'       => esc_url_raw( $in['logo'] ?? '', array( 'http', 'https' ) ),
		'accent'     => sanitize_hex_color( $in['accent'] ?? '' ) ?: $old['accent'],
		'address'    => sanitize_textarea_field( $in['address'] ?? '' ),
		'segment_id' => sanitize_text_field( $in['segment_id'] ?? '' ),
		'topic_id'   => sanitize_text_field( $in['topic_id'] ?? '' ),
	);
	// A typing mistake must not silently wipe an address that works.
	$rejected = array();
	foreach ( array( 'from_email' => __( 'From address', 'uptouch-dispatch' ), 'reply_to' => __( 'Reply-to address', 'uptouch-dispatch' ) ) as $field => $label ) {
		$typed = trim( (string) ( $in[ $field ] ?? '' ) );
		if ( '' !== $typed && ( ! is_email( $typed ) || $typed !== $new[ $field ] ) ) {
			$new[ $field ] = $old[ $field ];
			$rejected[]    = $label;
		}
	}
	update_option( 'updp_settings', $new, false );
	if ( ! empty( $in['is_live'] ) || ! get_option( 'updp_live_site' ) ) {
		updp_set_live_site();
	}

	$key = trim( sanitize_text_field( $in['api_key'] ?? '' ) );
	if ( ! empty( $in['remove_key'] ) ) {
		delete_option( 'updp_api_key' );
	} elseif ( '' !== $key ) {
		update_option( 'updp_api_key', $key, false );
	}

	$notice = array( 'success', __( 'Settings saved.', 'uptouch-dispatch' ) );
	if ( isset( $in['connect'] ) ) {
		$result = updp_connect();
		$notice = is_wp_error( $result )
			? array( 'error', $result->get_error_message() )
			: array( 'success', __( 'Settings saved. This site now has its own segment and topic in Resend.', 'uptouch-dispatch' ) );
	}
	if ( 'success' === $notice[0] ) {
		if ( $rejected ) {
			/* translators: %s: field names */
			$notice = array( 'error', sprintf( __( 'Not a valid email address, so the old value was kept: %s. Everything else was saved.', 'uptouch-dispatch' ), implode( ', ', $rejected ) ) );
		} elseif ( ! updp_missing() ) {
			$check = updp_check_connection();
			if ( is_wp_error( $check ) ) {
				$notice = array( 'warning', __( 'Settings saved, but there is a problem.', 'uptouch-dispatch' ) . ' ' . $check->get_error_message() );
			} else {
				updp_clear_problem();
				$notice[1] .= ' ' . __( 'The connection to Resend works.', 'uptouch-dispatch' );
			}
		}
	}
	updp_flash( $notice[0], $notice[1] );
	wp_safe_redirect( updp_settings_url() );
	exit;
} );

/** Create whichever of this site's segment and topic is missing. Each ID is saved at once, so a retry never duplicates. */
function updp_connect() {
	$s = updp_settings();
	if ( ! $s['segment_id'] ) {
		$res = updp_api( 'POST', '/segments', array( 'name' => $s['brand'] ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$s['segment_id'] = $res['id'];
		update_option( 'updp_settings', $s, false );
	}
	if ( ! $s['topic_id'] ) {
		$res = updp_api( 'POST', '/topics', array(
			'name'                 => mb_substr( $s['brand'], 0, 50 ),
			/* translators: %s: brand name */
			'description'          => mb_substr( sprintf( __( 'Newsletter from %s', 'uptouch-dispatch' ), $s['brand'] ), 0, 200 ),
			// Nobody is on a list unless they confirmed for that site, and the preference
			// page only names the sites they joined.
			'default_subscription' => 'opt_out',
			'visibility'           => 'private',
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$s['topic_id'] = $res['id'];
		update_option( 'updp_settings', $s, false );
	}
	return true;
}

function updp_settings_page() {
	$s         = updp_settings();
	$constant  = defined( 'UPDP_RESEND_API_KEY' ) && UPDP_RESEND_API_KEY;
	$saved_key = (bool) get_option( 'updp_api_key' );
	$missing   = updp_missing( true );
	$row       = function ( $name, $label, $help = '', $type = 'text' ) use ( $s ) {
		printf(
			'<tr><th scope="row"><label for="updp-%1$s">%2$s</label></th><td><input class="regular-text" type="%3$s" id="updp-%1$s" name="%1$s" value="%4$s">%5$s</td></tr>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $s[ $name ] ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
	};
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Newsletter settings', 'uptouch-dispatch' ); ?></h1>
		<?php updp_show_flash(); ?>
		<?php if ( $missing ) : ?>
			<div class="notice notice-warning"><p><?php echo esc_html( __( 'Still needed before you can send:', 'uptouch-dispatch' ) . ' ' . implode( ', ', $missing ) . '.' ); ?></p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="updp_save_settings">
			<?php wp_nonce_field( 'updp_settings' ); ?>
			<?php if ( updp_is_copy() ) : ?>
				<p><label><input type="checkbox" name="is_live" value="1">
					<?php
					/* translators: %s: site address */
					echo esc_html( sprintf( __( 'This is now the live site. It replaces %s and may email its subscribers.', 'uptouch-dispatch' ), get_option( 'updp_live_site' ) ) );
					?>
				</label></p>
			<?php endif; ?>
			<h2><?php esc_html_e( 'Resend connection', 'uptouch-dispatch' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="updp-key"><?php esc_html_e( 'API key', 'uptouch-dispatch' ); ?></label></th>
					<td>
						<?php if ( $constant ) : ?>
							<p><?php esc_html_e( 'Set in wp-config.php.', 'uptouch-dispatch' ); ?></p>
						<?php else : ?>
							<input class="regular-text" type="password" id="updp-key" name="api_key" autocomplete="new-password" placeholder="<?php echo $saved_key ? esc_attr__( 'Saved. Type a new key to replace it', 'uptouch-dispatch' ) : 're_…'; ?>">
							<p class="description"><?php esc_html_e( 'Needs Full access, because the plugin manages contacts. Create a separate key for each site so you can revoke one without touching the others. Safer still, set UPDP_RESEND_API_KEY in wp-config.php.', 'uptouch-dispatch' ); ?></p>
							<?php if ( $saved_key ) : ?>
								<label><input type="checkbox" name="remove_key" value="1"> <?php esc_html_e( 'Remove the saved key', 'uptouch-dispatch' ); ?></label>
							<?php endif; ?>
						<?php endif; ?>
					</td>
				</tr>
				<?php
				$row( 'segment_id', __( 'Segment ID', 'uptouch-dispatch' ), __( 'This site’s list. Leave empty and use the button below to create it.', 'uptouch-dispatch' ) );
				$row( 'topic_id', __( 'Topic ID', 'uptouch-dispatch' ), __( 'What people unsubscribe from. Every site needs its own.', 'uptouch-dispatch' ) );
				?>
			</table>
			<h2><?php esc_html_e( 'Sender and branding', 'uptouch-dispatch' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				$row( 'brand', __( 'Brand name', 'uptouch-dispatch' ), __( 'Shown as the sender, and in the footer.', 'uptouch-dispatch' ) );
				$row( 'from_email', __( 'From address', 'uptouch-dispatch' ), __( 'Must be on a domain you have verified in Resend.', 'uptouch-dispatch' ), 'email' );
				$row( 'reply_to', __( 'Reply-to address', 'uptouch-dispatch' ), __( 'Optional.', 'uptouch-dispatch' ), 'email' );
				$row( 'logo', __( 'Logo URL', 'uptouch-dispatch' ), __( 'Optional, shown at the top of every email. PNG or JPG; many mail apps do not show SVG.', 'uptouch-dispatch' ), 'url' );
				$row( 'accent', __( 'Accent colour', 'uptouch-dispatch' ), __( 'Links and buttons.', 'uptouch-dispatch' ), 'color' );
				?>
				<tr>
					<th scope="row"><label for="updp-address"><?php esc_html_e( 'Postal address', 'uptouch-dispatch' ); ?></label></th>
					<td><textarea class="regular-text" rows="3" id="updp-address" name="address"><?php echo esc_textarea( $s['address'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Printed in the footer. Many countries’ email laws require it.', 'uptouch-dispatch' ); ?></p></td>
				</tr>
			</table>
			<p class="submit">
				<button class="button button-primary" name="save" value="1"><?php esc_html_e( 'Save and check connection', 'uptouch-dispatch' ); ?></button>
				<?php if ( ! $s['segment_id'] || ! $s['topic_id'] ) : ?>
					<button class="button" name="connect" value="1"><?php esc_html_e( 'Save and create segment and topic', 'uptouch-dispatch' ); ?></button>
				<?php endif; ?>
			</p>
		</form>
		<h2><?php esc_html_e( 'Signup form', 'uptouch-dispatch' ); ?></h2>
		<p><?php echo wp_kses( __( 'Add the “Newsletter signup” block, or use <code>[newsletter_form]</code>. Optional: <code>[newsletter_form heading="Stay in the loop" text="One email a week." button="Join" name="no"]</code>', 'uptouch-dispatch' ), array( 'code' => array() ) ); ?></p>
	</div>
	<?php
}
