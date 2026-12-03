<?php
/**
 * Import source: Asset CleanUp (Lite and Pro: same options, WPACU_PLUGIN_ID = 'wpassetcleanup').
 *
 * Its settings are one JSON option, `wpassetcleanup_settings` (Settings::getAll()), and its
 * unload rules more JSON options read by Main (classes/Main.php):
 *  - `wpassetcleanup_global_unload`        {styles:[handle…], scripts:[…]} — everywhere;
 *  - `wpassetcleanup_front_page_no_load`   same shape — on the home page;
 *  - `wpassetcleanup_bulk_unload`          {styles:{post_type:{<type>:[…]}, search:[…]…}, scripts:…};
 *  - post meta `_wpassetcleanup_no_load`   the same per page (not imported: see below).
 * Exceptions («always load it» on a page, a post type, for logged-in users or by RegEx) live in
 * `wpassetcleanup_front_page_load_exceptions`, `wpassetcleanup_post_type_load_exceptions`,
 * post meta `_wpassetcleanup_load_exceptions` and the `load_*` keys of
 * `wpassetcleanup_global_data`. Keys read in Asset CleanUp 1.4.0.9 and Pro 1.2.8.3.
 *
 * The rules become WPOptimizing's manual unloading rules (frontend-assets.php): a WordPress
 * handle is the same handle in both. Ours cannot say «but load it here», so a handle with any
 * exception anywhere is left out rather than unloaded where it was kept; and the rules come in
 * with test mode on, so only administrators see them until somebody checks the pages.
 *
 * Asset CleanUp has no credentials.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * One of its JSON options (or an array already), decoded. Pure.
 *
 * @param mixed $value Stored value.
 * @return array
 */
function wpoptimizing_import_src_asset_cleanup_json( $value ) {
	if ( is_array( $value ) ) {
		return $value;
	}
	$value = is_string( $value ) ? json_decode( $value, true ) : null;
	return is_array( $value ) ? $value : array();
}

/**
 * Every handle named anywhere in an exception structure, keys or values: whichever shape it
 * has, naming one too many only keeps one more handle out of the import. Pure.
 *
 * @param mixed $data Decoded structure.
 * @param array $out  Handles, by reference.
 * @return void
 */
function wpoptimizing_import_src_asset_cleanup_handles( $data, array &$out ) {
	if ( ! is_array( $data ) ) {
		return;
	}
	foreach ( $data as $key => $value ) {
		if ( is_string( $key ) && ! in_array( $key, array( 'styles', 'scripts' ), true ) ) {
			$out[] = strtolower( $key );
		}
		if ( is_array( $value ) ) {
			wpoptimizing_import_src_asset_cleanup_handles( $value, $out );
		} elseif ( is_string( $value ) && '' !== $value ) {
			$out[] = strtolower( $value );
		}
	}
}

/**
 * The live configuration.
 *
 * @return array|null
 */
function wpoptimizing_import_src_asset_cleanup_read() {
	global $wpdb;
	$raw = array(
		'settings' => wpoptimizing_import_src_asset_cleanup_json( get_option( 'wpassetcleanup_settings' ) ),
		'global'   => wpoptimizing_import_src_asset_cleanup_json( get_option( 'wpassetcleanup_global_unload' ) ),
		'front'    => wpoptimizing_import_src_asset_cleanup_json( get_option( 'wpassetcleanup_front_page_no_load' ) ),
		'bulk'     => wpoptimizing_import_src_asset_cleanup_json( get_option( 'wpassetcleanup_bulk_unload' ) ),
	);
	if ( ! array_filter( $raw ) ) {
		return null;
	}
	$except = array();
	wpoptimizing_import_src_asset_cleanup_handles( wpoptimizing_import_src_asset_cleanup_json( get_option( 'wpassetcleanup_front_page_load_exceptions' ) ), $except );
	wpoptimizing_import_src_asset_cleanup_handles( wpoptimizing_import_src_asset_cleanup_json( get_option( 'wpassetcleanup_post_type_load_exceptions' ) ), $except );
	foreach ( wpoptimizing_import_src_asset_cleanup_json( get_option( 'wpassetcleanup_global_data' ) ) as $kind => $groups ) {
		foreach ( (array) $groups as $group => $handles ) {
			if ( 0 === strpos( (string) $group, 'load_' ) ) {
				wpoptimizing_import_src_asset_cleanup_handles( $handles, $except );
			}
		}
	}
	// Per-page data: bounded, the import screen reads this on every visit.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded read of another plugin's meta, only on the import screen.
	$metas = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 500", '_wpassetcleanup_load_exceptions' ) );
	foreach ( (array) $metas as $meta ) {
		wpoptimizing_import_src_asset_cleanup_handles( wpoptimizing_import_src_asset_cleanup_json( $meta ), $except );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same.
	$raw['per_page']      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value NOT IN ( '', '[]', '{}', %s )", '_wpassetcleanup_no_load', '{"styles":[],"scripts":[]}' ) );
	$raw['exceptions']    = array_values( array_unique( $except ) );
	$raw['current_rules'] = (array) get_option( 'wpoptimizing_assets_rules', array() );
	return $raw;
}

/**
 * Translate it. Pure apart from translations.
 *
 * @param array $raw settings, global, front, bulk, exceptions (handles), per_page (count),
 *                   current_rules (ours, kept).
 * @return array{changes:array,notes:array}
 */
function wpoptimizing_import_src_asset_cleanup_map( array $raw ) {
	$c     = array();
	$notes = array();
	$none  = array();
	$s     = is_array( $raw['settings'] ?? null ) ? $raw['settings'] : array();
	$on    = static function ( $key ) use ( $s ) {
		return is_scalar( $s[ $key ] ?? null ) && ! empty( $s[ $key ] ) && 'off' !== (string) $s[ $key ];
	};
	$has   = static function ( $key ) use ( $s ) {
		return array_key_exists( $key, $s );
	};

	// Unload rules.
	$except = array_map( 'strtolower', array_map( 'strval', (array) ( $raw['exceptions'] ?? array() ) ) );
	$new    = array();
	$kept   = array();
	$other  = array();
	$add    = static function ( $handles, $kind, $scope ) use ( &$new, &$kept, $except ) {
		foreach ( (array) $handles as $handle ) {
			$handle = is_scalar( $handle ) ? strtolower( trim( (string) $handle ) ) : '';
			if ( '' === $handle ) {
				continue;
			}
			if ( in_array( $handle, $except, true ) ) {
				$kept[] = $handle;
				continue;
			}
			$new[ $kind . '|' . $scope . '|' . $handle ] = array(
				'handle' => $handle,
				'kind'   => $kind,
				'scope'  => $scope,
				'only'   => array(),
			);
		}
	};
	$kinds  = array(
		'styles'  => 'style',
		'scripts' => 'script',
	);
	foreach ( $kinds as $from => $kind ) {
		$add( $raw['global'][ $from ] ?? array(), $kind, 'everywhere' );
		$add( $raw['front'][ $from ] ?? array(), $kind, 'front_page' );
		foreach ( (array) ( $raw['bulk'][ $from ] ?? array() ) as $for => $list ) {
			if ( 'post_type' === $for ) {
				foreach ( (array) $list as $type => $handles ) {
					$type = sanitize_key( (string) $type );
					if ( '' !== $type ) {
						$add( $handles, $kind, 'post_type:' . $type );
					}
				}
			} elseif ( ! empty( $list ) ) {
				$other[] = (string) $for;
			}
		}
	}
	$paused = 'off' === ( $s['css_js_manager_rules_status'] ?? '' );
	if ( $new && $paused ) {
		$notes[] = wpoptimizing_importer_note( 'skipped', __( 'CSS/JS rule delivery: Asset CleanUp\'s rules were paused, so they were not imported.', 'wpoptimizing' ) );
	} elseif ( $new ) {
		$merged = array();
		foreach ( array_merge( (array) ( $raw['current_rules'] ?? array() ), array_values( $new ) ) as $rule ) {
			if ( is_array( $rule ) && isset( $rule['handle'] ) ) {
				$merged[ ( $rule['kind'] ?? 'script' ) . '|' . ( $rule['scope'] ?? 'everywhere' ) . '|' . strtolower( (string) $rule['handle'] ) ] = $rule;
			}
		}
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_assets_rules', '', array_values( $merged ), __( 'CSS/JS Manager', 'wpoptimizing' ) );
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_assets_unload_enabled', '', 1, __( 'CSS/JS Manager', 'wpoptimizing' ) );
		$c[]     = wpoptimizing_importer_change( 'wpoptimizing_assets_test_mode', '', 1, __( 'Test Mode', 'wpoptimizing' ) );
		$notes[] = wpoptimizing_importer_note( 'review', __( 'CSS/JS Manager: the rules were imported with WPOptimizing\'s test mode on, so only logged-in administrators see them. Check your key pages, then switch test mode off in Speed › Smart Assets.', 'wpoptimizing' ) );
	}
	if ( $kept ) {
		$notes[] = wpoptimizing_importer_note(
			'review',
			sprintf(
				/* translators: %s: list of script or style handles. */
				__( 'Load exceptions: WPOptimizing cannot unload a file everywhere but keep it on some pages, so these files, which Asset CleanUp kept somewhere, were left loading: %s', 'wpoptimizing' ),
				implode( ', ', array_slice( array_values( array_unique( $kept ) ), 0, 15 ) )
			)
		);
	}
	if ( $other ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %s: list of page kinds (search, date, 404, taxonomy…). */
				__( 'Unload rules for %s: not imported; WPOptimizing unloads site-wide, on the home page, on archives or by post type.', 'wpoptimizing' ),
				implode( ', ', array_unique( $other ) )
			)
		);
	}
	if ( (int) ( $raw['per_page'] ?? 0 ) > 0 ) {
		$notes[] = wpoptimizing_importer_note(
			'skipped',
			sprintf(
				/* translators: %d: number of pages. */
				_n( 'Rules of %d single page: not imported. Add them again in WPOptimizing\'s manual unloading, limited to that page\'s address.', 'Rules of %d single pages: not imported. Add them again in WPOptimizing\'s manual unloading, limited to those pages\' addresses.', (int) $raw['per_page'], 'wpoptimizing' ),
				(int) $raw['per_page']
			)
		);
	}

	// Settings.
	if ( $has( 'minify_loaded_css' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'minify_css', $on( 'minify_loaded_css' ), __( 'Minify CSS', 'wpoptimizing' ) );
	}
	if ( $has( 'minify_loaded_js' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_asset_optimize', 'minify_js', $on( 'minify_loaded_js' ), __( 'Minify JavaScript', 'wpoptimizing' ) );
	}
	foreach ( array(
		'combine_loaded_css' => __( 'Combine CSS files', 'wpoptimizing' ),
		'combine_loaded_js'  => __( 'Combine JavaScript files', 'wpoptimizing' ),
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
	foreach ( array(
		'disable_emojis'               => array( 'emojis', __( 'Disable Emojis (site-wide)?', 'wpoptimizing' ) ),
		'disable_oembed'               => array( 'embeds', __( 'Disable oEmbed (Embeds) (site-wide)?', 'wpoptimizing' ) ),
		'disable_dashicons_for_guests' => array( 'dashicons_frontend', __( 'Unload Dashicons for logged-out visitors', 'wpoptimizing' ) ),
		'disable_jquery_migrate'       => array( 'jquery_migrate', __( 'Disable jQuery Migrate (site-wide)?', 'wpoptimizing' ) ),
		'remove_rsd_link'              => array( 'rsd_link', __( 'Remove "Really Simple Discovery (RSD)" link tag?', 'wpoptimizing' ) ),
		'remove_rest_api_link'         => array( 'rest_head_links', __( 'Remove "REST API" link tag?', 'wpoptimizing' ) ),
		'remove_shortlink'             => array( 'shortlink', __( 'Remove Pages/Posts "Shortlink" tag?', 'wpoptimizing' ) ),
		'remove_generator_tag'         => array( 'generator', __( 'Remove All "generator" meta tags?', 'wpoptimizing' ) ),
		'remove_wlw_link'              => array( 'wlwmanifest', __( 'Remove "Windows Live Writer" link tag?', 'wpoptimizing' ) ),
	) as $key => $to ) {
		if ( $on( $key ) ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_core_tweaks', $to[0], true, $to[1] );
		}
	}
	if ( $on( 'remove_wp_version' ) && ! $on( 'remove_generator_tag' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_core_tweaks', 'generator', true, __( 'Remove "WordPress version" meta tag?', 'wpoptimizing' ) );
	}
	if ( $has( 'google_fonts_local' ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_frontend_perf', 'google_fonts', $on( 'google_fonts_local' ), __( 'Host Google Fonts locally', 'wpoptimizing' ) );
	}
	if ( $on( 'cdn_rewrite_enable' ) ) {
		$host    = is_scalar( $s['cdn_rewrite_url_css'] ?? null ) ? trim( (string) $s['cdn_rewrite_url_css'] ) : '';
		$notes[] = wpoptimizing_importer_cdn_restricted_note( __( 'Rewrite cache file URLs', 'wpoptimizing' ), '' !== $host ? $host : 'CDN' );
	}
	foreach ( array(
		'disable_wp_block_library' => 'wp-block-library',
		'disable_comment_reply'    => __( 'Disable Comment Reply (site-wide)?', 'wpoptimizing' ),
		'google_fonts_remove'      => __( 'Stop Google-hosted font delivery at the source', 'wpoptimizing' ),
		'disable_xmlrpc'           => 'XML-RPC',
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
