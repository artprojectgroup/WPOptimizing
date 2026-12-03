<?php
/**
 * Import source: SpeedyCache (and SpeedyCache Pro, same options).
 *
 * Four options per site (main/ajax.php): `speedycache_options` (switches stored as true or
 * 'on', lists as arrays), `speedycache_exclude` (a list of rules {type, prefix, content}, read
 * by Cache::is_excluded() in main/cache.php), `speedycache_cdn` and `speedycache_object_cache`.
 * Page rules compare the path without its slashes: «startwith», «contain» or «exact»; cookie and
 * user-agent rules a fragment. Keys read in SpeedyCache 1.4.4.
 *
 * Never imported: the CDN API key (`cdn_key`) and the Redis username and password.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * The live configuration, without credentials.
 *
 * @return array|null
 */
function wpoptimizing_import_src_speedycache_read() {
	$out = array();
	foreach ( array(
		'options' => 'speedycache_options',
		'rules'   => 'speedycache_exclude',
		'cdn'     => 'speedycache_cdn',
		'object'  => 'speedycache_object_cache',
	) as $group => $name ) {
		$value = get_option( $name );
		if ( is_array( $value ) && ! empty( $value ) ) {
			$out[ $group ] = $value;
		}
	}
	if ( empty( $out['options'] ) ) {
		return null;
	}
	unset( $out['cdn']['cdn_key'], $out['object']['password'], $out['object']['username'] );
	return $out;
}

/**
 * Translate it. Pure apart from translations.
 *
 * @param array $raw options, rules (speedycache_exclude), cdn, object.
 * @return array{changes:array,notes:array}
 */
function wpoptimizing_import_src_speedycache_map( array $raw ) {
	$r     = is_array( $raw['options'] ?? null ) ? $raw['options'] : array();
	$c     = array();
	$notes = array();
	$none  = array();
	$has   = static function ( $key ) use ( $r ) {
		return array_key_exists( $key, $r );
	};
	$on    = static function ( $key ) use ( $r ) {
		return is_scalar( $r[ $key ] ?? null ) && ! empty( $r[ $key ] ) && 'off' !== (string) $r[ $key ];
	};
	$list  = static function ( $value ) {
		$value = is_array( $value ) ? $value : preg_split( '/[\r\n,]+/', (string) $value );
		return array_values( array_filter( array_map( 'trim', array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) ) ), 'strlen' ) );
	};

	// Page cache.
	if ( $on( 'status' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'info',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: the import does not switch on WPOptimizing\'s page cache. Deactivate the other plugin first, then switch it on in Cache › Page cache.', 'wpoptimizing' ),
				__( 'Enable Cache', 'wpoptimizing' )
			)
		);
	}
	// A cron that empties everything every N hours or days (Util::cache_lifespan()); empty = never.
	if ( $has( 'purge_interval' ) ) {
		$n    = (int) ( is_scalar( $r['purge_interval'] ) ? $r['purge_interval'] : 0 );
		$unit = 'days' === ( $r['purge_interval_unit'] ?? 'hours' ) ? DAY_IN_SECONDS : HOUR_IN_SECONDS;
		$c[]  = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'ttl', wpoptimizing_importer_ttl( max( 0, $n ) * $unit, $notes ), __( 'Cache Lifespan', 'wpoptimizing' ) );
	}
	// «Mobile Cache» keeps a copy for phones; «Mobile Override» only stops serving the desktop one.
	if ( $has( 'mobile_theme' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'mobile_separate', $on( 'mobile_theme' ), __( 'Mobile Cache', 'wpoptimizing' ) );
	} elseif ( $on( 'mobile' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'mobile_separate', true, __( 'Mobile Override', 'wpoptimizing' ) );
	}
	if ( $has( 'gzip' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'gzip', $on( 'gzip' ), __( 'GZIP Compressions', 'wpoptimizing' ) );
	}
	if ( $on( 'minify_html' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'minify_html', true, __( 'Minify HTML', 'wpoptimizing' ) );
	}
	if ( $has( 'preload' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'preload', $on( 'preload' ), __( 'Preload', 'wpoptimizing' ) );
	}
	if ( $on( 'logged_in_user' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			/* translators: %s: the setting's name in the other plugin. */
			sprintf( __( '%s: not imported; WPOptimizing never serves cached pages to logged-in users.', 'wpoptimizing' ), __( 'Logged-in Users', 'wpoptimizing' ) )
		);
	}
	if ( $on( 'lbc' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %s: the settings' names in the other plugin. */
				__( '%s: not imported. Switch on the browser cache and compression in Cache › Browser & server once the other plugin is deactivated, because deactivating it can remove those rules from .htaccess.', 'wpoptimizing' ),
				__( 'Browser Caching', 'wpoptimizing' )
			)
		);
	}

	// Exclusion rules.
	$uri     = array();
	$cookies = array();
	$ua      = array();
	$kinds   = array();
	$assets  = array();
	foreach ( (array) ( $raw['rules'] ?? array() ) as $rule ) {
		if ( ! is_array( $rule ) ) {
			continue;
		}
		$type    = (string) ( $rule['type'] ?? '' );
		$prefix  = (string) ( $rule['prefix'] ?? '' );
		$content = is_scalar( $rule['content'] ?? null ) ? trim( (string) $rule['content'] ) : '';
		if ( 'page' === $type ) {
			$path = trim( $content, " \t/" );
			if ( in_array( $prefix, array( 'startwith', 'exact' ), true ) && '' !== $path ) {
				$uri[] = '/' . $path; // «exact» comes in wider: excluding more is the safe side.
			} elseif ( 'contain' === $prefix && '' !== $path ) {
				$uri[] = $path;
			} elseif ( '' !== $prefix ) {
				$kinds[] = $prefix;
			}
		} elseif ( 'cookie' === $type ) {
			if ( 'woocommerce_items_in_cart' === $prefix ) {
				$cookies[] = 'woocommerce_items_in_cart';
			} elseif ( '' !== $content ) {
				$cookies[] = $content;
			}
		} elseif ( 'useragent' === $type && '' !== $content ) {
			$ua[] = $content;
		} elseif ( in_array( $type, array( 'css', 'js' ), true ) && '' !== $content ) {
			$assets[] = $content;
		}
	}
	if ( $uri ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_uri', array_values( array_unique( $uri ) ), __( 'Exclude', 'wpoptimizing' ) );
	}
	if ( $cookies ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_cookies', array_values( array_unique( $cookies ) ), __( 'Exclude', 'wpoptimizing' ) );
	}
	if ( $ua ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_ua', array_values( array_unique( $ua ) ), __( 'Exclude', 'wpoptimizing' ) );
	}
	if ( $assets ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'exclude', array_values( array_unique( $assets ) ), __( 'Exclude', 'wpoptimizing' ) );
	}
	if ( $kinds ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %s: list of page types (homepage, category, post_id…). */
				__( 'Exclusions of whole page types (%s): not imported; WPOptimizing excludes pages by their address. Add those addresses to the URLs that are never cached if you need to.', 'wpoptimizing' ),
				implode( ', ', array_unique( $kinds ) )
			)
		);
	}

	// CSS and JavaScript.
	if ( $has( 'minify_css' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'minify_css', $on( 'minify_css' ), __( 'Minify CSS', 'wpoptimizing' ) );
	}
	if ( $has( 'minify_js' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'minify_js', $on( 'minify_js' ), __( 'Minify JS', 'wpoptimizing' ) );
	}
	foreach ( array(
		'combine_css' => __( 'Combine CSS', 'wpoptimizing' ),
		'combine_js'  => __( 'Combine JS', 'wpoptimizing' ),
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
	// «Defer JS» defers every render-blocking script but the exclusions: ours.
	if ( $has( 'render_blocking' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'defer_js', $on( 'render_blocking' ), __( 'Defer JS', 'wpoptimizing' ) );
		if ( $on( 'render_blocking' ) && $list( $r['render_blocking_excludes'] ?? array() ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'defer_exclude', $list( $r['render_blocking_excludes'] ), __( 'Defer JS', 'wpoptimizing' ) );
		}
	}
	// Delay: every script, or the listed ones (main/settings.php:752).
	if ( $on( 'delay_js' ) ) {
		$all    = 'all' === ( $r['delay_js_mode'] ?? '' );
		$listed = $list( $r['delay_js_scripts'] ?? array() );
		if ( $all || $listed ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'enabled', true, __( 'Delay JS', 'wpoptimizing' ) );
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'profile', $all ? 'all' : 'custom', __( 'Delay JS', 'wpoptimizing' ) );
			if ( ! $all ) {
				$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'include', $listed, __( 'Delay JS', 'wpoptimizing' ) );
			}
			if ( $list( $r['delay_js_excludes'] ?? array() ) ) {
				$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'exclude', $list( $r['delay_js_excludes'] ), __( 'Delay JS', 'wpoptimizing' ) );
			}
			if ( $all ) {
				$c[]     = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'test_mode', true, __( 'Delay JS', 'wpoptimizing' ) );
				$notes[] = wpoptimizing_importer_note(
					'review',
					sprintf(
						/* translators: %s: the setting's name in the other plugin. */
						__( '%s: imported with «Test mode: apply only for logged-in administrators» on, because delaying every script can break menus, sliders and carts. Check your key pages, then switch test mode off in Delay JavaScript.', 'wpoptimizing' ),
						__( 'Delay JS', 'wpoptimizing' )
					)
				);
			}
		}
	}
	if ( $has( 'disable_emojis' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_core_tweaks', 'emojis', $on( 'disable_emojis' ), __( 'Disable Emojis', 'wpoptimizing' ) );
	}
	if ( $has( 'local_gfonts' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'google_fonts', $on( 'local_gfonts' ), __( 'Local Google Fonts', 'wpoptimizing' ) );
	}
	if ( $on( 'dns_prefetch' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'resource_hints', true, __( 'DNS Prefetch', 'wpoptimizing' ) );
	}
	if ( $on( 'speculation_loading' ) ) {
		$eager = is_scalar( $r['speculation_eagerness'] ?? null ) ? (string) $r['speculation_eagerness'] : '';
		$c[]   = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'speculation', 'eager' === $eager ? 'eager' : 'conservative', __( 'Edit Speculative Loading', 'wpoptimizing' ) );
	} elseif ( $on( 'instant_page' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'speculation', 'conservative', __( 'Instant Page', 'wpoptimizing' ) );
	}
	if ( $has( 'lazy_load' ) ) {
		$lazy = $on( 'lazy_load' );
		$c[]  = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'image_opt', $lazy, __( 'Lazy Load', 'wpoptimizing' ) );
		$c[]  = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'lazy_embeds', $lazy, __( 'Lazy Load', 'wpoptimizing' ) );
		$keys = $list( $r['lazy_load_keywords'] ?? array() );
		if ( $lazy && $keys ) {
			$exclude = wpoptimizing_importer_lazy_exclusions( $keys, __( 'Lazy Load', 'wpoptimizing' ), $notes );
			if ( $exclude ) {
				$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'lazy_exclude', $exclude, __( 'Lazy Load', 'wpoptimizing' ) );
			}
		}
	}
	if ( $on( 'critical_images' ) && is_scalar( $r['critical_image_count'] ?? null ) && (int) $r['critical_image_count'] > 0 ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'image_eager', min( 5, (int) $r['critical_image_count'] ), __( 'Preload Critical Images', 'wpoptimizing' ) );
	}
	foreach ( array(
		'critical_css' => __( 'Critical CSS', 'wpoptimizing' ),
		'unused_css'   => __( 'Unused CSS', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( $on( $key ) ) {
			$notes[] = wpoptimizing_importer_note(
				'skipped',
				sprintf(
					/* translators: %s: the setting's name in the other plugin. */
					__( '%s: not imported; it is an online service of the other plugin. WPOptimizing generates critical CSS on your own server instead.', 'wpoptimizing' ),
					$label
				)
			);
		}
	}
	if ( $on( 'gravatar_cache' ) ) {
		$none[] = __( 'Gravatar Cache', 'wpoptimizing' );
	}

	// CDN: one host for the uploads, themes, plugins and wp-includes, for its whole default list
	// of file types (main/settings.php:1300). Cloudflare there is only its purge, not a host.
	$cdn     = is_array( $raw['cdn'] ?? null ) ? $raw['cdn'] : array();
	$cdn_url = is_scalar( $cdn['cdn_url'] ?? null ) ? trim( (string) $cdn['cdn_url'] ) : '';
	if ( ! empty( $cdn['enabled'] ) && 'cloudflare' === ( $cdn['cdn_type'] ?? '' ) ) {
		$notes[] = wpoptimizing_importer_note( 'review', __( 'Cloudflare: its keys were not copied. Connect Cloudflare again in Cache › Cloudflare with a token of your own.', 'wpoptimizing' ) );
	} elseif ( ! empty( $cdn['enabled'] ) && '' !== $cdn_url ) {
		$defaults = array( 'aac', 'css', 'eot', 'gif', 'jpeg', 'js', 'jpg', 'less', 'mp3', 'mp4', 'ogg', 'otf', 'pdf', 'png', 'svg', 'swf', 'ttf', 'webm', 'webp', 'woff', 'woff2' );
		$types    = $list( $cdn['file_types'] ?? array() );
		if ( array_diff( $defaults, $types ) || $list( $cdn['keywords'] ?? array() ) || $list( $cdn['excludekeywords'] ?? array() ) ) {
			$notes[] = wpoptimizing_importer_cdn_restricted_note( __( 'Enable CDN', 'wpoptimizing' ), $cdn_url );
		} else {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cdn', 'enabled', true, __( 'Enable CDN', 'wpoptimizing' ) );
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cdn', 'host', $cdn_url, __( 'CDN URL', 'wpoptimizing' ) );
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

	// Object cache: the connection only. The drop-in is installed from our screen, never by an import.
	$oc = is_array( $raw['object'] ?? null ) ? $raw['object'] : array();
	if ( ! empty( $oc['enable'] ) ) {
		$host = is_scalar( $oc['host'] ?? null ) ? trim( (string) $oc['host'] ) : '';
		$c[]  = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'backend', 'redis', __( 'Object Cache', 'wpoptimizing' ) );
		if ( '' !== $host ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'redis_host', 'localhost' === $host ? '127.0.0.1' : $host, __( 'Host', 'wpoptimizing' ) );
		}
		if ( is_scalar( $oc['port'] ?? null ) && (int) $oc['port'] > 0 ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'redis_port', (int) $oc['port'], __( 'Port', 'wpoptimizing' ) );
		}
		if ( is_scalar( $oc['db-id'] ?? null ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'redis_database', (int) $oc['db-id'], __( 'Object Cache', 'wpoptimizing' ) );
		}
		$notes[] = wpoptimizing_importer_note(
			'review',
			/* translators: %s: the other plugin's setting. */
			sprintf( __( '%s: the connection was imported, but not switched on and without any password. If the server needs one, type it again in Cache › Object cache.', 'wpoptimizing' ), __( 'Object Cache', 'wpoptimizing' ) )
		);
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
