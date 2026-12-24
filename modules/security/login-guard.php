<?php
/**
 * Login guard: a limit on wrong passwords, and two-step sign-in for the team.
 *
 * ONE FILE, TWO HOMES. The same file, byte for byte, is in Site Tools
 * (modules/security/) and in TM Core (includes/security/). Change it in Site
 * Tools, then copy it over. No site runs both.
 *
 * THE LIMIT
 * Ten wrong passwords for one name, or fifty in all, from one visitor address
 * in 15 minutes. After that even the right password waits. It counts BEFORE the
 * password is checked, in the database, so tries sent all at once still count.
 * It never locks a name for everybody: that would let a stranger lock the owner
 * out. Where Jetpack already does this job (its "protect" module), this stays out of
 * the way.
 *
 * TWO-STEP SIGN-IN
 * Off until a person turns it on for themself (Users > Two-step sign-in, for
 * anyone who can write posts). They must type a working code first, so nobody
 * can turn it on with a phone that is not set up. Ten backup codes, each good once.
 * Every way in goes through WordPress's 'authenticate' step, so this covers
 * wp-login.php, the WooCommerce form, and apps. Application passwords are the
 * exception: they are long, random, and made for programs.
 *
 * LOCKED OUT with no phone and no backup codes? Put this in wp-config.php, sign
 * in, set it up again, and take the line out:
 *     define( 'TM_TWO_STEP_OFF', true );
 *
 * @package TM_Login_Guard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TM_LG_WINDOW  = 15 * MINUTE_IN_SECONDS;
const TM_LG_NAME    = 10; // Wrong tries for one name from one address.
const TM_LG_ADDRESS = 50; // Wrong tries in all from one address.
const TM_LG_CODES   = 10; // Wrong codes for one person.
const TM_LG_COOKIE  = 'tm_two_step';

/* ---------------------------------------------------------------------------
 * COUNTING
 * ------------------------------------------------------------------------ */

/** Visitor address, only ever stored scrambled. An IPv6 home has a whole block, so use the block. */
function tm_lg_address() {
	$ip = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security
	if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
		$bin = (string) inet_pton( $ip );
		if ( ! str_starts_with( $bin, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return bin2hex( substr( $bin, 0, 8 ) );
		}
	}
	return $ip;
}

/** Database names for one counter. Named like a transient, so WordPress clears old ones. */
function tm_lg_names( $what ) {
	$key = 'tm_lg_' . substr( hash_hmac( 'sha256', $what, wp_salt() ), 0, 32 );
	return array( '_transient_' . $key, '_transient_timeout_' . $key );
}

/**
 * Count one try. The database does the adding, so tries that land together all count.
 *
 * @param string $what Counter.
 * @param int    $max  How many are fine.
 * @return bool Whether this one is fine.
 */
function tm_lg_count( $what, $max ) {
	global $wpdb;
	list( $n, $end ) = tm_lg_names( $what );
	$now             = time();
	// phpcs:disable WordPress.DB
	if ( $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value + 0 <= %d", $end, $now ) ) ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $n ) );
	}
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $end, $now + TM_LG_WINDOW ) );
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $n ) );
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $n ) ) <= $max;
	// phpcs:enable
}

/** Forget a counter, or take one try back off it. */
function tm_lg_forget( $what, $one = false ) {
	global $wpdb;
	list( $n, $end ) = tm_lg_names( $what );
	// phpcs:disable WordPress.DB
	if ( $one ) {
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value - 1 WHERE option_name = %s AND option_value + 0 > 0", $n ) );
		return;
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", $n, $end ) );
	// phpcs:enable
}

/* ---------------------------------------------------------------------------
 * THE LIMIT ON WRONG PASSWORDS
 * ------------------------------------------------------------------------ */

/** Is Jetpack already limiting tries here? */
function tm_lg_jetpack() {
	return class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && Jetpack::is_module_active( 'protect' );
}

/** The counters a try belongs to. */
function tm_lg_keys( $name ) {
	return array( 'name|' . strtolower( trim( (string) $name ) ) . '|' . tm_lg_address(), 'all|' . tm_lg_address() );
}

/**
 * Before the password is looked at: count this try and remember the answer.
 *
 * @param WP_User|WP_Error|null $user     Whatever came before.
 * @param string                $name     Typed name.
 * @param string                $password Typed password.
 * @return WP_User|WP_Error|null
 */
function tm_lg_before( $user, $name, $password ) {
	$GLOBALS['tm_lg_stop'] = false;
	$GLOBALS['tm_lg_try']  = false;
	if ( '' !== (string) $name && '' !== (string) $password && ! tm_lg_jetpack() ) {
		list( $one, $all )     = tm_lg_keys( $name );
		$GLOBALS['tm_lg_try']  = true;
		$a                     = tm_lg_count( $one, TM_LG_NAME );
		$b                     = tm_lg_count( $all, TM_LG_ADDRESS );
		$GLOBALS['tm_lg_stop'] = ! $a || ! $b;
	}
	return $user;
}
add_filter( 'authenticate', 'tm_lg_before', 1, 3 );

/** Too many: the same answer whether or not the password was right. */
function tm_lg_after( $user, $name ) {
	if ( ! empty( $GLOBALS['tm_lg_stop'] ) ) {
		return new WP_Error( 'tm_lg_slow', '<strong>Error:</strong> Too many tries. Please wait 15 minutes and try again.' );
	}
	if ( $user instanceof WP_User && ! empty( $GLOBALS['tm_lg_try'] ) ) {
		list( $one, $all ) = tm_lg_keys( $name );
		tm_lg_forget( $one );
		tm_lg_forget( $all, true );
	}
	return $user;
}
add_filter( 'authenticate', 'tm_lg_after', 100, 2 );

/* ---------------------------------------------------------------------------
 * CODES
 * ------------------------------------------------------------------------ */

const TM_LG_B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/** Random letters and digits an authenticator app can read. */
function tm_lg_random( $length ) {
	$out = '';
	for ( $i = 0; $i < $length; $i++ ) {
		$out .= TM_LG_B32[ random_int( 0, 31 ) ];
	}
	return $out;
}

/**
 * The six digits for a moment in time (RFC 6238).
 *
 * @param string $secret Key in base 32.
 * @param int    $step   Which 30 seconds.
 */
function tm_lg_digits( $secret, $step ) {
	$bits = '';
	foreach ( str_split( $secret ) as $c ) {
		$bits .= str_pad( decbin( (int) strpos( TM_LG_B32, $c ) ), 5, '0', STR_PAD_LEFT );
	}
	$key = '';
	foreach ( str_split( substr( $bits, 0, intdiv( strlen( $bits ), 8 ) * 8 ), 8 ) as $b ) {
		$key .= chr( bindec( $b ) );
	}
	$h = hash_hmac( 'sha1', pack( 'J', $step ), $key, true );
	$o = ord( $h[19] ) & 15;
	$n = unpack( 'N', substr( $h, $o, 4 ) )[1] & 0x7fffffff;
	return str_pad( (string) ( $n % 1000000 ), 6, '0', STR_PAD_LEFT );
}

/** Which 30 seconds this code belongs to, one either side allowed for slow clocks. 0 when none. */
function tm_lg_step( $secret, $code ) {
	$now = intdiv( time(), 30 );
	foreach ( array( $now, $now - 1, $now + 1 ) as $step ) {
		if ( hash_equals( tm_lg_digits( $secret, $step ), $code ) ) {
			return $step;
		}
	}
	return 0;
}

/** This person's two-step details, or null when it is off. */
function tm_lg_get( $uid ) {
	if ( defined( 'TM_TWO_STEP_OFF' ) && TM_TWO_STEP_OFF ) {
		return null;
	}
	$d = get_user_meta( $uid, 'tm_two_step', true );
	return is_array( $d ) && ! empty( $d['secret'] ) ? $d : null;
}

/**
 * Check a code from the app, or a backup code, and use it up.
 *
 * @param int    $uid  Person.
 * @param string $code What they typed.
 * @return true|WP_Error
 */
function tm_lg_check( $uid, $code ) {
	global $wpdb;
	if ( ! tm_lg_count( 'code|' . $uid, TM_LG_CODES ) ) {
		return new WP_Error( 'tm_lg_slow', 'Too many wrong codes. Please wait 15 minutes and try again.' );
	}
	$bad = new WP_Error( 'tm_lg_code', 'That code is not right. Codes change every 30 seconds, so try the newest one.' );
	// One at a time, so the same code cannot be used twice at the same moment.
	$lock = 'tm_lg_' . md5( DB_NAME . $wpdb->prefix . $uid );
	$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ); // phpcs:ignore WordPress.DB
	wp_cache_delete( $uid, 'user_meta' );
	$d    = tm_lg_get( $uid );
	$ok   = false;
	$code = strtoupper( (string) preg_replace( '/[\s-]+/', '', (string) $code ) );
	if ( $d && preg_match( '/^\d{6}$/', $code ) ) {
		$step = tm_lg_step( $d['secret'], $code );
		if ( $step > (int) $d['last'] ) { // Each code works once.
			$d['last'] = $step;
			$ok        = true;
		}
	} elseif ( $d && preg_match( '/^[A-Z2-7]{10}$/', $code ) ) {
		$at = array_search( hash( 'sha256', $code ), $d['backup'], true );
		if ( false !== $at ) {
			unset( $d['backup'][ $at ] );
			$d['backup'] = array_values( $d['backup'] );
			$ok          = true;
		}
	}
	if ( $ok ) {
		update_user_meta( $uid, 'tm_two_step', $d );
		tm_lg_forget( 'code|' . $uid );
	}
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB
	return $ok ? true : $bad;
}

/** Ten new backup codes: the ones to show once, and the ones to keep. */
function tm_lg_new_backup() {
	$show = array();
	for ( $i = 0; $i < 10; $i++ ) {
		$show[] = tm_lg_random( 10 );
	}
	return array( $show, array_map( static fn( $c ) => hash( 'sha256', $c ), $show ) );
}

/* ---------------------------------------------------------------------------
 * SIGNING IN
 * ------------------------------------------------------------------------ */

/**
 * The password was right. If this person uses two-step, ask for the code.
 *
 * @param WP_User|WP_Error|null $user     What WordPress decided.
 * @param string                $name     Typed name.
 * @param string                $password Typed password.
 * @return WP_User|WP_Error|null
 */
function tm_lg_second_step( $user, $name, $password ) {
	if ( ! $user instanceof WP_User || ! tm_lg_get( $user->ID ) ) {
		return $user;
	}
	if ( '' === (string) $password || did_action( 'application_password_did_authenticate' ) ) {
		return $user; // Already signed in by cookie, or a program with its own password.
	}
	if ( isset( $GLOBALS['tm_lg_code'] ) ) { // An app sent the code along.
		$ok = tm_lg_check( $user->ID, $GLOBALS['tm_lg_code'] );
		return is_wp_error( $ok ) ? $ok : $user;
	}
	$page = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && ! wp_doing_ajax() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) && ! headers_sent();
	if ( ! $page ) {
		return new WP_Error( 'tm_lg_need', 'This account uses two-step sign-in. Type your password, a space, and then your 6-digit code.' );
	}
	// phpcs:disable WordPress.Security.NonceVerification -- a login form has no session to tie a nonce to.
	$go     = $_REQUEST['redirect_to'] ?? ( $_POST['redirect'] ?? '' );
	$token  = bin2hex( random_bytes( 32 ) );
	$ticket = array(
		'uid'      => $user->ID,
		'remember' => ! empty( $_POST['rememberme'] ),
		'to'       => is_string( $go ) ? esc_url_raw( wp_unslash( $go ) ) : '',
		'pass'     => md5( $user->user_pass ), // A password changed meanwhile ends this.
	);
	// phpcs:enable
	set_transient( 'tm_lg_' . hash( 'sha256', $token ), $ticket, 10 * MINUTE_IN_SECONDS );
	tm_lg_cookie( $token, time() + 10 * MINUTE_IN_SECONDS );
	wp_safe_redirect( site_url( 'wp-login.php?action=tm_two_step', 'login' ) );
	exit;
}
add_filter( 'authenticate', 'tm_lg_second_step', 200, 3 );

/** Set or clear the cookie that remembers the password was right. */
function tm_lg_cookie( $value, $expires ) {
	setcookie( TM_LG_COOKIE, $value, array( 'expires' => $expires, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
}

/** The page that asks for the code. */
function tm_lg_code_page() {
	nocache_headers();
	$token  = isset( $_COOKIE[ TM_LG_COOKIE ] ) && is_string( $_COOKIE[ TM_LG_COOKIE ] ) ? $_COOKIE[ TM_LG_COOKIE ] : ''; // phpcs:ignore WordPress.Security
	$key    = 'tm_lg_' . hash( 'sha256', $token );
	$ticket = '' !== $token ? get_transient( $key ) : false;
	$user   = is_array( $ticket ) ? get_userdata( $ticket['uid'] ) : false;
	if ( ! $user || md5( $user->user_pass ) !== $ticket['pass'] ) {
		tm_lg_cookie( '', 1 );
		wp_safe_redirect( wp_login_url() );
		exit;
	}
	$errors = new WP_Error();
	// phpcs:disable WordPress.Security.NonceVerification -- the cookie above is the proof.
	if ( isset( $_POST['tm_code'] ) && is_string( $_POST['tm_code'] ) ) {
		$ok = tm_lg_check( $user->ID, sanitize_text_field( wp_unslash( $_POST['tm_code'] ) ) );
		// phpcs:enable
		if ( true === $ok ) {
			delete_transient( $key );
			tm_lg_cookie( '', 1 );
			wp_set_auth_cookie( $user->ID, $ticket['remember'] );
			wp_set_current_user( $user->ID );
			do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's hook.
			$to = apply_filters( 'login_redirect', $ticket['to'] ? $ticket['to'] : admin_url(), $ticket['to'], $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's hook.
			wp_safe_redirect( $to ? $to : admin_url() );
			exit;
		}
		$errors = $ok;
	}
	login_header( 'Two-step sign-in', '<p class="message">Open your authenticator app and type the 6-digit code for this site.</p>', $errors );
	?>
	<form method="post" action="<?php echo esc_url( site_url( 'wp-login.php?action=tm_two_step', 'login_post' ) ); ?>">
		<p><label for="tm_code">Code</label>
		<input type="text" name="tm_code" id="tm_code" class="input" size="20" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" maxlength="14" required autofocus></p>
		<p style="margin-bottom:16px">No phone? Type one of your backup codes instead.</p>
		<p class="submit"><button class="button button-primary button-large">Sign in</button></p>
	</form>
	<p id="nav"><a href="<?php echo esc_url( wp_login_url() ); ?>">Start over</a></p>
	<?php
	login_footer( 'tm_code' );
	exit;
}
add_action( 'login_form_tm_two_step', 'tm_lg_code_page' );

/**
 * For an app's own sign-in: the password box holds the password, a space, and
 * the code. Only looked at when the password alone did not work.
 *
 * @param string $name     Typed name.
 * @param string $password Typed password, maybe with a code after it.
 * @return WP_User|WP_Error
 */
function tm_lg_app_sign_in( $name, $password ) {
	if ( preg_match( '/^(.+)\s(\d{6}|[A-Za-z2-7]{10})$/s', $password, $m ) ) {
		$user = get_user_by( 'login', $name );
		$user = $user ? $user : get_user_by( 'email', $name );
		if ( $user && tm_lg_get( $user->ID ) ) {
			$GLOBALS['tm_lg_code'] = $m[2];
			$password              = $m[1];
		}
	}
	$out = wp_authenticate( $name, $password );
	unset( $GLOBALS['tm_lg_code'] );
	return $out;
}

/* ---------------------------------------------------------------------------
 * TURNING IT ON AND OFF
 * ------------------------------------------------------------------------ */

add_action(
	'admin_menu',
	static function () {
		// Under Users for administrators, under Profile for everyone else.
		add_submenu_page( current_user_can( 'list_users' ) ? 'users.php' : 'profile.php', 'Two-step sign-in', 'Two-step sign-in', 'edit_posts', 'tm-two-step', 'tm_lg_page' );
	}
);

/** Ask the owner to turn it on, on the Dashboard only. */
function tm_lg_notice() {
	$uid = get_current_user_id();
	if ( 'dashboard' !== get_current_screen()->id || ! current_user_can( 'manage_options' ) || tm_lg_get( $uid ) || ( defined( 'TM_TWO_STEP_OFF' ) && TM_TWO_STEP_OFF ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p><strong>Protect this site:</strong> your account opens with only a password. <a href="' . esc_url( tm_lg_url() ) . '">Turn on two-step sign-in</a>. It takes about two minutes.</p></div>';
}
add_action( 'admin_notices', 'tm_lg_notice' );

/** The settings page's address. */
function tm_lg_url() {
	return admin_url( ( current_user_can( 'list_users' ) ? 'users.php' : 'profile.php' ) . '?page=tm-two-step' );
}

/** What the buttons on the page do. */
function tm_lg_save() {
	$uid = get_current_user_id();
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_die( 'You cannot do that.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'tm_two_step' );
	$do   = sanitize_key( $_POST['do'] ?? '' );
	$code = sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) );
	$said = array( 'error', 'Nothing changed.' );
	$on   = (bool) tm_lg_get( $uid );
	if ( 'on' === $do && ! $on ) {
		$secret = (string) get_transient( 'tm_lg_new_' . $uid );
		$code   = (string) preg_replace( '/\s+/', '', $code );
		$step   = '' !== $secret && preg_match( '/^\d{6}$/', $code ) && tm_lg_count( 'code|' . $uid, TM_LG_CODES ) ? tm_lg_step( $secret, $code ) : 0;
		if ( $step ) {
			list( $show, $keep ) = tm_lg_new_backup();
			update_user_meta( $uid, 'tm_two_step', array( 'secret' => $secret, 'last' => $step, 'backup' => $keep, 'at' => time() ) );
			delete_transient( 'tm_lg_new_' . $uid );
			tm_lg_forget( 'code|' . $uid );
			wp_destroy_other_sessions(); // Any other open sign-in was made with only a password.
			$said = array( 'success', 'Two-step sign-in is on. Save your backup codes now.', $show );
		} else {
			$said = array( 'error', 'That code did not match, so nothing was turned on. Check that your phone sets its time by itself, then try the newest code.' );
		}
	} elseif ( $on && in_array( $do, array( 'off', 'codes' ), true ) ) {
		$ok = tm_lg_check( $uid, $code );
		if ( is_wp_error( $ok ) ) {
			$said = array( 'error', $ok->get_error_message() );
		} elseif ( 'off' === $do ) {
			delete_user_meta( $uid, 'tm_two_step' );
			$said = array( 'success', 'Two-step sign-in is off. Your account opens with only a password.' );
		} else {
			list( $show, $keep ) = tm_lg_new_backup();
			$d                   = tm_lg_get( $uid );
			$d['backup']         = $keep;
			update_user_meta( $uid, 'tm_two_step', $d );
			$said = array( 'success', 'Here are your new backup codes. The old ones no longer work.', $show );
		}
	}
	set_transient( 'tm_lg_said_' . $uid, $said, 5 * MINUTE_IN_SECONDS );
	wp_safe_redirect( tm_lg_url() );
	exit;
}
add_action( 'admin_post_tm_two_step', 'tm_lg_save' );

/** One small form with a code box. */
function tm_lg_form( $do, $label, $class = 'button-primary' ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tm_two_step"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
	wp_nonce_field( 'tm_two_step', '_wpnonce', false );
	echo '<p><label>Code from your app<br><input type="text" name="code" class="regular-text" style="width:12em" autocomplete="one-time-code" maxlength="14" required></label> <button class="button ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></p></form>';
}

/** Users > Two-step sign-in. */
function tm_lg_page() {
	$uid  = get_current_user_id();
	$user = wp_get_current_user();
	$said = get_transient( 'tm_lg_said_' . $uid );
	delete_transient( 'tm_lg_said_' . $uid );
	$d = tm_lg_get( $uid );
	echo '<div class="wrap" style="max-width:720px"><h1>Two-step sign-in</h1>';
	if ( is_array( $said ) ) {
		echo '<div class="notice notice-' . esc_attr( $said[0] ) . ' inline"><p><strong>' . esc_html( $said[1] ) . '</strong></p>';
		if ( ! empty( $said[2] ) ) {
			echo '<p>Each one signs you in once if you do not have your phone. Keep them somewhere safe that is not your phone. They are only shown this once.</p><p><code style="display:inline-block;font-size:16px;line-height:1.9;padding:10px 16px">' . implode( '<br>', array_map( static fn( $c ) => esc_html( substr( $c, 0, 5 ) . ' ' . substr( $c, 5 ) ), $said[2] ) ) . '</code></p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		}
		echo '</div>';
	}
	if ( defined( 'TM_TWO_STEP_OFF' ) && TM_TWO_STEP_OFF ) {
		echo '<p>Two-step sign-in is switched off for the whole site by TM_TWO_STEP_OFF in wp-config.php. Take that line out to use it.</p></div>';
		return;
	}
	if ( $d ) {
		$n = count( $d['backup'] );
		echo '<p><strong>It is on for your account</strong>, since ' . esc_html( wp_date( 'F j, Y', $d['at'] ) ) . '. Signing in takes your password and a code from your phone. You have ' . (int) $n . ' backup ' . ( 1 === $n ? 'code' : 'codes' ) . ' left.</p><h2>Get new backup codes</h2>';
		tm_lg_form( 'codes', 'Make 10 new codes', '' );
		echo '<h2>New phone, or turning it off</h2><p>To move to a new phone, turn it off here and then set it up again.</p>';
		tm_lg_form( 'off', 'Turn it off', '' );
		echo '</div>';
		return;
	}
	$secret = (string) get_transient( 'tm_lg_new_' . $uid );
	if ( 32 !== strlen( $secret ) ) {
		$secret = tm_lg_random( 32 );
	}
	set_transient( 'tm_lg_new_' . $uid, $secret, HOUR_IN_SECONDS );
	$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$link = 'otpauth://totp/' . rawurlencode( $site ) . ':' . rawurlencode( $user->user_login ) . '?secret=' . $secret . '&issuer=' . rawurlencode( $site );
	$qr   = tm_lg_qr( $link );
	echo '<p>With this on, a stolen password is not enough to get into your account. You also need a code from your phone.</p><ol style="font-size:14px"><li>Install an authenticator app if you do not have one, such as Google Authenticator or Microsoft Authenticator.</li><li>In the app, add an account and scan this square' . ( $qr ? '' : ' or type the key' ) . '.</li><li>Type the 6-digit code the app shows.</li></ol>';
	echo $qr; // phpcs:ignore WordPress.Security.EscapeOutput -- our own drawing.
	echo '<p>Can’t scan it? Type this key into the app instead:<br><code style="font-size:15px">' . esc_html( implode( ' ', str_split( $secret, 4 ) ) ) . '</code></p>';
	tm_lg_form( 'on', 'Turn on two-step sign-in' );
	echo '</div>';
}

/* ---------------------------------------------------------------------------
 * THE SQUARE TO SCAN
 *
 * Drawn here so the key never goes to somebody else's website. Always the same
 * kind of QR code: version 6, low error correction, mask 0, up to 134 letters.
 * ------------------------------------------------------------------------ */

/** Error correction for one block of 68, as 18 more numbers. */
function tm_lg_qr_check( $data ) {
	static $exp = array(), $log = array();
	if ( ! $exp ) {
		$x = 1;
		for ( $i = 0; $i < 255; $i++ ) {
			$exp[ $i ] = $x;
			$log[ $x ] = $i;
			$x       <<= 1;
			$x         = $x & 256 ? $x ^ 0x11d : $x;
		}
	}
	$mul = static fn( $a, $b ) => $a && $b ? $exp[ ( $log[ $a ] + $log[ $b ] ) % 255 ] : 0;
	$gen = array( 1 );
	for ( $i = 0; $i < 18; $i++ ) {
		$next = array_fill( 0, count( $gen ) + 1, 0 );
		foreach ( $gen as $j => $g ) {
			$next[ $j ]     ^= $g;
			$next[ $j + 1 ] ^= $mul( $g, $exp[ $i ] );
		}
		$gen = $next;
	}
	$rest = array_merge( $data, array_fill( 0, 18, 0 ) );
	for ( $i = 0; $i < 68; $i++ ) {
		$f = $rest[ $i ];
		foreach ( $gen as $j => $g ) {
			$rest[ $i + $j ] ^= $mul( $g, $f );
		}
	}
	return array_slice( $rest, 68 );
}

/** The drawing, or '' when the text is too long. */
function tm_lg_qr( $text ) {
	$len = strlen( $text );
	if ( $len > 134 ) {
		return '';
	}
	$bits = '0100' . sprintf( '%08b', $len );
	foreach ( str_split( $text ) as $c ) {
		$bits .= sprintf( '%08b', ord( $c ) );
	}
	$bits  = str_pad( $bits . '0000', 8 * (int) ceil( ( strlen( $bits ) + 4 ) / 8 ), '0' );
	$bytes = array_map( 'bindec', str_split( $bits, 8 ) );
	for ( $i = 0; count( $bytes ) < 136; $i++ ) {
		$bytes[] = $i % 2 ? 17 : 236;
	}
	$bytes = array_slice( $bytes, 0, 136 );
	$a     = array_slice( $bytes, 0, 68 );
	$b     = array_slice( $bytes, 68 );
	$ea    = tm_lg_qr_check( $a );
	$eb    = tm_lg_qr_check( $b );
	$all   = '';
	for ( $i = 0; $i < 68; $i++ ) {
		$all .= sprintf( '%08b%08b', $a[ $i ], $b[ $i ] );
	}
	for ( $i = 0; $i < 18; $i++ ) {
		$all .= sprintf( '%08b%08b', $ea[ $i ], $eb[ $i ] );
	}
	$all .= '0000000';

	$m = array_fill( 0, 41, array_fill( 0, 41, null ) );
	foreach ( array( array( 0, 0 ), array( 0, 34 ), array( 34, 0 ) ) as list( $r, $c ) ) { // The three corners.
		for ( $y = -1; $y < 8; $y++ ) {
			for ( $x = -1; $x < 8; $x++ ) {
				if ( isset( $m[ $r + $y ] ) && $c + $x >= 0 && $c + $x < 41 ) {
					$d                         = max( abs( $y - 3 ), abs( $x - 3 ) );
					$m[ $r + $y ][ $c + $x ] = 3 === $d || $d < 2 ? 1 : 0;
				}
			}
		}
	}
	for ( $y = -2; $y < 3; $y++ ) { // The small square.
		for ( $x = -2; $x < 3; $x++ ) {
			$m[ 34 + $y ][ 34 + $x ] = 1 === max( abs( $y ), abs( $x ) ) ? 0 : 1;
		}
	}
	for ( $i = 8; $i < 33; $i++ ) {
		$m[6][ $i ] = 1 - $i % 2;
		$m[ $i ][6] = 1 - $i % 2;
	}
	$f = '111011111000100'; // Low correction, mask 0.
	for ( $i = 0; $i < 15; $i++ ) {
		$v = (int) $f[ $i ];
		$m[8][ $i < 6 ? $i : ( $i < 8 ? $i + 1 : 26 + $i ) ] = $v;
		$m[ $i < 7 ? 40 - $i : ( $i < 9 ? 15 - $i : 14 - $i ) ][8] = $v;
	}
	$m[8][33] = (int) $f[7];
	$m[33][8] = 1;
	$n        = 0;
	for ( $right = 40, $up = true; $right > 0; $right -= 2, $up = ! $up ) {
		$right = 6 === $right ? 5 : $right;
		for ( $k = 0; $k < 41; $k++ ) {
			$y = $up ? 40 - $k : $k;
			foreach ( array( $right, $right - 1 ) as $x ) {
				if ( null === $m[ $y ][ $x ] ) {
					$m[ $y ][ $x ] = (int) $all[ $n++ ] ^ ( ( $y + $x ) % 2 ? 0 : 1 );
				}
			}
		}
	}
	$path = '';
	foreach ( $m as $y => $row ) {
		foreach ( $row as $x => $v ) {
			$path .= $v ? 'M' . ( $x + 4 ) . ' ' . ( $y + 4 ) . 'h1v1h-1z' : '';
		}
	}
	return '<svg xmlns="http://www.w3.org/2000/svg" width="245" height="245" viewBox="0 0 49 49" shape-rendering="crispEdges" role="img" aria-label="Code to scan with your authenticator app"><path fill="#fff" d="M0 0h49v49H0z"/><path d="' . $path . '"/></svg>';
}
