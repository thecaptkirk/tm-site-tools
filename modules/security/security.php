<?php
/**
 * Security: the protection every client site gets, with nothing to switch on.
 *
 * WHAT IT DOES
 * 1. Usernames: the public user lists (REST, sitemap, link previews, feeds) and
 *    the login screen's "that username does not exist" hint are gone.
 * 2. Author pages go to the homepage. They print a login-adjacent name, and on
 *    a site with accounts they would print customers' first names too.
 * 3. xmlrpc.php is refused. It is an old way in that bots use to guess
 *    passwords. Jetpack's own signed calls still work where Jetpack is active.
 * 4. Security headers on every page WordPress makes.
 * 5. The PHP and WordPress versions are not announced.
 * 6. Wrong passwords are limited, and the team can use two-step sign-in
 *    (login-guard.php).
 *
 * WHY PHP AND NOT .htaccess
 * A bad line in .htaccess takes the whole site down, and hosting that is not
 * Apache ignores the file. The trade: a page served straight from a page cache,
 * and plain files like pictures, do not get the headers. On a site with a page
 * cache, check them after setup (see README).
 *
 * HEADERS ARE DEFAULTS. They are set as this file loads, so any page that sends
 * its own stricter one later (a private account area, say) still wins.
 *
 * FOR ONE SITE: that site's own plugin can use these filters.
 *   tmst_author_pages      return true to keep author pages (a blog with writers)
 *   tmst_security_headers  change or remove a header
 *
 * @package TM_Site_Tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/login-guard.php';

/* ---------------------------------------------------------------------------
 * HEADERS
 * ------------------------------------------------------------------------ */

/**
 * The headers every page starts with.
 *
 * @return array<string, string>
 */
function tmst_security_headers() {
	$headers = array(
		'X-Content-Type-Options' => 'nosniff',
		'X-Frame-Options'        => 'SAMEORIGIN',
		'Referrer-Policy'        => 'strict-origin-when-cross-origin',
		'Permissions-Policy'     => 'geolocation=(), microphone=(), camera=()',
	);
	if ( is_ssl() ) {
		// One year, this address only: subdomains are left alone.
		$headers['Strict-Transport-Security'] = 'max-age=31536000';
	}
	return $headers;
}

/** Send them, and stop announcing the PHP version. */
function tmst_send_security_headers() {
	if ( headers_sent() ) {
		return;
	}
	header_remove( 'X-Powered-By' );
	foreach ( tmst_security_headers() as $name => $value ) {
		header( $name . ': ' . $value );
	}
}
tmst_send_security_headers();

/** The site's own plugin may load after this one, so its changes are applied here. */
function tmst_filter_security_headers() {
	if ( headers_sent() || ! has_filter( 'tmst_security_headers' ) ) {
		return;
	}
	$was = tmst_security_headers();
	$now = (array) apply_filters( 'tmst_security_headers', $was );
	foreach ( array_diff_key( $was, $now ) as $name => $value ) {
		header_remove( $name );
	}
	foreach ( $now as $name => $value ) {
		header( $name . ': ' . $value );
	}
}
add_action( 'plugins_loaded', 'tmst_filter_security_headers', 99 );

/** WordPress's embed cards are made to be framed by other sites. */
function tmst_embed_can_be_framed() {
	if ( is_embed() && ! headers_sent() ) {
		header_remove( 'X-Frame-Options' );
	}
}
add_action( 'template_redirect', 'tmst_embed_can_be_framed' );

/* ---------------------------------------------------------------------------
 * XML-RPC
 * ------------------------------------------------------------------------ */

/** Refuse xmlrpc.php before WordPress does any work for it. */
function tmst_block_xmlrpc() {
	if ( ! defined( 'XMLRPC_REQUEST' ) || ! XMLRPC_REQUEST ) {
		return;
	}
	// Jetpack drops WordPress's own methods on these calls and checks a signature.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( isset( $_GET['for'] ) && 'jetpack' === $_GET['for'] && class_exists( '\Automattic\Jetpack\Connection\Manager' ) ) {
		return;
	}
	status_header( 403 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo 'Not available.';
	exit;
}
add_action( 'plugins_loaded', 'tmst_block_xmlrpc', 0 );
add_filter( 'xmlrpc_enabled', '__return_false' );

/**
 * Stop pointing at xmlrpc.php.
 *
 * @param array $headers Headers WordPress is about to send.
 * @return array
 */
function tmst_no_pingback_header( $headers ) {
	unset( $headers['X-Pingback'] );
	return $headers;
}
add_filter( 'wp_headers', 'tmst_no_pingback_header' );
remove_action( 'wp_head', 'rsd_link' );

/* ---------------------------------------------------------------------------
 * USERNAMES
 * ------------------------------------------------------------------------ */

/**
 * Hide the user list in the REST API from everyone who cannot write posts,
 * signed-in customers included. /users/me stays: it only shows you yourself.
 *
 * @param array $endpoints Routes.
 * @return array
 */
function tmst_hide_rest_users( $endpoints ) {
	if ( current_user_can( 'edit_posts' ) ) {
		return $endpoints;
	}
	foreach ( array_keys( $endpoints ) as $route ) {
		if ( 0 === stripos( $route, '/wp/v2/users' ) && '/wp/v2/users/me' !== $route ) {
			unset( $endpoints[ $route ] );
		}
	}
	return $endpoints;
}
add_filter( 'rest_endpoints', 'tmst_hide_rest_users' );

/**
 * Drop the users list from WordPress's own sitemap.
 *
 * @param WP_Sitemaps_Provider|false $provider Provider.
 * @param string                     $name     Provider name.
 * @return WP_Sitemaps_Provider|false
 */
function tmst_sitemap_no_users( $provider, $name ) {
	return 'users' === $name ? false : $provider;
}
add_filter( 'wp_sitemaps_add_provider', 'tmst_sitemap_no_users', 10, 2 );

/**
 * Link previews name the site, not the person.
 *
 * @param array $data oEmbed answer.
 * @return array
 */
function tmst_oembed_no_author( $data ) {
	$data['author_name'] = get_bloginfo( 'name' );
	$data['author_url']  = home_url( '/' );
	return $data;
}
add_filter( 'oembed_response_data', 'tmst_oembed_no_author', 20 );

/**
 * So do feeds.
 *
 * @param string $name Author's display name.
 * @return string
 */
function tmst_feed_no_author( $name ) {
	return is_feed() && ! tmst_author_pages_on() ? get_bloginfo( 'name' ) : $name;
}
add_filter( 'the_author', 'tmst_feed_no_author' );

/**
 * One answer for a wrong username and a wrong password, so the login screen
 * cannot be used to find out which usernames exist.
 *
 * @param WP_User|WP_Error|null $user What WordPress decided.
 * @return WP_User|WP_Error|null
 */
function tmst_same_login_error( $user ) {
	if ( is_wp_error( $user ) && array_intersect( array( 'invalid_username', 'invalid_email', 'incorrect_password' ), $user->get_error_codes() ) ) {
		return new WP_Error(
			'incorrect_password',
			'<strong>Error:</strong> That username or password is not right. <a href="' . esc_url( wp_lostpassword_url() ) . '">Lost your password?</a>'
		);
	}
	return $user;
}
add_filter( 'authenticate', 'tmst_same_login_error', 99 );

/**
 * The "Lost your password?" screen gives the same answer whether or not the
 * account exists: check your email.
 *
 * @param WP_Error      $errors What went wrong so far.
 * @param WP_User|false $user   The account, if there is one.
 * @return WP_Error
 */
function tmst_same_lost_password_answer( $errors, $user ) {
	// WordPress adds one of its two "no account" errors after this filter, so go by the missing account.
	if ( ! $user && did_action( 'login_init' ) && ! in_array( 'empty_username', $errors->get_error_codes(), true ) ) {
		wp_safe_redirect( site_url( 'wp-login.php?checkemail=confirm', 'login' ) );
		exit;
	}
	return $errors;
}
add_filter( 'lostpassword_errors', 'tmst_same_lost_password_answer', 99, 2 );

/* ---------------------------------------------------------------------------
 * AUTHOR PAGES
 * ------------------------------------------------------------------------ */

/** Does this site keep author pages? Off unless the site's own plugin says so. */
function tmst_author_pages_on() {
	return (bool) apply_filters( 'tmst_author_pages', false );
}

/**
 * Send every author address home, whether or not that person exists, so the
 * answer never tells. Runs before WordPress would redirect ?author=1 to the
 * address with the name in it.
 */
function tmst_no_author_pages() {
	if ( tmst_author_pages_on() ) {
		return;
	}
	if ( is_author() || get_query_var( 'author' ) || get_query_var( 'author_name' ) ) {
		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}
}
add_action( 'template_redirect', 'tmst_no_author_pages', 0 );

/**
 * Links to author pages, which carry the name, go home too.
 *
 * @param string $link Address.
 * @return string
 */
function tmst_no_author_link( $link ) {
	return tmst_author_pages_on() ? $link : home_url( '/' );
}
add_filter( 'author_link', 'tmst_no_author_link' );

/* ---------------------------------------------------------------------------
 * VERSIONS
 * ------------------------------------------------------------------------ */

remove_action( 'wp_head', 'wp_generator' );
add_filter( 'the_generator', '__return_empty_string' );

/**
 * WordPress puts its version on its own files (?ver=7.2). Swap it for a code
 * that still changes with every update, so browsers still fetch new files.
 *
 * @param string $src File address.
 * @return string
 */
function tmst_hide_wp_version( $src ) {
	$version = get_bloginfo( 'version' );
	if ( ! is_string( $src ) || ! str_contains( $src, 'ver=' . $version ) ) {
		return $src;
	}
	return preg_replace( '/([?&]ver=)' . preg_quote( $version, '/' ) . '(?=$|[&#])/', '${1}' . substr( wp_hash( $version ), 0, 8 ), $src );
}
add_filter( 'script_loader_src', 'tmst_hide_wp_version', 99 );
add_filter( 'style_loader_src', 'tmst_hide_wp_version', 99 );
add_filter( 'script_module_loader_src', 'tmst_hide_wp_version', 99 );

/**
 * Remove WordPress's readme.html, a help page that nothing uses. Each WordPress
 * update puts it back, so this looks again after one and on dashboard visits.
 */
function tmst_remove_readme() {
	$file = ABSPATH . 'readme.html';
	if ( is_file( $file ) && is_writable( $file ) && str_contains( (string) file_get_contents( $file, false, null, 0, 2000 ), 'WordPress' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		wp_delete_file( $file );
	}
}
add_action( 'admin_init', 'tmst_remove_readme' );
add_action( '_core_updated_successfully', 'tmst_remove_readme', 10, 0 );
