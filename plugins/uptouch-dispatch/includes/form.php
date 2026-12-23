<?php
/** Signup form: block, shortcode and submission. */

defined( 'ABSPATH' ) || exit;

add_action( 'init', function () {
	wp_register_style( 'updp-form', UPDP_URL . 'assets/form.css', array(), UPDP_VERSION );
	wp_register_script( 'updp-form', UPDP_URL . 'assets/form.js', array(), UPDP_VERSION, true );
	wp_register_script( 'updp-block', UPDP_URL . 'assets/block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render' ), UPDP_VERSION, true );

	add_shortcode( 'newsletter_form', 'updp_form_html' );
	register_block_type( 'uptouch/newsletter-form', array(
		'api_version'           => 3,
		'title'                 => __( 'Newsletter signup', 'uptouch-dispatch' ),
		'category'              => 'widgets',
		'icon'                  => 'email',
		'editor_script_handles' => array( 'updp-block' ),
		'style_handles'         => array( 'updp-form' ),
		'attributes'            => array(
			'heading' => array( 'type' => 'string', 'default' => '' ),
			'text'    => array( 'type' => 'string', 'default' => '' ),
			'button'  => array( 'type' => 'string', 'default' => '' ),
			'name'    => array( 'type' => 'string', 'default' => 'yes' ),
		),
		'render_callback'       => 'updp_form_html',
	) );
} );

function updp_form_html( $atts ) {
	$atts   = shortcode_atts( array( 'heading' => '', 'text' => '', 'button' => '', 'name' => 'yes' ), $atts, 'newsletter_form' );
	$accent = updp_settings()['accent'];
	$id     = wp_unique_id( 'updp-' );
	$state  = isset( $_GET['updp'] ) ? sanitize_key( wp_unslash( $_GET['updp'] ) ) : '';
	$notes  = array(
		'ok'    => updp_check_inbox_text(),
		'error' => __( 'That did not work. Check your email address and try again.', 'uptouch-dispatch' ),
	);
	wp_enqueue_style( 'updp-form' );
	wp_enqueue_script( 'updp-form' );

	ob_start();
	?>
	<form class="updp-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-endpoint="<?php echo esc_url( rest_url( 'uptouch-dispatch/v1/signup' ) ); ?>" data-error="<?php esc_attr_e( 'Something went wrong. Please try again.', 'uptouch-dispatch' ); ?>" style="--updp-accent:<?php echo esc_attr( $accent ); ?>;--updp-on-accent:<?php echo esc_attr( updp_contrast( $accent ) ); ?>">
		<?php if ( $atts['heading'] ) : ?><h3 class="updp-heading"><?php echo esc_html( $atts['heading'] ); ?></h3><?php endif; ?>
		<?php if ( $atts['text'] ) : ?><p class="updp-text"><?php echo esc_html( $atts['text'] ); ?></p><?php endif; ?>
		<input type="hidden" name="action" value="updp_signup">
		<div class="updp-trap" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
		<div class="updp-fields">
			<?php if ( 'no' !== $atts['name'] ) : ?>
				<div><label for="<?php echo esc_attr( $id ); ?>-n"><?php esc_html_e( 'First name', 'uptouch-dispatch' ); ?></label><input id="<?php echo esc_attr( $id ); ?>-n" type="text" name="first_name" maxlength="60" autocomplete="given-name"></div>
			<?php endif; ?>
			<div><label for="<?php echo esc_attr( $id ); ?>-e"><?php esc_html_e( 'Email address', 'uptouch-dispatch' ); ?></label><input id="<?php echo esc_attr( $id ); ?>-e" type="email" name="email" required autocomplete="email"></div>
			<button type="submit"><?php echo esc_html( $atts['button'] ? $atts['button'] : __( 'Subscribe', 'uptouch-dispatch' ) ); ?></button>
		</div>
		<p class="updp-status" role="status"><?php echo esc_html( $notes[ $state ] ?? '' ); ?></p>
	</form>
	<?php
	// One line, so wpautop cannot insert stray paragraphs into the shortcode output.
	return trim( preg_replace( '/\s*\n\s*/', ' ', ob_get_clean() ) );
}

function updp_check_inbox_text() {
	return __( 'Almost there. Check your inbox in the next few minutes and confirm your subscription.', 'uptouch-dispatch' );
}

/**
 * Whether a signup was posted from a page of another site. Requests that carry neither header
 * are let through, because some browsers and privacy tools remove them.
 */
function updp_is_foreign_request() {
	// WordPress lets "?_method=POST" turn a link or an image address into a REST post.
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		return true;
	}
	$fetch_site = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '' ) ) );
	$origin     = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ?? '' ) ) );
	if ( 'cross-site' === $fetch_site ) {
		return true;
	}
	if ( '' === $origin ) {
		return false;
	}
	if ( 'null' === $origin ) {
		return 'same-origin' !== $fetch_site; // A page with a strict referrer policy sends this.
	}
	$ours = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( admin_url(), PHP_URL_HOST ) );
	return ! in_array( (string) wp_parse_url( $origin, PHP_URL_HOST ), array_map( 'strtolower', array_filter( $ours ) ), true );
}

function updp_foreign_request_text() {
	return __( 'This signup did not come from our own page. Please open the page with the form and try again.', 'uptouch-dispatch' );
}

/*
 * Neither route uses a nonce. Signing up is public and changes nothing until the address owner
 * confirms, and a nonce printed into a cached page would expire and break the form.
 */
add_action( 'rest_api_init', function () {
	register_rest_route( 'uptouch-dispatch/v1', '/signup', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'args'                => array(
			'email'      => array( 'type' => 'string', 'required' => true ),
			'first_name' => array( 'type' => 'string', 'default' => '' ),
			'website'    => array( 'type' => 'string', 'default' => '' ),
			'source'     => array( 'type' => 'string', 'default' => '' ),
		),
		'callback'            => function ( WP_REST_Request $r ) {
			if ( updp_is_foreign_request() ) {
				// "subscribed" tells form.js that this is our answer, so it does not post again.
				return new WP_REST_Response( array( 'subscribed' => false, 'message' => updp_foreign_request_text() ), 403 );
			}
			$res = '' !== $r['website'] ? true : updp_signup( $r['email'], $r['first_name'], $r['source'] );
			return is_wp_error( $res )
				? new WP_REST_Response( array( 'subscribed' => false, 'message' => $res->get_error_message() ), 400 )
				: new WP_REST_Response( array( 'subscribed' => true, 'message' => updp_check_inbox_text() ) );
		},
	) );
} );

/** The same thing for visitors without JavaScript. */
function updp_signup_fallback() {
	if ( updp_is_foreign_request() ) {
		wp_die( esc_html( updp_foreign_request_text() ), '', array( 'response' => 403 ) );
	}
	$in   = array_filter( wp_unslash( $_POST ), 'is_string' ); // phpcs:ignore WordPress.Security.NonceVerification
	$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
	$res  = ! empty( $in['website'] ) ? true : updp_signup( $in['email'] ?? '', $in['first_name'] ?? '', $back );
	wp_safe_redirect( add_query_arg( 'updp', is_wp_error( $res ) ? 'error' : 'ok', $back ) );
	exit;
}
add_action( 'admin_post_nopriv_updp_signup', 'updp_signup_fallback' );
add_action( 'admin_post_updp_signup', 'updp_signup_fallback' );
