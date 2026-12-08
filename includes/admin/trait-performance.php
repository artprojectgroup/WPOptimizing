<?php
/**
 * Performance assistant (TTFB): a dedicated tab that diagnoses the server response
 * time and, for every fix WPOptimizing can perform itself, offers a one-click button
 * that reuses the existing, nonce-protected action handlers (reversible). Things the
 * plugin cannot change (WP-Cron on the system, PHP/OPcache/host) are shown as guidance.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Composed into WPOPT_Admin_UI. Relies on members already provided by the class/other
 * traits: $nonce_field, $nonce_action, wpopt_ttfb_signals(), get_cache_settings(),
 * render_section_header(), render_empty_section_notice().
 */
trait WPOptimizing_Performance_Trait {

	/**
	 * Render the Performance (TTFB) assistant tab.
	 *
	 * @return void
	 */
	/**
	 * CSS & JavaScript (Speed group): minify, delay JS, critical CSS. It was Performance ›
	 * Browser until the navigation was regrouped (UX audit, 15/10/2026): these transform the
	 * page the browser gets, so they sit with Cache and Smart Assets under Speed, and
	 * Performance is left as the diagnosis — what happens and how much.
	 *
	 * @return void
	 */
	public function render_frontend_tab() {
		/*
		 * TWO SUB-SECTIONS: what the browser runs (CSS & JavaScript: minify, delay JS, critical
		 * CSS) and how the page is loaded and delivered (speculative loading, images, preload,
		 * embeds, hints, fonts, CDN). The second was Settings › Front-end performance until
		 * 15/10/2026: speed options that lived in Settings, apart from every other speed option.
		 */
		/*
		 * ONE PANEL PER SUB-SECTION (16/10/2026): minify, delay JS, critical CSS and plugins by URL
		 * were four forms on one screen, each with its own save button, and an edit in one was
		 * lost by pressing the button of another.
		 */
		$fsecs = array( 'assets', 'loading' );
		$fsec = isset( $_GET['fsec'] ) ? sanitize_key( wp_unslash( $_GET['fsec'] ) ) : 'assets'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch.
		if ( ! in_array( $fsec, $fsecs, true ) ) {
			$fsec = 'assets';
		}
		echo '<ul class="subsubsub wpopt-subsubsub">';
		$this->subsection_menu_link( 'frontend', 'fsec', 'assets', __( 'Minification', 'wpoptimizing' ), $fsec );
		$this->subsection_menu_link( 'frontend', 'fsec', 'loading', __( 'Loading & delivery', 'wpoptimizing' ), $fsec );
		echo '</ul><br class="clear" />';

		if ( 'loading' === $fsec ) {
			$loading_intro = __( 'How the page reaches the visitor: speculative loading, image loading, resource hints and a Server-Timing diagnostic. All optional and reversible; none of them cache whole pages.', 'wpoptimizing' );
			$this->render_section_header(
				__( 'Loading & delivery', 'wpoptimizing' ),
				$loading_intro,
				array(
					'icon' => 'controls-forward',
					'doc'  => 'wpopt-doc-frontend',
				)
			);
			echo '<form method="post" action="' . esc_url(
				add_query_arg(
					array(
						'page' => 'wpoptimizing',
						'tab'  => 'frontend',
						'fsec' => 'loading',
					),
					admin_url( 'admin.php' )
				)
			) . '">';
			echo '<input type="hidden" name="' . esc_attr( $this->nonce_field ) . '" value="' . esc_attr( wp_create_nonce( $this->nonce_action ) ) . '" />';
			echo '<table class="form-table wpopt-table" role="presentation"><tbody>';
			$this->render_frontend_perf_rows();
			echo '</tbody></table>';
			submit_button( __( 'Save settings', 'wpoptimizing' ), 'primary wpopt-save-btn', 'wpopt_frontend_save' );
			echo '</form>';
			return;
		}

		// Retraso de JS y CSS crítico no viajan en Lite.
		$cssjs_desc = __( 'What the visitor’s browser downloads and runs: minified copies of your own CSS and JavaScript.', 'wpoptimizing' );
		$this->render_section_header(
			__( 'CSS & JavaScript', 'wpoptimizing' ),
			$cssjs_desc,
			array(
				'icon' => 'editor-code',
				'doc'  => 'wpopt-doc-performance',
			)
		);
		$this->render_asset_optimize_panel();
	}

	public function render_performance_tab() {
		// Dedicated report view (read-only navigation, no state change): the detailed
		// breakdown lives on its own screen so the assistant stays compact and the report
		// is deep-linkable, bookmarkable and printable.

		// Retraso de JS y CSS crítico no viajan en Lite.
		$assistant_desc = __( 'Diagnose your server response time (TTFB) and apply the fixes WPOptimizing can do for you in one click. Steps the plugin cannot perform (system cron, PHP/OPcache, hosting) are shown as guidance. Minification is under Speed › Page & browser › CSS & JavaScript.', 'wpoptimizing' );
		$this->render_section_header(
			__( 'Performance assistant', 'wpoptimizing' ),
			$assistant_desc,
			array(
				'icon' => 'performance',
				'doc'  => 'wpopt-doc-performance',
			)
		);

		/*
		 * TWO SUB-SECTIONS, like the Cache tab: summary (where you are: server TTFB, its trend,
		 * PageSpeed) and server (how to lower TTFB: the levers, then the deep analysis). The
		 * browser side moved to its own tab, CSS & JavaScript, under Speed; old ?psec=browser
		 * links land there (see the tab resolution in class-admin-ui.php).
		 */
		$psec = isset( $_GET['psec'] ) ? sanitize_key( wp_unslash( $_GET['psec'] ) ) : 'summary'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch.
		if ( ! in_array( $psec, array( 'summary', 'pagespeed', 'server', 'bfcache' ), true ) ) {
			$psec = 'summary';
		}
		echo '<ul class="subsubsub wpopt-subsubsub">';
		$this->subsection_menu_link( 'performance', 'psec', 'summary', __( 'Summary', 'wpoptimizing' ), $psec );
		if ( function_exists( 'wpoptimizing_psi_run' ) ) {
			$this->subsection_menu_link( 'performance', 'psec', 'pagespeed', __( 'PageSpeed', 'wpoptimizing' ), $psec );
		}
		$this->subsection_menu_link( 'performance', 'psec', 'server', __( 'Server', 'wpoptimizing' ), $psec );
		if ( function_exists( 'wpoptimizing_bfcache_run' ) ) {
			$this->subsection_menu_link( 'performance', 'psec', 'bfcache', __( 'Back/forward cache', 'wpoptimizing' ), $psec );
		}
		echo '</ul><br class="clear" />';

		if ( 'bfcache' === $psec && function_exists( 'wpoptimizing_bfcache_run' ) ) {
			$this->render_bfcache_panel();
			return;
		}

		// PageSpeed has a sub-section of its own: the results, what to improve, the history, a
		// single test and its settings were all stacked under the TTFB on the summary, one after
		// the other (artprojectgroup.es, 03/12/2026).
		if ( 'pagespeed' === $psec ) {
			$this->render_pagespeed_panel();
			return;
		}

		if ( 'server' === $psec ) {
			$this->render_section_header(
				__( 'Server response time', 'wpoptimizing' ),
				__( 'What WordPress spends before it starts sending the page. The levers WPOptimizing can apply come first; the ones that need server access follow as guidance.', 'wpoptimizing' ),
				array(
					'icon' => 'hourglass',
					'doc'  => 'wpopt-doc-performance',
				)
			);
			$this->render_perf_levers();
			$this->render_db_redis_health();
			return;
		}

		$ttfb = function_exists( 'wpoptimizing_server_ttfb_ms' ) ? wpoptimizing_server_ttfb_ms() : 0;

		// --- Diagnosis ---------------------------------------------------------
		if ( $ttfb <= 0 ) {
			$this->render_empty_section_notice( __( 'No TTFB measurement yet. Let some front-end traffic flow (or run an analysis) and the server response time will appear here, sampled automatically.', 'wpoptimizing' ) );
		} else {
			$level       = function_exists( 'wpoptimizing_ttfb_level' ) ? wpoptimizing_ttfb_level( $ttfb ) : 'unknown';
			$level_label = array(
				'good' => __( 'Good', 'wpoptimizing' ),
				'ok'   => __( 'Improvable', 'wpoptimizing' ),
				'high' => __( 'High', 'wpoptimizing' ),
			);
			$badge       = isset( $level_label[ $level ] )
				? '<span class="wpopt-ttfb-badge wpopt-ttfb-badge--' . esc_attr( $level ) . '">' . esc_html( $level_label[ $level ] ) . '</span>'
				: '';
			echo '<div class="wpopt-perf-diag">';
			echo '<div class="wpopt-perf-diag-num"><strong>' . (int) $ttfb . ' ms</strong> ' . $badge . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge pre-escaped.
			echo '<p class="description">' . esc_html__( 'Time WordPress takes to start sending the page — the server share of TTFB (not the visitor network).', 'wpoptimizing' ) . '</p>';
			// One-line verdict from the context-aware plan.
			if ( function_exists( 'wpoptimizing_ttfb_action_plan' ) && ( 'high' === $level || 'ok' === $level ) ) {
				$plan = wpoptimizing_ttfb_action_plan( $ttfb, $this->wpopt_ttfb_signals() );
				if ( ! empty( $plan ) ) {
					echo '<p class="wpopt-perf-verdict">' . esc_html( (string) $plan[0]['text'] ) . '</p>';
				}
			} elseif ( 'good' === $level ) {
				echo '<p class="wpopt-perf-verdict">' . esc_html__( 'Your server response time is good. Keep the levers below enabled to stay there.', 'wpoptimizing' ) . '</p>';
			}
			echo '</div>';
		}

		// --- TTFB evolution chart ---------------------------------------------
		// Per-day server-TTFB averages over time, so the trend (improving / worsening) is
		// visible at a glance. Same sparkline component as History and Cache analytics.
		$ttfb_days = function_exists( 'wpoptimizing_ttfb_day_series' ) ? wpoptimizing_ttfb_day_series() : array();
		if ( count( $ttfb_days ) > 1 && method_exists( $this, 'build_sparkline_svg' ) ) {
			$labels = array_keys( $ttfb_days );
			$series = array_map(
				static function ( $v ) {
					return (float) $v;
				},
				array_values( $ttfb_days )
			);
			$first  = (string) $labels[0];
			$last   = (string) $labels[ count( $labels ) - 1 ];
			$fmt    = static function ( $ymd ) {
				$ymd = (string) $ymd;
				return strlen( $ymd ) >= 8 ? substr( $ymd, 0, 4 ) . '-' . substr( $ymd, 4, 2 ) . '-' . substr( $ymd, 6, 2 ) : $ymd;
			};
			// Lower TTFB is better: green when the latest day improved on the first, red when
			// it got worse, neutral when flat.
			$delta = (int) end( $series ) - (int) reset( $series );
			$color = ( $delta < -10 ) ? '#008a20' : ( ( $delta > 10 ) ? '#d63638' : '#646970' );

			$this->render_subsection_header( __( 'Server TTFB over time', 'wpoptimizing' ) );
			echo '<div class="wpopt-cards-grid">';
			echo '<div class="wpopt-card">';
			echo '<div class="wpopt-card-label">' . esc_html__( 'Server TTFB (daily average)', 'wpoptimizing' ) . '</div>';
			echo '<div class="wpopt-card-num">' . esc_html( (int) end( $series ) . ' ms' ) . '</div>';
			echo $this->build_sparkline_svg( $series, $color ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inline SVG.
			echo '<div class="wpopt-card-sub">' . esc_html( $fmt( $first ) . ' → ' . $fmt( $last ) ) . '</div>';
			echo '</div>';
			echo '</div>';
		}

		// --- PageSpeed at a glance, the detail on its own sub-section --------------
		$this->render_psi_overview();
	}

	/**
	 * The summary's PageSpeed block: the latest scores of the home page and how many things
	 * WPOptimizing could still improve, with the way to the PageSpeed sub-section.
	 *
	 * @return void
	 */
	protected function render_psi_overview() {
		if ( ! function_exists( 'wpoptimizing_psi_monitor_state' ) ) {
			return;
		}
		$url = add_query_arg(
			array(
				'page' => 'wpoptimizing',
				'tab'  => 'performance',
				'psec' => 'pagespeed',
			),
			admin_url( 'admin.php' )
		);
		$this->render_subsection_header( __( 'PageSpeed Insights', 'wpoptimizing' ) );
		$st = wpoptimizing_psi_monitor_state();
		if ( empty( $st['latest'] ) ) {
			echo '<p class="description">' . esc_html__( 'No page has been measured yet.', 'wpoptimizing' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Measure with PageSpeed', 'wpoptimizing' ) . ' →</a></p>';
			return;
		}
		$cats  = $this->psi_category_labels();
		$names = $this->psi_page_labels();
		$shown = array();
		foreach ( array( 'home|mobile', 'home|desktop' ) as $key ) {
			if ( isset( $st['latest'][ $key ] ) ) {
				$shown[ $key ] = $st['latest'][ $key ];
			}
		}
		if ( ! $shown ) {
			$shown = array_slice( $st['latest'], 0, 2, true );
		}
		echo '<div class="wpopt-cards-grid">';
		foreach ( $shown as $res ) {
			$score = $res['scores']['performance'] ?? null;
			$dev   = 'desktop' === $res['device'] ? __( 'desktop', 'wpoptimizing' ) : __( 'mobile', 'wpoptimizing' );
			echo '<div class="wpopt-card wpopt-psi-score wpopt-psi-score--' . esc_attr( wpoptimizing_psi_grade( $score ) ) . '">';
			echo '<div class="wpopt-card-num">' . esc_html( null === $score ? '—' : (string) (int) $score ) . '<span class="wpopt-card-sub">/100</span></div>';
			echo '<div class="wpopt-card-label">' . esc_html( sprintf( '%1$s · %2$s (%3$s)', $cats['performance'], $names[ $res['page'] ] ?? (string) $res['page'], $dev ) ) . '</div>';
			echo '</div>';
		}
		echo '</div>';
		$todo = 0;
		foreach ( wpoptimizing_psi_monitor_findings( $st['latest'] ) as $f ) {
			if ( 'todo' === $this->psi_finding_group( $f ) ) {
				++$todo;
			}
		}
		echo '<p>';
		if ( $todo > 0 ) {
			/* translators: %d: number of improvements. */
			echo esc_html( sprintf( _n( 'WPOptimizing can still improve %d thing.', 'WPOptimizing can still improve %d things.', $todo, 'wpoptimizing' ), $todo ) ) . ' ';
		}
		echo '<a href="' . esc_url( $url ) . '">' . esc_html__( 'See every page and what to improve', 'wpoptimizing' ) . ' →</a></p>';
	}

	/**
	 * Whether the pending check will regenerate. A check is queued on every save of a design
	 * option or a theme builder element, changed or not, and the notice «the design has changed»
	 * stayed up permanently on artprojectgroup.es although nothing had (02/12/2026): it is only
	 * shown when the comparison the check will make says it will regenerate.
	 *
	 * @param array $state Critical CSS state.
	 * @return bool
	 */
	protected function ccss_design_really_changed( array $state ) {
		if ( ! function_exists( 'wpoptimizing_ccss_auto_decision' ) || ! function_exists( 'wpoptimizing_ccss_design_fingerprint' ) || ! function_exists( 'wpoptimizing_ccss_fingerprint' ) ) {
			return true;
		}
		return 'regenerate' === wpoptimizing_ccss_auto_decision( $state, wpoptimizing_ccss_design_fingerprint( $state ), wpoptimizing_ccss_fingerprint() );
	}

	protected function render_perf_levers() {
		// --- One-click levers --------------------------------------------------
		$sig      = $this->wpopt_ttfb_signals();
		$nonce    = wp_create_nonce( $this->nonce_action );
		$base     = admin_url( 'admin.php?page=wpoptimizing&tab=performance&psec=server' );
		$cache_on = ! empty( $sig['cache_active'] );
		$db_on    = isset( $GLOBALS['wpdb'] ) && is_a( $GLOBALS['wpdb'], 'WPOpt_DB' );
		$autoload = (int) $sig['autoload_bytes'];
		$hb       = method_exists( $this, 'get_cache_settings' ) ? (string) $this->get_cache_settings()['heartbeat'] : 'default';
		$cron_web = ! empty( $sig['wp_cron_on_request'] );

		echo '<ul class="wpopt-perf-levers">';

		// 1) Persistent object cache.
		$this->render_perf_lever(
			array_merge(
				array(
					'title'        => __( 'Persistent object cache', 'wpoptimizing' ),
					'desc'         => __( 'Keeps expensive database queries in memory — the single biggest server-TTFB win.', 'wpoptimizing' ),
					'done'         => $cache_on,
					'done_label'   => __( 'Active', 'wpoptimizing' ),
					'action_field' => 'wpopt_cache_install',
					'action_value' => '1',
					'action_label' => __( 'Enable now', 'wpoptimizing' ),
					'nonce'        => $nonce,
					'base'         => $base,
				),
				$cache_on ? array() : $this->perf_lever_foreign_dropin( 'object', 'wpopt_cache_replace' )
			)
		);

		// 2) Query deduplication.
		$this->render_perf_lever(
			array_merge(
				array(
					'title'        => __( 'Query deduplication', 'wpoptimizing' ),
					'desc'         => __( 'Collapses identical database queries repeated within the same request.', 'wpoptimizing' ),
					'done'         => $db_on,
					'done_label'   => __( 'Active', 'wpoptimizing' ),
					'action_field' => 'wpopt_cache_db_install',
					'action_value' => '1',
					'action_label' => __( 'Enable now', 'wpoptimizing' ),
					'nonce'        => $nonce,
					'base'         => $base,
				),
				$db_on ? array() : $this->perf_lever_foreign_dropin( 'db', 'wpopt_cache_db_replace' )
			)
		);

		// 3) Autoload weight.
		$autoload_ok = ( $autoload > 0 && $autoload <= 819200 );
		$this->render_perf_lever(
			array(
				'title'        => __( 'Autoload weight', 'wpoptimizing' ),
				'desc'         => $autoload > 0
					/* translators: %s: human-readable autoload size. */
					? sprintf( __( 'Options loaded on every request: %s (target under 800 KB). Smart Deactivation turns off autoload for options owned by uninstalled plugins.', 'wpoptimizing' ), size_format( $autoload, 1 ) )
					: __( 'Options loaded on every request. Smart Deactivation turns off autoload for options owned by uninstalled plugins.', 'wpoptimizing' ),
				'done'         => $autoload_ok,
				'done_label'   => __( 'Healthy', 'wpoptimizing' ),
				'action_field' => 'wpopt_autoload_smart',
				'action_value' => '1',
				'action_label' => __( 'Smart Deactivation', 'wpoptimizing' ),
				'confirm'      => __( 'Smart Deactivation will turn off autoload for options confidently attributed to plugins that are no longer installed. This is reversible. Continue?', 'wpoptimizing' ),
				'nonce'        => $nonce,
				'base'         => $base,
			)
		);

		// 4) Heartbeat.
		$this->render_perf_lever(
			array(
				'title'        => __( 'WordPress Heartbeat', 'wpoptimizing' ),
				'desc'         => __( 'The admin Heartbeat fires admin-ajax every minute. Slowing or disabling it lowers PHP/DB load during active sessions.', 'wpoptimizing' ),
				'done'         => ( 'off' === $hb || 'slow' === $hb ),
				'done_label'   => ( 'off' === $hb ) ? __( 'Disabled', 'wpoptimizing' ) : __( 'Slowed', 'wpoptimizing' ),
				'action_field' => 'wpopt_perf_heartbeat',
				'action_value' => 'off',
				'action_label' => __( 'Disable Heartbeat', 'wpoptimizing' ),
				'nonce'        => $nonce,
				'base'         => $base,
			)
		);

		// 5) WP-Cron (guidance only — needs wp-config + system cron).
		$this->render_perf_lever(
			array(
				'title'      => __( 'WP-Cron on visitor requests', 'wpoptimizing' ),
				'desc'       => __( 'By default WordPress runs scheduled tasks during visits, which can add to TTFB. Define DISABLE_WP_CRON in wp-config.php and add a real system cron that hits wp-cron.php every few minutes. This needs server access, so WPOptimizing does not change it for you.', 'wpoptimizing' ),
				'done'       => ! $cron_web,
				'done_label' => __( 'On system cron', 'wpoptimizing' ),
				'guidance'   => true,
			)
		);

		// 6) Server / host (guidance only).
		$php_ver    = PHP_VERSION;
		$opcache_on = false;
		if ( function_exists( 'opcache_get_status' ) ) {
			$st         = @opcache_get_status( false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$opcache_on = is_array( $st ) && ! empty( $st['opcache_enabled'] );
		}
		$this->render_perf_lever(
			array(
				'title'      => __( 'Server & hosting', 'wpoptimizing' ),
				'desc'       => sprintf(
					/* translators: 1: PHP version, 2: OPcache status (on/off). */
					__( 'PHP %1$s · OPcache %2$s. If the levers above are all green and TTFB is still high, the remaining time is your server: a modern PHP version, OPcache enabled, enough hosting resources and a light theme matter most. WPOptimizing cannot change these.', 'wpoptimizing' ),
					esc_html( $php_ver ),
					$opcache_on ? esc_html__( 'enabled', 'wpoptimizing' ) : esc_html__( 'disabled', 'wpoptimizing' )
				),
				'done'       => $opcache_on,
				'done_label' => __( 'OPcache on', 'wpoptimizing' ),
				'guidance'   => true,
			)
		);

		echo '</ul>';

		$this->render_heartbeat_zones_form( $base, $nonce );
	}

	/**
	 * The Heartbeat of each zone: admin screens, editors and front end (admin-cache.php). The
	 * cache form's single select is a preset over these.
	 *
	 * @param string $base  Form action URL.
	 * @param string $nonce Nonce value.
	 * @return void
	 */
	protected function render_heartbeat_zones_form( $base, $nonce ) {
		if ( ! function_exists( 'wpoptimizing_heartbeat_zones' ) ) {
			return;
		}
		$zones = wpoptimizing_heartbeat_zones( (array) get_option( 'wpoptimizing_cache_settings', array() ) );
		$this->render_subsection_header(
			__( 'Heartbeat by area', 'wpoptimizing' ),
			__( 'How often the browser calls admin-ajax.php in each area. In the editor it is autosave and the edit lock, so it can be slowed (up to 120 seconds, before locks expire) but not switched off.', 'wpoptimizing' )
		);
		echo '<form method="post" action="' . esc_url( (string) $base ) . '">';
		echo '<input type="hidden" name="' . esc_attr( $this->nonce_field ) . '" value="' . esc_attr( (string) $nonce ) . '" />';
		echo '<input type="hidden" name="tab" value="performance" />';
		echo '<input type="hidden" name="wpopt_return_tab" value="performance" />';
		echo '<table class="form-table wpopt-table"><tbody>';
		foreach ( array(
			'admin'  => __( 'Admin screens', 'wpoptimizing' ),
			'editor' => __( 'Editor (posts, pages and Site Editor)', 'wpoptimizing' ),
			'front'  => __( 'Front end (logged-in users)', 'wpoptimizing' ),
		) as $zone => $label ) {
			$current = $zones[ $zone ];
			$choices = array( 'default' => __( 'Default', 'wpoptimizing' ) );
			if ( 'editor' !== $zone ) {
				$choices['off'] = __( 'Off', 'wpoptimizing' );
			}
			$seconds = array( 15, 30, 45, 60, 90, 120, 180, 240, 300 );
			if ( is_int( $current ) && ! in_array( $current, $seconds, true ) ) {
				// An imported value off the usual steps (LiteSpeed accepts any number) is shown as is.
				$seconds[] = $current;
				sort( $seconds );
			}
			foreach ( $seconds as $sec ) {
				if ( $sec <= wpoptimizing_heartbeat_max_interval( $zone ) ) {
					/* translators: %d: number of seconds between two Heartbeat requests. */
					$choices[ (string) $sec ] = sprintf( __( 'Every %d seconds', 'wpoptimizing' ), $sec );
				}
			}
			$id = 'wpopt-hb-zone-' . $zone;
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
			echo '<select name="wpopt_hb_zone[' . esc_attr( $zone ) . ']" id="' . esc_attr( $id ) . '" class="wpopt-select2 wpopt-field-std">';
			foreach ( $choices as $val => $text ) {
				echo '<option value="' . esc_attr( (string) $val ) . '"' . selected( (string) $current, (string) $val, false ) . '>' . esc_html( $text ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button type="submit" name="wpopt_perf_heartbeat_zones" value="1" class="button button-primary wpopt-save-btn">' . esc_html__( 'Save settings', 'wpoptimizing' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * Save the Heartbeat zones. Partial update of the cache settings: only the zone keys change,
	 * and wpoptimizing_heartbeat_before_save() rewrites the preset word from them. Verified by
	 * maybe_handle_post's shared nonce before this runs.
	 *
	 * @return void
	 */
	protected function save_heartbeat_zones() {
		if ( ! current_user_can( wpoptimizing_cap() ) || ! function_exists( 'wpoptimizing_heartbeat_zone_value' ) || ! method_exists( $this, 'get_cache_settings' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the shared action handler.
		$posted   = isset( $_POST['wpopt_hb_zone'] ) && is_array( $_POST['wpopt_hb_zone'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['wpopt_hb_zone'] ) ) : array();
		$settings = $this->get_cache_settings();
		foreach ( wpoptimizing_heartbeat_zone_keys() as $zone => $key ) {
			if ( isset( $posted[ $zone ] ) ) {
				$settings[ $key ] = wpoptimizing_heartbeat_zone_value( $posted[ $zone ], $zone );
			}
		}
		update_option( 'wpoptimizing_cache_settings', $settings, false );
		if ( function_exists( 'wpoptimizing_audit_log' ) && function_exists( 'wpoptimizing_heartbeat_zones' ) ) {
			wpoptimizing_audit_log( 'heartbeat_set', array( 'zones' => wpoptimizing_heartbeat_zones( $settings ) ) );
		}
		set_transient(
			'wpoptimizing_flash',
			array(
				'code' => 'wpoptimizing_perf',
				'msg'  => __( 'Heartbeat updated.', 'wpoptimizing' ),
				'type' => 'updated',
			),
			60
		);
	}

	/**
	 * Render the PageSpeed Insights panel: a run button (mobile/desktop), the last result
	 * (score + Core Web Vitals) and an optional API-key field. The test makes one outbound
	 * request to Google's public PSI API with the site's URL; it changes nothing on the site.
	 *
	 * @return void
	 */
	/**
	 * Performance › Back/forward cache: what keeps the browser from restoring the home page
	 * instantly when the visitor goes back to it, and whose code it is.
	 *
	 * @return void
	 */
	protected function render_bfcache_panel() {
		$this->render_section_header(
			__( 'Back/forward cache', 'wpoptimizing' ),
			__( 'When a visitor goes back or forward, the browser can show the page again instantly from memory, with no request to your server. Some code prevents it, and then the page loads from scratch. This check reads your home page and the scripts of your site it loads.', 'wpoptimizing' ),
			array(
				'icon' => 'undo',
				'doc'  => 'wpopt-doc-performance',
			)
		);
		$report = get_option( WPOPTIMIZING_BFCACHE_OPTION, array() );
		$report = is_array( $report ) ? $report : array();
		if ( empty( $report['ts'] ) ) {
			$this->render_empty_section_notice( __( 'Not checked yet.', 'wpoptimizing' ) );
		} elseif ( '' !== (string) ( $report['error'] ?? '' ) ) {
			wp_admin_notice(
				esc_html(
					sprintf(
						/* translators: %s: error message. */
						__( 'The home page could not be read: %s', 'wpoptimizing' ),
						(string) $report['error']
					)
				),
				array(
					'type'               => 'error',
					'additional_classes' => array( 'inline' ),
				)
			);
		} elseif ( empty( $report['findings'] ) ) {
			wp_admin_notice(
				esc_html(
					sprintf(
						/* translators: %s: number of scripts read. */
						_n( 'Nothing blocks the back/forward cache on your home page (%s script of your site read).', 'Nothing blocks the back/forward cache on your home page (%s scripts of your site read).', (int) $report['scripts'], 'wpoptimizing' ),
						number_format_i18n( (int) $report['scripts'] )
					)
				),
				array(
					'type'               => 'success',
					'additional_classes' => array( 'inline' ),
				)
			);
		} else {
			$what  = array(
				'no-store'  => __( 'The page is sent with «Cache-Control: no-store». Browsers do not keep such a page. It usually comes from a plugin that marks every page as private, or from the server or CDN configuration.', 'wpoptimizing' ),
				'unload'    => __( 'An «unload» listener. Browsers do not keep a page that has one; «pagehide» does the same job without blocking it.', 'wpoptimizing' ),
				'websocket' => __( 'A WebSocket connection. While it is open, the page may not be kept.', 'wpoptimizing' ),
			);
			$types = array(
				'plugin' => __( 'Plugin', 'wpoptimizing' ),
				'theme'  => __( 'Theme', 'wpoptimizing' ),
				'core'   => __( 'WordPress', 'wpoptimizing' ),
			);
			echo '<table class="widefat striped wpopt-table"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'What blocks it', 'wpoptimizing' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Where', 'wpoptimizing' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Whose', 'wpoptimizing' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( (array) $report['findings'] as $f ) {
				$where = (string) ( $f['where'] ?? '' );
				if ( 'header' === $where ) {
					$where = __( 'Response headers', 'wpoptimizing' );
				} elseif ( 'inline' === $where ) {
					$where = __( 'Code inside the page', 'wpoptimizing' );
				}
				$type  = (string) ( $f['type'] ?? '' );
				$whose = isset( $types[ $type ] ) ? $types[ $type ] . ( '' !== (string) $f['slug'] && 'core' !== $type ? ': ' . (string) $f['slug'] : '' ) : '—';
				echo '<tr><td>' . esc_html( $what[ (string) ( $f['code'] ?? '' ) ] ?? (string) ( $f['code'] ?? '' ) ) . '</td>';
				echo '<td><code>' . esc_html( $where ) . '</code></td>';
				echo '<td>' . esc_html( $whose ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( ! empty( $report['ts'] ) ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: date and time. */
					__( 'Last checked: %s', 'wpoptimizing' ),
					wpoptimizing_datetime( (int) $report['ts'] )
				)
			) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpopt-btn-row">';
		echo '<input type="hidden" name="action" value="wpoptimizing_bfcache_check" />';
		wp_nonce_field( 'wpoptimizing_bfcache_check' );
		submit_button( __( 'Check now', 'wpoptimizing' ), 'primary', 'submit', false );
		echo '</form>';
	}

	protected function render_pagespeed_panel() {
		if ( ! function_exists( 'wpoptimizing_psi_run' ) ) {
			return;
		}
		$base  = add_query_arg(
			array(
				'page' => 'wpoptimizing',
				'tab'  => 'performance',
				'psec' => 'pagespeed',
			),
			admin_url( 'admin.php' )
		);
		$nonce = wp_create_nonce( $this->nonce_action );

		/*
		 * In the order it is used: the scores of every page and what to do about them first, then
		 * how they have moved, a test of one page, and last the settings, which are set once.
		 */
		$this->render_section_header(
			__( 'PageSpeed Insights', 'wpoptimizing' ),
			__( 'What Google measures on your pages: the scores of every kind of page, what fails and who fixes it.', 'wpoptimizing' ),
			array(
				'icon' => 'performance',
				'doc'  => 'wpopt-doc-pagespeed',
			)
		);
		$this->render_psi_monitor( $base, $nonce );

		$this->render_subsection_header( __( 'Over time', 'wpoptimizing' ), __( 'Earlier tests and what real visitors experience.', 'wpoptimizing' ) );
		$this->render_psi_history();
		$this->render_crux_history( $base, $nonce );

		$this->render_subsection_header(
			__( 'Test one page now', 'wpoptimizing' ),
			__( 'Fetch your Google PageSpeed score and Core Web Vitals. This sends your site URL to Google’s public API and changes nothing on your site.', 'wpoptimizing' )
		);
		echo '<form method="post" action="' . esc_url( $base ) . '" class="wpopt-prose wpopt-btn-row">';
		echo '<input type="hidden" name="' . esc_attr( $this->nonce_field ) . '" value="' . esc_attr( $nonce ) . '" />';
		echo '<input type="hidden" name="tab" value="performance" />';
		$pages      = function_exists( 'wpoptimizing_psi_template_urls' ) ? wpoptimizing_psi_template_urls() : array( 'home' => home_url( '/' ) );
		$page_names = $this->psi_page_labels();
		echo '<label for="wpopt_psi_page" class="screen-reader-text">' . esc_html__( 'Page to test', 'wpoptimizing' ) . '</label>';
		echo '<select name="wpopt_psi_page" id="wpopt_psi_page">';
		foreach ( $pages as $key => $url ) {
			printf( '<option value="%s" title="%s">%s</option>', esc_attr( $key ), esc_attr( $url ), esc_html( $page_names[ $key ] ?? $key ) );
		}
		echo '</select> ';
		echo '<button type="submit" name="wpopt_psi_run" value="mobile" class="button button-primary">' . esc_html__( 'Test mobile', 'wpoptimizing' ) . '</button> ';
		echo '<button type="submit" name="wpopt_psi_run" value="desktop" class="button">' . esc_html__( 'Test desktop', 'wpoptimizing' ) . '</button>';
		echo '</form>';

		$res = get_option( 'wpoptimizing_psi_result', null );
		if ( is_array( $res ) && isset( $res['score'] ) ) {
			$grade = wpoptimizing_psi_grade( $res['score'] );
			$strat = ( isset( $res['strategy'] ) && 'desktop' === $res['strategy'] ) ? __( 'desktop', 'wpoptimizing' ) : __( 'mobile', 'wpoptimizing' );
			echo '<div class="wpopt-cards-grid">';
			echo '<div class="wpopt-card wpopt-psi-score wpopt-psi-score--' . esc_attr( $grade ) . '">';
			echo '<div class="wpopt-card-num">' . esc_html( null === $res['score'] ? '—' : (string) (int) $res['score'] ) . '<span class="wpopt-card-sub">/100</span></div>';
			echo '<div class="wpopt-card-label">' . esc_html( sprintf( /* translators: %s: mobile or desktop. */ __( 'Performance (%s)', 'wpoptimizing' ), $strat ) ) . '</div>';
			echo '</div>';
			$labels = array(
				'lcp' => __( 'LCP', 'wpoptimizing' ),
				'inp' => __( 'INP', 'wpoptimizing' ),
				'cls' => __( 'CLS', 'wpoptimizing' ),
				'fcp' => __( 'FCP', 'wpoptimizing' ),
				'tbt' => __( 'TBT', 'wpoptimizing' ),
				'si'  => __( 'Speed Index', 'wpoptimizing' ),
			);
			$lab    = isset( $res['lab'] ) && is_array( $res['lab'] ) ? $res['lab'] : array();
			foreach ( $lab as $k => $v ) {
				if ( ! isset( $labels[ $k ] ) ) {
					continue;
				}
				echo '<div class="wpopt-card"><div class="wpopt-card-num">' . esc_html( (string) $v ) . '</div><div class="wpopt-card-label">' . esc_html( $labels[ $k ] ) . '</div></div>';
			}
			echo '</div>';
			if ( ! empty( $res['lcp_element'] ) && is_array( $res['lcp_element'] ) ) {
				echo '<p><strong>' . esc_html__( 'Largest element (LCP):', 'wpoptimizing' ) . '</strong> <code>' . esc_html( (string) ( $res['lcp_element']['snippet'] ?: $res['lcp_element']['selector'] ) ) . '</code></p>';
				$img = (string) ( $res['lcp_element']['image'] ?? '' );
			}
			if ( ! empty( $res['field'] ) && is_array( $res['field'] ) && ! empty( $res['field']['overall'] ) ) {
				echo '<p class="description">' . esc_html__( 'Field data (real visitors, last 28 days) is included when Google has enough traffic for your site.', 'wpoptimizing' ) . '</p>';
			}
			if ( ! empty( $res['ts'] ) ) {
				echo '<p class="description">' . esc_html(
					sprintf(
						/* translators: %s: human time-diff, e.g. "5 minutes". */
						__( 'Last tested %s ago.', 'wpoptimizing' ),
						human_time_diff( (int) $res['ts'], time() )
					)
				) . '</p>';
			}
		}

		$this->render_subsection_header( __( 'Measurement settings', 'wpoptimizing' ) );
		$this->render_psi_monitor_settings( $base, $nonce );

		// Optional API key (raises the keyless quota). Never printed back: the field stays empty
		// and only the last four characters are shown; an empty field keeps the saved key.
		$masked   = function_exists( 'wpoptimizing_psi_key_masked' ) ? wpoptimizing_psi_key_masked( wpoptimizing_psi_own_key() ) : '';
		$borrowed = function_exists( 'wpoptimizing_psi_key_from_main' ) && wpoptimizing_psi_key_from_main();
		echo '<form method="post" action="' . esc_url( $base ) . '" class="wpopt-prose">';
		echo '<input type="hidden" name="' . esc_attr( $this->nonce_field ) . '" value="' . esc_attr( $nonce ) . '" />';
		echo '<input type="hidden" name="tab" value="performance" />';
		// How to get one is in the help window behind the «?» (the same steps, only once).
		echo '<p><label for="wpopt_psi_key"><strong>' . esc_html__( 'PageSpeed API key (optional)', 'wpoptimizing' ) . '</strong></label> ' . $this->doc_link( 'wpopt-doc-pagespeed' ) . '<br />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- doc_link() returns pre-escaped markup.
		// type=password: it is a quota-bearing credential, so it should not sit in plain
		// sight on a shared screen. autocomplete=new-password stops browsers and password
		// managers from treating it as a login field.
		echo '<input type="password" id="wpopt_psi_key" aria-describedby="wpopt_psi_key-desc" name="wpopt_psi_key" class="regular-text" value="" placeholder="' . esc_attr( '' !== $masked ? $masked : '' ) . '" autocomplete="new-password" spellcheck="false" /></p>';
		if ( '' !== $masked ) {
			$key_desc = sprintf( /* translators: %s: the key with all but its last four characters hidden. */ __( 'A key is saved (%s). Leave the field empty to keep it.', 'wpoptimizing' ), $masked );
		} elseif ( $borrowed ) {
			$key_desc = sprintf( /* translators: %s: the main site's key with all but its last four characters hidden. */ __( 'This site uses the main site\'s key (%s). Save one here only if this site needs its own.', 'wpoptimizing' ), wpoptimizing_psi_key_masked( wpoptimizing_psi_key() ) );
		} else {
			$key_desc = __( 'Not required. A free Google API key gives this site its own quota; without one, tests share a quota with every other site and it often runs out.', 'wpoptimizing' );
		}
		echo '<p id="wpopt_psi_key-desc" class="description">' . esc_html( $key_desc ) . '</p>';
		if ( '' !== $masked ) {
			echo '<p><label><input type="checkbox" name="wpopt_psi_key_clear" value="1" /> ' . esc_html__( 'Delete the saved key', 'wpoptimizing' ) . '</label></p>';
		}
		submit_button( __( 'Save API key', 'wpoptimizing' ), 'primary wpopt-save-btn', 'wpopt_psi_key_save', false );
		echo ' ';
		submit_button( __( 'Test the connection', 'wpoptimizing' ), 'secondary', 'wpopt_psi_key_test', false );
		echo '</form>';
	}

	/**
	 * Human names of the PageSpeed categories.
	 *
	 * @return array<string,string>
	 */
	protected function psi_category_labels() {
		return array(
			'performance'    => __( 'Performance', 'wpoptimizing' ),
			'accessibility'  => __( 'Accessibility', 'wpoptimizing' ),
			'best-practices' => __( 'Best practices', 'wpoptimizing' ),
			'seo'            => __( 'SEO', 'wpoptimizing' ),
		);
	}

	/**
	 * Who fixes a finding, as a badge label.
	 *
	 * @param string $who plugin|theme|server|third|content|a11y|unknown.
	 * @return string
	 */
	protected function psi_who_label( $who ) {
		$labels = array(
			'plugin'  => __( 'WPOptimizing fixes it', 'wpoptimizing' ),
			'theme'   => __( 'Theme or page builder', 'wpoptimizing' ),
			'server'  => __( 'Server or hosting', 'wpoptimizing' ),
			'third'   => __( 'Third-party service', 'wpoptimizing' ),
			'content' => __( 'Content or SEO plugin', 'wpoptimizing' ),
			'a11y'    => __( 'Your site\'s markup', 'wpoptimizing' ),
		);
		return $labels[ $who ] ?? __( 'To review', 'wpoptimizing' );
	}

	/**
	 * The automatic PageSpeed measurement: settings, the four scores of every kind of page on
	 * both devices, the watches after each optimization, and what fails with who fixes it.
	 *
	 * @param string $base  Form action.
	 * @param string $nonce Nonce.
	 * @return void
	 */
	protected function render_psi_monitor( $base, $nonce ) {
		if ( ! function_exists( 'wpoptimizing_psi_monitor_state' ) ) {
			return;
		}
		$st      = wpoptimizing_psi_monitor_state();
		$has_key = '' !== wpoptimizing_psi_key();
		$names   = $this->psi_page_labels();
		$cats    = $this->psi_category_labels();
		if ( ! $has_key ) {
			echo '<div class="notice notice-warning inline wpopt-prose"><p>' . esc_html__( 'Without an API key only the home page is measured, and the quota is shared with every other site without a key, so tests often fail until the next day. With a free key every kind of page is measured.', 'wpoptimizing' ) . '</p></div>';
		}

		$this->render_subsection_header( __( 'Scores of every page', 'wpoptimizing' ) );
		$queued = count( $st['queue'] );
		if ( $queued ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %d: number of measurements waiting. */ _n( '%d measurement waiting; they run one a minute in the background.', '%d measurements waiting; they run one a minute in the background.', $queued, 'wpoptimizing' ), $queued ) ) . '</p>';
		}
		foreach ( array_slice( $st['errors'], 0, 3, true ) as $key => $err ) {
			list( $page, $device ) = array_pad( explode( '|', (string) $key ), 2, '' );
			echo '<div class="notice notice-error inline wpopt-prose"><p>' . esc_html( ( $names[ $page ] ?? $page ) . ' (' . ( 'desktop' === $device ? __( 'desktop', 'wpoptimizing' ) : __( 'mobile', 'wpoptimizing' ) ) . '): ' . (string) $err['message'] ) . '</p></div>';
		}


		if ( empty( $st['latest'] ) ) {
			echo '<p class="description">' . esc_html__( 'No page has been measured yet: switch on the automatic measurement below, or press «Measure all pages now».', 'wpoptimizing' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped wpopt-table-full"><thead><tr><th scope="col">' . esc_html__( 'Page', 'wpoptimizing' ) . '</th><th scope="col">' . esc_html__( 'Device', 'wpoptimizing' ) . '</th>';
		foreach ( $cats as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '<th scope="col">LCP</th><th scope="col">TBT</th><th scope="col">CLS</th><th scope="col">' . esc_html__( 'Measured', 'wpoptimizing' ) . '</th></tr></thead><tbody>';
		$latest = $st['latest'];
		ksort( $latest );
		foreach ( $latest as $res ) {
			echo '<tr><td><a href="' . esc_url( (string) $res['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $names[ $res['page'] ] ?? (string) $res['page'] ) . '</a></td>';
			echo '<td>' . esc_html( 'desktop' === $res['device'] ? __( 'desktop', 'wpoptimizing' ) : __( 'mobile', 'wpoptimizing' ) ) . '</td>';
			foreach ( array_keys( $cats ) as $cat ) {
				$score = $res['scores'][ $cat ] ?? null;
				echo '<td><span class="wpopt-psi-score--' . esc_attr( wpoptimizing_psi_grade( $score ) ) . '"><strong>' . esc_html( null === $score ? '—' : (string) (int) $score ) . '</strong></span></td>';
			}
			$m = (array) ( $res['metrics'] ?? array() );
			echo '<td>' . esc_html( isset( $m['lcp'] ) ? number_format_i18n( (float) $m['lcp'] / 1000, 1 ) . ' s' : '—' ) . '</td>';
			echo '<td>' . esc_html( isset( $m['tbt'] ) ? number_format_i18n( (float) $m['tbt'] ) . ' ms' : '—' ) . '</td>';
			echo '<td>' . esc_html( isset( $m['cls'] ) ? number_format_i18n( (float) $m['cls'], 3 ) : '—' ) . '</td>';
			echo '<td>' . esc_html( human_time_diff( (int) $res['ts'], time() ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$this->render_psi_findings( $latest );
	}

	/**
	 * Where a finding goes: «todo» (a setting of WPOptimizing that is off), «done» (that setting
	 * is already on), «other» (the theme, the server, a third party, the content) or «a11y».
	 *
	 * @param array $f Finding (wpoptimizing_psi_monitor_findings()).
	 * @return string
	 */
	protected function psi_finding_group( array $f ) {
		if ( in_array( 'accessibility', (array) $f['categories'], true ) ) {
			return 'a11y';
		}
		$advice = wpoptimizing_psi_audit_advice( (string) $f['id'], (string) ( $f['categories'][0] ?? '' ) );
		if ( 'plugin' !== $advice['who'] || wpoptimizing_psi_finding_external( $f, home_url( '/' ) ) ) {
			return 'other';
		}
		return true === wpoptimizing_psi_setting_active( $advice['setting'] ) ? 'done' : 'todo';
	}

	/**
	 * What fails, in four groups with a table each: what WPOptimizing can still switch on, what
	 * belongs to someone else, what is already switched on and accessibility.
	 *
	 * @param array $latest Latest results, keyed by "page|device".
	 * @return void
	 */
	protected function render_psi_findings( array $latest ) {
		$findings = wpoptimizing_psi_monitor_findings( $latest );
		if ( empty( $findings ) ) {
			echo '<p><span class="wpopt-status-badge wpopt-status-active">' . esc_html__( 'Nothing fails', 'wpoptimizing' ) . '</span></p>';
			return;
		}
		$groups = array(
			'todo'  => array(),
			'other' => array(),
			'done'  => array(),
			'a11y'  => array(),
		);
		foreach ( $findings as $f ) {
			$groups[ $this->psi_finding_group( $f ) ][] = $f;
		}
		$heads = array(
			'todo'  => array( __( 'What WPOptimizing can improve', 'wpoptimizing' ), __( 'Settings of the plugin that are still off and would fix these.', 'wpoptimizing' ) ),
			'other' => array( __( 'Outside WPOptimizing', 'wpoptimizing' ), __( 'The fix belongs to the theme, the server, a third-party service or the content: what to do and who does it.', 'wpoptimizing' ) ),
			'done'  => array( __( 'Already switched on', 'wpoptimizing' ), __( 'The setting that fixes these is already on. Google may have measured before you switched it on, or what is left comes from files the setting leaves out on purpose. Measure again to check.', 'wpoptimizing' ) ),
			'a11y'  => array( __( 'Accessibility: what to fix in the site', 'wpoptimizing' ), '' ),
		);
		foreach ( $groups as $group => $rows ) {
			if ( empty( $rows ) && 'todo' !== $group ) {
				continue;
			}
			$this->render_subsection_header( $heads[ $group ][0], $heads[ $group ][1] );
			if ( empty( $rows ) ) {
				echo '<p><span class="wpopt-status-badge wpopt-status-active">' . esc_html__( 'Nothing left to switch on', 'wpoptimizing' ) . '</span></p>';
				continue;
			}
			echo '<table class="widefat striped wpopt-table-full wpopt-psi-findings"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'What fails', 'wpoptimizing' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'What to do', 'wpoptimizing' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Pages', 'wpoptimizing' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $rows as $f ) {
				$this->render_psi_finding_row( $f, $group );
			}
			echo '</tbody></table>';
		}
	}

	/**
	 * One row of the findings table.
	 *
	 * @param array  $f     Finding.
	 * @param string $group Its group (psi_finding_group()).
	 * @return void
	 */
	protected function render_psi_finding_row( array $f, $group ) {
		$names  = $this->psi_page_labels();
		$cat    = in_array( 'accessibility', (array) $f['categories'], true ) ? 'accessibility' : (string) ( $f['categories'][0] ?? '' );
		$advice = wpoptimizing_psi_audit_advice( (string) $f['id'], $cat );
		$fix    = '' !== $advice['fix'] ? $advice['fix'] : wpoptimizing_psi_plain( (string) $f['description'] );
		$who    = $this->psi_who_label( $advice['who'] );
		if ( 'other' === $group && 'plugin' === $advice['who'] ) {
			// A setting of ours would fix it, but every file it points at is someone else's.
			$who = $this->psi_who_label( 'third' );
			$fix = __( 'What Google points at comes from another service (Cloudflare, Google, a chat…), not from your site: no setting of WordPress changes it.', 'wpoptimizing' );
		}

		echo '<tr><td><strong>' . esc_html( (string) $f['title'] ) . '</strong>';
		$display = wpoptimizing_psi_display_value( (string) $f['display'] );
		if ( '' !== $display ) {
			echo '<br /><span class="description">' . esc_html( $display ) . '</span>';
		}
		$items = array_slice( (array) $f['items'], 0, 5 );
		if ( $items ) {
			echo '<details class="wpopt-psi-items"><summary>' . esc_html( sprintf( /* translators: %d: number of files or elements. */ _n( '%d element', '%d elements', count( (array) $f['items'] ), 'wpoptimizing' ), count( (array) $f['items'] ) ) ) . '</summary><ul>';
			foreach ( $items as $it ) {
				$what = '' !== (string) $it['label'] ? (string) $it['label'] : ( '' !== (string) $it['url'] ? (string) $it['url'] : (string) $it['selector'] );
				echo '<li><code>' . esc_html( $what ) . '</code>';
				if ( '' !== (string) $it['selector'] && $what !== (string) $it['selector'] ) {
					echo '<br /><span class="description">' . esc_html( (string) $it['selector'] ) . '</span>';
				}
				echo '</li>';
			}
			echo '</ul></details>';
		}
		echo '</td><td>';
		if ( 'done' === $group ) {
			echo '<span class="wpopt-status-badge wpopt-status-active">' . esc_html__( 'Already on', 'wpoptimizing' ) . '</span>';
		} elseif ( 'a11y' !== $group ) {
			echo '<span class="wpopt-status-badge ' . esc_attr( 'todo' === $group ? 'wpopt-status-active' : 'wpopt-status-inactive' ) . '">' . esc_html( $who ) . '</span>';
		}
		echo ' ' . esc_html( $fix );
		$url = 'other' !== $group && '' !== $advice['setting'] ? wpoptimizing_psi_setting_url( $advice['setting'] ) : '';
		if ( '' !== $url ) {
			echo ' <a href="' . esc_url( $url ) . '">' . esc_html( 'done' === $group ? __( 'Review the setting', 'wpoptimizing' ) : __( 'Open the setting', 'wpoptimizing' ) ) . ' →</a>';
		} elseif ( 'todo' === $group && '' !== $advice['setting'] && function_exists( 'wpoptimizing_psi_setting_is_pro' ) && wpoptimizing_psi_setting_is_pro( $advice['setting'] ) ) {
			echo ' <span class="wpopt-status-badge wpopt-status-inactive">' . esc_html__( 'Fixed by WPOptimizing Pro', 'wpoptimizing' ) . '</span>';
		}
		echo '</td><td>';
		$pages = array();
		foreach ( (array) $f['pages'] as $pk ) {
			list( $page, $device ) = array_pad( explode( '|', (string) $pk ), 2, '' );
			$pages[]               = ( $names[ $page ] ?? $page ) . ' (' . ( 'desktop' === $device ? __( 'desktop', 'wpoptimizing' ) : __( 'mobile', 'wpoptimizing' ) ) . ')';
		}
		echo implode( '<br />', array_map( 'esc_html', $pages ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each part escaped.
		echo '</td></tr>';
	}

	/**
	 * The automatic measurement's settings, and «Measure all pages now».
	 *
	 * @param string $base  Form action.
	 * @param string $nonce Nonce.
	 * @return void
	 */
	protected function render_psi_monitor_settings( $base, $nonce ) {
		if ( ! function_exists( 'wpoptimizing_psi_monitor_settings' ) ) {
			return;
		}
		$settings = wpoptimizing_psi_monitor_settings();
		echo '<p class="description">' . esc_html__( 'Measures every kind of page of the site, on mobile and desktop, in the four PageSpeed categories, and tells you what fails, why, and the setting that fixes it. Only the public address of each page is sent, and only to Google.', 'wpoptimizing' ) . '</p>';
		echo '<form method="post" action="' . esc_url( $base ) . '" class="wpopt-prose">';
		echo '<input type="hidden" name="' . esc_attr( $this->nonce_field ) . '" value="' . esc_attr( $nonce ) . '" />';
		echo '<input type="hidden" name="tab" value="performance" />';
		echo '<p><label><input type="checkbox" name="wpopt_psi_auto" value="1"' . checked( $settings['auto'], true, false ) . ' /> ' . esc_html__( 'Measure automatically', 'wpoptimizing' ) . '</label> ';
		echo '<label for="wpopt_psi_freq" class="screen-reader-text">' . esc_html__( 'How often', 'wpoptimizing' ) . '</label>';
		echo '<select name="wpopt_psi_freq" id="wpopt_psi_freq"><option value="weekly"' . selected( $settings['freq'], 'weekly', false ) . '>' . esc_html__( 'every week', 'wpoptimizing' ) . '</option><option value="daily"' . selected( $settings['freq'], 'daily', false ) . '>' . esc_html__( 'every day', 'wpoptimizing' ) . '</option></select></p>';
		$psi_pro = false;
		if ( ! $psi_pro ) {
			$this->render_pro_note( __( 'Measuring again after each optimization, comparing before and after and warning when a score drops is part of Pro.', 'wpoptimizing' ) );
		}
		submit_button( __( 'Save settings', 'wpoptimizing' ), 'primary wpopt-save-btn', 'wpopt_psi_monitor_save', false );
		echo ' ';
		submit_button( __( 'Measure all pages now', 'wpoptimizing' ), 'secondary', 'wpopt_psi_sweep', false );
		echo '</form>';
	}

	/**
	 * Save the automatic measurement settings.
	 *
	 * @return void
	 */
	protected function save_psi_monitor() {
		if ( ! current_user_can( wpoptimizing_cap() ) ) {
			$this->cache_flash( __( 'You do not have permission.', 'wpoptimizing' ), 'error' );
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce verified by the shared action handler.
		$freq  = isset( $_REQUEST['wpopt_psi_freq'] ) ? sanitize_key( wp_unslash( $_REQUEST['wpopt_psi_freq'] ) ) : 'weekly';
		$watch = false;
		update_option(
			WPOPTIMIZING_PSI_MONITOR_SETTINGS,
			array(
				'auto'  => ! empty( $_REQUEST['wpopt_psi_auto'] ),
				'freq'  => in_array( $freq, array( 'daily', 'weekly' ), true ) ? $freq : 'weekly',
				'watch' => $watch,
			),
			false
		);
		// phpcs:enable
		wpoptimizing_psi_monitor_reschedule();
		$this->cache_flash( __( 'Automatic measurement saved.', 'wpoptimizing' ), 'updated' );
	}

	/**
	 * Queue a measurement of every page now.
	 *
	 * @return void
	 */
	protected function run_psi_sweep() {
		if ( ! current_user_can( wpoptimizing_cap() ) ) {
			$this->cache_flash( __( 'You do not have permission.', 'wpoptimizing' ), 'error' );
			return;
		}
		$n = wpoptimizing_psi_monitor_enqueue( 'manual' );
		spawn_cron();
		$this->cache_flash( sprintf( /* translators: %d: number of measurements. */ _n( '%d measurement queued: it runs in the background in the next minutes.', '%d measurements queued: they run in the background, one a minute.', $n, 'wpoptimizing' ), $n ), 'updated' );
	}

	/**
	 * Check the saved key with a real request.
	 *
	 * @return void
	 */
	protected function test_psi_key() {
		if ( ! current_user_can( wpoptimizing_cap() ) ) {
			$this->cache_flash( __( 'You do not have permission.', 'wpoptimizing' ), 'error' );
			return;
		}
		$res = wpoptimizing_psi_request( home_url( '/' ), 'mobile', array( 'seo' ) );
		if ( is_wp_error( $res ) ) {
			$this->cache_flash( sprintf( /* translators: %s: error message. */ __( 'The connection with PageSpeed Insights failed: %s', 'wpoptimizing' ), $res->get_error_message() ), 'error' );
			return;
		}
		$this->cache_flash(
			'' === wpoptimizing_psi_key()
				? __( 'PageSpeed Insights answered, without an API key (shared quota).', 'wpoptimizing' )
				: __( 'PageSpeed Insights answered with your API key.', 'wpoptimizing' ),
			'updated'
		);
	}

	/**
	 * Redis and MySQL, read from their own counters: findings when something is wrong, and the
	 * few figures that explain them.
	 *
	 * @return void
	 */
	protected function render_db_redis_health() {
		if ( ! function_exists( 'wpoptimizing_mysql_snapshot' ) ) {
			return;
		}
		$this->render_subsection_header(
			__( 'Database and Redis', 'wpoptimizing' ),
			__( 'What MySQL and, if you use it, Redis say about themselves: only what needs fixing, with the setting that fixes it. Most of these are changed by your host.', 'wpoptimizing' )
		);
		$mysql    = wpoptimizing_mysql_snapshot();
		$redis    = wpoptimizing_redis_info();
		$findings = wpoptimizing_mysql_findings( $mysql['vars'], $mysql['status'], (int) $mysql['innodb'] );
		if ( $redis ) {
			$findings = array_merge( wpoptimizing_redis_findings( $redis ), $findings );
		}
		if ( 'change' === ( $mysql['measured'] ?? '' ) ) {
			echo '<p class="description">' . esc_html__( 'A MySQL setting changed or the server restarted: its counters are measured again from now, and what depends on them is judged after an hour.', 'wpoptimizing' ) . '</p>';
		}
		if ( empty( $findings ) ) {
			echo '<p><span class="wpopt-status-badge wpopt-status-active">' . esc_html__( 'Nothing to fix', 'wpoptimizing' ) . '</span></p>';
		} else {
			echo '<ul class="wpopt-perf-findings">';
			foreach ( $findings as $f ) {
				$t     = wpoptimizing_server_finding_text( $f );
				$badge = 'high' === $f['severity'] ? 'wpopt-status-orphan' : 'wpopt-status-inactive';
				echo '<li><span class="wpopt-status-badge ' . esc_attr( $badge ) . '">' . esc_html( 'high' === $f['severity'] ? __( 'Important', 'wpoptimizing' ) : __( 'Worth a look', 'wpoptimizing' ) ) . '</span> <strong>' . esc_html( $t['title'] ) . '</strong><br /><span class="description">' . esc_html( $t['tip'] ) . '</span>';
				// The exact change, so whoever applies it does not have to work it out.
				$fix = function_exists( 'wpoptimizing_server_finding_fix' ) ? wpoptimizing_server_finding_fix( $f, (string) ( $mysql['vars']['version'] ?? '' ) ) : array();
				if ( ! empty( $fix['conf'] ) ) {
					echo '<br /><span class="description">' . sprintf(
						/* translators: %s: configuration file name, e.g. my.cnf. */
						esc_html__( 'In %s:', 'wpoptimizing' ),
						'<code>' . esc_html( $fix['file'] ) . '</code>'
					) . '</span><br /><code>' . implode( '</code><br /><code>', array_map( 'esc_html', $fix['conf'] ) ) . '</code>';
				}
				if ( ! empty( $fix['live'] ) ) {
					echo '<br /><span class="description">' . esc_html( empty( $fix['conf'] ) ? __( 'To find the cause:', 'wpoptimizing' ) : __( 'To apply it now, without a restart:', 'wpoptimizing' ) ) . '</span><br /><code>' . implode( '</code><br /><code>', array_map( 'esc_html', $fix['live'] ) ) . '</code>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}
		echo '<table class="widefat striped wpopt-table-full"><tbody>';
		$rows = array(
			__( 'Database server', 'wpoptimizing' )        => (string) ( $mysql['vars']['version'] ?? '—' ),
			__( 'InnoDB buffer pool', 'wpoptimizing' )     => isset( $mysql['vars']['innodb_buffer_pool_size'] ) ? size_format( (int) $mysql['vars']['innodb_buffer_pool_size'] ) : '—',
			__( 'Your InnoDB data', 'wpoptimizing' )       => size_format( (int) $mysql['innodb'] ),
			__( 'Connections used / max', 'wpoptimizing' ) => (int) ( $mysql['status']['max_used_connections'] ?? 0 ) . ' / ' . (int) ( $mysql['vars']['max_connections'] ?? 0 ),
		);
		if ( $redis ) {
			$hits                                  = (float) ( $redis['keyspace_hits'] ?? 0 );
			$misses                                = (float) ( $redis['keyspace_misses'] ?? 0 );
			$rows[ __( 'Redis', 'wpoptimizing' ) ] = (string) $redis['redis_version'];
			$rows[ __( 'Redis memory', 'wpoptimizing' ) ]          = size_format( (int) ( $redis['used_memory'] ?? 0 ) ) . ( ! empty( $redis['maxmemory'] ) ? ' / ' . size_format( (int) $redis['maxmemory'] ) : '' );
			$rows[ __( 'Redis eviction policy', 'wpoptimizing' ) ] = (string) ( $redis['maxmemory_policy'] ?? '—' );
			$rows[ __( 'Redis hit rate', 'wpoptimizing' ) ]        = ( $hits + $misses ) > 0 ? number_format_i18n( 100 * $hits / ( $hits + $misses ), 1 ) . ' %' : '—';
		}
		foreach ( $rows as $label => $value ) {
			printf( '<tr><th class="wpopt-th-label" scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( $value ) );
		}
		echo '</tbody></table>';
	}

	/**
	 * Human names of the kinds of page PageSpeed can test.
	 *
	 * @return array<string,string>
	 */
	protected function psi_page_labels() {
		return array(
			'home'    => __( 'Home page', 'wpoptimizing' ),
			'post'    => __( 'Latest post', 'wpoptimizing' ),
			'page'    => __( 'A page', 'wpoptimizing' ),
			'product' => __( 'Latest product', 'wpoptimizing' ),
			'shop'    => __( 'Shop', 'wpoptimizing' ),
			'archive' => __( 'Busiest category', 'wpoptimizing' ),
		);
	}

	/**
	 * The last tests, so a change can be judged against what came before it.
	 *
	 * @return void
	 */
	protected function render_psi_history() {
		$history = get_option( 'wpoptimizing_psi_history', array() );
		if ( ! is_array( $history ) || count( $history ) < 2 ) {
			return;
		}
		$names = $this->psi_page_labels();
		echo '<h4>' . esc_html__( 'Previous tests', 'wpoptimizing' ) . '</h4>';
		echo '<table class="widefat striped wpopt-table-full"><thead><tr><th scope="col">' . esc_html__( 'Date', 'wpoptimizing' ) . '</th><th scope="col">' . esc_html__( 'Page', 'wpoptimizing' ) . '</th><th scope="col">' . esc_html__( 'Device', 'wpoptimizing' ) . '</th><th scope="col">' . esc_html__( 'Score', 'wpoptimizing' ) . '</th><th scope="col">LCP</th><th scope="col">CLS</th><th scope="col">TBT</th></tr></thead><tbody>';
		foreach ( array_slice( $history, 0, 10 ) as $h ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( wpoptimizing_datetime( (int) $h['ts'] ) ),
				esc_html( $names[ $h['page'] ?? '' ] ?? (string) wp_parse_url( (string) $h['url'], PHP_URL_PATH ) ),
				esc_html( 'desktop' === ( $h['strategy'] ?? '' ) ? __( 'desktop', 'wpoptimizing' ) : __( 'mobile', 'wpoptimizing' ) ),
				esc_html( null === $h['score'] ? '—' : (string) (int) $h['score'] ),
				esc_html( null === $h['lcp'] ? '—' : number_format_i18n( (float) $h['lcp'] / 1000, 1 ) . ' s' ),
				esc_html( null === $h['cls'] ? '—' : number_format_i18n( (float) $h['cls'], 3 ) ),
				esc_html( null === $h['tbt'] ? '—' : number_format_i18n( (float) $h['tbt'] ) . ' ms' )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Real-visitor trend from the Chrome UX Report: the 75th percentile of LCP, INP and CLS over
	 * the last weeks, first and last period side by side.
	 *
	 * @param string $base  Form action.
	 * @param string $nonce Nonce.
	 * @return void
	 */
	protected function render_crux_history( $base, $nonce ) {
		if ( ! function_exists( 'wpoptimizing_crux_history_run' ) ) {
			return;
		}
		echo '<h4>' . esc_html__( 'Real visitors over time (Chrome UX Report)', 'wpoptimizing' ) . '</h4>';
		$crux = get_option( 'wpoptimizing_crux_history', array() );
		$span = is_array( $crux ) && ! empty( $crux['periods'] ) ? wpoptimizing_crux_history_span( $crux ) : null;
		if ( is_array( $crux ) && ! empty( $crux['periods'] ) && null === $span ) {
			// A history saved before empty ones were refused: say so instead of a table of dashes.
			echo '<p class="description">' . esc_html( wpoptimizing_crux_no_data_message() ) . '</p>';
		}
		if ( null !== $span ) {
			// The oldest and the newest windows that have data, not the first and last of the 25:
			// those can be empty while the weeks between are not.
			$periods              = array_values( (array) $crux['periods'] );
			list( $first, $last ) = $span;
			echo '<table class="widefat striped wpopt-table-full"><thead><tr><th scope="col"></th><th scope="col">' . esc_html( (string) $periods[ $first ] ) . '</th><th scope="col">' . esc_html( (string) $periods[ $last ] ) . '</th></tr></thead><tbody>';
			$fmt = static function ( $key, $v ) {
				if ( null === $v ) {
					return '—';
				}
				return 'cls' === $key ? number_format_i18n( (float) $v, 2 ) : number_format_i18n( (float) $v ) . ' ms';
			};
			foreach ( array(
				'lcp' => 'LCP',
				'inp' => 'INP',
				'cls' => 'CLS',
			) as $key => $label ) {
				if ( empty( $crux['metrics'][ $key ] ) ) {
					continue;
				}
				$series = array_values( (array) $crux['metrics'][ $key ] );
				printf( '<tr><th scope="row">%s</th><td>%s</td><td>%s</td></tr>', esc_html( $label ), esc_html( $fmt( $key, $series[ $first ] ?? null ) ), esc_html( $fmt( $key, $series[ $last ] ?? null ) ) );
			}
			echo '</tbody></table>';
			echo '<p class="description">' . esc_html__( 'Values are the 75th percentile of real Chrome visits to the whole site, in 28-day windows. Lower is better.', 'wpoptimizing' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( $base ) . '" class="wpopt-prose">';
		echo '<input type="hidden" name="' . esc_attr( $this->nonce_field ) . '" value="' . esc_attr( $nonce ) . '" />';
		echo '<input type="hidden" name="tab" value="performance" />';
		if ( '' === wpoptimizing_psi_key() ) {
			echo '<p class="description">' . esc_html__( 'Needs the API key below, with the Chrome UX Report API enabled for it in the Google Cloud console.', 'wpoptimizing' ) . '</p>';
		} else {
			submit_button( __( 'Load real-visitor history', 'wpoptimizing' ), 'secondary', 'wpopt_crux_run', false );
		}
		echo '</form>';
	}

	/**
	 * Fetch the CrUX history and flash the outcome.
	 *
	 * @return void
	 */
	protected function run_crux_history() {
		if ( ! current_user_can( wpoptimizing_cap() ) ) {
			$this->cache_flash( __( 'You do not have permission.', 'wpoptimizing' ), 'error' );
			return;
		}
		$res = wpoptimizing_crux_history_run();
		if ( is_wp_error( $res ) ) {
			$this->cache_flash( $res->get_error_message(), 'error' );
			return;
		}
		$this->cache_flash( __( 'Real-visitor history loaded.', 'wpoptimizing' ), 'updated' );
	}


	/**
	 * Run a PageSpeed Insights test and flash the outcome.
	 *
	 * @return void
	 */
	protected function run_pagespeed_test() {
		if ( ! current_user_can( wpoptimizing_cap() ) ) {
			$this->cache_flash( __( 'You do not have permission.', 'wpoptimizing' ), 'error' );
			return;
		}
		$strategy = isset( $_REQUEST['wpopt_psi_run'] ) ? sanitize_key( wp_unslash( $_REQUEST['wpopt_psi_run'] ) ) : 'mobile'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified by the shared action handler.
		$page     = isset( $_REQUEST['wpopt_psi_page'] ) ? sanitize_key( wp_unslash( $_REQUEST['wpopt_psi_page'] ) ) : 'home'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified by the shared action handler.
		$urls     = wpoptimizing_psi_template_urls();
		$res      = wpoptimizing_psi_run( $urls[ $page ] ?? home_url( '/' ), $strategy );
		if ( is_wp_error( $res ) ) {
			$this->cache_flash( sprintf( /* translators: %s: error message. */ __( 'PageSpeed test failed: %s', 'wpoptimizing' ), $res->get_error_message() ), 'error' );
			return;
		}
		$this->cache_flash( __( 'PageSpeed test completed.', 'wpoptimizing' ), 'updated' );
	}


	/**
	 * Save the optional PageSpeed API key.
	 *
	 * @return void
	 */
	protected function save_pagespeed_key() {
		if ( ! current_user_can( wpoptimizing_cap() ) ) {
			$this->cache_flash( __( 'You do not have permission.', 'wpoptimizing' ), 'error' );
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce verified by the shared action handler.
		if ( ! empty( $_REQUEST['wpopt_psi_key_clear'] ) ) {
			delete_option( 'wpoptimizing_psi_key' );
			$this->cache_flash( __( 'PageSpeed API key deleted.', 'wpoptimizing' ), 'updated' );
			return;
		}
		$key = isset( $_REQUEST['wpopt_psi_key'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['wpopt_psi_key'] ) ) : '';
		// phpcs:enable
		if ( '' === $key ) {
			$this->cache_flash( __( 'Nothing changed: the field was empty, so the saved key is kept.', 'wpoptimizing' ), 'updated' );
			return;
		}
		// A Google API key is letters, digits, dashes and underscores; anything else is a paste
		// gone wrong (a space, a quote, a URL).
		if ( 1 !== preg_match( '/^[A-Za-z0-9_\-]{20,100}$/', $key ) ) {
			$this->cache_flash( __( 'That does not look like a Google API key: copy it again, whole and without spaces.', 'wpoptimizing' ), 'error' );
			return;
		}
		update_option( 'wpoptimizing_psi_key', $key, false );
		$this->cache_flash( __( 'PageSpeed API key saved.', 'wpoptimizing' ), 'updated' );
	}

	/**
	 * Render the CSS/JS minification panel (Fase 3a): status/conflict + toggles.
	 *
	 * @return void
	 */
	protected function render_asset_optimize_panel() {
		if ( ! function_exists( 'wpoptimizing_assetmin_options' ) ) {
			return;
		}
		$opt      = wpoptimizing_assetmin_options();
		$conflict = wpoptimizing_assetmin_conflict();
		$nonce    = wp_create_nonce( $this->nonce_action );
		$base_url = add_query_arg(
			array(
				'page' => 'wpoptimizing',
				'tab'  => 'frontend',
				'fsec' => 'assets',
			),
			admin_url( 'admin.php' )
		);
		$this->render_subsection_header(
			__( 'CSS & JavaScript minification', 'wpoptimizing' ),
			__( 'Serves minified copies of your local CSS and JS so they download faster. Safe and free: already-minified, external and excluded files are left untouched, and it never runs alongside another optimizer.', 'wpoptimizing' )
		);
		if ( '' !== $conflict ) {
			echo '<div class="notice notice-warning inline wpopt-prose"><p>'
				. esc_html(
					sprintf(
						/* translators: %s: detected asset-optimizer plugin name. */
						__( 'Another asset optimizer is active (%s). WPOptimizing minification stays off to avoid conflicts.', 'wpoptimizing' ),
						$conflict
					)
				)
				. '</p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( $base_url ) . '" class="wpopt-prose">';
		echo '<input type="hidden" name="' . esc_attr( $this->nonce_field ) . '" value="' . esc_attr( $nonce ) . '" />';
		echo '<input type="hidden" name="tab" value="performance" />';
		printf( '<p><label><input type="checkbox" name="wpopt_am_css" value="1" %s /> %s</label></p>', checked( ! empty( $opt['minify_css'] ), true, false ), esc_html__( 'Minify CSS', 'wpoptimizing' ) );
		printf( '<p><label><input type="checkbox" name="wpopt_am_js" value="1" %s /> %s</label></p>', checked( ! empty( $opt['minify_js'] ), true, false ), esc_html__( 'Minify JavaScript', 'wpoptimizing' ) );
		$this->render_test_mode_toggle( 'name="wpopt_am_test" value="1"', ! empty( $opt['test_mode'] ) );
		$excl = implode( "\n", (array) ( isset( $opt['exclude'] ) ? $opt['exclude'] : array() ) );
		echo '<p><label for="wpopt_am_exclude"><strong>' . esc_html__( 'Exclude these handles or URL fragments (one per line)', 'wpoptimizing' ) . '</strong></label><br />';
		echo '<textarea id="wpopt_am_exclude" name="wpopt_am_exclude" rows="3" class="large-text code">' . esc_textarea( $excl ) . '</textarea></p>';

		// Fase 3b — Defer JavaScript (premium). Lite has neither the controls nor the saver.
		$is_premium = false;
		submit_button( __( 'Save settings', 'wpoptimizing' ), 'primary wpopt-save-btn', 'wpopt_assetmin_save', false );
		echo '</form>';
		if ( ! $is_premium ) {
			// Lite: una nota neutra, sin candado; el enlace a Pro lo añade render_pro_note().
			$pro_note_text = __( 'JavaScript deferral, asynchronous CSS loading and inlined critical CSS are not included in this plugin.', 'wpoptimizing' );
			$this->render_pro_note( $pro_note_text );
		}
	}



	/**
	 * Persist the CSS/JS minification settings and clear the minified cache.
	 *
	 * @return void
	 */
	protected function save_asset_optimize() {
		if ( ! current_user_can( wpoptimizing_cap() ) ) {
			$this->cache_flash( __( 'You do not have permission.', 'wpoptimizing' ), 'error' );
			return;
		}
		$opt               = (array) get_option( 'wpoptimizing_asset_optimize', array() );
		$opt['minify_css'] = isset( $_REQUEST['wpopt_am_css'] );  // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified by the shared action handler.
		$opt['minify_js']  = isset( $_REQUEST['wpopt_am_js'] );   // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$opt['test_mode']  = isset( $_REQUEST['wpopt_am_test'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw               = isset( $_REQUEST['wpopt_am_exclude'] ) ? (string) wp_unslash( $_REQUEST['wpopt_am_exclude'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized on the next line (split + sanitize_text_field).
		$opt['exclude']    = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'trim', (array) preg_split( '/[\r\n]+/', $raw ) ) ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- our own settings key, not a WP_Query/get_posts() argument.
		update_option( 'wpoptimizing_asset_optimize', $opt, true );
		if ( function_exists( 'wpoptimizing_assetmin_clear' ) ) {
			wpoptimizing_assetmin_clear();
		}
		$this->cache_flash( __( 'Minification settings saved.', 'wpoptimizing' ), 'updated' );
	}


	/**
	 * What a server lever does when another plugin's drop-in holds the slot.
	 *
	 * «Enable now» only ever asked to install, so with Redis Object Cache's object-cache.php or
	 * Query Monitor's db.php in place it answered «WPOptimizing will not overwrite it» and nothing
	 * happened, also after choosing ours in Settings > Compatibility; and a working Redis showed
	 * as a missing cache (the WP Total Updater site, 27/10/2026). When the slot can be
	 * taken, the button replaces it, keeping the original, after the same warning as the Cache
	 * tab. When it cannot and another persistent cache is working, the lever is done.
	 *
	 * @param string $kind  'object' | 'db'.
	 * @param string $field Replace action field.
	 * @return array Lever spec keys to override.
	 */
	protected function perf_lever_foreign_dropin( $kind, $field ) {
		if ( ! function_exists( 'wpoptimizing_dropin_path' ) || ! function_exists( 'wpoptimizing_dropin_owner' ) ) {
			return array();
		}
		$path   = wpoptimizing_dropin_path( $kind );
		$marker = 'db' === $kind ? 'WPOPT_DB_DROPIN' : 'WPOPT_OBJECT_CACHE';
		if ( '' === $path || ! file_exists( $path ) || $this->dropin_is_ours( $path, $marker ) ) {
			return array();
		}
		$owner = wpoptimizing_dropin_owner( $path );
		$name  = '' !== (string) $owner['name'] ? (string) $owner['name'] : __( 'the other plugin', 'wpoptimizing' );
		$can   = wpoptimizing_dropin_can_replace( $kind, $owner );
		if ( $can['ok'] ) {
			return array(
				'action_field' => $field,
				'confirm'      => sprintf(
					/* translators: 1: file name, 2: plugin name. */
					__( 'WPOptimizing can take its place: the current %1$s is kept and put back when you disable this. Meanwhile, whatever %2$s does with that file stops.', 'wpoptimizing' ),
					basename( $path ),
					$name
				),
			);
		}
		if ( 'object' === $kind && function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return array(
				'done'       => true,
				/* translators: %s: plugin name. */
				'done_label' => sprintf( __( 'Active with %s', 'wpoptimizing' ), $name ),
			);
		}
		return array();
	}

	/**
	 * Render one assistant lever row: a status marker, title/description, and either a
	 * one-click action form (reusing an existing handler via $action_field) or, for
	 * guidance-only items, no button.
	 *
	 * @param array $a Lever spec.
	 * @return void
	 */
	protected function render_perf_lever( array $a ) {
		$done     = ! empty( $a['done'] );
		$guidance = ! empty( $a['guidance'] );
		$state    = $done ? 'done' : ( $guidance ? 'info' : 'todo' );

		echo '<li class="wpopt-perf-lever wpopt-perf-lever--' . esc_attr( $state ) . '">';
		echo wpoptimizing_icon( $done ? 'yes-alt' : ( $guidance ? 'info-outline' : 'warning' ), 'wpopt-perf-lever-mark' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wpoptimizing_icon() escapes.
		echo '<span class="wpopt-perf-lever-body">';
		echo '<strong class="wpopt-perf-lever-title">' . esc_html( (string) $a['title'] ) . '</strong>';
		echo '<span class="wpopt-perf-lever-desc">' . esc_html( (string) $a['desc'] ) . '</span>';
		echo '</span>';

		echo '<span class="wpopt-perf-lever-action">';
		if ( $done ) {
			echo '<span class="wpopt-perf-lever-ok">' . esc_html( isset( $a['done_label'] ) ? (string) $a['done_label'] : __( 'Done', 'wpoptimizing' ) ) . '</span>';
		} elseif ( ! $guidance && ! empty( $a['action_field'] ) ) {
			$confirm = isset( $a['confirm'] ) ? ' onclick="return confirm(' . esc_attr( wp_json_encode( (string) $a['confirm'] ) ) . ')"' : '';
			echo '<form method="post" action="' . esc_url( (string) $a['base'] ) . '" class="wpopt-perf-lever-form">';
			echo '<input type="hidden" name="' . esc_attr( $this->nonce_field ) . '" value="' . esc_attr( (string) $a['nonce'] ) . '" />';
			echo '<input type="hidden" name="tab" value="performance" />';
			echo '<input type="hidden" name="wpopt_return_tab" value="performance" />';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $confirm is built from esc_attr(wp_json_encode()).
			echo '<button type="submit" name="' . esc_attr( (string) $a['action_field'] ) . '" value="' . esc_attr( isset( $a['action_value'] ) ? (string) $a['action_value'] : '1' ) . '" class="button button-primary"' . $confirm . '>' . esc_html( (string) $a['action_label'] ) . '</button>';
			echo '</form>';
		} else {
			echo '<span class="wpopt-perf-lever-guide">' . esc_html__( 'Manual step', 'wpoptimizing' ) . '</span>';
		}
		echo '</span>';
		echo '</li>';
	}

	/**
	 * One-click Heartbeat change from the Performance assistant. Safe partial update:
	 * reads the stored cache settings, changes only the heartbeat key, saves. Verified
	 * by maybe_handle_post's shared nonce before this runs.
	 *
	 * @param string $mode default|slow|off
	 * @return void
	 */
	protected function apply_heartbeat_mode( $mode ) {
		$mode = in_array( $mode, array( 'default', 'slow', 'off' ), true ) ? $mode : 'off';
		if ( ! method_exists( $this, 'get_cache_settings' ) ) {
			return;
		}
		$settings = $this->get_cache_settings();
		// The lever is a preset: it sets every zone (admin-cache.php).
		$settings = function_exists( 'wpoptimizing_heartbeat_with_preset' ) ? wpoptimizing_heartbeat_with_preset( $settings, $mode ) : array_merge( $settings, array( 'heartbeat' => $mode ) );
		update_option( 'wpoptimizing_cache_settings', $settings, false );
		if ( function_exists( 'wpoptimizing_audit_log' ) ) {
			wpoptimizing_audit_log( 'heartbeat_set', array( 'mode' => $mode ) );
		}
		set_transient(
			'wpoptimizing_flash',
			array(
				'code' => 'wpoptimizing_perf',
				'msg'  => ( 'off' === $mode ) ? __( 'Heartbeat disabled.', 'wpoptimizing' ) : __( 'Heartbeat updated.', 'wpoptimizing' ),
				'type' => 'updated',
			),
			60
		);
	}
}
