<?php
/** Resend API client. */

defined( 'ABSPATH' ) || exit;

/** The API key: the wp-config.php constant wins over the saved setting. */
function updp_api_key() {
	if ( defined( 'UPDP_RESEND_API_KEY' ) && UPDP_RESEND_API_KEY ) {
		return UPDP_RESEND_API_KEY;
	}
	return (string) get_option( 'updp_api_key', '' );
}

/**
 * Call Resend.
 *
 * @return array|WP_Error Decoded body, or an error whose data holds the HTTP status (0 = no response).
 */
function updp_api( $method, $path, $body = null ) {
	$key = updp_api_key();
	if ( '' === $key ) {
		return new WP_Error( 'updp_no_key', __( 'Add your Resend API key in Newsletters → Settings.', 'uptouch-dispatch' ), array( 'status' => 0 ) );
	}
	$args = array(
		'method'  => $method,
		'timeout' => 15,
		'headers' => array(
			'Authorization' => 'Bearer ' . $key,
			'Content-Type'  => 'application/json',
			'User-Agent'    => 'uptouch-dispatch/' . UPDP_VERSION,
		),
	);
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}

	$base = untrailingslashit( apply_filters( 'updp_api_base', 'https://api.resend.com' ) );
	for ( $try = 0; ; $try++ ) {
		$res = wp_remote_request( $base . $path, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'updp_network', $res->get_error_message(), array( 'status' => 0 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		$json = is_array( $json ) ? $json : array();
		// Rate limited (10 requests a second per team): the request was refused, so a retry is safe.
		// Quota errors are also 429, but waiting does not help those.
		$quota = false !== strpos( (string) ( $json['name'] ?? '' ), 'quota' );
		if ( 429 === $code && ! $quota && $try < 2 ) {
			sleep( min( 3, max( 1, (int) wp_remote_retrieve_header( $res, 'retry-after' ) ) ) );
			continue;
		}
		break;
	}

	if ( $code < 200 || $code >= 300 ) {
		/* translators: %d: HTTP status code */
		$msg = $json['message'] ?? sprintf( __( 'Resend returned HTTP %d.', 'uptouch-dispatch' ), $code );
		return new WP_Error( 'updp_api', $msg, array( 'status' => $code ) );
	}
	return $json;
}

/** Whether the same request could work later: no reply, key or domain trouble, quota, or a fault at Resend. */
function updp_is_temporary( $error ) {
	$status = updp_error_status( $error );
	return in_array( $status, array( 0, 401, 403, 429 ), true ) || $status >= 500;
}

function updp_error_status( $error ) {
	$data = $error->get_error_data();
	return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
}

/**
 * Put a confirmed subscriber on this site's list.
 *
 * Resend holds one contact per address across the whole account, so an address may already
 * exist because of another site.
 *
 * @param array|WP_Error|null $contact What Resend said about this address, if just asked. Null: ask.
 * @return true|WP_Error
 */
function updp_sync_contact( $email, $first_name, $contact = null ) {
	$s = updp_settings();
	if ( ! $s['segment_id'] || ! $s['topic_id'] ) {
		return new WP_Error( 'updp_not_connected', __( 'This site has no Resend segment and topic yet. Use “Create segment and topic” in Settings.', 'uptouch-dispatch' ) );
	}
	$path     = '/contacts/' . rawurlencode( $email );
	$contact  = null === $contact ? updp_api( 'GET', $path ) : $contact;
	$opted_in = array( array( 'id' => $s['topic_id'], 'subscription' => 'opt_in' ) );

	if ( is_wp_error( $contact ) ) {
		if ( 404 !== updp_error_status( $contact ) ) {
			return $contact;
		}
		$body = array(
			'email'        => $email,
			'unsubscribed' => false,
			'segments'     => array( array( 'id' => $s['segment_id'] ) ),
			'topics'       => $opted_in,
		);
		if ( $first_name ) {
			$body['first_name'] = $first_name;
		}
		$created = updp_api( 'POST', '/contacts', $body );
		return is_wp_error( $created ) ? $created : true;
	}

	$topics       = $opted_in;
	$unsubscribed = ! empty( $contact['unsubscribed'] );
	if ( $unsubscribed ) {
		// They once left everything. Lifting that flag must not re-subscribe them to the other
		// sites, so opt them out of every other topic first.
		$after = '';
		do {
			$page = updp_api( 'GET', $path . '/topics?limit=100' . ( $after ? '&after=' . rawurlencode( $after ) : '' ) );
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			$rows  = $page['data'] ?? array();
			$after = '';
			foreach ( $rows as $topic ) {
				if ( $topic['id'] !== $s['topic_id'] ) {
					$topics[] = array( 'id' => $topic['id'], 'subscription' => 'opt_out' );
				}
				$after = $topic['id'];
			}
		} while ( ! empty( $page['has_more'] ) && $after );
	}

	$res = updp_api( 'PATCH', $path . '/topics', $topics );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$res = updp_api( 'POST', $path . '/segments/' . rawurlencode( $s['segment_id'] ) );
	if ( is_wp_error( $res ) && 409 !== updp_error_status( $res ) ) {
		return $res;
	}
	if ( $unsubscribed ) {
		$res = updp_api( 'PATCH', $path, array( 'unsubscribed' => false ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
	}
	return true;
}
