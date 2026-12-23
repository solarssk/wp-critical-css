<?php
class WPCCDashboardTest extends WP_UnitTestCase {
	use WPCC_Configured_Secret;

	public function test_admin_actions_and_status() {
		$id = self::factory()->post->create();
		$this->assertFalse( wpcc_apply_action( $id, 'exclude' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( wpcc_apply_action( $id, 'exclude' ) );
		$this->assertSame( 'excluded', wpcc_post_snapshot( $id )['state'] );
		$this->assertFalse( wpcc_apply_action( $id, 'generate' ) );
		$this->assertTrue( wpcc_apply_action( $id, 'include' ) );
		$this->assertTrue( wpcc_apply_action( $id, 'generate' ) );
		$this->assertSame( 'scheduled', wpcc_post_snapshot( $id )['state'] );
		wpcc_receiver_store_css( $id, 'a{}', 'b{}' );
		wpcc_delivery_complete( $id, 'a{}', 'b{}' );
		$this->assertSame( 'ready', wpcc_post_snapshot( $id )['state'] );
		wpcc_delivery_complete( $id, 'a{}', '' );
		$this->assertSame( 'partial', wpcc_post_snapshot( $id )['state'] );
		$this->assertTrue( wpcc_apply_action( $id, 'clear' ) );
		$this->assertSame( 'missing', wpcc_post_snapshot( $id )['state'] );
		$this->assertFalse( wpcc_apply_action( $id, 'unknown' ) );
	}

	public function test_probe_and_dashboard_do_not_print_credentials() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create();
		add_filter(
			'pre_http_request',
			static function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"status":"ok","queueLength":3,"capacity":25}',
				);
			}
		);
		$this->assertTrue( wpcc_probe()['ok'] );
		$this->assertSame( 'good', wpcc_health_result()['status'] );
		$this->assertArrayHasKey( 'wpcc_generator', wpcc_health_checks( array() )['async'] );
		ob_start();
		wpcc_dashboard();
		wpcc_editor_box( get_post( $id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( '3 / 25', $html );
		$this->assertStringContainsString( 'wpcc_manage', $html );
		$this->assertStringNotContainsString( WPCC_SHARED_SECRET, $html );
		$this->assertStringNotContainsString( WPCC_GENERATOR_URL, $html );
	}

	public function test_queue_full_is_retried_twice_but_forbidden_is_terminal() {
		$id   = self::factory()->post->create();
		$code = 503;
		add_filter(
			'pre_http_request',
			static function () use ( &$code ) {
				return array( 'response' => array( 'code' => $code ) );
			}
		);
		wpcc_send_webhook( $id );
		$this->assertNotFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', array( $id, 1 ) ) );
		wpcc_send_webhook( $id, 1 );
		$this->assertNotFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', array( $id, 2 ) ) );
		wpcc_send_webhook( $id, 2 );
		$this->assertSame( 'failed', wpcc_post_snapshot( $id )['state'] );
		$code = 403;
		wpcc_send_webhook( $id );
		$this->assertSame( 'failed', wpcc_post_snapshot( $id )['state'] );
		$this->assertSame( 403, (int) get_post_meta( $id, '_wpcc_http_code', true ) );
		$this->assertFalse( wpcc_probe()['ok'] );
		$this->assertSame( 'recommended', wpcc_health_result()['status'] );
	}
}
