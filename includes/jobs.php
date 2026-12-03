<?php
/**
 * The background jobs that are not list actions (those are in admin/bulk-job.php): restoring a
 * backup, the manual backup, large deletes, the media analysis asked for from outside (REST) and the media audit.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/*
 * Restoring a backup (Backups tab, Undo). The work itself is in WPOptimizing_Backups_Trait:
 * restore_backup_slice(), restore_backup_poison(), restore_backup_close().
 */
WPOPT_Background_Job::register(
	'restore',
	array(
		'step'    => static function ( array &$job, $until ) {
			return class_exists( 'WPOPT_Admin_UI' ) ? ( new WPOPT_Admin_UI() )->restore_backup_slice( $job, $until ) : true;
		},
		'poison'  => static function ( array &$job, $item ) {
			if ( class_exists( 'WPOPT_Admin_UI' ) ) {
				( new WPOPT_Admin_UI() )->restore_backup_poison( $job, $item );
			}
		},
		'finish'  => static function ( array $job, $how ) {
			if ( class_exists( 'WPOPT_Admin_UI' ) ) {
				( new WPOPT_Admin_UI() )->restore_backup_close( $job, $how );
			}
		},
		'as_user' => true,
		'stale'   => 10 * MINUTE_IN_SECONDS,
		'panel'   => true,
	)
);

/*
 * Entries too big for one request (a meta key or an Action Scheduler hook with hundreds of
 * thousands of rows, a table of gigabytes): WPOptimizing_Big_Delete_Trait.
 */
WPOPT_Background_Job::register(
	'big_delete',
	array(
		'step'    => static function ( array &$job, $until ) {
			return class_exists( 'WPOPT_Admin_UI' ) ? ( new WPOPT_Admin_UI() )->big_delete_slice( $job, $until ) : true;
		},
		'poison'  => static function ( array &$job, $item ) {
			if ( class_exists( 'WPOPT_Admin_UI' ) ) {
				( new WPOPT_Admin_UI() )->big_delete_poison( $job, $item );
			}
		},
		'finish'  => static function ( array $job, $how ) {
			if ( class_exists( 'WPOPT_Admin_UI' ) ) {
				( new WPOPT_Admin_UI() )->big_delete_close( $job, $how );
			}
		},
		'as_user' => true,
		'stale'   => 10 * MINUTE_IN_SECONDS,
		'panel'   => true,
	)
);

/*
 * The manual backup (Backups tab): the scan's lists copied from a cursor. The work itself is in
 * WPOptimizing_Backups_Trait: manual_backup_slice(), manual_backup_poison(), manual_backup_close().
 */
WPOPT_Background_Job::register(
	'manual_backup',
	array(
		'step'    => static function ( array &$job, $until ) {
			return class_exists( 'WPOPT_Admin_UI' ) ? ( new WPOPT_Admin_UI() )->manual_backup_slice( $job, $until ) : true;
		},
		'poison'  => static function ( array &$job, $item ) {
			if ( class_exists( 'WPOPT_Admin_UI' ) ) {
				( new WPOPT_Admin_UI() )->manual_backup_poison( $job, $item );
			}
		},
		'finish'  => static function ( array $job, $how ) {
			if ( class_exists( 'WPOPT_Admin_UI' ) ) {
				( new WPOPT_Admin_UI() )->manual_backup_close( $job, $how );
			}
		},
		'as_user' => true,
		'stale'   => 10 * MINUTE_IN_SECONDS,
		'panel'   => true,
	)
);

/**
 * Working folder of the media analysis run as a background job: its own, so it never touches
 * the unified scan's.
 *
 * @return string
 */
function wpoptimizing_media_bgjob_dir() {
	return trailingslashit( WPOPT_DIR ) . 'media-job-bg';
}

/**
 * One slice of the media analysis job (WPOPT_Media_Analysis_Job keeps its own cursor on disk and
 * gets over a step that died by itself).
 *
 * @param array $job   Job (updated).
 * @param float $until Stop at this microtime.
 * @return bool Whether the report is complete.
 */
function wpoptimizing_media_bgjob_step( array &$job, $until ) {
	if ( ! class_exists( 'WPOPT_Media_Analysis_Job' ) ) {
		return true;
	}
	$mj = new WPOPT_Media_Analysis_Job(
		array(
			'progress' => static function ( $pct ) use ( &$job ) {
				$job['progress'] = max( 0, min( 100, (int) $pct ) );
			},
		),
		wpoptimizing_media_bgjob_dir()
	);
	if ( empty( $job['begun'] ) ) {
		$mj->reset(); // A folder left by an earlier run is not this one's.
		$job['begun'] = 1;
	}
	if ( ! $mj->step( max( 1.0, (float) $until - microtime( true ) ) ) ) {
		return false;
	}
	wpoptimizing_media_analysis_finish( $mj->report() );
	$mj->reset();
	$job['progress'] = 100;
	return true;
}

WPOPT_Background_Job::register(
	'media_analysis',
	array(
		'step'   => 'wpoptimizing_media_bgjob_step',
		'label'  => static function () {
			return __( 'Analyzing the media library', 'wpoptimizing' );
		},
		'finish' => static function ( array $job, $how ) {
			if ( 'stopped' === $how && class_exists( 'WPOPT_Media_Analysis_Job' ) ) {
				( new WPOPT_Media_Analysis_Job( array(), wpoptimizing_media_bgjob_dir() ) )->reset();
			}
		},
		'stale'  => 5 * MINUTE_IN_SECONDS,
	)
);

/**
 * Launch the media analysis in the background, unless it is already under way.
 *
 * @return array The job.
 */
function wpoptimizing_media_bgjob_launch() {
	$job = WPOPT_Background_Job::get( 'media_analysis' );
	if ( WPOPT_Background_Job::is_active( $job ) ) {
		return $job;
	}
	$job = WPOPT_Background_Job::launch(
		'media_analysis',
		array(
			'progress'       => 0,
			'progress_total' => 100,
			'label'          => __( 'Analyzing the media library', 'wpoptimizing' ),
		)
	);
	return is_array( $job ) ? $job : (array) WPOPT_Background_Job::get( 'media_analysis' );
}


