<?php
/**
 * Bulk image optimization as a background job: optimize originals, generate WebP/AVIF copies,
 * and their undos.
 *
 * WHY. The bulk passes used to be a loop in the browser: one AJAX request per batch of 5-8
 * images, each one walking the whole uploads folder from the start to find the next ones. On a
 * library of tens of thousands of images every request walked further than the one before, until
 * one hit the host's time limit; the loop had no retry, so it stopped there, and closing the tab
 * stopped it too (FACTOORIA, 02/12/2026). An image that always failed was never written down
 * either, so it stayed first in line, and a batch made only of those ended the run as «done».
 *
 * HOW. The button only starts the job. The server works on it in slices of a few seconds, the way
 * the analysis runs its stages (scan-engine.php): each slice queues the next one (Action
 * Scheduler, or WP-Cron nudged with spawn_cron), and the screen's status poll moves it on when
 * WP-Cron does not run on the host. A watchdog event every five minutes picks up a job whose
 * worker died, with nobody watching.
 *  - Where it goes on: a cursor (folder index + last file name, folders and files in name order)
 *    instead of a walk from the start, so each slice costs the same on the first image and on the
 *    millionth.
 *  - What it already did: the logs of processed images, read for the current folder only, so
 *    memory does not grow with the library.
 *  - An image that kills PHP (out of memory on a huge file): its name is saved before it is
 *    opened; the next slice finds it there, marks it failed and goes past it.
 *  - The server's load: the same limit as the automatic cleanup (50 % of the CPU by default);
 *    above it the job waits and goes on when the load is under it again.
 *
 * @package WPOptimizing
 * @since   0.1.0
 */

defined( 'ABSPATH' ) || exit;

