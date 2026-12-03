<?php
/**
 * Entries too big for one request, backed up and deleted in the background.
 *
 * A meta key or an Action Scheduler hook with hundreds of thousands of rows, or an orphaned table
 * of gigabytes, used to be refused with "your hosting provider can do it": the backup read them
 * whole into memory and the delete was one statement. Here each one is copied a slice at a time
 * from a cursor (its primary key), in the same backup format as any other delete, so Restore and
 * Undo work on it as usual, and only then deleted, also a slice at a time, and only up to the last
 * row the backup holds.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Background deletes of large entries.
 */
trait WPOptimizing_Big_Delete_Trait {

	/**
	 * Rows read per slice of the backup.
	 *
	 * @return int
	 */
	protected function big_delete_chunk() {
		/**
		 * Rows a background delete copies to the backup per slice.
		 *
		 * @since 0.1.0
		 * @param int $rows Default 2000.
		 */
		return max( 1, (int) apply_filters( 'wpoptimizing_big_delete_chunk', 2000 ) );
	}

	/**
	 * Entries waiting for the background delete, in order.
	 *
	 * @return string[]
	 */
	protected function big_delete_queue() {
		return array_values( array_map( 'strval', (array) get_option( 'wpoptimizing_big_delete_queue', array() ) ) );
	}

	/**
	 * Hand entries too big for this request to the background delete.
	 *
	 * @param string[] $entries "type::value" entries the gate already allowed.
	 * @return bool Whether they are queued (false where the job piece is not loaded).
	 */
	protected function queue_big_deletes( array $entries ) {
		if ( empty( $entries ) || ! class_exists( 'WPOPT_Background_Job' ) || ! WPOPT_Background_Job::has_type( 'big_delete' ) ) {
			return false;
		}
		$job    = WPOPT_Background_Job::get( 'big_delete' );
		$active = WPOPT_Background_Job::is_active( $job );
		// A finished run leaves its queue behind only until the next one starts.
		$queue = $active ? $this->big_delete_queue() : array();
		$queue = array_values( array_unique( array_merge( $queue, array_map( 'strval', $entries ) ) ) );
		update_option( 'wpoptimizing_big_delete_queue', $queue, false );
		if ( $active ) {
			return true;
		}
		$job = WPOPT_Background_Job::launch( 'big_delete', $this->big_delete_fresh_job() );
		return ! is_wp_error( $job );
	}

	/**
	 * Data of a new background delete run.
	 *
	 * @return array
	 */
	protected function big_delete_fresh_job() {
		return array(
			'op'      => $this->new_backup_op_key(),
			'i'       => 0,
			'stage'   => 'backup',
			'last'    => 0,
			'off'     => 0,
			'pk'      => '',
			'sql_at'  => -1,
			'schema'  => 0,
			'chunk'   => $this->big_delete_chunk(),
			'deleted' => array(),
			'kept'    => array(),
			'total'   => count( $this->big_delete_queue() ),
			'label'   => __( 'Backing up and deleting large entries', 'wpoptimizing' ),
		);
	}

	/**
	 * One slice of the background delete: from the queue's cursor until the time is up.
	 *
	 * @param array $job   Job (updated).
	 * @param float $until Stop at this microtime.
	 * @return bool Whether the queue is done.
	 */
	public function big_delete_slice( array &$job, $until ) {
		$this->backup_op_key = (string) $job['op'];
		$queue               = $this->big_delete_queue();
		$check               = microtime( true );
		$n_queue             = count( $queue );
		while ( (int) $job['i'] < $n_queue ) {
			if ( microtime( true ) >= $until || WPOPT_Background_Job::should_yield( $job, $check ) ) {
				return false;
			}
			$entry = (string) $queue[ (int) $job['i'] ];
			WPOPT_Background_Job::mark_current( $job, (int) $job['i'] . '|' . $job['stage'] . '|' . (int) $job['chunk'] );
			$verdict = $this->big_delete_advance( $entry, $job );
			WPOPT_Background_Job::clear_current( $job );
			if ( '' !== $verdict ) {
				$this->big_delete_settle( $entry, $verdict, $job );
			}
			$job['pos']   = (int) $job['i'];
			$job['total'] = $n_queue;
			if ( WPOPT_Background_Job::stop_requested( $job ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * An entry is over: record what happened to it and move to the next one.
	 *
	 * @param string $entry   Entry.
	 * @param string $verdict deleted|kept.
	 * @param array  $job     Job (updated).
	 * @return void
	 */
	protected function big_delete_settle( $entry, $verdict, array &$job ) {
		[ $tipo, $valor ] = array_pad( explode( '::', $entry, 2 ), 2, '' );
		if ( 'deleted' === $verdict && $this->db_item_still_present( (string) $tipo, (string) $valor ) ) {
			// Rows written after the backup began are not in it, so they were not deleted.
			$verdict = 'kept';
		}
		if ( 'deleted' === $verdict ) {
			$job['deleted'][] = $entry;
			$this->prune_orphans_db_csv( array( $entry ) );
		} else {
			$job['kept'][] = $entry;
		}
		if ( function_exists( 'wpoptimizing_audit_log' ) ) {
			wpoptimizing_audit_log(
				'delete_bd_large',
				array(
					'item'   => $entry,
					'result' => $verdict,
				)
			);
		}
		++$job['i'];
		$job['stage']  = 'backup';
		$job['last']   = 0;
		$job['off']    = 0;
		$job['pk']     = '';
		$job['sql_at'] = -1;
		$job['schema'] = 0;
		$job['chunk']  = $this->big_delete_chunk();
	}

	/**
	 * One step of one entry: a slice of its backup, or of its delete.
	 *
	 * @param string $entry Entry "type::value".
	 * @param array  $job   Job (updated).
	 * @return string '' while there is more to do; deleted|kept when the entry is over.
	 */
	protected function big_delete_advance( $entry, array &$job ) {
		global $wpdb;
		[ $tipo, $valor ] = array_pad( explode( '::', $entry, 2 ), 2, '' );
		$tipo             = (string) $tipo;
		$valor            = (string) $valor;
		if ( '' === $valor ) {
			return 'kept';
		}
		if ( 0 === (int) $job['last'] && 0 === (int) $job['off'] && 'backup' === $job['stage'] ) {
			// Described up-front so even a partial copy is identifiable in the Backups tab.
			$this->record_backup_manifest( $this->backup_op_key, 'delete', array( $entry ) );
		}
		$meta = array(
			'post_meta' => array( $wpdb->postmeta, 'meta_id', 'meta_key' ),
			'user_meta' => array( $wpdb->usermeta, 'umeta_id', 'meta_key' ),
			'term_meta' => array( $wpdb->termmeta, 'meta_id', 'meta_key' ),
		);
		if ( isset( $meta[ $tipo ] ) ) {
			return $this->big_delete_rows( $tipo, $valor, $meta[ $tipo ][0], $meta[ $tipo ][1], $meta[ $tipo ][2], $job );
		}
		if ( 'action_scheduler' === $tipo ) {
			return $this->big_delete_rows( $tipo, $valor, $wpdb->prefix . 'actionscheduler_actions', 'action_id', 'hook', $job );
		}
		if ( 'table' === $tipo ) {
			return $this->big_delete_table( $valor, $job );
		}
		return 'kept';
	}

	/**
	 * Backup then delete of the rows of one key (a meta key, an Action Scheduler hook), by id.
	 *
	 * @param string $tipo   Entry type.
	 * @param string $valor  Key.
	 * @param string $table  Table.
	 * @param string $id_col Primary key column.
	 * @param string $by_col Column the key is in.
	 * @param array  $job    Job (updated).
	 * @return string '' or deleted|kept.
	 */
	protected function big_delete_rows( $tipo, $valor, $table, $id_col, $by_col, array &$job ) {
		global $wpdb;
		$t     = $this->quote_identifier( $table );
		$id    = $this->quote_identifier( $id_col );
		$by    = $this->quote_identifier( $by_col );
		$is_as = 'action_scheduler' === $tipo;
		if ( $is_as && (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return 'deleted';
		}
		if ( 'backup' === $job['stage'] ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$by} = %s AND {$id} > %d ORDER BY {$id} LIMIT %d", $valor, (int) $job['last'], (int) $job['chunk'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- core / AS table and columns, quoted.
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
				return 'kept'; // A read that failed: nothing of it is deleted.
			}
			$path = $this->backup_db_file_path( $tipo );
			foreach ( $rows as $row ) {
				$rec = $is_as
					? array(
						'ts'   => time(),
						'type' => 'as_action',
						'hook' => $valor,
						'row'  => $row,
					)
					: array(
						'ts'   => time(),
						'type' => $tipo,
						'row'  => $row,
					);
				if ( ! $this->append_jsonl( $path, $rec ) ) {
					return 'kept'; // Disk full or no permission: delete nothing.
				}
				$job['last'] = max( (int) $job['last'], (int) ( $row[ $id_col ] ?? 0 ) );
			}
			if ( count( $rows ) < (int) $job['chunk'] ) {
				$job['stage'] = 'delete';
			}
			return '';
		}

		// Delete, only up to the last row the backup holds.
		if ( $is_as ) {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT {$id} FROM {$t} WHERE {$by} = %s AND {$id} <= %d ORDER BY {$id} LIMIT 1000", $valor, (int) $job['last'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- AS table and columns, quoted.
			if ( empty( $ids ) ) {
				return 'deleted';
			}
			$in   = implode( ',', $ids ); // Integers only.
			$logs = $wpdb->prefix . 'actionscheduler_logs';
			if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs ) ) === $logs ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				// The logs are trace lines, not copied (as in every other Action Scheduler delete).
				if ( false === $wpdb->query( 'DELETE FROM ' . $this->quote_identifier( $logs ) . " WHERE action_id IN ({$in})" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- AS table, integer list.
					return 'kept';
				}
			}
			if ( false === $wpdb->query( "DELETE FROM {$t} WHERE {$id} IN ({$in})" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- AS table, integer list.
				return 'kept';
			}
			return count( $ids ) < 1000 ? 'deleted' : '';
		}
		$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE {$by} = %s AND {$id} <= %d LIMIT 5000", $valor, (int) $job['last'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, PluginCheck.Security.DirectDB.UnescapedDBParameter -- core meta table, quoted.
		if ( false === $n ) {
			return 'kept';
		}
		if ( (int) $n >= 5000 ) {
			return '';
		}
		// The meta cache of every object that had the key: one group, emptied once.
		$group = array(
			'post_meta' => 'post_meta',
			'user_meta' => 'user_meta',
			'term_meta' => 'term_meta',
		)[ $tipo ];
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( $group );
		} elseif ( wp_using_ext_object_cache() ) {
			wp_cache_flush();
		}
		return 'deleted';
	}

	/**
	 * Backup (schema, then rows by primary key or by position) and then DROP of one table.
	 *
	 * @param string $valor Table name without the prefix.
	 * @param array  $job   Job (updated).
	 * @return string '' or deleted|kept.
	 */
	protected function big_delete_table( $valor, array &$job ) {
		global $wpdb;
		$name = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $valor );
		if ( '' === $name ) {
			return 'kept';
		}
		$table = $wpdb->prefix . $name;
		// WordPress' own tables and another site's never go, whatever reached the queue.
		if ( wpoptimizing_db_table_is_protected( $table ) ) {
			return 'kept';
		}
		$q = $this->quote_identifier( $table );
		if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return 'deleted'; // Already gone.
		}
		$sql_path = WPOPT_BACKUP_DIR . '/db-table-' . $this->backup_group_key() . '.sql';

		if ( 'backup' === $job['stage'] ) {
			if ( ! $this->ensure_backup_dir() ) {
				return 'kept';
			}
			if ( empty( $job['schema'] ) ) {
				// First slice: the schema, and how to walk the rows.
				$create = $wpdb->get_row( 'SHOW CREATE TABLE ' . $q, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				if ( empty( $create['Create Table'] ) ) {
					return 'kept';
				}
				$ok = file_exists( $sql_path ) || $this->append_text( $sql_path, WPOPT_SQL_BACKUP_FORMAT . "\n" );
				if ( ! $ok || ! $this->append_text( $sql_path, "\n-- TABLE: {$table}\n" . $create['Create Table'] . ";\n" ) ) {
					return 'kept';
				}
				$job['pk']     = $this->big_delete_int_pk( $table );
				$job['schema'] = 1;
			}
			// Where this slice starts in the file: a slice PHP never finished is cut off here, so
			// its rows are not written twice (they are INSERTs).
			clearstatcache( true, $sql_path );
			$job['sql_at'] = (int) filesize( $sql_path );
			WPOPT_Background_Job::mark_current( $job, (string) $job['current'] );
			$chunk = min( (int) $job['chunk'], 1000 );
			if ( '' !== (string) $job['pk'] ) {
				$pk   = $this->quote_identifier( (string) $job['pk'] );
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$q} WHERE {$pk} > %d ORDER BY {$pk} LIMIT %d", (int) $job['last'], $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- quoted identifiers.
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$q} LIMIT %d OFFSET %d", $chunk, (int) $job['off'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- quoted identifier.
			}
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
				return 'kept';
			}
			foreach ( $rows as $row ) {
				if ( ! $this->append_text( $sql_path, wpoptimizing_backup_sql_insert( $table, (array) $row ) ) ) {
					return 'kept';
				}
				if ( '' !== (string) $job['pk'] ) {
					$job['last'] = max( (int) $job['last'], (int) ( $row[ $job['pk'] ] ?? 0 ) );
				}
			}
			$job['off'] += count( $rows );
			if ( count( $rows ) < $chunk ) {
				$job['stage'] = 'drop';
			}
			return '';
		}

		// Schema and every row are on disk: only now may the table go.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $q ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return 'deleted';
	}

	/**
	 * The table's primary key when it is one integer column (rows are then walked by it); '' when
	 * there is none or it is compound (walked by position).
	 *
	 * @param string $table Table.
	 * @return string
	 */
	protected function big_delete_int_pk( $table ) {
		global $wpdb;
		$keys = (array) $wpdb->get_results( 'SHOW KEYS FROM ' . $this->quote_identifier( $table ) . " WHERE Key_name = 'PRIMARY'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( 1 !== count( $keys ) || empty( $keys[0]['Column_name'] ) ) {
			return '';
		}
		$col  = (string) $keys[0]['Column_name'];
		$info = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $this->quote_identifier( $table ) . ' LIKE %s', $wpdb->esc_like( $col ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return ( is_array( $info ) && preg_match( '/int/i', (string) ( $info['Type'] ?? '' ) ) ) ? $col : '';
	}

	/**
	 * A slice died on an entry. With a large slice, the next one tries a tenth of the rows; at one
	 * row it still dies, so the entry is left as it is (in the list, with what the backup holds).
	 *
	 * @param array  $job  Job (updated).
	 * @param string $item "index|stage|chunk".
	 * @return void
	 */
	public function big_delete_poison( array &$job, $item ) {
		[ $i, $stage, $chunk ] = array_pad( explode( '|', (string) $item ), 3, '' );
		if ( (int) $i !== (int) $job['i'] ) {
			return;
		}
		$this->backup_op_key = (string) $job['op'];
		// A table slice cut short: its partial rows go, or the restore would insert them twice.
		$entry = (string) ( $this->big_delete_queue()[ (int) $job['i'] ] ?? '' );
		if ( 'backup' === $stage && 0 === strpos( $entry, 'table::' ) && (int) $job['sql_at'] >= 0 ) {
			$sql_path = WPOPT_BACKUP_DIR . '/db-table-' . $this->backup_group_key() . '.sql';
			$fh       = file_exists( $sql_path ) ? fopen( $sql_path, 'r+b' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( $fh ) {
				ftruncate( $fh, (int) $job['sql_at'] );
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
		if ( (int) $chunk > 1 ) {
			--$job['failed']; // Not this entry's fault yet: try smaller slices.
			$job['chunk'] = max( 1, intdiv( (int) $chunk, 10 ) );
			return;
		}
		$this->big_delete_settle( $entry, 'kept', $job );
	}

	/**
	 * End of a background delete run: what went, what stayed and why.
	 *
	 * @param array  $job Job.
	 * @param string $how done|stopped.
	 * @return void
	 */
	public function big_delete_close( array $job, $how ) {
		$queue   = $this->big_delete_queue();
		$rest    = array_slice( $queue, (int) $job['i'] );
		$deleted = count( (array) ( $job['deleted'] ?? array() ) );
		$kept    = count( (array) ( $job['kept'] ?? array() ) );
		if ( 'stopped' === $how ) {
			delete_option( 'wpoptimizing_big_delete_queue' );
			$msg  = __( 'The deletion of the large entries was stopped. What it had deleted is in the backup; the rest stays in the list.', 'wpoptimizing' );
			$type = 'warning';
		} else {
			$msg = sprintf(
				/* translators: %d: number of entries. */
				_n( '%d large entry was backed up and deleted.', '%d large entries were backed up and deleted.', $deleted, 'wpoptimizing' ),
				$deleted
			);
			$type = 'updated';
			if ( $kept > 0 ) {
				$msg .= ' ' . sprintf(
					/* translators: %d: number of entries. */
					_n( '%d could not be deleted and stays in the list.', '%d could not be deleted and stay in the list.', $kept, 'wpoptimizing' ),
					$kept
				);
				$type = 'warning';
			}
			if ( ! empty( $rest ) ) {
				// Queued after the last slice looked: they get a run of their own.
				update_option( 'wpoptimizing_big_delete_queue', array_values( $rest ), false );
				WPOPT_Background_Job::launch( 'big_delete', $this->big_delete_fresh_job() );
			} else {
				delete_option( 'wpoptimizing_big_delete_queue' );
			}
		}
		set_transient(
			'wpoptimizing_flash',
			array(
				'code' => 'wpoptimizing_delete',
				'msg'  => $msg,
				'type' => $type,
			),
			10 * MINUTE_IN_SECONDS
		);
		$this->prune_backups();
		if ( function_exists( 'wpoptimizing_flush_kpi_cache' ) ) {
			wpoptimizing_flush_kpi_cache();
		}
	}
}
