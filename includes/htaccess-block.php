<?php
/**
 * One writer for every .htaccess block the plugin manages.
 *
 * Browser cache (site root), next-gen image serving and the media-audit protection (both in
 * the uploads folder) each wrote their own block with the same sequence: writability check,
 * "nothing to remove" short-cut, backup-first, insert_with_markers() to add, strip + atomic
 * rename to remove. Three copies of a sequence that edits .htaccess drift apart, and a slip
 * in any of them takes the site down, so they share this one.
 *
 * Only our markers are ever touched: rules other plugins keep in the same file survive.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/storage/atomic-write.php';

/**
 * Remove a whole managed block (markers included) from .htaccess contents. Pure.
 *
 * insert_with_markers() with an empty array leaves the empty BEGIN/END markers behind, so
 * removal needs a real strip.
 *
 * @param string $contents   File contents.
 * @param string $marker     Marker name (without "# BEGIN ").
 * @param bool   $trim_start Drop the blank lines left at the top (files that may be ours alone).
 * @return string
 */
function wpoptimizing_htaccess_block_strip( $contents, $marker, $trim_start = false ) {
	$begin = preg_quote( '# BEGIN ' . $marker, '/' );
	$end   = preg_quote( '# END ' . $marker, '/' );
	$out   = preg_replace( '/\n*' . $begin . '.*?' . $end . '[^\n]*\n?/s', "\n", (string) $contents );
	if ( null === $out ) {
		return (string) $contents;
	}
	return $trim_start ? ltrim( $out, "\n" ) : $out;
}

/**
 * Whether a file carries the block.
 *
 * @param string $path   File path.
 * @param string $marker Marker name.
 * @return bool
 */
function wpoptimizing_htaccess_block_present( $path, $marker ) {
	if ( '' === (string) $path || ! is_readable( $path ) ) {
		return false;
	}
	$contents = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads .htaccess to report our block state; not a plugin-dir asset.
	return false !== strpos( $contents, '# BEGIN ' . $marker );
}

/**
 * Write or remove a managed block.
 *
 * @param string     $path       File path.
 * @param string     $marker     Marker name.
 * @param array|null $rules      Lines to write; null removes the block.
 * @param bool       $own_file   The file may exist only for this block (uploads): removal trims the
 *                               blank lines it leaves and deletes the file when nothing else is left.
 *                               Never for the site-root .htaccess.
 * @return string done|notwritable|writefail|nobackup
 */
function wpoptimizing_htaccess_block_apply( $path, $marker, $rules, $own_file = false ) {
	$enable = is_array( $rules );
	if ( file_exists( $path ) ? ! wp_is_writable( $path ) : ! wp_is_writable( dirname( $path ) ) ) {
		return 'notwritable';
	}

	// Removing a block that is not there changes nothing, and needs no backup.
	$current = file_exists( $path ) ? (string) file_get_contents( $path ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Editing .htaccess; not a plugin-dir asset.
	if ( ! $enable && ( null === $current || wpoptimizing_htaccess_block_strip( $current, $marker, $own_file ) === $current ) ) {
		return 'done';
	}

	// Backup-first: the file as it is now goes into the Backups tab; without it nothing is written.
	if ( function_exists( 'wpoptimizing_load_lib' ) ) {
		wpoptimizing_load_lib( 'includes/cleanup/backup-store.php' );
	}
	if ( ! function_exists( 'wpoptimizing_backup_file_first' ) || ! wpoptimizing_backup_file_first( $path, 'htaccess' ) ) {
		return 'nobackup';
	}

	if ( $enable ) {
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		return insert_with_markers( $path, $marker, $rules ) ? 'done' : 'writefail';
	}

	$new = wpoptimizing_htaccess_block_strip( (string) $current, $marker, $own_file );

	// Only our block was in it (the file was created for it): leave no empty .htaccess behind.
	if ( $own_file && '' === trim( $new ) ) {
		wp_delete_file( $path );
		return file_exists( $path ) ? 'writefail' : 'done';
	}

	// Unique per attempt: a fixed temp name is shared by every concurrent writer of this
	// destination, and two admins saving at the same second would publish half a file over
	// .htaccess, which does not degrade the site — it stops it.
	$tmp = wpoptimizing_atomic_tmp_path( $path );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- Rewriting .htaccess without our block, via a temp file; not a plugin-dir asset.
	if ( false === file_put_contents( $tmp, $new, LOCK_EX ) ) {
		return 'writefail';
	}
	if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
		wp_delete_file( $tmp );
		return 'writefail';
	}
	return 'done';
}
