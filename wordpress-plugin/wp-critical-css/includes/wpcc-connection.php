<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wpcc_can_connect() {
	return current_user_can( 'manage_options' ) && ( ! is_multisite() || current_user_can( 'manage_network_options' ) );
}

function wpcc_connection_key() {
	return hash_hmac( 'sha256', 'wpcc-connection-v1:' . get_current_blog_id(), wp_salt( 'auth' ), true );
}

// Authenticate the endpoint and secret together. Never pair an edited URL with
// a secret from the previous connection or silently fall back after key rotation.
function wpcc_connection() {
	$stored = get_option( 'wpcc_connection', false );
	if ( false === $stored ) {
		return array( WPCC_GENERATOR_URL, defined( 'WPCC_SHARED_SECRET' ) ? WPCC_SHARED_SECRET : '' );
	}
	$empty = array( '', '' );
	if ( ! is_string( $stored ) || ! preg_match( '/^[a-f0-9]{82,8192}$/D', $stored ) || strlen( $stored ) % 2 || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
		return $empty;
	}
	$bytes = hex2bin( $stored );
	$size  = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
	$plain = sodium_crypto_secretbox_open( substr( $bytes, $size ), substr( $bytes, 0, $size ), wpcc_connection_key() );
	return $plain ? json_decode( $plain, true ) : $empty;
}

function wpcc_configured() {
	return (bool) wpcc_connection()[1];
}

function wpcc_private_ipv4( $ip ) {
	return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && preg_match( '/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $ip );
}

// Check syntax without DNS on dashboard renders. Resolve and pin at the request boundary.
function wpcc_valid_endpoint( $url ) {
	if ( strlen( $url ) > 1024 || ! preg_match( '~^https?://[a-zA-Z0-9.-]+(?::\d{1,5})?(?:/[a-zA-Z0-9_-]+)*/generate/?$~D', $url ) ) {
		return false;
	}
	$parts = wp_parse_url( $url );
	$host  = $parts['host'] ?? '';
	if ( ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) || 0 === ( $parts['port'] ?? 1 ) ) {
		return false;
	}
	$docker = preg_match( '/^[a-z][a-z0-9-]*$/iD', $host ) && 'localhost' !== strtolower( $host );
	return 'https' === $parts['scheme'] || $docker || wpcc_private_ipv4( $host );
}

// Docker can return both RFC 1918 and unique-local IPv6 records. Use only a
// checked IPv4 literal for transport so the HTTP client never resolves the name again.
function wpcc_pin_http_endpoint( $url, $records ) {
	$address = '';
	foreach ( (array) $records as $record ) {
		if ( isset( $record['ipv6'] ) && ! preg_match( '/^f[cd][0-9a-f]{2}:/i', $record['ipv6'] ) ) {
			return '';
		}
		if ( isset( $record['ip'] ) ) {
			if ( ! wpcc_private_ipv4( $record['ip'] ) ) {
				return '';
			}
			$address = $record['ip'];
		}
	}
	return $address ? preg_replace( '~^(http://)[^:/]+~', '${1}' . $address, $url ) : '';
}

function wpcc_generator_target( $url ) {
	if ( 0 === stripos( $url, 'https://' ) ) {
		return $url;
	}
	if ( ! wpcc_valid_endpoint( $url ) ) {
		return '';
	}
	$host = wp_parse_url( $url, PHP_URL_HOST );
	return wpcc_private_ipv4( $host ) ? $url : wpcc_resolve_docker_endpoint( $url, $host );
}

function wpcc_resolve_docker_endpoint( $url, $host ) {
	// The trailing dot excludes resolver search domains.
	$records = function_exists( 'dns_get_record' ) ? dns_get_record( $host . '.', DNS_A | DNS_AAAA ) : false;
	return wpcc_pin_http_endpoint( $url, $records );
}

function wpcc_store_connection( $url, $secret ) {
	if ( ! wpcc_can_connect() || ! wpcc_valid_endpoint( $url ) || ! preg_match( '/^[!-~]{16,512}$/D', $secret ) ) {
		return 'invalid';
	}
	if ( ! function_exists( 'sodium_crypto_secretbox' ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
		return 'storage';
	}
	return wpcc_verify_and_save_pair( array( $url, $secret ) );
}

function wpcc_verify_and_save_pair( $pair ) {
	$probe = wpcc_probe( $pair );
	if ( ! $probe['ok'] ) {
		return 'failed';
	}
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	$box   = sodium_crypto_secretbox( wp_json_encode( $pair ), $nonce, wpcc_connection_key() );
	if ( ! update_option( 'wpcc_connection', bin2hex( $nonce . $box ), false ) ) {
		return 'storage';
	}
	set_transient( 'wpcc_probe', $probe, 5 * MINUTE_IN_SECONDS );
	return 'saved';
}

function wpcc_reset_connection() {
	if ( false !== get_option( 'wpcc_connection', false ) && ! delete_option( 'wpcc_connection' ) ) {
		return 'reset_failed';
	}
	delete_transient( 'wpcc_probe' );
	return 'reset';
}

function wpcc_handle_connection() {
	if ( ! wpcc_can_connect() ) {
		wp_die( esc_html__( 'Access denied.', 'wp-critical-css' ) );
	}
	check_admin_referer( 'wpcc_connect', isset( $_POST['wpcc_reset'] ) ? '_wpcc_reset_nonce' : '_wpnonce' );
	if ( isset( $_POST['wpcc_reset'] ) ) {
		$result = wpcc_reset_connection();
	} else {
		$url    = isset( $_POST['wpcc_url'] ) && is_string( $_POST['wpcc_url'] ) ? trim( wp_unslash( $_POST['wpcc_url'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict endpoint validation before use.
		$key    = isset( $_POST['wpcc_key'] ) && is_string( $_POST['wpcc_key'] ) ? wp_unslash( $_POST['wpcc_key'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate exact printable bytes without altering credentials.
		$result = wpcc_store_connection( $url, $key );
	}
	$target = 'saved' === $result ? wpcc_admin_url() : add_query_arg( 'tab', 'connection', wpcc_admin_url() );
	wp_safe_redirect( add_query_arg( 'wpcc_result', $result, $target ) );
	exit;
}
add_action( 'admin_post_wpcc_connect', 'wpcc_handle_connection' );

function wpcc_connection_notice() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status message.
	$result   = isset( $_GET['wpcc_result'] ) ? sanitize_key( wp_unslash( $_GET['wpcc_result'] ) ) : '';
	$messages = array(
		'invalid'      => __( 'Check the generator URL and enter a secret of 16 to 512 printable ASCII characters without spaces.', 'wp-critical-css' ),
		'failed'       => __( 'Connection test failed. Check the URL, secret and generator version. Nothing was saved.', 'wp-critical-css' ),
		'storage'      => __( 'Could not save credentials. Check PHP Sodium and database access.', 'wp-critical-css' ),
		'saved'        => __( 'Connection verified and saved. Regenerate one page to check delivery. After an interruption, regenerate any pages marked Failed or No confirmation.', 'wp-critical-css' ),
		'reset'        => __( 'Dashboard credentials removed. Once reconnected, regenerate pages marked Failed or No confirmation.', 'wp-critical-css' ),
		'reset_failed' => __( 'Could not remove dashboard credentials. Check database access and try again.', 'wp-critical-css' ),
	);
	if ( isset( $messages[ $result ] ) ) {
		echo '<output>' . esc_html( $messages[ $result ] ) . '</output>';
	}
}

function wpcc_probe_button( $tab ) {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wpcc_form_fields(); ?>
		<?php if ( 'connection' === $tab ) : ?>
			<input type="hidden" name="wpcc_connection_check" value="1">
		<?php elseif ( 'diagnostics' === $tab ) : ?>
			<input type="hidden" name="wpcc_diagnose" value="1">
		<?php endif; ?>
		<button class="button" name="operation" value="probe"><?php esc_html_e( 'Check connection', 'wp-critical-css' ); ?></button>
	</form>
	<?php
}

function wpcc_connection_intro( $stored, $url ) {
	$intro = __( 'Start the generator first. WordPress tests the connection before saving any changes.', 'wp-critical-css' );
	if ( $stored && ! $url ) {
		$intro = __( 'Saved credentials cannot be read. Enter them again or remove the saved connection.', 'wp-critical-css' );
	} elseif ( $stored ) {
		$intro = __( 'WordPress stores the connection encrypted. Enter a new secret to change it.', 'wp-critical-css' );
	} elseif ( wpcc_configured() ) {
		$intro = __( 'Using wp-config.php. Saving here overrides both the URL and the shared secret for this site.', 'wp-critical-css' );
	}
	wpcc_card_title( __( 'Generator connection', 'wp-critical-css' ), $intro, 'admin-links' );
}

function wpcc_connection_status( $url ) {
	$probe = wpcc_cached_probe();
	$last  = (int) get_option( 'wpcc_last_delivery' );
	$state = __( 'Not checked', 'wp-critical-css' );
	if ( $probe ) {
		$state = $probe['ok'] ? __( 'Connected', 'wp-critical-css' ) : __( 'Failed', 'wp-critical-css' );
	}
	$rows = array(
		__( 'Status', 'wp-critical-css' )        => $state,
		__( 'HTTP response', 'wp-critical-css' ) => empty( $probe['code'] ) ? '—' : 'HTTP ' . $probe['code'],
		__( 'Response time', 'wp-critical-css' ) => isset( $probe['elapsed'] ) ? $probe['elapsed'] . ' ms' : '—',
		__( 'Queue', 'wp-critical-css' )         => ! empty( $probe['ok'] ) ? $probe['length'] . ' / ' . $probe['capacity'] : '—',
		__( 'Checked', 'wp-critical-css' )       => $probe ? wp_date( 'Y-m-d H:i:s', $probe['time'] ) : '—',
	);
	?>
	<div class="wpcc-endpoint">
		<code dir="ltr"><?php echo esc_html( wpcc_valid_endpoint( $url ) ? $url : __( 'Custom endpoint', 'wp-critical-css' ) ); ?></code>
		<?php wpcc_probe_button( 'connection' ); ?>
	</div>
	<dl class="wpcc-results">
		<?php foreach ( $rows as $name => $value ) : ?>
			<div><dt><?php echo esc_html( $name ); ?></dt><dd><?php echo esc_html( $value ); ?></dd></div>
		<?php endforeach; ?>
	</dl>
	<p><?php echo esc_html( wpcc_probe_advice( $probe ) ); ?></p>
	<p><strong><?php esc_html_e( 'Last delivery to this site', 'wp-critical-css' ); ?></strong> · <?php echo esc_html( $last ? wp_date( 'Y-m-d H:i:s', $last ) : __( 'No delivery recorded', 'wp-critical-css' ) ); ?></p>
	<?php
}

function wpcc_connection_form() {
	if ( ! wpcc_can_connect() ) {
		echo '<p>' . esc_html__( 'Ask the network administrator to connect the generator.', 'wp-critical-css' ) . '</p>';
		return;
	}
	$stored = false !== get_option( 'wpcc_connection', false );
	$url    = wpcc_connection()[0];
	?>
	<section class="wpcc-setup wpcc-connect">
		<?php wpcc_connection_intro( $stored, $url ); ?>
		<div class="wpcc-connection-body">
		<?php if ( wpcc_configured() ) : ?>
			<?php wpcc_connection_status( $url ); ?>
			<details class="wpcc-edit">
				<summary><?php esc_html_e( 'Edit connection', 'wp-critical-css' ); ?></summary>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wpcc_connect' ); ?>
			<input type="hidden" name="action" value="wpcc_connect">
			<div class="wpcc-fields">
				<div>
					<label for="wpcc-url"><?php esc_html_e( 'Generator URL', 'wp-critical-css' ); ?></label>
					<input type="url" id="wpcc-url" name="wpcc_url" dir="ltr" value="<?php echo esc_attr( wpcc_valid_endpoint( $url ) ? $url : '' ); ?>" required maxlength="1024" aria-describedby="wpcc-url-help">
					<p id="wpcc-url-help"><?php esc_html_e( 'Use the final /generate URL. Use HTTPS outside your private network.', 'wp-critical-css' ); ?></p>
				</div>
				<div>
					<label for="wpcc-key"><?php esc_html_e( 'Shared secret', 'wp-critical-css' ); ?></label>
					<input type="password" id="wpcc-key" name="wpcc_key" dir="ltr" autocomplete="new-password" required minlength="16" maxlength="512" aria-describedby="wpcc-key-help">
					<p id="wpcc-key-help"><?php esc_html_e( 'Re-enter SHARED_SECRET to save. The saved secret stays hidden.', 'wp-critical-css' ); ?></p>
				</div>
			</div>
			<footer class="wpcc-actions">
				<?php if ( $stored ) : ?>
					<button class="button" name="wpcc_reset" value="1" form="wpcc-reset"><?php echo defined( 'WPCC_SHARED_SECRET' ) ? esc_html__( 'Restore wp-config.php', 'wp-critical-css' ) : esc_html__( 'Disconnect', 'wp-critical-css' ); ?></button>
				<?php else : ?>
					<a href="https://github.com/solarssk/wp-critical-css/wiki/Getting-Started"><?php esc_html_e( 'Setup guide', 'wp-critical-css' ); ?></a>
				<?php endif; ?>
				<button class="button button-primary" type="submit"><?php esc_html_e( 'Test and save', 'wp-critical-css' ); ?></button>
			</footer>
		</form>
		<?php if ( wpcc_configured() ) : ?>
			</details>
		<?php endif; ?>
		<?php if ( $stored ) : ?>
			<form method="post" id="wpcc-reset" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wpcc_connect', '_wpcc_reset_nonce' ); ?>
				<input type="hidden" name="action" value="wpcc_connect">
			</form>
		<?php endif; ?>
		</div>
	</section>
	<?php
}
