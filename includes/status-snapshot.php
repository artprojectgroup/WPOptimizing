<?php
/**
 * The site's WPOptimizing status, computed once for everything that reports it remotely.
 *
 * The REST route GET /status (Pro) and the MainWP integration (both editions) report the same
 * numbers; before 26/11/2026 the computation lived inside the REST callback, which Lite does not
 * ship. It moved here so the free edition can answer MainWP with exactly what the API answers,
 * and so the two can never drift apart.
 *
 * The scan counters it reads (wpoptimizing_network_count_dir(), wpoptimizing_scan_count_file())
 * live here too, for the same reason.
 *
 * Read-only and engine-free at load: no hooks, nothing runs until called. Loaded by
 * wpoptimizing_load_engine() and, from a REST request (no engine), by wpoptimizing_load_lib().
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Count scan rows by status for a given site's data directory.
 * Reads the per-blog wp-scan-db.csv + wp-scan-fs.csv directly (no DB queries,
 * no engine classes). Shared by the network dashboard, the dashboard screen, the REST API
 * and MainWP.
 *
 * @param string $dir Absolute data directory for the site.
 * @return array{total:int,orphan:int,pending:int,size:int,reclaimable:int}
 */
function wpoptimizing_network_count_dir( $dir ) {
	$out = array(
		'total'       => 0,
		'orphan'      => 0,
		'pending'     => 0,
		'size'        => 0,
		'reclaimable' => 0,
	);
	foreach ( array( '/wp-scan-db.csv', '/wp-scan-fs.csv' ) as $file ) {
		$one = wpoptimizing_scan_count_file( $dir . $file );
		foreach ( array_keys( $out ) as $key ) {
			$out[ $key ] += $one[ $key ];
		}
	}
	return $out;
}

/**
 * Count the rows of ONE scan CSV by status, and by row type × status. Never the rows themselves.
 *
 * Status is the project status the scan wrote: 'orphan' (safe to delete, its size counts as
 * reclaimable), '' or 'none' (still pending attribution, counted as 'pending'), or whatever else
 * it says ('active', 'inactive'…). The type is the scan's own first column (option, table, file…).
 *
 * @param string $path Absolute path of wp-scan-db.csv or wp-scan-fs.csv.
 * @return array{total:int,orphan:int,pending:int,size:int,reclaimable:int,by_type:array<string,array<string,int>>}
 */
function wpoptimizing_scan_count_file( $path ) {
	$out = array(
		'total'       => 0,
		'orphan'      => 0,
		'pending'     => 0,
		'size'        => 0,
		'reclaimable' => 0,
		'by_type'     => array(),
	);
	if ( ! is_readable( $path ) ) {
		return $out;
	}
	$fh = wpoptimizing_scan_read_handle( $path ); // decrypts if encrypted at rest (cross-blog: wp_salt key is network-stable)
	if ( ! $fh ) {
		return $out;
	}
	$first = fgets( $fh );
	if ( false === $first ) {
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $out;
	}
	$delims = array(
		','  => substr_count( $first, ',' ),
		"\t" => substr_count( $first, "\t" ),
		';'  => substr_count( $first, ';' ),
	);
	arsort( $delims );
	$delim  = (string) array_key_first( $delims );
	$header = str_getcsv( $first, $delim, '"', '\\' );
	$hmap   = $header ? array_flip( array_map( 'strtolower', array_map( 'trim', $header ) ) ) : array();
	$si     = $hmap['project_status'] ?? $hmap['proyecto_estado'] ?? $hmap['status'] ?? null;
	$bi     = $hmap['size_bytes'] ?? $hmap['tamano'] ?? $hmap['size'] ?? null;
	$ti     = $hmap['type'] ?? $hmap['tipo'] ?? null;
	while ( ( $row = fgetcsv( $fh, 0, $delim, '"', '\\' ) ) !== false ) {
		++$out['total'];
		$st   = null !== $si ? strtolower( trim( (string) ( $row[ $si ] ?? '' ) ) ) : '';
		$size = null !== $bi ? (int) ( $row[ $bi ] ?? 0 ) : 0;
		if ( 'orphan' === $st ) {
			++$out['orphan'];
			$out['reclaimable'] += $size; // orphans are safe to delete
		} elseif ( '' === $st || 'none' === $st ) {
			++$out['pending'];
			$st = 'pending';
		}
		$out['size'] += $size;
		// Bounded: a type or a status the scan never writes (a corrupt row) does not grow this.
		$type = null !== $ti ? substr( preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) ( $row[ $ti ] ?? '' ) ) ), 0, 32 ) : '';
		$type = '' === $type ? 'other' : $type;
		$st   = substr( preg_replace( '/[^a-z0-9_-]/', '', $st ), 0, 32 );
		if ( isset( $out['by_type'][ $type ] ) || count( $out['by_type'] ) < 40 ) {
			$out['by_type'][ $type ][ $st ] = ( $out['by_type'][ $type ][ $st ] ?? 0 ) + 1;
		}
	}
	fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return $out;
}

/**
 * The current Health Score (0-100) from the latest performance snapshot. Null when there is no
 * history yet, or when the analytics code is not loaded on this request.
 *
 * @return int|null
 */
function wpoptimizing_status_health_score() {
	if ( ! class_exists( 'WPOPT_Performance_Logger' ) || ! function_exists( 'wpoptimizing_analytics_latest' ) || ! function_exists( 'wpoptimizing_health_score' ) ) {
		return null;
	}
	$history = ( new WPOPT_Performance_Logger() )->read_history();
	if ( empty( $history ) ) {
		return null;
	}
	$latest                           = wpoptimizing_analytics_latest( $history );
	$metrics                          = isset( $latest['metrics'] ) && is_array( $latest['metrics'] ) ? $latest['metrics'] : array();
	$metrics['db_transients_expired'] = WPOPT_Performance_Logger::count_expired_transients(); // Same as the panel.
	return (int) wpoptimizing_health_score( $metrics )['score'];
}

/**
 * The status snapshot: scan, results, autoload, last general cleanup and Health Score.
 *
 * This is the body of GET /wpoptimizing/v1/status minus `license_active`, which only Pro has and
 * the route adds itself. Its keys are a public contract: add, never rename.
 *
 * @return array<string,mixed>
 */
function wpoptimizing_status_snapshot() {
	$counts = wpoptimizing_network_count_dir( WPOPT_DIR );

	return array(
		'version'          => defined( 'WPOPTIMIZING_VERSION' ) ? WPOPTIMIZING_VERSION : '',
		'site'             => home_url(),
		'scan_in_progress' => (bool) get_transient( 'wpoptimizing_scan_lock' ),
		'last_scan'        => (int) get_option( 'wpoptimizing_last_scan', 0 ),
		'last_scan_reason' => (string) get_option( 'wpoptimizing_last_scan_reason', '' ),
		'autoload'         => array(
			'size_bytes' => (int) get_option( 'wpoptimizing_autoload_size', 0 ),
			'count'      => (int) get_option( 'wpoptimizing_autoload_count', 0 ),
		),
		'results'          => array(
			'total'             => (int) $counts['total'],
			'orphan'            => (int) $counts['orphan'],
			'pending'           => (int) $counts['pending'],
			'size_bytes'        => (int) $counts['size'],
			'reclaimable_bytes' => (int) $counts['reclaimable'],
		),
		'general_cleanup'  => array(
			'last_run'   => (int) get_option( 'wpoptimizing_general_cleanup_last_run', 0 ),
			'last_stats' => (array) get_option( 'wpoptimizing_general_cleanup_last_stats', array() ),
		),
		'health_score'     => wpoptimizing_status_health_score(),
	);
}

/**
 * One line saying what the last general cleanup did: rows removed and space recovered.
 *
 * @param array<string,int> $stats The run's stats (wpoptimizing_general_cleanup_last_stats).
 * @return string
 */
function wpoptimizing_status_cleanup_summary( array $stats ) {
	// Rows, as the cleanup itself counts them (sizes and tables optimised are not rows). The
	// engine is loaded wherever this is called from.
	$rows = class_exists( 'WPOPT_General_Cleanup' ) ? WPOPT_General_Cleanup::stats_progress( $stats ) : 0;
	return sprintf(
		/* translators: 1: number of database rows removed, 2: space recovered (e.g. "1.5 MB"). */
		_n( '%1$s item removed, %2$s recovered.', '%1$s items removed, %2$s recovered.', $rows, 'wpoptimizing' ),
		number_format_i18n( $rows ),
		size_format( max( 0, (int) ( $stats['deleted_records_size_bytes'] ?? 0 ) ), 1 )
	);
}
