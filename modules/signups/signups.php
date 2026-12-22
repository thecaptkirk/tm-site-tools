<?php
/**
 * Email sign-ups: a small form that builds the client's mailing list.
 *
 *     [tm_signup]
 *     [tm_signup button="Sign me up" name="optional" list="Homepage"
 *                thanks="You are on the list." gift="/checklist.pdf" gift_label="Get the checklist"
 *                consent="One email a month. Unsubscribe any time."]
 *     name = yes (default), optional, or no.
 *
 * EVERY PERSON IS SAVED HERE FIRST (Your Business > Sign-ups), then sent to the
 * connected service if there is one (connect.php). A service that is down, or a
 * client who changes services, never costs them their list.
 *
 * The exact words people agreed to are saved with each sign-up, with the date
 * and page. This plugin never sends marketing email itself: that needs
 * unsubscribe handling and good delivery, which is what the services are for.
 *
 * Spam guard and cached pages: same rules as the Forms module.
 *
 * @package TM_Site_Tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TMST_SIGNUP_TYPE = 'tmst_signup';

require_once __DIR__ . '/connect.php';
if ( is_admin() ) {
	require_once __DIR__ . '/screen.php';
}

/**
 * Where people are kept. Not public, not in search or the REST API.
 */
function tmst_signups_register() {
	register_post_type(
		TMST_SIGNUP_TYPE,
		array(
			'label'           => 'Sign-ups',
			'public'          => false,
			'show_ui'         => false,
			'show_in_rest'    => false,
			'can_export'      => true,
			'supports'        => array( 'title' ),
			'capability_type' => 'post',
		)
	);
}
add_action( 'init', 'tmst_signups_register' );

/* ---------------------------------------------------------------------------
 * THE FORM
 * ------------------------------------------------------------------------ */

/**
 * [tm_signup]
 *
 * @param array|string $atts Attributes.
 * @return string
 */
function tmst_signup_shortcode( $atts ) {
	static $n = 0;
	++$n;
	$a = shortcode_atts(
		array(
			'button'     => 'Sign me up',
			'name'       => 'yes',
			'list'       => '',
			'thanks'     => 'Thank you. You are on the list.',
			'gift'       => '',
			'gift_label' => 'Download it now',
			'consent'    => 'We will send you email updates. You can unsubscribe any time.',
		),
		$atts,
		'tm_signup'
	);

	wp_enqueue_style( 'tmst-form' );
	wp_enqueue_script( 'tmst-form' );

	$id      = 'tmst-signup-' . $n;
	$name    = strtolower( $a['name'] );
	$gift    = esc_url( $a['gift'], array( 'http', 'https' ) );
	$privacy = get_privacy_policy_url();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, for visitors without JavaScript.
	$sent = isset( $_GET['tmst_signup'] ) ? sanitize_key( wp_unslash( $_GET['tmst_signup'] ) ) : '';

	ob_start();
	?>
	<div class="tmst-form-wrap" id="<?php echo esc_attr( $id ); ?>">
	<?php if ( 'yes' === $sent ) : ?>
		<p class="tmst-thanks" role="status"><?php echo esc_html( $a['thanks'] ); ?>
			<?php if ( $gift ) : ?>
				<br><a class="wp-element-button tmst-gift" href="<?php echo $gift; // phpcs:ignore WordPress.Security.EscapeOutput -- esc_url above. ?>"><?php echo esc_html( $a['gift_label'] ); ?></a>
			<?php endif; ?></p>
	<?php else : ?>
	<form class="tmst-form tmst-signup" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-rest="<?php echo esc_url( rest_url( 'tm-site-tools/v1/signup' ) ); ?>" data-key="<?php echo esc_attr( tmst_recaptcha_site_key() ); ?>" data-thanks="<?php echo esc_attr( $a['thanks'] ); ?>" data-gift="<?php echo $gift; // phpcs:ignore WordPress.Security.EscapeOutput -- esc_url above. ?>" data-gift-label="<?php echo esc_attr( $a['gift_label'] ); ?>">
		<input type="hidden" name="action" value="tmst_signup">
		<input type="hidden" name="page" value="<?php echo esc_attr( (string) get_queried_object_id() ); ?>">
		<input type="hidden" name="list" value="<?php echo esc_attr( $a['list'] ); ?>">
		<input type="hidden" name="consent" value="<?php echo esc_attr( $a['consent'] ); ?>">
		<input type="hidden" name="recaptcha" value="">
		<?php if ( 'no' !== $name ) : ?>
			<p class="tmst-field"><label for="<?php echo esc_attr( $id ); ?>-name">First name<?php echo 'optional' === $name ? ' <span class="tmst-opt">(optional)</span>' : ''; ?></label>
				<input type="text" id="<?php echo esc_attr( $id ); ?>-name" name="your_name" autocomplete="given-name" maxlength="100"<?php echo 'optional' === $name ? '' : ' required'; ?>></p>
		<?php endif; ?>
		<p class="tmst-field"><label for="<?php echo esc_attr( $id ); ?>-email">Email</label>
			<input type="email" id="<?php echo esc_attr( $id ); ?>-email" name="your_email" autocomplete="email" maxlength="150" required></p>
		<p class="tmst-hp" aria-hidden="true"><label>Phone number 2 <input type="text" name="phone_number_2" tabindex="-1" autocomplete="off"></label></p>
		<p class="tmst-go"><button type="submit" class="wp-element-button tmst-submit"><?php echo esc_html( $a['button'] ); ?></button></p>
		<p class="tmst-consent"><?php echo esc_html( $a['consent'] ); ?><?php echo $privacy ? ' <a href="' . esc_url( $privacy ) . '">Privacy policy</a>' : ''; ?></p>
		<?php echo tmst_recaptcha_line(); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed HTML. ?>
		<p class="tmst-status" role="status"><?php echo 'error' === $sent ? 'Please enter a working email address.' : ''; ?></p>
	</form>
	<?php endif; ?>
	</div>
	<?php
	// One line, so wpautop cannot scatter <p> and <br> tags through the form.
	return trim( preg_replace( '/>\s+</', '><', (string) ob_get_clean() ) );
}
add_shortcode( 'tm_signup', 'tmst_signup_shortcode' );

/* ---------------------------------------------------------------------------
 * RECEIVING A SIGN-UP
 * ------------------------------------------------------------------------ */

/**
 * The normal path: form.js posts here.
 */
function tmst_signups_routes() {
	register_rest_route(
		'tm-site-tools/v1',
		'/signup',
		array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true', // A public sign-up form.
			'callback'            => static function ( WP_REST_Request $r ) {
				$res = tmst_signups_receive( $r->get_body_params() );
				return new WP_REST_Response( $res, $res['status'] );
			},
		)
	);
}
add_action( 'rest_api_init', 'tmst_signups_routes' );

/**
 * The fallback without JavaScript.
 */
function tmst_signups_post() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- pages are cached, see forms.php.
	$res  = tmst_signups_receive( wp_unslash( $_POST ) );
	$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
	wp_safe_redirect( add_query_arg( 'tmst_signup', $res['ok'] ? 'yes' : 'error', $back ) . '#tmst-signup-1' );
	exit;
}
add_action( 'admin_post_tmst_signup', 'tmst_signups_post' );
add_action( 'admin_post_nopriv_tmst_signup', 'tmst_signups_post' );

/**
 * One person by email address.
 *
 * @param string $email Address.
 * @return int Post ID or 0.
 */
function tmst_signups_find( $email ) {
	$ids = get_posts(
		array(
			'post_type'      => TMST_SIGNUP_TYPE,
			'post_status'    => 'private',
			'name'           => md5( strtolower( $email ) ),
			'fields'         => 'ids',
			'posts_per_page' => 1,
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

/**
 * Check, save, and pass on one sign-up.
 *
 * Someone already on the list gets the same answer as someone new, so the form
 * never tells a stranger who is on it.
 *
 * @param array $in Unslashed fields.
 * @return array{ok:bool, status:int, message:string}
 */
function tmst_signups_receive( $in ) {
	$get     = static function ( $k, $max ) use ( $in ) {
		return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? trim( mb_substr( sanitize_text_field( (string) $in[ $k ] ), 0, $max ) ) : '';
	};
	$email   = strtolower( sanitize_email( $get( 'your_email', 150 ) ) );
	$name    = $get( 'your_name', 100 );
	$done    = array( 'ok' => true, 'status' => 200, 'message' => '' );
	if ( ! is_email( $email ) ) {
		return array( 'ok' => false, 'status' => 400, 'message' => 'Please enter a working email address.' );
	}

	$count = tmst_visitor_count( 'signup' );
	if ( $count > 20 ) {
		return array( 'ok' => false, 'status' => 429, 'message' => 'That is a lot of sign-ups at once. Please try again in a few minutes.' );
	}
	if ( '' !== $get( 'phone_number_2', 50 ) ) {
		$why = 'Filled in the hidden field';
	} elseif ( $count > 5 ) {
		$why = 'Many sign-ups in a few minutes';
	} elseif ( preg_match( '#https?:|www\.|\.[a-z]{2,}/#i', $name ) ) {
		$why = 'A web address in the name';
	} else {
		$why = tmst_recaptcha_check( $get( 'recaptcha', 4000 ), $name, true );
	}

	$id = tmst_signups_find( $email );
	if ( $id ) {
		if ( $why ) {
			return $done; // A flagged repeat changes nothing about a real person.
		}
		if ( '' === (string) get_post_meta( $id, '_tmst_name', true ) && '' !== $name ) {
			update_post_meta( $id, '_tmst_name', wp_slash( $name ) );
		}
		update_post_meta( $id, '_tmst_spam', '' );
	} else {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => TMST_SIGNUP_TYPE,
					'post_status' => 'private',
					'post_title'  => $email,
					'post_name'   => md5( $email ),
					'meta_input'  => array(
						'_tmst_name'    => $name,
						'_tmst_list'    => $get( 'list', 100 ),
						'_tmst_page'    => absint( $get( 'page', 20 ) ),
						'_tmst_consent' => $get( 'consent', 300 ),
						'_tmst_spam'    => $why,
						'_tmst_sync'    => '',
					),
				)
			)
		);
		if ( ! $id || is_wp_error( $id ) ) {
			return array( 'ok' => false, 'status' => 500, 'message' => 'Something went wrong and we could not add you. Please try again.' );
		}
	}

	if ( ! $why ) {
		tmst_signups_send( $id, true );
	}
	return $done;
}

/* ---------------------------------------------------------------------------
 * PRIVACY REQUESTS (Tools > Export and Erase Personal Data)
 * ------------------------------------------------------------------------ */

add_filter(
	'wp_privacy_personal_data_exporters',
	static function ( $all ) {
		$all['tmst-signups'] = array(
			'exporter_friendly_name' => 'Email sign-ups',
			'callback'               => static function ( $email ) {
				$id   = tmst_signups_find( $email );
				$data = array();
				if ( $id ) {
					$data[] = array(
						'group_id'    => 'tmst-signups',
						'group_label' => 'Email sign-ups',
						'item_id'     => 'signup-' . $id,
						'data'        => array(
							array( 'name' => 'Email', 'value' => get_post_field( 'post_title', $id ) ),
							array( 'name' => 'Name', 'value' => get_post_meta( $id, '_tmst_name', true ) ),
							array( 'name' => 'Signed up', 'value' => get_the_date( 'F j, Y', $id ) ),
							array( 'name' => 'Agreed to', 'value' => get_post_meta( $id, '_tmst_consent', true ) ),
						),
					);
				}
				return array( 'data' => $data, 'done' => true );
			},
		);
		return $all;
	}
);

add_filter(
	'wp_privacy_personal_data_erasers',
	static function ( $all ) {
		$all['tmst-signups'] = array(
			'eraser_friendly_name' => 'Email sign-ups',
			'callback'             => static function ( $email ) {
				$id   = tmst_signups_find( $email );
				$gone = $id ? (bool) wp_delete_post( $id, true ) : false;
				$also = $gone && tmst_signups_conn() ? array( 'Also remove this person in ' . tmst_signups_services()[ tmst_signups_conn()['service'] ]['label'] . '.' ) : array();
				return array( 'items_removed' => $gone, 'items_retained' => false, 'messages' => $also, 'done' => true );
			},
		);
		return $all;
	}
);
