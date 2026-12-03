<?php
/**
 * Import source: Jetpack Boost.
 *
 * Each module is switched on by its own option, `jetpack_boost_status_<slug with dashes>`
 * (Status::get_option_name() in app/lib/class-status.php); its lists live in data-sync options
 * `jetpack_boost_ds_<key>` (app/data-sync/class-minify-excludes-state-entry.php). The page cache
 * keeps its exclusions in wp-content/boost-cache/config.php, a PHP file that dies on load with
 * one line of JSON in it (Boost_Cache_Settings::init_settings()): read as text, never included.
 * Its exclusions are regular expressions matched whole against the path
 * (class-request.php: `~^$expr/?$~`). Keys read in Jetpack Boost 4.9.0.
 *
 * Boost has no credentials of its own (the Jetpack connection is not Boost's).
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * The live configuration.
 *
 * @return array|null
 */
function wpoptimizing_import_src_jetpack_boost_read() {
	$out = array( 'status' => array() );
	foreach ( array( 'page_cache', 'minify_js', 'minify_css', 'render_blocking_js', 'critical_css', 'cloud_css', 'image_cdn', 'lcp', 'speculation_rules' ) as $slug ) {
		$value = get_option( 'jetpack_boost_status_' . str_replace( '_', '-', $slug ), null );
		if ( null !== $value && false !== $value ) {
			$out['status'][ $slug ] = ! empty( $value );
		}
	}
	foreach ( array( 'minify_js_excludes', 'minify_css_excludes', 'render_blocking_js_excludes' ) as $key ) {
		$value = get_option( 'jetpack_boost_ds_' . $key );
		if ( is_array( $value ) ) {
			$out['ds'][ $key ] = $value;
		}
	}
	$file = WP_CONTENT_DIR . '/boost-cache/config.php';
	if ( is_readable( $file ) ) {
		foreach ( (array) file( $file ) as $line ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file -- Read as text, never executed.
			if ( false !== strpos( (string) $line, '{' ) ) {
				$json = json_decode( trim( (string) $line ), true );
				if ( is_array( $json ) ) {
					$out['cache'] = $json;
				}
				break;
			}
		}
	}
	return ( array_filter( $out['status'] ) || ! empty( $out['cache'] ) ) ? $out : null;
}

/**
 * Translate it. Pure apart from translations.
 *
 * @param array $raw status (module => bool), ds (lists), cache (page-cache settings).
 * @return array{changes:array,notes:array}
 */
function wpoptimizing_import_src_jetpack_boost_map( array $raw ) {
	$c      = array();
	$notes  = array();
	$none   = array();
	$status = is_array( $raw['status'] ?? null ) ? $raw['status'] : array();
	$on     = static function ( $slug ) use ( $status ) {
		return ! empty( $status[ $slug ] );
	};
	$has    = static function ( $slug ) use ( $status ) {
		return array_key_exists( $slug, $status );
	};
	$list   = static function ( $key ) use ( $raw ) {
		$value = $raw['ds'][ $key ] ?? array();
		return array_values( array_filter( array_map( 'trim', array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) ) ), 'strlen' ) );
	};

	// Page cache: on/off and the exclusions; it preloads its Cornerstone Pages after a purge
	// (Cache_Preload, always on with it).
	if ( $on( 'page_cache' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'info',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: the import does not switch on WPOptimizing\'s page cache. Deactivate the other plugin first, then switch it on in Cache › Page cache.', 'wpoptimizing' ),
				__( 'Cache Site Pages', 'wpoptimizing' )
			)
		);
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'preload', true, __( 'Cache Site Pages', 'wpoptimizing' ) );
	}
	$patterns = array();
	foreach ( (array) ( $raw['cache']['bypass_patterns'] ?? array() ) as $p ) {
		if ( is_scalar( $p ) && '' !== trim( (string) $p ) ) {
			$p          = trim( (string) $p );
			$patterns[] = '/' === $p[0] ? $p : '/' . $p;
		}
	}
	$uri = wpoptimizing_importer_patterns( $patterns, __( 'Exclude URL patterns', 'wpoptimizing' ), $notes );
	if ( $uri ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_uri', $uri, __( 'Exclude URL patterns', 'wpoptimizing' ) );
	}

	// «Concatenate» combines and minifies; only the minification is ours.
	foreach ( array(
		'minify_js'  => array( 'minify_js', __( 'Concatenate JS', 'wpoptimizing' ), 'minify_js_excludes' ),
		'minify_css' => array( 'minify_css', __( 'Concatenate CSS', 'wpoptimizing' ), 'minify_css_excludes' ),
	) as $slug => $to ) {
		if ( ! $has( $slug ) ) {
			continue;
		}
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', $to[0], $on( $slug ), $to[1] );
		if ( $on( $slug ) ) {
			$notes[] = wpoptimizing_importer_note(
				'review',
				sprintf(
					/* translators: %s: the setting's name in the other plugin. */
					__( '%s: imported as minification only. Combining files makes HTTP/2 sites slower and breaks scripts, so WPOptimizing does not do it.', 'wpoptimizing' ),
					$to[1]
				)
			);
		}
	}
	$exclude = array_merge( $list( 'minify_js_excludes' ), $list( 'minify_css_excludes' ) );
	if ( $exclude && ( $on( 'minify_js' ) || $on( 'minify_css' ) ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'exclude', array_values( array_unique( $exclude ) ), __( 'Exclude JS handles, Exclude CSS handles', 'wpoptimizing' ) );
	}
	// «Defer Non-Essential JavaScript» moves every script but the exclusions to the end of the
	// page: ours defers them the same way.
	if ( $has( 'render_blocking_js' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'defer_js', $on( 'render_blocking_js' ), __( 'Defer Non-Essential JavaScript', 'wpoptimizing' ) );
		if ( $on( 'render_blocking_js' ) && $list( 'render_blocking_js_excludes' ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'defer_exclude', $list( 'render_blocking_js_excludes' ), __( 'Defer Non-Essential JavaScript', 'wpoptimizing' ) );
		}
	}
	if ( $on( 'critical_css' ) || $on( 'cloud_css' ) ) {
		/* translators: %s: the setting's name in the other plugin. */
		$notes[] = wpoptimizing_importer_note( 'skipped', sprintf( __( '%s: not imported. WPOptimizing generates critical CSS on your server instead.', 'wpoptimizing' ), __( 'Optimize Critical CSS Loading', 'wpoptimizing' ) ) );
	}
	// Ours gives the likely LCP image a high fetch priority and keeps it out of lazy loading on
	// its own («Image loading»).
	if ( $on( 'lcp' ) ) {
		$notes[] = wpoptimizing_importer_note( 'info', __( 'Optimize LCP Images: not needed. With «Image loading» on, WPOptimizing gives the main image of each page a high priority and never lazy-loads it.', 'wpoptimizing' ) );
	}
	if ( $on( 'image_cdn' ) ) {
		$notes[] = wpoptimizing_importer_note( 'skipped', __( 'Image CDN: not imported; it is Jetpack\'s own image service. WPOptimizing makes WebP and AVIF copies on your server in Media › Images, and can serve every static file from your own CDN.', 'wpoptimizing' ) );
	}
	if ( $on( 'speculation_rules' ) ) {
		$none[] = __( 'Prerender Cornerstone Pages', 'wpoptimizing' );
	}
	if ( $none ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %s: list of settings in the other plugin. */
				__( 'No equivalent in WPOptimizing, not imported: %s.', 'wpoptimizing' ),
				implode( ', ', $none )
			)
		);
	}

	return array(
		'changes' => $c,
		'notes'   => $notes,
	);
}
