<?php
/**
 * Your Business > Sign-ups: the list, the download, and the connection.
 *
 * Owners see and download the list. Connecting a service is for administrators
 * only, because it holds the key to the client's email account.
 *
 * @package TM_Site_Tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add the screen.
 */
function tmst_signups_menu() {
	add_submenu_page( 'tmst-business', 'Sign-ups', 'Sign-ups', TMST_CAP, 'tmst-signups', 'tmst_signups_render' );
}
add_action( 'admin_menu', 'tmst_signups_menu', 16 );

/**
 * One page of people.
 *
 * @param bool   $spam   Spam list or the real one.
 * @param int    $page   Page number.
 * @param string $search Part of an email address.
 * @param int    $per    How many, -1 for all.
 * @return WP_Query
 */
function tmst_signups_query( $spam, $page = 1, $search = '', $per = 50 ) {
	return new WP_Query(
		array(
			'post_type'      => TMST_SIGNUP_TYPE,
			'post_status'    => 'private',
			'posts_per_page' => $per,
			'paged'          => max( 1, $page ),
			's'              => $search,
			'search_columns' => array( 'post_title' ),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- small table, admin only.
				array( 'key' => '_tmst_spam', 'value' => '', 'compare' => $spam ? '!=' : '=' ),
			),
		)
	);
}

/**
 * Back to the screen with a message.
 *
 * @param string $done Message key.
 * @param string $more Extra query, such as '&box=spam'.
 */
function tmst_signups_back( $done, $more = '' ) {
	wp_safe_redirect( admin_url( 'admin.php?page=tmst-signups' . $more . '&done=' . $done ) );
	exit;
}

/**
 * Draw the screen.
 */
function tmst_signups_render() {
	if ( ! current_user_can( TMST_CAP ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- choosing what to show.
	$spam   = isset( $_GET['box'] ) && 'spam' === $_GET['box'];
	$page   = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
	$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	$done   = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : '';
	// phpcs:enable
	$q     = tmst_signups_query( $spam, $page, $search );
	$real  = tmst_signups_query( false, 1, '', 1 )->found_posts;
	$bad   = tmst_signups_query( true, 1, '', 1 )->found_posts;
	$url   = admin_url( 'admin.php?page=tmst-signups' );
	$conn  = tmst_signups_conn();
	$label = $conn ? tmst_signups_services()[ $conn['service'] ]['label'] : '';
	$left  = tmst_signups_ready() ? tmst_signups_waiting( 1 )->found_posts : 0;
	$words = array(
		'deleted'      => 'Removed from this list.' . ( $conn ? ' If they are in ' . $label . ', remove them there too.' : '' ),
		'kept'         => 'Moved to your list.',
		'connected'    => 'Connected.' . ( $conn && $conn['lists'] ? ' Check that the right list is picked below.' : '' ),
		'listsaved'    => 'Saved.',
		'disconnected' => 'Disconnected. Everyone is still saved here.',
		'synced'       => $left ? 'Sent a batch. ' . $left . ' still to go.' : 'Done. Everyone was sent to ' . $label . '.',
		'badkey'       => 'That did not connect: ' . (string) get_transient( 'tmst_signup_err_' . get_current_user_id() ),
		'syncfail'     => 'Some people could not be sent. The reason is next to each one.',
	);
	?>
	<div class="wrap">
		<h1 class="wp-heading-inline">Sign-ups</h1>
		<?php if ( $real ) : ?>
			<a class="page-title-action" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tmst_signups_csv' ), 'tmst_signups_csv' ) ); ?>">Download the list</a>
		<?php endif; ?>
		<hr class="wp-header-end">
		<?php if ( isset( $words[ $done ] ) ) : ?>
			<div class="notice notice-<?php echo in_array( $done, array( 'badkey', 'syncfail' ), true ) ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html( $words[ $done ] ); ?></p></div>
		<?php endif; ?>
		<p>People who asked for your emails.
			<?php if ( tmst_signups_ready() ) : ?>
				New ones also go to <strong><?php echo esc_html( $label ); ?></strong>.<?php echo 'webhook' === $conn['service'] ? '' : ' Send your emails from there, because it keeps track of who unsubscribed.'; ?>
			<?php else : ?>
				The download opens in Excel or Google Sheets, and email services can import it.
			<?php endif; ?></p>

		<form method="get" style="float:right"><input type="hidden" name="page" value="tmst-signups">
			<label class="screen-reader-text" for="tmst-s">Find an email address</label>
			<input type="search" id="tmst-s" name="s" value="<?php echo esc_attr( $search ); ?>"> <button class="button">Find email</button></form>
		<ul class="subsubsub">
			<li><a href="<?php echo esc_url( $url ); ?>" <?php echo $spam ? '' : 'class="current"'; ?>>Your list <span class="count">(<?php echo (int) $real; ?>)</span></a> |</li>
			<li><a href="<?php echo esc_url( $url . '&box=spam' ); ?>" <?php echo $spam ? 'class="current"' : ''; ?>>Spam <span class="count">(<?php echo (int) $bad; ?>)</span></a></li>
		</ul>
		<table class="wp-list-table widefat striped">
			<thead><tr><th>Email</th><th>Name</th><th>Signed up</th><th><?php echo $spam ? 'Why it is here' : 'Where'; ?></th><?php echo $conn && ! $spam ? '<th>' . esc_html( ucfirst( $label ) ) . '</th>' : ''; ?><th><span class="screen-reader-text">Actions</span></th></tr></thead>
			<tbody>
			<?php if ( ! $q->posts ) : ?>
				<tr><td colspan="6"><?php echo esc_html( $search ? 'Nobody with that email address.' : ( $spam ? 'No spam. Nice and quiet.' : 'Nobody yet. People show up here as soon as they sign up.' ) ); ?></td></tr>
			<?php endif; ?>
			<?php
			foreach ( $q->posts as $p ) :
				$list  = (string) get_post_meta( $p->ID, '_tmst_list', true );
				$from  = (int) get_post_meta( $p->ID, '_tmst_page', true );
				$sync  = (string) get_post_meta( $p->ID, '_tmst_sync', true );
				$state = 'sent' === $sync ? 'Sent' : ( 'failed' === $sync ? 'Not sent: ' . get_post_meta( $p->ID, '_tmst_error', true ) : 'Not sent yet' );
				?>
				<tr>
					<td><strong><?php echo esc_html( $p->post_title ); ?></strong></td>
					<td><?php echo esc_html( (string) get_post_meta( $p->ID, '_tmst_name', true ) ); ?></td>
					<td><?php echo esc_html( get_the_date( 'F j, Y', $p ) ); ?></td>
					<td><?php echo esc_html( $spam ? (string) get_post_meta( $p->ID, '_tmst_spam', true ) : ( $list ? $list : ( $from ? get_the_title( $from ) : '' ) ) ); ?></td>
					<?php if ( $conn && ! $spam ) : ?>
						<td<?php echo 'failed' === $sync ? ' style="color:#b32d2e"' : ''; ?>><?php echo esc_html( $state ); ?></td>
					<?php endif; ?>
					<td style="text-align:right">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="tmst_signup_row"><input type="hidden" name="id" value="<?php echo (int) $p->ID; ?>">
							<?php wp_nonce_field( 'tmst_signup_' . $p->ID ); ?>
							<?php if ( $spam ) : ?>
								<button class="button" name="do" value="keep">Not spam</button>
							<?php endif; ?>
							<button class="button-link button-link-delete" name="do" value="delete" onclick="return confirm('Remove this person from the list for good?')">Remove</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$links = paginate_links(
			array(
				'base'    => add_query_arg( array( 'paged' => '%#%', 's' => rawurlencode( $search ) ), $spam ? $url . '&box=spam' : $url ),
				'format'  => '',
				'current' => max( 1, $page ),
				'total'   => $q->max_num_pages,
			)
		);
		echo $links ? '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>' : '';
		if ( current_user_can( 'manage_options' ) ) {
			echo '<p style="clear:both"><strong>Spam protection:</strong> ' . esc_html( tmst_recaptcha_state() ) . '</p>';
			tmst_signups_render_conn( $conn, $left );
		}
		?>
	</div>
	<?php
}

/**
 * The connection box.
 *
 * @param array|null $conn Connection.
 * @param int        $left People the service does not have yet.
 */
function tmst_signups_render_conn( $conn, $left ) {
	$services = tmst_signups_services();
	?>
	<div class="card" style="max-width:760px;margin-top:28px">
		<h2>Email service</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tmst_signups_conn">
			<?php wp_nonce_field( 'tmst_signups_conn' ); ?>
			<?php if ( $conn ) : ?>
				<?php $s = $services[ $conn['service'] ]; ?>
				<p><strong>Connected to <?php echo esc_html( $s['label'] ); ?>.</strong> The <?php echo esc_html( 'webhook' === $conn['service'] ? 'address' : 'key' ); ?> ends in <code><?php echo esc_html( substr( $conn['key'], -4 ) ); ?></code>.</p>
				<?php if ( $s['list'] ) : ?>
					<p><label for="tmst-list"><strong><?php echo esc_html( $s['list'] ); ?></strong></label><br>
						<select id="tmst-list" name="list">
							<option value=""><?php echo esc_html( $s['need_list'] ? 'Pick one to start sending' : 'None, just add them to the account' ); ?></option>
							<?php foreach ( $conn['lists'] as $id => $name ) : ?>
								<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( (string) $id, $conn['list'] ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select> <button class="button" name="do" value="list">Save</button>
						<button class="button-link" name="do" value="refresh" style="margin-left:8px">Refresh</button></p>
				<?php endif; ?>
				<?php if ( $left ) : ?>
					<p><button class="button button-primary" name="do" value="sync">Send now</button>
						<?php echo esc_html( $left . ( 1 === $left ? ' person is' : ' people are' ) ); ?> on your list and not in <?php echo esc_html( $s['label'] ); ?> yet.</p>
				<?php endif; ?>
				<p><button class="button-link button-link-delete" name="do" value="off" onclick="return confirm('Stop sending new sign-ups to this service?')">Disconnect</button></p>
			<?php else : ?>
				<p>Connect one and new sign-ups go there on their own. The list here stays complete either way.</p>
				<p><label for="tmst-service"><strong>Service</strong></label><br>
					<select id="tmst-service" name="service">
					<?php foreach ( $services as $k => $s ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" data-key="<?php echo esc_attr( $s['key'] ); ?>" data-help="<?php echo esc_attr( $s['help'] ); ?>"><?php echo esc_html( $s['pick'] ?? $s['label'] ); ?></option>
					<?php endforeach; ?>
					</select></p>
				<p><label for="tmst-key"><strong id="tmst-key-label"><?php echo esc_html( $services['mailerlite']['key'] ); ?></strong></label><br>
					<input type="text" id="tmst-key" name="key" class="large-text code" autocomplete="off" spellcheck="false" required></p>
				<p class="description" id="tmst-key-help"><?php echo esc_html( $services['mailerlite']['help'] ); ?></p>
				<p><button class="button button-primary" name="do" value="connect">Connect</button></p>
				<script>
				document.getElementById( 'tmst-service' ).addEventListener( 'change', function () {
					var o = this.selectedOptions[0].dataset;
					document.getElementById( 'tmst-key-label' ).textContent = o.key;
					document.getElementById( 'tmst-key-help' ).textContent = o.help;
				} );
				</script>
			<?php endif; ?>
		</form>
	</div>
	<?php
}

/**
 * Connect, pick a list, send everyone, and disconnect.
 */
function tmst_signups_conn_action() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.', 403 );
	}
	check_admin_referer( 'tmst_signups_conn' );
	$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
	$conn = tmst_signups_conn();
	$bad  = static function ( $why ) {
		set_transient( 'tmst_signup_err_' . get_current_user_id(), $why, MINUTE_IN_SECONDS );
		tmst_signups_back( 'badkey' );
	};

	if ( 'connect' === $do ) {
		$service = isset( $_POST['service'] ) ? sanitize_key( wp_unslash( $_POST['service'] ) ) : '';
		$key     = isset( $_POST['key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['key'] ) ) ) : '';
		if ( ! isset( tmst_signups_services()[ $service ] ) || '' === $key ) {
			$bad( 'Pick a service and paste its key.' );
		}
		if ( 'webhook' === $service ) {
			$key = esc_url_raw( $key, array( 'https' ) );
			if ( ! $key || ! wp_http_validate_url( $key ) ) {
				$bad( 'The webhook address has to start with https:// and be on the public web.' );
			}
		}
		$conn = array( 'service' => $service, 'key' => $key, 'list' => '', 'lists' => array() );
		$got  = tmst_signups_lists( $conn );
		if ( $got['error'] ) {
			$bad( $got['error'] );
		}
		$conn['lists'] = $got['lists'];
		if ( 1 === count( $got['lists'] ) ) {
			$conn['list'] = (string) array_key_first( $got['lists'] );
		}
		update_option( 'tmst_signup_conn', $conn, false );
		// A new service has nobody yet.
		foreach ( tmst_signups_query( false, 1, '', -1 )->posts as $p ) {
			update_post_meta( $p->ID, '_tmst_sync', '' );
			delete_post_meta( $p->ID, '_tmst_error' );
			delete_post_meta( $p->ID, '_tmst_tries' );
		}
		tmst_signups_back( 'connected' );
	}
	if ( ! $conn ) {
		tmst_signups_back( '' );
	}
	if ( 'list' === $do ) {
		$list         = isset( $_POST['list'] ) ? sanitize_text_field( wp_unslash( $_POST['list'] ) ) : '';
		$conn['list'] = isset( $conn['lists'][ $list ] ) ? $list : '';
		update_option( 'tmst_signup_conn', $conn, false );
		tmst_signups_back( 'listsaved' );
	}
	if ( 'refresh' === $do ) {
		$got = tmst_signups_lists( $conn );
		if ( $got['error'] ) {
			$bad( $got['error'] );
		}
		$conn['lists'] = $got['lists'];
		$conn['list']  = isset( $got['lists'][ $conn['list'] ] ) ? $conn['list'] : '';
		update_option( 'tmst_signup_conn', $conn, false );
		tmst_signups_back( 'listsaved' );
	}
	if ( 'sync' === $do ) {
		// Small batches: a slow service must not run into the server's time limit.
		$stop = time() + 15;
		$ok   = true;
		foreach ( tmst_signups_waiting( 50 )->posts as $id ) {
			$ok = tmst_signups_send( $id ) && $ok;
			if ( time() >= $stop ) {
				break;
			}
		}
		tmst_signups_back( $ok ? 'synced' : 'syncfail' );
	}
	if ( 'off' === $do ) {
		delete_option( 'tmst_signup_conn' );
		wp_clear_scheduled_hook( 'tmst_signups_retry' );
		tmst_signups_back( 'disconnected' );
	}
	tmst_signups_back( '' );
}
add_action( 'admin_post_tmst_signups_conn', 'tmst_signups_conn_action' );

/**
 * Not spam and Remove.
 */
function tmst_signup_row_action() {
	$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	if ( ! current_user_can( TMST_CAP ) || TMST_SIGNUP_TYPE !== get_post_type( $id ) ) {
		wp_die( 'Not allowed.', 403 );
	}
	check_admin_referer( 'tmst_signup_' . $id );
	$box = get_post_meta( $id, '_tmst_spam', true ) ? '&box=spam' : '';
	if ( isset( $_POST['do'] ) && 'keep' === $_POST['do'] ) {
		update_post_meta( $id, '_tmst_spam', '' );
		tmst_signups_send( $id );
		tmst_signups_back( 'kept' );
	}
	wp_delete_post( $id, true );
	tmst_signups_back( 'deleted', $box );
}
add_action( 'admin_post_tmst_signup_row', 'tmst_signup_row_action' );

/**
 * A spreadsheet would run a cell starting with one of these as a formula.
 *
 * @param string $v Cell.
 * @return string
 */
function tmst_signups_cell( $v ) {
	return preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v;
}

/**
 * The list as a CSV file, spam left out.
 */
function tmst_signups_csv() {
	if ( ! current_user_can( TMST_CAP ) ) {
		wp_die( 'Not allowed.', 403 );
	}
	check_admin_referer( 'tmst_signups_csv' );
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="sign-ups-' . tmst_today() . '.csv"' );
	$out = fopen( 'php://output', 'w' );
	fputcsv( $out, array( 'Email', 'First name', 'Signed up', 'Where', 'Agreed to' ), ',', '"', '' );
	foreach ( tmst_signups_query( false, 1, '', -1 )->posts as $p ) {
		$list = (string) get_post_meta( $p->ID, '_tmst_list', true );
		$from = (int) get_post_meta( $p->ID, '_tmst_page', true );
		$row  = array(
			$p->post_title,
			(string) get_post_meta( $p->ID, '_tmst_name', true ),
			get_the_date( 'm/d/Y', $p ),
			$list ? $list : ( $from ? wp_specialchars_decode( get_the_title( $from ), ENT_QUOTES ) : '' ),
			(string) get_post_meta( $p->ID, '_tmst_consent', true ),
		);
		fputcsv( $out, array_map( 'tmst_signups_cell', $row ), ',', '"', '' );
	}
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- php://output.
	exit;
}
add_action( 'admin_post_tmst_signups_csv', 'tmst_signups_csv' );
