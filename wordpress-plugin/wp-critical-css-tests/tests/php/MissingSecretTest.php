<?php
// NOSONAR php:S105 - WordPress Coding Standards mandate tabs, not spaces, for PHP indentation; every file under wordpress-plugin/ already uses tabs consistently, and this rule (tagged "psr2" - PSR-2 recommends 4-space indentation) directly conflicts with that. A file-level rule with no anchor line, so this comment is placed here rather than per-line.
/**
 * Every scenario in this file needs WPCC_SHARED_SECRET to genuinely not be
 * defined at all - not defined-and-empty, not overridden mid-test, but
 * absent, the same way a freshly-activated site with no wp-config.php entry
 * yet would see it. PHP constants can only be defined once per process, and
 * every other test class in this suite (via the WPCC_Configured_Secret
 * trait) defines WPCC_SHARED_SECRET to a real value on first use - so this
 * file is listed first, explicitly, in phpunit.xml.dist's <testsuites>
 * (rather than relying on @runInSeparateProcess, which doesn't reliably
 * re-run this plugin's own custom bootstrap.php per method in every
 * environment this suite runs in), guaranteeing it runs before any of them.
 */

// NOSONAR php:S101 - matches WP core's own test-suite naming (WP_UnitTestCase itself, and every core test class under tests/phpunit/tests/), underscored not PascalCase; consistent with this plugin's snake_case function-naming NOSONAR (php:S100) elsewhere.
class WPCCMissingSecretTest extends WP_UnitTestCase {

	public function test_receiver_returns_503_when_secret_not_configured() {
		$this->assertFalse( defined( 'WPCC_SHARED_SECRET' ) );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$request = new WP_REST_Request( 'POST', '/wpcc/v1/critical-css' );
		$request->set_param( 'url', home_url( '/' ) );
		$request->set_param( 'css_mobile', 'body{color:red}' );

		$response = $wp_rest_server->dispatch( $request );

		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'not configured', $response->get_data()['error'] );
	}

	public function test_trigger_does_not_schedule_when_secret_not_configured() {
		$this->assertFalse( defined( 'WPCC_SHARED_SECRET' ) );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);

		// factory->post->create() already fires save_post (which is hooked
		// to wpcc_schedule_notify), so this asserts against its real effect
		// rather than calling the function a second time.
		$this->assertFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', array( $post_id ) ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, '_wpcc_state' ) );
	}

	public function test_admin_notice_is_shown_for_a_user_who_can_activate_plugins() {
		$this->assertFalse( defined( 'WPCC_SHARED_SECRET' ) );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$this->assertTrue( current_user_can( 'activate_plugins' ) );

		ob_start();
		wpcc_admin_notice_missing_secret();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'notice-warning', $output );
		$this->assertStringContainsString( 'Settings &gt; Critical CSS', $output );
	}

	public function test_admin_notice_is_hidden_for_a_user_without_the_capability() {
		$this->assertFalse( defined( 'WPCC_SHARED_SECRET' ) );

		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );
		$this->assertFalse( current_user_can( 'activate_plugins' ) );

		ob_start();
		wpcc_admin_notice_missing_secret();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	public function test_first_run_shows_setup_instead_of_an_unusable_queue() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		wpcc_dashboard();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'wpcc-setup', $html );
		$this->assertStringContainsString( 'wpcc-first-run', $html );
		$this->assertSame( 1, substr_count( $html, 'wp-header-end' ) );
		$this->assertMatchesRegularExpression( '~<hr class="wp-header-end">\s*<header><h1>~', $html );
		$this->assertStringContainsString( 'wpcc_connect', $html );
		$this->assertStringNotContainsString( 'wpcc_manage', $html );
	}

	public function test_dashboard_connection_uses_a_verified_pair_without_php_constants() {
		$url = 'http://192.168.10.12:3939/generate';
		$key = 'example-test-only-credential';
		$this->assertSame( 'invalid', wpcc_store_connection( $url, $key ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$requests = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $endpoint ) use ( &$requests ) {
				$requests[] = array( $endpoint, $args['redirection'] );
				return array(
					'response' => array( 'code' => 1 === count( $requests ) ? 200 : 403 ),
					'body'     => '{"status":"ok","queueLength":0,"capacity":5}',
				);
			},
			10,
			3
		);
		$this->assertSame( 'invalid', wpcc_store_connection( $url, '' ) );
		$this->assertSame( 'saved', wpcc_store_connection( $url, $key ) );
		$this->assertSame( array( 'http://192.168.10.12:3939/status', 0 ), $requests[0] );
		$this->assertStringNotContainsString( $key, get_option( 'wpcc_connection' ) );
		$this->assertTrue( wpcc_configured() );
		$this->assertSame( 'failed', wpcc_store_connection( 'https://other.example/generate', 'example-other-credential' ) );
		$this->assertSame( $url, wpcc_connection()[0] );
		$this->assertTrue( get_transient( 'wpcc_probe' )['ok'] );
		$request = new WP_REST_Request( 'POST' );
		$request->set_header( 'X-WPCC-Secret', $key );
		$this->assertNull( wpcc_receiver_auth_error( $request ) );
		$_GET['tab']         = 'connection';
		$_GET['wpcc_result'] = 'failed';
		ob_start();
		wpcc_dashboard();
		$html = ob_get_clean();
		unset( $_GET['tab'], $_GET['wpcc_result'] );
		$this->assertStringContainsString( 'Connection test failed', $html );
		$this->assertStringContainsString( 'Disconnect', $html );
		$this->assertStringContainsString( 'HTTP 200', $html );
		$this->assertStringContainsString( '0 / 5', $html );
		$this->assertStringContainsString( ' ms', $html );
		$this->assertStringNotContainsString( $key, $html );
		update_option( 'wpcc_connection', str_repeat( 'ab', 70 ) );
		$this->assertFalse( wpcc_configured() );
		delete_option( 'wpcc_connection' );
		$this->assertFalse( wpcc_configured() );
	}

	public function test_connection_post_and_reset_use_separate_nonce_fields() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				// Stop the handler before exit so the next request can run.
				throw new RuntimeException( esc_html( $location ) );
			}
		);
		update_option( 'wpcc_connection', 'unreadable' );
		set_transient( 'wpcc_probe', array( 'ok' => true ) );
		$_POST['wpcc_url']    = 'https://example.test/generate';
		$_POST['wpcc_key']    = 'short';
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'wpcc_connect' );
		try {
			wpcc_handle_connection();
		} catch ( RuntimeException $redirect ) {
			$this->assertStringContainsString( 'wpcc_result=invalid', $redirect->getMessage() );
		} finally {
			unset( $_POST['wpcc_url'], $_POST['wpcc_key'], $_REQUEST['_wpnonce'] );
		}
		$this->assertSame( 'unreadable', get_option( 'wpcc_connection' ) );
		$_POST['wpcc_reset']           = '1';
		$_REQUEST['_wpcc_reset_nonce'] = wp_create_nonce( 'wpcc_connect' );
		try {
			wpcc_handle_connection();
		} catch ( RuntimeException $redirect ) {
			$this->assertStringContainsString( 'wpcc_result=reset', $redirect->getMessage() );
		} finally {
			unset( $_POST['wpcc_reset'], $_REQUEST['_wpcc_reset_nonce'] );
		}
		$this->assertFalse( get_option( 'wpcc_connection' ) );
		$this->assertFalse( get_transient( 'wpcc_probe' ) );
	}

	public function test_reset_failure_keeps_probe_and_absent_reset_is_safe() {
		$this->assertSame( 'reset', wpcc_reset_connection() );
		set_transient( 'wpcc_probe', array( 'ok' => true ) );
		// Simulate a visible override whose backing row cannot be deleted.
		add_filter(
			'pre_option_wpcc_connection',
			static function () {
				return 'stored';
			}
		);
		$this->assertSame( 'reset_failed', wpcc_reset_connection() );
		$this->assertTrue( get_transient( 'wpcc_probe' )['ok'] );
	}

	public function test_http_target_is_pinned_before_sending_credentials() {
		$url     = 'http://generator:3939/api/generate';
		$private = array( 'ip' => '172.20.1.5' );
		$local   = array( 'ipv6' => 'fd00::1' );
		$this->assertSame( 'http://172.20.1.5:3939/api/generate', wpcc_pin_http_endpoint( $url, array( $private, $local ) ) );
		foreach ( array( false, array(), array( $local ), array( $private, array( 'ip' => '203.0.113.1' ) ), array( $private, array( 'ipv6' => '2001:db8::1' ) ) ) as $records ) {
			$this->assertSame( '', wpcc_pin_http_endpoint( $url, $records ) );
		}
		$this->assertSame( 'https://example.org/generate', wpcc_generator_target( 'https://example.org/generate' ) );
		$pair = array( 'http://example.org/generate', 'example-test-only-credential' );
		foreach ( array( null, array( 'url' => 'https://example.org/' ) ) as $payload ) {
			$this->assertSame( 'wpcc_endpoint', wpcc_generator_request( $payload, $pair )->get_error_code() );
		}
	}

	public function test_endpoint_validation() {
		foreach ( array( 'https://example.org/api/generate', 'http://192.168.10.11:3939/generate/', 'http://generator:3939/generate' ) as $url ) {
			$this->assertTrue( wpcc_valid_endpoint( $url ) );
		}
		foreach ( array( 'http://example.com/generate', 'http://127.0.0.1/generate', 'http://169.254.169.254/generate', 'http://user@example.com/generate', 'https://example.org/generate?key=1', 'https://example.org/status', 'https://example.org:90000/generate' ) as $url ) {
			$this->assertFalse( wpcc_valid_endpoint( $url ) );
		}
	}
}
