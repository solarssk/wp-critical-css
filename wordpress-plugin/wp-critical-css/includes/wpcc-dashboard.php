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
	wp_enqueue_script( 'wpcc-dashboard', plugins_url( 'assets/dashboard.js', dirname( __DIR__ ) . '/wp-critical-css.php' ), array(), '0.3.0', true );
	wp_enqueue_style( 'wpcc-dashboard', plugins_url( 'assets/dashboard.css', dirname( __DIR__ ) . '/wp-critical-css.php' ), array(), '0.3.0' );
}

add_action( 'admin_menu', 'wpcc_register_dashboard' );

function wpcc_probe() {
	$response = wpcc_generator_request();
	$data     = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$code     = (int) wp_remote_retrieve_response_code( $response );
	$valid    = 200 === $code && 'ok' === ( $data['status'] ?? '' )
		&& is_int( $data['queueLength'] ?? null ) && is_int( $data['capacity'] ?? null )
		&& $data['queueLength'] >= 0 && $data['capacity'] > 0;
	$result   = array(
		'ok'       => $valid,
		'code'     => $code,
		'length'   => $valid ? $data['queueLength'] : 0,
		'capacity' => $valid ? $data['capacity'] : 0,
		'time'     => time(),
	);
	set_transient( 'wpcc_probe', $result, 5 * MINUTE_IN_SECONDS );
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
	$result = get_transient( 'wpcc_probe' );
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
	$prefix  = wpcc_front_page_option_prefix( wpcc_webhook_permalink( $post_id ) );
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

function wpcc_apply_action( $post_id, $operation ) {
	if ( ! wpcc_receiver_post_is_eligible( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	$url    = wpcc_webhook_permalink( $post_id );
	$prefix = wpcc_front_page_option_prefix( $url );
	if ( 'generate' === $operation ) {
		return defined( 'WPCC_SHARED_SECRET' ) && '' !== WPCC_SHARED_SECRET
			&& ! get_post_meta( $post_id, '_wpcc_excluded', true ) && wpcc_queue_post( $post_id );
	}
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
	foreach ( array( 'disable_purge', 'disable_defer', 'disable_auto' ) as $key ) {
		$flags[ $key ] = (int) isset( $_POST[ $key ] );
	}
	$done = wpcc_process_selection( $operation, $ids, $handles, $flags );
	wp_safe_redirect( null === $done ? wpcc_admin_url() : add_query_arg( 'wpcc_done', $done, wpcc_admin_url() ) );
	exit;
}

// Compare the saved rules as a set. Ordering and whitespace do not change HTML.
function wpcc_stylesheet_rules() {
	$names = (array) get_option( 'wpcc_blocking_handles', array() );
	sort( $names, SORT_STRING );
	return array( (bool) get_option( 'wpcc_disable_defer' ), $names );
}

function wpcc_save_settings( $handles, $flags ) {
	$before = wpcc_stylesheet_rules();
	foreach ( array( 'disable_purge', 'disable_defer', 'disable_auto' ) as $key ) {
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
	} elseif ( count( $ids ) <= 15 ) {
		foreach ( $ids as $post_id ) {
			$done += (int) wpcc_apply_action( $post_id, $operation );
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
	?>
	<section class="wpcc-setup">
		<h2><?php esc_html_e( 'Connect your generator', 'wp-critical-css' ); ?></h2>
		<p><bdi><?php esc_html_e( 'WordPress needs a shared secret to send pages to the generator.', 'wp-critical-css' ); ?></bdi></p>
		<ol>
			<li><strong><?php esc_html_e( 'Start the service', 'wp-critical-css' ); ?></strong><p><bdi><?php esc_html_e( 'Start the Docker container on a network WordPress can reach.', 'wp-critical-css' ); ?></bdi></p></li>
			<li><strong><?php esc_html_e( 'Configure WordPress', 'wp-critical-css' ); ?></strong><p><bdi><?php esc_html_e( 'In wp-config.php, set WPCC_SHARED_SECRET to the same value as SHARED_SECRET in the generator.', 'wp-critical-css' ); ?></bdi></p></li>
			<li><strong><?php esc_html_e( 'Test a page', 'wp-critical-css' ); ?></strong><p><bdi><?php esc_html_e( 'Reload this screen, check the connection, then regenerate CSS for one page.', 'wp-critical-css' ); ?></bdi></p></li>
		</ol>
		<footer class="wpcc-actions">
			<a class="button" href="<?php echo esc_url( wpcc_admin_url() ); ?>"><?php esc_html_e( 'Reload settings', 'wp-critical-css' ); ?></a>
			<a class="button button-primary" href="https://github.com/solarssk/wp-critical-css/wiki/Getting-Started"><?php esc_html_e( 'Open setup guide', 'wp-critical-css' ); ?></a>
		</footer>
	</section>
	<?php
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
	if ( ! defined( 'WPCC_SHARED_SECRET' ) || '' === WPCC_SHARED_SECRET ) {
		echo '<div class="wrap wpcc wpcc-first-run"><header><h1><bdi dir="ltr">WP Critical CSS</bdi></h1></header><hr class="wp-header-end">';
		wpcc_setup_guide();
		echo '</div>';
		return;
	}
	list( $page_num, $search, $selected, $done ) = wpcc_table_filters();

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab.
	$log      = isset( $_GET['tab'] ) && 'activity' === $_GET['tab'];
	$probe    = get_transient( 'wpcc_probe' );
	$endpoint = admin_url( 'admin-post.php' );
	$summary  = wpcc_status_summary( $probe );
	?>
	<div class="wrap wpcc">
		<header><h1><bdi dir="ltr">WP Critical CSS</bdi></h1>
			<form method="post" action="<?php echo esc_url( $endpoint ); ?>">
				<?php wpcc_form_fields(); ?>
				<button class="button" name="operation" value="probe"><?php esc_html_e( 'Check connection', 'wp-critical-css' ); ?></button>
			</form>
		</header>
		<hr class="wp-header-end">
		<?php
		wpcc_tabs( $log );
		if ( $log ) {
			wpcc_activity( $page_num, $search );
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
		$list     = new WP_Query(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => 'publish',
				'posts_per_page' => 15,
				'paged'          => $page_num,
				'orderby'        => 'modified',
				'p'              => $selected,
				's'              => $search,
			)
		);
		$page_url = add_query_arg( 's', rawurlencode( $search ), wpcc_admin_url() );
		?>
		<section class="wpcc-panel">
			<header><h2><?php esc_html_e( 'Posts and pages', 'wp-critical-css' ); ?> · <?php echo esc_html( number_format_i18n( $list->found_posts ) ); ?></h2>
				<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
					<input type="hidden" name="page" value="wpcc">
					<input type="search" dir="auto" name="s" aria-label="<?php esc_attr_e( 'Search posts', 'wp-critical-css' ); ?>" placeholder="<?php esc_attr_e( 'Search posts and pages', 'wp-critical-css' ); ?>" value="<?php echo esc_attr( $search ); ?>">
					<button class="button"><?php esc_html_e( 'Search', 'wp-critical-css' ); ?></button>
				</form>
			</header>
			<form method="post" action="<?php echo esc_url( $endpoint ); ?>">
				<?php wpcc_form_fields(); ?>
				<div class="wpcc-scroll">
				<table class="widefat">
					<thead><tr>
						<th><?php esc_html_e( 'Title', 'wp-critical-css' ); ?></th>
						<th><?php esc_html_e( 'Status', 'wp-critical-css' ); ?></th>
						<th><?php esc_html_e( 'Mobile', 'wp-critical-css' ); ?></th>
						<th><?php esc_html_e( 'Desktop', 'wp-critical-css' ); ?></th>
						<th><?php esc_html_e( 'Generated', 'wp-critical-css' ); ?></th>
					</tr></thead>
					<tbody>
					<?php if ( ! $list->posts ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No published posts or pages found.', 'wp-critical-css' ); ?></td></tr>
					<?php endif; ?>
					<?php wpcc_dashboard_rows( $list->posts, $selected ); ?>
					</tbody>
				</table>
				</div>
				<footer class="wpcc-actions">
					<?php wpcc_pagination( $page_num, $list->max_num_pages, $page_url ); ?>
					<div>
						<select name="operation" aria-label="<?php esc_attr_e( 'Action for selected posts', 'wp-critical-css' ); ?>">
							<option value="generate"><?php esc_html_e( 'Regenerate', 'wp-critical-css' ); ?></option>
							<option value="exclude"><?php esc_html_e( 'Exclude', 'wp-critical-css' ); ?></option>
							<option value="include"><?php esc_html_e( 'Include', 'wp-critical-css' ); ?></option>
							<option value="clear"><?php esc_html_e( 'Clear stored CSS', 'wp-critical-css' ); ?></option>
						</select>
						<button class="button button-primary"><?php esc_html_e( 'Apply to selection', 'wp-critical-css' ); ?></button>
					</div>
				</footer>
			</form>
		</section>
		<details class="wpcc-panel">
			<summary><?php esc_html_e( 'Settings and integrations', 'wp-critical-css' ); ?></summary>
			<form method="post" action="<?php echo esc_url( $endpoint ); ?>">
				<?php wpcc_form_fields(); ?>
				<div class="wpcc-options">
					<div>
						<?php
						$options = array(
							'disable_auto'  => __( 'Pause generation on publish and update', 'wp-critical-css' ),
							'disable_defer' => __( 'Keep stylesheets blocking', 'wp-critical-css' ),
							'disable_purge' => __( 'Disable automatic WP Rocket cache clearing', 'wp-critical-css' ),
						);
						foreach ( $options as $key => $label ) :
							?>
							<p><label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" <?php checked( get_option( 'wpcc_' . $key ), 1 ); ?>><?php echo esc_html( $label ); ?></label></p>
						<?php endforeach; ?>
					</div>
					<p><label><?php esc_html_e( 'Stylesheet handles to keep blocking (comma-separated)', 'wp-critical-css' ); ?><br>
						<input type="text" dir="ltr" class="regular-text" name="wpcc_handles" value="<?php echo esc_attr( implode( ', ', (array) get_option( 'wpcc_blocking_handles', array() ) ) ); ?>">
					</label></p>
				</div>
				<footer class="wpcc-actions"><button class="button button-primary" name="operation" value="settings"><?php esc_html_e( 'Save settings', 'wp-critical-css' ); ?></button></footer>
			</form>
		</details>
	</div>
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

function wpcc_pagination( $page_num, $total, $page_url ) {
	?>
	<nav>
		<?php if ( $page_num > 1 ) : ?>
			<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page_num - 1, $page_url ) ); ?>"><?php esc_html_e( 'Previous', 'wp-critical-css' ); ?></a>
		<?php endif; ?>
		<?php if ( $page_num < $total ) : ?>
			<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page_num + 1, $page_url ) ); ?>"><?php esc_html_e( 'Next', 'wp-critical-css' ); ?></a>
		<?php endif; ?>
	</nav>
	<?php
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

function wpcc_dashboard_rows( $items, $selected ) {
	$labels = wpcc_state_labels();
	foreach ( $items as $item ) {
		$row  = wpcc_post_snapshot( $item->ID );
		$lang = apply_filters(
			'wpml_element_language_code',
			null,
			array(
				'element_id'   => $item->ID,
				'element_type' => $item->post_type,
			)
		);
		?>
		<tr>
			<td><label><input type="checkbox" name="items[]" value="<?php echo esc_attr( $item->ID ); ?>" <?php checked( $selected, $item->ID ); ?>>
			<bdi><?php echo esc_html( '' === $item->post_title ? '#' . $item->ID : get_the_title( $item ) ); ?></bdi></label>
			<?php echo esc_html( strtoupper( (string) $lang ) ); ?></td>
			<td><span class="wpcc-state wpcc-<?php echo esc_attr( $row['state'] ); ?>"><?php echo esc_html( $labels[ $row['state'] ] ); ?></span>
				<?php if ( in_array( $row['state'], array( 'failed', 'retry' ), true ) ) : ?>
					<?php $code = (int) get_post_meta( $item->ID, '_wpcc_http_code', true ); ?>
					<?php if ( $code ) : ?>
						<small class="wpcc-full"><bdi>HTTP <?php echo esc_html( $code ); ?></bdi></small>
					<?php endif; ?>
					<a href="<?php echo esc_url( add_query_arg( 's', '%23' . $item->ID, add_query_arg( 'tab', 'activity', wpcc_admin_url() ) ) ); ?>"><?php esc_html_e( 'Details', 'wp-critical-css' ); ?></a>
				<?php endif; ?>
			</td>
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
