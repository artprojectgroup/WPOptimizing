<?php
/**
 * MainWP, child side: WPOptimizing in the MainWP Dashboard.
 *
 * The Dashboard extension (a separate plugin, `wpoptimizing-mainwp`) talks to this site through
 * the MainWP Child's own channel; nothing here opens a route of its own. Two filters of the
 * Child 6.5, read in its code:
 *
 *  - `mainwp_site_sync_others_data` (class-mainwp-child-stats.php, stats_others_data()): on every
 *    sync, when the Dashboard asks for `othersData['wpoptimizing']`, the site adds its status.
 *  - `mainwp_child_extra_execution` (class-mainwp-child-callable.php, extra_execution()): one
 *    action per request, named in `$_POST['wpoptimizing_action']`.
 *
 * What each edition answers (decided 26/11/2026). Free: the site shows up with its status, and
 * the Dashboard can analyse it and flush its caches — exactly what its administrator can do.
 * Pro: also cleanup by profile, the cleanup and analysis schedules and a results summary. In
 * the free build the Pro branches are not there (they are removed when it is built); those
 * actions answer `pro_required`.
 *
 * SECURITY. There is no nonce and no capability check here, on purpose, and THIS HANDLER IS
 * THE SECURITY BOUNDARY:
 *  - Authentication is the Child's: it verifies the Dashboard's OpenSSL signature
 *    (`mainwpsignature`, MainWP_Connect::parse_init_auth()) and logs in as the connected
 *    administrator before it applies either filter. A forged or unsigned request never reaches
 *    them. A nonce protects a browser session from cross-site requests; this request has no
 *    browser and no session, so a nonce would protect nothing and the Dashboard could not get one.
 *  - Because the request runs as that administrator, current_user_can() is always true here and
 *    would check nothing either. So nothing is decided by capability: every action is in a closed
 *    allow-list (wpoptimizing_mainwp_handlers()), every parameter is checked against its own
 *    allow-list, nothing else of the request is read, and an action that is not ours is left
 *    for whoever it belongs to — `$information` passes through untouched.
 *  - Destructive work needs the site's own consent: cleanup only with «Allow cleanup from
 *    MainWP» switched on, on the site (option wpoptimizing_mainwp_cleanup, off by default).
 *    Reading, analysing and flushing caches need nothing more than the connection, because they
 *    are what the connected administrator can already do.
 *
 * Loaded from wpoptimizing.php on plugins_loaded, only while the MainWP Child is active.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Version of the shape this site answers with. The extension reads it before anything else.
 */
const WPOPT_MAINWP_SCHEMA = 1;

/**
 * Register the two Child filters, and load the engine on the Child's own requests.
 *
 * The Child handles its requests on a front-end `init` (priority 9999), where the engine is not
 * loaded. Without it there would be no cleanup class, no activity log and — in Pro — no update
 * channel, so the Dashboard would not see a pending WPOptimizing update. Only requests carrying
 * the Child's signature field pay for it; whether that signature is valid is the Child's to
 * decide before any of our filters run.
 *
 * @return void
 */
function wpoptimizing_mainwp_boot() {
	add_filter( 'mainwp_site_sync_others_data', 'wpoptimizing_mainwp_sync', 10, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- MainWP Child's hook.
	add_filter( 'mainwp_child_extra_execution', 'wpoptimizing_mainwp_execute', 10, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- MainWP Child's hook.
	if ( isset( $_POST['mainwpsignature'] ) && function_exists( 'wpoptimizing_load_engine' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence only; the Child authenticates it.
		wpoptimizing_load_engine();
	}
}
wpoptimizing_mainwp_boot();

/**
 * Sync: add this site's status when the Dashboard asks for it.
 *
 * @param mixed $information What the Child sends back.
 * @param mixed $others      What the Dashboard asked for (decoded othersData).
 * @return mixed
 */
function wpoptimizing_mainwp_sync( $information, $others ) {
	if ( ! is_array( $others ) || ! array_key_exists( 'wpoptimizing', $others ) || ! is_array( $information ) ) {
		return $information;
	}
	$information['wpoptimizing'] = wpoptimizing_mainwp_status();
	return $information;
}

/**
 * An action from the Dashboard. Not ours (no `wpoptimizing_action`): passed through untouched.
 *
 * @param mixed $information What the Child sends back.
 * @param mixed $post        The request ($_POST, slashed by WordPress).
 * @return mixed
 */
function wpoptimizing_mainwp_execute( $information, $post ) {
	if ( ! is_array( $post ) || ! isset( $post['wpoptimizing_action'] ) ) {
		return $information;
	}
	if ( ! is_array( $information ) ) {
		$information = array();
	}
	$action                      = is_string( $post['wpoptimizing_action'] ) ? sanitize_key( wp_unslash( $post['wpoptimizing_action'] ) ) : '';
	$information['wpoptimizing'] = wpoptimizing_mainwp_dispatch( $action, $post );
	return $information;
}

/**
 * The closed list of actions, as action => handler. '' marks an action of Pro that this build
 * does not have: it answers `pro_required`.
 *
 * @return array<string,string>
 */
function wpoptimizing_mainwp_handlers() {
	$handlers = array(
		'status'          => 'wpoptimizing_mainwp_do_status',
		'flush'           => 'wpoptimizing_mainwp_do_flush',
		'scan'            => 'wpoptimizing_mainwp_do_scan',
		'cleanup'         => '',
		'set_schedule'    => '',
		'results_summary' => '',
	);
	return $handlers;
}

/**
 * Run one action and record it in the activity log.
 *
 * @param string $action Action, already sanitised.
 * @param array  $post   The request.
 * @return array{ok:bool,code:string,data:mixed,message:string}
 */
function wpoptimizing_mainwp_dispatch( $action, array $post ) {
	$handlers = wpoptimizing_mainwp_handlers();
	if ( ! isset( $handlers[ $action ] ) ) {
		return wpoptimizing_mainwp_reply( false, 'unknown_action', null, __( 'Unknown WPOptimizing action.', 'wpoptimizing' ) );
	}
	if ( '' === $handlers[ $action ] ) {
		$reply = wpoptimizing_mainwp_reply( false, 'pro_required', null, __( 'This is a WPOptimizing Pro feature; it is not included in this plugin.', 'wpoptimizing' ) );
	} else {
		$reply = call_user_func( $handlers[ $action ], $post );
	}

	// Everything that changes something is recorded, refusals too; reading (status, summary)
	// is not, or every Dashboard refresh would fill the journal.
	if ( ! in_array( $action, array( 'status', 'results_summary' ), true ) && function_exists( 'wpoptimizing_activity_remote' ) ) {
		$what = $action;
		foreach ( array( 'scope', 'profile', 'cleanup', 'scan' ) as $param ) {
			$value = wpoptimizing_mainwp_param( $post, $param );
			if ( '' !== $value ) {
				$what .= ' ' . $param . '=' . $value;
			}
		}
		wpoptimizing_activity_remote( $what . ' → ' . $reply['code'], 'MainWP' );
	}
	return $reply;
}

/**
 * One answer, always the same shape.
 *
 * @param bool   $ok      Whether it worked.
 * @param string $code    ok|unknown_action|pro_required|not_allowed|already_running|failed.
 * @param mixed  $data    Payload (null when there is none).
 * @param string $message Human message, translated.
 * @return array{ok:bool,code:string,data:mixed,message:string}
 */
function wpoptimizing_mainwp_reply( $ok, $code, $data, $message ) {
	return array(
		'ok'      => (bool) $ok,
		'code'    => (string) $code,
		'data'    => $data,
		'message' => (string) $message,
	);
}

/**
 * A request parameter as a key (a-z, 0-9, _ and -), '' when missing or not a string. Every value
 * is then checked against its own allow-list by the handler that reads it.
 *
 * @param array  $post Request.
 * @param string $name Parameter.
 * @return string
 */
function wpoptimizing_mainwp_param( array $post, $name ) {
	if ( ! isset( $post[ $name ] ) || ! is_string( $post[ $name ] ) ) {
		return '';
	}
	return substr( sanitize_key( wp_unslash( $post[ $name ] ) ), 0, 32 );
}

/**
 * The status, as the sync and the `status` action send it. Bounded: counts, dates and labels;
 * no rows, no personal data, no server paths.
 *
 * @return array<string,mixed>
 */
function wpoptimizing_mainwp_status() {
	if ( function_exists( 'wpoptimizing_load_engine' ) ) {
		wpoptimizing_load_engine();
	}
	$snap        = wpoptimizing_status_snapshot();
	$last_run    = (int) $snap['general_cleanup']['last_run'];
	$license     = null; // Nothing to report in the free edition.
	$edition     = 'lite';
	$allowed     = false;
	$profiles    = array();
	$next_wanted = false;

	return array(
		'schema'            => WPOPT_MAINWP_SCHEMA,
		'version'           => (string) $snap['version'],
		'edition'           => $edition,
		'license_active'    => $license,
		'health'            => null === $snap['health_score'] ? null : max( 0, min( 100, (int) $snap['health_score'] ) ),
		'recoverable_bytes' => (int) $snap['results']['reclaimable_bytes'],
		'orphans'           => (int) $snap['results']['orphan'],
		'last_scan'         => $snap['last_scan'] > 0 ? (int) $snap['last_scan'] : null,
		// Queued counts as running, as «scan» itself judges it: right after «Analyze», the row said
		// nothing was running while a second «Analyze» was refused (WP Total Updater, 01/12/2026).
		'scan_running'      => (bool) $snap['scan_in_progress'] || ( function_exists( 'wpoptimizing_scan_event_pending' ) && wpoptimizing_scan_event_pending() ),
		'last_cleanup'      => $last_run > 0 ? array(
			'time'    => $last_run,
			'summary' => wpoptimizing_status_cleanup_summary( (array) $snap['general_cleanup']['last_stats'] ),
		) : null,
		// The free edition only cleans by hand: there is never a next cleanup to report.
		'next_cleanup'      => $next_wanted ? wpoptimizing_mainwp_next( 'wpoptimizing_general_cleanup_cron' ) : null,
		'next_scan'         => wpoptimizing_mainwp_next( 'wpoptimizing_scan_cron', 'wpoptimizing_cron_scan' ),
		'page_cache'        => wpoptimizing_mainwp_page_cache(),
		'object_cache'      => wpoptimizing_mainwp_object_cache(),
		'remote'            => array(
			'cleanup_allowed' => $allowed,
			'actions'         => wpoptimizing_mainwp_actions(),
		),
		'profiles'          => $profiles,
	);
}

/**
 * The actions this site accepts right now.
 *
 * @return string[]
 */
function wpoptimizing_mainwp_actions() {
	$actions = array( 'status', 'flush', 'scan' );
	return $actions;
}

/**
 * Earliest run of any of these cron hooks, whatever their arguments; null when none is queued.
 *
 * @param string ...$hooks Hook names.
 * @return int|null
 */
function wpoptimizing_mainwp_next( ...$hooks ) {
	$next = null;
	foreach ( (array) ( function_exists( '_get_cron_array' ) ? _get_cron_array() : array() ) as $ts => $events ) {
		foreach ( $hooks as $hook ) {
			if ( is_array( $events ) && ! empty( $events[ $hook ] ) && ( null === $next || (int) $ts < $next ) ) {
				$next = (int) $ts;
			}
		}
	}
	return $next;
}

/**
 * Who serves this site's pages from a cache: ours, another plugin or the host, or nobody.
 *
 * @return array{active:bool,ours:bool,provider:string}
 */
function wpoptimizing_mainwp_page_cache() {
	$ours     = function_exists( 'wpoptimizing_page_cache_is_active' ) && wpoptimizing_page_cache_is_active()
		&& defined( 'WPOPT_ADVCACHE_DEST' ) && wpoptimizing_page_cache_is_ours( WPOPT_ADVCACHE_DEST );
	$provider = $ours ? 'WPOptimizing' : '';
	if ( ! $ours && function_exists( 'wpoptimizing_page_cache_coexistence' ) ) {
		if ( function_exists( 'wpoptimizing_load_lib' ) ) {
			wpoptimizing_load_lib( 'includes/host-cache.php' ); // The host and plugin caches it lists.
		}
		$co = wpoptimizing_page_cache_coexistence();
		if ( ! empty( $co['caches'] ) ) {
			$provider = (string) reset( $co['caches'] );
		} elseif ( ! empty( $co['foreign_dropin'] ) && function_exists( 'wpoptimizing_dropin_owner' ) ) {
			$provider = (string) wpoptimizing_dropin_owner( WPOPT_ADVCACHE_DEST )['name'];
		}
	}
	return array(
		'active'   => $ours || '' !== $provider,
		'ours'     => $ours,
		'provider' => $provider,
	);
}

/**
 * The persistent object cache: whether there is one working, and which.
 *
 * @return array{active:bool,backend:string}
 */
function wpoptimizing_mainwp_object_cache() {
	$p       = function_exists( 'wpoptimizing_object_cache_provider' )
		? wpoptimizing_object_cache_provider()
		: array(
			'active' => function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache(),
			'ours'   => false,
			'name'   => '',
		);
	$backend = '';
	if ( ! empty( $p['active'] ) ) {
		$backend = (string) $p['name'];
		if ( ! empty( $p['ours'] ) ) {
			// Our drop-in names its store (redis, apcu, sqlite…).
			$store   = isset( $GLOBALS['wp_object_cache'] ) && is_object( $GLOBALS['wp_object_cache'] ) && method_exists( $GLOBALS['wp_object_cache'], 'stats' )
				? (string) ( $GLOBALS['wp_object_cache']->stats()['backend'] ?? '' )
				: '';
			$backend = 'WPOptimizing' . ( '' !== $store ? ' (' . sanitize_key( $store ) . ')' : '' );
		}
	}
	return array(
		'active'  => ! empty( $p['active'] ),
		'backend' => $backend,
	);
}

/**
 * `status`: the same array the sync sends.
 *
 * @return array
 */
function wpoptimizing_mainwp_do_status() {
	return wpoptimizing_mainwp_reply( true, 'ok', wpoptimizing_mainwp_status(), '' );
}

/**
 * `flush`: empty the page caches ('page') or every cache including the object cache ('all', the
 * default), exactly as the toolbar's «Flush caches» does.
 *
 * @param array $post Request.
 * @return array
 */
function wpoptimizing_mainwp_do_flush( array $post ) {
	$scope = wpoptimizing_mainwp_param( $post, 'scope' );
	$scope = '' === $scope ? 'all' : $scope;
	if ( ! in_array( $scope, array( 'page', 'all' ), true ) ) {
		return wpoptimizing_mainwp_reply( false, 'failed', null, __( 'Unknown cache scope.', 'wpoptimizing' ) );
	}
	if ( function_exists( 'wpoptimizing_load_lib' ) ) {
		wpoptimizing_load_lib( 'includes/host-cache.php' );
	}
	if ( ! function_exists( 'wpoptimizing_flush_all_caches' ) ) {
		return wpoptimizing_mainwp_reply( false, 'failed', null, __( 'The caches could not be cleared.', 'wpoptimizing' ) );
	}
	$caches = array_values( array_map( 'strval', (array) wpoptimizing_flush_all_caches( $scope ) ) );
	return wpoptimizing_mainwp_reply(
		true,
		'ok',
		array(
			'scope'  => $scope,
			'caches' => $caches,
		),
		__( 'Caches cleared.', 'wpoptimizing' )
	);
}

/**
 * `scan`: queue an analysis in WP-Cron, as the API does; it runs in the background and the next
 * sync shows it running, then its results.
 *
 * @return array
 */
function wpoptimizing_mainwp_do_scan() {
	// An automatic analysis already under way may be waiting for the off-peak window (it does
	// not hold the lock while it waits). The Dashboard asked for one now, so that one becomes
	// the MainWP analysis and goes on straight away instead of starting a second one.
	$state = function_exists( 'wpoptimizing_scan_state' ) ? wpoptimizing_scan_state() : get_option( 'wpoptimizing_scan_state', null );
	if ( is_array( $state ) && isset( $state['index'] ) && function_exists( 'wpoptimizing_scan_enqueue_step' ) ) {
		if ( function_exists( 'wpoptimizing_scan_reason_is_requested' ) && ! wpoptimizing_scan_reason_is_requested( isset( $state['reason'] ) ? $state['reason'] : '' ) ) {
			$state['reason'] = 'mainwp';
			update_option( 'wpoptimizing_scan_state', $state, false );
			// The waiting scan left its next step up to 15 minutes ahead, and only one step is
			// queued at a time: take that one out so the next step runs now.
			wp_clear_scheduled_hook( 'wpoptimizing_cron_scan_step' );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( 'wpoptimizing_cron_scan_step', array(), 'wpoptimizing' );
			}
			wpoptimizing_scan_enqueue_step();
			return wpoptimizing_mainwp_reply( true, 'ok', array( 'scheduled' => true ), __( 'Analysis queued.', 'wpoptimizing' ) );
		}
		return wpoptimizing_mainwp_reply( false, 'already_running', null, __( 'An analysis is already running or queued.', 'wpoptimizing' ) );
	}
	if ( get_transient( 'wpoptimizing_scan_lock' ) || ( function_exists( 'wpoptimizing_scan_event_pending' ) && wpoptimizing_scan_event_pending() ) ) {
		return wpoptimizing_mainwp_reply( false, 'already_running', null, __( 'An analysis is already running or queued.', 'wpoptimizing' ) );
	}
	if ( ! function_exists( 'wpoptimizing_schedule_scan' ) ) {
		return wpoptimizing_mainwp_reply( false, 'failed', null, __( 'The analysis could not be started.', 'wpoptimizing' ) );
	}
	wpoptimizing_schedule_scan( 'mainwp' );
	return wpoptimizing_mainwp_reply( true, 'ok', array( 'scheduled' => true ), __( 'Analysis queued.', 'wpoptimizing' ) );
}

