<?php
/**
 * Back/forward cache check: why the browser cannot keep the home page in memory when the
 * visitor goes back to it. A page in the back/forward cache comes back instantly, with no
 * request at all; one that is not reloads from scratch. Lighthouse only says «failed»; this
 * says what blocks it and which plugin or theme it comes from.
 *
 * What is looked for, the blockers Chrome reports that a site can fix:
 * - «Cache-Control: no-store» on the page (MainResourceHasCacheControlNoStore);
 * - an «unload» listener in the page or in any script of this site it loads (UnloadHandler);
 * - a WebSocket opened by a script (WebSocket; Chrome closes some, not all).
 *
 * The scripts of this site are read from the disk, not downloaded: one request for the page,
 * none per file.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

const WPOPTIMIZING_BFCACHE_OPTION = 'wpoptimizing_bfcache_report';

/**
 * What blocks the back/forward cache in the response headers. Pure.
 *
 * @param array<string,string|string[]> $headers Response headers (any case).
 * @return string[] Codes: 'no-store'.
 */
function wpoptimizing_bfcache_header_findings( array $headers ) {
	$out = array();
	foreach ( $headers as $name => $value ) {
		if ( 'cache-control' !== strtolower( (string) $name ) ) {
			continue;
		}
		foreach ( (array) $value as $v ) {
			if ( preg_match( '/(^|[\s,])no-store([\s,;]|$)/i', (string) $v ) ) {
				$out[] = 'no-store';
				break 2;
			}
		}
	}
	return $out;
}

/**
 * What blocks it in a piece of JavaScript (or the HTML of a page). Pure.
 *
 * Only the ways of registering a handler count: the word «unload» on its own is in jQuery's
 * list of event names and in many strings that register nothing.
 *
 * @param string $code JavaScript or HTML.
 * @return string[] Codes: 'unload', 'websocket'.
 */
function wpoptimizing_bfcache_code_findings( $code ) {
	$code = (string) $code;
	$out  = array();
	$unload = array(
		'/addEventListener\s*\(\s*["\'`]unload["\'`]/i',
		'/\bonunload\s*=/i',
		'/\.(?:on|bind|one)\s*\(\s*["\'`]unload["\'`]/i',
		'/\$\s*\(\s*window\s*\)\s*\.unload\s*\(/i',
	);
	foreach ( $unload as $re ) {
		if ( ! preg_match_all( $re, $code, $m, PREG_OFFSET_CAPTURE ) ) {
			continue;
		}
		foreach ( $m[0] as $hit ) {
			// jQuery 3 (Sizzle) adds one only on Internet Explorer and the old Edge, and only
			// inside a frame: `r.msMatchesSelector && … t.top !== t && t.addEventListener(
			// "unload", …)`. No current browser runs it, and every WordPress site loads it, so it
			// was shown on all of them as a blocker (artprojectgroup.es, 07/12/2026).
			$before = substr( $code, max( 0, $hit[1] - 160 ), min( 160, $hit[1] ) );
			if ( false !== strpos( $before, 'msMatchesSelector' ) && preg_match( '/\.top\s*!==?\s*\w+\s*&&\s*\w+\.?$/', $before ) ) {
				continue;
			}
			$out[] = 'unload';
			break 2;
		}
	}
	if ( preg_match( '/\bnew\s+WebSocket\s*\(/', $code ) ) {
		$out[] = 'websocket';
	}
	return $out;
}

/**
 * The script URLs of a page that live on this site, in order, without repeats. Pure.
 *
 * @param string $html Page HTML.
 * @param string $host This site's host.
 * @param int    $max  At most this many.
 * @return string[]
 */
function wpoptimizing_bfcache_local_scripts( $html, $host, $max = 60 ) {
	$out = array();
	if ( ! preg_match_all( '/<script\b[^>]*\ssrc\s*=\s*(["\'])([^"\']+)\1/i', (string) $html, $m ) ) {
		return $out;
	}
	foreach ( $m[2] as $src ) {
		$src = html_entity_decode( (string) $src, ENT_QUOTES );
		if ( 0 === strpos( $src, '//' ) ) {
			$src = 'https:' . $src;
		}
		$h = strtolower( (string) wp_parse_url( $src, PHP_URL_HOST ) );
		if ( '' !== $h && strtolower( (string) $host ) !== $h ) {
			continue;
		}
		if ( ! in_array( $src, $out, true ) ) {
			$out[] = $src;
		}
		if ( count( $out ) >= $max ) {
			break;
		}
	}
	return $out;
}

/**
 * Who a script belongs to, from its path: [ type, slug ] with type plugin, theme, core or other.
 * Pure.
 *
 * @param string $url Script URL.
 * @return array{0:string,1:string}
 */
function wpoptimizing_bfcache_owner( $url ) {
	$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
	if ( preg_match( '#/(?:mu-)?plugins/([^/]+)/#', $path, $m ) ) {
		return array( 'plugin', $m[1] );
	}
	if ( preg_match( '#/themes/([^/]+)/#', $path, $m ) ) {
		return array( 'theme', $m[1] );
	}
	if ( preg_match( '#/wp-includes/#', $path ) ) {
		return array( 'core', 'WordPress' );
	}
	return array( 'other', '' );
}

/**
 * The file on disk behind a script URL of this site, or '' (outside WordPress, generated…).
 *
 * @param string $url Script URL.
 * @return string
 */
function wpoptimizing_bfcache_local_file( $url ) {
	$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
	$base = (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH );
	if ( '' === $path || '.js' !== strtolower( substr( $path, -3 ) ) || false !== strpos( $path, '..' ) ) {
		return '';
	}
	$rel  = 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : ltrim( $path, '/' );
	$file = wp_normalize_path( ABSPATH . rawurldecode( $rel ) );
	$root = wp_normalize_path( ABSPATH );
	return ( 0 === strpos( $file, $root ) && is_file( $file ) && is_readable( $file ) ) ? $file : '';
}

/**
 * Check the home page now and keep the report.
 *
 * @return array{ts:int,url:string,error:string,findings:array<int,array<string,string>>,scripts:int}
 */
function wpoptimizing_bfcache_run() {
	$url    = home_url( '/' );
	$report = array(
		'ts'       => time(),
		'url'      => $url,
		'error'    => '',
		'findings' => array(),
		'scripts'  => 0,
	);
	$args   = array(
		'timeout'     => 20,
		'redirection' => 3,
		'sslverify'   => false,
		'headers'     => array( 'Accept' => 'text/html' ),
	);
	$res    = function_exists( 'wpoptimizing_loopback_get' ) ? wpoptimizing_loopback_get( $url, $args ) : wp_remote_get( $url, $args );
	if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
		$report['error'] = is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . (int) wp_remote_retrieve_response_code( $res );
		update_option( WPOPTIMIZING_BFCACHE_OPTION, $report, false );
		return $report;
	}
	$headers = wp_remote_retrieve_headers( $res );
	$headers = is_object( $headers ) && method_exists( $headers, 'getAll' ) ? $headers->getAll() : (array) $headers;
	foreach ( wpoptimizing_bfcache_header_findings( $headers ) as $code ) {
		$report['findings'][] = array(
			'code'  => $code,
			'where' => 'header',
			'type'  => '',
			'slug'  => '',
		);
	}
	$html = (string) wp_remote_retrieve_body( $res );
	// The page itself, without its external scripts: inline handlers and <body onunload>.
	foreach ( wpoptimizing_bfcache_code_findings( (string) preg_replace( '/<script\b[^>]*\ssrc\s*=[^>]*>\s*<\/script>/i', '', $html ) ) as $code ) {
		$report['findings'][] = array(
			'code'  => $code,
			'where' => 'inline',
			'type'  => '',
			'slug'  => '',
		);
	}
	foreach ( wpoptimizing_bfcache_local_scripts( $html, (string) wp_parse_url( $url, PHP_URL_HOST ) ) as $src ) {
		$file = wpoptimizing_bfcache_local_file( $src );
		if ( '' === $file || filesize( $file ) > 3 * MB_IN_BYTES ) {
			continue;
		}
		++$report['scripts'];
		$codes = wpoptimizing_bfcache_code_findings( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file of this site.
		if ( ! $codes ) {
			continue;
		}
		list( $type, $slug ) = wpoptimizing_bfcache_owner( $src );
		foreach ( $codes as $code ) {
			$report['findings'][] = array(
				'code'  => $code,
				'where' => (string) strtok( $src, '?' ),
				'type'  => $type,
				'slug'  => $slug,
			);
		}
	}
	update_option( WPOPTIMIZING_BFCACHE_OPTION, $report, false );
	return $report;
}

/**
 * «Check now» from the Performance tab.
 *
 * @return void
 */
function wpoptimizing_bfcache_check_action() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to do this.', 'wpoptimizing' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'wpoptimizing_bfcache_check' );
	wpoptimizing_bfcache_run();
	wp_safe_redirect(
		add_query_arg(
			array(
				'page' => 'wpoptimizing',
				'tab'  => 'performance',
				'psec' => 'bfcache',
			),
			admin_url( 'admin.php' )
		)
	);
	exit;
}
add_action( 'admin_post_wpoptimizing_bfcache_check', 'wpoptimizing_bfcache_check_action' );
