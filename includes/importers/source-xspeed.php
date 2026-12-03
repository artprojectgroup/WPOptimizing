<?php
/**
 * Import source: xSpeed (WPDeveloper).
 *
 * Read in xSpeed 1.4.10 (26/11/2026). Each module keeps its settings in its own option,
 * `xspeed_module_<slug>` (Settings_Manager::option_key(), includes/class-settings-manager.php),
 * with the keys of its settings_schema() (includes/modules/<Module>/<Module>Module.php). The page
 * cache's master switch is not there: it is `cache_enabled` in `xspeed_options`
 * (CacheModule::is_active()). Per site, also on a network.
 *
 * A module's row is written whole on its first save (Settings_Manager::update() stores the merged
 * defaults), and a module never saved has no row: then xSpeed runs on its defaults, and a default
 * is not imported. So every change below needs its key present.
 *
 * Its lists (excluded URLs, cookies, query parameters) are plain text matched anywhere, a glob
 * with * ? [ ] matched from the start, or a regular expression after «~» (CacheModule.php). Its
 * own default entries are not imported: they are what xSpeed excludes for any site, and
 * WPOptimizing keeps its own list for the same pages.
 *
 * Never read, so never imported: the Cloudflare API token, e-mail and Global API Key, the Redis
 * user and password, the cache key prefix, and the MCP and licence settings.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * The modules whose settings are read whole (none holds a credential).
 *
 * @return string[]
 */
function wpoptimizing_import_src_xspeed_modules() {
	return array( 'cache', 'minify', 'lazy', 'cdn', 'preloader', 'gzip', 'browser-cache', 'heartbeat', 'database', 'bloat', 'fonts', 'resource-hints' );
}

/**
 * The live configuration.
 *
 * @return array|null
 */
function wpoptimizing_import_src_xspeed_read() {
	$out  = array();
	$opts = get_option( 'xspeed_options' );
	if ( is_array( $opts ) && ! empty( $opts ) ) {
		$out['options'] = array( 'cache_enabled' => ! empty( $opts['cache_enabled'] ) );
	}
	foreach ( wpoptimizing_import_src_xspeed_modules() as $slug ) {
		$row = get_option( 'xspeed_module_' . $slug );
		if ( is_array( $row ) && ! empty( $row ) ) {
			unset( $row['_version'] );
			$out[ $slug ] = $row;
		}
	}
	// The object cache: its connection only, and only while its drop-in is the one in place.
	$oc = get_option( 'xspeed_module_object-cache' );
	if ( is_array( $oc ) && function_exists( 'wpoptimizing_dropin_owner' ) && function_exists( 'wpoptimizing_dropin_path' ) ) {
		$owner = wpoptimizing_dropin_owner( wpoptimizing_dropin_path( 'object' ) );
		if ( 'xSpeed' === $owner['name'] ) {
			$out['object-cache'] = array_intersect_key( $oc, array_flip( array( 'backend', 'redis_host', 'redis_port', 'redis_database', 'memcached_host', 'memcached_port' ) ) );
		}
	}
	// Cloudflare: whether it is connected, nothing else.
	$cf = get_option( 'xspeed_module_cloudflare' );
	if ( is_array( $cf ) && ! empty( $cf['enabled'] ) ) {
		$out['cloudflare'] = array( 'enabled' => true );
	}
	return $out ? $out : null;
}

/**
 * Translate it. Pure apart from translations.
 *
 * @param array $r As read(): 'options' plus one row per module slug.
 * @return array{changes:array,notes:array}
 */
function wpoptimizing_import_src_xspeed_map( array $r ) {
	$c     = array();
	$notes = array();
	$none  = array();
	$row   = static function ( $slug ) use ( $r ) {
		return is_array( $r[ $slug ] ?? null ) ? $r[ $slug ] : array();
	};
	$has   = static function ( $slug, $key ) use ( $row ) {
		return array_key_exists( $key, $row( $slug ) );
	};
	$get   = static function ( $slug, $key ) use ( $row ) {
		return $row( $slug )[ $key ] ?? null;
	};
	$on    = static function ( $slug, $key ) use ( $get ) {
		$v = $get( $slug, $key );
		return ! empty( $v ) && 'false' !== $v;
	};
	$list  = static function ( $slug, $key ) use ( $get ) {
		$v = $get( $slug, $key );
		$v = is_string( $v ) ? preg_split( '/[\r\n]+/', $v ) : (array) $v;
		return array_values( array_filter( array_map( 'trim', array_map( 'strval', array_filter( $v, 'is_scalar' ) ) ), 'strlen' ) );
	};
	// xSpeed's list syntax as ours: plain text as it is; a glob, anchored at the start, and a «~»
	// regular expression through wpoptimizing_importer_patterns(), which notes what cannot be read.
	$patterns = static function ( array $items, array $defaults, $label, array &$notes ) {
		$plain = array();
		$regex = array();
		foreach ( array_diff( $items, $defaults ) as $item ) {
			if ( '~' === $item[0] ) {
				$regex[] = substr( $item, 1 );
			} elseif ( false !== strpbrk( $item, '*?[' ) ) {
				$quoted  = preg_quote( $item, '#' );
				$regex[] = '^' . strtr(
					$quoted,
					array(
						'\\*' => '.*',
						'\\?' => '.',
						'\\[' => '[',
						'\\]' => ']',
						'\\=' => '=',
						'\\:' => ':',
						'\\!' => '!',
						'\\<' => '<',
						'\\>' => '>',
						'\\#' => '#',
					)
				);
			} else {
				$plain[] = $item;
			}
		}
		$regex = $regex ? wpoptimizing_importer_patterns( $regex, $label, $notes ) : array();
		return array_values( array_unique( array_merge( $plain, $regex ) ) );
	};

	// Page cache. Switched off there, its exclusions, lifetime and preload mean nothing.
	if ( ! empty( $r['options']['cache_enabled'] ) ) {
		$notes[] = wpoptimizing_importer_note(
			'info',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: the import does not switch on WPOptimizing\'s page cache. Deactivate the other plugin first, then switch it on in Cache › Page cache.', 'wpoptimizing' ),
				__( 'Page cache', 'wpoptimizing' )
			)
		);
		// Hours there, 1 to 720 (default 168).
		if ( $has( 'cache', 'cache_expiry' ) && is_scalar( $get( 'cache', 'cache_expiry' ) ) && (int) $get( 'cache', 'cache_expiry' ) > 0 ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'ttl', wpoptimizing_importer_ttl( (int) $get( 'cache', 'cache_expiry' ) * HOUR_IN_SECONDS, $notes ), __( 'Cache expiry (hours)', 'wpoptimizing' ) );
		}
		if ( $has( 'cache', 'mobile_separate' ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'mobile_separate', $on( 'cache', 'mobile_separate' ), __( 'Separate mobile cache', 'wpoptimizing' ) );
		}
		// The defaults of CacheModule::settings_schema(), DEFAULT_EXCLUDED_COOKIES and
		// default_ignored_query_params().
		$uri = $patterns(
			$list( 'cache', 'excluded_urls' ),
			array( '/wp-admin/', '/wp-json/', '/xmlrpc.php', '~wp-.*\.php', '/feed/', 'index.php', '~sitemaps?(_index)?\.xml', '/robots.txt', '/cart', '/checkout', '/my-account', 'ao_noptirocket', 'ao_speedup_cachebuster', 'removed_item', '/wc-api', '/edd-api', '/wp-login' ),
			__( 'Excluded URLs', 'wpoptimizing' ),
			$notes
		);
		if ( $uri ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_uri', $uri, __( 'Excluded URLs', 'wpoptimizing' ) );
		}
		$cookies = $patterns(
			$list( 'cache', 'excluded_cookies' ),
			array( 'comment_author', '~wordpress_[a-f0-9]+', 'wp-postpass', 'wordpress_no_cache', 'wordpress_logged_in', 'edd_items_in_cart', 'woocommerce_items_in_cart', 'fct_cart_hash', 'comment_', 'woocommerce_', 'wordpress', 'xf_', 'edd_', 'jetpack', 'yith_wcwl_session_', 'yith_wrvp_', 'wpsc_', 'ecwid', 'ec_', 'bookly' ),
			__( 'Excluded cookies', 'wpoptimizing' ),
			$notes
		);
		if ( $cookies ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_cookies', $cookies, __( 'Excluded cookies', 'wpoptimizing' ) );
		}
		$ua = $patterns( $list( 'cache', 'bypass_user_agents' ), array(), __( 'Excluded browsers and bots', 'wpoptimizing' ), $notes );
		if ( $ua ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'reject_ua', $ua, __( 'Excluded browsers and bots', 'wpoptimizing' ) );
		}
		$ignored = $patterns(
			$list( 'cache', 'ignored_query_params' ),
			array( '__s', '_ga', '_ke', '~[a-zA-Z0-9_-]+_sid', 'adgroupid', 'age-verified', 'ao_noptimize', 'campaignid', 'ck_subscriber_id', 'cn-reloaded', 'dclid', 'epik', 'fb_action_ids', 'fb_action_types', 'fb_source', 'fbclid', 'gclid', 'jobid', 'mc_cid', 'mc_eid', 'mkt_tok', 'msclkid', 'ref', 'ref_src', 'ref_url', 'refid', '~session_[a-zA-Z0-9_-]+_alive', 'sseid', 'sslid', 'usqp', '~utm_[a-zA-Z0-9_-]+', '_gl', '_hsenc', '_hsmi', 'gad_campaignid', 'gad_source', 'gbraid', 'igshid', 'li_fat_id', 'srsltid', 'ttclid', 'twclid', 'wbraid', 'yclid' ),
			__( 'Ignored query parameters', 'wpoptimizing' ),
			$notes
		);
		if ( $ignored ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'ignored_query', $ignored, __( 'Ignored query parameters', 'wpoptimizing' ) );
		}
		if ( $has( 'preloader', 'enabled' ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'preload', $on( 'preloader', 'enabled' ), __( 'Enable preloader', 'wpoptimizing' ) );
		}
		foreach ( array(
			'tablet_separate' => __( 'Separate tablet cache', 'wpoptimizing' ),
			'woo_cart_vary'   => __( 'Cache pages for shoppers with a cart', 'wpoptimizing' ),
		) as $key => $label ) {
			if ( $on( 'cache', $key ) ) {
				$none[] = $label;
			}
		}
		if ( $list( 'cache', 'edge_custom_headers' ) ) {
			$none[] = __( 'Custom CDN headers', 'wpoptimizing' );
		}
	}

	// Server compression and browser cache: .htaccess blocks of its own («xSpeed GZIP», «xSpeed
	// Browser Cache»), which deactivating it may take away.
	if ( $on( 'gzip', 'gzip_enabled' ) || $on( 'browser-cache', 'enabled' ) ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %s: the settings' names in the other plugin. */
				__( '%s: not imported. Switch on the browser cache and compression in Cache › Browser & server once the other plugin is deactivated, because deactivating it can remove those rules from .htaccess.', 'wpoptimizing' ),
				__( 'Gzip Compression, Browser Cache', 'wpoptimizing' )
			)
		);
	}

	// CSS and JavaScript (MinifyModule.php).
	foreach ( array(
		'minify_css' => __( 'Minify CSS', 'wpoptimizing' ),
		'minify_js'  => __( 'Minify JavaScript', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( $has( 'minify', $key ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', $key, $on( 'minify', $key ), $label );
		}
	}
	// The page cache minifies the HTML of the copies it stores (html-minify.php).
	if ( $on( 'minify', 'minify_html' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_page_cache', 'minify_html', true, __( 'Minify HTML', 'wpoptimizing' ) );
	}
	// One list there for «never defer or delay», by handle or part of the URL, like ours. Its two
	// defaults are jQuery, which ours never defers.
	$keep = array_values( array_diff( $list( 'minify', 'defer_js_excluded' ), array( 'jquery-core', 'jquery-migrate' ) ) );
	if ( $has( 'minify', 'defer_js' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'defer_js', $on( 'minify', 'defer_js' ), __( 'Defer JavaScript', 'wpoptimizing' ) );
		if ( $on( 'minify', 'defer_js' ) && $keep ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'defer_exclude', $keep, __( 'Scripts to never defer or delay', 'wpoptimizing' ) );
		}
	}
	// Same rule as ours: only pages that have critical CSS.
	if ( $has( 'minify', 'async_css' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'async_css', $on( 'minify', 'async_css' ), __( 'Load CSS without blocking', 'wpoptimizing' ) );
	}
	if ( $on( 'minify', 'delay_js' ) ) {
		// An empty list delays every script; otherwise only those (plus its own trackers).
		$targets = $list( 'minify', 'delay_js_targets' );
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'enabled', true, __( 'Delay JavaScript', 'wpoptimizing' ) );
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'profile', $targets ? 'custom' : 'all', $targets ? __( 'Delay only these scripts', 'wpoptimizing' ) : __( 'Delay JavaScript', 'wpoptimizing' ) );
		if ( $targets ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'include', $targets, __( 'Delay only these scripts', 'wpoptimizing' ) );
		} else {
			$c[]     = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'test_mode', true, __( 'Delay JavaScript', 'wpoptimizing' ) );
			$notes[] = wpoptimizing_importer_note(
				'review',
				sprintf(
					/* translators: %s: the setting's name in the other plugin. */
					__( '%s: imported with «Test mode: apply only for logged-in administrators» on, because delaying every script can break menus, sliders and carts. Check your key pages, then switch test mode off in Delay JavaScript.', 'wpoptimizing' ),
					__( 'Delay JavaScript', 'wpoptimizing' )
				)
			);
		}
		if ( $keep ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'exclude', $keep, __( 'Scripts to never defer or delay', 'wpoptimizing' ) );
		}
		// Milliseconds there (0 = only on interaction); whole seconds from 1 to 60 here, and ours
		// always has a safety timer, so 0 keeps ours.
		$ms = $get( 'minify', 'delay_js_timeout' );
		if ( is_scalar( $ms ) && (int) $ms > 0 ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'timeout', min( 60, max( 1, (int) round( (int) $ms / 1000 ) ) ), __( 'Delay timeout (ms)', 'wpoptimizing' ) );
		}
		if ( $on( 'minify', 'delay_js_smart' ) ) {
			$none[] = __( 'Smart delay', 'wpoptimizing' );
		}
	} elseif ( $has( 'minify', 'delay_js' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_delay_js', 'enabled', false, __( 'Delay JavaScript', 'wpoptimizing' ) );
	}
	foreach ( array(
		'combine_css' => __( 'Combine CSS files', 'wpoptimizing' ),
		'combine_js'  => __( 'Combine JavaScript files', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( $on( 'minify', $key ) ) {
			/* translators: %s: setting name in the other plugin. */
			$notes[] = wpoptimizing_importer_note( 'skipped', sprintf( __( '%s: not imported. Combining files makes HTTP/2 sites slower and breaks scripts, so WPOptimizing does not do it.', 'wpoptimizing' ), $label ) );
		}
	}
	foreach ( array(
		'defer_inline_js'      => __( 'Also defer jQuery and inline scripts', 'wpoptimizing' ),
		'remove_query_strings' => __( 'Remove version from file URLs', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( $on( 'minify', $key ) ) {
			$none[] = $label;
		}
	}

	// Lazy loading (LazyModule.php). Embeds and the YouTube/Vimeo click-to-play are ours «lazy
	// embeds»; exclusions match a fragment of the tag, as the importers' shared rule expects.
	if ( $has( 'lazy', 'lazy_images' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'image_opt', $on( 'lazy', 'lazy_images' ), __( 'Lazy-load images', 'wpoptimizing' ) );
		if ( $on( 'lazy', 'lazy_images' ) ) {
			$exclude = wpoptimizing_importer_lazy_exclusions( $list( 'lazy', 'excluded_images' ), __( 'Excluded images', 'wpoptimizing' ), $notes );
			if ( $exclude ) {
				$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'lazy_exclude', $exclude, __( 'Excluded images', 'wpoptimizing' ) );
			}
			// The first images of the page, 0 to 10 there; ours goes up to 5.
			$eager = $get( 'lazy', 'eager_first_n' );
			if ( is_scalar( $eager ) && (int) $eager > 0 ) {
				$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'image_eager', min( 5, (int) $eager ), __( 'Images to load right away', 'wpoptimizing' ) );
			}
		}
	}
	if ( $has( 'lazy', 'lazy_iframes' ) || $has( 'lazy', 'video_facade' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'lazy_embeds', $on( 'lazy', 'lazy_iframes' ) || $on( 'lazy', 'video_facade' ), __( 'Lazy-load embeds', 'wpoptimizing' ) );
	}
	foreach ( array(
		'lazy_videos'            => __( 'Lazy-load your own videos', 'wpoptimizing' ),
		'lazy_background_images' => __( 'Lazy-load background images', 'wpoptimizing' ),
		'add_missing_dimensions' => __( 'Add missing image sizes', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( $on( 'lazy', $key ) ) {
			$none[] = $label;
		}
	}

	// Fonts and early hints: the URLs to preload go to one list here.
	$preload = array_values( array_unique( array_merge( $list( 'fonts', 'preload_fonts' ), ( ! $has( 'resource-hints', 'enabled' ) || $on( 'resource-hints', 'enabled' ) ) ? $list( 'resource-hints', 'preload_images' ) : array() ) ) );
	if ( $preload ) {
		$label = $list( 'fonts', 'preload_fonts' ) ? __( 'Preload Fonts', 'wpoptimizing' ) : __( 'Always preload these images', 'wpoptimizing' );
		$c[]   = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'preload', true, $label );
		$c[]   = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'preload_urls', $preload, $label );
	}
	if ( ( ! $has( 'resource-hints', 'enabled' ) || $on( 'resource-hints', 'enabled' ) ) && $list( 'resource-hints', 'preconnect_hosts' ) ) {
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'resource_hints', true, __( 'Preconnect', 'wpoptimizing' ) );
		$notes[] = wpoptimizing_importer_note(
			'review',
			/* translators: %s: setting name in the other plugin. */
			sprintf( __( '%s: WPOptimizing finds the hosts to connect to early on its own, so the list itself was not copied.', 'wpoptimizing' ), __( 'Preconnect', 'wpoptimizing' ) )
		);
	}
	foreach ( array(
		'font_display_swap' => __( 'Show text while fonts load', 'wpoptimizing' ),
		'async_google_css'  => __( 'Load Google Fonts without blocking', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( $on( 'fonts', $key ) ) {
			$none[] = $label;
		}
	}

	// Core tweaks (BloatModule.php): only the ones switched on there, so none of ours is undone.
	foreach ( array(
		'disable_emojis'             => array( 'emojis', __( 'Disable emojis', 'wpoptimizing' ) ),
		'disable_dashicons_frontend' => array( 'dashicons_frontend', __( 'Disable Dashicons', 'wpoptimizing' ) ),
		'disable_oembed'             => array( 'embeds', __( 'Disable Embeds', 'wpoptimizing' ) ),
		'strip_jquery_migrate'       => array( 'jquery_migrate', __( 'Remove jQuery Migrate', 'wpoptimizing' ) ),
		'remove_rsd_link'            => array( 'rsd_link', __( 'Remove RSD link', 'wpoptimizing' ) ),
		'remove_shortlink'           => array( 'shortlink', __( 'Remove Shortlink', 'wpoptimizing' ) ),
		'remove_rest_api_links'      => array( 'rest_head_links', __( 'Remove REST API Links', 'wpoptimizing' ) ),
		'hide_wp_version'            => array( 'generator', __( 'Hide WP Version', 'wpoptimizing' ) ),
		'disable_self_pingbacks'     => array( 'self_pingbacks', __( 'Disable self-pingbacks', 'wpoptimizing' ) ),
	) as $key => $to ) {
		if ( $on( 'bloat', $key ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_core_tweaks', $to[0], true, $to[1] );
		}
	}
	foreach ( array(
		'disable_rss_feeds'       => __( 'Disable RSS Feeds', 'wpoptimizing' ),
		'disable_xmlrpc'          => __( 'Disable XML-RPC', 'wpoptimizing' ),
		'strip_editor_styles'     => __( 'Remove editor styles for visitors', 'wpoptimizing' ),
		'restrict_rest_to_authed' => __( 'REST API for logged-in users only', 'wpoptimizing' ),
	) as $key => $label ) {
		if ( $on( 'bloat', $key ) ) {
			$none[] = $label;
		}
	}

	// Heartbeat: the same three zones, each keep / throttle (one shared interval) / disable
	// (HeartbeatModule.php; interval 15 to 300 s, default 60).
	if ( $has( 'heartbeat', 'behavior_dashboard' ) || $has( 'heartbeat', 'behavior_editor' ) || $has( 'heartbeat', 'behavior_frontend' ) ) {
		$freq  = is_scalar( $get( 'heartbeat', 'frequency' ) ) && (int) $get( 'heartbeat', 'frequency' ) > 0 ? (int) $get( 'heartbeat', 'frequency' ) : 60;
		$zones = array();
		foreach ( array(
			'admin'  => 'behavior_dashboard',
			'editor' => 'behavior_editor',
			'front'  => 'behavior_frontend',
		) as $zone => $key ) {
			if ( ! $has( 'heartbeat', $key ) ) {
				continue;
			}
			$v              = (string) ( is_scalar( $get( 'heartbeat', $key ) ) ? $get( 'heartbeat', $key ) : '' );
			$zones[ $zone ] = 'disable' === $v ? 'off' : ( 'throttle' === $v ? $freq : 'default' );
		}
		$c = array_merge( $c, wpoptimizing_importer_heartbeat( $zones, __( 'Heartbeat Control', 'wpoptimizing' ), $notes ) );
	}

	// Database: a schedule cleans exactly the ticked types (DatabaseModule.php; an empty list
	// cleans nothing, so it is not imported). Its types: includes/class-database-cleaner.php.
	$schedule = (string) ( is_scalar( $get( 'database', 'schedule' ) ) ? $get( 'database', 'schedule' ) : '' );
	$types    = $list( 'database', 'included_types' );
	if ( in_array( $schedule, array( 'hourly', 'daily', 'weekly' ), true ) && $types ) {
		$selected = array();
		foreach ( array(
			'auto_drafts'               => array( 'delete_auto_drafts', __( 'Auto Drafts', 'wpoptimizing' ) ),
			'trashed_posts'             => array( 'delete_trashed_posts', __( 'Trashed Posts', 'wpoptimizing' ) ),
			'spam_comments'             => array( 'delete_spam_comments', __( 'Spam Comments', 'wpoptimizing' ) ),
			'trashed_comments'          => array( 'delete_trashed_comments', __( 'Trashed Comments', 'wpoptimizing' ) ),
			'expired_transients'        => array( 'delete_expired_transients', __( 'Expired Transients', 'wpoptimizing' ) ),
			'orphan_postmeta'           => array( 'delete_orphan_elements', __( 'What to clean automatically', 'wpoptimizing' ) ),
			'orphan_commentmeta'        => array( 'delete_orphan_elements', __( 'What to clean automatically', 'wpoptimizing' ) ),
			'orphan_term_relationships' => array( 'delete_orphan_elements', __( 'What to clean automatically', 'wpoptimizing' ) ),
		) as $type => $to ) {
			if ( in_array( $type, $types, true ) ) {
				$selected[ $to[0] ] = $to[1];
			}
		}
		if ( in_array( 'post_revisions', $types, true ) ) {
			$selected['revisions'] = __( 'Post Revisions', 'wpoptimizing' );
			/* translators: %s: the other plugin's name. */
			$notes[] = wpoptimizing_importer_note( 'review', sprintf( __( 'Revisions: %s deletes all of them; WPOptimizing keeps the last two of each post, which you can change in General cleanup.', 'wpoptimizing' ), 'xSpeed' ) );
		}
		$c   = array_merge( $c, wpoptimizing_importer_cleanup_tasks( $selected, __( 'Automatic cleanup', 'wpoptimizing' ) ) );
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_general_cleanup_schedule', '', $schedule, __( 'Automatic cleanup', 'wpoptimizing' ) );
	}
	// Revisions: a limit WordPress applies there, what the cleanup keeps here.
	if ( $on( 'database', 'limit_revisions' ) && is_scalar( $get( 'database', 'revisions_to_keep' ) ) ) {
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_general_cleanup_settings', 'keep_revisions', max( 0, (int) $get( 'database', 'revisions_to_keep' ) ), __( 'Limit post revisions', 'wpoptimizing' ) );
		$notes[] = wpoptimizing_importer_note(
			'review',
			sprintf(
				/* translators: %s: the setting's name in the other plugin. */
				__( '%s: the other plugin stops WordPress from keeping more revisions; WPOptimizing deletes the extra ones each time General cleanup runs.', 'wpoptimizing' ),
				__( 'Limit post revisions', 'wpoptimizing' )
			)
		);
	}

	// CDN: one host for the file types listed there, minus the excluded paths. Ours sends every
	// static file, so it is switched on only when that list holds CSS, JavaScript and the usual
	// images and nothing is excluded (CdnModule.php, Cdn_Rewriter::DEFAULT_EXTENSIONS).
	$cdn_url = $get( 'cdn', 'cdn_url' );
	if ( $on( 'cdn', 'enabled' ) && is_string( $cdn_url ) && '' !== trim( $cdn_url ) ) {
		$exts    = array_map( 'strtolower', $list( 'cdn', 'included_extensions' ) );
		$missing = $has( 'cdn', 'included_extensions' ) ? array_diff( array( 'css', 'js', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg' ), $exts ) : array();
		if ( $missing || $list( 'cdn', 'excluded_patterns' ) ) {
			$notes[] = wpoptimizing_importer_cdn_restricted_note( __( 'Enable CDN', 'wpoptimizing' ), trim( $cdn_url ) );
		} else {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cdn', 'enabled', true, __( 'Enable CDN', 'wpoptimizing' ) );
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cdn', 'host', trim( $cdn_url ), __( 'CDN URL', 'wpoptimizing' ) );
		}
	}

	// Object cache: the connection only, never its user or password. The drop-in is installed
	// from our screen, never by an import (read() brings it only while xSpeed's drop-in is in place).
	if ( ! empty( $r['object-cache'] ) && is_array( $r['object-cache'] ) ) {
		$oc    = $r['object-cache'];
		$redis = 'memcached' !== ( $oc['backend'] ?? 'redis' );
		$host  = isset( $oc[ $redis ? 'redis_host' : 'memcached_host' ] ) && is_scalar( $oc[ $redis ? 'redis_host' : 'memcached_host' ] ) ? trim( (string) $oc[ $redis ? 'redis_host' : 'memcached_host' ] ) : '';
		$port  = (int) ( $oc[ $redis ? 'redis_port' : 'memcached_port' ] ?? 0 );
		$c[]   = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'backend', $redis ? 'redis' : 'memcached', __( 'Object Cache', 'wpoptimizing' ) );
		if ( '' !== $host ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', $redis ? 'redis_host' : 'memcached_host', 'localhost' === $host ? '127.0.0.1' : $host, __( 'Host', 'wpoptimizing' ) );
		}
		if ( $port > 0 ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', $redis ? 'redis_port' : 'memcached_port', $port, __( 'Port', 'wpoptimizing' ) );
		}
		if ( $redis && isset( $oc['redis_database'] ) && is_scalar( $oc['redis_database'] ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'redis_database', (int) $oc['redis_database'], __( 'Redis database', 'wpoptimizing' ) );
		}
		$notes[] = wpoptimizing_importer_note(
			'review',
			/* translators: %s: the other plugin's setting. */
			sprintf( __( '%s: the connection was imported, but not switched on and without any password. If the server needs one, type it again in Cache › Object cache.', 'wpoptimizing' ), __( 'Object Cache', 'wpoptimizing' ) )
		);
	}

	// Integrations.
	if ( ! empty( $r['cloudflare']['enabled'] ) ) {
		/* translators: %s: the other plugin's name. */
		$notes[] = wpoptimizing_importer_note( 'skipped', sprintf( __( 'Cloudflare: the credentials %s keeps are not copied. Connect Cloudflare in Cache › Cloudflare with an API token.', 'wpoptimizing' ), 'xSpeed' ) );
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
