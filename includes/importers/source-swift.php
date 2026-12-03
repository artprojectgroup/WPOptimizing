<?php
/**
 * Import source: Swift Performance (Lite and Pro, same option).
 *
 * One array option, `swift_performance_options` (Swift_Performance::get_option() in
 * performance.php), keyed by the field ids of includes/luv-framework/framework-config.php.
 * Switches are 1/0, «multi-text» fields arrays of strings. Its URL and user-agent exclusions are
 * substrings, or a regular expression when written between # (modules/cache/cache.php:1822);
 * cookies are exact names (isset( $_COOKIE[…] )). Keys read in Swift Performance Lite 2.3.7.6
 * and Pro 2.3.7.2.
 *
 * Never imported: its purchase key, the Cloudflare email, API key and token, the MaxCDN keys
 * and the Google Analytics id.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its option keys that hold credentials.
 *
 * @return string[]
 */
function wpoptimizing_import_src_swift_secret_keys() {
	return array( 'purchase-key', 'cloudflare-token', 'cloudflare-email', 'cloudflare-api-key', 'maxcdn-alias', 'maxcdn-key', 'maxcdn-secret', 'ga-tracking-id' );
}

/**
 * The live configuration, without its credentials.
 *
 * @return array|null
 */
function wpoptimizing_import_src_swift_read() {
	$value = get_option( 'swift_performance_options' );
	if ( ! is_array( $value ) || empty( $value ) ) {
		return null;
	}
	return array_diff_key( $value, array_flip( wpoptimizing_import_src_swift_secret_keys() ) );
}

/**
 * Translate it. Pure apart from translations.
 *
 * @param array $r swift_performance_options.
 * @return array{changes:array,notes:array}
 */
function wpoptimizing_import_src_swift_map( array $r ) {
	$r     = array_diff_key( $r, array_flip( wpoptimizing_import_src_swift_secret_keys() ) );
	$c     = array();
	$notes = array();
	$none  = array();
	$has   = static function ( $key ) use ( $r ) {
		return array_key_exists( $key, $r );
	};
	$on    = static function ( $key ) use ( $r ) {
		return is_scalar( $r[ $key ] ?? null ) && ! empty( $r[ $key ] ) && '0' !== (string) $r[ $key ];
	};
	$list  = static function ( $key ) use ( $r ) {
		$v = $r[ $key ] ?? array();
		$v = is_array( $v ) ? $v : preg_split( '/[\r\n]+/', (string) $v );
		return array_values( array_filter( array_map( 'trim', array_map( 'strval', array_filter( (array) $v, 'is_scalar' ) ) ), 'strlen' ) );
	};
	// #…# entries are regular expressions; the rest are substrings already.
	$unwrap = static function ( array $entries ) {
		$out = array();
		foreach ( $entries as $e ) {
			$out[] = ( strlen( $e ) > 2 && '#' === $e[0] && '#' === substr( $e, -1 ) ) ? substr( $e, 1, -1 ) : $e;
		}
		return $out;
	};

	// Page cache.
	if ( $on( 'enable-caching' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'info',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: the import does not switch on WPOptimizing\'s page cache. Deactivate the other plugin first, then switch it on in Cache › Page cache.', 'wpoptimizing' ),
				__( 'Enable Caching', 'wpoptimizing' )
			)
		);
	}
	// Time based by default; «action based» only clears on changes, so pages never expire.
	if ( $has( 'cache-expiry-mode' ) || $has( 'cache-expiry-time' ) ) {
		$mode = is_scalar( $r['cache-expiry-mode'] ?? null ) ? (string) $r['cache-expiry-mode'] : 'timebased';
		$secs = 'timebased' === $mode ? (int) ( is_scalar( $r['cache-expiry-time'] ?? null ) ? $r['cache-expiry-time'] : 43200 ) : 0;
		$c[]  = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'ttl', wpoptimizing_importer_ttl( $secs, $notes ), __( 'Cache Expiry Time', 'wpoptimizing' ) );
	}
	if ( $has( 'mobile-support' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'mobile_separate', $on( 'mobile-support' ), __( 'Separate Mobile Device Cache', 'wpoptimizing' ) );
	}
	if ( $has( 'enable-gzip' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'gzip', $on( 'enable-gzip' ), __( 'Enable Gzip', 'wpoptimizing' ) );
	}
	if ( $on( 'minify-html' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'minify_html', true, __( 'Minify HTML', 'wpoptimizing' ) );
	}
	if ( $has( 'automated_prebuild_cache' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'preload', $on( 'automated_prebuild_cache' ), __( 'Prebuild Cache Automatically', 'wpoptimizing' ) );
	}
	$uri = wpoptimizing_importer_patterns( $unwrap( $list( 'exclude-strings' ) ), __( 'Exclude URLs', 'wpoptimizing' ), $notes );
	if ( $uri ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_uri', $uri, __( 'Exclude URLs', 'wpoptimizing' ) );
	}
	$cookies = wpoptimizing_importer_patterns( $list( 'exclude-cookies' ), __( 'Exclude Cookies', 'wpoptimizing' ), $notes );
	if ( $cookies ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_cookies', $cookies, __( 'Exclude Cookies', 'wpoptimizing' ) );
	}
	$ua = wpoptimizing_importer_patterns( $unwrap( $list( 'exclude-useragents' ) ), __( 'Exclude User Agents', 'wpoptimizing' ), $notes );
	if ( $ua ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_ua', $ua, __( 'Exclude User Agents', 'wpoptimizing' ) );
	}
	if ( $on( 'enable-caching-logged-in-users' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			/* translators: %s: the setting's name in the other plugin. */
			sprintf( __( '%s: not imported; WPOptimizing never serves cached pages to logged-in users.', 'wpoptimizing' ), __( 'Enable Caching for logged in users', 'wpoptimizing' ) )
		);
	}
	if ( $on( 'browser-cache' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %s: the settings' names in the other plugin. */
				__( '%s: not imported. Switch on the browser cache and compression in Cache › Browser & server once the other plugin is deactivated, because deactivating it can remove those rules from .htaccess.', 'wpoptimizing' ),
				__( 'Enable Browser Cache', 'wpoptimizing' )
			)
		);
	}
	if ( $on( 'varnish-auto-purge' ) ) {
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Varnish: switch on its purge in Cache › Browser & server once WPOptimizing has checked that Varnish is in front of the site.', 'wpoptimizing' ) );
	}
	if ( is_scalar( $r['caching-mode'] ?? null ) && 0 === strpos( (string) $r['caching-mode'], 'memcached' ) ) {
		$host = is_scalar( $r['memcached-host'] ?? null ) ? trim( (string) $r['memcached-host'] ) : '';
		$port = (int) ( is_scalar( $r['memcached-port'] ?? null ) ? $r['memcached-port'] : 0 );
		$c[]  = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'backend', 'memcached', __( 'Caching Mode', 'wpoptimizing' ) );
		if ( '' !== $host ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'memcached_host', 'localhost' === $host ? '127.0.0.1' : $host, __( 'Memcached Host', 'wpoptimizing' ) );
		}
		if ( $port > 0 ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'memcached_port', $port, __( 'Memcached Port', 'wpoptimizing' ) );
		}
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Caching Mode: Swift kept its pages in Memcached. WPOptimizing keeps pages on disk and uses Memcached as its object cache; the connection was imported, switch the object cache on in Cache › Object cache.', 'wpoptimizing' ) );
	}

	// CSS and JavaScript.
	if ( $has( 'minify-css' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'minify_css', $on( 'minify-css' ), __( 'Minify CSS', 'wpoptimizing' ) );
	}
	if ( $has( 'minify-scripts' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'minify_js', $on( 'minify-scripts' ), __( 'Minify Javascripts', 'wpoptimizing' ) );
	}
	foreach ( array(
		'merge-styles'  => __( 'Merge Styles', 'wpoptimizing' ),
		'merge-scripts' => __( 'Merge Scripts', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( $on( $key ) ) {
			$notes[] = wpoptimizing_importer_note(
				'skipped',
				sprintf(
					/* translators: %s: the setting's name in the other plugin. */
					__( '%s: not imported. Combining files makes HTTP/2 sites slower and breaks scripts, so WPOptimizing does not do it.', 'wpoptimizing' ),
					$label
				)
			);
		}
	}
	// Only the listed files are deferred there; every script but the exclusions here.
	if ( $list( 'defer-scripts' ) ) {
		$notes[] = wpoptimizing_importer_note( 'skipped', __( 'Deferred Scripts: Swift defers only the files you list, while WPOptimizing defers every script except the ones you exclude, so it was not switched on. Try «Load JavaScript deferred» in WPOptimizing and check the site.', 'wpoptimizing' ) );
	}
	// «Lazy Load Scripts»: the listed scripts wait for the first interaction, our «custom» delay.
	if ( $list( 'lazy-load-scripts' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'enabled', true, __( 'Lazy Load Scripts', 'wpoptimizing' ) );
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'profile', 'custom', __( 'Lazy Load Scripts', 'wpoptimizing' ) );
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'include', $list( 'lazy-load-scripts' ), __( 'Lazy Load Scripts', 'wpoptimizing' ) );
	}
	if ( $has( 'disable-emojis' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_core_tweaks', 'emojis', $on( 'disable-emojis' ), __( 'Disable Emojis', 'wpoptimizing' ) );
	}
	if ( $on( 'disable-jquery-migrate' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_core_tweaks', 'jquery_migrate', true, __( 'Disable jQuery Migrate', 'wpoptimizing' ) );
	}
	$frag = is_scalar( $r['disable-cart-fragments'] ?? null ) ? (string) $r['disable-cart-fragments'] : 'none';
	if ( 'none' !== $frag && '' !== $frag ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_core_tweaks', 'cart_fragments', true, __( 'Disable Cart Fragments', 'wpoptimizing' ) );
		if ( 'everywhere' !== $frag ) {
			$notes[] = wpoptimizing_importer_note( 'review', __( 'Disable Cart Fragments: WPOptimizing loads them only while the visitor has something in the cart, on every page, instead of by page or URL.', 'wpoptimizing' ) );
		}
	}
	if ( $has( 'local-fonts' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'google_fonts', $on( 'local-fonts' ), __( 'Use Local Fonts', 'wpoptimizing' ) );
	}
	if ( $on( 'dns-prefetch' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'resource_hints', true, __( 'Prefetch DNS', 'wpoptimizing' ) );
	}

	// Images and iframes. Their exclusions match a fragment of the tag, like ours of the file
	// name or the class.
	if ( $has( 'lazy-load-images' ) ) {
		$lazy = $on( 'lazy-load-images' );
		$c[]  = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'image_opt', $lazy, __( 'Lazyload Images', 'wpoptimizing' ) );
		if ( $lazy ) {
			$exclude = wpoptimizing_importer_lazy_exclusions( array_merge( $list( 'exclude-lazy-load' ), $list( 'exclude-lazy-load-class' ) ), __( 'Exclude Images URL, Exclude Images by CSS classname', 'wpoptimizing' ), $notes );
			if ( $exclude ) {
				$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'lazy_exclude', $exclude, __( 'Exclude Images URL, Exclude Images by CSS classname', 'wpoptimizing' ) );
			}
		}
	}
	if ( $has( 'lazyload-iframes' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'lazy_embeds', $on( 'lazyload-iframes' ), __( 'Lazy Load Iframes', 'wpoptimizing' ) );
	}

	// CDN: one host for every static file. A separate host for scripts or media, a different one
	// over SSL, or a list of file types cannot be kept: then it is not switched on.
	$master = is_scalar( $r['cdn-hostname-master'] ?? null ) ? trim( (string) $r['cdn-hostname-master'] ) : '';
	if ( $on( 'enable-cdn' ) && '' !== $master ) {
		$host  = preg_match( '#^(?:https?:)?//#i', $master ) ? $master : 'https://' . $master;
		$split = false;
		foreach ( array( 'cdn-hostname-slot-1', 'cdn-hostname-slot-2', 'cdn-hostname-master-ssl', 'cdn-hostname-slot-1-ssl', 'cdn-hostname-slot-2-ssl' ) as $key ) {
			if ( is_scalar( $r[ $key ] ?? null ) && '' !== trim( (string) $r[ $key ] ) ) {
				$split = true;
			}
		}
		if ( $split || $list( 'cdn-file-types' ) || $list( 'exclude-cdn-file-types' ) ) {
			$notes[] = wpoptimizing_importer_cdn_restricted_note( __( 'Enable CDN', 'wpoptimizing' ), $host );
		} else {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cdn', 'enabled', true, __( 'Enable CDN', 'wpoptimizing' ) );
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cdn', 'host', $host, __( 'CDN Hostname', 'wpoptimizing' ) );
			$c[] = wpoptimizing_importer_change(
				'wpoptimizing_cdn',
				'dirs',
				array(
					'uploads'  => 1,
					'content'  => 1,
					'includes' => 1,
				),
				__( 'Enable CDN', 'wpoptimizing' )
			);
		}
	}
	if ( $on( 'cloudflare-auto-purge' ) ) {
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Cloudflare: its keys were not copied. Connect Cloudflare again in Cache › Cloudflare with a token of your own.', 'wpoptimizing' ) );
	}

	// Swift builds it on each request from the merged styles; ours is generated per template.
	if ( $on( 'critical-css' ) ) {
		/* translators: %s: the setting's name in the other plugin. */
		$notes[] = wpoptimizing_importer_note( 'skipped', sprintf( __( '%s: not imported. WPOptimizing generates critical CSS on your server instead.', 'wpoptimizing' ), __( 'Generate Critical CSS', 'wpoptimizing' ) ) );
	}
	if ( is_array( $r['disable-heartbeat'] ?? null ) && array_filter( $r['disable-heartbeat'] ) ) {
		$none[] = __( 'Disable Heartbeat', 'wpoptimizing' );
	}
	foreach ( array(
		'smart-render-html'      => __( 'Smart Render HTML', 'wpoptimizing' ),
		'proxy-3rd-party-assets' => __( 'Proxy 3rd Party Assets', 'wpoptimizing' ),
		'font-display'           => __( 'Force Swap Font Display', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( $on( $key ) ) {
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
