<?php
/** Email HTML. */

defined( 'ABSPATH' ) || exit;

/** Black or white, whichever reads better on the given colour. */
function updp_contrast( $hex ) {
	$hex = ltrim( $hex, '#' );
	if ( 3 === strlen( $hex ) ) {
		$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	}
	$lum = 0;
	foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
		$c    = hexdec( substr( $hex, $i * 2, 2 ) ) / 255;
		$lum += $weight * ( $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ) );
	}
	return $lum > 0.179 ? '#000000' : '#ffffff';
}

function updp_button( $url, $label ) {
	$accent = updp_settings()['accent'];
	return sprintf(
		'<a href="%s" style="display:inline-block;background:%s;color:%s;padding:13px 24px;border-radius:6px;text-decoration:none;font-weight:600;">%s</a>',
		esc_url( $url ),
		esc_attr( $accent ),
		esc_attr( updp_contrast( $accent ) ),
		esc_html( $label )
	);
}

/** Block editor content to email-safe HTML: mail apps ignore stylesheets, so every style goes inline. */
function updp_render_content( $content ) {
	$accent = updp_settings()['accent'];
	$html   = wp_kses_post( do_blocks( $content ) );
	$styles = array(
		'P'          => 'margin:0 0 18px;',
		'H1'         => 'margin:28px 0 12px;font-size:28px;line-height:1.25;',
		'H2'         => 'margin:28px 0 12px;font-size:23px;line-height:1.3;',
		'H3'         => 'margin:24px 0 10px;font-size:19px;line-height:1.35;',
		'H4'         => 'margin:20px 0 8px;font-size:16px;line-height:1.4;',
		'UL'         => 'margin:0 0 18px;padding-left:24px;',
		'OL'         => 'margin:0 0 18px;padding-left:24px;',
		'LI'         => 'margin:0 0 8px;',
		'FIGURE'     => 'margin:0 0 20px;',
		'FIGCAPTION' => 'font-size:13px;color:#666666;margin-top:6px;',
		'BLOCKQUOTE' => 'margin:0 0 18px;padding:2px 0 2px 18px;border-left:3px solid ' . $accent . ';',
		'HR'         => 'border:0;border-top:1px solid #dddddd;margin:28px 0;',
		'IMG'        => 'max-width:100%;height:auto;border:0;',
	);

	$p = new WP_HTML_Tag_Processor( $html );
	while ( $p->next_tag() ) {
		$tag   = $p->get_tag();
		$class = ' ' . (string) $p->get_attribute( 'class' ) . ' ';
		$style = $styles[ $tag ] ?? '';

		if ( 'A' === $tag ) {
			$style = false !== strpos( $class, ' wp-block-button__link ' )
				? 'display:inline-block;background:' . $accent . ';color:' . updp_contrast( $accent ) . ';padding:13px 24px;border-radius:6px;text-decoration:none;font-weight:600;'
				: 'color:' . $accent . ';text-decoration:underline;';
		} elseif ( 'DIV' === $tag && false !== strpos( $class, ' wp-block-buttons ' ) ) {
			$style = 'margin:0 0 20px;';
		} elseif ( 'DIV' === $tag && false !== strpos( $class, ' wp-block-button ' ) ) {
			$style = 'display:inline-block;margin:0 10px 10px 0;';
		} elseif ( 'DIV' === $tag && false !== strpos( $class, ' wp-block-spacer ' ) ) {
			$style = (string) $p->get_attribute( 'style' );
		}
		if ( preg_match( '/ has-text-align-(center|right) /', $class, $m ) ) {
			$style .= 'text-align:' . $m[1] . ';';
		}
		if ( false !== strpos( $class, ' aligncenter ' ) || false !== strpos( $class, ' is-content-justification-center ' ) ) {
			$style .= 'text-align:center;';
		}

		if ( $style ) {
			$p->set_attribute( 'style', $style );
		} else {
			$p->remove_attribute( 'style' );
		}
		foreach ( array( 'class', 'srcset', 'sizes', 'loading', 'decoding', 'fetchpriority' ) as $attr ) {
			$p->remove_attribute( $attr );
		}
	}
	return $p->get_updated_html();
}

/**
 * Wrap a body in the branded layout.
 *
 * @param string $footer Trusted HTML.
 */
function updp_layout( $title, $body, $footer, $preview = '' ) {
	$s      = updp_settings();
	$hidden = $preview
		? '<div style="display:none;max-height:0;overflow:hidden;">' . esc_html( $preview ) . str_repeat( '&#847;&zwnj;&nbsp;', 60 ) . '</div>'
		: '';
	$font   = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";

	// Nothing above the content unless there is a logo.
	$header = $s['logo']
		? sprintf( '<tr><td style="padding:28px 32px 0;%scolor:#222222;"><img src="%s" alt="%s" height="40" style="height:40px;width:auto;border:0;"></td></tr>', $font, esc_url( $s['logo'] ), esc_attr( $s['brand'] ) )
		: '';

	return '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $title ) . '</title></head>'
		. '<body style="margin:0;padding:0;background:#f4f4f4;">' . $hidden
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f4;"><tr><td align="center" style="padding:24px 12px;">'
		. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:8px;">'
		. $header
		. '<tr><td style="padding:' . ( $header ? '24px' : '32px' ) . ' 32px 20px;' . $font . 'font-size:16px;line-height:1.6;color:#222222;">' . $body . '</td></tr>'
		. '<tr><td style="padding:20px 32px 28px;border-top:1px solid #eeeeee;' . $font . 'font-size:13px;line-height:1.6;color:#666666;">' . $footer . '</td></tr>'
		. '</table></td></tr></table></body></html>';
}

function updp_newsletter_subject( $post ) {
	return trim( wp_specialchars_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES ) );
}

/** The complete newsletter. $test swaps Resend's per-person placeholders for samples. */
function updp_newsletter_html( $post, $test = false ) {
	$s      = updp_settings();
	$footer = sprintf(
		/* translators: 1: brand name, 2: site address */
		esc_html__( 'You are receiving this because you subscribed to %1$s at %2$s.', 'uptouch-dispatch' ),
		esc_html( $s['brand'] ),
		esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) )
	);
	$footer .= '<br>' . nl2br( esc_html( $s['address'] ) );
	$footer .= '<br><a href="{{{RESEND_UNSUBSCRIBE_URL}}}" style="color:#666666;">' . esc_html__( 'Unsubscribe or change preferences', 'uptouch-dispatch' ) . '</a>';

	$html = updp_layout( updp_newsletter_subject( $post ), updp_render_content( $post->post_content ), $footer, (string) get_post_meta( $post->ID, '_updp_preview', true ) );
	if ( $test ) {
		$html = str_replace( '{{{RESEND_UNSUBSCRIBE_URL}}}', '#', $html );
		$html = preg_replace( '/\{\{\{contact\.[a-z_]+\|([^}]*)\}\}\}/', '$1', $html );
		$html = preg_replace( '/\{\{\{contact\.[a-z_]+\}\}\}/', '', $html );
	}
	return $html;
}
