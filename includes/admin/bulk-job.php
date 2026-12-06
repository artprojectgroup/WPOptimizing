<?php
/**
 * «Process all» and «Delete selected» of the lists (orphaned records and files, autoload, unused
 * and duplicated media, cron events, tables, images) as a background job.
 *
 * WHY. The browser used to drive these: the whole list went into the page (20,000 items at most),
 * and the page sent it back 50 at a time. Closing the tab, a request that hit the host's time limit
 * or an item that took PHP down ended the action half-way, and there was no picking it up.
 *
 * HOW. The page asks for the job and watches it; the server works through the list on its own
 * (WPOPT_Background_Job). «Process all» no longer travels in the page: the list the screen shows is
 * kept on the server when the screen is drawn, and the button only names it.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/** Job type of the list actions. */
const WPOPT_BULK_JOB = 'bulk';

/**
 * Scopes the list actions accept.
 *
 * @return string[]
 */
function wpoptimizing_bulk_scopes() {
	$scopes = array( 'db', 'empty', 'fs', 'autoload', 'media_dupes', 'unused', 'cron', 'optimize_tables', 'convert_innodb', 'repair_tables', 'trust_unused' );
	return $scopes;
}

/**
 * Items per batch: tables and duplicates are heavy one by one (each OPTIMIZE or ALTER rebuilds a
 * table), so they go a few at a time and the progress moves. Pure.
 *
 * @param string $scope Scope.
 * @return int
 */
function wpoptimizing_bulk_batch_size( $scope ) {
	// Lite deletes attributed orphans one at a time (run_bulk_batch() takes one of each batch).
	$one_by_one = in_array( $scope, array( 'db', 'fs' ), true );
	if ( $one_by_one ) {
		return 1;
	}
	return in_array( $scope, array( 'optimize_tables', 'convert_innodb', 'repair_tables', 'media_dupes' ), true ) ? 3 : 50;
}

/** Separates the scope from the item in the list of a job with several scopes. */
const WPOPT_BULK_SEP = "\x1f";

/**
 * Launch, from the server's own code, a list job over one or several scopes in order (the
 * cascade after an uninstall: records, then files). One job token, so one backup and one Undo.
 *
 * @param array<string,string[]> $by_scope Scope => identifiers, in the order they go.
 * @param string                 $label    What the progress says.
 * @return array|WP_Error The job.
 */
function wpoptimizing_bulk_launch_internal( array $by_scope, $label = '' ) {
	$by_scope = array_filter( array_map( 'array_values', $by_scope ) );
	if ( empty( $by_scope ) ) {
		return new WP_Error( 'wpoptimizing_bulk_empty', 'nothing to do' );
	}
	if ( 1 === count( $by_scope ) ) {
		$scope = (string) key( $by_scope );
		$items = reset( $by_scope );
	} else {
		$scope = 'mixed';
		$items = array();
		foreach ( $by_scope as $sc => $ids ) {
			foreach ( $ids as $id ) {
				$items[] = $sc . WPOPT_BULK_SEP . $id;
			}
		}
	}
	return WPOPT_Background_Job::launch(
		WPOPT_BULK_JOB,
		array(
			'scope'       => $scope,
			'mode'        => 'internal',
			'token'       => substr( md5( wp_rand() . microtime() ), 0, 16 ),
			'destructive' => false,
			'label'       => '' !== $label ? $label : wpoptimizing_bulk_verb( 'mixed' === $scope ? 'db' : $scope ),
		),
		$items
	);
}

/**
 * The next batch of a job: its scope and items. In a job with several scopes a batch never
 * mixes two. Pure.
 *
 * @param array  $items Job list.
 * @param int    $pos   Cursor.
 * @param string $scope Job scope ('mixed' for several).
 * @param int    $max   Most items (0 = the scope's own batch size).
 * @return array{0:string,1:string[]}
 */
function wpoptimizing_bulk_next_batch( array $items, $pos, $scope, $max = 0 ) {
	if ( 'mixed' !== $scope ) {
		$n = $max > 0 ? $max : wpoptimizing_bulk_batch_size( $scope );
		return array( $scope, array_slice( $items, $pos, $n ) );
	}
	$first = explode( WPOPT_BULK_SEP, (string) ( $items[ $pos ] ?? '' ), 2 );
	$sc    = (string) $first[0];
	$n     = $max > 0 ? $max : wpoptimizing_bulk_batch_size( $sc );
	$out   = array();
	$count = count( $items );
	$taken = 0;
	for ( $i = $pos; $i < $count && $taken < $n; $i++ ) {
		$bits = explode( WPOPT_BULK_SEP, (string) $items[ $i ], 2 );
		if ( $bits[0] !== $sc ) {
			break;
		}
		$out[] = (string) ( $bits[1] ?? '' );
		++$taken;
	}
	return array( $sc, $out );
}

/**
 * Keep the full list a screen shows, for its «Process all». Written only when it changed, so
 * drawing the screen again costs a hash.
 *
 * @param string   $scope  Scope.
 * @param string[] $values Identifiers.
 * @return string Token the button carries.
 */
function wpoptimizing_bulk_list_store( $scope, array $values ) {
	$values = array_values( array_map( 'strval', $values ) );
	$token  = substr( md5( get_current_user_id() . '|' . $scope . '|' . md5( implode( "\n", $values ) ) ), 0, 20 );
	if ( ! get_transient( 'wpoptimizing_bulklist_m_' . $token ) ) {
		$packed = function_exists( 'gzcompress' ) ? 'z' . base64_encode( (string) gzcompress( (string) wp_json_encode( $values ), 6 ) ) : 'j' . wp_json_encode( $values ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe storage of our own list, not obfuscation.
		set_transient(
			'wpoptimizing_bulklist_' . $token,
			array(
				'scope' => (string) $scope,
				'user'  => get_current_user_id(),
				'data'  => $packed,
			),
			12 * HOUR_IN_SECONDS
		);
		set_transient( 'wpoptimizing_bulklist_m_' . $token, 1, 12 * HOUR_IN_SECONDS );
	}
	return $token;
}

/**
 * The list a screen kept, or null when it is not there any more (or is another person's, or of
 * another scope).
 *
 * @param string $token Token.
 * @param string $scope Scope it must be of.
 * @return string[]|null
 */
function wpoptimizing_bulk_list_load( $token, $scope ) {
	$token = preg_replace( '/[^a-f0-9]/', '', (string) $token );
	if ( '' === $token ) {
		return null;
	}
	$row = get_transient( 'wpoptimizing_bulklist_' . $token );
	if ( ! is_array( $row ) || (string) ( $row['scope'] ?? '' ) !== (string) $scope || (int) ( $row['user'] ?? 0 ) !== get_current_user_id() ) {
		return null;
	}
	$data = (string) ( $row['data'] ?? '' );
	if ( 'z' === substr( $data, 0, 1 ) && function_exists( 'gzuncompress' ) ) {
		$json = gzuncompress( (string) base64_decode( substr( $data, 1 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Our own stored list.
	} else {
		$json = substr( $data, 1 );
	}
	$list = json_decode( (string) $json, true );
	return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : null;
}

/**
 * What the progress bar says while a scope runs.
 *
 * @param string $scope Scope.
 * @return string
 */
function wpoptimizing_bulk_verb( $scope ) {
	$verbs = array(
		'optimize_tables' => __( 'Optimizing tables', 'wpoptimizing' ),
		'convert_innodb'  => __( 'Converting tables to InnoDB', 'wpoptimizing' ),
		'repair_tables'   => __( 'Checking and repairing tables', 'wpoptimizing' ),
		'unused'          => __( 'Deleting attachments', 'wpoptimizing' ),
		'trust_unused'    => __( 'Marking as known', 'wpoptimizing' ),
		'media_dupes'     => __( 'Deleting duplicates', 'wpoptimizing' ),
		'cron'            => __( 'Removing scheduled events', 'wpoptimizing' ),
		'autoload'        => __( 'Updating options', 'wpoptimizing' ),
		'db'              => __( 'Deleting records', 'wpoptimizing' ),
		'fs'              => __( 'Deleting files', 'wpoptimizing' ),
		'empty'           => __( 'Deleting records', 'wpoptimizing' ),
		'db_vetted'       => __( 'Deleting records', 'wpoptimizing' ),
		'image_opt'       => __( 'Optimizing images', 'wpoptimizing' ),
	);
	return $verbs[ $scope ] ?? '';
}

/**
 * One slice of the list job: batches from the cursor until the time is up.
 *
 * @param array $job   Job (updated).
 * @param float $until Stop at this microtime.
 * @return bool Whether the list is done.
 */
function wpoptimizing_bulk_job_step( array &$job, $until ) {
	if ( ! class_exists( 'WPOPT_Admin_UI' ) ) {
		return true;
	}
	$items = WPOPT_Background_Job::items( WPOPT_BULK_JOB );
	$total = count( $items );
	$scope = (string) $job['scope'];
	$ui    = new WPOPT_Admin_UI();
	$check = microtime( true );
	while ( (int) $job['pos'] < $total ) {
		if ( microtime( true ) >= $until || WPOPT_Background_Job::should_yield( $job, $check ) ) {
			return false;
		}
		$pos = (int) $job['pos'];
		// After a batch took PHP down, its items go one by one, so only the culprit is left out.
		list( $bscope, $chunk ) = wpoptimizing_bulk_next_batch( $items, $pos, $scope, $pos < (int) ( $job['solo_until'] ?? 0 ) ? 1 : 0 );
		if ( empty( $chunk ) ) {
			return true;
		}
		$final = ( $pos + count( $chunk ) ) >= $total;

		$job['batch'] = count( $chunk );
		WPOPT_Background_Job::mark_current( $job, (string) $pos );
		if ( WPOPT_Background_Job::stop_requested( $job ) ) {
			return false;
		}
		$done = (int) $ui->run_bulk_batch( $bscope, $chunk, $final, (string) $job['token'], ! empty( $job['destructive'] ) );
		// run_bulk_batch() answers 0 only when it refused the batch (no capability): the job ends.
		if ( $done < 1 ) {
			$job['pos'] = $total;
			return true;
		}
		$job['pos'] = $pos + count( $chunk );
		WPOPT_Background_Job::clear_current( $job );
	}
	return true;
}

/**
 * A batch took PHP down: try its items one by one; if it was already one, leave it out.
 *
 * @param array  $job  Job (updated).
 * @param string $item Offset of the batch.
 * @return void
 */
function wpoptimizing_bulk_job_poison( array &$job, $item ) {
	$pos   = (int) $item;
	$batch = (int) ( $job['batch'] ?? 1 );
	if ( $batch > 1 ) {
		$job['solo_until'] = $pos + $batch;
		$job['pos']        = $pos;
		--$job['failed']; // Not failed yet: it is about to be tried item by item.
	} else {
		$job['pos'] = $pos + 1;
	}
}

/**
 * Close the list job. Done: the last batch already wrote the summary. Stopped: say what was done.
 *
 * @param array  $job Job.
 * @param string $how done|stopped.
 * @return void
 */
function wpoptimizing_bulk_job_finish( array $job, $how ) {
	// A job the server launched by itself (after an uninstall…) refreshes the lists when it ends.
	if ( 'internal' === ( $job['mode'] ?? '' ) && function_exists( 'wpoptimizing_schedule_scan' ) ) {
		wpoptimizing_schedule_scan( 'post-clean' );
	}
	if ( 'stopped' !== $how || ! class_exists( 'WPOPT_Admin_UI' ) ) {
		return;
	}
	$scope = 'mixed' === $job['scope'] ? 'db' : (string) $job['scope'];
	if ( in_array( $scope, array( 'db', 'db_vetted', 'empty', 'fs', 'autoload' ), true ) ) {
		( new WPOPT_Admin_UI() )->finish_bulk_job( $scope, (string) $job['token'], true, 'stopped' );
		return;
	}
	foreach ( array( 'dedupe', 'unused', 'trust', 'cron', 'optimize', 'convert', 'imgopt' ) as $k ) {
		delete_transient( 'wpoptimizing_' . $k . '_acc' );
	}
	delete_transient( 'wpoptimizing_optimize_err' );
	delete_transient( 'wpoptimizing_convert_err' );
	set_transient(
		'wpoptimizing_flash',
		array(
			'code' => 'wpoptimizing_bulk',
			'msg'  => sprintf(
				/* translators: 1: items processed, 2: items in the list. */
				__( 'The action was stopped: %1$s of %2$s items were processed. You can run it again for the rest.', 'wpoptimizing' ),
				number_format_i18n( (int) $job['pos'] ),
				number_format_i18n( (int) $job['total'] )
			),
			'type' => 'warning',
		),
		10 * MINUTE_IN_SECONDS
	);
}

WPOPT_Background_Job::register(
	WPOPT_BULK_JOB,
	array(
		'step'    => 'wpoptimizing_bulk_job_step',
		'poison'  => 'wpoptimizing_bulk_job_poison',
		'finish'  => 'wpoptimizing_bulk_job_finish',
		'as_user' => true,
		// One OPTIMIZE or ALTER of a big table runs for minutes without a word: its lock is not a dead worker's.
		'stale'   => 30 * MINUTE_IN_SECONDS,
		// Shown on every screen of the plugin while it runs; the list screens show it in their own overlay.
		'panel'   => true,
	)
);

/**
 * The checks a list action passes before it starts: licence, a scan that may not be acted on
 * wholesale, an old report. Sends the error and ends the request when one fails.
 *
 * @param string $scope Scope.
 * @param string $mode  'all' or 'selected'.
 * @return void
 */
function wpoptimizing_bulk_gate( $scope, $mode ) {
	if ( ! in_array( $scope, wpoptimizing_bulk_scopes(), true ) ) {
		wp_send_json_error( array( 'message' => 'bad_scope' ), 400 );
	}


	// A BOUNDED UNUSED-MEDIA SCAN MAY NOT BE ACTED ON WHOLESALE. When the reference scan hits
	// its row cap it does not weigh a reference and discard it — it never sees it, so items
	// that ARE in use can be listed as unused. Deleting a selection somebody ticked after
	// looking at it is their call; deleting everything the list happens to contain is the one
	// action that turns a detection limit into missing images.
	//
	// The button is already withdrawn in that state, so this is the second lock, not the
	// first: a hidden control is not a guard.
	if ( 'unused' === $scope && 'all' === $mode && wpoptimizing_media_unused_scan_is_partial() ) {
		wp_send_json_error(
			array(
				'message' => 'partial_scan',
				'detail'  => __( 'This scan was bounded, so this list may include media that is actually in use. Select the items you have checked yourself instead.', 'wpoptimizing' ),
			),
			409
		);
	}
	// Nor on an old report: the whole list is only as true as the day it was made.
	if ( in_array( $scope, array( 'unused', 'media_dupes' ), true ) && 'all' === $mode && wpoptimizing_media_report_is_stale() ) {
		wp_send_json_error( array( 'message' => 'stale_report' ), 409 );
	}
}

/**
 * AJAX: launch a list action in the background.
 *
 * @return void
 */
function wpoptimizing_ajax_bulk_job_launch() {
	if ( ! current_user_can( wpoptimizing_cap() ) ) {
		wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
	}
	check_ajax_referer( 'wpoptimizing_bulk', 'nonce' );

	$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
	$mode  = isset( $_POST['mode'] ) && 'selected' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ? 'selected' : 'all';
	wpoptimizing_bulk_gate( $scope, $mode );

	if ( 'all' === $mode ) {
		$token = isset( $_POST['list'] ) ? sanitize_key( wp_unslash( $_POST['list'] ) ) : '';
		$ids   = wpoptimizing_bulk_list_load( $token, $scope );
		if ( null === $ids ) {
			wp_send_json_error(
				array(
					'message' => 'list_gone',
					'detail'  => __( 'This list is no longer available. Reload the page and try again.', 'wpoptimizing' ),
				),
				409
			);
		}
	} else {
		$ids = array();
		if ( isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ) {
			$ids = array_map( 'sanitize_text_field', wp_unslash( $_POST['ids'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each one is sanitized by the map.
		}
		$ids = array_slice( $ids, 0, 20000 );
	}
	$ids = array_values( array_filter( array_unique( $ids ), 'strlen' ) );

	// Lite deletes attributed orphans one at a time (see render_bulk_controls()).
	$one_by_one = in_array( $scope, array( 'db', 'fs' ), true );
	if ( $one_by_one ) {
		$ids = array_slice( $ids, 0, 1 );
	}
	if ( empty( $ids ) ) {
		wp_send_json_error( array( 'message' => 'empty' ), 400 );
	}

	$job = WPOPT_Background_Job::launch(
		WPOPT_BULK_JOB,
		array(
			'scope'       => $scope,
			'mode'        => $mode,
			'token'       => substr( md5( wp_rand() . microtime() ), 0, 16 ),
			'destructive' => ! empty( $_POST['wpopt_destructive'] ),
			'label'       => wpoptimizing_bulk_verb( $scope ),
		),
		$ids
	);
	if ( is_wp_error( $job ) ) {
		wp_send_json_error(
			array(
				'message' => 'busy',
				'detail'  => $job->get_error_message(),
			),
			409
		);
	}
	if ( function_exists( 'wpoptimizing_audit_log' ) ) {
		wpoptimizing_audit_log(
			'bulk_job_start',
			array(
				'scope' => $scope,
				'mode'  => $mode,
				'count' => count( $ids ),
			)
		);
	}
	wp_send_json_success( WPOPT_Background_Job::public_view( $job ) );
}
add_action( 'wp_ajax_wpoptimizing_bulk_job_start', 'wpoptimizing_ajax_bulk_job_launch' );
