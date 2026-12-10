<?php
/**
 * The one download of a knowledge-base dataset, shared by the three resolvers.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/kb-layers.php'; // The layer map and, with it, which layers must come signed.

/**
 * Download one knowledge-base dataset to a local path (best-effort, never fatal). Shared by the
 * manifest, runtime and dataset resolvers, which carried a copy each.
 *
 * Preferred source: the authenticated gateway (the static datasets host is retired). A web page
 * served with a 200 is not the dataset (wpoptimizing_looks_like_csv()). copy() writes the
 * destination IN PLACE, so a reader — every request that resolves attribution is one — could read
 * it half-copied, and half a dataset is wrong answers about who owns what on a screen that offers
 * deletion: stage beside the destination and rename over it (atomic within one directory).
 *
 * @param string $url     Remote URL.
 * @param string $local   Local destination path.
 * @param int    $timeout download_url() timeout in seconds.
 * @return void
 */
function wpoptimizing_download_kb_dataset( $url, $local, $timeout = 20 ) {
	if ( function_exists( 'wpoptimizing_download_kb_file' ) && wpoptimizing_download_kb_file( basename( $local ), $local ) ) {
		return;
	}
	// A curated layer only ever comes from the gateway, signed: no unsigned second source.
	$key = wpoptimizing_kb_file_key( basename( $local ) );
	if ( '' !== $key && in_array( $key, wpoptimizing_kb_firma_capas(), true ) ) {
		return;
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';

	$tmp = download_url( $url, (int) $timeout );
	if ( is_wp_error( $tmp ) ) {
		return;
	}
	if ( ! wpoptimizing_looks_like_csv( $tmp ) ) {
		wp_delete_file( $tmp );
		return;
	}

	$dir = dirname( $local );
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
	}

	$staged = wpoptimizing_atomic_tmp_path( $local );
	if ( ! copy( $tmp, $staged ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Local temp file into the plugin's own data folder.
		wp_delete_file( $tmp );
		return;
	}
	wp_delete_file( $tmp );
	if ( ! @rename( $staged, $local ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- failure leaves the previous copy in place, which is the safe outcome.
		wp_delete_file( $staged );
	}
}
