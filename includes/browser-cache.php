<?php
/**
 * Browser cache + compression (.htaccess) — Fase 2.
 *
 * Adds a managed block to the site's .htaccess with mod_expires (far-future
 * Cache-Control/Expires for static assets), mod_deflate (GZIP compression) and
 * mod_headers (public Cache-Control). This is what makes a returning visitor's
 * browser reuse CSS/JS/images/fonts instead of re-downloading them, and serve
 * everything compressed — a big, safe win that complements the page cache.
 *
 * Apache/LiteSpeed only (Nginx ignores .htaccess; the rules are shown for manual
 * copy there). The block is written with WordPress' own insert_with_markers(), so
 * it only ever touches OUR marker and never a third-party plugin's rules. The
 * rule builder is pure and unit-tested; apply/remove/status wrap the filesystem.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/htaccess-block.php';

/**
 * Marker name for our managed .htaccess block.
 *
 * @return string
 */
function wpoptimizing_browser_cache_marker() {
	return 'WPOptimizing Browser Cache';
}

/**
 * Build the .htaccess rule lines (array, no BEGIN/END markers — insert_with_markers
 * adds those). Pure and unit-tested. TTLs mirror the industry defaults (WP Rocket):
 * HTML not cached by the browser, CSS/JS a year, images/fonts four months, favicon
 * a week, feeds an hour.
 *
 * @return array<string>
 */
function wpoptimizing_browser_cache_rules() {
	return array(
		'<IfModule mod_deflate.c>',
		'  AddOutputFilterByType DEFLATE text/html text/plain text/css text/javascript application/javascript application/json application/xml application/rss+xml image/svg+xml application/font-woff application/font-woff2 font/woff font/woff2 application/vnd.ms-fontobject application/x-font-ttf',
		'  <IfModule mod_headers.c>',
		'    Header append Vary: Accept-Encoding',
		'  </IfModule>',
		'</IfModule>',
		'<IfModule mod_brotli.c>',
		'  AddOutputFilterByType BROTLI_COMPRESS text/html text/plain text/css text/javascript application/javascript application/json application/xml image/svg+xml',
		'</IfModule>',
		'<IfModule mod_expires.c>',
		'  ExpiresActive On',
		'  ExpiresByType text/html "access plus 0 seconds"',
		'  ExpiresByType text/css "access plus 1 year"',
		'  ExpiresByType application/javascript "access plus 1 year"',
		'  ExpiresByType text/javascript "access plus 1 year"',
		'  ExpiresByType image/jpeg "access plus 4 months"',
		'  ExpiresByType image/png "access plus 4 months"',
		'  ExpiresByType image/gif "access plus 4 months"',
		'  ExpiresByType image/webp "access plus 4 months"',
		'  ExpiresByType image/avif "access plus 4 months"',
		'  ExpiresByType image/svg+xml "access plus 4 months"',
		'  ExpiresByType image/x-icon "access plus 1 week"',
		'  ExpiresByType font/woff "access plus 4 months"',
		'  ExpiresByType font/woff2 "access plus 4 months"',
		'  ExpiresByType application/font-woff "access plus 4 months"',
		// Legacy names many servers still send: Avada's awb-icons.woff arrives as font/x-woff,
		// and without its own line it got no max-age at all (PSI, artprojectgroup.es, 12/11/2026).
		'  ExpiresByType font/x-woff "access plus 4 months"',
		'  ExpiresByType application/x-font-woff "access plus 4 months"',
		'  ExpiresByType font/ttf "access plus 4 months"',
		'  ExpiresByType font/otf "access plus 4 months"',
		'  ExpiresByType application/x-font-ttf "access plus 4 months"',
		'  ExpiresByType application/vnd.ms-fontobject "access plus 1 month"',
		'  ExpiresByType application/rss+xml "access plus 1 hour"',
		'</IfModule>',
		'<IfModule mod_headers.c>',
		'  <FilesMatch "\.(css|js|woff2?|ttf|otf|eot|svg|jpe?g|png|gif|webp|avif|ico)$">',
		'    Header append Cache-Control "public"',
		'    Header unset Pragma',
		'  </FilesMatch>',
		'</IfModule>',
	);
}

/**
 * Absolute path to the site's .htaccess (home path).
 *
 * @return string
 */
function wpoptimizing_browser_cache_htaccess_path() {
	if ( ! function_exists( 'get_home_path' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	return get_home_path() . '.htaccess';
}

/**
 * Is the server Apache/LiteSpeed (so .htaccess is honoured)?
 *
 * @return bool
 */
function wpoptimizing_browser_cache_supported() {
	$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
	if ( '' === $server ) {
		return true; // Unknown (e.g. CLI): allow; writing the block is harmless on Nginx.
	}
	return ( false !== strpos( $server, 'apache' ) || false !== strpos( $server, 'litespeed' ) );
}

/**
 * Write (or remove) our managed .htaccess block. Enabling uses WordPress'
 * insert_with_markers (only touches our marker); disabling strips the whole block
 * (markers included) and writes atomically.
 *
 * @param bool $enable True to write the rules, false to remove the block.
 * @return array { ok:bool, code:string, owner?:string } code: done|notwritable|writefail|foreign|nobackup.
 */
function wpoptimizing_browser_cache_apply( $enable ) {
	// Refuse to ADD a second block when another plugin already manages browser caching. Each
	// plugin's block has its own markers so both survive the write, and then the same file
	// types get two sets of Expires/Cache-Control headers with the last one silently winning —
	// nobody can tell from the UI which TTL is in effect. Checked here, at the write, and not
	// only in the screen that offers the button: removal is always allowed, so a site that
	// installs a competitor afterwards can still take our block out.
	$owner = $enable ? wpoptimizing_compat_owner( 'browser_cache' ) : '';
	if ( '' !== $owner ) {
		return array(
			'ok'    => false,
			'code'  => 'foreign',
			'owner' => $owner,
		);
	}
	$code = wpoptimizing_htaccess_block_apply(
		wpoptimizing_browser_cache_htaccess_path(),
		wpoptimizing_browser_cache_marker(),
		$enable ? wpoptimizing_browser_cache_rules() : null
	);
	return array(
		'ok'   => 'done' === $code,
		'code' => $code,
	);
}

/**
 * Is our managed block currently present in the .htaccess?
 *
 * @return bool
 */
function wpoptimizing_browser_cache_active() {
	return wpoptimizing_htaccess_block_present( wpoptimizing_browser_cache_htaccess_path(), wpoptimizing_browser_cache_marker() );
}

/**
 * Status snapshot for the admin UI.
 *
 * @return array
 */
function wpoptimizing_browser_cache_status() {
	$path = wpoptimizing_browser_cache_htaccess_path();
	return array(
		'active'    => wpoptimizing_browser_cache_active(),
		'supported' => wpoptimizing_browser_cache_supported(),
		'path'      => $path,
		'writable'  => file_exists( $path ) ? wp_is_writable( $path ) : wp_is_writable( dirname( $path ) ),
	);
}
