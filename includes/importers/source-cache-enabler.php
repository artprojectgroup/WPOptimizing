<?php
/**
 * Import source: Cache Enabler.
 *
 * One array option per site, `cache_enabler` (Cache_Enabler::get_default_user_settings() in
 * inc/cache_enabler.class.php). Switches are 0/1; the lifetime is whole hours and only counts
 * with `cache_expires` on (Cache_Enabler_Disk::cache_expired()); each exclusion list is ONE
 * regular expression with its delimiters (validate_regex()). Keys read in Cache Enabler 1.8.17.
 *
 * Cache Enabler has no credentials, no CDN and no file optimisation.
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
function wpoptimizing_import_src_cache_enabler_read() {
	$value = get_option( 'cache_enabler' );
	return is_array( $value ) && ! empty( $value ) ? $value : null;
}

/**
 * Translate it. Pure apart from translations.
 *
 * @param array $r cache_enabler.
 * @return array{changes:array,notes:array}
 */
function wpoptimizing_import_src_cache_enabler_map( array $r ) {
	$c     = array();
	$notes = array();
	$on    = static function ( $key ) use ( $r ) {
		return ! empty( $r[ $key ] ) && is_scalar( $r[ $key ] );
	};
	$regex = static function ( $key ) use ( $r ) {
		return is_scalar( $r[ $key ] ?? null ) ? wpoptimizing_importer_regex_alternatives( (string) $r[ $key ] ) : array();
	};

	// Without «expires», a cached page there never expired: the lifetime policy turns that into
	// 10 hours and says so.
	if ( isset( $r['cache_expires'] ) || isset( $r['cache_expiry_time'] ) ) {
		$hours = $on( 'cache_expires' ) ? (int) ( $r['cache_expiry_time'] ?? 0 ) : 0;
		$c[]   = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'ttl', wpoptimizing_importer_ttl( $hours * HOUR_IN_SECONDS, $notes ), __( 'Expiration', 'wpoptimizing' ) );
	}
	if ( isset( $r['mobile_cache'] ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'mobile_separate', $on( 'mobile_cache' ), __( 'Create a cached version for mobile devices.', 'wpoptimizing' ) );
	}
	if ( isset( $r['compress_cache'] ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'gzip', $on( 'compress_cache' ), __( 'Create a cached version pre-compressed with Gzip.', 'wpoptimizing' ) );
	}
	if ( $on( 'minify_html' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'minify_html', true, __( 'Minification', 'wpoptimizing' ) );
	}

	$uri = wpoptimizing_importer_patterns( $regex( 'excluded_page_paths' ), __( 'Page Paths', 'wpoptimizing' ), $notes );
	if ( $uri ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_uri', $uri, __( 'Page Paths', 'wpoptimizing' ) );
	}
	$cookies = wpoptimizing_importer_patterns( $regex( 'excluded_cookies' ), __( 'Cookies', 'wpoptimizing' ), $notes );
	if ( $cookies ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_cookies', $cookies, __( 'Cookies', 'wpoptimizing' ) );
	}
	// There, a matching query string bypasses the cache; here every query string that is not
	// listed already does, so nothing is lost.
	if ( $regex( 'excluded_query_strings' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'info',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: not needed. WPOptimizing never caches a page with query parameters it does not know, unless you list them in «Still cache with these query parameters».', 'wpoptimizing' ),
				__( 'Query Strings', 'wpoptimizing' )
			)
		);
	}
	if ( is_scalar( $r['excluded_post_ids'] ?? null ) && '' !== trim( (string) $r['excluded_post_ids'] ) ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: 1: the setting's name in the other plugin, 2: list of post IDs. */
				__( '%1$s (%2$s): not imported; WPOptimizing excludes pages by their address. Add those pages\' paths to «Never cache these URL paths».', 'wpoptimizing' ),
				__( 'Post IDs', 'wpoptimizing' ),
				(string) $r['excluded_post_ids']
			)
		);
	}
	if ( $on( 'convert_image_urls_to_webp' ) ) {
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Create a cached version for WebP support: not switched on. Cache Enabler only pointed to WebP files made by another plugin; WPOptimizing makes and serves its own from Media › Images.', 'wpoptimizing' ) );
	}
	// «Clear the site cache if…»: ours purges the pages a change touches (content-purge.php), and
	// the whole cache on plugin and theme changes, without being told.
	foreach ( array( 'clear_site_cache_on_saved_post', 'clear_site_cache_on_saved_comment', 'clear_site_cache_on_saved_term', 'clear_site_cache_on_saved_user', 'clear_site_cache_on_changed_plugin' ) as $key ) {
		if ( $on( $key ) ) {
			$notes[] = wpoptimizing_importer_note( 'info', __( 'Clearing: not needed. WPOptimizing clears the pages each change affects on its own, and the whole cache when plugins or the theme change.', 'wpoptimizing' ) );
			break;
		}
	}

	return array(
		'changes' => $c,
		'notes'   => $notes,
	);
}
