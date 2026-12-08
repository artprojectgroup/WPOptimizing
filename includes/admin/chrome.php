<?php
/**
 * Admin chrome: branding, the shared progress markup and the audit trail.
 *
 * Every one of these either prints part of a wp-admin screen or records what somebody did on
 * one. The public site never sees any of it — the admin-bar node, which DOES render on the
 * front end for logged-in users, deliberately stays in the main file and calls none of this.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/icons.php'; // wpoptimizing_icon(): the interface icons, Lite and Pro.

/**
 * Format a timestamp with the site's own date and time formats.
 *
 * Every screen, notice and report shows dates through here, so they all read the
 * same way and follow Settings › General instead of a hard-coded pattern.
 *
 * @param int $ts Unix timestamp.
 * @return string
 */
function wpoptimizing_datetime( $ts ) {
	return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $ts );
}

/**
 * The product/brand name shown across the admin UI (menu, headings, reports).
 *
 * Uses the account-managed white-label brand when active (agency licenses),
 * otherwise 'WPOptimizing'. Still filterable so add-ons can override.
 *
 * @since 0.1.0
 * @return string
 */
function wpoptimizing_brand_name() {
	$name = '';
	if ( '' === trim( $name ) ) {
		$name = 'WPOptimizing';
	}

	/**
	 * Filters the WPOptimizing brand/product name (white-label entry point).
	 *
	 * @since 0.1.0
	 * @param string $name Brand name (option value, or 'WPOptimizing' default).
	 */
	$name = (string) apply_filters( 'wpoptimizing_brand_name', $name );
	$name = trim( wp_strip_all_tags( $name ) );
	return '' !== $name ? $name : 'WPOptimizing';
}

/**
 * The brand logo URL shown in reports, emails and the admin header (white-label).
 *
 * @since 0.1.0
 * @return string Logo URL, or '' if none configured.
 */
function wpoptimizing_brand_logo() {
	$url = '';

	/**
	 * Filters the brand logo URL.
	 *
	 * @since 0.1.0
	 * @param string $url Logo URL (may be empty).
	 */
	$url = (string) apply_filters( 'wpoptimizing_brand_logo', $url );

	return esc_url_raw( trim( $url ) );
}

/**
 * Whether white-label mode is active.
 *
 * In white-label mode the plugin hides Art Project Group branding (header image,
 * info sidebar and the plugin-row promo links) and uses the configured brand
 * name/logo instead.
 *
 * @since 0.1.0
 * @return bool
 */
function wpoptimizing_is_white_label() {
	$on = false;

	/**
	 * Filters whether white-label mode is active.
	 *
	 * @since 0.1.0
	 * @param bool $on Resolved from account-managed white-label, or the local option.
	 */
	return (bool) apply_filters( 'wpoptimizing_is_white_label', $on );
}

/**
 * The single, reusable Pro affordance: a small "Pro" pill (lock + label) that opens the
 * upgrade modal (any .wpopt-pro-cta element does). Global so both the admin UI class and
 * top-level notices render the exact same control. Returns pre-escaped HTML.
 *
 * Lite has no locks and no upgrade modal: there it is a plain link, "Available in
 * WPOptimizing Pro.", to wpoptimizing.com — a neutral note, never a disabled control.
 *
 * @return string
 */
function wpoptimizing_pro_hint() {
	$html = '<a class="wpopt-pro-link" href="' . esc_url( 'https://wpoptimizing.com' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Available in WPOptimizing Pro.', 'wpoptimizing' ) . '</a>';
	return $html;
}


/**
 * Unified progress-bar markup (track + percentage + label + ETA), shared by the
 * analysis overlay and every async bulk action so they all look identical. Styling
 * lives in assets/css/admin.css (.wpopt-pb-*). When $id_prefix is given the inner
 * nodes get ids "<prefix>-fill|-pct|-label|-eta" (the overlay JS targets them by
 * id); otherwise they are addressed by class within their container (the bulk JS).
 *
 * @param string $id_prefix     Optional id prefix for the inner nodes.
 * @param string $initial_label Optional initial label text.
 * @return string Markup.
 */
function wpoptimizing_progress_bar_markup( $id_prefix = '', $initial_label = '' ) {
	$idf = '' !== $id_prefix ? ' id="' . esc_attr( $id_prefix ) . '-fill"' : '';
	$idp = '' !== $id_prefix ? ' id="' . esc_attr( $id_prefix ) . '-pct"' : '';
	$idl = '' !== $id_prefix ? ' id="' . esc_attr( $id_prefix ) . '-label"' : '';
	$ide = '' !== $id_prefix ? ' id="' . esc_attr( $id_prefix ) . '-eta"' : '';
	return '<div class="wpopt-pb-track"><div class="wpopt-pb-fill"' . $idf . '></div></div>'
		. '<p class="wpopt-pb-pct"' . $idp . '>0%</p>'
		. '<p class="wpopt-pb-label"' . $idl . '>' . esc_html( $initial_label ) . '</p>'
		. '<p class="wpopt-pb-eta"' . $ide . '></p>';
}

/**
 * Centered progress-overlay markup (dimmed full-page backdrop + card + progress
 * bar), shared by the analysis and every async bulk action so they look identical.
 * Styling lives in assets/css/admin.css.
 *
 * @param string $title Card title (escaped).
 * @param array  $opts  id_prefix (bar node ids), overlay_id (id on the overlay,
 *                       for JS to show/hide), label (initial label), hidden (bool).
 * @return string Markup.
 */
function wpoptimizing_progress_overlay_markup( $title, $opts = array() ) {
	$id_prefix  = isset( $opts['id_prefix'] ) ? (string) $opts['id_prefix'] : '';
	$overlay_id = isset( $opts['overlay_id'] ) ? (string) $opts['overlay_id'] : '';
	$label      = isset( $opts['label'] ) ? (string) $opts['label'] : '';
	$oid        = '' !== $overlay_id ? ' id="' . esc_attr( $overlay_id ) . '"' : '';
	// Initial hidden state via class (toggled by JS setting inline display:flex), no inline style.
	$cls = 'wpoptimizing-scan-overlay' . ( ! empty( $opts['hidden'] ) ? ' wpopt-hidden' : '' );
	// Optional escape hatch. A staged scan can wedge on a hosting-level timeout, and without
	// this the overlay is a wall: the work is already in the background, but the screen stays
	// blurred until a lock expires. The endpoint behind it has existed all along with no way
	// to reach it.
	$cancel = '';
	if ( ! empty( $opts['cancel_id'] ) && ! empty( $opts['cancel_label'] ) ) {
		$cancel = '<p class="wpopt-progress-cancel"><button type="button" class="button-link" id="'
			. esc_attr( (string) $opts['cancel_id'] ) . '">'
			. esc_html( (string) $opts['cancel_label'] ) . '</button></p>';
	}

	// Every process behind this overlay runs in the background, so the overlay can step aside:
	// a click outside the card, Esc or this button turn it into a small notice in a corner.
	if ( ! has_action( 'admin_print_footer_scripts', 'wpoptimizing_progress_overlay_dock_script' ) ) {
		add_action( 'admin_print_footer_scripts', 'wpoptimizing_progress_overlay_dock_script' );
	}
	$to_bg = '<p class="wpopt-progress-bg"><button type="button" class="button">'
		. esc_html__( 'Continue in the background', 'wpoptimizing' ) . '</button></p>';

	return '<div class="' . esc_attr( $cls ) . '"' . $oid . ' role="status" aria-live="polite" aria-label="' . esc_attr( $title ) . '" data-title="' . esc_attr( $title ) . '">'
		. '<div class="wpoptimizing-scan-card"><button type="button" class="wpopt-progress-x" aria-label="' . esc_attr__( 'Continue in the background', 'wpoptimizing' ) . '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button><h3>' . esc_html( $title ) . '</h3>'
		. wpoptimizing_progress_bar_markup( $id_prefix, $label )
		. $to_bg
		. $cancel
		. '</div></div>';
}

/**
 * The script that sends a progress overlay to the background. The overlay's own script keeps
 * polling and painting it while it is out of sight; this one turns it into the same notice the
 * background jobs show at the top of the screen (title, state, bar, a button where theirs has
 * «Stop»), brings it back on demand, lifts the blur off the page while it is away, and keeps it
 * out of the way after a reload (per tab) until the process ends and its script hides it.
 *
 * @return void
 */
function wpoptimizing_progress_overlay_dock_script() {
	// The notice is drawn here, with the same helpers as the background-tasks notice,
	// so both look the same by construction (wpoptimizing_tasks_print_script()).
	echo '<template id="wpopt-dock-tpl"><div class="notice notice-info inline wpopt-bgjob wpopt-progress-dock">'
		. '<p><strong class="wpopt-bgjob-label"></strong> <span class="wpopt-bgjob-state"></span> '
		. '<button type="button" class="button-link wpopt-dock-show">' . esc_html__( 'Show progress', 'wpoptimizing' ) . '</button></p>'
		. wp_kses_post( wpoptimizing_progress_bar_markup() )
		. '<p class="description">' . esc_html__( 'It keeps running in the background.', 'wpoptimizing' ) . '</p>'
		. '</div></template>';
	wp_print_inline_script_tag(
		'(function(){var tpl=document.getElementById("wpopt-dock-tpl");if(!tpl){return;}'
		. 'function key(ov){return "wpopt-bg:"+(ov.id||ov.getAttribute("data-title")||"");}'
		. 'function store(ov,on){try{if(on){sessionStorage.setItem(key(ov),"1");}else{sessionStorage.removeItem(key(ov));}}catch(e){}}'
		. 'function stored(ov){try{return "1"===sessionStorage.getItem(key(ov));}catch(e){return false;}}'
		. 'function open(ov){var d=ov.style.display;if(d){return "none"!==d;}return !ov.classList.contains("wpopt-hidden");}'
		. 'function txt(ov,c){var n=ov.querySelector(c);return n?n.textContent:"";}'
		. 'function title(ov){var t=ov.getAttribute("data-title")||"",i=t.lastIndexOf(" \u2014 ");return i>-1?t.slice(i+3):t;}'
		. 'function blur(){document.body.classList.toggle("wpopt-progress-docked",!!document.querySelector(".wpoptimizing-scan-overlay.wpopt-min"));}'
		. 'function place(n){var jobs=document.querySelectorAll(".wpopt-bgjob:not(.wpopt-progress-dock)"),a=jobs.length?jobs[jobs.length-1]:document.querySelector(".wrap .wp-header-end")||document.querySelector(".wrap > h1");'
		. 'if(a&&a.parentNode){a.parentNode.insertBefore(n,a.nextSibling);}else{(document.getElementById("wpbody-content")||document.body).prepend(n);}}'
		. 'document.querySelectorAll(".wpoptimizing-scan-overlay").forEach(function(ov){'
		. 'var dock=null,was=false;'
		. 'function paint(){if(!dock){return;}var p=txt(ov,".wpopt-pb-pct"),f=ov.querySelector(".wpopt-pb-fill"),df=dock.querySelector(".wpopt-pb-fill");'
		. 'dock.querySelector(".wpopt-bgjob-state").textContent=txt(ov,".wpopt-pb-label");dock.querySelector(".wpopt-pb-pct").textContent=p;dock.querySelector(".wpopt-pb-eta").textContent=txt(ov,".wpopt-pb-eta");'
		. 'if(df){df.style.width=(f&&f.style.width)?f.style.width:(parseInt(p,10)||0)+"%";}}'
		. 'function undock(){if(dock){dock.parentNode.removeChild(dock);dock=null;}blur();}'
		. 'function toBg(){ov.classList.add("wpopt-min");store(ov,true);if(!dock){dock=tpl.content.firstElementChild.cloneNode(true);'
		. 'dock.querySelector(".wpopt-bgjob-label").textContent=title(ov);'
		. 'dock.querySelector(".wpopt-dock-show").addEventListener("click",function(){ov.classList.remove("wpopt-min");store(ov,false);undock();});'
		. 'place(dock);}blur();paint();}'
		. 'ov.querySelectorAll(".wpopt-progress-bg button,.wpopt-progress-x").forEach(function(x){x.addEventListener("click",toBg);});'
		. 'ov.addEventListener("click",function(e){if(e.target===ov){toBg();}});'
		. 'document.addEventListener("keydown",function(e){if("Escape"===e.key&&open(ov)&&!ov.classList.contains("wpopt-min")){toBg();}});'
		. 'function sync(){if(!open(ov)){undock();if(was){ov.classList.remove("wpopt-min");store(ov,false);blur();}was=false;return;}was=true;if(stored(ov)&&!ov.classList.contains("wpopt-min")){toBg();}paint();}'
		. 'new MutationObserver(sync).observe(ov,{attributes:true,attributeFilter:["class","style"],childList:true,subtree:true,characterData:true});sync();'
		. '});}());'
	);
}

/**
 * The "no-print" toolbar (Save as PDF / Print + Close) shown at the top of every
 * standalone report. Single source of truth; pair the $btn_id with the same id
 * passed to wpoptimizing_print_report_script().
 *
 * @param string $btn_id DOM id for the print button.
 * @return string HTML.
 */
function wpoptimizing_print_report_toolbar( $btn_id ) {
	return '<div class="no-print">'
		. '<button class="print-btn" id="' . esc_attr( $btn_id ) . '">&#8595; ' . esc_html__( 'Save as PDF / Print', 'wpoptimizing' ) . '</button>'
		. '<button class="close-btn" onclick="window.close()">&#10005; ' . esc_html__( 'Close', 'wpoptimizing' ) . '</button>'
		. '</div>';
}

/**
 * Simple per-user rate limiter using transients.
 * Returns true if the action is allowed; false if the limit has been reached.
 *
 * @param string $action  Identifier for the action (e.g. 'scan', 'delete').
 * @param int    $max     Max calls allowed in the window.
 * @param int    $window  Window in seconds.
 * @return bool
 */
function wpoptimizing_rate_allow( $action, $max, $window ) {
	$uid = get_current_user_id();
	if ( ! $uid ) {
		return true; // Not logged in — other guards will catch it.
	}
	$key   = 'wpopt_rl_' . absint( $uid ) . '_' . sanitize_key( $action );
	$count = (int) get_transient( $key );
	if ( $count >= $max ) {
		return false;
	}
	if ( 0 === $count ) {
		set_transient( $key, 1, $window );
	} else {
		set_transient( $key, $count + 1, $window );
	}
	return true;
}

/** First line of the audit log: PHP that stops before the data if the file is ever requested. */
const WPOPTIMIZING_AUDIT_GUARD = '<?php exit; // WPOptimizing audit log, never executed. ?>';

/**
 * Where the audit log lives: a .php file whose first line ends the request.
 *
 * It holds the login of every administrator who ran a destructive action. It used to be
 * `audit.log`, which only the folder's .htaccess protected; on Nginx, which ignores it, anybody
 * who knew the name could download it. A .php file is executed instead of served, and executing
 * it prints nothing. An existing `audit.log` is moved here the first time.
 *
 * @return string
 */
function wpoptimizing_audit_log_path() {
	$file   = WPOPT_DIR . '/audit-log.php';
	$legacy = WPOPT_DIR . '/audit.log';
	if ( file_exists( $legacy ) ) {
		$old = (string) file_get_contents( $legacy ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Our own log in our data folder.
		$cur = file_exists( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Same.
		$cur = (string) preg_replace( '/^<\?php[^\n]*\n/', '', $cur );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Our own log in our data folder.
		if ( false !== file_put_contents( $file, WPOPTIMIZING_AUDIT_GUARD . "\n" . $old . $cur, LOCK_EX ) ) {
			wp_delete_file( $legacy );
		}
	}
	return $file;
}

/**
 * The audit log's entries, oldest first.
 *
 * @return array<int,string> JSON lines.
 */
function wpoptimizing_audit_log_lines() {
	$file = wpoptimizing_audit_log_path();
	if ( ! file_exists( $file ) ) {
		return array();
	}
	$lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
	if ( ! is_array( $lines ) ) {
		return array();
	}
	return array_values(
		array_filter(
			$lines,
			static function ( $line ) {
				return 0 !== strpos( (string) $line, '<?php' );
			}
		)
	);
}

/**
 * Append one entry to the audit log file (JSONL, capped at 500 lines).
 *
 * @param string $action  Short action identifier: delete_bd, delete_fs, uninstall_plugin, etc.
 * @param array  $context Extra context (items deleted, count, etc.).
 * @return void
 */
function wpoptimizing_audit_log( $action, array $context = array() ) {
	$log_file = wpoptimizing_audit_log_path();
	$user     = wp_get_current_user();
	$entry    = wp_json_encode(
		array_merge(
			array(
				'ts'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'user'   => $user ? (int) $user->ID : 0,
				'login'  => $user ? (string) $user->user_login : '',
				'action' => (string) $action,
			),
			$context
		)
	);
	if ( false === $entry ) {
		return;
	}

	// Rotate: keep last 500 lines, always under the guard line.
	$lines = wpoptimizing_audit_log_lines();
	if ( ! file_exists( $log_file ) || count( $lines ) >= 500 ) {
		$lines = array_slice( $lines, -499 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Our own log in our data folder.
		file_put_contents( $log_file, WPOPTIMIZING_AUDIT_GUARD . "\n" . ( $lines ? implode( "\n", $lines ) . "\n" : '' ), LOCK_EX );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Our own log in our data folder.
	file_put_contents( $log_file, $entry . "\n", FILE_APPEND | LOCK_EX );
}

/**
 * The two helpers every admin inline script shares, defined once per page (the first script that
 * prints them wins): wpoptPost(url, data) posts to admin-ajax and returns the JSON (data is an
 * object, arrays sent as key[], or a URLSearchParams), and wpoptNum(n) formats a number in the
 * language of the admin page rather than the browser's. Six scripts carried their own copy.
 *
 * @return string JavaScript, safe to concatenate inside a script.
 */
function wpoptimizing_admin_js_helpers() {
	return 'window.wpoptPost=window.wpoptPost||function(u,d){var b=d;if(!(d instanceof URLSearchParams)){b=new URLSearchParams();Object.keys(d||{}).forEach(function(k){var v=d[k];if(Array.isArray(v)){v.forEach(function(x){b.append(k+"[]",x);});}else{b.set(k,v);}});}'
		. 'return fetch(u,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded;charset=UTF-8"},body:b.toString()}).then(function(r){return r.json();});};'
		. 'window.wpoptNum=window.wpoptNum||function(n){return Number(n||0).toLocaleString(document.documentElement.lang||undefined);};';
}
