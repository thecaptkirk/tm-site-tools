<?php
/**
 * Forms: one contact form that never loses a message, with the house spam guard.
 *
 *     [tm_form]
 *     [tm_form topics="Custom cake, Catering, Something else" button="Ask us" phone="no"]
 *
 * EVERY MESSAGE IS SAVED FIRST, then emailed. If the site's email fails, the
 * message is still under Your Business > Messages, marked "email did not go out".
 *
 * SPAM GUARD (house rule: flag, never block a possible customer)
 *   - Honeypot "phone_number_2": people never see it, bots fill it in.
 *   - reCAPTCHA v3, when the site has keys (Settings > Site Tools). Loaded only
 *     once someone starts typing, so it costs page speed nothing.
 *   - More than 5 messages in 10 minutes from one visitor.
 *   Caught messages go to the Spam list, not the bin, and are not emailed.
 *   "Not spam" moves one back and sends the email. If Google is down or its
 *   script is blocked, the message still goes through unless it contains a link.
 *
 * CACHED PAGES: no nonce, because a page cached for a day would carry a dead
 * one and turn real customers away. Nothing here acts on a signed-in user's
 * behalf, so there is nothing for a forged request to gain.
 *
 * @package TM_Site_Tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TMST_MSG_TYPE = 'tmst_message';

/**
 * Where messages are kept. Not public, not in search, no wp-admin list of its own.
 */
function tmst_forms_register() {
	register_post_type(
		TMST_MSG_TYPE,
		array(
			'label'           => 'Messages',
			'public'          => false,
			'show_ui'         => false,
			'show_in_rest'    => false,
			'can_export'      => true,
			'supports'        => array( 'title', 'editor' ),
			'capability_type' => 'post',
		)
	);
	wp_register_style( 'tmst-form', TMST_URL . 'modules/forms/form.css', array(), TMST_VERSION );
	wp_register_script( 'tmst-form', TMST_URL . 'modules/forms/form.js', array(), TMST_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
}
add_action( 'init', 'tmst_forms_register' );

/**
 * Fields on Settings > Site Tools.
 *
 * @param array $fields Fields so far.
 * @return array
 */
function tmst_forms_fields( $fields ) {
	$fields['form_to']          = array(
		'label'  => 'Send form messages to',
		'help'   => 'Leave empty to use the email in Business info.',
		'module' => 'forms',
	);
	$fields['recaptcha_site']   = array(
		'label'  => 'reCAPTCHA v3 site key',
		'help'   => 'From google.com/recaptcha/admin. Each client site needs its own pair.',
		'module' => 'forms',
	);
	$fields['recaptcha_secret'] = array(
		'label'  => 'reCAPTCHA v3 secret key',
		'help'   => 'Without both keys the form still works, with the honeypot only.',
		'module' => 'forms',
	);
	return $fields;
}
add_filter( 'tmst_settings_fields', 'tmst_forms_fields' );

/**
 * The address messages go to.
 *
 * @return string
 */
function tmst_forms_recipient() {
	foreach ( array( tmst_setting( 'form_to' ), tmst_business()['email'], get_option( 'admin_email' ) ) as $to ) {
		if ( is_email( $to ) ) {
			return $to;
		}
	}
	return '';
}

/* ---------------------------------------------------------------------------
 * THE FORM
 * ------------------------------------------------------------------------ */

/**
 * [tm_form]
 *
 * @param array|string $atts Attributes.
 * @return string
 */
function tmst_form_shortcode( $atts ) {
	static $n = 0;
	++$n;
	$a = shortcode_atts(
		array(
			'button' => 'Send message',
			'phone'  => 'yes',
			'topics' => '',
			'thanks' => 'Thank you. We got your message and will get back to you soon.',
		),
		$atts,
		'tm_form'
	);

	wp_enqueue_style( 'tmst-form' );
	wp_enqueue_script( 'tmst-form' );

	$id     = 'tmst-form-' . $n;
	$topics = array_filter( array_map( 'trim', explode( ',', $a['topics'] ) ) );
	$key    = tmst_setting( 'recaptcha_secret' ) ? tmst_setting( 'recaptcha_site' ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, for visitors without JavaScript.
	$sent = isset( $_GET['tmst_sent'] ) ? sanitize_key( wp_unslash( $_GET['tmst_sent'] ) ) : '';

	ob_start();
	?>
	<div class="tmst-form-wrap" id="<?php echo esc_attr( $id ); ?>">
	<form class="tmst-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-rest="<?php echo esc_url( rest_url( 'tm-site-tools/v1/form' ) ); ?>" data-key="<?php echo esc_attr( $key ); ?>" data-thanks="<?php echo esc_attr( $a['thanks'] ); ?>">
		<input type="hidden" name="action" value="tmst_form">
		<input type="hidden" name="page" value="<?php echo esc_attr( (string) get_queried_object_id() ); ?>">
		<input type="hidden" name="recaptcha" value="">
		<p class="tmst-field"><label for="<?php echo esc_attr( $id ); ?>-name">Your name</label>
			<input type="text" id="<?php echo esc_attr( $id ); ?>-name" name="your_name" autocomplete="name" maxlength="100" required></p>
		<p class="tmst-field"><label for="<?php echo esc_attr( $id ); ?>-email">Email</label>
			<input type="email" id="<?php echo esc_attr( $id ); ?>-email" name="your_email" autocomplete="email" maxlength="150" required></p>
		<?php if ( 'no' !== strtolower( $a['phone'] ) ) : ?>
			<p class="tmst-field"><label for="<?php echo esc_attr( $id ); ?>-phone">Phone <span class="tmst-opt">(optional)</span></label>
				<input type="tel" id="<?php echo esc_attr( $id ); ?>-phone" name="your_phone" autocomplete="tel" maxlength="40"></p>
		<?php endif; ?>
		<?php if ( $topics ) : ?>
			<p class="tmst-field"><label for="<?php echo esc_attr( $id ); ?>-topic">What is this about?</label>
				<select id="<?php echo esc_attr( $id ); ?>-topic" name="topic">
				<?php foreach ( $topics as $t ) : ?>
					<option><?php echo esc_html( $t ); ?></option>
				<?php endforeach; ?>
				</select></p>
		<?php endif; ?>
		<p class="tmst-field"><label for="<?php echo esc_attr( $id ); ?>-msg">How can we help?</label>
			<textarea id="<?php echo esc_attr( $id ); ?>-msg" name="message" rows="5" maxlength="5000" required></textarea></p>
		<p class="tmst-hp" aria-hidden="true"><label>Phone number 2 <input type="text" name="phone_number_2" tabindex="-1" autocomplete="off"></label></p>
		<p class="tmst-field"><button type="submit" class="wp-element-button tmst-submit"><?php echo esc_html( $a['button'] ); ?></button></p>
		<p class="tmst-status" role="status"><?php echo 'error' === $sent ? 'Please fill in your name, a working email address, and a message.' : ''; ?></p>
	</form>
	<?php if ( 'yes' === $sent ) : ?>
		<p class="tmst-thanks"><?php echo esc_html( $a['thanks'] ); ?></p>
	<?php endif; ?>
	</div>
	<?php
	// One line, so wpautop cannot scatter <p> and <br> tags through the form.
	return trim( preg_replace( '/>\s+</', '><', (string) ob_get_clean() ) );
}
add_shortcode( 'tm_form', 'tmst_form_shortcode' );

/* ---------------------------------------------------------------------------
 * RECEIVING A MESSAGE
 * ------------------------------------------------------------------------ */

/**
 * The normal path: form.js posts here.
 */
function tmst_forms_routes() {
	register_rest_route(
		'tm-site-tools/v1',
		'/form',
		array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true', // A public contact form.
			'callback'            => static function ( WP_REST_Request $r ) {
				$res = tmst_forms_receive( $r->get_body_params() );
				return new WP_REST_Response( $res, $res['status'] );
			},
		)
	);
}
add_action( 'rest_api_init', 'tmst_forms_routes' );

/**
 * The fallback without JavaScript: a normal post, then back to the page.
 */
function tmst_forms_post() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see CACHED PAGES in the file header.
	$res  = tmst_forms_receive( wp_unslash( $_POST ) );
	$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
	wp_safe_redirect( add_query_arg( 'tmst_sent', $res['ok'] ? 'yes' : 'error', $back ) . '#tmst-form-1' );
	exit;
}
add_action( 'admin_post_tmst_form', 'tmst_forms_post' );
add_action( 'admin_post_nopriv_tmst_form', 'tmst_forms_post' );

/**
 * Check, save, and email one message.
 *
 * @param array $in Unslashed fields.
 * @return array{ok:bool, status:int, message:string}
 */
function tmst_forms_receive( $in ) {
	$get = static function ( $k ) use ( $in ) {
		return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? (string) $in[ $k ] : '';
	};
	$m   = array(
		'name'    => mb_substr( sanitize_text_field( $get( 'your_name' ) ), 0, 100 ),
		'email'   => sanitize_email( $get( 'your_email' ) ),
		'phone'   => mb_substr( sanitize_text_field( $get( 'your_phone' ) ), 0, 40 ),
		'topic'   => mb_substr( sanitize_text_field( $get( 'topic' ) ), 0, 100 ),
		'message' => mb_substr( sanitize_textarea_field( $get( 'message' ) ), 0, 5000 ),
		'page'    => absint( $get( 'page' ) ),
	);
	if ( '' === $m['name'] || ! is_email( $m['email'] ) || '' === $m['message'] ) {
		return array( 'ok' => false, 'status' => 400, 'message' => 'Please fill in your name, a working email address, and a message.' );
	}

	// Count per visitor. Only a hash is kept, for ten minutes.
	$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$key   = 'tmst_form_' . substr( wp_hash( $ip ), 0, 20 );
	$count = (int) get_transient( $key ) + 1;
	set_transient( $key, $count, 10 * MINUTE_IN_SECONDS );
	if ( $count > 20 ) {
		return array( 'ok' => false, 'status' => 429, 'message' => 'That is a lot of messages at once. Please try again in a few minutes.' );
	}

	$why = '';
	if ( '' !== trim( $get( 'phone_number_2' ) ) ) {
		$why = 'Filled in the hidden field';
	} elseif ( $count > 5 ) {
		$why = 'Many messages in a few minutes';
	} else {
		$why = tmst_forms_recaptcha( $get( 'recaptcha' ), $ip, $m['message'] );
	}

	$id = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => TMST_MSG_TYPE,
				'post_status'  => 'private',
				'post_title'   => $m['name'],
				'post_content' => $m['message'],
				'meta_input'   => array(
					'_tmst_from' => $m,
					'_tmst_spam' => $why,
					'_tmst_mail' => '',
				),
			)
		)
	);

	$mailed = $why ? false : tmst_forms_email( $m );
	if ( $id && ! is_wp_error( $id ) ) {
		update_post_meta( $id, '_tmst_mail', $why ? 'held' : ( $mailed ? 'sent' : 'failed' ) );
	} elseif ( ! $mailed && ! $why ) {
		// Neither saved nor sent: the one case where the visitor must hear about it.
		return array( 'ok' => false, 'status' => 500, 'message' => 'Something went wrong and your message was not sent. Please email or call us instead.' );
	}

	// Spam gets the same answer, so a bot learns nothing.
	return array( 'ok' => true, 'status' => 200, 'message' => '' );
}

/**
 * Ask Google about this visitor.
 *
 * @param string $token   Token from the page, or ''.
 * @param string $ip      Visitor address.
 * @param string $message Message text.
 * @return string Why it looks like spam, or '' when it is fine.
 */
function tmst_forms_recaptcha( $token, $ip, $message ) {
	$secret = tmst_setting( 'recaptcha_secret' );
	if ( ! $secret || ! tmst_setting( 'recaptcha_site' ) ) {
		return '';
	}
	// No answer from Google is not proof of anything, so only a link tips it over.
	$unsure = preg_match( '#https?://|www\.#i', $message ) ? 'Could not check with Google, and the message has a link' : '';
	if ( '' === $token ) {
		return $unsure;
	}
	$res  = wp_remote_post(
		'https://www.google.com/recaptcha/api/siteverify',
		array(
			'timeout' => 5,
			'body'    => array(
				'secret'   => $secret,
				'response' => $token,
				'remoteip' => $ip,
			),
		)
	);
	$body = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
	if ( ! is_array( $body ) || empty( $body['success'] ) || ! isset( $body['score'] ) ) {
		return $unsure;
	}
	return (float) $body['score'] < 0.5 ? 'Google scored it ' . $body['score'] . ' out of 1' : '';
}

/**
 * Email one message to the business. Replies go to the person who wrote.
 *
 * @param array $m Message.
 * @return bool
 */
function tmst_forms_email( $m ) {
	$to = tmst_forms_recipient();
	if ( ! $to ) {
		return false;
	}
	$biz  = tmst_business()['name'];
	$rows = array(
		'Name'  => esc_html( $m['name'] ),
		'Email' => '<a href="mailto:' . esc_attr( $m['email'] ) . '">' . esc_html( $m['email'] ) . '</a>',
		'Phone' => esc_html( tmst_phone_label( $m['phone'] ) ),
		'About' => esc_html( $m['topic'] ),
		'Page'  => $m['page'] ? esc_html( get_the_title( $m['page'] ) ) : '',
	);
	$html = '';
	foreach ( array_filter( $rows ) as $label => $value ) {
		$html .= '<tr><td style="padding:6px 16px 6px 0;color:#5b6475;vertical-align:top">' . $label . '</td><td style="padding:6px 0">' . $value . '</td></tr>';
	}
	$body = '<!doctype html><html><body style="margin:0;background:#f2f4f8;padding:24px 12px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#1b2333">'
		. '<table role="presentation" width="100%" style="max-width:600px;margin:0 auto;background:#fff;border-radius:12px" cellpadding="0" cellspacing="0"><tr><td style="padding:28px">'
		. '<p style="margin:0 0 4px;color:#5b6475;font-size:14px">' . esc_html( $biz ) . '</p>'
		. '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3">New message from ' . esc_html( $m['name'] ) . '</h1>'
		. '<p style="margin:0 0 20px;padding:16px;background:#f2f4f8;border-radius:8px">' . nl2br( esc_html( $m['message'] ) ) . '</p>'
		. '<table role="presentation" cellpadding="0" cellspacing="0" style="font-size:15px">' . $html . '</table>'
		. '<p style="margin:20px 0 0;color:#5b6475;font-size:14px">Reply to this email to answer ' . esc_html( $m['name'] ) . '. A copy is saved on your website under Your Business, Messages.</p>'
		. '</td></tr></table></body></html>';

	// Names cannot carry line breaks past sanitize_text_field; quotes and brackets go too.
	$who = trim( preg_replace( '/["<>,;:\\\\]/', '', $m['name'] ) );
	return (bool) wp_mail(
		$to,
		wp_specialchars_decode( 'Website message: ' . $m['name'] . ( $m['topic'] ? ', ' . $m['topic'] : '' ), ENT_QUOTES ),
		$body,
		array(
			'Content-Type: text/html; charset=UTF-8',
			'Reply-To: ' . $who . ' <' . $m['email'] . '>',
		)
	);
}

/* ---------------------------------------------------------------------------
 * YOUR BUSINESS > MESSAGES
 * ------------------------------------------------------------------------ */

/**
 * Add the screen.
 */
function tmst_messages_menu() {
	add_submenu_page( 'tmst-business', 'Messages', 'Messages', TMST_CAP, 'tmst-messages', 'tmst_messages_render' );
}
add_action( 'admin_menu', 'tmst_messages_menu', 15 );

/**
 * One page of messages.
 *
 * @param bool $spam Spam list or the normal one.
 * @param int  $page Page number.
 * @return WP_Query
 */
function tmst_messages_query( $spam, $page = 1 ) {
	return new WP_Query(
		array(
			'post_type'      => TMST_MSG_TYPE,
			'post_status'    => 'private',
			'posts_per_page' => 20,
			'paged'          => max( 1, $page ),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- small table, admin only.
				array(
					'key'     => '_tmst_spam',
					'value'   => '',
					'compare' => $spam ? '!=' : '=',
				),
			),
		)
	);
}

/**
 * Draw the screen.
 */
function tmst_messages_render() {
	if ( ! current_user_can( TMST_CAP ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- choosing what to show.
	$spam = isset( $_GET['box'] ) && 'spam' === $_GET['box'];
	$page = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
	$done = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : '';
	// phpcs:enable
	$q     = tmst_messages_query( $spam, $page );
	$other = tmst_messages_query( ! $spam )->found_posts;
	$url   = admin_url( 'admin.php?page=tmst-messages' );
	$words = array(
		'deleted' => 'Message deleted.',
		'sent'    => 'Done. The message was emailed to ' . tmst_forms_recipient() . '.',
		'failed'  => 'The email did not go out. The message is still saved here.',
	);
	?>
	<div class="wrap">
		<h1>Messages</h1>
		<?php if ( isset( $words[ $done ] ) ) : ?>
			<div class="notice notice-<?php echo 'failed' === $done ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html( $words[ $done ] ); ?></p></div>
		<?php endif; ?>
		<p>Everything people send through your website. Each one is also emailed to <strong><?php echo esc_html( tmst_forms_recipient() ); ?></strong>.</p>
		<ul class="subsubsub">
			<li><a href="<?php echo esc_url( $url ); ?>" <?php echo $spam ? '' : 'class="current"'; ?>>Messages <span class="count">(<?php echo (int) ( $spam ? $other : $q->found_posts ); ?>)</span></a> |</li>
			<li><a href="<?php echo esc_url( $url . '&box=spam' ); ?>" <?php echo $spam ? 'class="current"' : ''; ?>>Spam <span class="count">(<?php echo (int) ( $spam ? $q->found_posts : $other ); ?>)</span></a></li>
		</ul>
		<br class="clear">
		<?php if ( ! $q->posts ) : ?>
			<p><?php echo $spam ? 'No spam. Nice and quiet.' : 'No messages yet. They will show up here as soon as someone writes.'; ?></p>
		<?php endif; ?>
		<?php foreach ( $q->posts as $p ) : ?>
			<?php
			$m    = (array) get_post_meta( $p->ID, '_tmst_from', true );
			$mail = (string) get_post_meta( $p->ID, '_tmst_mail', true );
			$why  = (string) get_post_meta( $p->ID, '_tmst_spam', true );
			?>
			<div class="card" style="max-width:760px;margin-top:12px">
				<p style="margin-top:0"><strong style="font-size:15px"><?php echo esc_html( $p->post_title ); ?></strong>
					<?php echo ! empty( $m['topic'] ) ? ' about ' . esc_html( $m['topic'] ) : ''; ?>
					<span style="color:#646970"> on <?php echo esc_html( get_the_date( 'F j, Y', $p ) . ' at ' . get_the_date( 'g:i A', $p ) ); ?></span></p>
				<p><?php echo nl2br( esc_html( $p->post_content ) ); ?></p>
				<p><a href="mailto:<?php echo esc_attr( $m['email'] ?? '' ); ?>"><?php echo esc_html( $m['email'] ?? '' ); ?></a>
					<?php echo ! empty( $m['phone'] ) ? ' or ' . esc_html( tmst_phone_label( $m['phone'] ) ) : ''; ?></p>
				<?php if ( $why ) : ?>
					<p style="color:#646970">Why it is here: <?php echo esc_html( $why ); ?>.</p>
				<?php elseif ( 'failed' === $mail ) : ?>
					<p style="color:#b32d2e">The email did not go out for this one, so this is the only copy.</p>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:8px;display:flex;align-items:center;gap:8px">
					<input type="hidden" name="action" value="tmst_message">
					<input type="hidden" name="id" value="<?php echo (int) $p->ID; ?>">
					<?php wp_nonce_field( 'tmst_message_' . $p->ID ); ?>
					<a class="button button-primary" href="mailto:<?php echo esc_attr( $m['email'] ?? '' ); ?>">Reply</a>
					<?php if ( $why || 'failed' === $mail ) : ?>
						<button class="button" name="do" value="send"><?php echo $why ? 'Not spam' : 'Email it again'; ?></button>
					<?php endif; ?>
					<button class="button-link button-link-delete" name="do" value="delete" style="margin-left:8px;vertical-align:middle" onclick="return confirm('Delete this message for good?')">Delete</button>
				</form>
			</div>
		<?php endforeach; ?>
		<?php
		$links = paginate_links(
			array(
				'base'    => add_query_arg( 'paged', '%#%', $spam ? $url . '&box=spam' : $url ),
				'format'  => '',
				'current' => max( 1, $page ),
				'total'   => $q->max_num_pages,
			)
		);
		echo $links ? '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>' : '';
		?>
	</div>
	<?php
}

/**
 * Not spam, Email it again, and Delete.
 */
function tmst_message_action() {
	$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	if ( ! current_user_can( TMST_CAP ) || TMST_MSG_TYPE !== get_post_type( $id ) ) {
		wp_die( 'Not allowed.', 403 );
	}
	check_admin_referer( 'tmst_message_' . $id );

	$box = get_post_meta( $id, '_tmst_spam', true ) ? '&box=spam' : '';
	if ( isset( $_POST['do'] ) && 'delete' === $_POST['do'] ) {
		wp_delete_post( $id, true );
		$done = 'deleted';
	} else {
		$ok = tmst_forms_email( (array) get_post_meta( $id, '_tmst_from', true ) );
		update_post_meta( $id, '_tmst_spam', '' );
		update_post_meta( $id, '_tmst_mail', $ok ? 'sent' : 'failed' );
		$done = $ok ? 'sent' : 'failed';
	}
	wp_safe_redirect( admin_url( 'admin.php?page=tmst-messages' . $box . '&done=' . $done ) );
	exit;
}
add_action( 'admin_post_tmst_message', 'tmst_message_action' );
