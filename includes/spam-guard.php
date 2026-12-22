<?php
/**
 * The spam checks every public form shares: visitor counting and reCAPTCHA v3.
 * The reCAPTCHA keys live here so Forms and Email sign-ups use one pair.
 *
 * @package TM_Site_Tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The key fields, only on sites with a form.
 *
 * @param array $fields Fields so far.
 * @return array
 */
function tmst_guard_fields( $fields ) {
	if ( ! tmst_module_on( 'forms' ) && ! tmst_module_on( 'signups' ) ) {
		return $fields;
	}
	$fields['recaptcha_site']   = array(
		'label'  => 'reCAPTCHA v3 site key',
		'help'   => 'From google.com/recaptcha/admin. Each client site needs its own pair.',
		'module' => 'forms',
	);
	$fields['recaptcha_secret'] = array(
		'label'  => 'reCAPTCHA v3 secret key',
		'help'   => 'Without both keys the forms still work, with the honeypot only.',
		'module' => 'forms',
	);
	return $fields;
}
add_filter( 'tmst_settings_fields', 'tmst_guard_fields', 20 );

/**
 * The style and script for every Site Tools form.
 */
function tmst_guard_assets() {
	wp_register_style( 'tmst-form', TMST_URL . 'modules/forms/form.css', array(), TMST_VERSION );
	wp_register_script( 'tmst-form', TMST_URL . 'modules/forms/form.js', array(), TMST_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
}
add_action( 'init', 'tmst_guard_assets' );

/**
 * The site key for the page, or '' when reCAPTCHA is not fully set up.
 *
 * @return string
 */
function tmst_recaptcha_site_key() {
	return tmst_setting( 'recaptcha_secret' ) ? tmst_setting( 'recaptcha_site' ) : '';
}

/**
 * This visitor's address.
 *
 * @return string
 */
function tmst_visitor_ip() {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/**
 * How many times this visitor used a form in the last ten minutes, this one
 * included. Only a hash of the address is kept.
 *
 * @param string $form Short form name.
 * @return int
 */
function tmst_visitor_count( $form ) {
	$key   = 'tmst_' . $form . '_' . substr( wp_hash( tmst_visitor_ip() ), 0, 20 );
	$count = (int) get_transient( $key ) + 1;
	set_transient( $key, $count, 10 * MINUTE_IN_SECONDS );
	return $count;
}

/**
 * Ask Google about this visitor.
 *
 * $strict is for mailing lists: a sign-up that skipped the check, or that Google
 * turned down, goes to Spam. The contact form stays lenient, because a real
 * customer with a script blocker must still get through. Google being down, or a
 * wrong secret key, never counts against anybody.
 *
 * @param string $token  Token from the page, or ''.
 * @param string $text   What they wrote.
 * @param bool   $strict No passing without Google's approval.
 * @return string Why it looks like spam, or '' when it is fine.
 */
function tmst_recaptcha_check( $token, $text, $strict = false ) {
	$secret = tmst_setting( 'recaptcha_secret' );
	if ( ! $secret || ! tmst_setting( 'recaptcha_site' ) ) {
		return '';
	}
	// No answer from Google is not proof of anything, so only a link tips it over.
	$unsure = preg_match( '#https?://|www\.#i', $text ) ? 'Could not check with Google, and the message has a link' : '';
	if ( '' === $token ) {
		return $strict ? 'Skipped the reCAPTCHA check' : $unsure;
	}
	$res  = wp_remote_post(
		'https://www.google.com/recaptcha/api/siteverify',
		array(
			'timeout' => 5,
			'body'    => array(
				'secret'   => $secret,
				'response' => $token,
				'remoteip' => tmst_visitor_ip(),
			),
		)
	);
	$body = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
	if ( ! is_array( $body ) || ! isset( $body['success'] ) ) {
		return $unsure;
	}
	$bad_key = (bool) array_intersect( array( 'invalid-input-secret', 'missing-input-secret', 'invalid-keys' ), (array) ( $body['error-codes'] ?? array() ) );
	if ( $bad_key !== (bool) get_option( 'tmst_recaptcha_bad' ) ) {
		update_option( 'tmst_recaptcha_bad', $bad_key ? '1' : '' );
	}
	if ( ! $body['success'] || ! isset( $body['score'] ) ) {
		return $strict && ! $bad_key ? 'Google turned down the reCAPTCHA check' : $unsure;
	}
	return (float) $body['score'] < 0.5 ? 'Google scored it ' . $body['score'] . ' out of 1' : '';
}

/**
 * The line under a protected form. Google asks for this wording when its corner
 * badge is hidden, which form.css does.
 *
 * @return string HTML, or '' when reCAPTCHA is not set up.
 */
function tmst_recaptcha_line() {
	return tmst_recaptcha_site_key() ? '<p class="tmst-consent tmst-guard">Protected by reCAPTCHA. The Google <a href="https://policies.google.com/privacy">Privacy Policy</a> and <a href="https://policies.google.com/terms">Terms of Service</a> apply.</p>' : '';
}

/**
 * How the protection is doing, for the administrator.
 *
 * @return string
 */
function tmst_recaptcha_state() {
	if ( ! tmst_recaptcha_site_key() ) {
		return 'reCAPTCHA is not set up. Add both keys in Settings > Site Tools.';
	}
	return get_option( 'tmst_recaptcha_bad' ) ? 'Google does not accept the reCAPTCHA secret key. Check it in Settings > Site Tools.' : 'reCAPTCHA is on.';
}
