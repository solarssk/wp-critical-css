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

add_action( 'save_post', 'wpcc_schedule_notify', 20, 3 );
add_action( 'wpcc_dispatch_webhook', 'wpcc_send_webhook', 10, 2 );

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

		if ( ! wp_next_scheduled( 'wpcc_dispatch_webhook', array( $post_id ) ) ) {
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

function wpcc_queue_post( $post_id, $attempt = 0 ) {
	$args = $attempt ? array( $post_id, $attempt ) : array( $post_id );
	$when = time() + ( $attempt ? 30 * $attempt : 0 );
	if ( ! wp_next_scheduled( 'wpcc_dispatch_webhook', $args ) && ! wp_schedule_single_event( $when, 'wpcc_dispatch_webhook', $args ) ) {
		update_post_meta( $post_id, '_wpcc_state', 'failed' );
		return false;
	}
	update_post_meta( $post_id, '_wpcc_state', $attempt ? 'retry' : 'scheduled' );
	update_post_meta( $post_id, '_wpcc_requested', time() );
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

function wpcc_send_webhook( $post_id, $attempt = 0 ) {
	if ( ! defined( 'WPCC_SHARED_SECRET' ) || '' === WPCC_SHARED_SECRET || ! wpcc_receiver_post_is_eligible( $post_id ) || get_post_meta( $post_id, '_wpcc_excluded', true ) ) {
		return;
	}
	if ( $attempt && 'retry' !== get_post_meta( $post_id, '_wpcc_state', true ) ) {
		return;
	}
	$permalink = wpcc_webhook_permalink( $post_id );
	if ( ! $permalink ) {
		update_post_meta( $post_id, '_wpcc_state', 'failed' );
		return;
	}

	// Only the cron worker waits for admission. A fast delivery can precede this response.
	update_post_meta( $post_id, '_wpcc_state', 'sending' );
	$response = wpcc_generator_request( array( 'url' => $permalink ) );
	wpcc_record_response( $post_id, $attempt, $response );
}

function wpcc_record_response( $post_id, $attempt, $response ) {
	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( 'sending' !== get_post_meta( $post_id, '_wpcc_state', true ) ) {
		return;
	}
	update_post_meta( $post_id, '_wpcc_http_code', $code );
	if ( 202 === $code && in_array( $data['status'] ?? '', array( 'queued', 'already queued' ), true ) ) {
		update_post_meta( $post_id, '_wpcc_state', 'queued', 'sending' );
	} elseif ( $attempt < 2 && ( ! $code || 429 === $code || $code >= 500 ) ) {
		wpcc_queue_post( $post_id, $attempt + 1 );
	} else {
		update_post_meta( $post_id, '_wpcc_state', 'failed', 'sending' );
	}
}

function wpcc_delivery_complete( $target, $mobile, $desktop ) {
	$partial = '' === $mobile || '' === $desktop;
	if ( is_string( $target ) ) {
		update_option( $target . 'partial', (int) $partial, false );
	} else {
		update_post_meta( $target, '_wpcc_partial', (int) $partial );
		delete_post_meta( $target, '_wpcc_state' );
		delete_post_meta( $target, '_wpcc_http_code' );
	}
	update_option( 'wpcc_last_delivery', time(), false );
	do_action( 'wpcc_css_stored', $target );
}
