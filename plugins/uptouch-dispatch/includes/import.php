<?php
/**
 * Import existing subscribers from a CSV file, or from addresses pasted into a box.
 *
 * The file is read once and not kept. The addresses wait in their own table until each is added
 * to Resend, one by one: that is slower than Resend's own import, but it shows what happened to
 * each person and never signs someone up again who left.
 *
 * Option updp_import: state (''|ready|running|paused|done), file, counts, error, strikes (failed
 * runs in a row), refused (people in a row), by, agreed_at, finished_at.
 */

defined( 'ABSPATH' ) || exit;

const UPDP_IMPORT_MAX_ROWS  = 50000;
const UPDP_IMPORT_MAX_BYTES = 10485760;
const UPDP_IMPORT_LOCK      = -2;

function updp_import_table() {
	global $wpdb;
	return $wpdb->prefix . 'updp_import';
}

function updp_install_import_table() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta(
		'CREATE TABLE ' . updp_import_table() . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		email varchar(191) NOT NULL,
		first_name varchar(100) NOT NULL DEFAULT '',
		state varchar(20) NOT NULL DEFAULT 'waiting',
		note varchar(255) NOT NULL DEFAULT '',
		PRIMARY KEY  (id),
		UNIQUE KEY email (email),
		KEY state (state)
		) " . $wpdb->get_charset_collate() . ';'
	);
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( updp_import_table() ) ) );
}

function updp_import_url() {
	return admin_url( 'edit.php?post_type=updp_newsletter&page=updp-import' );
}

function updp_import_info() {
	return wp_parse_args( (array) get_option( 'updp_import', array() ), array(
		'state'       => '',
		'file'        => '',
		'invalid'     => 0,
		'examples'    => array(),
		'duplicates'  => 0,
		'off'         => 0,
		'error'       => '',
		'strikes'     => 0,
		'refused'     => 0,
		'by'          => 0,
		'agreed_at'   => 0,
		'finished_at' => 0,
	) );
}

/** Change parts of the saved state. Another request may have changed the rest, so read it afresh. */
function updp_import_set( $change ) {
	wp_cache_delete( 'updp_import', 'options' );
	update_option( 'updp_import', array_merge( updp_import_info(), $change ), false );
}

/** People per state, for example array( 'waiting' => 10 ). */
function updp_import_counts() {
	global $wpdb;
	$counts = array( 'waiting' => 0, 'added' => 0, 'already' => 0, 'unsubscribed' => 0, 'failed' => 0 );
	foreach ( $wpdb->get_results( 'SELECT state, COUNT(*) AS n FROM ' . updp_import_table() . ' GROUP BY state' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL
		$counts[ $row->state ] = (int) $row->n;
	}
	return $counts;
}

/* ---- Reading the file ---- */

/**
 * File contents as UTF-8 text with "\n" line ends.
 *
 * @param bool $partial Whether this is only the start of the file. Then the last, cut line is dropped.
 * @return string|WP_Error
 */
function updp_csv_text( $raw, $partial = false ) {
	if ( "PK\x03\x04" === substr( $raw, 0, 4 ) || "\xD0\xCF\x11\xE0" === substr( $raw, 0, 4 ) ) {
		return new WP_Error( 'updp_csv', __( 'This is a spreadsheet file, not a CSV file. In Excel or Google Sheets, save or download it as CSV, then upload that.', 'uptouch-dispatch' ) );
	}
	if ( "\xFF\xFE" === substr( $raw, 0, 2 ) || "\xFE\xFF" === substr( $raw, 0, 2 ) ) {
		$raw = mb_convert_encoding( substr( $raw, 2, 2 * intdiv( strlen( $raw ) - 2, 2 ) ), 'UTF-8', "\xFF" === $raw[0] ? 'UTF-16LE' : 'UTF-16BE' );
	} elseif ( "\xEF\xBB\xBF" === substr( $raw, 0, 3 ) ) {
		$raw = substr( $raw, 3 );
	}
	if ( false !== strpos( $raw, "\0" ) ) {
		return new WP_Error( 'updp_csv', __( 'This does not look like a CSV file.', 'uptouch-dispatch' ) );
	}
	$raw = str_replace( array( "\r\n", "\r" ), "\n", $raw );
	if ( $partial && false !== strrpos( $raw, "\n" ) ) {
		$raw = substr( $raw, 0, strrpos( $raw, "\n" ) );
	}
	if ( ! mb_check_encoding( $raw, 'UTF-8' ) ) {
		// Excel on Windows writes Windows-1252. Line by line, because lists are often pasted together.
		$raw = implode( "\n", array_map( function ( $line ) {
			return mb_check_encoding( $line, 'UTF-8' ) ? $line : mb_convert_encoding( $line, 'UTF-8', 'Windows-1252' );
		}, explode( "\n", $raw ) ) );
	}
	return ltrim( $raw, "\n" );
}

/** Calls $each( array $cells, int $number ) for each row that is not empty, until it returns false. */
function updp_csv_rows( $text, $each ) {
	$delimiter = ',';
	if ( preg_match( '/^"?sep=(.)"?\n/', $text, $m ) ) { // Excel's own hint.
		$delimiter = $m[1];
		$text      = substr( $text, strlen( $m[0] ) );
	} else {
		$line = strtok( $text, "\n" );
		$best = 0;
		foreach ( array( ',', ';', "\t", '|' ) as $try ) {
			if ( substr_count( (string) $line, $try ) > $best ) {
				$best      = substr_count( $line, $try );
				$delimiter = $try;
			}
		}
	}
	$file = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	fwrite( $file, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	rewind( $file );
	$number = 0;
	while ( false !== ( $cells = fgetcsv( $file, 0, $delimiter, '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
		$cells = array_map( function ( $cell ) {
			return trim( (string) $cell );
		}, (array) $cells );
		if ( '' !== implode( '', $cells ) && false === $each( $cells, $number++ ) ) {
			break;
		}
	}
	fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}

/** The address in a cell, also from "Ada <ada@example.com>", or ''. */
function updp_csv_email( $cell ) {
	if ( preg_match( '/<([^<>]+)>\s*$/', $cell, $m ) ) {
		$cell = $m[1];
	}
	$cell = strtolower( trim( preg_replace( '/^mailto:/i', '', $cell ), " \t'\";,\xC2\xA0" ) );
	return is_email( $cell ) && sanitize_email( $cell ) === $cell && strlen( $cell ) <= 191 ? $cell : '';
}

/**
 * Look at the first rows: whether there is a header, and which columns hold what (-1 for none).
 *
 * @return array|WP_Error columns, header, email, name, status, first_word, rows (samples).
 */
function updp_csv_inspect( $text ) {
	$rows = array();
	updp_csv_rows( $text, function ( $cells ) use ( &$rows ) {
		$rows[] = $cells;
		return count( $rows ) < 21;
	} );
	if ( ! $rows ) {
		return new WP_Error( 'updp_csv', __( 'The file is empty.', 'uptouch-dispatch' ) );
	}
	$header = ! array_filter( $rows[0], 'updp_csv_email' );
	$names  = $header ? array_shift( $rows ) : array();
	$width  = max( array_map( 'count', array_merge( $rows, array( $names ) ) ) );
	$found  = array( 'email' => -1, 'name' => -1, 'status' => -1 );
	$most   = 0;
	$labels = array();
	for ( $i = 0; $i < $width; $i++ ) {
		/* translators: %d: column number */
		$labels[ $i ] = '' !== ( $names[ $i ] ?? '' ) ? $names[ $i ] : sprintf( __( 'Column %d', 'uptouch-dispatch' ), $i + 1 );
		$emails       = count( array_filter( array_map( 'updp_csv_email', array_column( $rows, $i ) ) ) );
		if ( $emails > $most ) {
			$most           = $emails;
			$found['email'] = $i;
		}
	}
	// A column that is simply called "Email" wins over one like "Owner email", and is enough when
	// the first rows have no address.
	foreach ( array( '/^(e-?mail|e-?mail[ _-]*address)$/i', '/e-?mail(?!.*(status|consent|marketing|opt))/i' ) as $try => $pattern ) {
		foreach ( $names as $i => $name ) {
			if ( ( 0 === $try || ! $most ) && preg_match( $pattern, $name ) ) {
				$most           = 1;
				$found['email'] = $i;
				break 2;
			}
		}
	}
	if ( ! $most ) {
		return new WP_Error( 'updp_csv', __( 'No email addresses were found in this file.', 'uptouch-dispatch' ) );
	}
	// Best match first.
	$looks = array(
		'name'   => array( '/^(first|given|fore)[ _-]*name$|^fname$|^first$/i', '/first[ _-]*name/i', '/^(full[ _-]*|contact[ _-]*|subscriber[ _-]*)?name$/i' ),
		'status' => array( '/^(?!.*(url|link)).*(unsub|opt(ed)?[ _-]*out)/i', '/^(is[ _-]*)?subscribed$|^opt(ed)?[ _-]*in$|^accepts?[ _-].*marketing|marketing.*consent/i', '/^((e-?mail|member|marketing|subscriber|subscription|contact)[ _-]*)*(status|state)$/i' ),
	);
	foreach ( $looks as $what => $patterns ) {
		foreach ( $patterns as $pattern ) {
			foreach ( $names as $i => $name ) {
				// "State" alone is usually part of a postal address.
				if ( -1 === $found[ $what ] && $i !== $found['email'] && preg_match( $pattern, $name ) && 'state' !== strtolower( $name ) ) {
					$found[ $what ] = $i;
				}
			}
		}
	}
	// No heading for it: a column that holds nothing but statuses.
	for ( $i = 0; $i < $width && -1 === $found['status']; $i++ ) {
		$cells = array_filter( array_column( $rows, $i ), 'strlen' );
		if ( $cells && $i !== $found['email'] && $i !== $found['name'] && count( $cells ) === count( array_filter( $cells, 'updp_csv_is_status' ) ) ) {
			$found['status'] = $i;
		}
	}
	return $found + array(
		'columns'    => $labels,
		'header'     => $header,
		'first_word' => $found['name'] >= 0 && ! preg_match( '/first|given|fore|fname/i', $labels[ $found['name'] ] ),
		'rows'       => array_slice( $rows, 0, 5 ),
	);
}

/** The first name in a cell, or ''. Where there is none, some tools repeat the address and databases write NULL. */
function updp_csv_name( $cell, $first_word ) {
	$name = updp_clean_name( $cell );
	if ( $first_word ) {
		$name = explode( ' ', $name )[0];
	}
	return false !== strpos( $name, '@' ) || in_array( $name, array( 'NULL', '\N' ), true ) ? '' : $name;
}

/** Whether a cell holds a subscription status, good or bad. */
function updp_csv_is_status( $value ) {
	return in_array( strtolower( trim( $value ) ), array( 'subscribed', 'active', 'confirmed' ), true ) || ( ! in_array( strtolower( trim( $value ) ), array( '0', 'false', 'no', 'n', 'f' ), true ) && updp_csv_is_off( $value, '' ) );
}

/** Whether a status cell says that this person should not get newsletters. */
function updp_csv_is_off( $value, $column ) {
	$value = trim( preg_replace( '/[\s_-]+/', ' ', strtolower( $value ) ) );
	$no    = array( '0', 'false', 'no', 'n', 'f' );
	if ( preg_match( '/^(un ?subscribed?|(not|non|never) ?subscribe[dr]|cleaned|(hard |soft )?bounced?|complain(ed|t)|spam(med)?|transactional|blocked|inactive|opt(ed)? ?out|not opted in|suppressed|deleted|removed|archived|cancell?ed|unconfirmed|pending|junk|invalid)$/', $value ) ) {
		return true;
	}
	if ( preg_match( '/unsub|opt(ed)?[ _-]*out|bounce|suppress|complain/i', $column ) ) {
		return ! in_array( $value, array_merge( $no, array( '', 'null', 'never', 'subscribed', '-', ' ' ) ), true ); // "true", or the date they left.
	}
	return in_array( $value, $no, true );
}

/**
 * Read a whole file into the waiting table, replacing what was there.
 *
 * @param array $map email, name, status (column numbers, -1 for none) and first_word. Empty: work it out.
 * @return true|WP_Error
 */
function updp_import_load( $raw, $file, $map ) {
	$text = updp_csv_text( $raw );
	$seen = is_wp_error( $text ) ? $text : updp_csv_inspect( $text );
	if ( is_wp_error( $seen ) ) {
		return $seen;
	}
	$map    = array_merge( $seen, $map );
	$people = array();
	$off    = array();
	$info   = array( 'invalid' => 0, 'duplicates' => 0, 'examples' => array() );
	$rows   = 0;
	$status = $seen['columns'][ $map['status'] ] ?? '';
	updp_csv_rows( $text, function ( $cells, $number ) use ( $map, $status, &$people, &$off, &$info, &$rows ) {
		if ( 0 === $number && $map['header'] ) {
			return true;
		}
		if ( ++$rows > UPDP_IMPORT_MAX_ROWS ) {
			return false;
		}
		$cell  = $cells[ $map['email'] ] ?? '';
		$email = updp_csv_email( $cell );
		if ( ! $email ) {
			++$info['invalid'];
			if ( count( $info['examples'] ) < 5 ) {
				$info['examples'][] = '' === $cell ? __( '(empty)', 'uptouch-dispatch' ) : mb_substr( sanitize_text_field( $cell ), 0, 60 );
			}
			return true;
		}
		$name = updp_csv_name( $cells[ $map['name'] ] ?? '', $map['first_word'] );
		if ( isset( $people[ $email ] ) ) {
			++$info['duplicates'];
		}
		if ( empty( $people[ $email ] ) ) {
			$people[ $email ] = $name;
		}
		// If any row for an address says "unsubscribed", that one counts.
		if ( $map['status'] >= 0 && updp_csv_is_off( $cells[ $map['status'] ] ?? '', $status ) ) {
			$off[ $email ] = true;
		}
		return true;
	} );
	if ( $rows > UPDP_IMPORT_MAX_ROWS ) {
		/* translators: %s: number of rows */
		return new WP_Error( 'updp_csv', sprintf( __( 'This file has more than %s rows. Split it into smaller files and import them one after another.', 'uptouch-dispatch' ), number_format_i18n( UPDP_IMPORT_MAX_ROWS ) ) );
	}
	$info['off'] = count( $off );
	$people      = array_diff_key( $people, $off );
	if ( ! $people ) {
		return new WP_Error( 'updp_csv', $off ? __( 'Everyone in this file is marked as unsubscribed, so there is nobody to import.', 'uptouch-dispatch' ) : __( 'No valid email addresses were found in the column you chose.', 'uptouch-dispatch' ) );
	}

	return updp_import_save( $people, $info, $file );
}

/**
 * Read pasted addresses: separated by commas, semicolons, spaces or new lines, as "Ada <ada@example.com>",
 * or one person per line with a name next to the address.
 *
 * @return true|WP_Error
 */
function updp_import_paste( $text ) {
	$people = array();
	$off    = array();
	$info   = array( 'invalid' => 0, 'duplicates' => 0, 'examples' => array() );
	$bad    = function ( $part ) use ( &$info ) {
		++$info['invalid'];
		if ( count( $info['examples'] ) < 5 ) {
			$info['examples'][] = mb_substr( sanitize_text_field( str_replace( array( '<', '>' ), ' ', $part ) ), 0, 60 );
		}
	};
	$text = trim( wp_check_invalid_utf8( str_replace( "\xC2\xA0", ' ', $text ), true ) );
	$text = preg_replace( '/<[^<>]*@[^<>]*>/', '$0,', $text ); // "Ada <a@example.com> Bo <b@example.com>" is two people.
	foreach ( preg_split( '/[\r\n]+/', $text ) as $number => $line ) {
		$found = array(); // Address and name.
		$words = array(); // Parts without an address.
		foreach ( preg_split( '/[,;\t]+/', $line ) as $part ) {
			$part = trim( $part );
			if ( preg_match( '/^(.*?)<([^<>]*)>$/', $part, $m ) ) {
				$email = updp_csv_email( $m[2] );
				$email ? $found[] = array( $email, $m[1] ) : $bad( $part );
			} elseif ( false !== strpos( $part, '@' ) ) {
				$here = array();
				$rest = array();
				foreach ( preg_split( '/\s+/', $part ) as $word ) {
					$email = updp_csv_email( $word );
					if ( $email ) {
						$here[] = $email;
					} elseif ( false !== strpos( $word, '@' ) ) {
						$bad( $word );
					} else {
						$rest[] = $word;
					}
				}
				foreach ( $here as $email ) {
					$found[] = array( $email, 1 === count( $here ) ? implode( ' ', $rest ) : '' );
				}
			} elseif ( '' !== trim( $part, " \"'" ) ) {
				$words[] = $part;
			}
		}
		if ( ! $found && 0 === $number && preg_match( '/mail/i', $line ) && false === strpos( $line, '@' ) ) {
			continue; // A heading, such as "Email, First name".
		}
		foreach ( $words as $word ) {
			// Next to a single address, a word is a status, or a name if it has no dots or digits.
			if ( 1 === count( $found ) && updp_csv_is_off( $word, '' ) ) {
				$off[ $found[0][0] ] = true;
			} elseif ( 1 === count( $found ) && updp_csv_is_status( $word ) ) {
				continue;
			} elseif ( 1 === count( $found ) && preg_match( "/^[\\p{L}\\p{M}'’\" -]+$/u", $word ) ) {
				$found[0][1] = '' === trim( $found[0][1] ) ? $word : $found[0][1];
			} else {
				$bad( $word );
			}
		}
		foreach ( $found as list( $email, $name ) ) {
			$name = updp_csv_name( trim( $name, " \"'" ), true );
			if ( isset( $people[ $email ] ) ) {
				++$info['duplicates'];
			}
			if ( empty( $people[ $email ] ) ) {
				$people[ $email ] = $name;
			}
		}
		if ( count( $people ) > UPDP_IMPORT_MAX_ROWS ) {
			/* translators: %s: number of people */
			return new WP_Error( 'updp_csv', sprintf( __( 'That is more than %s addresses. Import them in smaller parts.', 'uptouch-dispatch' ), number_format_i18n( UPDP_IMPORT_MAX_ROWS ) ) );
		}
	}
	$info['off'] = count( $off );
	$people      = array_diff_key( $people, $off );
	if ( ! $people ) {
		return new WP_Error( 'updp_csv', $off ? __( 'Everyone you pasted is marked as unsubscribed, so there is nobody to import.', 'uptouch-dispatch' ) : __( 'No valid email addresses were found in what you pasted.', 'uptouch-dispatch' ) );
	}
	return updp_import_save( $people, $info, __( 'Pasted addresses', 'uptouch-dispatch' ) );
}

/**
 * Put people (address => first name) in the waiting table, ready to be checked and started.
 *
 * @return true|WP_Error
 */
function updp_import_save( $people, $info, $label ) {
	global $wpdb;
	// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
	$wpdb->query( 'DELETE FROM ' . updp_import_table() );
	foreach ( array_chunk( array_keys( $people ), 200 ) as $emails ) {
		$values = array();
		foreach ( $emails as $email ) {
			$values[] = (string) $email;
			$values[] = $people[ $email ];
		}
		$sql = 'INSERT IGNORE INTO ' . updp_import_table() . ' (email, first_name) VALUES ' . implode( ',', array_fill( 0, count( $emails ), '(%s, %s)' ) );
		if ( false === $wpdb->query( $wpdb->prepare( $sql, $values ) ) ) {
			$wpdb->query( 'DELETE FROM ' . updp_import_table() );
			delete_option( 'updp_import' );
			return new WP_Error( 'updp_db', __( 'The list could not be saved in the database. Nothing was imported.', 'uptouch-dispatch' ) );
		}
	}
	// phpcs:enable
	delete_option( 'updp_import' );
	updp_import_set( $info + array( 'state' => 'ready', 'file' => $label, 'loaded_at' => time() ) );
	return true;
}

/* ---- Adding people ---- */

/**
 * Add one person to this site's list, unless they left it.
 *
 * @return string|WP_Error added, already or unsubscribed.
 */
function updp_import_person( $email, $first_name ) {
	global $wpdb;
	// Resend decides who is on the list, because unsubscribing happens there. Our own record only
	// has the better name: the one they gave themselves.
	$known = $wpdb->get_row( $wpdb->prepare( 'SELECT status, first_name FROM ' . updp_table() . ' WHERE email = %s', $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	if ( $known && 'pending' !== $known->status && '' !== $known->first_name ) {
		$first_name = $known->first_name;
	}
	$s       = updp_settings();
	$path    = '/contacts/' . rawurlencode( $email );
	$contact = updp_api( 'GET', $path );
	if ( is_wp_error( $contact ) && 404 !== updp_error_status( $contact ) ) {
		return $contact;
	}
	if ( ! is_wp_error( $contact ) ) {
		if ( ! empty( $contact['unsubscribed'] ) ) {
			return 'unsubscribed';
		}
		$segments = updp_api( 'GET', $path . '/segments' );
		if ( is_wp_error( $segments ) ) {
			return $segments;
		}
		// Unsubscribing changes the topic and leaves the segment, so someone in the segment who
		// is opted out has left this site's list. Outside the segment, they were never on it.
		if ( in_array( $s['segment_id'], array_column( $segments['data'] ?? array(), 'id' ), true ) ) {
			$choice = updp_import_topic_choice( $path, $s['topic_id'] );
			if ( is_wp_error( $choice ) ) {
				return $choice;
			}
			if ( 'opt_out' === $choice ) {
				return 'unsubscribed';
			}
			if ( 'opt_in' === $choice ) {
				return 'already';
			}
		}
	}
	// Not unsubscribed, so this only creates the contact, or adds this site to it.
	$res = updp_sync_contact( $email, $first_name, $contact );
	return is_wp_error( $res ) ? $res : 'added';
}

/** This contact's setting for one topic: opt_in, opt_out, or '' when Resend lists none. */
function updp_import_topic_choice( $path, $topic_id ) {
	$after = '';
	do {
		$page = updp_api( 'GET', $path . '/topics?limit=100' . ( $after ? '&after=' . rawurlencode( $after ) : '' ) );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$after = '';
		foreach ( $page['data'] ?? array() as $topic ) {
			if ( $topic['id'] === $topic_id ) {
				return $topic['subscription'];
			}
			$after = $topic['id'];
		}
	} while ( ! empty( $page['has_more'] ) && $after );
	return '';
}

/** Work through the waiting list for about this many seconds. */
function updp_import_step( $seconds ) {
	if ( updp_is_copy() || ! updp_lock( UPDP_IMPORT_LOCK ) ) {
		return;
	}
	global $wpdb;
	$table = updp_import_table();
	$until = microtime( true ) + $seconds;
	// phpcs:disable WordPress.DB.PreparedSQL
	while ( microtime( true ) < $until ) {
		wp_cache_delete( 'updp_import', 'options' ); // "Pause" may have been pressed.
		if ( 'running' !== updp_import_info()['state'] ) {
			break;
		}
		$row = $wpdb->get_row( "SELECT * FROM $table WHERE state = 'waiting' ORDER BY id LIMIT 1" );
		if ( ! $row ) {
			updp_import_set( array( 'state' => 'done', 'error' => '', 'finished_at' => time() ) );
			break;
		}
		$started = microtime( true );
		$res     = updp_import_person( $row->email, $row->first_name );

		if ( is_wp_error( $res ) && updp_is_temporary( $res ) ) {
			// Leave this person waiting. Key and permission errors need someone to act, and so
			// does anything that keeps happening.
			$strikes = updp_import_info()['strikes'] + 1;
			$stop    = $strikes >= 20 || in_array( updp_error_status( $res ), array( 401, 403 ), true );
			updp_import_trouble( array( 'error' => $res->get_error_message(), 'strikes' => $strikes ), $stop );
			break;
		}
		if ( is_wp_error( $res ) ) {
			$wpdb->update( $table, array( 'state' => 'failed', 'note' => mb_substr( $res->get_error_message(), 0, 250 ) ), array( 'id' => $row->id ) );
			$refused = updp_import_info()['refused'] + 1;
			if ( $refused >= 5 ) {
				// Five in a row may not be about the addresses. It could be a full plan at Resend. They
				// stay marked as failed, so that continuing gets past them, and can be tried again.
				/* translators: %s: error message */
				updp_import_trouble( array( 'error' => sprintf( __( 'Resend refused five people in a row: %s', 'uptouch-dispatch' ), $res->get_error_message() ) ), true );
				break;
			}
			updp_import_trouble( array( 'refused' => $refused ), false );
		} else {
			if ( 'unsubscribed' !== $res ) {
				updp_import_record( $row );
			}
			$wpdb->update( $table, array( 'state' => $res, 'note' => '' ), array( 'id' => $row->id ) );
			$info = updp_import_info();
			if ( $info['error'] || $info['strikes'] || $info['refused'] ) {
				updp_import_trouble( array( 'error' => '', 'strikes' => 0, 'refused' => 0 ), false );
			}
		}
		// Resend allows 10 requests a second for the whole account. Leave room for signups and sending.
		usleep( (int) max( 0, 1000000 * ( apply_filters( 'updp_import_pause', 0.35 ) - ( microtime( true ) - $started ) ) ) );
	}
	// phpcs:enable
	updp_unlock( UPDP_IMPORT_LOCK );
}

/** Save how it is going, unless someone paused or cleared the import in the meantime. */
function updp_import_trouble( $change, $stop ) {
	wp_cache_delete( 'updp_import', 'options' );
	if ( 'running' === updp_import_info()['state'] ) {
		updp_import_set( $change + ( $stop ? array( 'state' => 'paused' ) : array() ) );
	}
}

/** Note the person in this site's own records. A signup they have not confirmed yet stays open. */
function updp_import_record( $row ) {
	global $wpdb;
	// phpcs:disable WordPress.DB.PreparedSQL
	$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . updp_table() . " (email, status, requested_at) VALUES (%s, 'pending', %s)", $row->email, current_time( 'mysql', true ) ) );
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . updp_table() . " SET first_name = %s, source = '', status = 'imported', synced = 1 WHERE email = %s AND status = 'pending'", $row->first_name, $row->email ) );
	// phpcs:enable
}

/** Carry on without the page open. Each run books the next. */
function updp_import_schedule() {
	if ( 'running' === updp_import_info()['state'] && ! wp_next_scheduled( 'updp_import_run' ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'updp_import_run' );
	}
}

add_action( 'updp_import_run', function () {
	updp_upgrade();
	updp_import_step( 25 );
	updp_import_schedule();
} );

/** Restart a stalled import, and delete a list that has been lying around for 30 days. */
function updp_import_hourly() {
	updp_import_schedule();
	$info = updp_import_info();
	$last = max( $info['finished_at'], $info['agreed_at'], $info['loaded_at'] ?? 0 );
	if ( $info['state'] && 'running' !== $info['state'] && $last < time() - 30 * DAY_IN_SECONDS ) {
		updp_import_forget();
	}
}

function updp_import_forget() {
	global $wpdb;
	$wpdb->query( 'DELETE FROM ' . updp_import_table() ); // phpcs:ignore WordPress.DB.PreparedSQL
	delete_option( 'updp_import' );
	wp_clear_scheduled_hook( 'updp_import_run' );
}

/* ---- Admin screen ---- */

function updp_import_guard( $ajax = false ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		$text = __( 'You are not allowed to do that.', 'uptouch-dispatch' );
		$ajax ? wp_send_json_error( $text, 403 ) : wp_die( esc_html( $text ), 403 );
	}
	$ajax ? check_ajax_referer( 'updp_import' ) : check_admin_referer( 'updp_import' );
}

add_action( 'admin_enqueue_scripts', function () {
	$screen = get_current_screen();
	if ( $screen && false !== strpos( $screen->id, 'updp-import' ) ) {
		wp_enqueue_script( 'updp-import', UPDP_URL . 'assets/import.js', array(), UPDP_VERSION, true );
	}
} );

/** What a file looks like, from its first part, so that the columns can be chosen before the upload. */
add_action( 'wp_ajax_updp_import_preview', function () {
	updp_import_guard( true );
	$path = $_FILES['part']['tmp_name'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$raw  = is_string( $path ) && is_uploaded_file( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	$text = updp_csv_text( $raw, ! empty( $_POST['partial'] ) );
	$seen = is_wp_error( $text ) ? $text : updp_csv_inspect( $text );
	is_wp_error( $seen ) ? wp_send_json_error( $seen->get_error_message(), 400 ) : wp_send_json_success( $seen );
} );

/** Used by the open page: do some work, then say how far it is. */
add_action( 'wp_ajax_updp_import_step', function () {
	updp_import_guard( true );
	updp_import_step( 5 );
	wp_cache_delete( 'updp_import', 'options' );
	$info = updp_import_info();
	wp_send_json_success( array( 'state' => $info['state'], 'error' => $info['error'], 'html' => updp_import_progress( $info ) ) );
} );

add_action( 'admin_post_updp_import', function () {
	// PHP throws away a whole request over its size limit, so not even the nonce arrives.
	if ( ! $_POST && (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ) > 0 && current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		updp_flash( 'error', updp_import_too_large() );
		wp_safe_redirect( updp_import_url() );
		exit;
	}
	updp_import_guard();
	$info = updp_import_info();
	$do   = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
	$res  = true;
	$busy = null; // A form left open in another tab must not replace an import under way.
	if ( in_array( $info['state'], array( 'running', 'paused' ), true ) ) {
		$busy = new WP_Error( 'updp_busy', __( 'The current import is not finished. Let it finish, or pause and clear it, before you add more.', 'uptouch-dispatch' ) );
	}
	if ( 'upload' === $do ) {
		$res = $busy ? $busy : updp_import_receive();
	} elseif ( 'paste' === $do ) {
		$text = is_string( $_POST['people'] ?? null ) ? wp_unslash( $_POST['people'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- every address and name is checked while reading.
		$res  = $busy ? $busy : updp_import_paste( $text );
	} elseif ( 'start' === $do && in_array( $info['state'], array( 'ready', 'paused' ), true ) ) {
		$missing = updp_missing();
		if ( $missing ) {
			$res = new WP_Error( 'updp_setup', __( 'Finish the settings first:', 'uptouch-dispatch' ) . ' ' . implode( ', ', $missing ) . '.' );
		} elseif ( ! $info['agreed_at'] && empty( $_POST['agreed'] ) ) {
			$res = new WP_Error( 'updp_agreed', __( 'Tick the box to confirm that these people agreed to get your newsletter.', 'uptouch-dispatch' ) );
		} else {
			updp_import_set( array( 'state' => 'running', 'error' => '', 'strikes' => 0, 'refused' => 0 ) + ( $info['agreed_at'] ? array() : array( 'agreed_at' => time(), 'by' => get_current_user_id() ) ) );
			updp_import_schedule();
		}
	} elseif ( 'pause' === $do && 'running' === $info['state'] ) {
		updp_import_set( array( 'state' => 'paused', 'error' => '' ) );
	} elseif ( 'retry' === $do && in_array( $info['state'], array( 'done', 'paused' ), true ) ) {
		global $wpdb;
		$wpdb->update( updp_import_table(), array( 'state' => 'waiting', 'note' => '' ), array( 'state' => 'failed' ) );
		updp_import_set( array( 'state' => 'running', 'error' => '', 'strikes' => 0, 'refused' => 0 ) );
		updp_import_schedule();
	} elseif ( 'forget' === $do && 'running' !== $info['state'] ) {
		updp_import_forget();
	}
	if ( is_wp_error( $res ) ) {
		updp_flash( 'error', $res->get_error_message() );
	}
	wp_safe_redirect( updp_import_url() );
	exit;
} );

function updp_import_max_bytes() {
	return min( UPDP_IMPORT_MAX_BYTES, wp_max_upload_size() );
}

function updp_import_too_large() {
	/* translators: %s: size such as "10 MB" */
	return sprintf( __( 'The file is too large. The limit here is %s. Split it, or remove columns you do not need.', 'uptouch-dispatch' ), size_format( updp_import_max_bytes() ) );
}

/** Take the uploaded file. PHP deletes it when the request ends. */
function updp_import_receive() {
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- checked by the caller.
	$file  = $_FILES['csv'] ?? array();
	$error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
	if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error || ( $file['size'] ?? 0 ) > updp_import_max_bytes() ) {
		return new WP_Error( 'updp_csv', updp_import_too_large() );
	}
	if ( UPLOAD_ERR_NO_FILE === $error ) {
		return new WP_Error( 'updp_csv', __( 'Choose a CSV file first.', 'uptouch-dispatch' ) );
	}
	if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $file['tmp_name'] ) ) {
		return new WP_Error( 'updp_csv', __( 'The upload did not work. Please try again.', 'uptouch-dispatch' ) );
	}
	$map = array();
	if ( isset( $_POST['email'] ) && is_numeric( $_POST['email'] ) ) { // Chosen in the page.
		foreach ( array( 'email', 'name', 'status' ) as $what ) {
			$map[ $what ] = is_numeric( $_POST[ $what ] ?? '' ) ? (int) $_POST[ $what ] : -1;
		}
		$map['first_word'] = ! empty( $_POST['first_word'] );
	}
	$name = sanitize_text_field( wp_unslash( $file['name'] ?? '' ) );
	// phpcs:enable
	wp_raise_memory_limit( 'admin' );
	return updp_import_load( (string) file_get_contents( $file['tmp_name'] ), $name, $map ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}

/** The report, one line per address. */
add_action( 'admin_post_updp_import_report', function () {
	updp_import_guard();
	global $wpdb;
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="import-report.csv"' );
	$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	fputcsv( $out, array( 'email', 'first_name', 'result', 'note' ), ',', '"', '' );
	$last = 0;
	do {
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . updp_import_table() . ' WHERE id > %d ORDER BY id LIMIT 1000', $last ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $row ) {
			$last = $row->id;
			fputcsv( $out, array_map( function ( $cell ) {
				return preg_match( '/^[=+\-@\t]/', $cell ) ? "'" . $cell : $cell; // So a spreadsheet does not run it as a formula.
			}, array( $row->email, $row->first_name, $row->state, $row->note ) ), ',', '"', '' );
		}
	} while ( $rows );
	exit;
} );

function updp_import_progress( $info ) {
	$n     = updp_import_counts();
	$total = array_sum( $n );
	$done  = $total - $n['waiting'];
	$lines = array(
		'added'        => __( 'Added', 'uptouch-dispatch' ),
		'already'      => __( 'Already on the list, nothing changed', 'uptouch-dispatch' ),
		'unsubscribed' => __( 'Not subscribed in Resend, left alone', 'uptouch-dispatch' ),
		'failed'       => __( 'Failed', 'uptouch-dispatch' ),
	);
	/* translators: 1: people handled, 2: all people */
	$html = '<p><progress style="width:100%;max-width:480px;height:20px" max="' . (int) max( 1, $total ) . '" value="' . (int) $done . '"></progress><br>' . esc_html( sprintf( __( '%1$s of %2$s done', 'uptouch-dispatch' ), number_format_i18n( $done ), number_format_i18n( $total ) ) ) . '</p><ul>';
	foreach ( $lines as $state => $label ) {
		if ( $n[ $state ] || 'added' === $state ) {
			$html .= '<li>' . esc_html( $label . ': ' . number_format_i18n( $n[ $state ] ) ) . '</li>';
		}
	}
	return $html . '</ul>';
}

function updp_import_form( $do, $label, $class = 'button', $inside = '' ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 8px 8px 0"><input type="hidden" name="action" value="updp_import">';
	wp_nonce_field( 'updp_import' );
	echo $inside . '<button class="' . esc_attr( $class ) . '" name="do" value="' . esc_attr( $do ) . '">' . esc_html( $label ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $inside is built below.
}

function updp_import_page() {
	global $wpdb;
	$info    = updp_import_info();
	$state   = $info['state'];
	$brand   = updp_settings()['brand'];
	$missing = updp_missing();
	?>
	<div class="wrap" id="updp-import" data-state="<?php echo esc_attr( $state ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'updp_import' ) ); ?>">
		<h1><?php esc_html_e( 'Import subscribers', 'uptouch-dispatch' ); ?></h1>
		<?php updp_show_flash(); ?>
		<?php if ( $missing ) : ?>
			<div class="notice notice-warning"><p><?php echo esc_html( __( 'Still needed before you can import:', 'uptouch-dispatch' ) . ' ' . implode( ', ', $missing ) . '.' ); ?> <a href="<?php echo esc_url( updp_settings_url() ); ?>"><?php esc_html_e( 'Open settings', 'uptouch-dispatch' ); ?></a></p></div>
		<?php endif; ?>

		<?php if ( '' === $state ) : ?>
			<p style="max-width:640px">
				<?php
				/* translators: %s: brand name */
				echo esc_html( sprintf( __( 'Add people who agreed to get your emails to the %s list. Nobody is added until you have seen a summary, and the import sends no email.', 'uptouch-dispatch' ), $brand ) );
				?>
			</p>
			<h2><?php esc_html_e( 'Upload a CSV file', 'uptouch-dispatch' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Excel, Google Sheets, Mailchimp and most newsletter tools can save one.', 'uptouch-dispatch' ); ?></p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php?action=updp_import' ) ); ?>" id="updp-upload">
				<input type="hidden" name="action" value="updp_import">
				<?php wp_nonce_field( 'updp_import' ); ?>
				<p><label for="updp-csv"><strong><?php esc_html_e( 'CSV file', 'uptouch-dispatch' ); ?></strong></label><br>
				<input type="file" id="updp-csv" name="csv" accept=".csv,.txt,.tsv,text/csv,text/plain" required data-max="<?php echo (int) updp_import_max_bytes(); ?>" data-too-large="<?php echo esc_attr( updp_import_too_large() ); ?>"></p>
				<p id="updp-problem" role="alert" style="color:#b32d2e"></p>
				<div id="updp-columns" hidden>
					<h2><?php esc_html_e( 'Check the columns', 'uptouch-dispatch' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr><th scope="row"><label for="updp-email"><?php esc_html_e( 'Email address', 'uptouch-dispatch' ); ?></label></th><td><select id="updp-email" name="email" disabled></select></td></tr>
						<tr><th scope="row"><label for="updp-name"><?php esc_html_e( 'First name', 'uptouch-dispatch' ); ?></label></th><td><select id="updp-name" name="name" disabled data-none="<?php esc_attr_e( 'None', 'uptouch-dispatch' ); ?>"></select>
							<p><label><input type="checkbox" name="first_word" id="updp-first-word" value="1"> <?php esc_html_e( 'This column holds full names. Use only the first word.', 'uptouch-dispatch' ); ?></label></p></td></tr>
						<tr><th scope="row"><label for="updp-status"><?php esc_html_e( 'Subscription status', 'uptouch-dispatch' ); ?></label></th><td><select id="updp-status" name="status" disabled data-none="<?php esc_attr_e( 'None', 'uptouch-dispatch' ); ?>"></select>
							<p class="description"><?php esc_html_e( 'If your file says who unsubscribed or bounced, choose that column and those people are left out.', 'uptouch-dispatch' ); ?></p></td></tr>
					</table>
					<div style="overflow-x:auto"><table class="widefat striped" id="updp-sample" style="width:auto"></table></div>
				</div>
				<p><button class="button button-primary" name="do" value="upload"><?php esc_html_e( 'Continue', 'uptouch-dispatch' ); ?></button></p>
			</form>
			<h2><?php esc_html_e( 'Or paste addresses', 'uptouch-dispatch' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php?action=updp_import' ) ); ?>" id="updp-paste">
				<input type="hidden" name="action" value="updp_import">
				<?php wp_nonce_field( 'updp_import', '_wpnonce', true ); ?>
				<p><label for="updp-people"><?php esc_html_e( 'Email addresses, separated by commas or on separate lines', 'uptouch-dispatch' ); ?></label></p>
				<textarea id="updp-people" name="people" rows="7" class="large-text code" style="max-width:640px" required spellcheck="false" placeholder="ada@example.com, tunde@example.com&#10;Chidi Obi &lt;chidi@example.com&gt;"></textarea>
				<p class="description"><?php esc_html_e( 'To add a first name, write Ada <ada@example.com>, or put one person on each line: ada@example.com, Ada', 'uptouch-dispatch' ); ?></p>
				<p><button class="button button-primary" name="do" value="paste"><?php esc_html_e( 'Continue', 'uptouch-dispatch' ); ?></button></p>
			</form>
		<?php else : ?>
			<?php $n = updp_import_counts(); ?>
			<p><strong><?php echo esc_html( $info['file'] ); ?></strong></p>
			<?php if ( 'ready' === $state ) : ?>
				<ul>
					<?php /* translators: %s: number of people */ ?>
					<li><strong><?php echo esc_html( sprintf( _n( '%s person ready to import', '%s people ready to import', $n['waiting'], 'uptouch-dispatch' ), number_format_i18n( $n['waiting'] ) ) ); ?></strong></li>
					<?php if ( $info['off'] ) : ?><li><?php echo esc_html( __( 'Left out, marked as unsubscribed or similar:', 'uptouch-dispatch' ) . ' ' . number_format_i18n( $info['off'] ) ); ?></li><?php endif; ?>
					<?php if ( $info['duplicates'] ) : ?><li><?php echo esc_html( __( 'Repeated rows, used once:', 'uptouch-dispatch' ) . ' ' . number_format_i18n( $info['duplicates'] ) ); ?></li><?php endif; ?>
					<?php if ( $info['invalid'] ) : ?><li><?php echo esc_html( __( 'Left out, not a valid address:', 'uptouch-dispatch' ) . ' ' . number_format_i18n( $info['invalid'] ) . ' (' . implode( ', ', $info['examples'] ) . ( $info['invalid'] > count( $info['examples'] ) ? ', …' : '' ) . ')' ); ?></li><?php endif; ?>
				</ul>
				<table class="widefat striped" style="width:auto;margin-bottom:16px"><thead><tr><th><?php esc_html_e( 'Email', 'uptouch-dispatch' ); ?></th><th><?php esc_html_e( 'First name', 'uptouch-dispatch' ); ?></th></tr></thead><tbody>
				<?php foreach ( $wpdb->get_results( 'SELECT * FROM ' . updp_import_table() . ' ORDER BY id LIMIT 8' ) as $row ) : // phpcs:ignore WordPress.DB.PreparedSQL ?>
					<tr><td><?php echo esc_html( $row->email ); ?></td><td><?php echo esc_html( $row->first_name ); ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<p class="description" style="max-width:640px"><?php esc_html_e( 'Every new person counts towards the contacts in your Resend plan. Importing is the same as telling Resend that these people opted in, and bought or collected lists can get your account blocked.', 'uptouch-dispatch' ); ?></p>
				<?php
				/* translators: %s: brand name */
				$agree = '<p><label><input type="checkbox" name="agreed" value="1" required> ' . esc_html( sprintf( __( 'These people agreed to get emails from %s.', 'uptouch-dispatch' ), $brand ) ) . '</label></p>';
				updp_import_form( 'start', __( 'Start the import', 'uptouch-dispatch' ), 'button button-primary', $agree );
				?>
				<br>
				<?php updp_import_form( 'forget', __( 'Start over', 'uptouch-dispatch' ) ); ?>
			<?php else : ?>
				<?php if ( 'done' === $state ) : ?><h2><?php esc_html_e( 'Import finished', 'uptouch-dispatch' ); ?></h2><?php endif; ?>
				<?php if ( 'paused' === $state ) : ?><h2><?php esc_html_e( 'Import paused', 'uptouch-dispatch' ); ?></h2><?php endif; ?>
				<div id="updp-progress"><?php echo updp_import_progress( $info ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
				<p id="updp-error" role="status" style="color:#b32d2e"><?php echo esc_html( $info['error'] ); ?></p>
				<?php
				if ( 'running' === $state ) {
					echo '<p>' . esc_html__( 'You can close this page. The import carries on in the background, but it is faster while the page is open.', 'uptouch-dispatch' ) . '</p>';
					updp_import_form( 'pause', __( 'Pause', 'uptouch-dispatch' ) );
				} elseif ( 'paused' === $state ) {
					updp_import_form( 'start', __( 'Continue the import', 'uptouch-dispatch' ), 'button button-primary' );
				}
				if ( 'running' !== $state && $n['failed'] ) {
					updp_import_form( 'retry', __( 'Try the failed ones again', 'uptouch-dispatch' ) );
				}
				if ( 'running' !== $state ) {
					echo '<a class="button" style="margin-right:8px" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=updp_import_report' ), 'updp_import' ) ) . '">' . esc_html__( 'Download the report', 'uptouch-dispatch' ) . '</a>';
					updp_import_form( 'forget', 'done' === $state ? __( 'Import more', 'uptouch-dispatch' ) : __( 'Stop and clear the rest', 'uptouch-dispatch' ) );
					echo '<p class="description">' . esc_html__( 'Clearing removes this report. People who were added stay on your list. The report is also deleted after 30 days.', 'uptouch-dispatch' ) . '</p>';
				}
			endif;
		endif;
		?>
	</div>
	<?php
}
