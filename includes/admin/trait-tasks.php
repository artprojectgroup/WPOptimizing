<?php
/**
 * History & recovery › Background tasks: every process working in the background, with its
 * progress, the link to its screen and Stop (includes/background-tasks.php).
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * The background tasks screen.
 */
trait WPOptimizing_Tasks_Trait {

	/**
	 * Draws the screen. The same script as the notice keeps it up to date.
	 *
	 * @return void
	 */
	protected function render_tasks_tab() {
		$this->render_section_header(
			__( 'Background tasks', 'wpoptimizing' ),
			__( 'What WPOptimizing is doing on its own right now: analyses, image optimization, cache preload, measurements, table rebuilds, cleanups and the rest of its long processes. They run in the background, so you can close the page; each one can be followed in its own screen and stopped from here.', 'wpoptimizing' ),
			array(
				'icon' => 'update',
				'doc'  => 'wpopt-doc-cron',
			)
		);
		$tasks = function_exists( 'wpoptimizing_background_tasks' ) ? wpoptimizing_background_tasks() : array();
		echo '<div class="wpopt-tasks wpopt-tasks-all" data-mode="all"><div class="wpopt-tasks-rows"></div>';
		echo '<p class="description wpopt-tasks-empty"' . ( $tasks ? ' hidden' : '' ) . '>' . esc_html__( 'Nothing is running in the background right now.', 'wpoptimizing' ) . '</p></div>';
		if ( function_exists( 'wpoptimizing_tasks_print_script' ) ) {
			wpoptimizing_tasks_print_script( $tasks );
		}
	}
}
