<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wpcc_reasons() {
	return array(
		'PAGE_FAILED'          => __( 'The generator could not load the page. Check its public URL and redirects.', 'wp-critical-css' ),
		'STYLESHEET_FAILED'    => __( 'A required stylesheet could not be loaded. Check the theme and CDN.', 'wp-critical-css' ),
		'UNRESOLVABLE_LINK'    => __( 'A stylesheet link has an invalid URL.', 'wp-critical-css' ),
		'TOO_MANY_STYLESHEETS' => __( 'The page exceeded the stylesheet count limit.', 'wp-critical-css' ),
		'CSS_TOO_LARGE'        => __( 'The combined stylesheets exceeded the size limit.', 'wp-critical-css' ),
		'LAYOUT_TOO_LARGE'     => __( 'The page exceeded the layout size limit.', 'wp-critical-css' ),
		'LOAD_DEADLINE'        => __( 'Loading the page or its stylesheets took too long.', 'wp-critical-css' ),
		'TIMEOUT'              => __( 'Rendering timed out. Check generator load before retrying.', 'wp-critical-css' ),
		'RENDER_FAILED'        => __( 'Rendering failed. Check the generator logs at this time.', 'wp-critical-css' ),
		'NETWORK'              => __( 'No response from the generator. Check the connection.', 'wp-critical-css' ),
		'CRON'                 => __( 'WordPress could not schedule the task. Check WP-Cron.', 'wp-critical-css' ),
		'PERMALINK'            => __( 'WordPress could not resolve the permalink.', 'wp-critical-css' ),
	);
}

// Independent non-autoloaded rows prevent simultaneous callbacks losing events
// in a shared read-modify-write. Only record typed fields, never request bodies.
function wpcc_event( $id, $state, $reason = '', $duration = 0 ) {
	$duration = absint( $duration );
	$time     = time();
	$key      = 'wpcc_evt_' . number_format( microtime( true ), 6, '.', '' ) . '_' . wp_generate_uuid4();
	if ( ! isset( wpcc_state_labels()[ $state ] ) || ( $reason && ! isset( wpcc_reasons()[ $reason ] ) && ! preg_match( '/^HTTP [1-5]\d{2}$/D', $reason ) ) ) {
		return;
	}
	add_option( $key, wp_json_encode( compact( 'id', 'time', 'state', 'reason', 'duration' ) ), '', false );
	wpcc_trim_events();
	if ( ! wp_next_scheduled( 'wpcc_trim_activity' ) ) {
		wp_schedule_single_event( $time + DAY_IN_SECONDS, 'wpcc_trim_activity' );
	}
}

function wpcc_trim_events() {
	global $wpdb;
	$pattern = $wpdb->esc_like( 'wpcc_evt_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed range, must see concurrent inserts.
	$old = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_name DESC LIMIT 100 OFFSET 500", $pattern ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Expiry uses the timestamp in the indexed name.
	$expired = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s AND option_name < %s LIMIT 500", $pattern, 'wpcc_evt_' . ( time() - WEEK_IN_SECONDS ) ) );
	foreach ( array_unique( array_merge( $old, $expired ) ) as $key ) {
		delete_option( $key );
	}
}

function wpcc_trim_activity() {
	wpcc_trim_events();
	if ( wpcc_events() && ! wp_next_scheduled( 'wpcc_trim_activity' ) ) {
		wp_schedule_single_event( time() + DAY_IN_SECONDS, 'wpcc_trim_activity' );
	}
}
add_action( 'wpcc_trim_activity', 'wpcc_trim_activity' );

function wpcc_events() {
	global $wpdb;
	$pattern = $wpdb->esc_like( 'wpcc_evt_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded live feed for the admin screen only.
	$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name LIKE %s AND option_name >= %s ORDER BY option_name DESC LIMIT 500", $pattern, 'wpcc_evt_' . ( time() - WEEK_IN_SECONDS ) ) );
	return array_map(
		static function ( $row ) {
			return json_decode( $row, true );
		},
		$rows
	);
}

function wpcc_tabs( $tab ) {
	?>
	<nav class="wpcc-tabs">
		<a href="<?php echo esc_url( wpcc_admin_url() ); ?>" aria-current="<?php echo ! $tab ? 'page' : 'false'; ?>"><?php esc_html_e( 'Overview', 'wp-critical-css' ); ?></a>
		<a href="<?php echo esc_url( add_query_arg( 'tab', 'activity', wpcc_admin_url() ) ); ?>" aria-current="<?php echo 'activity' === $tab ? 'page' : 'false'; ?>"><?php esc_html_e( 'Activity log', 'wp-critical-css' ); ?></a>
		<a href="<?php echo esc_url( add_query_arg( 'tab', 'settings', wpcc_admin_url() ) ); ?>" aria-current="<?php echo 'settings' === $tab ? 'page' : 'false'; ?>"><?php esc_html_e( 'Settings', 'wp-critical-css' ); ?></a>
		<?php if ( wpcc_can_connect() ) : ?>
			<a href="<?php echo esc_url( add_query_arg( 'tab', 'connection', wpcc_admin_url() ) ); ?>" aria-current="<?php echo 'connection' === $tab ? 'page' : 'false'; ?>"><?php esc_html_e( 'Connection', 'wp-critical-css' ); ?></a>
		<?php endif; ?>
		<a href="<?php echo esc_url( add_query_arg( 'tab', 'diagnostics', wpcc_admin_url() ) ); ?>" aria-current="<?php echo 'diagnostics' === $tab ? 'page' : 'false'; ?>"><?php esc_html_e( 'Diagnostics', 'wp-critical-css' ); ?></a>
		<a href="<?php echo esc_url( add_query_arg( 'tab', 'help', wpcc_admin_url() ) ); ?>" aria-current="<?php echo 'help' === $tab ? 'page' : 'false'; ?>"><?php esc_html_e( 'Help', 'wp-critical-css' ); ?></a>
	</nav>
	<?php
}

function wpcc_activity_stats( $events ) {
	$counts = array(
		'ready'   => 0,
		'partial' => 0,
		'failed'  => 0,
	);
	foreach ( $events as $event ) {
		if ( $event['time'] >= time() - DAY_IN_SECONDS && isset( $counts[ $event['state'] ] ) ) {
			++$counts[ $event['state'] ];
		}
	}
	$total   = array_sum( $counts );
	$limited = 500 === count( $events ) && end( $events )['time'] >= time() - DAY_IN_SECONDS;
	?>
	<section class="wpcc-status wpcc-totals">
		<div><small><?php echo $limited ? esc_html__( 'Success rate · last 500 events', 'wp-critical-css' ) : esc_html__( 'Success rate · 24h', 'wp-critical-css' ); ?></small><strong><?php echo $total ? esc_html( number_format_i18n( 100 * $counts['ready'] / $total, 1 ) . '%' ) : '—'; ?></strong></div>
		<?php foreach ( $counts as $state => $count ) : ?>
			<div><small><?php echo esc_html( wpcc_state_labels()[ $state ] ); ?></small><strong><?php echo esc_html( $count ); ?></strong></div>
		<?php endforeach; ?>
	</section>
	<?php
}

function wpcc_activity_row( $event ) {
	$id       = $event['id'];
	$state    = $event['state'];
	$reason   = $event['reason'];
	$duration = $event['duration'];
	$title    = wpcc_event_title( $id );
	?>
	<tr>
		<td><bdi><?php echo esc_html( $title ? $title : '#' . $id ); ?></bdi></td>
		<td>
			<span class="wpcc-state wpcc-<?php echo esc_attr( $state ); ?>"><?php echo esc_html( wpcc_state_labels()[ $state ] ); ?></span>
			<?php if ( $reason ) : ?>
				<small class="wpcc-full"><?php echo esc_html( $reason ); ?></small>
			<?php endif; ?>
		</td>
		<td><?php echo $duration ? esc_html( number_format_i18n( $duration / 1000, 2 ) . ' s' ) : '—'; ?></td>
		<td><bdi><?php echo esc_html( wp_date( 'M j, H:i:s', $event['time'] ) ); ?></bdi></td>
		<td>
			<?php if ( $reason || 'partial' === $state ) : ?>
				<?php wpcc_event_details( $event, $title ); ?>
			<?php endif; ?>
		</td>
	</tr>
	<?php
}

function wpcc_event_details( $event, $title ) {
	$id     = $event['id'];
	$key    = wp_unique_id( 'wpcc-detail-' );
	$reason = $event['reason'];
	$help   = wpcc_reasons()[ $reason ] ?? __( 'The generator did not accept the request. Check the connection and queue.', 'wp-critical-css' );
	if ( 'partial' === $event['state'] ) {
		$help = __( 'One viewport is missing CSS. Full stylesheets remain blocking.', 'wp-critical-css' );
	}
	?>
	<button type="button" class="button-link wpcc-more" aria-haspopup="dialog" aria-controls="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Details', 'wp-critical-css' ); ?></button>
	<dialog id="<?php echo esc_attr( $key ); ?>" aria-labelledby="<?php echo esc_attr( $key . '-title' ); ?>">
		<h2 id="<?php echo esc_attr( $key . '-title' ); ?>"><bdi><?php echo esc_html( $title ? $title : '#' . $id ); ?></bdi></h2>
		<p><strong><?php echo esc_html( $reason ? $reason : wpcc_state_labels()[ $event['state'] ] ); ?></strong> · <?php echo esc_html( wp_date( 'M j, H:i:s', $event['time'] ) ); ?></p>
		<p><?php echo esc_html( $help ); ?></p>
		<form class="wpcc-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<button class="button" type="button" autofocus><?php esc_html_e( 'Close', 'wp-critical-css' ); ?></button>
			<?php if ( $id && 'retry' !== $event['state'] && wpcc_receiver_post_is_eligible( $id ) && ! get_post_meta( $id, '_wpcc_excluded', true ) ) : ?>
				<?php wpcc_form_fields(); ?>
				<input type="hidden" name="items[]" value="<?php echo esc_attr( $id ); ?>">
				<button class="button button-primary" name="operation" value="generate"><?php esc_html_e( 'Retry', 'wp-critical-css' ); ?></button>
			<?php endif; ?>
		</form>
	</dialog>
	<?php
}

function wpcc_event_title( $id ) {
	return $id ? get_the_title( $id ) : __( 'Site home / unresolved URL', 'wp-critical-css' );
}

function wpcc_filter_events( $events, $filter, $search ) {
	$names = array();
	$rows  = array();
	$by_id = '#' === substr( $search, 0, 1 );
	foreach ( $events as $event ) {
		$id = $event['id'];
		if ( $filter && $filter !== $event['state'] ) {
			continue;
		}
		if ( $by_id && '#' . $id !== $search ) {
			continue;
		}
		if ( $search && ! $by_id ) {
			$names[ $id ] = $names[ $id ] ?? wpcc_event_title( $id );
			if ( false === stripos( $names[ $id ], $search ) ) {
				continue;
			}
		}
		$rows[] = $event;
	}
	return $rows;
}

function wpcc_activity( $page_num, $search ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only table filter.
	$filter = isset( $_GET['event'] ) ? sanitize_key( wp_unslash( $_GET['event'] ) ) : '';
	$size   = wpcc_page_size( true );
	$events = wpcc_events();
	$labels = array_intersect_key( wpcc_state_labels(), array_flip( array( 'ready', 'partial', 'failed', 'scheduled', 'queued', 'running', 'retry' ) ) );
	$rows   = wpcc_filter_events( $events, $filter, $search );
	$url    = add_query_arg(
		array(
			'tab'   => 'activity',
			'event' => $filter,
			's'     => rawurlencode( $search ),
		),
		wpcc_admin_url()
	);
	wpcc_activity_stats( $events );
	?>
	<section class="wpcc-panel wpcc-log">
		<header>
			<div class="wpcc-log-title">
				<h2><span class="dashicons dashicons-backup" aria-hidden="true"></span><?php esc_html_e( 'Activity log', 'wp-critical-css' ); ?></h2>
				<span class="wpcc-retention"><?php esc_html_e( 'Last 7 days · Up to 500 events', 'wp-critical-css' ); ?></span>
			</div>
			<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
				<input type="hidden" name="page" value="wpcc">
				<input type="hidden" name="tab" value="activity">
				<input type="hidden" name="rows" value="<?php echo esc_attr( $size ); ?>">
				<input type="search" dir="auto" name="s" aria-label="<?php esc_attr_e( 'Page title or #ID', 'wp-critical-css' ); ?>" placeholder="<?php esc_attr_e( 'Page title or #ID', 'wp-critical-css' ); ?>" value="<?php echo esc_attr( $search ); ?>">
				<select name="event" aria-label="<?php esc_attr_e( 'Event', 'wp-critical-css' ); ?>">
					<option value=""><?php esc_html_e( 'All events', 'wp-critical-css' ); ?></option>
					<?php foreach ( $labels as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filter, $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button class="button"><?php esc_html_e( 'Filter', 'wp-critical-css' ); ?></button>
			</form>
		</header>
		<div class="wpcc-scroll">
		<table class="widefat">
			<thead><tr>
				<th><?php esc_html_e( 'Page', 'wp-critical-css' ); ?></th>
				<th><?php esc_html_e( 'Event', 'wp-critical-css' ); ?></th>
				<th><?php esc_html_e( 'Render', 'wp-critical-css' ); ?></th>
				<th><?php esc_html_e( 'Time', 'wp-critical-css' ); ?></th>
				<th><?php esc_html_e( 'Action', 'wp-critical-css' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'No matching events.', 'wp-critical-css' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( array_slice( $rows, ( $page_num - 1 ) * $size, $size ) as $event ) : ?>
				<?php wpcc_activity_row( $event ); ?>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php wpcc_pagination( $page_num, count( $rows ), $url, true ); ?>
	</section>
	<?php
}
