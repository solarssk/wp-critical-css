<?php
require_once __DIR__ . '/includes/wp-rocket-stub.php';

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
					'body'     => '{"status":"ok","queueLength":3,"capacity":25,"version":"1.0.0"}',
				);
			}
		);
		$this->assertTrue( wpcc_probe()['ok'] );
		$this->assertSame( '1.0.0', wpcc_cached_probe()['version'] );
		$this->assertSame( 'good', wpcc_health_result()['status'] );
		$this->assertArrayHasKey( 'wpcc_generator', wpcc_health_checks( array() )['async'] );
		ob_start();
		$this->assertStringContainsString( 'options-general.php?page=wpcc', wpcc_settings_link( array() )[0] );
		wpcc_dashboard();
		wpcc_editor_box( get_post( $id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( '3 / 25', $html );
		$this->assertSame( 1, substr_count( $html, 'wp-header-end' ) );
		$this->assertMatchesRegularExpression( '~<hr class="wp-header-end">\s*<header><h1>~', $html );
		$this->assertStringContainsString( '<bdi dir="ltr">WP Critical CSS</bdi>', $html );
		$this->assertStringContainsString( 'wpcc-toolbar', $html );
		$this->assertStringContainsString( 'tab=settings', $html );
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
		wpcc_send_webhook( $id, 0, wpcc_job( $id )[1] );
		$this->assertNotFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', array( $id, 1, wpcc_job( $id )[1] ) ) );
		wpcc_send_webhook( $id, 1, wpcc_job( $id )[1] );
		$this->assertNotFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', array( $id, 2, wpcc_job( $id )[1] ) ) );
		wpcc_send_webhook( $id, 2, wpcc_job( $id )[1] );
		$this->assertSame( 'failed', wpcc_post_snapshot( $id )['state'] );
		$code = 403;
		wpcc_queue_post( $id );
		wpcc_send_webhook( $id, 0, wpcc_job( $id )[1] );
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

	public function test_post_snapshot_skips_permalink_filters() {
		$id = self::factory()->post->create();
		add_filter(
			'post_link',
			static function () {
				throw new RuntimeException( 'Unexpected permalink lookup for an ordinary post.' );
			}
		);
		$this->assertSame( '', wpcc_post_snapshot( $id )['prefix'] );
	}

	public function test_static_home_snapshot_and_clear() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );
		wpcc_receiver_store_front_page_css( 'a{}', 'b{}' );
		wpcc_delivery_complete( 'wpcc_front_page_css_', 'a{}', 'b{}', $id );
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
		wpcc_send_webhook( $id, 0, wpcc_job( $id )[1] );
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
		$this->assertSame( 0, wpcc_process_selection( 'exclude', range( 1, 51 ), '' ) );
		$this->assertSame( 1, wpcc_process_selection( 'exclude', array( $id ), '' ) );
		$this->assertSame( 1, wpcc_process_selection( 'settings', array(), 'theme, forms, theme' ) );
		$this->assertSame( array( 'theme', 'forms' ), get_option( 'wpcc_blocking_handles' ) );
	}

	public function test_global_purge_only_after_stylesheet_rules_change() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$observed = array();
		add_action(
			'wpcc_test_domain_purge',
			static function ( $rules ) use ( &$observed ) {
				$observed[] = $rules;
			}
		);
		wpcc_process_selection( 'settings', array(), '', array( 'disable_auto' => 1 ) );
		$this->assertCount( 0, $observed );
		$flags = array( 'disable_defer' => 1 );
		wpcc_process_selection( 'settings', array(), 'theme, forms', $flags );
		$this->assertSame( array( array( true, array( 'forms', 'theme' ) ) ), $observed );
		wpcc_process_selection( 'settings', array(), 'forms,theme, forms', $flags );
		$this->assertCount( 1, $observed );
		wpcc_process_selection( 'settings', array(), 'theme, forms' );
		wpcc_process_selection( 'settings', array(), '' );
		$this->assertCount( 3, $observed );
		$result = wpcc_process_selection( 'settings', array(), 'theme', array( 'disable_purge' => 1 ) );
		$this->assertSame( 'manual', $result );
		$this->assertCount( 3, $observed );
		$_GET['wpcc_done'] = $result;
		ob_start();
		wpcc_dashboard();
		unset( $_GET['wpcc_done'] );
		$this->assertStringContainsString( 'Clear your page cache', ob_get_clean() );
	}

	public function test_bulk_generation_spaces_out_large_selections() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'wpcc_disable_auto', 1 );
		$ids   = self::factory()->post->create_many( 11, array( 'post_status' => 'publish' ) );
		$start = time();
		$this->assertSame( 11, wpcc_process_selection( 'generate', $ids, '' ) );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $ids[9] ) ) );
		$this->assertGreaterThanOrEqual( $start + 30, wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $ids[10] ) ) );
	}

	public function test_wpml_group_lists_the_original_before_published_translations() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$source = self::factory()->post->create( array( 'post_title' => 'Source title' ) );
		$other  = self::factory()->post->create( array( 'post_title' => 'Translated title' ) );
		$draft  = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		add_filter(
			'wpml_active_languages',
			static function () {
				return array( 'pl' => array( 'country_flag_url' => 'https://example.org/pl.svg' ) );
			}
		);
		add_filter(
			'wpml_element_language_code',
			static function () {
				return 'pl';
			}
		);
		add_filter(
			'wpml_element_trid',
			static function () {
				return 77;
			}
		);
		add_filter(
			'wpml_get_element_translations',
			static function () use ( $source, $other, $draft ) {
				$members = array();
				foreach ( array( $other, $draft, $source ) as $id ) {
					$members[] = (object) array(
						'element_id'  => $id,
						'original'    => $source === $id,
						'post_status' => get_post_status( $id ),
					);
				}
				return $members;
			}
		);
		ob_start();
		wpcc_dashboard();
		$list = ob_get_clean();
		$this->assertStringContainsString( 'wpcc_group=' . $other, $list );
		$this->assertStringContainsString( 'pl.svg', $list );
		$_GET['wpcc_group'] = $other;
		$this->assertSame( array( $source, $other ), wpcc_translation_ids() );
		ob_start();
		wpcc_dashboard();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Back to posts and pages', $html );
		$this->assertSame( 2, substr_count( $html, 'name="items[]"' ) );
		$this->assertLessThan( strpos( $html, 'Translated title' ), strpos( $html, 'Source title' ) );
		$_GET['wpcc_group'] = $draft;
		$this->assertSame( array(), wpcc_translation_ids() );
		unset( $_GET['wpcc_group'] );
	}

	public function test_all_languages_pages_groups_and_matches_a_translation() {
		$source = self::factory()->post->create( array( 'post_title' => 'Original' ) );
		$child  = self::factory()->post->create( array( 'post_title' => 'TranslatedKeyword' ) );
		$single = self::factory()->post->create( array( 'post_title' => 'Standalone' ) );
		$this->assertSame( array( 5, 10, 15, 25 ), wpcc_sizes( false, 25 ) );
		$this->assertSame( 25, wpcc_page_size( false, 25 ) );
		$this->assertNull( wpcc_family_query( array( 'post_type' => 'post' ) ) );
		// Supply the same join shape as WPML without installing a commercial plugin in CI.
		add_filter(
			'posts_join',
			static function ( $join ) use ( $source, $child, $single ) {
				global $wpdb;
				return $join . " INNER JOIN (
					SELECT $source AS element_id, 7 AS trid, NULL AS source_language_code, 'pl' AS language_code
					UNION ALL SELECT $child, 7, 'pl', 'en'
					UNION ALL SELECT $single, 8, NULL, 'en'
				) wpml_translations ON wpml_translations.element_id = {$wpdb->posts}.ID ";
			}
		);
		add_filter(
			'wpml_element_trid',
			static function () {
				return 7;
			}
		);
		$list = wpcc_overview_query( array(), 1, 1, 0, 'TranslatedKeyword', true );
		$this->assertSame( 1, $list->found_posts );
		$this->assertSame( array( $source, $child ), wp_list_pluck( $list->posts, 'ID' ) );
		$this->assertSame( array( $child => true ), wpcc_child_rows( $list ) );
		$this->assertSame( 'Article groups', wpcc_list_title( array(), $list ) );
		$first  = wpcc_overview_query( array(), 1, 1, 0, '', true );
		$second = wpcc_overview_query( array(), 1, 2, 0, '', true );
		$this->assertSame( 2, $first->found_posts );
		$this->assertSame( 3, count( $first->posts ) + count( $second->posts ) );
		$this->assertSame( array(), wpcc_overview_query( array(), 1, 1, 0, 'NoSuchKeyword', true )->posts );
		$this->assertFalse( has_filter( 'posts_clauses', 'wpcc_family_clauses' ) );
	}

	public function test_pagination_keeps_search_on_the_settings_screen() {
		ob_start();
		wpcc_pagination( 2, 57, add_query_arg( 's', 'news', wpcc_admin_url() ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( '26–50 of 57', $html );
		$this->assertStringContainsString( 'Page 2 of 3', $html );
		$this->assertStringContainsString( 'paged=1', $html );
		$this->assertStringContainsString( 'paged=3', $html );
		$this->assertStringContainsString( 's=news', $html );
		$this->assertStringContainsString( 'options-general.php?page=wpcc', $html );
	}

	public function test_rows_are_bounded_by_the_bulk_limit_and_log_filter() {
		$_GET['rows'] = '50';
		$this->assertSame( 50, wpcc_page_size() );
		$this->assertSame( 50, wpcc_page_size( true ) );
		ob_start();
		wpcc_pagination( 2, 52, add_query_arg( 'event', 'failed', wpcc_admin_url() ), true );
		$html = ob_get_clean();
		$this->assertStringContainsString( '51–52 of 52', $html );
		$this->assertStringContainsString( 'event=failed', $html );
		$this->assertStringContainsString( 'rows=50', $html );
		$_GET['rows'] = '5000';
		$this->assertSame( 25, wpcc_page_size() );
		ob_start();
		wpcc_pagination( 80, 5000, wpcc_admin_url() );
		$jump = ob_get_clean();
		$this->assertStringContainsString( 'max="200"', $jump );
		$this->assertStringContainsString( 'value="80"', $jump );
		$_GET['rows'] = '10';
		$this->assertSame( 10, wpcc_page_size() );
		$this->assertSame( 15, wpcc_page_size( true ) );
		unset( $_GET['rows'] );
		ob_start();
		wpcc_pagination( 1, 0, wpcc_admin_url() );
		$this->assertStringContainsString( '0 of 0', ob_get_clean() );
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
		wpcc_send_webhook( $id, 0, wpcc_job( $id )[1] );
		$this->assertSame( 'retry', wpcc_post_snapshot( $id )['state'] );
		wpcc_delivery_complete( $id, 'a{}', 'b{}' );
		wpcc_send_webhook( $id, 1, wpcc_job( $id )[1] );
		$this->assertSame( '', get_post_meta( $id, '_wpcc_state', true ) );
	}

	public function test_activity_filters_and_safe_failure_report() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id      = self::factory()->post->create( array( 'post_title' => 'Activity example' ) );
		$token   = wpcc_job( $id )[1];
		$request = new WP_REST_Request( 'POST' );
		$request->set_header( 'X-WPCC-Secret', WPCC_SHARED_SECRET );
		$request->set_param( 'url', get_permalink( $id ) );
		$request->set_param( 'request_id', $token );
		$request->set_param( 'started', true );
		wpcc_transition( $id, $token, 'scheduled', 'sending' );
		$this->assertSame( 200, wpcc_receive( $request )->get_status() );
		$this->assertSame( 'running', wpcc_job( $id )[0] );
		$request->set_param( 'started', false );
		$request->set_param( 'duration_ms', 4200 );
		$request->set_param( 'failure', 'sensitive body' );
		$this->assertSame( 400, wpcc_receive( $request )->get_status() );
		$request->set_param( 'failure', 'TIMEOUT' );
		$this->assertSame( 200, wpcc_receive( $request )->get_status() );
		$this->assertSame( 'failed', wpcc_job( $id )[0] );
		$this->assertSame( 4200, wpcc_events()[0]['duration'] );
		$_GET['tab']   = 'activity';
		$_GET['event'] = 'failed';
		$_GET['s']     = '#' . $id;
		ob_start();
		wpcc_dashboard();
		$html = ob_get_clean();
		unset( $_GET['tab'], $_GET['event'], $_GET['s'] );
		$this->assertStringContainsString( 'Activity example', $html );
		$this->assertStringContainsString( 'TIMEOUT', $html );
		$this->assertStringContainsString( 'Retry', $html );
		$this->assertStringNotContainsString( 'sensitive body', $html );
		$this->assertStringNotContainsString( WPCC_SHARED_SECRET, $html );
		wpcc_queue_post( $id );
		$this->assertSame( 'superseded', wpcc_receive( $request )->get_data()['status'] );
		$this->assertSame( 'scheduled', wpcc_job( $id )[0] );
		wpcc_event( $id, 'partial', '', 1200 );
		wpcc_event( $id, 'ready', '', 2400 );
		ob_start();
		wpcc_activity( 1, '' );
		$this->assertStringContainsString( '33.3%', ob_get_clean() );
	}

	public function test_home_delivery_owns_the_retry_and_not_the_next_job() {
		$id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );
		$token = wpcc_job( $id )[1];
		wpcc_transition( $id, $token, 'scheduled', 'sending' );
		wpcc_record_response( $id, 0, new WP_Error( 'timeout' ), $token );
		$this->assertSame( 'retry', wpcc_job( $id )[0] );
		$request = new WP_REST_Request( 'POST' );
		$request->set_header( 'X-WPCC-Secret', WPCC_SHARED_SECRET );
		$request->set_param( 'url', get_permalink( $id ) );
		$request->set_param( 'request_id', $token );
		$request->set_param( 'css_mobile', 'a{}' );
		$request->set_param( 'css_desktop', 'b{}' );
		$this->assertSame( 'stored', wpcc_receive( $request )->get_data()['status'] );
		$this->assertFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', array( $id, 1, $token ) ) );
		wpcc_record_response( $id, 0, new WP_Error( 'timeout' ), $token );
		$this->assertSame( 'ready', wpcc_post_snapshot( $id )['state'] );
		wpcc_queue_post( $id );
		update_post_meta( $id, '_wpcc_requested', get_option( 'wpcc_front_page_css_generated_at' ) );
		$this->assertSame( 'scheduled', wpcc_post_snapshot( $id )['state'] );
		wpcc_send_webhook( $id, 2, $token );
		$this->assertSame( 'scheduled', wpcc_job( $id )[0] );
		wp_schedule_single_event( time(), 'wpcc_dispatch_webhook', array( $id, 2 ) );
		wpcc_change_post_css( $id, 'clear', get_permalink( $id ), 'wpcc_front_page_css_' );
		$this->assertFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', array( $id, 2 ) ) );
	}

	public function test_request_id_is_not_a_float() {
		$id    = self::factory()->post->create();
		$token = $id . '.3e87c123-0000-4000-8000-000000000000';
		update_post_meta( $id, '_wpcc_state', 'queued:' . $token );
		$this->assertSame( $id, wpcc_callback_owner( get_permalink( $id ), $token ) );
	}

	public function test_history_prunes_old_events() {
		$key = 'wpcc_evt_' . ( time() - WEEK_IN_SECONDS - 1 );
		add_option( $key, '{}' );
		wpcc_trim_activity();
		$this->assertFalse( get_option( $key ) );
	}

	public function test_late_probe_cannot_certify_another_connection() {
		$pair  = wpcc_connection();
		$probe = array( 'ok' => true );
		set_transient( 'wpcc_probe', $probe, 60 );
		$this->assertFalse( wpcc_cached_probe() );
		$probe['identity'] = wpcc_probe_identity( array( $pair[0], 'another-example-secret' ) );
		set_transient( 'wpcc_probe', $probe, 60 );
		$this->assertFalse( wpcc_cached_probe() );
		$probe['identity'] = wpcc_probe_identity( array( 'https://other.example/generate', $pair[1] ) );
		set_transient( 'wpcc_probe', $probe, 60 );
		$this->assertFalse( wpcc_cached_probe() );
		$probe['identity'] = wpcc_probe_identity( $pair );
		set_transient( 'wpcc_probe', $probe, 60 );
		$this->assertSame( $probe, wpcc_cached_probe() );
	}

	public function test_unreadable_override_retries_a_due_job_without_sending() {
		$id = self::factory()->post->create();
		wpcc_queue_post( $id );
		$token = wpcc_job( $id )[1];
		update_option( 'wpcc_connection', 'unreadable' );
		add_filter(
			'pre_http_request',
			static function () {
				throw new RuntimeException( 'No dispatch without credentials.' );
			}
		);
		wpcc_send_webhook( $id, 0, $token );
		$this->assertSame( 'retry', wpcc_job( $id )[0] );
		$this->assertNotFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', array( $id, 1, $token ) ) );
		wpcc_send_webhook( $id, 1, $token );
		wpcc_send_webhook( $id, 2, $token );
		$this->assertSame( 'failed', wpcc_job( $id )[0] );
	}

	public function test_explicit_connection_override_and_configuration_fallback() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter(
			'pre_http_request',
			static function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"status":"ok","queueLength":0,"capacity":5}',
				);
			}
		);
		ob_start();
		wpcc_connection_form();
		$form = ob_get_clean();
		$this->assertStringContainsString( 'Using wp-config.php', $form );
		$this->assertStringContainsString( 'wpcc_connection_check', $form );
		$this->assertStringContainsString( 'Last delivery to this site', $form );
		$this->assertStringNotContainsString( WPCC_SHARED_SECRET, $form );
		$url = 'https://test.example/generate';
		$this->assertSame( 'saved', wpcc_store_connection( $url, 'example-dashboard-credential' ) );
		$this->assertSame( $url, wpcc_connection()[0] );
		$request = new WP_REST_Request( 'POST' );
		$request->set_header( 'X-WPCC-Secret', WPCC_SHARED_SECRET );
		$this->assertSame( 403, wpcc_receiver_auth_error( $request )->get_status() );
		delete_option( 'wpcc_connection' );
		$this->assertSame( WPCC_GENERATOR_URL, wpcc_connection()[0] );
		$this->assertNull( wpcc_receiver_auth_error( $request ) );
	}

	public function test_operator_tabs_do_not_disclose_the_connection() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$views = array(
			'settings'    => 'wpcc-options',
			'diagnostics' => 'Scheduled jobs',
			'help'        => 'issues/new?template=bug.yml',
		);
		foreach ( $views as $tab => $expected ) {
			$_GET['tab'] = $tab;
			ob_start();
			wpcc_dashboard();
			$html = ob_get_clean();
			unset( $_GET['tab'] );
			$this->assertStringContainsString( $expected, $html );
			$this->assertStringNotContainsString( WPCC_SHARED_SECRET, $html );
			$this->assertStringNotContainsString( WPCC_GENERATOR_URL, $html );
		}
		$this->assertStringContainsString( 'security/policy', $html );
		$this->assertStringContainsString( 'PHP Sodium', $html );
		$this->assertSame( 3, wpcc_choice( 'timeout', 100 ) );
		$this->assertSame( 'all', wpcc_choice( 'scope', 'attachment' ) );
		$this->assertSame( 0, wpcc_choice( 'delay', 9999 ) );
	}

	public function test_scheduled_scope_and_delay_leave_manual_jobs_immediate() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$flags = array(
			'scope'   => 'page',
			'delay'   => 120,
			'timeout' => 5,
		);
		$this->assertSame( 1, wpcc_process_selection( 'settings', array(), '', $flags ) );
		$this->assertSame( 5, wpcc_choice( 'timeout' ) );
		$start = time();
		$post  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$page  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$this->assertFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $post ) ) );
		$this->assertGreaterThanOrEqual( $start + 120, wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $page ) ) );
		$this->assertTrue( wpcc_apply_action( $post, 'generate' ) );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $post ) ) );
		$this->assertGreaterThanOrEqual( 2, wpcc_cron_status()[0] );
	}

	public function test_diagnostics_distinguish_capacity_from_transport_failure() {
		$this->assertStringContainsString( 'expire', wpcc_probe_advice( false ) );
		$probe = array(
			'ok'       => true,
			'length'   => 5,
			'capacity' => 5,
			'code'     => 200,
			'time'     => time(),
		);
		$this->assertStringContainsString( 'Queue full', wpcc_probe_advice( $probe ) );
		$probe['length'] = 1;
		$this->assertStringContainsString( 'verify delivery', wpcc_probe_advice( $probe ) );
		$probe['ok']   = false;
		$probe['code'] = 403;
		$this->assertStringContainsString( 'Access denied', wpcc_probe_advice( $probe ) );
		$probe['identity'] = wpcc_probe_identity( wpcc_connection() );
		set_transient( 'wpcc_probe', $probe, 60 );
		wp_schedule_single_event( time() - 600, 'wpcc_dispatch_webhook', array( 321, 0, 'test' ) );
		ob_start();
		wpcc_diagnostics();
		$html = ob_get_clean();
		$this->assertSame( 4, substr_count( $html, 'class="dashicons dashicons-' ) );
		$this->assertStringContainsString( 'Jobs are overdue', $html );
		$this->assertStringContainsString( 'Access denied', $html );
	}
}
