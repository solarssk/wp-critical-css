<?php
/**
 * Notify the self-hosted critical-CSS generator when a post is published or updated. Part of the WP Critical CSS plugin - loaded from the main wp-critical-css.php file, one of four includes (trigger / receiver / inject / shared) - see the repo's README for the full architecture and the companion Node service that actually renders pages and extracts CSS.
 *
 * Notifies the generator via WP-Cron, not directly from save_post, so publishing is never slowed down by CSS generation.
 *
 * WPCC_SHARED_SECRET must be defined in wp-config.php (same convention as AUTH_KEY/DB credentials - a real secret has no business living in a tracked plugin file). If it's missing, this plugin fails closed: no webhook is sent, rather than silently falling back to a baked-in value.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WPCC_GENERATOR_URL' ) ) {
	// Point this at your critical-css-service container/host, e.g. the Docker network hostname if it's on the same internal network as WordPress, or a reachable internal URL otherwise. Plain HTTP is intentional here, not an oversight: this call is meant to stay on an internal Docker network between two containers, never cross the public internet, so TLS buys no real confidentiality/integrity gain here and only adds a certificate to manage for an internal hop.
	define( 'WPCC_GENERATOR_URL', 'http://critical-css-service:3939/generate' ); // NOSONAR php:S5332 - internal Docker-network call by design, see comment above
}

// Run before WP-Cron consumes due events, including on an in-place plugin update.
add_action( 'init', 'wpcc_migrate_cron', 1 );
add_action( 'save_post', 'wpcc_schedule_notify', 20, 3 );
add_action( 'wpcc_dispatch_webhook', 'wpcc_send_webhook', 10, 3 );

function wpcc_migrate_cron() {
	if ( get_option( 'wpcc_cron_tracked' ) ) {
		return;
	}
	// Keep the original timestamps and arguments. Only the upgrade snapshot
	// can authorize a one-argument dispatch, never the webhook handler.
	foreach ( (array) get_option( 'cron', array() ) as $hooks ) {
		foreach ( (array) ( $hooks['wpcc_dispatch_webhook'] ?? array() ) as $event ) {
			wpcc_track_pending_event( $event['args'] ?? array() );
		}
	}
	update_option( 'wpcc_cron_tracked', 1, true );
}

function wpcc_track_pending_event( $args ) {
	if ( ! is_array( $args ) || 1 !== count( $args ) || empty( $args[0] ) ) {
		return;
	}
	$id = absint( $args[0] );
	if ( ! $id || metadata_exists( 'post', $id, '_wpcc_requested' ) || ! wpcc_receiver_post_is_eligible( $id ) ) {
		return;
	}
	$token = $id . '.' . wp_generate_uuid4();
	if ( add_post_meta( $id, '_wpcc_state', 'legacy:' . $token, true ) ) {
		add_post_meta( $id, '_wpcc_requested', time(), true );
	}
}

function wpcc_pending_args( $id ) {
	list( $phase, $token ) = wpcc_job( $id );
	return 'legacy' === $phase ? array( $id ) : array( $id, 0, $token );
}

if ( ! function_exists( 'wpcc_schedule_notify' ) ) {
	/**
	 * @param int     $post_id
	 * @param WP_Post $post
	 * @param bool    $update Unused - kept because save_post always calls with 3 args (add_action's own accepted_args below); dropping it from the signature would obscure that.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $update is a required part of the save_post action's own signature; same reasoning as the NOSONAR S1172 note below.
	function wpcc_schedule_notify( $post_id, $post, $update ) { // NOSONAR php:S100,S1142,S1172 - WordPress Coding Standards mandate snake_case; each return is a distinct short-circuit (no secret configured / autosave-or-revision / not published / wrong post type), not a single-exit candidate; $update is a required part of the save_post action's own signature, see the docblock above
		if ( ! defined( 'WPCC_SHARED_SECRET' ) || '' === WPCC_SHARED_SECRET ) {
			return;
		}

		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( 'publish' !== $post->post_status || get_option( 'wpcc_disable_auto' ) || get_post_meta( $post_id, '_wpcc_excluded', true ) ) {
			return;
		}

		if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			return;
		}

		if ( ! wp_next_scheduled( 'wpcc_dispatch_webhook', wpcc_pending_args( $post_id ) ) ) {
			wpcc_queue_post( $post_id );
		}
	}
}

if ( ! function_exists( 'wpcc_webhook_permalink' ) ) {
	/**
	 * WP-Cron runs outside the editor's language context. WPML can resolve
	 * get_permalink() to a different translation unless the post's own
	 * language is active. Without WPML these filters return null.
	 *
	 * @param int $post_id
	 * @return string|false
	 */
	function wpcc_webhook_permalink( $post_id ) { // NOSONAR php:S100 - WordPress Coding Standards mandate snake_case.
		$previous = apply_filters( 'wpml_current_language', null );
		$language = apply_filters(
			'wpml_element_language_code',
			null,
			array(
				'element_id'   => $post_id,
				'element_type' => get_post_type( $post_id ),
			)
		);

		if ( ! is_string( $previous ) || '' === $previous || ! is_string( $language ) || '' === $language || $previous === $language ) {
			return get_permalink( $post_id );
		}

		do_action( 'wpml_switch_language', $language );
		try {
			return get_permalink( $post_id );
		} finally {
			do_action( 'wpml_switch_language', $previous );
		}
	}
}

function wpcc_cancel_events( $id, $token ) {
	wp_clear_scheduled_hook( 'wpcc_dispatch_webhook', array( $id ) );
	if ( $token ) {
		wp_clear_scheduled_hook( 'wpcc_dispatch_webhook', array( $id, 0, $token ) );
	}
	foreach ( array( 1, 2 ) as $attempt ) {
		wp_clear_scheduled_hook( 'wpcc_dispatch_webhook', array( $id, $attempt ) );
		if ( $token ) {
			wp_clear_scheduled_hook( 'wpcc_dispatch_webhook', array( $id, $attempt, $token ) );
		}
	}
}

function wpcc_job( $id ) {
	return array_pad( explode( ':', get_post_meta( $id, '_wpcc_state', true ), 2 ), 2, '' );
}

// update_post_meta() inserts if the row disappeared, even with a previous value.
// Match the UUID and phase in one UPDATE so a late response cannot resurrect a job.
function wpcc_transition( $id, $token, $from, $to ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic conditional write, cache invalidated below.
	$changed = $wpdb->update(
		$wpdb->postmeta,
		array( 'meta_value' => $to . ':' . $token ),
		array(
			'post_id'    => $id,
			'meta_key'   => '_wpcc_state',
			'meta_value' => $from . ':' . $token,
		)
	);
	wp_cache_delete( $id, 'post_meta' );
	return (bool) $changed;
}

function wpcc_queue_post( $post_id ) {
	$token = $post_id . '.' . wp_generate_uuid4();
	wpcc_cancel_events( $post_id, wpcc_job( $post_id )[1] );
	update_post_meta( $post_id, '_wpcc_state', 'scheduled:' . $token );
	update_post_meta( $post_id, '_wpcc_requested', time() );
	delete_post_meta( $post_id, '_wpcc_http_code' );
	return wpcc_schedule_attempt( $post_id, 0, $token );
}

function wpcc_schedule_attempt( $id, $attempt, $token ) {
	$args  = array( $id, $attempt, $token );
	$phase = $attempt ? 'retry' : 'scheduled';
	if ( ! wp_schedule_single_event( time() + 30 * $attempt, 'wpcc_dispatch_webhook', $args ) ) {
		if ( wpcc_transition( $id, $token, $phase, 'failed' ) ) {
			wpcc_event( $id, 'failed', 'CRON' );
		}
		return false;
	}
	if ( ! $attempt ) {
		wpcc_event( $id, 'scheduled' );
	}
	return true;
}

// The destination is trusted configuration, never a URL supplied by an editor.
function wpcc_generator_request( $payload = null ) {
	if ( ! defined( 'WPCC_SHARED_SECRET' ) || '' === WPCC_SHARED_SECRET ) {
		return new WP_Error( 'wpcc_unconfigured' );
	}
	$url = WPCC_GENERATOR_URL;
	if ( null === $payload ) {
		$url = preg_replace( '~/generate/?$~', '/status', $url, 1, $count );
		if ( ! $count ) {
			return new WP_Error( 'wpcc_endpoint' );
		}
	}
	return wp_remote_post(
		$url,
		array(
			'timeout'             => 3,
			'blocking'            => true,
			'redirection'         => 0,
			'limit_response_size' => 4096,
			'headers'             => array(
				'Content-Type'  => 'application/json',
				'X-WPCC-Secret' => WPCC_SHARED_SECRET,
			),
			'body'                => wp_json_encode( $payload ?? array() ),
		)
	);
}

function wpcc_matches_dispatch( $phase, $token, $attempt, $expected ) {
	if ( ! $expected ) {
		return ! $attempt && 'legacy' === $phase && '' !== $token;
	}
	$required = $attempt ? 'retry' : 'scheduled';
	return $required === $phase && $token === $expected;
}

function wpcc_send_webhook( $post_id, $attempt = 0, $expected = '' ) {
	if ( ! defined( 'WPCC_SHARED_SECRET' ) || '' === WPCC_SHARED_SECRET || ! wpcc_receiver_post_is_eligible( $post_id ) || get_post_meta( $post_id, '_wpcc_excluded', true ) ) {
		return;
	}
	list( $phase, $token ) = wpcc_job( $post_id );
	if ( ! wpcc_matches_dispatch( $phase, $token, $attempt, $expected ) || ! wpcc_transition( $post_id, $token, $phase, 'sending' ) ) {
		return;
	}
	$permalink = wpcc_webhook_permalink( $post_id );
	if ( ! $permalink ) {
		if ( wpcc_transition( $post_id, $token, 'sending', 'failed' ) ) {
			wpcc_event( $post_id, 'failed', 'PERMALINK' );
		}
		return;
	}
	$response = wpcc_generator_request(
		array(
			'url'        => $permalink,
			'request_id' => $token,
		)
	);
	wpcc_record_response( $post_id, $attempt, $response, $token );
}

function wpcc_record_response( $post_id, $attempt, $response, $token ) {
	$code  = (int) wp_remote_retrieve_response_code( $response );
	$data  = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$phase = 'failed';
	if ( 202 === $code && in_array( $data['status'] ?? '', array( 'queued', 'already queued' ), true ) ) {
		$phase = 'queued';
	} elseif ( $attempt < 2 && ( ! $code || 429 === $code || $code >= 500 ) ) {
		$phase = 'retry';
	}
	if ( ! wpcc_transition( $post_id, $token, 'sending', $phase ) ) {
		return;
	}
	update_post_meta( $post_id, '_wpcc_http_code', $code );
	$reason = $code ? 'HTTP ' . $code : 'NETWORK';
	wpcc_event( $post_id, $phase, 'queued' === $phase ? '' : $reason );
	if ( 'retry' === $phase ) {
		wpcc_schedule_attempt( $post_id, $attempt + 1, $token );
	}
}

function wpcc_delivery_complete( $target, $mobile, $desktop, $id = 0, $duration = 0, $token = null ) {
	$partial = '' === $mobile || '' === $desktop;
	if ( is_string( $target ) ) {
		update_option( $target . 'partial', (int) $partial, false );
	} else {
		$id = $target;
		update_post_meta( $target, '_wpcc_partial', (int) $partial );
	}
	if ( $id ) {
		list( $phase, $active ) = wpcc_job( $id );
		if ( $phase && ( null === $token || $active === $token ) && delete_post_meta( $id, '_wpcc_state', $phase . ':' . $active ) ) {
			wpcc_cancel_events( $id, $active );
			delete_post_meta( $id, '_wpcc_http_code' );
		}
	}
	wpcc_event( $id, $partial ? 'partial' : 'ready', '', $duration );
	update_option( 'wpcc_last_delivery', time(), false );
	do_action( 'wpcc_css_stored', $target );
}
