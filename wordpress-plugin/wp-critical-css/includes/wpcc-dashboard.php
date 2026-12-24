<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wpcc_panel_title() {
	return 'Critical CSS';
}

function wpcc_admin_url() {
	return admin_url( 'options-general.php?page=wpcc' );
}

function wpcc_settings_link( $links ) {
	if ( current_user_can( 'manage_options' ) ) {
		array_unshift( $links, '<a href="' . esc_url( wpcc_admin_url() ) . '">' . esc_html__( 'Settings', 'wp-critical-css' ) . '</a>' );
	}
	return $links;
}

function wpcc_register_dashboard() {
	$hook = add_options_page( wpcc_panel_title(), wpcc_panel_title(), 'manage_options', 'wpcc', 'wpcc_dashboard' );
	add_action( 'load-' . $hook, 'wpcc_dashboard_assets' );
}

function wpcc_dashboard_assets() {
	wp_enqueue_script( 'wpcc-dashboard', plugins_url( 'assets/dashboard.js', dirname( __DIR__ ) . '/wp-critical-css.php' ), array(), '0.3.2', true );
	wp_enqueue_style( 'wpcc-dashboard', plugins_url( 'assets/dashboard.css', dirname( __DIR__ ) . '/wp-critical-css.php' ), array(), '0.3.2' );
}

add_action( 'admin_menu', 'wpcc_register_dashboard' );

function wpcc_probe_identity( $pair ) {
	return hash_hmac( 'sha256', wp_json_encode( $pair ), wpcc_connection_key() );
}

function wpcc_cached_probe() {
	$result = get_transient( 'wpcc_probe' );
	if ( ! is_string( $result['identity'] ?? null ) || ! hash_equals( wpcc_probe_identity( wpcc_connection() ), $result['identity'] ) ) {
		return false;
	}
	return $result;
}

function wpcc_probe( $candidate = null ) {
	// Bind the result to the pair actually sent, even if a concurrent save finishes first.
	$pair     = $candidate ?? wpcc_connection();
	$start    = microtime( true );
	$response = wpcc_generator_request( null, $pair );
	$data     = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$code     = (int) wp_remote_retrieve_response_code( $response );
	$valid    = 200 === $code && 'ok' === ( $data['status'] ?? '' )
		&& is_int( $data['queueLength'] ?? null ) && is_int( $data['capacity'] ?? null )
		&& $data['queueLength'] >= 0 && $data['capacity'] > 0;
	$result   = array(
		'identity' => wpcc_probe_identity( $pair ),
		'ok'       => $valid,
		'code'     => $code,
		'length'   => $valid ? $data['queueLength'] : 0,
		'version'  => $valid ? wpcc_stable_version( $data['version'] ?? '' ) : '',
		'capacity' => $valid ? $data['capacity'] : 0,
		'time'     => time(),
		'elapsed'  => (int) round( ( microtime( true ) - $start ) * 1000 ),
	);
	if ( null === $candidate ) {
		set_transient( 'wpcc_probe', $result, 5 * MINUTE_IN_SECONDS );
	}
	return $result;
}

function wpcc_health_checks( $tests ) {
	$tests['async']['wpcc_generator'] = array(
		'label'             => __( 'Critical CSS generator', 'wp-critical-css' ),
		'test'              => 'wpcc_generator',
		'async_direct_test' => 'wpcc_health_result',
	);
	return $tests;
}

function wpcc_health_result() {
	$result = wpcc_cached_probe();
	if ( ! $result ) {
		$result = wpcc_probe();
	}
	return array(
		'label'       => $result['ok'] ? __( 'Critical CSS generator connected', 'wp-critical-css' ) : __( 'Check the Critical CSS generator connection', 'wp-critical-css' ),
		'status'      => $result['ok'] ? 'good' : 'recommended',
		'badge'       => array(
			'label' => __( 'Performance', 'wp-critical-css' ),
			'color' => 'blue',
		),
		'description' => '<p>' . esc_html__( 'Checks authenticated access to the generator queue. Rendering and delivery are separate steps.', 'wp-critical-css' ) . '</p>',
		'actions'     => '',
		'test'        => 'wpcc_generator',
	);
}

function wpcc_health_ajax() {
	check_ajax_referer( 'health-check-site-status' );
	if ( ! current_user_can( 'view_site_health_checks' ) ) {
		wp_send_json_error( null, 403 );
	}
	wp_send_json_success( wpcc_health_result() );
}

add_filter( 'site_status_tests', 'wpcc_health_checks' );
add_action( 'wp_ajax_health-check-wpcc-generator', 'wpcc_health_ajax' );

function wpcc_post_snapshot( $post_id ) {
	// Only pages can be static homepages. Resolving post links can query categories per row.
	$prefix  = 'page' === get_post_type( $post_id ) ? wpcc_front_page_option_prefix( wpcc_webhook_permalink( $post_id ) ) : '';
	$read    = static function ( $key ) use ( $prefix, $post_id ) {
		return $prefix ? get_option( $prefix . $key, '' ) : get_post_meta( $post_id, '_wpcc_critical_css_' . $key, true );
	};
	$mobile  = strlen( (string) $read( 'mobile' ) );
	$desktop = strlen( (string) $read( 'desktop' ) );
	$stamp   = (int) $read( 'generated_at' );
	$partial = $prefix ? get_option( $prefix . 'partial' ) : get_post_meta( $post_id, '_wpcc_partial', true );
	$phase   = wpcc_job( $post_id )[0];
	$state   = 'legacy' === $phase ? 'scheduled' : $phase;
	$asked   = (int) get_post_meta( $post_id, '_wpcc_requested', true );
	if ( get_post_meta( $post_id, '_wpcc_excluded', true ) ) {
		$state = 'excluded';
	} elseif ( ! $state ) {
		$state = $mobile || $desktop ? 'partial' : 'missing';
		if ( $mobile && $desktop && ! $partial ) {
			$state = 'ready';
		}
	} elseif ( 'failed' !== $state && time() - $asked > HOUR_IN_SECONDS ) {
		$state = 'overdue';
	}
	return compact( 'state', 'mobile', 'desktop', 'stamp', 'prefix' );
}

function wpcc_state_labels() {
	return array(
		'ready'     => __( 'Ready', 'wp-critical-css' ),
		'missing'   => __( 'Missing', 'wp-critical-css' ),
		'partial'   => __( 'Partial', 'wp-critical-css' ),
		'failed'    => __( 'Failed', 'wp-critical-css' ),
		'retry'     => __( 'Retry scheduled', 'wp-critical-css' ),
		'scheduled' => __( 'Scheduled', 'wp-critical-css' ),
		'sending'   => __( 'Sending', 'wp-critical-css' ),
		'running'   => __( 'Rendering', 'wp-critical-css' ),
		'queued'    => __( 'Queued', 'wp-critical-css' ),
		'overdue'   => __( 'No confirmation', 'wp-critical-css' ),
		'excluded'  => __( 'Excluded', 'wp-critical-css' ),
	);
}

function wpcc_purge_url( $url ) {
	if ( $url && function_exists( 'rocket_clean_files' ) && ! get_option( 'wpcc_disable_purge' ) ) {
		rocket_clean_files( array( $url ) );
	}
}

function wpcc_apply_action( $post_id, $operation, $delay = 0 ) {
	if ( ! wpcc_receiver_post_is_eligible( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	if ( 'generate' === $operation ) {
		return wpcc_configured()
			&& ! get_post_meta( $post_id, '_wpcc_excluded', true ) && wpcc_queue_post( $post_id, $delay );
	}
	$url    = wpcc_webhook_permalink( $post_id );
	$prefix = wpcc_front_page_option_prefix( $url );
	return wpcc_change_post_css( $post_id, $operation, $url, $prefix );
}

function wpcc_change_post_css( $post_id, $operation, $url, $prefix ) {
	if ( 'clear' === $operation ) {
		foreach ( array( 'mobile', 'desktop', 'shared_plan', 'generated_at' ) as $key ) {
			if ( $prefix ) {
				delete_option( $prefix . $key );
			} else {
				delete_post_meta( $post_id, '_wpcc_critical_css_' . $key );
			}
		}
		if ( $prefix ) {
			delete_option( $prefix . 'partial' );
		}
		delete_post_meta( $post_id, '_wpcc_partial' );
	} elseif ( 'exclude' === $operation || 'include' === $operation ) {
		update_post_meta( $post_id, '_wpcc_excluded', (int) ( 'exclude' === $operation ) );
	} else {
		return false;
	}
	wpcc_cancel_events( $post_id, wpcc_job( $post_id )[1] );
	delete_post_meta( $post_id, '_wpcc_state' );
	wpcc_purge_url( $url );
	return true;
}

function wpcc_handle_actions() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Access denied.', 'wp-critical-css' ) );
	}
	check_admin_referer( 'wpcc_manage' );
	$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
	$ids       = isset( $_POST['items'] ) ? array_unique( array_map( 'absint', (array) wp_unslash( $_POST['items'] ) ) ) : array();
	$handles   = isset( $_POST['wpcc_handles'] ) ? sanitize_text_field( wp_unslash( $_POST['wpcc_handles'] ) ) : '';
	$flags     = array();
	foreach ( array( 'disable_purge', 'disable_defer', 'disable_auto', 'check_releases' ) as $key ) {
		$flags[ $key ] = (int) isset( $_POST[ $key ] );
	}
	$flags['scope']   = isset( $_POST['wpcc_scope'] ) ? sanitize_key( wp_unslash( $_POST['wpcc_scope'] ) ) : 'all';
	$flags['delay']   = isset( $_POST['wpcc_delay'] ) ? absint( $_POST['wpcc_delay'] ) : 0;
	$flags['timeout'] = isset( $_POST['wpcc_timeout'] ) ? absint( $_POST['wpcc_timeout'] ) : 3;
	$done             = wpcc_process_selection( $operation, $ids, $handles, $flags );
	$target           = wpcc_admin_url();
	if ( 'settings' === $operation ) {
		$target = add_query_arg( 'tab', 'settings', $target );
	} elseif ( 'probe' === $operation && isset( $_POST['wpcc_connection_check'] ) ) {
		$target = add_query_arg( 'tab', 'connection', $target );
	} elseif ( 'probe' === $operation && isset( $_POST['wpcc_diagnose'] ) ) {
		$target = add_query_arg( 'tab', 'diagnostics', $target );
	}
	wp_safe_redirect( null === $done ? $target : add_query_arg( 'wpcc_done', $done, $target ) );
	exit;
}

// Compare the saved rules as a set. Ordering and whitespace do not change HTML.
function wpcc_stylesheet_rules() {
	$names = (array) get_option( 'wpcc_blocking_handles', array() );
	sort( $names, SORT_STRING );
	return array( (bool) get_option( 'wpcc_disable_defer' ), $names );
}

function wpcc_save_settings( $handles, $flags ) {
	if ( (bool) get_option( 'wpcc_check_releases' ) !== ! empty( $flags['check_releases'] ) ) {
		delete_site_transient( 'update_plugins' );
	}
	$before = wpcc_stylesheet_rules();
	foreach ( array( 'scope', 'delay', 'timeout' ) as $name ) {
		if ( isset( $flags[ $name ] ) ) {
			update_option( 'wpcc_' . $name, wpcc_choice( $name, $flags[ $name ] ) );
		}
	}
	foreach ( array( 'disable_purge', 'disable_defer', 'disable_auto', 'check_releases' ) as $key ) {
		update_option( 'wpcc_' . $key, $flags[ $key ] ?? 0 );
	}
	$names = array_filter( array_map( 'trim', explode( ',', $handles ) ) );
	update_option( 'wpcc_blocking_handles', array_slice( array_unique( $names ), 0, 100 ) );
	if ( wpcc_stylesheet_rules() === $before ) {
		return 1;
	}

	// Any cached page may contain the old stylesheet tags. Purge once after both writes.
	if ( get_option( 'wpcc_disable_purge' ) || ! function_exists( 'rocket_clean_domain' ) ) {
		return 'manual';
	}
	rocket_clean_domain();
	return 1;
}

function wpcc_process_selection( $operation, $ids, $handles, $flags = array() ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return 0;
	}
	$done = 0;
	if ( 'probe' === $operation ) {
		wpcc_probe();
		$done = null;
	} elseif ( 'settings' === $operation ) {
		$done = wpcc_save_settings( $handles, $flags );
	} elseif ( count( $ids ) <= 50 ) {
		foreach ( $ids as $post_id ) {
			// Space out large regeneration batches without delaying a single retry.
			$done += (int) wpcc_apply_action( $post_id, $operation, 30 * intdiv( $done, 10 ) );
		}
	}
	return $done;
}

add_action( 'admin_post_wpcc_manage', 'wpcc_handle_actions' );

function wpcc_form_fields() {
	wp_nonce_field( 'wpcc_manage' );
	echo '<input type="hidden" name="action" value="wpcc_manage">';
}

function wpcc_editor_box( $post ) {
	if ( ! current_user_can( 'manage_options' ) || ! wpcc_receiver_post_is_eligible( $post->ID ) ) {
		return;
	}
	$row = wpcc_post_snapshot( $post->ID );
	echo '<p><strong>' . esc_html( wpcc_state_labels()[ $row['state'] ] ) . '</strong></p>';
	echo '<p>' . esc_html( size_format( $row['mobile'], 1 ) . ' / ' . size_format( $row['desktop'], 1 ) ) . '</p>';
	echo '<a class="button" href="' . esc_url( add_query_arg( 'wpcc_post', $post->ID, wpcc_admin_url() ) ) . '">' . esc_html__( 'Manage Critical CSS', 'wp-critical-css' ) . '</a>';
}

function wpcc_register_editor_box() {
	if ( current_user_can( 'manage_options' ) ) {
		add_meta_box( 'wpcc-status', wpcc_panel_title(), 'wpcc_editor_box', array( 'post', 'page' ), 'side' );
	}
}

add_action( 'add_meta_boxes', 'wpcc_register_editor_box' );

function wpcc_setup_guide() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only setup navigation.
	if ( isset( $_GET['tab'] ) && 'help' === $_GET['tab'] ) {
		echo '<p><a href="' . esc_url( wpcc_admin_url() ) . '">' . esc_html__( 'Back to setup', 'wp-critical-css' ) . '</a></p>';
		wpcc_help();
		return;
	}
	wpcc_connection_notice();
	wpcc_connection_form();
	echo '<p><a href="' . esc_url( add_query_arg( 'tab', 'help', wpcc_admin_url() ) ) . '">' . esc_html__( 'Help and bug reports', 'wp-critical-css' ) . '</a></p>';
}

function wpcc_action_notice( $done ) {
	?>
	<?php if ( 'manual' === $done ) : ?>
		<output><?php esc_html_e( 'Settings saved. Clear your page cache and any cached HTML on your CDN to apply the new stylesheet rules.', 'wp-critical-css' ); ?></output>
	<?php elseif ( 0 === $done ) : ?>
		<p role="alert"><?php esc_html_e( 'No changes applied. Check the selection, exclusions and generator configuration.', 'wp-critical-css' ); ?></p>
	<?php elseif ( null !== $done ) : ?>
		<output><?php echo esc_html__( 'Actions completed', 'wp-critical-css' ) . ' · ' . esc_html( $done ); ?></output>
	<?php endif; ?>
	<?php
}

function wpcc_dashboard() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! wpcc_configured() ) {
		echo '<div class="wrap wpcc wpcc-first-run"><hr class="wp-header-end"><header><h1><bdi dir="ltr">WP Critical CSS</bdi></h1></header>';
		wpcc_setup_guide();
		echo '</div>';
		return;
	}
	wpcc_connected_dashboard();
}

function wpcc_connected_dashboard() {
	list( $page_num, $search, $selected, $done ) = wpcc_table_filters();

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab.
	$tab      = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
	$probe    = wpcc_cached_probe();
	$endpoint = admin_url( 'admin-post.php' );
	$summary  = wpcc_status_summary( $probe );
	?>
	<div class="wrap wpcc">
		<hr class="wp-header-end">
		<header><h1><bdi dir="ltr">WP Critical CSS</bdi></h1>
			<?php if ( '' === $tab || 'diagnostics' === $tab ) : ?>
				<?php wpcc_probe_button( $tab ); ?>
			<?php endif; ?>
		</header>
		<?php
		wpcc_tabs( $tab );
		wpcc_connection_notice();
		if ( wpcc_render_tab( $tab, $page_num, $search, $done ) ) {
			echo '</div>';
			return;
		}
		?>
		<?php wpcc_action_notice( $done ); ?>
		<section class="wpcc-status">
			<?php foreach ( $summary as $label => $value ) : ?>
				<div><small><?php echo esc_html( $label ); ?></small><strong><bdi><?php echo esc_html( $value ); ?></bdi></strong></div>
			<?php endforeach; ?>
			<?php if ( $probe ) : ?>
				<small class="wpcc-checked"><?php echo esc_html__( 'Queue checked', 'wp-critical-css' ) . ' · ' . esc_html( wp_date( 'H:i:s', $probe['time'] ) ); ?></small>
			<?php endif; ?>
		</section>
		<?php
		wpcc_overview_table( $page_num, $search, $selected, $endpoint );
		?>
	</div>
	<?php
}

function wpcc_overview_table( $page_num, $search, $selected, $endpoint ) {
	$languages = (array) apply_filters( 'wpml_active_languages', array(), 'skip_missing=0' );
	$group     = $languages ? wpcc_translation_ids() : array();
	$all       = $languages && 'all' === apply_filters( 'wpml_current_language', null );
	$limit     = $all ? max( 1, intdiv( 50, count( $languages ) ) ) : 0;
	$size      = wpcc_page_size( false, $limit );
	$page_url  = add_query_arg( 's', rawurlencode( $search ), wpcc_admin_url() );
	if ( $all ) {
		$page_url = add_query_arg( 'lang', 'all', $page_url );
	}
	$back = add_query_arg( 'paged', $page_num, add_query_arg( 'rows', $size, $page_url ) );
	$list = wpcc_overview_query( $group, $size, $page_num, $selected, $search, $all );
	?>
	<section class="wpcc-panel">
		<header class="wpcc-toolbar">
			<div class="wpcc-selection">
				<label hidden><input type="checkbox" id="wpcc-all"><span class="screen-reader-text"><?php esc_html_e( 'Select all on this page', 'wp-critical-css' ); ?></span></label>
				<h2><span class="dashicons dashicons-list-view" aria-hidden="true"></span><span><?php echo esc_html( wpcc_list_title( $group, $list ) ); ?><span class="wpcc-total"><?php echo esc_html( number_format_i18n( $list->found_posts ) ); ?></span></span></h2>
				<span aria-live="polite" class="wpcc-count" data-label="<?php esc_attr_e( 'Selected', 'wp-critical-css' ); ?>"></span>
			</div>
			<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
				<input type="hidden" name="page" value="wpcc">
				<input type="hidden" name="rows" value="<?php echo esc_attr( $size ); ?>">
				<?php if ( $all ) : ?>
					<input type="hidden" name="lang" value="all">
				<?php endif; ?>
				<input type="search" dir="auto" name="s" aria-label="<?php esc_attr_e( 'Search posts and pages', 'wp-critical-css' ); ?>" placeholder="<?php esc_attr_e( 'Title or keyword', 'wp-critical-css' ); ?>" value="<?php echo esc_attr( $search ); ?>">
				<button class="button"><?php esc_html_e( 'Search', 'wp-critical-css' ); ?></button>
			</form>
			<form class="wpcc-bulk" id="wpcc-batch" method="post" action="<?php echo esc_url( $endpoint ); ?>">
				<?php wpcc_form_fields(); ?>
				<select name="operation" aria-label="<?php esc_attr_e( 'Action for selected posts', 'wp-critical-css' ); ?>">
					<option value="generate"><?php esc_html_e( 'Regenerate', 'wp-critical-css' ); ?></option>
					<option value="exclude"><?php esc_html_e( 'Exclude', 'wp-critical-css' ); ?></option>
					<option value="include"><?php esc_html_e( 'Include', 'wp-critical-css' ); ?></option>
					<option value="clear"><?php esc_html_e( 'Clear stored CSS', 'wp-critical-css' ); ?></option>
				</select>
				<button class="button button-primary"><?php esc_html_e( 'Apply', 'wp-critical-css' ); ?></button>
			</form>
		</header>
		<div class="wpcc-scroll">
			<table class="widefat wpcc-posts">
				<thead><tr>
					<th><?php esc_html_e( 'Title', 'wp-critical-css' ); ?></th>
					<th><?php esc_html_e( 'Status', 'wp-critical-css' ); ?></th>
					<?php if ( $languages ) : ?>
						<th class="wpcc-language"><?php esc_html_e( 'Language', 'wp-critical-css' ); ?></th>
					<?php endif; ?>
					<th><?php esc_html_e( 'Mobile', 'wp-critical-css' ); ?></th>
					<th><?php esc_html_e( 'Desktop', 'wp-critical-css' ); ?></th>
					<th><?php esc_html_e( 'Generated', 'wp-critical-css' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( ! $list->posts ) : ?>
					<tr><td colspan="<?php echo $languages ? 6 : 5; ?>"><?php esc_html_e( 'No published posts or pages found.', 'wp-critical-css' ); ?></td></tr>
				<?php endif; ?>
				<?php wpcc_dashboard_rows( $list, $selected, $languages, $group ? null : $back ); ?>
				</tbody>
			</table>
		</div>
		<?php if ( $group ) : ?>
			<footer class="wpcc-pages"><a href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Back to posts and pages', 'wp-critical-css' ); ?></a></footer>
		<?php else : ?>
			<?php wpcc_pagination( $page_num, $list->found_posts, $page_url, false, $limit ); ?>
		<?php endif; ?>
	</section>
	<?php
}

// Elementor can finish a document save after the normal save_post hook.
function wpcc_elementor_saved( $document ) {
	$post_id = $document->get_main_id();
	$post    = get_post( $post_id );
	if ( $post && wpcc_receiver_post_is_eligible( $post_id ) ) {
		wpcc_schedule_notify( $post_id, $post, true );
	}
}

add_action( 'elementor/document/after_save', 'wpcc_elementor_saved' );

function wpcc_sizes( $log, $limit = 0 ) {
	if ( $limit ) {
		return array_values( array_unique( array( min( 5, $limit ), min( 10, $limit ), min( 15, $limit ), $limit ) ) );
	}
	return $log ? array( 15, 25, 50 ) : array( 10, 15, 25, 50 );
}

function wpcc_default_size( $log ) {
	return $log ? 15 : 25;
}

function wpcc_page_size( $log = false, $limit = 0 ) {
	$default = $limit ? $limit : wpcc_default_size( $log );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination with an explicit allowlist.
	$size = isset( $_GET['rows'] ) ? absint( $_GET['rows'] ) : $default;
	return in_array( $size, wpcc_sizes( $log, $limit ), true ) ? $size : $default;
}

function wpcc_pagination( $page_num, $count, $page_url, $log = false, $limit = 0 ) {
	$size  = wpcc_page_size( $log, $limit );
	$total = max( 1, (int) ceil( $count / $size ) );
	$first = ( $page_num - 1 ) * $size + 1;
	$last  = min( $page_num * $size, $count );
	$url   = add_query_arg( 'rows', $size, $page_url );
	wp_parse_str( wp_parse_url( $page_url, PHP_URL_QUERY ), $filters );
	?>
	<footer class="wpcc-pages">
		<span>
			<?php
			$range = $first > $last ? '0' : number_format_i18n( $first ) . '–' . number_format_i18n( $last );
			/* translators: 1: visible row range, 2: matching row count. */
			echo esc_html( sprintf( __( '%1$s of %2$s', 'wp-critical-css' ), $range, number_format_i18n( $count ) ) );
			?>
		</span>
		<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
			<?php foreach ( $filters as $key => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php endforeach; ?>
			<label for="wpcc-rows"><?php echo esc_html( $limit ? __( 'Groups per page', 'wp-critical-css' ) : __( 'Rows per page', 'wp-critical-css' ) ); ?></label>
			<select name="rows" id="wpcc-rows">
				<?php foreach ( wpcc_sizes( $log, $limit ) as $rows ) : ?>
					<option value="<?php echo esc_attr( $rows ); ?>" <?php selected( $size, $rows ); ?>><?php echo esc_html( $rows ); ?></option>
				<?php endforeach; ?>
			</select>
			<noscript><button class="button"><?php esc_html_e( 'Apply', 'wp-critical-css' ); ?></button></noscript>
		</form>
		<nav aria-label="<?php esc_attr_e( 'Pagination', 'wp-critical-css' ); ?>">
			<?php wpcc_page_link( $url, min( $total, $page_num - 1 ), __( 'Previous', 'wp-critical-css' ) ); ?>
			<?php if ( $total > 5 ) : ?>
				<form class="wpcc-jump" method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
					<?php foreach ( $filters as $key => $value ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
					<?php endforeach; ?>
					<input type="hidden" name="rows" value="<?php echo esc_attr( $size ); ?>">
					<input type="number" name="paged" aria-label="<?php esc_attr_e( 'Go to page', 'wp-critical-css' ); ?>" min="1" max="<?php echo esc_attr( $total ); ?>" value="<?php echo esc_attr( min( $page_num, $total ) ); ?>" required>
					<span><?php echo esc_html( '/ ' . number_format_i18n( $total ) ); ?></span>
					<button class="button"><?php esc_html_e( 'Go', 'wp-critical-css' ); ?></button>
				</form>
			<?php else : ?>
				<span>
					<?php
					/* translators: 1: current page, 2: total pages. */
					echo esc_html( sprintf( __( 'Page %1$s of %2$s', 'wp-critical-css' ), number_format_i18n( min( $total, $page_num ) ), number_format_i18n( $total ) ) );
					?>
				</span>
			<?php endif; ?>
			<?php wpcc_page_link( $url, $page_num < $total ? $page_num + 1 : 0, __( 'Next', 'wp-critical-css' ) ); ?>
		</nav>
	</footer>
	<?php
}

function wpcc_page_link( $url, $page, $label ) {
	if ( $page ) {
		echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page, $url ) ) . '">' . esc_html( $label ) . '</a>';
	} else {
		echo '<button class="button" disabled>' . esc_html( $label ) . '</button>';
	}
}

function wpcc_status_summary( $probe ) {
	$last   = (int) get_option( 'wpcc_last_delivery' );
	$status = __( 'Not checked', 'wp-critical-css' );
	if ( $probe ) {
		$status = $probe['ok'] ? __( 'Connected', 'wp-critical-css' ) : __( 'Check connection', 'wp-critical-css' ) . ' (' . $probe['code'] . ')';
	}
	return array(
		__( 'Generator', 'wp-critical-css' )     => $status,
		__( 'Queue', 'wp-critical-css' )         => ! empty( $probe['ok'] ) ? $probe['length'] . ' / ' . $probe['capacity'] : '—',
		__( 'Last delivery', 'wp-critical-css' ) => $last ? wp_date( 'Y-m-d H:i', $last ) : '—',
	);
}

function wpcc_generated_time( $stamp ) {
	if ( ! $stamp ) {
		echo '—';
		return;
	}
	?>
	<bdi class="wpcc-full" dir="ltr"><?php echo esc_html( wp_date( 'Y-m-d H:i', $stamp ) ); ?></bdi>
	<span class="wpcc-caption"><?php echo esc_html( wp_date( 'M j, H:i', $stamp ) ); ?></span>
	<?php
}

// Resolve only the requested family. Loading WPML translations for every row adds one query per post.
function wpcc_translation_ids() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language view.
	$id   = isset( $_GET['wpcc_group'] ) ? absint( $_GET['wpcc_group'] ) : 0;
	$type = $id ? get_post_type( $id ) : '';
	if ( ! in_array( $type, array( 'post', 'page' ), true ) || 'publish' !== get_post_status( $id ) ) {
		return array();
	}
	$element = 'post_' . $type;
	$trid    = apply_filters( 'wpml_element_trid', null, $id, $element );
	$family  = $trid ? apply_filters( 'wpml_get_element_translations', array(), $trid, $element ) : array();
	$ids     = array();
	foreach ( (array) $family as $member ) {
		if ( 'publish' === ( $member->post_status ?? '' ) ) {
			$ids[ absint( $member->element_id ) ] = empty( $member->original ) ? 1 : 0;
		}
	}
	asort( $ids );
	return isset( $ids[ $id ] ) ? array_keys( $ids ) : array();
}

function wpcc_list_title( $group, $data ) {
	if ( $group ) {
		return __( 'Translations', 'wp-critical-css' );
	}
	return $data->get( 'wpcc_families' ) ? __( 'Article groups', 'wp-critical-css' ) : __( 'Posts and pages', 'wp-critical-css' );
}

// Use WPML's existing join only for these two queries. Page the matching translation
// groups first, then load their published members without splitting a group at a page break.
function wpcc_family_clauses( $clauses, $query ) {
	global $wpdb;
	if ( ! $query->get( 'wpcc_family_query' ) || ! preg_match( '/\bwpml_translations\s+ON\b/i', $clauses['join'] ) ) {
		return $clauses;
	}
	$query->set( 'wpcc_families', true );
	$ids = $query->get( 'wpcc_family_ids' );
	if ( ! $ids ) {
		$clauses['fields']  = 'wpml_translations.trid AS ID';
		$clauses['groupby'] = 'wpml_translations.trid';
		$clauses['orderby'] = "MAX({$wpdb->posts}.post_modified) DESC, MAX({$wpdb->posts}.ID) DESC";
	} else {
		$numbers            = implode( ',', array_map( 'absint', $ids ) );
		$clauses['where']  .= " AND wpml_translations.trid IN ($numbers)";
		$clauses['orderby'] = "FIELD(wpml_translations.trid, $numbers), wpml_translations.source_language_code IS NOT NULL, wpml_translations.language_code";
	}
	return $clauses;
}

function wpcc_family_query( $args ) {
	$args['wpcc_family_query'] = true;
	$args['cache_results']     = false;
	$args['fields']            = 'ids';
	add_filter( 'posts_clauses', 'wpcc_family_clauses', 100, 2 );
	try {
		$index = new WP_Query( $args );
		if ( ! $index->get( 'wpcc_families' ) ) {
			return null;
		}
		if ( ! $index->posts ) {
			return $index;
		}
		$args['fields']          = 'all';
		$args['wpcc_family_ids'] = $index->posts;
		$args['posts_per_page']  = 50;
		$args['paged']           = 1;
		$args['s']               = '';
		$args['no_found_rows']   = true;
		$list                    = new WP_Query( $args );
		$list->found_posts       = $index->found_posts;
		return $list->get( 'wpcc_families' ) ? $list : null;
	} finally {
		remove_filter( 'posts_clauses', 'wpcc_family_clauses', 100 );
	}
}

function wpcc_overview_query( $group, $size, $page_num, $selected, $search, $all ) {
	$args = array(
		'post_type'           => array( 'post', 'page' ),
		'post_status'         => 'publish',
		'ignore_sticky_posts' => true,
	);
	if ( $group ) {
		$args['post__in']       = $group;
		$args['orderby']        = 'post__in';
		$args['posts_per_page'] = 50;
		$previous               = apply_filters( 'wpml_current_language', null );
		do_action( 'wpml_switch_language', 'all' );
		try {
			return new WP_Query( $args );
		} finally {
			do_action( 'wpml_switch_language', $previous );
		}
	}
	$args['posts_per_page'] = $size;
	$args['paged']          = $page_num;
	$args['orderby']        = array(
		'modified' => 'DESC',
		'ID'       => 'DESC',
	);
	$args['p']              = $selected;
	$args['s']              = $search;
	if ( $all && ! $selected ) {
		$families = wpcc_family_query( $args );
		if ( $families ) {
			return $families;
		}
	}
	return new WP_Query( $args );
}

function wpcc_child_rows( $data ) {
	$children = array();
	$previous = null;
	foreach ( $data->posts as $item ) {
		$trid = apply_filters( 'wpml_element_trid', null, $item->ID, 'post_' . $item->post_type );
		if ( $trid && $trid === $previous ) {
			$children[ $item->ID ] = true;
		}
		$previous = $trid;
	}
	return $children;
}

function wpcc_language_cell( $item, $languages, $back ) {
	$code = apply_filters(
		'wpml_element_language_code',
		null,
		array(
			'element_id'   => $item->ID,
			'element_type' => $item->post_type,
		)
	);
	$flag = $languages[ $code ]['country_flag_url'] ?? '';
	$link = $back && $code ? add_query_arg( 'wpcc_group', $item->ID, $back ) : '';
	?>
	<td class="wpcc-language">
		<?php if ( $link ) : ?>
			<a href="<?php echo esc_url( $link ); ?>" title="<?php esc_attr_e( 'View translations', 'wp-critical-css' ); ?>">
				<span class="screen-reader-text"><?php esc_html_e( 'View translations', 'wp-critical-css' ); ?> </span>
		<?php endif; ?>
		<?php if ( $flag ) : ?>
			<img width="18" height="12" alt="" src="<?php echo esc_url( set_url_scheme( $flag ) ); ?>">
		<?php endif; ?>
		<bdi><?php echo esc_html( $code ? strtoupper( $code ) : '—' ); ?></bdi>
		<?php if ( $link ) : ?>
			</a>
		<?php endif; ?>
	</td>
	<?php
}

function wpcc_row_status( $post_id, $row, $labels ) {
	?>
	<td><span class="wpcc-state wpcc-<?php echo esc_attr( $row['state'] ); ?>"><?php echo esc_html( $labels[ $row['state'] ] ); ?></span>
		<?php if ( in_array( $row['state'], array( 'failed', 'retry' ), true ) ) : ?>
			<?php $code = (int) get_post_meta( $post_id, '_wpcc_http_code', true ); ?>
			<?php if ( $code ) : ?>
				<small class="wpcc-full"><bdi>HTTP <?php echo esc_html( $code ); ?></bdi></small>
			<?php endif; ?>
			<a href="<?php echo esc_url( add_query_arg( 's', '%23' . $post_id, add_query_arg( 'tab', 'activity', wpcc_admin_url() ) ) ); ?>"><?php esc_html_e( 'Details', 'wp-critical-css' ); ?></a>
		<?php endif; ?>
	</td>
	<?php
}

function wpcc_dashboard_rows( $data, $selected, $languages, $back ) {
	$labels   = wpcc_state_labels();
	$children = $data->get( 'wpcc_families' ) || ! $back ? wpcc_child_rows( $data ) : array();
	foreach ( $data->posts as $item ) {
		$row = wpcc_post_snapshot( $item->ID );
		?>
		<tr class="<?php echo isset( $children[ $item->ID ] ) ? 'wpcc-child' : ''; ?>">
			<td><label><input type="checkbox" name="items[]" form="wpcc-batch" value="<?php echo esc_attr( $item->ID ); ?>" <?php checked( $selected, $item->ID ); ?>>
			<bdi><?php echo esc_html( '' === $item->post_title ? '#' . $item->ID : get_the_title( $item ) ); ?></bdi></label></td>
			<?php wpcc_row_status( $item->ID, $row, $labels ); ?>
			<?php
			if ( $languages ) {
				wpcc_language_cell( $item, $languages, $back );
			}
			?>
			<td><span class="wpcc-caption"><?php esc_html_e( 'Mobile', 'wp-critical-css' ); ?></span><bdi dir="ltr"><?php echo esc_html( $row['mobile'] ? size_format( $row['mobile'], 1 ) : '—' ); ?></bdi></td>
			<td><span class="wpcc-caption"><?php esc_html_e( 'Desktop', 'wp-critical-css' ); ?></span><bdi dir="ltr"><?php echo esc_html( $row['desktop'] ? size_format( $row['desktop'], 1 ) : '—' ); ?></bdi></td>
			<td><?php wpcc_generated_time( $row['stamp'] ); ?></td>
		</tr>
		<?php
	}
}

function wpcc_table_filters() {
	// Read-only table filters. All writes go through the nonce-protected admin-post handler.
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$page_num = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
	$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	$selected = isset( $_GET['wpcc_post'] ) ? absint( $_GET['wpcc_post'] ) : 0;
	$done     = isset( $_GET['wpcc_done'] ) ? sanitize_key( wp_unslash( $_GET['wpcc_done'] ) ) : null;
	if ( null !== $done && 'manual' !== $done ) {
		$done = absint( $done );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	return array( $page_num, $search, $selected, $done );
}
