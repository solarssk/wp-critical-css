<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Use a fixed origin and canonical stable tags. Never follow URLs supplied in release metadata.
function wpcc_stable_version( $version ) {
	return is_string( $version ) && preg_match( '/^(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2}$/D', $version ) ? $version : '';
}

function wpcc_release_version( $release ) {
	$tag = $release['tag_name'] ?? null;
	if ( ! is_string( $tag ) || 'v' !== substr( $tag, 0, 1 ) || false !== ( $release['draft'] ?? null ) || false !== ( $release['prerelease'] ?? null ) ) {
		return '';
	}
	$version = wpcc_stable_version( substr( $tag, 1 ) );
	$assets  = array_column( (array) ( $release['assets'] ?? array() ), 'name' );
	$zip     = "wp-critical-css-$version.zip";
	return in_array( $zip, $assets, true ) && in_array( "$zip.sigstore.json", $assets, true ) ? $version : '';
}

function wpcc_latest_release() {
	$cached = get_site_transient( 'wpcc_latest_release' );
	if ( false !== $cached ) {
		return wpcc_stable_version( $cached );
	}
	$response = wp_safe_remote_get(
		'https://api.github.com/repos/solarssk/wp-critical-css/releases/latest',
		array(
			'timeout'             => 4,
			'redirection'         => 0,
			'limit_response_size' => 131072,
			'user-agent'          => 'WP-Critical-CSS',
		)
	);
	$version  = '';
	if ( 200 === wp_remote_retrieve_response_code( $response ) ) {
		$release = json_decode( wp_remote_retrieve_body( $response ), true );
		$version = wpcc_release_version( $release );
		if ( $version && is_string( $release['body'] ?? null ) ) {
			set_site_transient( 'wpcc_notes_' . $version, wp_strip_all_tags( $release['body'] ), DAY_IN_SECONDS );
		}
	}
	set_site_transient( 'wpcc_latest_release', $version, $version ? 12 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );
	return $version;
}

function wpcc_release_check( $update, $plugin, $file ) {
	if ( 'wp-critical-css/wp-critical-css.php' !== $file || ! get_option( 'wpcc_check_releases' ) ) {
		return $update;
	}
	$version = wpcc_latest_release();
	if ( ! $version || ! version_compare( $version, $plugin['Version'], '>' ) ) {
		return $update;
	}
	// Asset presence is not signature verification. Only the paired deployer installs packages.
	return array(
		'slug'    => 'wp-critical-css',
		'version' => $version,
		'url'     => 'https://github.com/solarssk/wp-critical-css/releases/tag/v' . $version,
		'package' => '',
	);
}
add_filter( 'update_plugins_github.com', 'wpcc_release_check', 10, 3 );

function wpcc_release_status() {
	if ( ! get_option( 'wpcc_check_releases' ) ) {
		return __( 'Checks off', 'wp-critical-css' );
	}
	$latest = get_site_transient( 'wpcc_latest_release' );
	if ( false === $latest ) {
		return __( 'Awaiting update check', 'wp-critical-css' );
	}
	return wpcc_stable_version( $latest ) ? $latest : __( 'Release unavailable', 'wp-critical-css' );
}

// WordPress opens a plugin-information modal when a slug is present.
function wpcc_release_details( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || 'wp-critical-css' !== ( $args->slug ?? '' ) || ! get_option( 'wpcc_check_releases' ) ) {
		return $result;
	}
	$updates = get_site_transient( 'update_plugins' );
	$version = wpcc_stable_version( $updates->response['wp-critical-css/wp-critical-css.php']->new_version ?? '' );
	if ( ! $version ) {
		return $result;
	}
	$url   = 'https://github.com/solarssk/wp-critical-css/releases/tag/v' . $version;
	$notes = get_site_transient( 'wpcc_notes_' . $version );
	return (object) array(
		'name'     => 'WP Critical CSS',
		'slug'     => 'wp-critical-css',
		'version'  => $version,
		'homepage' => $url,
		'sections' => array(
			'changelog' => '<p>' . esc_html__( 'Update the generator first. Verify the signed ZIP before installing the plugin.', 'wp-critical-css' ) . '</p>' .
				'<p><a target="_blank" rel="noopener noreferrer" href="' . esc_url( $url ) . '">' . esc_html__( 'View release notes on GitHub', 'wp-critical-css' ) . '</a></p>' .
				nl2br( esc_html( (string) $notes ) ),
		),
	);
}
add_filter( 'plugins_api', 'wpcc_release_details', 10, 3 );
