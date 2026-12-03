<?php
/**
 * Import source: Redis Object Cache (Till Krüss).
 *
 * It has no settings screen: the connection is the WP_REDIS_* constants of wp-config.php, read
 * by its drop-in (includes/object-cache.php, defaults 127.0.0.1:6379, database 0, scheme tcp).
 * Those constants stay in wp-config.php after it is deactivated, and our own drop-in honours them
 * first (includes/dropins/object-cache.php), so the import only writes the same connection into
 * our screen. Only offered while its plugin folder or its drop-in is on the site: hosts define
 * WP_REDIS_* for their own Redis without it. Constants read in Redis Object Cache 3.0.2.
 *
 * Never imported: WP_REDIS_PASSWORD and WP_REDIS_USERNAME (they keep working from wp-config.php).
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * The live configuration: the constants that are set, without credentials.
 *
 * @return array|null
 */
function wpoptimizing_import_src_redis_cache_read() {
	$plugin = defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR . '/redis-cache' );
	$dropin = WP_CONTENT_DIR . '/object-cache.php';
	if ( ! $plugin && is_readable( $dropin ) ) {
		$head   = (string) file_get_contents( $dropin, false, null, 0, 2048 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- First bytes of a local file, to see whose drop-in it is.
		$plugin = false !== stripos( $head, 'Redis Object Cache Drop-In' );
	}
	if ( ! $plugin ) {
		return null;
	}
	$out = array();
	foreach ( array( 'WP_REDIS_HOST', 'WP_REDIS_PORT', 'WP_REDIS_DATABASE', 'WP_REDIS_SCHEME', 'WP_REDIS_PATH', 'WP_REDIS_PREFIX', 'WP_REDIS_MAXTTL', 'WP_REDIS_SERVERS', 'WP_REDIS_CLUSTER', 'WP_REDIS_SENTINEL', 'WP_REDIS_SHARDS', 'WP_REDIS_IGNORED_GROUPS', 'WP_REDIS_DISABLED' ) as $name ) {
		if ( defined( $name ) ) {
			$out[ $name ] = constant( $name );
		}
	}
	$out['_plugin'] = true;
	return $out;
}

/**
 * Translate it. Pure apart from translations.
 *
 * @param array $r Constant name => value (`_plugin` marks that the plugin is there).
 * @return array{changes:array,notes:array}
 */
function wpoptimizing_import_src_redis_cache_map( array $r ) {
	unset( $r['WP_REDIS_PASSWORD'], $r['WP_REDIS_USERNAME'] );
	$c     = array();
	$notes = array();
	$none  = array();

	// A cluster, a sentinel or several servers is a topology ours does not speak.
	foreach ( array( 'WP_REDIS_SERVERS', 'WP_REDIS_CLUSTER', 'WP_REDIS_SENTINEL', 'WP_REDIS_SHARDS' ) as $name ) {
		if ( ! empty( $r[ $name ] ) ) {
			$notes[] = wpoptimizing_importer_note(
				'skipped',
				sprintf(
					/* translators: %s: a wp-config.php constant. */
					__( '%s: WPOptimizing connects to a single Redis server, so this setup was not imported. Keep Redis Object Cache, or ask your host for a single server address.', 'wpoptimizing' ),
					$name
				)
			);
			return array(
				'changes' => array(),
				'notes'   => $notes,
			);
		}
	}

	$c[]    = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'backend', 'redis', 'Redis Object Cache' );
	$scheme = strtolower( is_scalar( $r['WP_REDIS_SCHEME'] ?? null ) ? (string) $r['WP_REDIS_SCHEME'] : 'tcp' );
	if ( 'unix' === $scheme ) {
		$notes[] = wpoptimizing_importer_note( 'info', __( 'WP_REDIS_SCHEME «unix»: WPOptimizing connects through the same socket, WP_REDIS_PATH in wp-config.php.', 'wpoptimizing' ) );
	} else {
		$host = is_scalar( $r['WP_REDIS_HOST'] ?? null ) ? trim( (string) $r['WP_REDIS_HOST'] ) : '';
		if ( '' !== $host ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'redis_host', 'localhost' === $host ? '127.0.0.1' : $host, 'WP_REDIS_HOST' );
		}
		if ( is_scalar( $r['WP_REDIS_PORT'] ?? null ) && (int) $r['WP_REDIS_PORT'] > 0 ) {
			$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'redis_port', (int) $r['WP_REDIS_PORT'], 'WP_REDIS_PORT' );
		}
		if ( 'tls' === $scheme ) {
			$notes[] = wpoptimizing_importer_note( 'info', __( 'WP_REDIS_SCHEME «tls»: WPOptimizing connects to this server encrypted too, as wp-config.php says.', 'wpoptimizing' ) );
		}
	}
	if ( is_scalar( $r['WP_REDIS_DATABASE'] ?? null ) ) {
		$c[] = wpoptimizing_importer_change( 'wpoptimizing_cache_settings', 'redis_database', (int) $r['WP_REDIS_DATABASE'], 'WP_REDIS_DATABASE' );
	}
	$notes[] = wpoptimizing_importer_note( 'info', __( 'Redis Object Cache: WPOptimizing reads the WP_REDIS_* constants of wp-config.php first, password included, so they keep working. After deactivating Redis Object Cache, install WPOptimizing\'s object cache in Cache › Object cache: its drop-in is not replaced by an import.', 'wpoptimizing' ) );

	foreach ( array( 'WP_REDIS_PREFIX', 'WP_REDIS_MAXTTL', 'WP_REDIS_IGNORED_GROUPS' ) as $name ) {
		if ( ! empty( $r[ $name ] ) ) {
			$none[] = $name;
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
