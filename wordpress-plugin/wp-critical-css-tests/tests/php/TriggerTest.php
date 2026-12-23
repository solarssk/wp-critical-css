<?php
// NOSONAR php:S105 - WordPress Coding Standards mandate tabs, not spaces, for PHP indentation; every file under wordpress-plugin/ already uses tabs consistently, and this rule (tagged "psr2" - PSR-2 recommends 4-space indentation) directly conflicts with that. A file-level rule with no anchor line, so this comment is placed here rather than per-line.
/**
 * Tests for includes/wpcc-trigger.php: the save_post -> WP-Cron scheduling
 * path (wpcc_schedule_notify()) and the cron-dispatched webhook itself
 * (wpcc_send_webhook()). WPCC_SHARED_SECRET is always configured here -
 * see MissingSecretTest.php for the "constant entirely absent" scenario.
 */

// NOSONAR php:S101 - matches WP core's own test-suite naming (WP_UnitTestCase itself, and every core test class under tests/phpunit/tests/), underscored not PascalCase; consistent with this plugin's snake_case function-naming NOSONAR (php:S100) elsewhere.
class WPCCTriggerTest extends WP_UnitTestCase {
	use WPCC_Configured_Secret;

	protected function count_scheduled_dispatches( $post_id ) {
		$count = 0;
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( (array) ( $hooks['wpcc_dispatch_webhook'] ?? array() ) as $event ) {
				if ( isset( $event['args'][0] ) && (int) $event['args'][0] === (int) $post_id ) {
					++$count;
				}
			}
		}
		return $count;
	}

	private function legacy_dispatch() {
		update_option( 'wpcc_disable_auto', 1 );
		$id = self::factory()->post->create();
		delete_option( 'wpcc_disable_auto' );
		wp_schedule_single_event( time() + 60, 'wpcc_dispatch_webhook', array( $id ) );
		delete_option( 'wpcc_cron_tracked' );
		return $id;
	}

	public function test_upgrade_dispatches_an_existing_event_once_at_its_original_time() {
		$id   = $this->legacy_dispatch();
		$when = wp_next_scheduled( 'wpcc_dispatch_webhook', array( $id ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_wpcc_state' ) );
		$this->assertSame( 1, has_action( 'init', 'wpcc_migrate_cron' ) );
		wpcc_migrate_cron();
		$token = wpcc_job( $id )[1];
		wpcc_migrate_cron();
		$this->assertSame( $when, wp_next_scheduled( 'wpcc_dispatch_webhook', array( $id ) ) );
		$this->assertSame( 'scheduled', wpcc_post_snapshot( $id )['state'] );
		$this->assertSame( 1, $this->count_scheduled_dispatches( $id ) );
		$sent = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args ) use ( &$sent ) {
				$sent[] = json_decode( $args['body'], true )['request_id'];
				return array(
					'response' => array( 'code' => 202 ),
					'body'     => '{"status":"queued"}',
				);
			},
			10,
			2
		);
		wp_unschedule_event( $when, 'wpcc_dispatch_webhook', array( $id ) );
		do_action( 'wpcc_dispatch_webhook', $id );
		do_action( 'wpcc_dispatch_webhook', $id );
		$this->assertSame( array( $token ), $sent );
		$this->assertSame( 'queued', wpcc_job( $id )[0] );
	}

	public function test_old_callbacks_cannot_claim_cancelled_or_newer_jobs() {
		$id = $this->legacy_dispatch();
		wpcc_migrate_cron();
		wpcc_change_post_css( $id, 'clear', get_permalink( $id ), '' );
		$this->assertSame( 0, $this->count_scheduled_dispatches( $id ) );
		do_action( 'wpcc_dispatch_webhook', $id );
		$this->assertSame( '', wpcc_job( $id )[0] );
		wpcc_queue_post( $id );
		$old = wpcc_pending_args( $id );
		wpcc_queue_post( $id );
		$current = wpcc_job( $id );
		do_action( 'wpcc_dispatch_webhook', $id );
		do_action_ref_array( 'wpcc_dispatch_webhook', $old );
		$this->assertSame( $current, wpcc_job( $id ) );
		$this->assertSame( 1, $this->count_scheduled_dispatches( $id ) );
	}

	public function test_publishing_a_post_schedules_the_webhook_dispatch() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);

		$this->assertNotFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $post_id ) ) );
		$this->assertSame( 1, $this->count_scheduled_dispatches( $post_id ) );
	}

	public function test_publishing_a_page_schedules_the_webhook_dispatch() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_type'   => 'page',
			)
		);

		$this->assertNotFalse( wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $post_id ) ) );
	}

	public function test_draft_does_not_schedule_dispatch() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_type'   => 'post',
			)
		);
		$this->assertSame( 0, $this->count_scheduled_dispatches( $post_id ) );
	}

	public function test_unsupported_post_type_does_not_schedule_dispatch() {
		$attachment_id = self::factory()->attachment->create_object(
			'image.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
			)
		);
		// wpcc_schedule_notify() is hooked to save_post directly, so exercise
		// it the same way a real publish would - not just by construction.
		wpcc_schedule_notify( $attachment_id, get_post( $attachment_id ), false );

		$this->assertSame( 0, $this->count_scheduled_dispatches( $attachment_id ) );
	}

	public function test_does_not_double_schedule_an_already_scheduled_post() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		$this->assertSame( 1, $this->count_scheduled_dispatches( $post_id ) );

		$first_run = wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $post_id ) );

		// A second save (e.g. an unrelated meta update re-firing save_post)
		// must not add a second, redundant dispatch.
		wpcc_schedule_notify( $post_id, get_post( $post_id ), true );

		$this->assertSame( $first_run, wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $post_id ) ) );
		$this->assertSame( 1, $this->count_scheduled_dispatches( $post_id ) );
	}

	public function test_revision_does_not_schedule_dispatch() {
		$post_id     = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		$revision_id = _wp_put_post_revision( get_post( $post_id ), false );

		$this->assertIsInt( $revision_id );
		// wp_is_post_revision() returns the parent post ID on success, not
		// a literal boolean - only `false` means "not a revision".
		$this->assertNotFalse( wp_is_post_revision( $revision_id ) );

		// Called directly (mirroring what save_post would pass) so this
		// asserts wpcc_schedule_notify()'s own guard specifically, rather
		// than depending on whether wp_insert_post() fires save_post for a
		// 'revision' post type at all in this WP version.
		wpcc_schedule_notify( $revision_id, get_post( $revision_id ), true );

		$this->assertSame( 0, $this->count_scheduled_dispatches( $revision_id ) );
	}

	public function test_autosave_does_not_schedule_dispatch() {
		$post_id     = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		$autosave_id = _wp_put_post_revision( get_post( $post_id ), true );

		$this->assertIsInt( $autosave_id );
		// Same as wp_is_post_revision() above - returns the parent post ID
		// on success, not a literal boolean.
		$this->assertNotFalse( wp_is_post_autosave( $autosave_id ) );

		wpcc_schedule_notify( $autosave_id, get_post( $autosave_id ), true );

		$this->assertSame( 0, $this->count_scheduled_dispatches( $autosave_id ) );
	}

	public function test_send_webhook_posts_expected_payload() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);

		$captured = null;
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( &$captured ) { // NOSONAR php:S1172 - $preempt is part of the pre_http_request filter's own required signature; only $args/$url are needed here.
				$captured = array(
					'url'  => $url,
					'args' => $args,
				);
				return array(
					'response' => array( 'code' => 202 ),
					'body'     => '{"status":"queued"}',
				);
			},
			10,
			3
		);

		// Simulates the WP-Cron-spawned request wpcc_schedule_notify() set up.
		do_action_ref_array( 'wpcc_dispatch_webhook', wpcc_pending_args( $post_id ) );

		$this->assertNotNull( $captured );
		$this->assertSame( WPCC_GENERATOR_URL, $captured['url'] );
		$this->assertSame( WPCC_SHARED_SECRET, $captured['args']['headers']['X-WPCC-Secret'] );
		$this->assertTrue( $captured['args']['blocking'] );
		$this->assertSame( 0, $captured['args']['redirection'] );
		$this->assertSame( 'queued', wpcc_job( $post_id )[0] );

		$body = json_decode( $captured['args']['body'], true );
		$this->assertSame( get_permalink( $post_id ), $body['url'] );
	}

	public function test_send_webhook_is_a_noop_without_a_resolvable_permalink() {
		$called = false;
		add_filter(
			'pre_http_request',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $args/$url are part of the pre_http_request filter's own required signature; only $preempt is needed here.
			function ( $preempt, $args, $url ) use ( &$called ) { // NOSONAR php:S1172 - see the phpcs:ignore comment above.
				$called = true;
				return $preempt;
			},
			10,
			3
		);

		// Post ID 0 never resolves to a permalink.
		wpcc_send_webhook( 0 );

		$this->assertFalse( $called );
	}

	public function test_cron_webhook_uses_post_language_and_restores_context() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$page_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_type'   => 'page',
			)
		);

		$language  = 'pl';
		$switches  = array();
		$sent      = array();
		$types     = array();
		$current   = static function () use ( &$language ) {
			return $language;
		};
		$target    = static function ( $value, $element ) use ( $post_id, $page_id, &$types ) {
			$types[] = $element['element_type'];
			if ( in_array( (int) $element['element_id'], array( $post_id, $page_id ), true ) ) {
				return 'en';
			}
			return $value;
		};
		$switch    = static function ( $next ) use ( &$language, &$switches ) {
			$language   = $next;
			$switches[] = $next;
		};
		$permalink = static function () use ( &$language ) {
			return home_url( '/' . $language . '/article/' );
		};
		$capture   = static function ( $preempt, $args ) use ( &$sent, &$language ) { // NOSONAR php:S1172 - $preempt is part of the filter signature.
			$sent[] = array( json_decode( $args['body'], true )['url'], $language );
			return array( 'response' => array( 'code' => 202 ) );
		};

		add_filter( 'wpml_current_language', $current );
		add_filter( 'wpml_element_language_code', $target, 10, 2 );
		add_action( 'wpml_switch_language', $switch );
		add_filter( 'post_link', $permalink, 10, 0 );
		add_filter( 'page_link', $permalink, 10, 0 );
		add_filter( 'pre_http_request', $capture, 10, 2 );
		try {
			do_action_ref_array( 'wpcc_dispatch_webhook', wpcc_pending_args( $post_id ) );
			do_action_ref_array( 'wpcc_dispatch_webhook', wpcc_pending_args( $page_id ) );
			$this->assertSame(
				array(
					array( home_url( '/en/article/' ), 'pl' ),
					array( home_url( '/en/article/' ), 'pl' ),
				),
				$sent
			);
			$this->assertSame( array( 'post', 'page' ), $types );
			$this->assertSame( array( 'en', 'pl', 'en', 'pl' ), $switches );
			$this->assertSame( 'pl', $language );

			$language = 'en';
			wpcc_queue_post( $post_id );
			do_action_ref_array( 'wpcc_dispatch_webhook', wpcc_pending_args( $post_id ) );
			$this->assertSame( array( home_url( '/en/article/' ), 'en' ), $sent[2] );
			$this->assertCount( 4, $switches );
			$this->assertCount( 3, $sent );
		} finally {
			remove_filter( 'wpml_current_language', $current );
			remove_filter( 'wpml_element_language_code', $target, 10 );
			remove_action( 'wpml_switch_language', $switch );
			remove_filter( 'post_link', $permalink );
			remove_filter( 'page_link', $permalink );
			remove_filter( 'pre_http_request', $capture, 10 );
		}
	}

	public function test_webhook_permalink_restores_language_when_lookup_throws() {
		$post_id  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$language = 'pl';
		$current  = static function () use ( &$language ) {
			return $language;
		};
		$target   = static function () {
			return 'en';
		};
		$switch   = static function ( $next ) use ( &$language ) {
			$language = $next;
		};
		$fail     = static function () {
			throw new RuntimeException( 'permalink lookup failed' );
		};
		add_filter( 'wpml_current_language', $current );
		add_filter( 'wpml_element_language_code', $target );
		add_action( 'wpml_switch_language', $switch );
		add_filter( 'post_link', $fail );
		try {
			try {
				wpcc_webhook_permalink( $post_id );
				$this->fail( 'Expected permalink lookup to throw.' );
			} catch ( RuntimeException $error ) {
				$this->assertSame( 'permalink lookup failed', $error->getMessage() );
				$this->assertSame( 'pl', $language );
			}
		} finally {
			remove_filter( 'wpml_current_language', $current );
			remove_filter( 'wpml_element_language_code', $target );
			remove_action( 'wpml_switch_language', $switch );
			remove_filter( 'post_link', $fail );
		}
	}
}
