<?php
/**
 * Passing sign-ups to an email service.
 *
 * ADDING A SERVICE: one entry in tmst_signups_services(), one case in
 * tmst_signups_lists() (if it has lists), and one in tmst_signups_push().
 *
 * PEOPLE WHO UNSUBSCRIBED stay unsubscribed. Only the person filling in the
 * form again ($fresh) asks the service to add them back, and "Send everyone"
 * never does.
 *
 * FAILURES are kept with the person and tried again by themselves, up to five
 * times, then wait for "Send now" on the Sign-ups screen.
 *
 * API docs: developers.mailerlite.com, developers.kit.com, mailchimp.com/developer
 *
 * @package TM_Site_Tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TMST_SIGNUP_TRIES = 5;

/**
 * What can be connected.
 *
 * @return array<string, array{label:string, pick?:string, key:string, help:string, list:string, need_list:bool}>
 */
function tmst_signups_services() {
	return array(
		'mailerlite' => array(
			'label'     => 'MailerLite',
			'key'       => 'API token',
			'help'      => 'In MailerLite: Integrations, then API, then Generate new token.',
			'list'      => 'Group',
			'need_list' => false,
		),
		'kit'        => array(
			'label'     => 'Kit',
			'key'       => 'V4 API key',
			'help'      => 'In Kit: Settings, then Developer, then Add a new key under V4 keys.',
			'list'      => 'Form',
			'need_list' => false,
		),
		'mailchimp'  => array(
			'label'     => 'Mailchimp',
			'key'       => 'API key',
			'help'      => 'In Mailchimp: Profile, then Extras, then API keys, then Create a key.',
			'list'      => 'Audience',
			'need_list' => true,
		),
		'webhook'    => array(
			'label'     => 'your webhook',
			'pick'      => 'Something else (webhook)',
			'key'       => 'Webhook address',
			'help'      => 'A web address starting with https:// from Zapier, Make, or another service. Each sign-up is sent there as it happens.',
			'list'      => '',
			'need_list' => false,
		),
	);
}

/**
 * The saved connection, or null.
 *
 * @return array{service:string, key:string, list:string, lists:array<string,string>}|null
 */
function tmst_signups_conn() {
	$c = get_option( 'tmst_signup_conn', array() );
	return is_array( $c ) && ! empty( $c['key'] ) && isset( tmst_signups_services()[ $c['service'] ?? '' ] ) ? $c : null;
}

/**
 * Is the connection ready to take people?
 *
 * @return bool
 */
function tmst_signups_ready() {
	$c = tmst_signups_conn();
	return $c && ( '' !== $c['list'] || ! tmst_signups_services()[ $c['service'] ]['need_list'] );
}

/**
 * One call to a service.
 *
 * @param array      $c      Connection.
 * @param string     $method GET, POST, PUT, or PATCH.
 * @param string     $path   Path after the service's base address.
 * @param array|null $body   JSON body.
 * @return array{code:int, body:array, error:string}
 */
function tmst_signups_call( $c, $method, $path, $body = null ) {
	$headers = array( 'Accept' => 'application/json', 'Content-Type' => 'application/json' );
	if ( 'mailerlite' === $c['service'] ) {
		$base                     = 'https://connect.mailerlite.com/api';
		$headers['Authorization'] = 'Bearer ' . $c['key'];
	} elseif ( 'kit' === $c['service'] ) {
		$base                     = 'https://api.kit.com/v4';
		$headers['X-Kit-Api-Key'] = $c['key'];
	} else {
		// Mailchimp keys end in the server they belong to: "...-us19".
		$base                     = 'https://' . ( preg_match( '/-([a-z]{2,4}\d{1,3})$/', $c['key'], $m ) ? $m[1] . '.' : '' ) . 'api.mailchimp.com/3.0';
		$headers['Authorization'] = 'Bearer ' . $c['key'];
	}
	$res = wp_remote_request(
		$base . $path,
		array(
			'method'  => $method,
			'timeout' => 6,
			'headers' => $headers,
			'body'    => null === $body ? null : wp_json_encode( $body ),
		)
	);
	if ( is_wp_error( $res ) ) {
		return array( 'code' => 0, 'body' => array(), 'error' => 'No answer from the service.' );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$json = json_decode( wp_remote_retrieve_body( $res ), true );
	$json = is_array( $json ) ? $json : array();
	$err  = '';
	if ( $code < 200 || $code > 299 ) {
		if ( 401 === $code || 403 === $code ) {
			$err = 'The service did not accept the key.';
		} elseif ( 429 === $code ) {
			$err = 'The service asked us to slow down.';
		} else {
			$said = $json['detail'] ?? $json['message'] ?? ( is_array( $json['errors'] ?? null ) ? reset( $json['errors'] ) : '' );
			$err  = is_string( $said ) && '' !== $said ? mb_substr( sanitize_text_field( $said ), 0, 200 ) : 'The service answered with error ' . $code . '.';
		}
	}
	return array( 'code' => $code, 'body' => $json, 'error' => $err );
}

/**
 * The lists in the account. Doubles as the check that the key works.
 *
 * @param array $c Connection.
 * @return array{lists:array<string,string>, error:string}
 */
function tmst_signups_lists( $c ) {
	$where = array(
		'mailerlite' => array( '/groups?limit=1000', 'data' ),
		'kit'        => array( '/forms?per_page=1000', 'forms' ),
		'mailchimp'  => array( '/lists?count=1000&fields=lists.id,lists.name', 'lists' ),
	);
	if ( ! isset( $where[ $c['service'] ] ) ) {
		return array( 'lists' => array(), 'error' => '' );
	}
	$r     = tmst_signups_call( $c, 'GET', $where[ $c['service'] ][0] );
	$lists = array();
	foreach ( (array) ( $r['body'][ $where[ $c['service'] ][1] ] ?? array() ) as $l ) {
		if ( isset( $l['id'], $l['name'] ) ) {
			$lists[ (string) $l['id'] ] = sanitize_text_field( $l['name'] );
		}
	}
	return array( 'lists' => $lists, 'error' => $r['error'] );
}

/**
 * Add one person at the service.
 *
 * @param array $c     Connection.
 * @param array $p     email, name, list, page, consent, date.
 * @param bool  $fresh They just filled in the form themselves.
 * @return string '' when it worked, else what went wrong.
 */
function tmst_signups_push( $c, $p, $fresh ) {
	switch ( $c['service'] ) {
		case 'mailerlite':
			$body = array( 'email' => $p['email'] );
			if ( '' !== $p['name'] ) {
				$body['fields'] = array( 'name' => $p['name'] );
			}
			if ( '' !== $c['list'] ) {
				$body['groups'] = array( $c['list'] );
			}
			if ( $fresh ) {
				$body['resubscribe'] = true;
			}
			return tmst_signups_call( $c, 'POST', '/subscribers', $body )['error'];

		case 'kit':
			$body = array( 'email_address' => $p['email'] );
			if ( '' !== $p['name'] ) {
				$body['first_name'] = $p['name'];
			}
			$r = tmst_signups_call( $c, 'POST', '/subscribers', $body );
			if ( '' === $r['error'] && '' !== $c['list'] ) {
				$r = tmst_signups_call( $c, 'POST', '/forms/' . rawurlencode( $c['list'] ) . '/subscribers', array( 'email_address' => $p['email'] ) );
			}
			return $r['error'];

		case 'mailchimp':
			$path = '/lists/' . rawurlencode( $c['list'] ) . '/members/' . md5( $p['email'] );
			$body = array( 'email_address' => $p['email'], 'status_if_new' => 'subscribed' );
			if ( '' !== $p['name'] ) {
				$body['merge_fields'] = array( 'FNAME' => $p['name'] );
			}
			$r = tmst_signups_call( $c, 'PUT', $path, $body );
			// Mailchimp only lets a person back in after they confirm by email.
			if ( $fresh && '' === $r['error'] && 'unsubscribed' === ( $r['body']['status'] ?? '' ) ) {
				$r = tmst_signups_call( $c, 'PATCH', $path, array( 'status' => 'pending' ) );
			}
			return $r['error'];

		default:
			$res  = wp_safe_remote_post(
				$c['key'],
				array(
					'timeout' => 6,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( $p + array( 'site' => tmst_site_host() ) ),
				)
			);
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			return $code >= 200 && $code < 300 ? '' : ( $code ? 'The webhook answered with error ' . $code . '.' : 'No answer from the webhook.' );
	}
}

/**
 * Send one saved person to the connected service and note how it went.
 *
 * @param int  $id    Sign-up ID.
 * @param bool $fresh They just filled in the form themselves.
 * @return bool
 */
function tmst_signups_send( $id, $fresh = false ) {
	if ( ! tmst_signups_ready() ) {
		return false;
	}
	$page = (int) get_post_meta( $id, '_tmst_page', true );
	$err  = tmst_signups_push(
		tmst_signups_conn(),
		array(
			'email'     => (string) get_post_field( 'post_title', $id, 'raw' ),
			'name'      => (string) get_post_meta( $id, '_tmst_name', true ),
			'list'      => (string) get_post_meta( $id, '_tmst_list', true ),
			'page'      => $page ? (string) get_permalink( $page ) : '',
			'consent'   => (string) get_post_meta( $id, '_tmst_consent', true ),
			'signed_up' => (string) get_post_time( 'c', true, $id ),
		),
		$fresh
	);
	if ( '' === $err ) {
		update_post_meta( $id, '_tmst_sync', 'sent' );
		delete_post_meta( $id, '_tmst_error' );
		delete_post_meta( $id, '_tmst_tries' );
		return true;
	}
	$tries = (int) get_post_meta( $id, '_tmst_tries', true ) + 1;
	update_post_meta( $id, '_tmst_sync', 'failed' );
	update_post_meta( $id, '_tmst_error', wp_slash( $err ) );
	update_post_meta( $id, '_tmst_tries', $tries );
	if ( $tries < TMST_SIGNUP_TRIES && ! wp_next_scheduled( 'tmst_signups_retry' ) ) {
		wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, 'tmst_signups_retry' );
	}
	return false;
}

/**
 * People the service does not have yet.
 *
 * @param int  $limit      How many.
 * @param bool $retry_only Only failed ones with tries left.
 * @return WP_Query
 */
function tmst_signups_waiting( $limit, $retry_only = false ) {
	$meta = array(
		array( 'key' => '_tmst_spam', 'value' => '' ),
		array( 'key' => '_tmst_sync', 'value' => $retry_only ? 'failed' : 'sent', 'compare' => $retry_only ? '=' : '!=' ),
	);
	if ( $retry_only ) {
		$meta[] = array( 'key' => '_tmst_tries', 'value' => TMST_SIGNUP_TRIES, 'compare' => '<', 'type' => 'NUMERIC' );
	}
	return new WP_Query(
		array(
			'post_type'      => TMST_SIGNUP_TYPE,
			'post_status'    => 'private',
			'fields'         => 'ids',
			'posts_per_page' => $limit,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'meta_query'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery -- small table.
		)
	);
}

/**
 * Try the failed ones again.
 */
function tmst_signups_retry() {
	foreach ( tmst_signups_waiting( 20, true )->posts as $id ) {
		tmst_signups_send( $id );
	}
}
add_action( 'tmst_signups_retry', 'tmst_signups_retry' );
