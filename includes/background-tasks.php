<?php
/**
 * Every process working in the background, in one list: the notice at the top of the plugin's
 * screens and the «Background tasks» screen are drawn from it.
 *
 * WHY. Only the jobs of WPOPT_Background_Job that asked for it showed in the common notice. The
 * analysis run by the schedule, the bulk image optimization (outside its own screen), the page
 * cache preload, the PageSpeed queue, the rebuild of large tables, the scheduled cleanup and the
 * critical CSS waiting to be regenerated ran with nothing on screen, or with a line of text in
 * their own section: on dev26.mundotoro.com several were running and none could be seen
 * (03/12/2026). Each process kept its own markup, too.
 *
 * HOW. One provider per process reads its own state and says, in the same shape, what it is, how
 * far it has gone, where its screen is and whether it can be stopped. The notice says in one line
 * how many are under way and links the screen, which lists each one with the same bar the
 * progress overlays use. One poll refreshes both, moves the jobs on when the background has gone quiet (as each
 * process' own poll did) and stops any of them through its own stop function.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Address of a screen of the plugin.
 *
 * @param array $args Query arguments after page=wpoptimizing.
 * @return string
 */
function wpoptimizing_tasks_screen_url( array $args ) {
	return add_query_arg( array_merge( array( 'page' => 'wpoptimizing' ), $args ), admin_url( 'admin.php' ) );
}

/**
 * A task in the common shape. Pure.
 *
 * @param array $t Partial task.
 * @return array{id:string,label:string,status:string,done:int,total:int,pct:int,detail:string,url:string,stop:bool,reload:bool,overlay:bool,started:int,load:int}
 */
function wpoptimizing_task_shape( array $t ) {
	$t          = array_merge(
		array(
			'id'      => '',
			'label'   => '',
			'status'  => 'running', // running | waiting (the server is busy) | queued | stopping.
			'done'    => 0,
			'total'   => 0,
			'pct'     => -1, // Its own percentage when it has no count; -1 = unknown.
			'detail'  => '',
			'url'     => '',
			'stop'    => false,
			'reload'  => false, // Reload the page when it ends, so its summary shows.
			'overlay' => false, // This very screen already follows it in its own progress window.
			'started' => 0,
			'load'    => 0,
		),
		$t
	);
	$t['done']  = max( 0, (int) $t['done'] );
	$t['total'] = max( 0, (int) $t['total'] );
	$t['pct']   = (int) $t['pct'];
	if ( $t['pct'] < 0 && $t['total'] > 0 ) {
		$t['pct'] = (int) min( 100, floor( min( $t['done'], $t['total'] ) * 100 / $t['total'] ) );
	}
	return $t;
}

/**
 * Where each job of WPOPT_Background_Job is followed in the plugin. Pure.
 *
 * @param string $type Job type.
 * @return array Query arguments, or an empty array.
 */
function wpoptimizing_tasks_bgjob_screen( $type ) {
	$map = array(
		'restore'        => array( 'tab' => 'backups' ),
		'manual_backup'  => array( 'tab' => 'backups' ),
		'media_analysis' => array( 'tab' => 'media' ),
		'media_audit'    => array(
			'tab'  => 'media',
			'msec' => 'audit',
		),
		'ccss_generate'  => array(
			'tab'  => 'frontend',
			'fsec' => 'critical',
		),
		'ucss_generate'  => array(
			'tab'  => 'frontend',
			'fsec' => 'unused',
		),
	);
	return $map[ (string) $type ] ?? array();
}

/**
 * The providers: id => function( bool $move ): array of tasks. $move asks them to step a job
 * whose background has gone quiet, as their own polls do.
 *
 * @return array<string,callable>
 */
function wpoptimizing_task_providers() {
	$providers = array(
		'bgjob'   => 'wpoptimizing_tasks_from_bgjobs',
		'scan'    => 'wpoptimizing_tasks_from_scan',
		'images'  => 'wpoptimizing_tasks_from_images',
		'preload' => 'wpoptimizing_tasks_from_preload',
		'pcgc'    => 'wpoptimizing_tasks_from_page_cache_gc',
		'css'     => 'wpoptimizing_tasks_from_css',
		'psi'     => 'wpoptimizing_tasks_from_psi',
		'rebuild' => 'wpoptimizing_tasks_from_rebuild',
		'cleanup' => 'wpoptimizing_tasks_from_cleanup',
	);
	/**
	 * Processes listed in the plugin's background tasks.
	 *
	 * @since 0.1.0
	 * @param array<string,callable> $providers Id => function( bool $move ): array of tasks.
	 */
	return (array) apply_filters( 'wpoptimizing_task_providers', $providers );
}

/**
 * Every task under way, in the common shape.
 *
 * @param bool $move Step the jobs whose background has gone quiet (the screen's poll).
 * @return array[]
 */
function wpoptimizing_background_tasks( $move = false ) {
	$out = array();
	foreach ( wpoptimizing_task_providers() as $provider ) {
		if ( ! is_callable( $provider ) ) {
			continue;
		}
		foreach ( (array) call_user_func( $provider, (bool) $move ) as $task ) {
			if ( is_array( $task ) && ! empty( $task['id'] ) ) {
				$out[] = wpoptimizing_task_shape( $task );
			}
		}
	}
	return $out;
}

/**
 * Stop one task through its own process.
 *
 * @param string $id Task id («provider:key»).
 * @return bool Whether it could be stopped.
 */
function wpoptimizing_background_task_stop( $id ) {
	$id = (string) $id;
	foreach ( wpoptimizing_background_tasks() as $task ) {
		if ( $task['id'] !== $id || empty( $task['stop'] ) ) {
			continue;
		}
		list( $provider, $key ) = array_pad( explode( ':', $id, 2 ), 2, '' );
		switch ( $provider ) {
			case 'bgjob':
				WPOPT_Background_Job::stop( $key );
				return true;
			case 'scan':
				wpoptimizing_scan_cancel();
				return true;
			case 'images': // Pro only: Lite never lists the task, but the call must not be left dangling.
				if ( function_exists( 'wpoptimizing_image_job_stop' ) ) {
					wpoptimizing_image_job_stop();
					return true;
				}
				return false;
			case 'preload': // Pro only, as above.
				if ( function_exists( 'wpoptimizing_pc_preload_reset' ) ) {
					wpoptimizing_pc_preload_reset();
					return true;
				}
				return false;
			case 'psi':
				wpoptimizing_psi_monitor_clear_queue();
				return true;
			case 'rebuild':
				wpoptimizing_rebuild_clear_queue();
				return true;
			case 'cleanup':
				WPOPT_General_Cleanup::end_resume();
				return true;
		}
		/**
		 * Stop a task listed by a provider added through wpoptimizing_task_providers.
		 *
		 * @since 0.1.0
		 * @param bool   $stopped Whether it was stopped.
		 * @param string $id      Task id.
		 */
		return (bool) apply_filters( 'wpoptimizing_task_stop', false, $id );
	}
	return false;
}

/**
 * Jobs of WPOPT_Background_Job: all of them, also those that kept out of the old notice.
 *
 * @param bool $move Step a quiet one.
 * @return array[]
 */
function wpoptimizing_tasks_from_bgjobs( $move ) {
	if ( ! class_exists( 'WPOPT_Background_Job' ) ) {
		return array();
	}
	$out = array();
	foreach ( WPOPT_Background_Job::types() as $type ) {
		$job = WPOPT_Background_Job::get( $type );
		if ( ! WPOPT_Background_Job::is_active( $job ) ) {
			continue;
		}
		$view   = $move ? WPOPT_Background_Job::poll( $type ) : WPOPT_Background_Job::public_view( $job );
		$screen = wpoptimizing_tasks_bgjob_screen( $type );
		$status = (string) ( $view['status'] ?? 'running' );
		if ( ! in_array( $status, array( 'running', 'waiting', 'stopping' ), true ) ) {
			continue; // It ended during this poll.
		}
		$out[] = array(
			'id'      => 'bgjob:' . $type,
			'label'   => '' !== (string) ( $view['label'] ?? '' ) ? (string) $view['label'] : __( 'Working in the background…', 'wpoptimizing' ),
			'status'  => $status,
			'done'    => ! empty( $view['pct'] ) ? 0 : (int) ( $view['done'] ?? 0 ),
			'total'   => ! empty( $view['pct'] ) ? 0 : (int) ( $view['total'] ?? 0 ),
			'pct'     => ! empty( $view['pct'] ) && (int) ( $view['total'] ?? 0 ) > 0 ? (int) floor( (int) $view['done'] * 100 / (int) $view['total'] ) : -1,
			'url'     => $screen ? wpoptimizing_tasks_screen_url( $screen ) : '',
			'stop'    => 'stopping' !== $status,
			'reload'  => true,
			'started' => (int) ( $view['started'] ?? 0 ),
			'load'    => (int) ( $view['load'] ?? 0 ),
		);
	}
	return $out;
}

/**
 * The analysis, also the one the schedule or a plugin change starts.
 *
 * @param bool $move Move it on (the analysis' own pump).
 * @return array[]
 */
function wpoptimizing_tasks_from_scan( $move ) {
	$state = get_option( 'wpoptimizing_scan_state' );
	if ( ! get_transient( 'wpoptimizing_scan_lock' ) && ! is_array( $state ) ) {
		return array();
	}
	if ( $move && function_exists( 'wpoptimizing_scan_pump' ) ) {
		wpoptimizing_scan_pump();
	}
	$progress = get_transient( 'wpoptimizing_scan_progress' );
	$progress = is_array( $progress ) ? $progress : array();
	// An automatic analysis that has not started yet waits for the low-traffic window: said so,
	// instead of «Preparing scan…» at 2 % for hours, which read as stuck (05/12/2026).
	$reason = is_array( $state ) ? (string) ( $state['reason'] ?? '' ) : '';
	if ( is_array( $state ) && 0 === (int) ( $state['index'] ?? 0 ) && '' !== $reason
		&& function_exists( 'wpoptimizing_scan_reason_is_requested' ) && function_exists( 'wpoptimizing_is_offpeak_now' )
		&& ! wpoptimizing_scan_reason_is_requested( $reason ) && ! wpoptimizing_is_offpeak_now() ) {
		$progress['pct']   = -1;
		$progress['label'] = sprintf(
			/* translators: 1: hour the low-traffic window opens, 2: hour it closes (site time, e.g. 2:00 and 6:00). */
			__( 'Waiting for the low-traffic window (%1$s to %2$s) to start.', 'wpoptimizing' ),
			/** This filter is documented in includes/scan-engine.php */
			(int) apply_filters( 'wpoptimizing_offpeak_start_hour', (int) get_option( 'wpoptimizing_scan_offpeak_start', 2 ) ) . ':00',
			/** This filter is documented in includes/scan-engine.php */
			(int) apply_filters( 'wpoptimizing_offpeak_end_hour', (int) get_option( 'wpoptimizing_scan_offpeak_end', 6 ) ) . ':00'
		);
	}
	return array(
		array(
			'id'      => 'scan:analysis',
			'label'   => __( 'Analyzing the site', 'wpoptimizing' ),
			'pct'     => isset( $progress['pct'] ) ? (int) $progress['pct'] : -1,
			'detail'  => (string) ( $progress['label'] ?? '' ),
			'url'     => wpoptimizing_tasks_screen_url( array( 'tab' => 'home' ) ),
			'stop'    => true,
			// A manual analysis is followed in its own window on every screen of the plugin.
			'overlay' => (bool) get_transient( 'wpoptimizing_scan_pending_ui' ),
			'started' => (int) get_option( 'wpoptimizing_scan_started_at', 0 ),
		),
	);
}

/**
 * The bulk image optimization.
 *
 * @param bool $move Move it on.
 * @return array[]
 */
function wpoptimizing_tasks_from_images( $move ) {
	if ( ! function_exists( 'wpoptimizing_image_job_get' ) ) {
		return array();
	}
	$job = wpoptimizing_image_job_get();
	if ( ! wpoptimizing_image_job_active( $job ) ) {
		return array();
	}
	$view   = $move && function_exists( 'wpoptimizing_image_job_poll' ) ? wpoptimizing_image_job_poll() : wpoptimizing_image_job_public( $job );
	$status = (string) ( $view['status'] ?? '' );
	if ( ! in_array( $status, array( 'running', 'waiting' ), true ) ) {
		return array();
	}
	$labels = array(
		'compress'    => __( 'Compressing the images', 'wpoptimizing' ),
		'webp'        => __( 'Creating the WebP copies', 'wpoptimizing' ),
		'avif'        => __( 'Creating the AVIF copies', 'wpoptimizing' ),
		'restore'     => __( 'Restoring the original images', 'wpoptimizing' ),
		'webp_remove' => __( 'Removing the WebP copies', 'wpoptimizing' ),
		'avif_remove' => __( 'Removing the AVIF copies', 'wpoptimizing' ),
	);
	$action = (string) ( $view['action'] ?? '' );
	$total  = (int) ( $view['total'] ?? 0 );
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only decides where the page is.
	$here = isset( $_GET['page'], $_GET['tab'], $_GET['msec'] ) && 'wpoptimizing' === $_GET['page'] && 'media' === $_GET['tab'] && in_array( sanitize_key( wp_unslash( $_GET['msec'] ) ), array( 'optimize', 'heavy', 'imgset' ), true );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$done = (int) ( $view['done'] ?? 0 );
	// The total is the estimate taken at the start, and the walk counts every file it meets, so
	// it can pass it long before the end (Mundotoro, 25,706 of 25,706 at 100 % and still going).
	// Past it, the count says nothing: the bar follows the folders, as the media screen does.
	$over   = $total > 0 && $done >= $total;
	$detail = '';
	if ( $over ) {
		$total = 0;
		/* translators: %s: number of images processed. */
		$detail = sprintf( __( 'Processed %s…', 'wpoptimizing' ), number_format_i18n( $done ) );
	}
	$dirs = (int) ( $view['dir_n'] ?? 0 );
	return array(
		array(
			'id'      => 'images:' . $action,
			'label'   => $labels[ $action ] ?? __( 'Optimizing the images', 'wpoptimizing' ),
			'status'  => $status,
			'done'    => $done,
			'total'   => $total,
			'detail'  => $detail,
			// No usable total: the folders read so far, kept under 100 until it really ends.
			'pct'     => $total > 0 ? -1 : ( $dirs > 0 ? (int) min( 99, floor( (int) $view['dir_i'] * 100 / $dirs ) ) : -1 ),
			'url'     => wpoptimizing_tasks_screen_url(
				array(
					'tab'  => 'media',
					'msec' => 'optimize',
				)
			),
			'stop'    => true,
			'overlay' => $here,
			'started' => (int) ( $view['started'] ?? 0 ),
			'load'    => (int) ( $view['load'] ?? 0 ),
		),
	);
}

/**
 * The page cache preload.
 *
 * @param bool $move Unused: it moves on through its own event.
 * @return array[]
 */
function wpoptimizing_tasks_from_preload( $move ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Common signature of the providers.
	if ( ! function_exists( 'wpoptimizing_pc_preload_status' ) || ! function_exists( 'wpoptimizing_pc_preload_enabled' ) || ! wpoptimizing_pc_preload_enabled() ) {
		return array();
	}
	$st      = wpoptimizing_pc_preload_status();
	$pending = (int) ( $st['pending'] ?? 0 );
	$reading = in_array( (string) ( $st['sitemap']['status'] ?? '' ), array( 'pending', 'reading' ), true );
	if ( 0 === $pending && ! $reading ) {
		return array();
	}
	$done = (int) ( $st['done'] ?? 0 );
	return array(
		array(
			'id'      => 'preload:pages',
			'label'   => __( 'Preloading the page cache', 'wpoptimizing' ),
			'done'    => $done,
			'total'   => $done + $pending,
			'detail'  => $reading ? __( 'Reading the sitemaps…', 'wpoptimizing' ) : '',
			'url'     => wpoptimizing_tasks_screen_url(
				array(
					'tab'  => 'cache',
					'csec' => 'page',
				)
			),
			'stop'    => true,
			'started' => (int) ( $st['started'] ?? 0 ),
		),
	);
}

/**
 * The sweep of expired pages of the page cache, while it goes through the folders in slices.
 *
 * @param bool $move Unused.
 * @return array[]
 */
function wpoptimizing_tasks_from_page_cache_gc( $move ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Common signature of the providers.
	if ( '' === (string) get_option( 'wpoptimizing_pc_gc_cursor', '' ) ) {
		return array();
	}
	return array(
		array(
			'id'    => 'pcgc:sweep',
			'label' => __( 'Removing expired pages from the cache', 'wpoptimizing' ),
			'url'   => wpoptimizing_tasks_screen_url(
				array(
					'tab'  => 'cache',
					'csec' => 'page',
				)
			),
		),
	);
}

/**
 * Critical CSS and used CSS waiting for their regeneration (while it runs, its job is listed).
 *
 * @param bool $move Unused.
 * @return array[]
 */
function wpoptimizing_tasks_from_css( $move ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Common signature of the providers.
	$out = array();
	if ( wp_next_scheduled( 'wpoptimizing_ccss_force' ) || ( defined( 'WPOPTIMIZING_CCSS_AUTO_HOOK' ) && wp_next_scheduled( WPOPTIMIZING_CCSS_AUTO_HOOK ) ) ) {
		$job = class_exists( 'WPOPT_Background_Job' ) ? WPOPT_Background_Job::get( 'ccss_generate' ) : null;
		if ( ! ( class_exists( 'WPOPT_Background_Job' ) && WPOPT_Background_Job::is_active( $job ) ) ) {
			$out[] = array(
				'id'     => 'css:critical',
				'label'  => __( 'Critical CSS waiting to be regenerated', 'wpoptimizing' ),
				'status' => 'queued',
				'url'    => wpoptimizing_tasks_screen_url(
					array(
						'tab'  => 'frontend',
						'fsec' => 'critical',
					)
				),
			);
		}
	}
	if ( wp_next_scheduled( 'wpoptimizing_ucss_generate' ) ) {
		$job = class_exists( 'WPOPT_Background_Job' ) ? WPOPT_Background_Job::get( 'ucss_generate' ) : null;
		if ( ! ( class_exists( 'WPOPT_Background_Job' ) && WPOPT_Background_Job::is_active( $job ) ) ) {
			$out[] = array(
				'id'     => 'css:used',
				'label'  => __( 'Used CSS waiting to be regenerated', 'wpoptimizing' ),
				'status' => 'queued',
				'url'    => wpoptimizing_tasks_screen_url(
					array(
						'tab'  => 'frontend',
						'fsec' => 'unused',
					)
				),
			);
		}
	}
	return $out;
}

/**
 * PageSpeed measurements waiting in the queue.
 *
 * @param bool $move Unused: one measurement a minute, on its own event.
 * @return array[]
 */
function wpoptimizing_tasks_from_psi( $move ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Common signature of the providers.
	if ( ! function_exists( 'wpoptimizing_psi_monitor_state' ) ) {
		return array();
	}
	$queue = (array) ( wpoptimizing_psi_monitor_state()['queue'] ?? array() );
	if ( ! $queue ) {
		return array();
	}
	return array(
		array(
			'id'     => 'psi:queue',
			'label'  => __( 'PageSpeed measurements', 'wpoptimizing' ),
			/* translators: %s: number of measurements waiting. */
			'detail' => sprintf( _n( '%s measurement waiting', '%s measurements waiting', count( $queue ), 'wpoptimizing' ), number_format_i18n( count( $queue ) ) ),
			'url'    => wpoptimizing_tasks_screen_url(
				array(
					'tab'  => 'performance',
					'psec' => 'pagespeed',
				)
			),
			'stop'   => true,
		),
	);
}

/**
 * Large tables rebuilt, or converted to InnoDB, one at a time.
 *
 * @param bool $move Unused.
 * @return array[]
 */
function wpoptimizing_tasks_from_rebuild( $move ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Common signature of the providers.
	if ( ! function_exists( 'wpoptimizing_rebuild_state' ) ) {
		return array();
	}
	$st = wpoptimizing_rebuild_state();
	if ( null === $st['running'] && ! $st['queue'] ) {
		return array();
	}
	$table = is_array( $st['running'] ) ? (string) ( $st['running']['table'] ?? '' ) : '';
	$wait  = count( $st['queue'] );
	$parts = array();
	if ( '' !== $table ) {
		/* translators: %s: table name. */
		$parts[] = sprintf( __( 'Now: %s', 'wpoptimizing' ), $table );
	}
	if ( $wait > 0 ) {
		/* translators: %s: number of tables waiting. */
		$parts[] = sprintf( _n( '%s table waiting', '%s tables waiting', $wait, 'wpoptimizing' ), number_format_i18n( $wait ) );
	}
	return array(
		array(
			'id'      => 'rebuild:tables',
			'label'   => __( 'Rebuilding large tables', 'wpoptimizing' ),
			'status'  => '' !== $table ? 'running' : 'queued',
			'detail'  => implode( ' · ', $parts ),
			'url'     => wpoptimizing_tasks_screen_url( array( 'tab' => 'tables' ) ),
			// The table being rebuilt is left to finish: stopping drops the ones waiting.
			'stop'    => $wait > 0,
			'started' => is_array( $st['running'] ) ? (int) ( $st['running']['since'] ?? 0 ) : 0,
		),
	);
}

/**
 * The cleanup going on in passes (scheduled, or one that ran out of time).
 *
 * @param bool $move Unused.
 * @return array[]
 */
function wpoptimizing_tasks_from_cleanup( $move ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Common signature of the providers.
	if ( ! class_exists( 'WPOPT_General_Cleanup' ) ) {
		return array();
	}
	$state = WPOPT_General_Cleanup::resume_state();
	if ( null === $state ) {
		return array();
	}
	$passes = (int) ( $state['passes'] ?? 0 );
	return array(
		array(
			'id'      => 'cleanup:resume',
			'label'   => __( 'General cleanup', 'wpoptimizing' ),
			/* translators: %s: number of passes done. */
			'detail'  => $passes > 0 ? sprintf( _n( '%s pass done', '%s passes done', $passes, 'wpoptimizing' ), number_format_i18n( $passes ) ) : '',
			'url'     => wpoptimizing_tasks_screen_url(
				array(
					'tab'              => 'general',
					'wpopt_gc_section' => 'run',
				)
			),
			'stop'    => true,
			'started' => (int) ( $state['since'] ?? 0 ),
		),
	);
}

/**
 * Texts the notice and the screen's script need.
 *
 * @return array
 */
function wpoptimizing_tasks_script_strings() {
	return array(
		'nonce'    => wp_create_nonce( 'wpoptimizing_tasks' ),
		/* translators: %s: server load in percent, e.g. "73%". */
		'wait'     => __( 'The server is busy (CPU at %s): waiting for it to calm down…', 'wpoptimizing' ),
		'stopping' => __( 'Stopping after the current batch…', 'wpoptimizing' ),
		'queued'   => __( 'Waiting its turn', 'wpoptimizing' ),
		/* translators: 1: items done, 2: items in all. */
		'count'    => __( '%1$s of %2$s', 'wpoptimizing' ),
		/* translators: %s: number of tasks under way. */
		'under'    => __( 'Background tasks under way: %s.', 'wpoptimizing' ),
		'none'     => __( 'Nothing is running in the background right now.', 'wpoptimizing' ),
		'ajax'     => admin_url( 'admin-ajax.php' ),
	);
}

/**
 * The notice at the top of the plugin's screens: one line, how many tasks are under way and a
 * link to the screen that lists them. Nothing when nothing runs.
 *
 * One line and not the tasks themselves: three bars stacked above every screen, each with its
 * own state, buttons and percentage, pushed the screen down and read as a fairground (Emilio,
 * 03/12/2026). Their bars, Open and Stop live on the Background tasks screen.
 *
 * @return void
 */
function wpoptimizing_tasks_render_notice() {
	if ( ! current_user_can( wpoptimizing_cap() ) ) {
		return;
	}
	// The list itself is on its screen: the notice would say the same twice.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides what to draw.
	if ( isset( $_GET['tab'] ) && 'tasks' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) {
		return;
	}
	$tasks = array_values(
		array_filter(
			wpoptimizing_background_tasks(),
			static function ( $t ) {
				return empty( $t['overlay'] );
			}
		)
	);
	if ( ! $tasks ) {
		return;
	}
	echo '<div class="notice notice-info inline wpopt-tasks" data-mode="notice"><p>'
		/* translators: %s: number of tasks under way. */
		. '<span class="wpopt-tasks-count">' . esc_html( sprintf( __( 'Background tasks under way: %s.', 'wpoptimizing' ), number_format_i18n( count( $tasks ) ) ) ) . '</span> '
		. '<a href="' . esc_url( wpoptimizing_tasks_screen_url( array( 'tab' => 'tasks' ) ) ) . '">' . esc_html__( 'See them', 'wpoptimizing' ) . '</a></p></div>';
	wpoptimizing_tasks_print_script( $tasks );
}

/**
 * The script that draws the tasks (notice or screen), polls them and stops them. Printed once.
 *
 * @param array[] $tasks Tasks to start with.
 * @return void
 */
function wpoptimizing_tasks_print_script( array $tasks ) {
	static $printed = false;
	if ( $printed ) {
		return;
	}
	$printed = true;
	$s       = wpoptimizing_tasks_script_strings();
	// The bar is the one every progress overlay draws (wpoptimizing_progress_bar_markup()).
	echo '<template id="wpopt-task-tpl"><div class="wpopt-task">'
		. '<p class="wpopt-task-head"><strong class="wpopt-task-label"></strong> <span class="wpopt-task-state"></span> '
		. '<a class="wpopt-task-open">' . esc_html__( 'Open', 'wpoptimizing' ) . '</a> <button type="button" class="button-link wpopt-task-stop">' . esc_html__( 'Stop', 'wpoptimizing' ) . '</button></p>'
		. wp_kses_post( wpoptimizing_progress_bar_markup() )
		. '</div></template>';
	wp_print_inline_script_tag(
		'(function(){var S=' . wp_json_encode( $s ) . ',T=' . wp_json_encode( array_values( $tasks ) ) . ',tpl=document.getElementById("wpopt-task-tpl");if(!tpl){return;}
	var seen={};T.forEach(function(t){seen[t.id]=t;});
	function post(d){var b=new URLSearchParams();Object.keys(d).forEach(function(k){b.set(k,d[k]);});return fetch(S.ajax,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded;charset=UTF-8"},body:b.toString()}).then(function(r){return r.json();});}
	function fmt(n){return Number(n||0).toLocaleString();}
	function state(t){if(t.status==="waiting"){return String(S.wait).replace("%s",(t.load||0)+"%");}if(t.status==="stopping"){return S.stopping;}if(t.status==="queued"){return t.detail||S.queued;}
		var c=t.total>0?"("+String(S.count).replace("%1$s",fmt(Math.min(t.done,t.total))).replace("%2$s",fmt(t.total))+")":"";return [c,t.detail].filter(Boolean).join(" ");}
	function row(t,box){var r=tpl.content.firstElementChild.cloneNode(true);r.setAttribute("data-id",t.id);r.querySelector(".wpopt-task-label").textContent=t.label;r.querySelector(".wpopt-task-state").textContent=state(t);
		var a=r.querySelector(".wpopt-task-open");if(t.url){a.href=t.url;}else{a.parentNode.removeChild(a);}
		var b=r.querySelector(".wpopt-task-stop");if(t.stop&&t.status!=="stopping"){b.addEventListener("click",function(){b.disabled=true;r.querySelector(".wpopt-task-state").textContent=S.stopping;post({action:"wpoptimizing_tasks_stop",nonce:S.nonce,id:t.id}).then(tick,tick);});}else{b.parentNode.removeChild(b);}
		var tr=r.querySelector(".wpopt-pb-track"),f=r.querySelector(".wpopt-pb-fill"),p=r.querySelector(".wpopt-pb-pct");r.querySelectorAll(".wpopt-pb-label,.wpopt-pb-eta").forEach(function(x){x.parentNode.removeChild(x);});
		if(t.pct>=0&&t.status!=="queued"){f.style.width=Math.max(1,t.pct)+"%";p.textContent=t.pct+"%";}else{tr.classList.add("wpopt-pb-indeterminate");p.parentNode.removeChild(p);if(t.status==="queued"){tr.parentNode.removeChild(tr);}}
		return r;}
	function paint(list){var mine=list.filter(function(t){return !t.overlay;});document.querySelectorAll(".wpopt-tasks").forEach(function(box){
		if(box.getAttribute("data-mode")==="notice"){if(!mine.length){box.parentNode.removeChild(box);return;}var c=box.querySelector(".wpopt-tasks-count");if(c){c.textContent=String(S.under).replace("%s",fmt(mine.length));}return;}
		var rows=box.querySelector(".wpopt-tasks-rows");rows.textContent="";list.forEach(function(t){rows.appendChild(row(t,box));});
		var empty=box.querySelector(".wpopt-tasks-empty");if(empty){empty.hidden=list.length>0;}});}
	var timer=null,delay=3000;
	function tick(){clearTimeout(timer);post({action:"wpoptimizing_tasks_status",nonce:S.nonce}).then(function(r){if(!r||!r.success){throw new Error("status");}delay=3000;var list=r.data||[],now={};list.forEach(function(t){now[t.id]=t;});
		var reload=Object.keys(seen).some(function(id){return !now[id]&&seen[id].reload;});seen=now;if(reload){window.location.reload();return;}
		paint(list);var screen=document.querySelector(".wpopt-tasks[data-mode=all]");if(list.length||screen){timer=setTimeout(tick,screen&&list.length?delay:15000);}}).catch(function(){delay=Math.min(delay*2,30000);timer=setTimeout(tick,delay);});}
	function start(){paint(T);timer=setTimeout(tick,1500);}
	if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",start);}else{start();}
}());'
	);
}

/**
 * AJAX: every task under way, moving on the ones whose background has gone quiet.
 *
 * @return void
 */
function wpoptimizing_tasks_ajax_status() {
	if ( ! current_user_can( wpoptimizing_cap() ) ) {
		wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
	}
	check_ajax_referer( 'wpoptimizing_tasks', 'nonce' );
	wp_send_json_success( wpoptimizing_background_tasks( true ) );
}
add_action( 'wp_ajax_wpoptimizing_tasks_status', 'wpoptimizing_tasks_ajax_status' );

/**
 * AJAX: stop one task.
 *
 * @return void
 */
function wpoptimizing_tasks_ajax_stop() {
	if ( ! current_user_can( wpoptimizing_cap() ) ) {
		wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
	}
	check_ajax_referer( 'wpoptimizing_tasks', 'nonce' );
	$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
	wp_send_json_success( array( 'stopped' => wpoptimizing_background_task_stop( $id ) ) );
}
add_action( 'wp_ajax_wpoptimizing_tasks_stop', 'wpoptimizing_tasks_ajax_stop' );
