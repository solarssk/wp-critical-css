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
		wpcc_setup_guide();
		$this->assertStringContainsString( 'options-general.php?page=wpcc', wpcc_settings_link( array() )[0] );
		wpcc_dashboard();
		wpcc_editor_box( get_post( $id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( '3 / 25', $html );
		$this->assertStringContainsString( '<bdi dir="ltr">WP Critical CSS</bdi>', $html );
		$this->assertStringContainsString( 'wpcc-actions', $html );
		$this->assertStringContainsString( 'wpcc-options', $html );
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

	public function test_editor_and_dashboard_require_admin_access() {
		$id = self::factory()->post->create();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		wpcc_editor_box( get_post( $id ) );
		wpcc_dashboard();
		$this->assertSame( '', ob_get_clean() );
		$this->assertFalse( wpcc_apply_action( $id, 'clear' ) );
		$this->assertNotFalse( has_action( 'wp_ajax_health-check-wpcc-generator', 'wpcc_health_ajax' ) );
	}

	public function test_editor_assets_and_document_save() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id       = self::factory()->post->create();
		$document = new class( $id ) {
			private $id;

			public function __construct( $id ) {
				$this->id = $id;
			}

			public function get_main_id() {
				return $this->id;
			}
		};
		wpcc_apply_action( $id, 'clear' );
		update_option( 'wpcc_disable_auto', 1 );
		wpcc_elementor_saved( $document );
		$this->assertSame( 'missing', wpcc_post_snapshot( $id )['state'] );
		update_option( 'wpcc_disable_auto', 0 );
		wpcc_elementor_saved( $document );
		$this->assertSame( 'scheduled', wpcc_post_snapshot( $id )['state'] );
		update_post_meta( $id, '_wpcc_requested', time() - 7200 );
		$this->assertSame( 'overdue', wpcc_post_snapshot( $id )['state'] );
		wpcc_dashboard_assets();
		$this->assertTrue( wp_style_is( 'wpcc-dashboard' ) );
		wp_dequeue_style( 'wpcc-dashboard' );
	}

	public function test_static_home_snapshot_and_clear() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );
		wpcc_receiver_store_front_page_css( 'a{}', 'b{}' );
		$this->assertSame( 'ready', wpcc_post_snapshot( $id )['state'] );
		$this->assertTrue( wpcc_apply_action( $id, 'clear' ) );
		$this->assertSame( 'missing', wpcc_post_snapshot( $id )['state'] );
		$this->assertFalse( get_option( 'wpcc_front_page_css_mobile' ) );
	}

	public function test_excluded_post_keeps_styles_blocking_and_skips_dispatch() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create();
		wpcc_receiver_store_css( $id, 'a{}', 'b{}' );
		wpcc_apply_action( $id, 'exclude' );
		$this->go_to( get_permalink( $id ) );
		ob_start();
		wpcc_inline_critical_css();
		$this->assertSame( '', ob_get_clean() );
		wpcc_send_webhook( $id );
		$this->assertSame( '', get_post_meta( $id, '_wpcc_state', true ) );
		wpcc_apply_action( $id, 'include' );
		wpcc_delivery_complete( $id, 'a{}', '' );
		ob_start();
		wpcc_inline_critical_css();
		ob_end_clean();
		$this->assertFalse( $GLOBALS['wpcc_critical_css_active'] );
		unset( $GLOBALS['wpcc_critical_css_active'] );
	}

	public function test_bulk_limit_and_stylesheet_exceptions() {
		$id = self::factory()->post->create();
		$this->assertSame( 0, wpcc_process_selection( 'settings', array(), 'theme' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 0, wpcc_process_selection( 'exclude', range( 1, 16 ), '' ) );
		$this->assertSame( 1, wpcc_process_selection( 'exclude', array( $id ), '' ) );
		$this->assertSame( 1, wpcc_process_selection( 'settings', array(), 'theme, forms, theme' ) );
		$this->assertSame( array( 'theme', 'forms' ), get_option( 'wpcc_blocking_handles' ) );
	}

	public function test_pagination_keeps_search_on_the_settings_screen() {
		ob_start();
		wpcc_pagination( 2, 3, add_query_arg( 's', 'news', wpcc_admin_url() ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'paged=1', $html );
		$this->assertStringContainsString( 'paged=3', $html );
		$this->assertStringContainsString( 's=news', $html );
		$this->assertStringContainsString( 'options-general.php?page=wpcc', $html );
	}

	public function test_connection_failure_never_marks_a_request_as_accepted() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create();
		add_filter(
			'pre_http_request',
			static function () {
				return new WP_Error( 'http_request_failed' );
			}
		);
		$this->assertNull( wpcc_process_selection( 'probe', array(), '' ) );
		$this->assertFalse( get_transient( 'wpcc_probe' )['ok'] );
		wpcc_send_webhook( $id );
		$this->assertSame( 'retry', wpcc_post_snapshot( $id )['state'] );
		wpcc_delivery_complete( $id, 'a{}', 'b{}' );
		wpcc_send_webhook( $id, 1 );
		$this->assertSame( '', get_post_meta( $id, '_wpcc_state', true ) );
	}
}
