<?php
/**
 * The common piece every long process runs on: a job the server works on by itself, in slices,
 * until it is done, whatever the volume, whether the screen stays open or not.
 *
 * WHY. Long processes were loops in the browser (one AJAX request per batch) or one long request.
 * Either way they died with the tab, with a request that hit the host's time limit, or with an item
 * that took PHP down, and nothing picked them up again (FACTOORIA, 02/12/2026, images first). They
 * also ignored the server's load, which the automatic cleanup already respected.
 *
 * HOW. Same model as the analysis (scan-engine.php) and the bulk image job:
 *  - The button only launches the job. Each slice works for a few seconds and queues the next one
 *    (Action Scheduler, or WP-Cron nudged with spawn_cron).
 *  - The screen's status poll moves the job on itself when the background has gone quiet (WP-Cron
 *    blocked on the host), and a watchdog event every five minutes picks up a job whose worker died
 *    with nobody watching.
 *  - A lock with the slice's start time keeps two workers off the same job; a lock older than the
 *    type's limit belongs to a dead worker and is taken over.
 *  - Poison item: the process writes down what it is about to touch (mark_current()); if that kills
 *    PHP, the next slice finds it there, hands it to the type's 'poison' callback and goes past it.
 *  - The server's load: the same limit as the automatic cleanup (50 % of the CPU by default). Over
 *    it the job waits and goes on, by itself, once the load is under it again.
 *
 * A type registers a 'step' callback that does the work from the job's own cursor until the time
 * is up, and says whether it reached the end. Everything else lives here.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Background jobs: registry, queue, lock, watchdog, poll.
 */
final class WPOPT_Background_Job {

	/** One slice of work; the job type travels as the argument. */
	const HOOK = 'wpoptimizing_bgjob_step';

	/** Picks up the jobs whose worker died. */
	const WATCHDOG_HOOK = 'wpoptimizing_bgjob_watchdog';

	/** Prefix of each job's option (not autoloaded). */
	const OPTION = 'wpoptimizing_bgjob_';

	/** Prefix of each job's item list (not autoloaded). */
	const ITEMS = 'wpoptimizing_bgjob_items_';

	/** Prefix of each job's lock (transient holding the slice's start time). */
	const LOCK = 'wpoptimizing_bgjob_lock_';

	/**
	 * Registered types.
	 *
	 * @var array<string,array>
	 */
	private static $types = array();

	/**
	 * Register a job type.
	 *
	 * @param string $type Key (a-z, 0-9, _).
	 * @param array  $args {
	 *     @type callable $step    function( array &$job, float $until ): bool — works until $until, true when done.
	 *     @type callable $finish  Optional. function( array $job, string $how ) — $how: done|stopped.
	 *     @type callable $poison  Optional. function( array &$job, string $item ) — the item that took PHP down.
	 *     @type bool     $as_user Run each slice as the user who launched the job (capability checks inside).
	 *     @type int      $stale   Seconds after which a held lock is a dead worker's. Default 150.
	 *     @type bool     $panel   Shown, while it runs, in the plugin's common progress notice.
	 *     @type callable $label   Optional. Returns what the notice calls it, called when it is shown. A
	 *                             label stored with the job is in the language of whoever launched
	 *                             it, and a job launched by cron is in the site's language, not the
	 *                             user's: an English line on a Spanish screen (artprojectgroup.com,
	 *                             03/12/2026). Called at display time, it speaks the viewer's language.
	 * }
	 * @return void
	 */
	public static function register( $type, array $args ) {
		$type = sanitize_key( (string) $type );
		if ( '' === $type || empty( $args['step'] ) ) {
			return;
		}
		self::$types[ $type ] = array_merge(
			array(
				'step'    => null,
				'finish'  => null,
				'poison'  => null,
				'as_user' => false,
				'stale'   => 150,
				'panel'   => false,
				'label'   => null,
			),
			$args
		);
	}

	/**
	 * Whether a type is registered.
	 *
	 * @param string $type Type.
	 * @return bool
	 */
	public static function has_type( $type ) {
		return isset( self::$types[ (string) $type ] );
	}

	/**
	 * The job of a type as stored, or null.
	 *
	 * @param string $type Type.
	 * @return array|null
	 */
	public static function get( $type ) {
		$job = get_option( self::OPTION . $type, null );
		return is_array( $job ) && isset( $job['status'] ) ? $job : null;
	}

	/**
	 * Save a job.
	 *
	 * @param string $type Type.
	 * @param array  $job  Job.
	 * @return void
	 */
	public static function put( $type, array $job ) {
		update_option( self::OPTION . $type, $job, false );
	}

	/**
	 * The job's item list (what a list-driven job works through).
	 *
	 * @param string $type Type.
	 * @return array
	 */
	public static function items( $type ) {
		return (array) get_option( self::ITEMS . $type, array() );
	}

	/**
	 * Whether a job is under way (working or waiting for the server). Pure.
	 *
	 * @param array|null $job Job.
	 * @return bool
	 */
	public static function is_active( $job ) {
		return is_array( $job ) && in_array( (string) ( $job['status'] ?? '' ), array( 'running', 'waiting', 'stopping' ), true );
	}

	/**
	 * Launch a job. Refused while another job of the same type is under way.
	 *
	 * @param string     $type  Type.
	 * @param array      $data  What the type needs to know (kept in the job).
	 * @param array|null $items The list it works through, if any.
	 * @return array|WP_Error The job.
	 */
	public static function launch( $type, array $data = array(), $items = null ) {
		if ( ! self::has_type( $type ) ) {
			return new WP_Error( 'wpoptimizing_bgjob_type', 'unknown job type' );
		}
		if ( self::is_active( self::get( $type ) ) ) {
			return new WP_Error( 'wpoptimizing_bgjob_busy', __( 'The previous run of this action is still working. Wait for it to finish, or stop it.', 'wpoptimizing' ) );
		}
		if ( is_array( $items ) ) {
			update_option( self::ITEMS . $type, array_values( $items ), false );
		} else {
			delete_option( self::ITEMS . $type );
		}
		$job = array_merge(
			array(
				'total'  => is_array( $items ) ? count( $items ) : 0,
				'pos'    => 0,
				'failed' => 0,
			),
			$data,
			array(
				'type'      => (string) $type,
				'status'    => 'running',
				'user'      => get_current_user_id(),
				'started'   => time(),
				'heartbeat' => time(),
				'finished'  => 0,
				'current'   => '',
			)
		);
		self::put( $type, $job );
		delete_transient( self::LOCK . $type );
		self::arm_watchdog();
		self::enqueue( $type );
		return $job;
	}

	/**
	 * Stop a job where it is. What it did stays done; the type closes it ('finish' with 'stopped').
	 *
	 * @param string $type Type.
	 * @return void
	 */
	public static function stop( $type ) {
		$job = self::get( $type );
		if ( ! self::is_active( $job ) ) {
			return;
		}
		self::unschedule( $type );
		$held  = get_transient( self::LOCK . $type );
		$stale = (int) ( self::$types[ $type ]['stale'] ?? 150 );
		if ( $held && ! self::lock_is_stale( $held, time(), $stale ) ) {
			// A slice is working right now: it closes the job when it ends, with its own items counted.
			$job['status'] = 'stopping';
			self::put( $type, $job );
			return;
		}
		$job['status']   = 'stopped';
		$job['finished'] = time();
		self::put( $type, $job );
		self::close( $type, $job, 'stopped' );
	}

	/**
	 * Write down the item a process is about to touch, so a slice that dies on it does not try
	 * it again. Saves the job at once.
	 *
	 * @param array  $job  Job (updated).
	 * @param string $item Item key.
	 * @return void
	 */
	public static function mark_current( array &$job, $item ) {
		// A stop asked for from the screen meanwhile must not be written over by this save.
		$stored = self::get( (string) $job['type'] );
		if ( 'stopping' === ( $stored['status'] ?? '' ) ) {
			$job['status'] = 'stopping';
		}
		$job['current'] = (string) $item;
		self::put( (string) $job['type'], $job );
	}

	/**
	 * Whether the screen asked the job to stop (seen by the last mark_current()). Pure.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	public static function stop_requested( array $job ) {
		return 'stopping' === ( $job['status'] ?? '' );
	}

	/**
	 * Clear the item written down with mark_current() (it went through).
	 *
	 * @param array $job Job (updated).
	 * @return void
	 */
	public static function clear_current( array &$job ) {
		$job['current'] = '';
	}

	/**
	 * The load check a process makes while it works, every few seconds: true when the server is
	 * over the limit and the slice should stop (the job is then left waiting).
	 *
	 * @param array $job   Job (updated).
	 * @param float $check Microtime of the last check (updated).
	 * @return bool
	 */
	public static function should_yield( array &$job, &$check ) {
		if ( microtime( true ) - (float) $check < 5 ) {
			return false;
		}
		$check = microtime( true );
		$pct   = self::load_pct();
		if ( null !== $pct && WPOPT_General_Cleanup::load_blocks( $pct, WPOPT_General_Cleanup::max_load(), false ) ) {
			$job['status'] = 'waiting';
			$job['load']   = (int) round( (float) $pct );
			return true;
		}
		return false;
	}

	/**
	 * The server's load in percent, or null where it cannot be read or there is no limit code.
	 *
	 * @return float|null
	 */
	private static function load_pct() {
		if ( ! class_exists( 'WPOPT_General_Cleanup' ) ) {
			return null;
		}
		$pct = WPOPT_General_Cleanup::server_load_pct();
		return null === $pct ? null : (float) $pct;
	}

	/**
	 * Queue the next slice: Action Scheduler when there is one, else WP-Cron nudged now.
	 *
	 * @param string $type  Type.
	 * @param int    $delay Seconds to wait (a busy server); 0 runs it as soon as possible.
	 * @return void
	 */
	public static function enqueue( $type, $delay = 0 ) {
		$delay = max( 0, (int) $delay );
		$args  = array( (string) $type );
		// Waiting for the server replaces whatever was queued to run right away.
		if ( $delay > 0 ) {
			wp_clear_scheduled_hook( self::HOOK, $args );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK, $args, 'wpoptimizing' );
			}
		}
		if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, $args, 'wpoptimizing' ) ) {
				return;
			}
			if ( $delay > 0 ) {
				as_schedule_single_action( time() + $delay, self::HOOK, $args, 'wpoptimizing' );
			} else {
				as_enqueue_async_action( self::HOOK, $args, 'wpoptimizing' );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time() + max( 1, $delay ), self::HOOK, $args );
		}
		if ( 0 === $delay && ! wp_doing_cron() && ( ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) && function_exists( 'spawn_cron' ) ) {
			spawn_cron( time() );
		}
	}

	/**
	 * The watchdog: every five minutes while some job is under way.
	 *
	 * @return void
	 */
	public static function arm_watchdog() {
		if ( ! wp_next_scheduled( self::WATCHDOG_HOOK ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::WATCHDOG_HOOK );
		}
	}

	/**
	 * Take a type's queued slices off.
	 *
	 * @param string $type Type.
	 * @return void
	 */
	public static function unschedule( $type ) {
		$args = array( (string) $type );
		wp_clear_scheduled_hook( self::HOOK, $args );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, $args, 'wpoptimizing' );
		}
	}

	/**
	 * Whether a held lock is from a worker that died. Pure.
	 *
	 * @param mixed $held  Lock value (start time).
	 * @param int   $now   Now.
	 * @param int   $stale Seconds after which it is a dead worker's.
	 * @return bool
	 */
	public static function lock_is_stale( $held, $now, $stale = 150 ) {
		return (int) $held > 0 && ( (int) $now - (int) $held ) > max( 30, (int) $stale );
	}

	/**
	 * Seconds one slice may work: longer from a real cron (no web server to time out), never near
	 * PHP's own limit.
	 *
	 * @param string $type Type.
	 * @return float
	 */
	public static function budget( $type ) {
		$budget = ( 'cli' === PHP_SAPI ) ? 50 : 20;
		$max    = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$budget = min( $budget, max( 5, $max - 10 ) );
		}
		/**
		 * Filters how many seconds one slice of a background job may work.
		 *
		 * @since 0.1.0
		 * @param int    $budget Seconds.
		 * @param string $type   Job type.
		 */
		return (float) max( 3, (int) apply_filters( 'wpoptimizing_background_job_budget', $budget, (string) $type ) );
	}

	/**
	 * One slice of work. Hooked to HOOK; the status poll calls it too when the background has gone
	 * quiet.
	 *
	 * @param string $type Type.
	 * @return void
	 */
	public static function step( $type ) {
		$type = (string) $type;
		$job  = self::get( $type );
		if ( ! self::has_type( $type ) || ! self::is_active( $job ) ) {
			return;
		}
		$cfg  = self::$types[ $type ];
		$lock = self::LOCK . $type;
		$held = get_transient( $lock );
		if ( $held && ! self::lock_is_stale( $held, time(), (int) $cfg['stale'] ) ) {
			return; // Another worker has it.
		}
		if ( 'stopping' === $job['status'] ) {
			// Stopped while a slice worked, and that slice never came back to close it.
			$job['status']   = 'stopped';
			$job['finished'] = time();
			self::put( $type, $job );
			self::unschedule( $type );
			self::close( $type, $job, 'stopped' );
			delete_transient( $lock );
			return;
		}
		set_transient( $lock, time(), DAY_IN_SECONDS );
		self::arm_watchdog();

		// The server is busy: wait, and go on once it is under the limit again.
		$pct = self::load_pct();
		if ( null !== $pct && WPOPT_General_Cleanup::load_blocks( $pct, WPOPT_General_Cleanup::max_load(), 'waiting' === $job['status'] ) ) {
			$job['status']    = 'waiting';
			$job['heartbeat'] = time();
			$job['load']      = (int) round( $pct );
			self::put( $type, $job );
			delete_transient( $lock );
			self::enqueue( $type, MINUTE_IN_SECONDS );
			return;
		}
		$job['status'] = 'running';
		unset( $job['load'] );

		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}

		// The capability checks inside the process see the person who launched it, not "nobody".
		$prev_user = get_current_user_id();
		if ( $cfg['as_user'] && (int) $job['user'] > 0 && (int) $job['user'] !== $prev_user ) {
			wp_set_current_user( (int) $job['user'] );
		}
		// And in the language of whoever manages the plugin: what it writes is read on their screen.
		$switched = function_exists( 'wpoptimizing_switch_to_admin_locale' ) && wpoptimizing_switch_to_admin_locale();

		// The last slice died on this item: it does not get a second chance to take PHP down.
		if ( '' !== (string) $job['current'] ) {
			$item           = (string) $job['current'];
			$job['current'] = '';
			++$job['failed'];
			if ( is_callable( $cfg['poison'] ) ) {
				call_user_func_array( $cfg['poison'], array( &$job, $item ) );
			}
			self::put( $type, $job );
		}

		$until = microtime( true ) + self::budget( $type );
		$done  = (bool) call_user_func_array( $cfg['step'], array( &$job, $until ) );

		$job['heartbeat'] = time();
		$job['current']   = '';
		$stored           = self::get( $type );
		if ( 'stopping' === ( $stored['status'] ?? '' ) ) {
			// Stopped from the screen while this slice worked: what it did stays, nothing more is queued.
			$job['status']   = 'stopped';
			$job['finished'] = time();
			self::put( $type, $job );
			self::unschedule( $type );
			self::close( $type, $job, 'stopped' );
		} elseif ( $done ) {
			$job['status']   = 'done';
			$job['finished'] = time();
			self::put( $type, $job );
			self::unschedule( $type );
			self::close( $type, $job, 'done' );
		} else {
			self::put( $type, $job );
			self::enqueue( $type, 'waiting' === $job['status'] ? MINUTE_IN_SECONDS : 0 );
		}
		if ( $switched ) {
			restore_previous_locale();
		}
		if ( $cfg['as_user'] && get_current_user_id() !== $prev_user ) {
			wp_set_current_user( $prev_user );
		}
		delete_transient( $lock );
	}

	/**
	 * Close a job that ended (done or stopped): the type's 'finish', then the item list goes.
	 *
	 * @param string $type Type.
	 * @param array  $job  Job.
	 * @param string $how  done|stopped.
	 * @return void
	 */
	private static function close( $type, array $job, $how ) {
		$cfg = self::$types[ $type ] ?? array();
		if ( ! empty( $cfg['finish'] ) && is_callable( $cfg['finish'] ) ) {
			$prev_user = get_current_user_id();
			if ( ! empty( $cfg['as_user'] ) && (int) $job['user'] > 0 && (int) $job['user'] !== $prev_user ) {
				wp_set_current_user( (int) $job['user'] );
			}
			call_user_func( $cfg['finish'], $job, $how );
			if ( get_current_user_id() !== $prev_user ) {
				wp_set_current_user( $prev_user );
			}
		}
		delete_option( self::ITEMS . $type );
	}

	/**
	 * Hook target for HOOK.
	 *
	 * @param string $type Type.
	 * @return void
	 */
	public static function run_hook( $type = '' ) {
		self::step( (string) $type );
	}

	/**
	 * The watchdog: every job under way whose worker went quiet gets a new slice queued.
	 *
	 * @return void
	 */
	public static function watchdog() {
		$any = false;
		foreach ( array_keys( self::$types ) as $type ) {
			$job = self::get( $type );
			if ( ! self::is_active( $job ) ) {
				continue;
			}
			$any = true;
			if ( time() - (int) $job['heartbeat'] > 3 * MINUTE_IN_SECONDS ) {
				$held = get_transient( self::LOCK . $type );
				if ( $held && self::lock_is_stale( $held, time(), (int) self::$types[ $type ]['stale'] ) ) {
					delete_transient( self::LOCK . $type );
				}
				self::enqueue( $type );
			}
		}
		if ( $any ) {
			self::arm_watchdog();
		}
	}

	/**
	 * What the screen shows of a job. Pure.
	 *
	 * @param array|null $job Job.
	 * @return array
	 */
	public static function public_view( $job ) {
		if ( ! is_array( $job ) ) {
			return array( 'status' => 'none' );
		}
		// A job that measures its progress in its own unit (bytes of a file…) shows a percentage only.
		$own = isset( $job['progress_total'] );
		return array(
			'type'    => (string) ( $job['type'] ?? '' ),
			'status'  => (string) $job['status'],
			'done'    => $own ? (int) ( $job['progress'] ?? 0 ) : (int) ( $job['pos'] ?? 0 ),
			'total'   => $own ? (int) $job['progress_total'] : (int) ( $job['total'] ?? 0 ),
			'pct'     => $own,
			'failed'  => (int) ( $job['failed'] ?? 0 ),
			'load'    => (int) ( $job['load'] ?? 0 ),
			'label'   => self::label_of( (string) ( $job['type'] ?? '' ), $job ),
			'started' => (int) ( $job['started'] ?? 0 ),
		);
	}

	/**
	 * What a job is called on the screen, in the language of the person looking at it.
	 *
	 * @param string $type Type.
	 * @param array  $job  Job.
	 * @return string
	 */
	private static function label_of( $type, array $job ) {
		if ( isset( self::$types[ $type ] ) && is_callable( self::$types[ $type ]['label'] ) ) {
			$own = (string) call_user_func( self::$types[ $type ]['label'] );
			if ( '' !== $own ) {
				return $own;
			}
		}
		return (string) ( $job['label'] ?? '' );
	}

	/**
	 * The screen's status poll: report, and move the job on when the background has gone quiet.
	 *
	 * @param string $type Type.
	 * @return array
	 */
	public static function poll( $type ) {
		$job = self::get( $type );
		// A job waiting for the CPU is looked at again by its own minute-long schedule: the screen
		// polls every three seconds, and stepping it from here every 30 seconds put the work back
		// on a busy server from the very page that was watching it wait.
		$quiet = 'waiting' === ( $job['status'] ?? '' ) ? 2 * MINUTE_IN_SECONDS : 30;
		if ( self::has_type( $type ) && self::is_active( $job ) && time() - (int) $job['heartbeat'] > $quiet ) {
			$held = get_transient( self::LOCK . $type );
			if ( ! $held || self::lock_is_stale( $held, time(), (int) self::$types[ $type ]['stale'] ) ) {
				self::step( $type );
				$job = self::get( $type );
			}
		}
		return self::public_view( $job );
	}

	/**
	 * AJAX: how a job goes (and move it on). Nonce 'wpoptimizing_bgjob'.
	 *
	 * @return void
	 */
	public static function ajax_status() {
		self::ajax_guard();
		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in the guard.
		if ( ! self::has_type( $type ) ) {
			wp_send_json_error( array( 'message' => 'unknown' ), 400 );
		}
		wp_send_json_success( self::poll( $type ) );
	}

	/**
	 * AJAX: stop a job.
	 *
	 * @return void
	 */
	public static function ajax_stop() {
		self::ajax_guard();
		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in the guard.
		if ( ! self::has_type( $type ) ) {
			wp_send_json_error( array( 'message' => 'unknown' ), 400 );
		}
		self::stop( $type );
		wp_send_json_success( self::public_view( self::get( $type ) ) );
	}

	/**
	 * The common progress notice: one line per job under way (of the types that ask for it), with
	 * its bar and a Stop button, at the top of every screen of the plugin. It watches the job and
	 * reloads the page when it ends, so the job's own summary shows.
	 *
	 * @return void
	 */
	public static function render_panel() {
		$rows = array();
		foreach ( self::$types as $type => $cfg ) {
			if ( empty( $cfg['panel'] ) ) {
				continue;
			}
			$job = self::get( $type );
			if ( self::is_active( $job ) ) {
				$rows[ $type ] = self::public_view( $job );
			}
		}
		if ( empty( $rows ) ) {
			return;
		}
		foreach ( $rows as $type => $view ) {
			echo '<div class="notice notice-info wpopt-bgjob" data-type="' . esc_attr( $type ) . '">';
			echo '<p><strong class="wpopt-bgjob-label">' . esc_html( '' !== $view['label'] ? $view['label'] : __( 'Working in the background…', 'wpoptimizing' ) ) . '</strong> ';
			echo '<span class="wpopt-bgjob-state"></span> ';
			echo '<button type="button" class="button-link wpopt-bgjob-stop">' . esc_html__( 'Stop', 'wpoptimizing' ) . '</button></p>';
			echo wpoptimizing_progress_bar_markup( 'wpopt-bgjob-' . $type, '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Self-escaped markup helper.
			echo '<p class="description">' . esc_html__( 'It runs in the background: you can close this page and it will go on.', 'wpoptimizing' ) . '</p>';
			echo '</div>';
		}
		$strings = array(
			'nonce'    => wp_create_nonce( 'wpoptimizing_bgjob' ),
			/* translators: %s: server load in percent, e.g. "73%". */
			'wait'     => __( 'The server is busy (CPU at %s): waiting for it to calm down…', 'wpoptimizing' ),
			'stopping' => __( 'Stopping after the current batch…', 'wpoptimizing' ),
			/* translators: 1: items done, 2: items in all. */
			'count'    => __( '%1$s of %2$s', 'wpoptimizing' ),
			'jobs'     => $rows,
		);
		wp_print_inline_script_tag(
			'(function(){
	var AJAX=' . wp_json_encode( admin_url( 'admin-ajax.php' ) ) . ', S=' . wp_json_encode( $strings ) . ';
	function post(d){var b=new URLSearchParams();Object.keys(d).forEach(function(k){b.set(k,d[k]);});return fetch(AJAX,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded;charset=UTF-8"},body:b.toString()}).then(function(r){return r.json();});}
	document.querySelectorAll(".wpopt-bgjob").forEach(function(box){
		var type=box.getAttribute("data-type"),state=box.querySelector(".wpopt-bgjob-state"),fill=box.querySelector(".wpopt-pb-fill"),pctEl=box.querySelector(".wpopt-pb-pct"),stop=box.querySelector(".wpopt-bgjob-stop"),delay=3000;
		function paint(d){var t=d.total||0,n=Math.min(d.done||0,t),p=t?Math.round(n/t*100):0;if(fill){fill.style.width=Math.max(1,p)+"%";}if(pctEl){pctEl.textContent=p+"%";}
			if(!state){return;}
			if(d.status==="waiting"){state.textContent=String(S.wait).replace("%s",(d.load||0)+"%");}
			else if(d.status==="stopping"){state.textContent=S.stopping;}
			else{state.textContent=d.pct?"":"("+String(S.count).replace("%1$s",n.toLocaleString()).replace("%2$s",t.toLocaleString())+")";}}
		if(stop){stop.addEventListener("click",function(){stop.disabled=true;if(state){state.textContent=S.stopping;}post({action:"wpoptimizing_bgjob_stop",nonce:S.nonce,type:type}).catch(function(){});});}
		function tick(){post({action:"wpoptimizing_bgjob_status",nonce:S.nonce,type:type}).then(function(r){if(!r||!r.success){throw new Error("status");}delay=3000;var d=r.data||{};if(d.status==="running"||d.status==="waiting"||d.status==="stopping"){paint(d);setTimeout(tick,delay);}else{window.location.reload();}}).catch(function(){delay=Math.min(delay*2,30000);setTimeout(tick,delay);});}
		if(S.jobs[type]){paint(S.jobs[type]);}
		setTimeout(tick,1500);
	});
}());'
		);
	}

	/**
	 * Capability and nonce of the status and stop calls.
	 *
	 * @return void
	 */
	private static function ajax_guard() {
		if ( ! current_user_can( wpoptimizing_cap() ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		check_ajax_referer( 'wpoptimizing_bgjob', 'nonce' );
	}
}

add_action( WPOPT_Background_Job::HOOK, array( 'WPOPT_Background_Job', 'run_hook' ) );
add_action( WPOPT_Background_Job::WATCHDOG_HOOK, array( 'WPOPT_Background_Job', 'watchdog' ) );
add_action( 'wp_ajax_wpoptimizing_bgjob_status', array( 'WPOPT_Background_Job', 'ajax_status' ) );
add_action( 'wp_ajax_wpoptimizing_bgjob_stop', array( 'WPOPT_Background_Job', 'ajax_stop' ) );
