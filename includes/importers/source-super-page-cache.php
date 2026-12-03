<?php
/**
 * Import source: Super Page Cache (formerly WP Cloudflare Super Page Cache).
 *
 * One array option, `swcfpc_config` (Settings_Store::CONFIG_OPTION in
 * src/Services/Settings_Store.php; old installs may hold it serialized twice), keyed by the
 * SETTING_* constants of src/Constants.php. Switches are 0/1; the disk cache lifetime is in
 * seconds (Fallback_Cache::build_cache_entry_metadata()); URL exclusions are paths with `*`
 * wildcards, cookie exclusions fragments. Keys read in Super Page Cache 5.3.11.
 *
 * Only the keys below are read: its Cloudflare email, API key, token and zone, and its secret
 * purge and preloader keys, never leave its option.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * The keys read; everything else (credentials among it) stays where it is.
 *
 * @return string[]
 */
function wpoptimizing_import_src_super_page_cache_keys() {
	return array(
		'cf_fallback_cache',
		'cf_fallback_cache_ttl',
		'cf_fallback_cache_excluded_urls',
		'cf_fallback_cache_excluded_cookies',
		'minify_html',
		'cf_preloader',
		'cf_lazy_loading',
		'cf_lazy_load_video_iframe',
		'cf_lazy_load_skip_images',
		'cf_lazy_load_excluded',
		'local_google_fonts',
		'cf_prefetch_urls_mode',
		'cf_heartbeat_admin',
		'cf_heartbeat_editor',
		'cf_heartbeat_frontend',
		'dns_prefetch_domains',
		'preconnect_domains',
		'cf_cache_enabled',
		'cf_varnish_support',
		'cf_browser_caching_htaccess',
		'database_optimization',
		'unused_css',
		'enable_assets_manager',
		'cf_lazy_load_bg',
	);
}

/**
 * The live configuration, only the keys this source reads.
 *
 * @return array|null
 */
function wpoptimizing_import_src_super_page_cache_read() {
	$value = maybe_unserialize( get_option( 'swcfpc_config' ) );
	if ( ! is_array( $value ) || empty( $value ) ) {
		return null;
	}
	$value = array_intersect_key( $value, array_flip( wpoptimizing_import_src_super_page_cache_keys() ) );
	return $value ? $value : null;
}

/**
 * Translate it. Pure apart from translations.
 *
 * @param array $r swcfpc_config.
 * @return array{changes:array,notes:array}
 */
function wpoptimizing_import_src_super_page_cache_map( array $r ) {
	$r     = array_intersect_key( $r, array_flip( wpoptimizing_import_src_super_page_cache_keys() ) );
	$c     = array();
	$notes = array();
	$none  = array();
	$has   = static function ( $key ) use ( $r ) {
		return array_key_exists( $key, $r );
	};
	$on    = static function ( $key ) use ( $r ) {
		return is_scalar( $r[ $key ] ?? null ) && ! empty( $r[ $key ] );
	};
	$list  = static function ( $key ) use ( $r ) {
		$v = $r[ $key ] ?? array();
		$v = is_array( $v ) ? $v : preg_split( '/[\r\n]+/', (string) $v );
		return array_values( array_filter( array_map( 'trim', array_map( 'strval', array_filter( (array) $v, 'is_scalar' ) ) ), 'strlen' ) );
	};

	// Disk page cache.
	if ( $on( 'cf_fallback_cache' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'info',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: the import does not switch on WPOptimizing\'s page cache. Deactivate the other plugin first, then switch it on in Cache › Page cache.', 'wpoptimizing' ),
				__( 'Enable Disk Page cache', 'wpoptimizing' )
			)
		);
	}
	if ( $has( 'cf_fallback_cache_ttl' ) && is_scalar( $r['cf_fallback_cache_ttl'] ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'ttl', wpoptimizing_importer_ttl( max( 0, (int) $r['cf_fallback_cache_ttl'] ), $notes ), __( 'Cache Lifespan', 'wpoptimizing' ) );
	}
	// Its stock lists (Constants::DEFAULT_EXCLUDED_URLS / _COOKIES) are its own safety net for
	// carts, APIs and logins, which ours has too: only what the person added comes over.
	$stock_urls    = array( '/*ao_noptirocket*', '/*jetpack=comms*', '/*kinsta-monitor*', '*ao_speedup_cachebuster*', '/*removed_item*', '/my-account*', '/wc-api/*', '/edd-api/*', '/wp-json*' );
	$stock_cookies = array( 'comment_', 'woocommerce_', 'wordpress', 'xf_', 'edd_', 'jetpack', 'yith_wcwl_session_', 'yith_wrvp_', 'wpsc_', 'ecwid', 'ec_', 'bookly' );
	$uri           = wpoptimizing_importer_patterns( array_diff( $list( 'cf_fallback_cache_excluded_urls' ), $stock_urls ), __( 'Prevent the following URIs from being cached', 'wpoptimizing' ), $notes );
	if ( $uri ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_uri', $uri, __( 'Prevent the following URIs from being cached', 'wpoptimizing' ) );
	}
	$cookies = wpoptimizing_importer_patterns( array_diff( $list( 'cf_fallback_cache_excluded_cookies' ), $stock_cookies ), __( 'Skip Caching for These Cookies', 'wpoptimizing' ), $notes );
	if ( $cookies ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_cookies', $cookies, __( 'Skip Caching for These Cookies', 'wpoptimizing' ) );
	}
	if ( $on( 'minify_html' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'minify_html', true, __( 'Minify HTML', 'wpoptimizing' ) );
	}
	if ( $has( 'cf_preloader' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'preload', $on( 'cf_preloader' ), __( 'Enable preloader', 'wpoptimizing' ) );
	}

	// Cloudflare, Varnish and the browser.
	if ( $on( 'cf_cache_enabled' ) ) {
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Cloudflare: its keys were not copied. Connect Cloudflare again in Cache › Cloudflare with a token of your own.', 'wpoptimizing' ) );
	}
	if ( $on( 'cf_varnish_support' ) ) {
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Varnish: switch on its purge in Cache › Browser & server once WPOptimizing has checked that Varnish is in front of the site.', 'wpoptimizing' ) );
	}
	if ( $on( 'cf_browser_caching_htaccess' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %s: the settings' names in the other plugin. */
				__( '%s: not imported. Switch on the browser cache and compression in Cache › Browser & server once the other plugin is deactivated, because deactivating it can remove those rules from .htaccess.', 'wpoptimizing' ),
				__( 'Add browser caching rules for static assets', 'wpoptimizing' )
			)
		);
	}

	// Media. Its own lazy loader; the native one (loading="lazy") is WordPress's, already there.
	if ( $has( 'cf_lazy_loading' ) ) {
		$lazy = $on( 'cf_lazy_loading' );
		$c[]  = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'image_opt', $lazy, __( 'Lazy Load', 'wpoptimizing' ) );
		if ( $has( 'cf_lazy_load_video_iframe' ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'lazy_embeds', $lazy && $on( 'cf_lazy_load_video_iframe' ), __( 'Lazy load videos and iframes', 'wpoptimizing' ) );
		}
		if ( $lazy ) {
			$exclude = wpoptimizing_importer_lazy_exclusions( $list( 'cf_lazy_load_excluded' ), __( 'Media Lazy Load Exclusions', 'wpoptimizing' ), $notes );
			if ( $exclude ) {
				$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'lazy_exclude', $exclude, __( 'Media Lazy Load Exclusions', 'wpoptimizing' ) );
			}
			if ( is_scalar( $r['cf_lazy_load_skip_images'] ?? null ) && (int) $r['cf_lazy_load_skip_images'] >= 0 ) {
				$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'image_eager', min( 5, (int) $r['cf_lazy_load_skip_images'] ), __( 'Skip Lazy Loading for First Images', 'wpoptimizing' ) );
			}
		}
	}
	if ( $has( 'local_google_fonts' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'google_fonts', $on( 'local_google_fonts' ), __( 'Local Google Fonts', 'wpoptimizing' ) );
	}
	// On hover is the cautious mode; in the viewport, the eager one (Speculative_Loading).
	$modes = array(
		'off'      => 'off',
		'hover'    => 'conservative',
		'viewport' => 'eager',
	);
	$mode  = is_scalar( $r['cf_prefetch_urls_mode'] ?? null ) ? (string) $r['cf_prefetch_urls_mode'] : '';
	if ( isset( $modes[ $mode ] ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'speculation', $modes[ $mode ], __( 'Auto prefetch URLs', 'wpoptimizing' ) );
	}
	if ( $list( 'dns_prefetch_domains' ) || $list( 'preconnect_domains' ) ) {
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'resource_hints', true, __( 'DNS Prefetch domains, Preconnect domains', 'wpoptimizing' ) );
		$notes[] = wpoptimizing_importer_note(
			'review',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: WPOptimizing finds the hosts to connect to early on its own, so the list itself was not copied.', 'wpoptimizing' ),
				__( 'DNS Prefetch domains, Preconnect domains', 'wpoptimizing' )
			)
		);
	}

	// Heartbeat: «reduced» is every 120 seconds (Heartbeat_Control::REDUCED_INTERVAL).
	$zones = array();
	foreach ( array(
		'admin'  => 'cf_heartbeat_admin',
		'editor' => 'cf_heartbeat_editor',
		'front'  => 'cf_heartbeat_frontend',
	) as $zone => $key ) {
		$v = is_scalar( $r[ $key ] ?? null ) ? (string) $r[ $key ] : '';
		if ( 'reduced' === $v ) {
			$zones[ $zone ] = 120;
		} elseif ( 'disabled' === $v ) {
			$zones[ $zone ] = 'off';
		} elseif ( 'default' === $v ) {
			$zones[ $zone ] = 'default';
		}
	}
	if ( array_diff( $zones, array( 'default' ) ) ) {
		$c = array_merge( $c, wpoptimizing_importer_heartbeat( $zones, __( 'Heartbeat API Control', 'wpoptimizing' ), $notes ) );
	}

	if ( $on( 'database_optimization' ) ) {
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Enable Database Optimization: not imported. Choose what to clean and how often in WPOptimizing\'s automatic maintenance, which keeps a backup before each run.', 'wpoptimizing' ) );
	}
	if ( $on( 'unused_css' ) ) {
		/* translators: %s: the setting's name in the other plugin. */
		$notes[] = wpoptimizing_importer_note( 'skipped', sprintf( __( '%s: not imported. WPOptimizing generates critical CSS on your server instead of removing unused CSS.', 'wpoptimizing' ), __( 'Remove Unused CSS', 'wpoptimizing' ) ) );
	}
	if ( $on( 'enable_assets_manager' ) ) {
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Assets Manager: its rules were not imported. Unload scripts and styles again in Speed › Smart Assets.', 'wpoptimizing' ) );
	}
	if ( $on( 'cf_lazy_load_bg' ) ) {
		$none[] = __( 'Background images lazy load', 'wpoptimizing' );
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
