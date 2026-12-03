<?php
/**
 * Import source: Comet Cache (and Comet Cache Pro, same option).
 *
 * One network-wide option, `comet_cache_options` (OptionUtils::getOptions() reads it with
 * get_site_option(), also on single sites), with every value a string: switches '0'/'1',
 * lifetimes strtotime() phrases ('7 days'), lists one entry per line. Its lists use a
 * «watered-down regex» (PatternUtils::wdRegexToActualRegexFrag()): literal text where `*` is
 * anything but a slash, `**` anything, `^` and `$` anchors, matched anywhere. Keys read in
 * Comet Cache 170220 (src/includes/classes/Plugin.php, $default_options).
 *
 * Never imported: its Pro update credentials (`pro_update_username`, `pro_update_password`) and
 * `cache_clear_eval_code`, which is PHP to run.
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
function wpoptimizing_import_src_comet_cache_read() {
	$value = get_site_option( 'comet_cache_options' );
	if ( ! is_array( $value ) || empty( $value ) ) {
		$value = get_site_option( 'zencache_options' ); // Its former name, still read by Comet (OptionUtils.php:41).
	}
	if ( ! is_array( $value ) || empty( $value ) ) {
		return null;
	}
	return array_diff_key( $value, array_flip( array( 'pro_update_username', 'pro_update_password', 'cache_clear_eval_code' ) ) );
}

/**
 * Translate it. Pure apart from translations.
 *
 * @param array $r comet_cache_options.
 * @return array{changes:array,notes:array}
 */
function wpoptimizing_import_src_comet_cache_map( array $r ) {
	$c     = array();
	$notes = array();
	$none  = array();
	$get   = static function ( $key ) use ( $r ) {
		return is_scalar( $r[ $key ] ?? null ) ? trim( (string) $r[ $key ] ) : '';
	};
	$on    = static function ( $key ) use ( $get ) {
		return '' !== $get( $key ) && '0' !== $get( $key );
	};
	$lines = static function ( $key ) use ( $get ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', $get( $key ) ) ), 'strlen' ) );
	};

	if ( $on( 'enable' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'info',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: the import does not switch on WPOptimizing\'s page cache. Deactivate the other plugin first, then switch it on in Cache › Page cache.', 'wpoptimizing' ),
				__( 'Enable/Disable', 'wpoptimizing' )
			)
		);
	}
	// A strtotime() phrase counted from now ('7 days', '12 hours').
	if ( '' !== $get( 'cache_max_age' ) ) {
		$at = strtotime( '+' . ltrim( $get( 'cache_max_age' ), '+' ), 0 );
		if ( false !== $at && $at > 0 ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'ttl', wpoptimizing_importer_ttl( (int) $at, $notes ), __( 'Automatic Expiration Time (Max Age)', 'wpoptimizing' ) );
		}
	}
	$uri = wpoptimizing_importer_patterns( $lines( 'exclude_uris' ), __( 'URI Exclusions', 'wpoptimizing' ), $notes );
	if ( $uri ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_uri', $uri, __( 'URI Exclusions', 'wpoptimizing' ) );
	}
	// Its own default (w3c_validator) is a validator nobody needs excluded here.
	$ua = wpoptimizing_importer_patterns( array_diff( $lines( 'exclude_agents' ), array( 'w3c_validator' ) ), __( 'User-Agent Exclusions', 'wpoptimizing' ), $notes );
	if ( $ua ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_ua', $ua, __( 'User-Agent Exclusions', 'wpoptimizing' ) );
	}
	// Tracking variables: ours compares exact names, so a wildcard one cannot come (its default,
	// utm_*, is already among ours).
	$vars = array();
	$wild = array();
	foreach ( $lines( 'ignore_get_request_vars' ) as $var ) {
		if ( false === strpos( $var, '*' ) && preg_match( '/^[A-Za-z0-9_\-\[\]]+$/', $var ) ) {
			$vars[] = $var;
		} elseif ( 'utm_*' !== $var ) {
			$wild[] = $var;
		}
	}
	if ( $vars ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'ignored_query', $vars, __( 'List of GET Variable Names to Ignore', 'wpoptimizing' ) );
	}
	if ( $wild ) {
		$notes[] = wpoptimizing_importer_note(
			'review',
			sprintf(
				/* translators: 1: the setting's name in the other plugin, 2: list of entries. */
				__( '%1$s: WPOptimizing ignores query parameters by their exact name, so these were not imported: %2$s', 'wpoptimizing' ),
				__( 'List of GET Variable Names to Ignore', 'wpoptimizing' ),
				implode( ', ', $wild )
			)
		);
	}
	if ( $on( 'when_logged_in' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			/* translators: %s: the setting's name in the other plugin. */
			sprintf( __( '%s: not imported; WPOptimizing never serves cached pages to logged-in users.', 'wpoptimizing' ), __( 'Caching Enabled for Logged-In Users & Comment Authors?', 'wpoptimizing' ) )
		);
	}
	if ( $on( 'mobile_adaptive_salt_enable' ) ) {
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'mobile_separate', true, __( 'Enable Mobile-Adaptive Mode?', 'wpoptimizing' ) );
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Enable Mobile-Adaptive Mode: Comet Cache could keep one copy per browser and system; WPOptimizing keeps one for mobile devices and one for the rest.', 'wpoptimizing' ) );
	}
	if ( $on( 'auto_cache_enable' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'preload', true, __( 'Enable the Auto-Cache Engine?', 'wpoptimizing' ) );
		if ( $lines( 'auto_cache_other_urls' ) ) {
			$notes[] = wpoptimizing_importer_note( 'review', __( 'Auto-Cache Engine: WPOptimizing warms up the home page and your latest content on its own, so the list of URLs was not copied.', 'wpoptimizing' ) );
		}
	}
	// The HTML Compressor minifies the page and combines its CSS and JS; only the first is ours.
	if ( $on( 'htmlc_enable' ) ) {
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'minify_html', $on( 'htmlc_compress_html_code' ) || '' === $get( 'htmlc_compress_html_code' ), __( 'HTML Compression', 'wpoptimizing' ) );
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: not imported. Combining files makes HTTP/2 sites slower and breaks scripts, so WPOptimizing does not do it.', 'wpoptimizing' ),
				__( 'HTML Compression', 'wpoptimizing' )
			)
		);
	}
	if ( $on( 'htaccess_gzip_enable' ) || $on( 'htaccess_browser_caching_enable' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %s: the settings' names in the other plugin. */
				__( '%s: not imported. Switch on the browser cache and compression in Cache › Browser & server once the other plugin is deactivated, because deactivating it can remove those rules from .htaccess.', 'wpoptimizing' ),
				__( 'Enable GZIP Compression?, Leverage Browser Caching?', 'wpoptimizing' )
			)
		);
	}

	// CDN: one host for every static file of the site, unless limited by extension or URI.
	$host = $get( 'cdn_host' );
	if ( $on( 'cdn_enable' ) && '' !== $host ) {
		$host = preg_match( '#^https?://#i', $host ) ? $host : 'https://' . $host;
		if ( '' !== $get( 'cdn_whitelisted_extensions' ) || '' !== $get( 'cdn_blacklisted_extensions' ) || $lines( 'cdn_whitelisted_uri_patterns' ) || $lines( 'cdn_blacklisted_uri_patterns' ) || $lines( 'cdn_hosts' ) ) {
			$notes[] = wpoptimizing_importer_cdn_restricted_note( __( 'Static CDN Filters', 'wpoptimizing' ), $host );
		} else {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cdn', 'enabled', true, __( 'Static CDN Filters', 'wpoptimizing' ) );
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cdn', 'host', $host, __( 'CDN Hostname (Required)', 'wpoptimizing' ) );
			$c[] = wpoptimizing_importer_change(
				'wpoptimizing_cdn',
				'dirs',
				array(
					'uploads'  => 1,
					'content'  => 1,
					'includes' => 1,
				),
				__( 'Static CDN Filters', 'wpoptimizing' )
			);
		}
	}

	foreach ( array(
		'exclude_refs'       => __( 'HTTP Referrer Exclusions', 'wpoptimizing' ),
		'exclude_hosts'      => __( 'Host Exclusions', 'wpoptimizing' ),
		'cache_404_requests' => __( 'Caching Enabled for 404 Requests?', 'wpoptimizing' ),
		'feeds_enable'       => __( 'Caching Enabled for RSS, RDF, Atom Feeds?', 'wpoptimizing' ),
		'get_requests'       => __( 'Caching Enabled for GET (Query String) Requests?', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( 'exclude_refs' === $key || 'exclude_hosts' === $key ? (bool) $lines( $key ) : $on( $key ) ) {
			$none[] = $label;
		}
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
