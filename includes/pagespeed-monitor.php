<?php
/**
 * PageSpeed monitor: the four Lighthouse scores of every kind of page, measured in the
 * background, kept as a history, and read back as «what fails, why, and which setting fixes
 * it». Also the watch that measures again after an optimization is switched on and warns when
 * the score got worse.
 *
 * Nothing is sent anywhere but Google's PageSpeed Insights API, and only the public URL of the
 * page, the device, the categories and the language (plus the user's own key, if any). The
 * parsers and the advice table are pure and unit-tested; the cron and HTTP parts are thin.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

const WPOPTIMIZING_PSI_MONITOR_OPTION   = 'wpoptimizing_psi_monitor';
const WPOPTIMIZING_PSI_MONITOR_SETTINGS = 'wpoptimizing_psi_monitor_settings';
const WPOPTIMIZING_PSI_MONITOR_TICK     = 'wpoptimizing_psi_monitor_tick';
const WPOPTIMIZING_PSI_MONITOR_SWEEP    = 'wpoptimizing_psi_monitor_sweep';

/**
 * The four categories a site is scored on. Accessibility is measured and explained, though
 * fixing it is the site's work, not the plugin's.
 *
 * @return string[]
 */
function wpoptimizing_psi_monitor_categories() {
	return array( 'performance', 'accessibility', 'best-practices', 'seo' );
}

/**
 * Monitor settings, with defaults.
 *
 * @return array{auto:bool,freq:string,watch:bool}
 */
function wpoptimizing_psi_monitor_settings() {
	$s = get_option( WPOPTIMIZING_PSI_MONITOR_SETTINGS, array() );
	$s = is_array( $s ) ? $s : array();
	return array(
		'auto'  => ! empty( $s['auto'] ),
		'freq'  => in_array( $s['freq'] ?? '', array( 'daily', 'weekly' ), true ) ? $s['freq'] : 'weekly',
		'watch' => ! isset( $s['watch'] ) || ! empty( $s['watch'] ),
	);
}

/**
 * Stored state: latest result and history per page and device, the queue, errors, watches.
 *
 * @return array
 */
function wpoptimizing_psi_monitor_state() {
	$st = get_option( WPOPTIMIZING_PSI_MONITOR_OPTION, array() );
	$st = is_array( $st ) ? $st : array();
	foreach ( array( 'latest', 'history', 'queue', 'errors', 'watches' ) as $k ) {
		if ( ! isset( $st[ $k ] ) || ! is_array( $st[ $k ] ) ) {
			$st[ $k ] = array();
		}
	}
	return $st;
}

/**
 * Save the state (not autoloaded: only the admin and cron read it).
 *
 * @param array $st State.
 * @return void
 */
function wpoptimizing_psi_monitor_save( array $st ) {
	update_option( WPOPTIMIZING_PSI_MONITOR_OPTION, $st, false );
}

/**
 * Drop the measurements waiting («Stop» in the background tasks). The results already taken stay.
 *
 * @since 0.1.0
 * @return void
 */
function wpoptimizing_psi_monitor_clear_queue() {
	$st          = wpoptimizing_psi_monitor_state();
	$st['queue'] = array();
	wpoptimizing_psi_monitor_save( $st );
	wp_clear_scheduled_hook( WPOPTIMIZING_PSI_MONITOR_TICK );
}

/**
 * Markdown links and code marks out of a Lighthouse description. Pure.
 *
 * @param string $text Description.
 * @return string
 */
function wpoptimizing_psi_plain( $text ) {
	// Also a link cut off at the end (a description trimmed to a length).
	$text = preg_replace( '/\[([^\]]+)\]\([^)]*(?:\)|$)/', '$1', (string) $text );
	return trim( str_replace( '`', '', (string) $text ) );
}

/**
 * Parse a PageSpeed response into what the monitor keeps. Pure (unit-tested with real
 * Lighthouse 13 responses).
 *
 * @param array $data Decoded PageSpeed JSON (or a bare Lighthouse result).
 * @return array{scores:array<string,?int>,metrics:array<string,float>,lcp_element:?array,failing:array<int,array>,version:string}
 */
function wpoptimizing_psi_parse_full( array $data ) {
	$lhr    = isset( $data['lighthouseResult'] ) && is_array( $data['lighthouseResult'] ) ? $data['lighthouseResult'] : $data;
	$cats   = isset( $lhr['categories'] ) && is_array( $lhr['categories'] ) ? $lhr['categories'] : array();
	$audits = isset( $lhr['audits'] ) && is_array( $lhr['audits'] ) ? $lhr['audits'] : array();
	$out    = array(
		'scores'      => array(),
		'metrics'     => array(),
		'lcp_element' => null,
		'failing'     => array(),
		'version'     => (string) ( $lhr['lighthouseVersion'] ?? '' ),
	);
	foreach ( wpoptimizing_psi_monitor_categories() as $cat ) {
		$score                 = $cats[ $cat ]['score'] ?? null;
		$out['scores'][ $cat ] = is_numeric( $score ) ? (int) round( (float) $score * 100 ) : null;
	}
	$metric_ids = array(
		'fcp' => 'first-contentful-paint',
		'lcp' => 'largest-contentful-paint',
		'tbt' => 'total-blocking-time',
		'cls' => 'cumulative-layout-shift',
		'si'  => 'speed-index',
	);
	foreach ( $metric_ids as $key => $id ) {
		if ( isset( $audits[ $id ]['numericValue'] ) && is_numeric( $audits[ $id ]['numericValue'] ) ) {
			$out['metrics'][ $key ] = round( (float) $audits[ $id ]['numericValue'], 'cls' === $key ? 3 : 0 );
		}
	}
	if ( function_exists( 'wpoptimizing_psi_parse' ) ) {
		$basic              = wpoptimizing_psi_parse( array( 'lighthouseResult' => $lhr ) );
		$out['lcp_element'] = $basic['lcp_element'] ?? null;
	}

	// What fails: every audit a category refers to that scored under 0.9 and is meant to be
	// scored. The metrics themselves are shown as metrics, not as findings.
	$seen = array();
	foreach ( $cats as $cat => $category ) {
		if ( ! in_array( $cat, wpoptimizing_psi_monitor_categories(), true ) ) {
			continue;
		}
		foreach ( (array) ( $category['auditRefs'] ?? array() ) as $ref ) {
			$id    = (string) ( $ref['id'] ?? '' );
			$group = (string) ( $ref['group'] ?? '' );
			// Metrics are shown as metrics; hidden ones (Time to Interactive…) are not scored at
			// all, except in accessibility, where a hidden check is still a barrier for someone.
			if ( '' === $id || 'metrics' === $group || ( 'hidden' === $group && 'accessibility' !== $cat ) || ! isset( $audits[ $id ] ) ) {
				continue;
			}
			$a    = $audits[ $id ];
			$mode = (string) ( $a['scoreDisplayMode'] ?? '' );
			if ( ! in_array( $mode, array( 'binary', 'numeric', 'metricSavings' ), true ) || ! is_numeric( $a['score'] ?? null ) || (float) $a['score'] >= 0.9 ) {
				continue;
			}
			if ( isset( $seen[ $id ] ) ) {
				$out['failing'][ $seen[ $id ] ]['categories'][] = $cat;
				continue;
			}
			$items = array();
			foreach ( array_slice( (array) ( $a['details']['items'] ?? array() ), 0, 5 ) as $it ) {
				if ( ! is_array( $it ) ) {
					continue;
				}
				$node = $it['node'] ?? ( $it['items'][0]['node'] ?? null );
				$row  = array(
					'label'    => is_array( $node ) ? substr( (string) ( $node['nodeLabel'] ?? '' ), 0, 120 ) : '',
					'selector' => is_array( $node ) ? substr( (string) ( $node['selector'] ?? '' ), 0, 200 ) : '',
					'snippet'  => is_array( $node ) ? substr( (string) ( $node['snippet'] ?? '' ), 0, 200 ) : '',
					'url'      => isset( $it['url'] ) && is_string( $it['url'] ) ? substr( $it['url'], 0, 300 ) : '',
					'bytes'    => isset( $it['wastedBytes'] ) && is_numeric( $it['wastedBytes'] ) ? (int) $it['wastedBytes'] : 0,
				);
				if ( '' !== $row['label'] . $row['selector'] . $row['url'] ) {
					$items[] = $row;
				}
			}
			$seen[ $id ]      = count( $out['failing'] );
			$out['failing'][] = array(
				'id'          => $id,
				'categories'  => array( $cat ),
				'title'       => (string) ( $a['title'] ?? $id ),
				'description' => substr( wpoptimizing_psi_plain( (string) ( $a['description'] ?? '' ) ), 0, 400 ),
				'display'     => (string) ( $a['displayValue'] ?? '' ),
				'score'       => round( (float) $a['score'], 2 ),
				'weight'      => (float) ( $ref['weight'] ?? 0 ),
				'items'       => $items,
			);
		}
	}
	return $out;
}

/**
 * Append a measurement to one page's history (newest first, at most 20). Pure.
 *
 * @param array $history History of one page and device.
 * @param array $result  Parsed result with ts.
 * @return array
 */
function wpoptimizing_psi_monitor_history_push( array $history, array $result ) {
	array_unshift(
		$history,
		array(
			'ts'      => (int) ( $result['ts'] ?? 0 ),
			'scores'  => (array) ( $result['scores'] ?? array() ),
			'metrics' => (array) ( $result['metrics'] ?? array() ),
		)
	);
	return array_slice( $history, 0, 20 );
}

/**
 * Who fixes a failing audit and how: the plugin (with the setting), the theme, the server,
 * a third party, the content, or the site's own markup (accessibility). Pure.
 *
 * @param string $id       Lighthouse audit id.
 * @param string $category Category it failed in.
 * @return array{who:string,fix:string,setting:string}
 */
function wpoptimizing_psi_audit_advice( $id, $category = '' ) {
	$plugin = static function ( $fix, $setting ) {
		return array(
			'who'     => 'plugin',
			'fix'     => $fix,
			'setting' => $setting,
		);
	};
	$other  = static function ( $who, $fix ) {
		return array(
			'who'     => $who,
			'fix'     => $fix,
			'setting' => '',
		);
	};
	switch ( (string) $id ) {
		case 'render-blocking-insight':
		case 'render-blocking-resources':
		case 'network-dependency-tree-insight':
		case 'critical-request-chains':
			return $plugin( __( 'Switch on critical CSS with asynchronous CSS, so the first paint does not wait for the full stylesheets.', 'wpoptimizing' ), 'critical' );
		case 'unused-css-rules':
			return $plugin( __( 'Switch on «Remove unused CSS»: each stylesheet is replaced by a copy with only the rules this kind of page uses, and the full ones load after the first interaction.', 'wpoptimizing' ), 'unused' );
		case 'unused-javascript':
		case 'legacy-javascript-insight':
		case 'legacy-javascript':
		case 'duplicated-javascript-insight':
			return $plugin( __( 'Stop the scripts this page does not need with Smart Assets, and delay the rest until the visitor interacts.', 'wpoptimizing' ), 'assets' );
		case 'total-blocking-time':
		case 'bootup-time':
		case 'mainthread-work-breakdown':
		case 'long-tasks':
		case 'third-parties-insight':
		case 'third-party-summary':
			return $plugin( __( 'Delay the scripts that are not needed for the first screen (sharing buttons, chats, analytics, widgets) until the visitor interacts.', 'wpoptimizing' ), 'delay' );
		case 'unminified-css':
		case 'unminified-javascript':
			return $plugin( __( 'Switch on CSS and JavaScript minification.', 'wpoptimizing' ), 'minify' );
		case 'image-delivery-insight':
		case 'uses-optimized-images':
		case 'modern-image-formats':
		case 'uses-responsive-images':
		case 'image-size-responsive':
			return $plugin( __( 'Compress the images and serve them as WebP or AVIF in the sizes each screen needs.', 'wpoptimizing' ), 'images' );
		case 'offscreen-images':
		case 'unsized-images':
		case 'lcp-discovery-insight':
		case 'prioritize-lcp-image':
		case 'font-display-insight':
		case 'font-display':
			return $plugin( __( 'Switch on image and font loading: the first image is fetched first, the rest when they come near, and fonts show text at once.', 'wpoptimizing' ), 'loading' );
		case 'cache-insight':
		case 'uses-long-cache-ttl':
		case 'uses-text-compression':
			return $plugin( __( 'Switch on the browser cache and compression, so returning visitors do not download the same files again.', 'wpoptimizing' ), 'browser' );
		case 'document-latency-insight':
		case 'server-response-time':
		case 'redirects':
			return $plugin( __( 'Switch on the page cache, so the page is served ready-made instead of being built on every visit.', 'wpoptimizing' ), 'pagecache' );
		case 'dom-size-insight':
		case 'dom-size':
			return $other( 'theme', __( 'The page has too many HTML elements for a phone: simplify the sections the page builder nests, or show fewer items per page.', 'wpoptimizing' ) );
		case 'forced-reflow-insight':
		case 'non-composited-animations':
		case 'cls-culprits-insight':
		case 'layout-shifts':
		case 'viewport-insight':
		case 'viewport':
			return $other( 'theme', __( 'It comes from how the theme or the page builder lays out or animates the page; their author, or a lighter setting in the builder, fixes it.', 'wpoptimizing' ) );
		case 'valid-source-maps':
			return $other( 'theme', __( 'Only helps developers debug minified code; it does not change the score. The author of the theme or plugin can ship source maps if you need them.', 'wpoptimizing' ) );
		case 'errors-in-console':
			return $other( 'theme', __( 'A script fails in the browser. If it appeared after delaying JavaScript, exclude that script there; otherwise tell the author of the theme or plugin it belongs to.', 'wpoptimizing' ) );
		case 'is-on-https':
		case 'redirects-http':
		case 'csp-xss':
		case 'has-hsts':
		case 'trusted-types-xss':
		case 'clickjacking-mitigation':
		case 'origin-isolation':
			return $other( 'server', __( 'A security header or HTTPS setting on the server: your host or a security plugin sets it.', 'wpoptimizing' ) );
		case 'third-party-cookies':
		case 'deprecations':
		case 'inspector-issues':
			return $other( 'third', __( 'It comes from a script the page loads (often a third-party service); its provider has to update it.', 'wpoptimizing' ) );
		case 'meta-description':
		case 'document-title':
		case 'link-text':
		case 'crawlable-anchors':
		case 'is-crawlable':
		case 'robots-txt':
		case 'hreflang':
		case 'canonical':
		case 'http-status-code':
		case 'structured-data':
			return $other( 'content', __( 'Fix it in the content or in your SEO plugin: titles, descriptions, link texts and indexing are set there.', 'wpoptimizing' ) );
	}
	if ( 'accessibility' === $category ) {
		return $other( 'a11y', wpoptimizing_psi_a11y_tip( $id ) );
	}
	return $other( 'unknown', '' );
}

/**
 * What to do about an accessibility finding, in plain words. Pure.
 *
 * @param string $id Audit id.
 * @return string '' when there is no specific tip (the screen shows Google's own explanation).
 */
function wpoptimizing_psi_a11y_tip( $id ) {
	$tips = array(
		'color-contrast'               => __( 'The text does not stand out enough from its background. Darken the text or lighten the background (at least 4.5:1 for normal text).', 'wpoptimizing' ),
		'image-alt'                    => __( 'Give these images an alternative text that says what they show; decorative ones get an empty alt.', 'wpoptimizing' ),
		'input-image-alt'              => __( 'Give these image buttons an alternative text that says what they do.', 'wpoptimizing' ),
		'label'                        => __( 'These form fields have no label: add a visible label, or at least an aria-label, to each one.', 'wpoptimizing' ),
		'select-name'                  => __( 'These drop-downs have no label: add one to each.', 'wpoptimizing' ),
		'button-name'                  => __( 'These buttons have no name a screen reader can read: add text inside them or an aria-label.', 'wpoptimizing' ),
		'link-name'                    => __( 'These links have no text a screen reader can read (often an icon alone): add text or an aria-label.', 'wpoptimizing' ),
		'label-content-name-mismatch'  => __( 'The aria-label of these buttons or links says something different from their visible text. Make the aria-label start with the visible text, or remove it.', 'wpoptimizing' ),
		'heading-order'                => __( 'The headings skip levels (an H4 right after an H2). Use the levels in order; change the size with the style, not the level.', 'wpoptimizing' ),
		'html-has-lang'                => __( 'The page does not declare its language. The theme should print the lang attribute on the html element.', 'wpoptimizing' ),
		'html-lang-valid'              => __( 'The language declared on the page is not a valid code. Check the site language in Settings, General.', 'wpoptimizing' ),
		'document-title'               => __( 'The page has no title. The theme or the SEO plugin should print one.', 'wpoptimizing' ),
		'frame-title'                  => __( 'These embedded frames (videos, maps) have no title: add a title attribute that says what they contain.', 'wpoptimizing' ),
		'list'                         => __( 'These lists contain something other than list items. Fix the HTML of the block or widget.', 'wpoptimizing' ),
		'listitem'                     => __( 'These list items are not inside a list. Fix the HTML of the block or widget.', 'wpoptimizing' ),
		'target-size'                  => __( 'These buttons or links are too small or too close together to tap with a finger. Give them at least 24×24 pixels and some space.', 'wpoptimizing' ),
		'meta-viewport'                => __( 'The page does not let visitors zoom in. Remove user-scalable=no and maximum-scale from the viewport tag of the theme.', 'wpoptimizing' ),
		'link-in-text-block'           => __( 'Links inside text are told apart only by colour. Underline them, or make the colour contrast more.', 'wpoptimizing' ),
		'identical-links-same-purpose' => __( 'Links with the same text lead to different places. Make their texts tell them apart.', 'wpoptimizing' ),
		'landmark-one-main'            => __( 'The page has no main landmark. The theme should wrap the content in a main element.', 'wpoptimizing' ),
		'skip-link'                    => __( 'The skip link is not focusable. The theme should point it at the main content.', 'wpoptimizing' ),
		'tabindex'                     => __( 'Some elements force their place in the keyboard order (tabindex greater than 0). Remove those tabindex values.', 'wpoptimizing' ),
		'duplicate-id-aria'            => __( 'Several elements share the same id, so the labels point at the wrong one. Make each id unique.', 'wpoptimizing' ),
		'aria-hidden-focus'            => __( 'Hidden elements can still be reached with the keyboard. Make them not focusable while hidden.', 'wpoptimizing' ),
		'aria-allowed-attr'            => __( 'These elements use ARIA attributes their role does not allow. Remove or correct them.', 'wpoptimizing' ),
		'aria-required-children'       => __( 'These ARIA roles are missing the children they require. Fix the markup of the widget.', 'wpoptimizing' ),
		'aria-required-parent'         => __( 'These ARIA roles are missing the parent they require. Fix the markup of the widget.', 'wpoptimizing' ),
		'aria-valid-attr-value'        => __( 'These ARIA attributes have invalid values. Correct them.', 'wpoptimizing' ),
		'aria-command-name'            => __( 'These buttons have no accessible name: add text or an aria-label.', 'wpoptimizing' ),
		'aria-toggle-field-name'       => __( 'These switches have no accessible name: add text or an aria-label.', 'wpoptimizing' ),
	);
	return $tips[ $id ] ?? '';
}

/**
 * Whether the setting that fixes an audit is not in this edition: in the free one, critical CSS,
 * Delay JavaScript and Smart Assets are Pro, and «What to improve» says so instead of linking to
 * a screen the site does not have.
 *
 * @param string $setting Key from wpoptimizing_psi_audit_advice().
 * @return bool
 */
function wpoptimizing_psi_setting_is_pro( $setting ) {
	$pro = array( 'critical', 'delay', 'assets', 'unused' );
	return in_array( (string) $setting, $pro, true );
}

/**
 * Where each setting lives in the plugin. Pure.
 *
 * @param string $setting Key from wpoptimizing_psi_audit_advice().
 * @return string Admin URL, '' when unknown.
 */
function wpoptimizing_psi_setting_url( $setting ) {
	$map = array(
		'critical'  => array(
			'tab'  => 'frontend',
			'fsec' => 'critical',
		),
		'unused'    => array(
			'tab'  => 'frontend',
			'fsec' => 'unused',
		),
		'assets'    => array( 'tab' => 'assets' ),
		'delay'     => array(
			'tab'  => 'frontend',
			'fsec' => 'delay',
		),
		'minify'    => array(
			'tab'  => 'frontend',
			'fsec' => 'assets',
		),
		'images'    => array(
			'tab'  => 'media',
			'msec' => 'imgset',
		),
		'loading'   => array(
			'tab'  => 'frontend',
			'fsec' => 'loading',
		),
		'browser'   => array(
			'tab'  => 'cache',
			'csec' => 'browser',
		),
		'pagecache' => array(
			'tab'  => 'cache',
			'csec' => 'page',
		),
	);
	if ( ! isset( $map[ $setting ] ) || wpoptimizing_psi_setting_is_pro( $setting ) ) {
		return '';
	}
	$url = admin_url( 'admin.php?' . http_build_query( array_merge( array( 'page' => 'wpoptimizing' ), $map[ $setting ] ), '', '&' ) );
	return 'loading' === $setting ? $url . '#wpopt-fp-images' : $url;
}

/**
 * Whether the setting that fixes a finding is already on, so «What to improve» does not ask for
 * what is done: on artprojectgroup.es it asked to switch on the browser cache, image loading,
 * critical CSS and unused CSS, all of them on (03/12/2026).
 *
 * @param string $setting Key from wpoptimizing_psi_audit_advice().
 * @return bool|null Null when it cannot be told (that piece is not loaded).
 */
function wpoptimizing_psi_setting_active( $setting ) {
	switch ( (string) $setting ) {
		case 'critical':
			return function_exists( 'wpoptimizing_ccss_state' ) ? ! empty( wpoptimizing_ccss_state()['applied'] ) : null;
		case 'unused':
			if ( ! function_exists( 'wpoptimizing_ucss_state' ) ) {
				return null;
			}
			$u = wpoptimizing_ucss_state();
			return ! empty( $u['enabled'] ) && empty( $u['test_mode'] );
		case 'assets':
			return function_exists( 'wpoptimizing_assets_get_rules' ) ? array() !== wpoptimizing_assets_get_rules() : null;
		case 'delay':
			if ( ! function_exists( 'wpoptimizing_delayjs_options' ) ) {
				return null;
			}
			$d = wpoptimizing_delayjs_options();
			return ! empty( $d['enabled'] ) && empty( $d['test_mode'] );
		case 'minify':
			if ( ! function_exists( 'wpoptimizing_assetmin_options' ) ) {
				return null;
			}
			$m = wpoptimizing_assetmin_options();
			return ( ! empty( $m['minify_css'] ) || ! empty( $m['minify_js'] ) ) && empty( $m['test_mode'] );
		case 'images':
			return function_exists( 'wpoptimizing_image_settings' ) ? ! empty( wpoptimizing_image_settings()['serve_nextgen'] ) : null;
		case 'loading':
			return function_exists( 'wpoptimizing_frontend_perf_settings' ) ? ! empty( wpoptimizing_frontend_perf_settings()['image_opt'] ) : null;
		case 'browser':
			return function_exists( 'wpoptimizing_browser_cache_active' ) ? wpoptimizing_browser_cache_active() : null;
		case 'pagecache':
			return function_exists( 'wpoptimizing_page_cache_is_active' ) ? (bool) wpoptimizing_page_cache_is_active() : null;
	}
	return null;
}

/**
 * Whether every file a finding points at comes from somewhere WordPress does not serve: another
 * domain, or Cloudflare's own /cdn-cgi/ scripts. Then no setting of the site fixes it. Pure.
 *
 * @param array  $finding A finding (wpoptimizing_psi_monitor_findings()).
 * @param string $home    The site's address.
 * @return bool False when it points at no file.
 */
function wpoptimizing_psi_finding_external( array $finding, $home ) {
	$host = strtolower( (string) wp_parse_url( (string) $home, PHP_URL_HOST ) );
	$urls = 0;
	foreach ( (array) ( $finding['items'] ?? array() ) as $it ) {
		$url = (string) ( $it['url'] ?? '' );
		if ( '' === $url ) {
			continue;
		}
		++$urls;
		$h = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( $h === $host && false === strpos( $url, '/cdn-cgi/' ) ) {
			return false;
		}
	}
	return $urls > 0;
}

/**
 * Google's «estimated savings» line, or '' when it promises nothing (0 KiB, 0 ms). Pure.
 *
 * @param string $display The audit's display value.
 * @return string
 */
function wpoptimizing_psi_display_value( $display ) {
	$display = (string) $display;
	return preg_match( '/(?<![\d.,])0[\s\x{00A0}\x{202F}]*(?:B|KiB|MiB|KB|ms|s)\b/u', $display ) ? '' : $display;
}

/**
 * The failing audits of every page measured, merged: one row per audit with the pages it fails
 * on, worst first (scored weight, then how many pages). Pure.
 *
 * @param array $latest Latest results, keyed by "page|device".
 * @return array<int,array>
 */
function wpoptimizing_psi_monitor_findings( array $latest ) {
	$rows = array();
	foreach ( $latest as $key => $res ) {
		foreach ( (array) ( $res['failing'] ?? array() ) as $f ) {
			$id = (string) ( $f['id'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			$ts = (int) ( $res['ts'] ?? 0 );
			if ( ! isset( $rows[ $id ] ) ) {
				$rows[ $id ]          = $f;
				$rows[ $id ]['pages'] = array();
				$rows[ $id ]['ts']    = $ts;
			} elseif ( $ts > (int) $rows[ $id ]['ts'] ) {
				// The words of the newest measurement: an older one may be in another language
				// (before the report followed the site's) or carry an outdated saving.
				foreach ( array( 'title', 'description', 'display', 'items' ) as $k ) {
					$rows[ $id ][ $k ] = $f[ $k ] ?? ( $rows[ $id ][ $k ] ?? null );
				}
				$rows[ $id ]['ts'] = $ts;
			}
			$rows[ $id ]['pages'][]    = (string) $key;
			$rows[ $id ]['weight']     = max( (float) $rows[ $id ]['weight'], (float) ( $f['weight'] ?? 0 ) );
			$rows[ $id ]['categories'] = array_values( array_unique( array_merge( (array) $rows[ $id ]['categories'], (array) ( $f['categories'] ?? array() ) ) ) );
		}
	}
	$rows = array_values( $rows );
	usort(
		$rows,
		static function ( $a, $b ) {
			return array( $b['weight'], count( $b['pages'] ) ) <=> array( $a['weight'], count( $a['pages'] ) );
		}
	);
	return $rows;
}


/**
 * The pages to measure: every kind of page the site has, or only the home page without a key
 * (the keyless quota is shared worldwide and runs out).
 *
 * @return array<string,string> Page key => URL.
 */
function wpoptimizing_psi_monitor_pages() {
	$pages = function_exists( 'wpoptimizing_psi_template_urls' ) ? wpoptimizing_psi_template_urls() : array( 'home' => home_url( '/' ) );
	if ( '' === wpoptimizing_psi_key() ) {
		$pages = array_slice( $pages, 0, 1, true );
	}
	/**
	 * The pages the PageSpeed monitor measures.
	 *
	 * @since 0.1.0
	 * @param array<string,string> $pages Page key => public URL.
	 */
	return (array) apply_filters( 'wpoptimizing_psi_monitor_pages', $pages );
}

/**
 * Queue a measurement of every page on both devices (or of $pages only).
 *
 * @param string     $reason    Why: sweep|manual|watch.
 * @param array|null $pages     Page key => URL, or null for all.
 * @param string     $watch     Watch id these results belong to.
 * @param int        $not_before Unix time before which they must not run.
 * @return int Items queued.
 */
function wpoptimizing_psi_monitor_enqueue( $reason = 'sweep', $pages = null, $watch = '', $not_before = 0 ) {
	$st    = wpoptimizing_psi_monitor_state();
	$pages = null === $pages ? wpoptimizing_psi_monitor_pages() : (array) $pages;
	$have  = array();
	foreach ( $st['queue'] as $item ) {
		$have[ $item['page'] . '|' . $item['device'] ] = true;
	}
	$n = 0;
	foreach ( $pages as $page => $url ) {
		foreach ( array( 'mobile', 'desktop' ) as $device ) {
			if ( isset( $have[ $page . '|' . $device ] ) && '' === $watch ) {
				continue; // Already waiting: the same measurement twice spends quota for nothing.
			}
			$st['queue'][] = array(
				'page'       => (string) $page,
				'url'        => esc_url_raw( (string) $url ),
				'device'     => $device,
				'reason'     => (string) $reason,
				'watch'      => (string) $watch,
				'attempts'   => 0,
				'not_before' => (int) $not_before,
			);
			++$n;
		}
	}
	wpoptimizing_psi_monitor_save( $st );
	wpoptimizing_psi_monitor_schedule_tick( max( time() + 5, (int) $not_before ) );
	return $n;
}

/**
 * One tick at a given time, unless one is already due before it.
 *
 * @param int $when Unix time.
 * @return void
 */
function wpoptimizing_psi_monitor_schedule_tick( $when ) {
	$next = wp_next_scheduled( WPOPTIMIZING_PSI_MONITOR_TICK );
	if ( $next && $next <= $when ) {
		return;
	}
	if ( $next ) {
		wp_clear_scheduled_hook( WPOPTIMIZING_PSI_MONITOR_TICK );
	}
	wp_schedule_single_event( (int) $when, WPOPTIMIZING_PSI_MONITOR_TICK );
}

/**
 * Cron: measure the first item that is due, then come back in a minute for the next. One at a
 * time and a minute apart, so a sweep never hammers Google's quota nor the server.
 *
 * @return void
 */
function wpoptimizing_psi_monitor_tick() {
	if ( get_transient( 'wpoptimizing_psi_monitor_lock' ) ) {
		wpoptimizing_psi_monitor_schedule_tick( time() + 120 );
		return;
	}
	set_transient( 'wpoptimizing_psi_monitor_lock', 1, 5 * MINUTE_IN_SECONDS );
	$st    = wpoptimizing_psi_monitor_state();
	$index = null;
	$later = 0;
	foreach ( $st['queue'] as $i => $item ) {
		if ( (int) ( $item['not_before'] ?? 0 ) <= time() ) {
			$index = $i;
			break;
		}
		$later = $later ? min( $later, (int) $item['not_before'] ) : (int) $item['not_before'];
	}
	if ( null === $index ) {
		delete_transient( 'wpoptimizing_psi_monitor_lock' );
		if ( $later ) {
			wpoptimizing_psi_monitor_schedule_tick( $later );
		}
		return;
	}
	$item = $st['queue'][ $index ];
	unset( $st['queue'][ $index ] );
	$st['queue'] = array_values( $st['queue'] );
	wpoptimizing_psi_monitor_save( $st ); // Taken off first: a fatal in the request must not loop.

	$body = wpoptimizing_psi_request( $item['url'], $item['device'], wpoptimizing_psi_monitor_categories() );
	$st   = wpoptimizing_psi_monitor_state();
	$key  = $item['page'] . '|' . $item['device'];
	if ( is_wp_error( $body ) ) {
		$data  = (array) $body->get_error_data();
		$retry = ! empty( $data['retry'] ) && (int) $item['attempts'] < 2;
		if ( $retry ) {
			++$item['attempts'];
			// 429 is a daily quota: another try in minutes would fail the same way.
			$item['not_before'] = time() + ( 429 === (int) ( $data['status'] ?? 0 ) ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS * $item['attempts'] );
			$st['queue'][]      = $item;
		}
		$st['errors'][ $key ] = array(
			'ts'      => time(),
			'code'    => $body->get_error_code(),
			'message' => $body->get_error_message(),
			'retry'   => $retry,
		);
	} else {
		$res                   = wpoptimizing_psi_parse_full( $body );
		$res['ts']             = time();
		$res['url']            = $item['url'];
		$res['page']           = $item['page'];
		$res['device']         = $item['device'];
		$res['locale']         = wpoptimizing_psi_cron_locale();
		$st['latest'][ $key ]  = $res;
		$st['history'][ $key ] = wpoptimizing_psi_monitor_history_push( isset( $st['history'][ $key ] ) && is_array( $st['history'][ $key ] ) ? $st['history'][ $key ] : array(), $res );
		unset( $st['errors'][ $key ] );
	}
	$st['last_tick'] = time();
	wpoptimizing_psi_monitor_save( $st );
	delete_transient( 'wpoptimizing_psi_monitor_lock' );
	if ( ! empty( $st['queue'] ) ) {
		wpoptimizing_psi_monitor_schedule_tick( time() + MINUTE_IN_SECONDS );
	}
}
add_action( WPOPTIMIZING_PSI_MONITOR_TICK, 'wpoptimizing_psi_monitor_tick' );

/**
 * Cron: the periodic sweep.
 *
 * @return void
 */
function wpoptimizing_psi_monitor_sweep() {
	if ( wpoptimizing_psi_monitor_settings()['auto'] ) {
		wpoptimizing_psi_monitor_enqueue( 'sweep' );
	}
}
add_action( WPOPTIMIZING_PSI_MONITOR_SWEEP, 'wpoptimizing_psi_monitor_sweep' );

/**
 * Keep the sweep scheduled as the settings say (or not at all).
 *
 * @return void
 */
function wpoptimizing_psi_monitor_reschedule() {
	$s    = wpoptimizing_psi_monitor_settings();
	$next = wp_next_scheduled( WPOPTIMIZING_PSI_MONITOR_SWEEP );
	$want = $s['auto'] ? $s['freq'] : '';
	$have = $next ? (string) wp_get_schedule( WPOPTIMIZING_PSI_MONITOR_SWEEP ) : '';
	if ( $want === $have ) {
		return;
	}
	wp_clear_scheduled_hook( WPOPTIMIZING_PSI_MONITOR_SWEEP );
	if ( '' !== $want ) {
		// At night, server time: the tests read public pages, best when nobody is editing them.
		wp_schedule_event( strtotime( 'tomorrow 03:30' ), $want, WPOPTIMIZING_PSI_MONITOR_SWEEP );
	}
}
add_action( 'update_option_' . WPOPTIMIZING_PSI_MONITOR_SETTINGS, 'wpoptimizing_psi_monitor_reschedule' );

/**
 * After a deactivation clears the events, the sweep comes back on the next admin page load.
 *
 * @return void
 */
function wpoptimizing_psi_monitor_ensure_scheduled() {
	if ( wpoptimizing_psi_monitor_settings()['auto'] && ! wp_next_scheduled( WPOPTIMIZING_PSI_MONITOR_SWEEP ) ) {
		wpoptimizing_psi_monitor_reschedule();
	}
}
add_action( 'admin_init', 'wpoptimizing_psi_monitor_ensure_scheduled' );

/**
 * Measurements waiting with nothing scheduled to take them: schedule the tick again.
 *
 * The tick is a single event that schedules the next one itself, so once it is lost the queue
 * waits for ever. It was lost on artprojectgroup.com with twelve pages queued and nothing
 * measured for twelve hours (03/12/2026), most likely overwritten by a concurrent write of the
 * cron array. Checked on admin pages and on every cron run, both cheap: one option already
 * read for the screen, and the cron array WordPress has just loaded.
 *
 * @since 0.1.0
 * @return void
 */
function wpoptimizing_psi_monitor_heal_tick() {
	if ( ! is_admin() && ! wp_doing_cron() ) {
		return;
	}
	if ( wp_next_scheduled( WPOPTIMIZING_PSI_MONITOR_TICK ) ) {
		return;
	}
	$queue = (array) ( wpoptimizing_psi_monitor_state()['queue'] ?? array() );
	if ( ! $queue ) {
		return;
	}
	$when = 0;
	foreach ( $queue as $item ) {
		$at   = (int) ( $item['not_before'] ?? 0 );
		$when = 0 === $when ? $at : min( $when, $at );
	}
	wpoptimizing_psi_monitor_schedule_tick( max( time() + 5, $when ) );
}
add_action( 'init', 'wpoptimizing_psi_monitor_heal_tick', 20 );

/**
 * The pages whose latest result is in another language than the scheduled measurements: taken
 * before the report followed the site's language, or before the site's language changed. Pure.
 *
 * @param array  $latest Latest result per «page|device».
 * @param string $locale The language the measurements come in now.
 * @param array  $queued «page|device» keys already waiting.
 * @return array<string,string> Page key => address.
 */
function wpoptimizing_psi_monitor_stale_pages( array $latest, $locale, array $queued = array() ) {
	$pages = array();
	foreach ( $latest as $key => $res ) {
		if ( ! is_array( $res ) || isset( $queued[ $key ] ) || (string) ( $res['locale'] ?? '' ) === (string) $locale ) {
			continue;
		}
		$page = (string) ( $res['page'] ?? strtok( (string) $key, '|' ) );
		$url  = (string) ( $res['url'] ?? '' );
		if ( '' !== $page && '' !== $url ) {
			$pages[ $page ] = $url;
		}
	}
	return $pages;
}

/**
 * Measure again, once, what a reader would see in another language. Checked at most hourly
 * from the admin, so an update fixes the old results without waiting for the night's sweep.
 *
 * @return void
 */
function wpoptimizing_psi_monitor_refresh_stale() {
	if ( ! current_user_can( 'manage_options' ) || get_transient( 'wpoptimizing_psi_stale_check' ) ) {
		return;
	}
	set_transient( 'wpoptimizing_psi_stale_check', 1, HOUR_IN_SECONDS );
	$st     = wpoptimizing_psi_monitor_state();
	$queued = array();
	foreach ( $st['queue'] as $item ) {
		$queued[ $item['page'] . '|' . $item['device'] ] = true;
	}
	$pages = wpoptimizing_psi_monitor_stale_pages( (array) $st['latest'], wpoptimizing_psi_cron_locale(), $queued );
	if ( $pages ) {
		// Ten minutes on: an update has just emptied the page cache, and a page measured
		// before the preload rebuilds it scores its cold first visit, not what visitors get.
		wpoptimizing_psi_monitor_enqueue( 'locale', $pages, '', time() + 10 * MINUTE_IN_SECONDS );
	}
}
add_action( 'admin_init', 'wpoptimizing_psi_monitor_refresh_stale' );
add_action( 'add_option_' . WPOPTIMIZING_PSI_MONITOR_SETTINGS, 'wpoptimizing_psi_monitor_reschedule' );

