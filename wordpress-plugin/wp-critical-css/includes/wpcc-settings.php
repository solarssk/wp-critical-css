<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wpcc_render_tab( $tab, $page_num, $search, $done ) {
	switch ( $tab ) {
		case 'connection':
			wpcc_connection_form();
			break;
		case 'activity':
			wpcc_activity( $page_num, $search );
			break;
		case 'settings':
			wpcc_settings_panel( $done );
			break;
		case 'diagnostics':
			wpcc_diagnostics();
			break;
		case 'help':
			wpcc_help();
			break;
		default:
			return false;
	}
	return true;
}

// The first key is the upgrade default. Validate on read as well as on save.
function wpcc_choices( $name ) {
	$choices = array(
		'scope'   => array(
			'all'  => __( 'Posts and pages', 'wp-critical-css' ),
			'post' => __( 'Posts only', 'wp-critical-css' ),
			'page' => __( 'Pages only', 'wp-critical-css' ),
		),
		'delay'   => array(
			0   => __( 'Immediately', 'wp-critical-css' ),
			30  => __( '30 seconds', 'wp-critical-css' ),
			120 => __( '2 minutes', 'wp-critical-css' ),
			300 => __( '5 minutes', 'wp-critical-css' ),
		),
		'timeout' => array(
			3  => __( '3 seconds', 'wp-critical-css' ),
			5  => __( '5 seconds', 'wp-critical-css' ),
			10 => __( '10 seconds', 'wp-critical-css' ),
		),
	);
	return $choices[ $name ];
}

function wpcc_choice( $name, $value = null ) {
	$choices = wpcc_choices( $name );
	$value   = $value ?? get_option( 'wpcc_' . $name );
	if ( ! is_scalar( $value ) || ! isset( $choices[ (string) $value ] ) ) {
		return array_key_first( $choices );
	}
	return 'scope' === $name ? $value : (int) $value;
}

function wpcc_card_title( $title, $intro, $icon ) {
	?>
	<div class="wpcc-heading">
		<span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
		<div>
			<h2><?php echo esc_html( $title ); ?></h2>
			<p><?php echo esc_html( $intro ); ?></p>
		</div>
	</div>
	<?php
}

function wpcc_setting( $key, $label, $hint ) {
	?>
	<div class="wpcc-setting">
		<div><label for="wpcc-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
			<p id="hint-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $hint ); ?></p>
		</div>
		<?php if ( 'handles' === $key ) : ?>
			<input id="wpcc-handles" aria-label="<?php echo esc_attr( $label ); ?>" type="text" name="wpcc_handles" aria-describedby="hint-handles" dir="ltr" placeholder="theme, forms" value="<?php echo esc_attr( implode( ', ', (array) get_option( 'wpcc_blocking_handles', array() ) ) ); ?>">
		<?php elseif ( 'check_releases' === $key || 0 === strpos( $key, 'disable_' ) ) : ?>
			<input class="wpcc-switch" type="checkbox" id="wpcc-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" aria-describedby="hint-<?php echo esc_attr( $key ); ?>" <?php checked( get_option( 'wpcc_' . $key ), 1 ); ?>>
		<?php else : ?>
			<select id="wpcc-<?php echo esc_attr( $key ); ?>" name="wpcc_<?php echo esc_attr( $key ); ?>" aria-describedby="hint-<?php echo esc_attr( $key ); ?>">
				<?php foreach ( wpcc_choices( $key ) as $value => $text ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( wpcc_choice( $key ), $value ); ?>><?php echo esc_html( $text ); ?></option>
				<?php endforeach; ?>
			</select>
		<?php endif; ?>
	</div>
	<?php
}

function wpcc_settings_panel( $done ) {
	if ( 1 === $done ) {
		echo '<output>' . esc_html__( 'Settings saved.', 'wp-critical-css' ) . '</output>';
	} else {
		wpcc_action_notice( $done );
	}
	?>
	<form method="post" class="wpcc-options" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wpcc_form_fields(); ?>
		<section class="wpcc-panel">
			<?php
			wpcc_card_title( __( 'Automatic generation', 'wp-critical-css' ), __( 'These rules apply to publishing and edits. Manual requests and sitemap sweeps run separately.', 'wp-critical-css' ), 'update' );
			wpcc_setting( 'disable_auto', __( 'Pause automatic generation', 'wp-critical-css' ), __( 'Jobs already scheduled will still run.', 'wp-critical-css' ) );
			wpcc_setting( 'scope', __( 'Content types', 'wp-critical-css' ), __( 'Exclusions set in Overview always apply to automatic requests.', 'wp-critical-css' ) );
			wpcc_setting( 'delay', __( 'Start delay', 'wp-critical-css' ), __( 'Allow time for a page cache to refresh. Repeated saves share the first scheduled job.', 'wp-critical-css' ) );
			wpcc_setting( 'timeout', __( 'Response timeout', 'wp-critical-css' ), __( 'How long to wait for queue admission and connection checks. Rendering runs separately.', 'wp-critical-css' ) );
			?>
		</section>
		<section class="wpcc-panel">
			<?php
			wpcc_card_title( __( 'Stylesheets and cache', 'wp-critical-css' ), __( 'After changing loading rules, clear any separate CDN cache.', 'wp-critical-css' ), 'editor-code' );
			wpcc_setting( 'disable_defer', __( 'Keep stylesheets blocking', 'wp-critical-css' ), __( 'Keep normal loading for all styles if your security policy blocks inline event handlers.', 'wp-critical-css' ) );
			wpcc_setting( 'handles', __( 'Blocking exceptions', 'wp-critical-css' ), __( 'When deferring styles, keep these WordPress handles blocking. Separate up to 100 names with commas.', 'wp-critical-css' ) );
			wpcc_setting( 'disable_purge', __( 'Disable WP Rocket cache clearing', 'wp-critical-css' ), __( 'Enable this if another tool clears the cache after delivery and rule changes.', 'wp-critical-css' ) );
			?>
		</section>
		<section class="wpcc-panel">
			<?php
			wpcc_card_title( __( 'Updates', 'wp-critical-css' ), __( 'Update the generator before installing the matching plugin.', 'wp-critical-css' ), 'cloud' );
			wpcc_setting( 'check_releases', __( 'Check GitHub for releases', 'wp-critical-css' ), __( 'Show new versions in Plugins and Diagnostics. GitHub receives the server IP during WordPress update checks. No automatic installation.', 'wp-critical-css' ) );
			?>
			<div class="wpcc-actions"><a href="https://github.com/solarssk/wp-critical-css/releases" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View release notes on GitHub', 'wp-critical-css' ); ?></a></div>
		</section>
		<footer class="wpcc-actions"><button class="button button-primary" name="operation" value="settings"><?php esc_html_e( 'Save settings', 'wp-critical-css' ); ?></button></footer>
	</form>
	<?php
}

function wpcc_cron_status() {
	$count = 0;
	$late  = 0;
	foreach ( (array) get_option( 'cron', array() ) as $stamp => $hooks ) {
		if ( isset( $hooks['wpcc_dispatch_webhook'] ) ) {
			$jobs   = count( $hooks['wpcc_dispatch_webhook'] );
			$count += $jobs;
			if ( $stamp < time() - 5 * MINUTE_IN_SECONDS ) {
				$late += $jobs;
			}
		}
	}
	return array( $count, $late );
}

function wpcc_connected_advice( $probe ) {
	if ( ! empty( $probe['version'] ) && wpcc_environment()['WP Critical CSS'] !== $probe['version'] ) {
		return __( 'Versions differ. Update the older component to match before regenerating pages.', 'wp-critical-css' );
	}
	return $probe['length'] >= $probe['capacity'] ? __( 'Queue full. Wait for a slot before retrying.', 'wp-critical-css' ) : __( 'The generator answered. Regenerate a page in Overview to verify delivery back to WordPress.', 'wp-critical-css' );
}

function wpcc_probe_advice( $probe ) {
	if ( ! $probe ) {
		return __( 'Run Check connection for a fresh queue reading. Results expire after five minutes.', 'wp-critical-css' );
	}
	if ( $probe['ok'] ) {
		return wpcc_connected_advice( $probe );
	}
	$errors = array(
		0   => __( 'No response. Check DNS, TLS and network access from WordPress.', 'wp-critical-css' ),
		200 => __( 'Unexpected status response. Verify the generator version and proxy configuration.', 'wp-critical-css' ),
		401 => __( 'Check the shared secret and proxy authentication.', 'wp-critical-css' ),
		403 => __( 'Access denied. Verify the shared secret and proxy rules.', 'wp-critical-css' ),
		404 => __( 'Status endpoint missing. Check the URL and upgrade the generator.', 'wp-critical-css' ),
	);
	return $errors[ $probe['code'] ] ?? __( 'Check the generator logs and reverse proxy for this HTTP status.', 'wp-critical-css' );
}

function wpcc_facts( $icon, $title, $intro, $rows ) {
	?>
	<section class="wpcc-panel">
		<?php wpcc_card_title( $title, $intro, $icon ); ?>
		<dl>
			<?php foreach ( $rows as $name => $value ) : ?>
				<div><dt><?php echo esc_html( $name ); ?></dt><dd><?php echo esc_html( $value ); ?></dd></div>
			<?php endforeach; ?>
		</dl>
	</section>
	<?php
}

function wpcc_environment() {
	$plugin = get_file_data( dirname( __DIR__ ) . '/wp-critical-css.php', array( 'version' => 'Version' ) );
	return array(
		'WP Critical CSS' => $plugin['version'],
		'WordPress'       => get_bloginfo( 'version' ),
		'PHP'             => PHP_VERSION,
		'PHP Sodium'      => wpcc_available( function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' ) ),
		'WP Rocket'       => wpcc_available( function_exists( 'rocket_clean_files' ) ),
		'Elementor'       => wpcc_available( defined( 'ELEMENTOR_VERSION' ) ),
		'WPML'            => wpcc_available( defined( 'ICL_SITEPRESS_VERSION' ) ),
	);
}

function wpcc_available( $active ) {
	return $active ? __( 'Detected', 'wp-critical-css' ) : __( 'Not detected', 'wp-critical-css' );
}

function wpcc_diagnostics() {
	$probe = wpcc_cached_probe();
	$queue = wpcc_status_summary( $probe );
	$queue[ __( 'Generator version', 'wp-critical-css' ) ] = empty( $probe['version'] ) ? __( 'Unknown', 'wp-critical-css' ) : $probe['version'];
	$queue[ __( 'Latest release', 'wp-critical-css' ) ]    = wpcc_release_status();
	$queue['HTTP /status']                                 = empty( $probe['code'] ) ? '—' : $probe['code'];
	$queue[ __( 'Checked', 'wp-critical-css' ) ]           = $probe ? wp_date( 'Y-m-d H:i:s', $probe['time'] ) : '—';
	list( $pending, $late )                                = wpcc_cron_status();
	$external = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	?>
	<div class="wpcc-cards">
		<?php
		wpcc_facts( 'admin-generic', __( 'Generator', 'wp-critical-css' ), wpcc_probe_advice( $probe ), $queue );
		wpcc_facts(
			'clock',
			__( 'Scheduled jobs', 'wp-critical-css' ),
			$late ? __( 'Jobs are overdue. Check the system scheduler or WP-Cron before retrying.', 'wp-critical-css' ) : __( 'WordPress schedules requests before the generator accepts them. This count includes retries.', 'wp-critical-css' ),
			array(
				'WP-Cron'                              => $external ? __( 'External runner required', 'wp-critical-css' ) : __( 'Page load trigger enabled', 'wp-critical-css' ),
				__( 'Pending requests', 'wp-critical-css' ) => $pending,
				__( 'Overdue by 5 min', 'wp-critical-css' ) => $late,
				__( 'Automatic requests', 'wp-critical-css' ) => get_option( 'wpcc_disable_auto' ) ? __( 'Paused', 'wp-critical-css' ) : wpcc_choices( 'scope' )[ wpcc_choice( 'scope' ) ],
				__( 'Start delay', 'wp-critical-css' ) => wpcc_choices( 'delay' )[ wpcc_choice( 'delay' ) ],
			)
		);
		wpcc_facts(
			'performance',
			__( 'Delivery limits', 'wp-critical-css' ),
			__( 'Progress and delivery requests share the same write limit. Check Activity log for incomplete renders.', 'wp-critical-css' ),
			array(
				__( 'CSS per viewport', 'wp-critical-css' ) => size_format( WPCC_RECEIVER_MAX_CSS_BYTES ),
				__( 'Writes per window', 'wp-critical-css' ) => WPCC_RECEIVER_RATE_LIMIT,
				__( 'Window (seconds)', 'wp-critical-css' ) => WPCC_RECEIVER_RATE_WINDOW,
				__( 'Response timeout', 'wp-critical-css' ) => wpcc_choices( 'timeout' )[ wpcc_choice( 'timeout' ) ],
				__( 'Credentials', 'wp-critical-css' ) => false === get_option( 'wpcc_connection', false ) ? 'wp-config.php' : __( 'Encrypted in WordPress', 'wp-critical-css' ),
			)
		);
		wpcc_facts( 'desktop', __( 'Environment', 'wp-critical-css' ), __( 'Installed versions and integration checks for this site.', 'wp-critical-css' ), wpcc_environment() );
		?>
	</div>
	<?php
}

function wpcc_help() {
	$repo  = 'https://github.com/solarssk/wp-critical-css';
	$lines = array();
	foreach ( wpcc_environment() as $name => $value ) {
		$lines[] = $name . ': ' . $value;
	}
	?>
	<section class="wpcc-panel">
		<?php wpcc_card_title( __( 'Report a bug', 'wp-critical-css' ), __( 'Check existing issues before opening a new report on GitHub.', 'wp-critical-css' ), 'flag' ); ?>
		<div class="wpcc-report">
			<label for="wpcc-report"><?php esc_html_e( 'Environment summary', 'wp-critical-css' ); ?></label>
			<p><?php esc_html_e( 'Review before sharing. This summary excludes site URLs, secrets, page titles and logs.', 'wp-critical-css' ); ?></p>
			<textarea id="wpcc-report" readonly rows="7" dir="ltr"><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea>
		</div>
		<footer class="wpcc-actions">
			<a href="<?php echo esc_url( $repo . '/issues' ); ?>"><?php esc_html_e( 'Search issues', 'wp-critical-css' ); ?></a>
			<button class="button" type="button" id="wpcc-copy" hidden data-copied="<?php esc_attr_e( 'Copied', 'wp-critical-css' ); ?>"><?php esc_html_e( 'Copy summary', 'wp-critical-css' ); ?></button>
			<a class="button button-primary" href="<?php echo esc_url( $repo . '/issues/new?template=bug.yml' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Report a bug', 'wp-critical-css' ); ?></a>
		</footer>
	</section>
	<div class="wpcc-cards">
		<section class="wpcc-panel">
			<?php wpcc_card_title( __( 'Documentation', 'wp-critical-css' ), __( 'Check setup steps, service configuration and delivery errors.', 'wp-critical-css' ), 'book-alt' ); ?>
			<footer class="wpcc-actions">
				<a href="<?php echo esc_url( $repo . '/wiki/Troubleshooting' ); ?>"><?php esc_html_e( 'Troubleshooting', 'wp-critical-css' ); ?></a>
				<a class="button" href="<?php echo esc_url( $repo . '/wiki' ); ?>"><?php esc_html_e( 'Open wiki', 'wp-critical-css' ); ?></a>
			</footer>
		</section>
		<section class="wpcc-panel">
			<?php wpcc_card_title( __( 'Security reports', 'wp-critical-css' ), __( 'Use the private reporting channel for suspected vulnerabilities. Never post credentials in public issues.', 'wp-critical-css' ), 'shield' ); ?>
			<footer class="wpcc-actions"><a class="button" href="<?php echo esc_url( $repo . '/security/policy' ); ?>"><?php esc_html_e( 'Security policy', 'wp-critical-css' ); ?></a></footer>
		</section>
	</div>
	<?php
}
