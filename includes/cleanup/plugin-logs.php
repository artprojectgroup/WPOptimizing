<?php
/**
 * Logs other plugins keep in their own tables: 404 hits, redirect hits, sent mail, activity
 * trails. Most of those plugins never prune them, or prune only when their own cron runs, and
 * on a busy site they are often the biggest tables in the database. The general cleanup keeps
 * the last N days of each and deletes the rest, in batches, without a backup (they are traces
 * nobody restores, as the Action Scheduler logs).
 *
 * Every table, column and key below was read from the plugin's own CREATE TABLE (corpus,
 * 06/12/2026). A table is touched only when it exists AND has the columns we expect: a plugin
 * that changes its schema drops out of the list instead of getting a wrong DELETE.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

/**
 * The log tables we know, by key.
 *
 * - table:  name without the prefix.
 * - global: the table uses the network prefix (shared by every site of a network).
 * - id:     primary key.
 * - date:   column the age is read from; date_type «datetime» or «unix».
 * - child:  optional [ table, foreign key ] whose rows belong to a log row and go with it.
 *
 * @return array<string,array<string,mixed>>
 */
function wpoptimizing_plugin_log_tables() {
	$tables = array(
		'redirection_404'  => array(
			'plugin' => 'Redirection',
			'label'  => __( '404 log', 'wpoptimizing' ),
			'table'  => 'redirection_404',
			'id'     => 'id',
			'date'   => 'created',
		),
		'redirection_logs' => array(
			'plugin' => 'Redirection',
			'label'  => __( 'Redirect log', 'wpoptimizing' ),
			'table'  => 'redirection_logs',
			'id'     => 'id',
			'date'   => 'created',
		),
		'rank_math_404'    => array(
			'plugin' => 'Rank Math',
			'label'  => __( '404 log', 'wpoptimizing' ),
			'table'  => 'rank_math_404_logs',
			'id'     => 'id',
			'date'   => 'accessed',
		),
		'woocommerce_log'  => array(
			'plugin' => 'WooCommerce',
			'label'  => __( 'Database log', 'wpoptimizing' ),
			'table'  => 'woocommerce_log',
			'id'     => 'log_id',
			'date'   => 'timestamp',
		),
		'wp_mail_logging'  => array(
			'plugin' => 'WP Mail Logging',
			'label'  => __( 'Email log', 'wpoptimizing' ),
			'table'  => 'wpml_mails',
			'id'     => 'mail_id',
			'date'   => 'timestamp',
		),
		'email_log'        => array(
			'plugin' => 'Email Log',
			'label'  => __( 'Email log', 'wpoptimizing' ),
			'table'  => 'email_log',
			'id'     => 'id',
			'date'   => 'sent_date',
		),
		'check_email'      => array(
			'plugin' => 'Check & Log Email',
			'label'  => __( 'Email log', 'wpoptimizing' ),
			'table'  => 'check_email_log',
			'id'     => 'id',
			'date'   => 'sent_date',
		),
		'fluent_smtp'      => array(
			'plugin' => 'FluentSMTP',
			'label'  => __( 'Email log', 'wpoptimizing' ),
			'table'  => 'fsmpt_email_logs',
			'id'     => 'id',
			'date'   => 'created_at',
		),
		'post_smtp'        => array(
			'plugin'    => 'Post SMTP',
			'label'     => __( 'Email log', 'wpoptimizing' ),
			'table'     => 'post_smtp_logs',
			'id'        => 'id',
			'date'      => 'time',
			'date_type' => 'unix',
			'child'     => array( 'post_smtp_logmeta', 'log_id' ),
		),
		'simple_history'   => array(
			'plugin' => 'Simple History',
			'label'  => __( 'Activity log', 'wpoptimizing' ),
			'table'  => 'simple_history',
			'id'     => 'id',
			'date'   => 'date',
			'child'  => array( 'simple_history_contexts', 'history_id' ),
		),
		'stream'           => array(
			'plugin' => 'Stream',
			'label'  => __( 'Activity log', 'wpoptimizing' ),
			'table'  => 'stream',
			'global' => true,
			'id'     => 'ID',
			'date'   => 'created',
			'child'  => array( 'stream_meta', 'record_id' ),
		),
		'solid_security'   => array(
			'plugin' => 'Solid Security',
			'label'  => __( 'Security log', 'wpoptimizing' ),
			'table'  => 'itsec_logs',
			'global' => true,
			'id'     => 'id',
			'date'   => 'timestamp',
		),
	);
	/**
	 * Filters the log tables the general cleanup may prune.
	 *
	 * @since 0.1.0
	 * @param array $tables Definitions, keyed by an id of your own (see wpoptimizing_plugin_log_tables()).
	 */
	$tables = (array) apply_filters( 'wpoptimizing_plugin_log_tables', $tables );
	$out    = array();
	foreach ( $tables as $key => $def ) {
		$def = wpoptimizing_plugin_log_table_valid( $def );
		if ( $def ) {
			$out[ sanitize_key( (string) $key ) ] = $def;
		}
	}
	return $out;
}

/**
 * A definition with every identifier checked: only letters, digits and underscores, the only
 * characters these go into SQL with (quoted, never as values).
 *
 * @param mixed $def Definition.
 * @return array<string,mixed>|null
 */
function wpoptimizing_plugin_log_table_valid( $def ) {
	if ( ! is_array( $def ) ) {
		return null;
	}
	$names = array( $def['table'] ?? '', $def['id'] ?? '', $def['date'] ?? '' );
	if ( isset( $def['child'] ) ) {
		if ( ! is_array( $def['child'] ) || 2 !== count( $def['child'] ) ) {
			return null;
		}
		$def['child'] = array_values( $def['child'] );
		$names        = array_merge( $names, $def['child'] );
	}
	foreach ( $names as $name ) {
		if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', $name ) ) {
			return null;
		}
	}
	$def['date_type'] = 'unix' === ( $def['date_type'] ?? '' ) ? 'unix' : 'datetime';
	$def['global']    = ! empty( $def['global'] );
	$def['plugin']    = (string) ( $def['plugin'] ?? '' );
	$def['label']     = (string) ( $def['label'] ?? '' );
	return $def;
}

/**
 * The full table name, or '' when this site must not touch it: a network table is pruned only
 * from the main site, so a subsite's cleanup never deletes the log of the whole network.
 *
 * @param array  $def  Definition.
 * @param string $part 'table' or 'child'.
 * @return string
 */
function wpoptimizing_plugin_log_table_name( array $def, $part = 'table' ) {
	global $wpdb;
	if ( $def['global'] && is_multisite() && ! is_main_site() ) {
		return '';
	}
	$name = 'child' === $part ? (string) ( $def['child'][0] ?? '' ) : (string) $def['table'];
	if ( '' === $name ) {
		return '';
	}
	return ( $def['global'] ? $wpdb->base_prefix : $wpdb->prefix ) . $name;
}

/**
 * The known log tables present on this site with the columns we expect. Once per request.
 *
 * @return array<string,array<string,mixed>>
 */
function wpoptimizing_plugin_log_tables_present() {
	static $present = null;
	if ( null !== $present ) {
		return $present;
	}
	global $wpdb;
	$present = array();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema probes; identifiers validated in wpoptimizing_plugin_log_table_valid().
	foreach ( wpoptimizing_plugin_log_tables() as $key => $def ) {
		$table = wpoptimizing_plugin_log_table_name( $def );
		if ( '' === $table || $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			continue;
		}
		$cols = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
		if ( ! in_array( strtolower( $def['id'] ), $cols, true ) || ! in_array( strtolower( $def['date'] ), $cols, true ) ) {
			continue;
		}
		if ( isset( $def['child'] ) ) {
			$child = wpoptimizing_plugin_log_table_name( $def, 'child' );
			$ccols = $child === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $child ) ) )
				? array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $child ) ) )
				: array();
			// Without its child table the rows would leave orphans behind: skip it.
			if ( ! in_array( strtolower( $def['child'][1] ), $ccols, true ) ) {
				continue;
			}
		}
		$present[ $key ] = $def;
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return $present;
}

/**
 * The cut-off value for a definition: rows older than this go.
 *
 * @param array $def  Definition.
 * @param int   $days Days to keep.
 * @param int   $now  Current time (Unix).
 * @return int|string
 */
function wpoptimizing_plugin_log_cutoff( array $def, $days, $now = 0 ) {
	$ts = ( $now > 0 ? (int) $now : time() ) - max( 1, (int) $days ) * DAY_IN_SECONDS;
	return 'unix' === $def['date_type'] ? $ts : gmdate( 'Y-m-d H:i:s', $ts );
}

/**
 * Rows older than the retention, per table.
 *
 * @param int $days Days to keep.
 * @return array<string,int>
 */
function wpoptimizing_plugin_logs_count( $days ) {
	global $wpdb;
	$out = array();
	foreach ( wpoptimizing_plugin_log_tables_present() as $key => $def ) {
		$table = wpoptimizing_plugin_log_table_name( $def );
		$cut   = wpoptimizing_plugin_log_cutoff( $def, $days );
		$ph    = 'unix' === $def['date_type'] ? '%d' : '%s';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Identifiers validated; the value is prepared.
		$out[ $key ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE %i < {$ph}", $table, $def['date'], $cut ) );
	}
	return $out;
}

/**
 * Delete the rows older than the retention, 1,000 at a time, children first.
 *
 * @param int      $days        Days to keep.
 * @param callable $should_stop Time budget: true = stop now.
 * @return array<string,int> Rows deleted per table (children not counted).
 */
function wpoptimizing_plugin_logs_purge( $days, callable $should_stop ) {
	global $wpdb;
	$out = array();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Identifiers validated in wpoptimizing_plugin_log_table_valid(); values prepared or absint-only.
	foreach ( wpoptimizing_plugin_log_tables_present() as $key => $def ) {
		$table = wpoptimizing_plugin_log_table_name( $def );
		$child = isset( $def['child'] ) ? wpoptimizing_plugin_log_table_name( $def, 'child' ) : '';
		$cut   = wpoptimizing_plugin_log_cutoff( $def, $days );
		$ph    = 'unix' === $def['date_type'] ? '%d' : '%s';
		$out[ $key ] = 0;
		while ( ! $should_stop() ) {
			$ids = array_values( array_filter( array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT %i FROM %i WHERE %i < {$ph} LIMIT 1000", $def['id'], $table, $def['date'], $cut ) ) ) ) );
			if ( ! $ids ) {
				break;
			}
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			if ( '' !== $child && false === $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE %i IN ({$in})", array_merge( array( $child, $def['child'][1] ), $ids ) ) ) ) {
				break;
			}
			$done = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE %i IN ({$in})", array_merge( array( $table, $def['id'] ), $ids ) ) );
			if ( ! $done ) {
				break;
			}
			$out[ $key ] += (int) $done;
		}
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	return $out;
}
