<?php
/**
 * Images outside the media library: the theme's images, a page builder's or a gallery
 * plugin's own folders. They are served on every page and never go through the uploads
 * optimization. The folders are chosen by hand under wp-content; their JPEG and PNG files are
 * recompressed in place with the same settings as the library, backup-first and reversible,
 * and never resized (a theme image has the size its CSS expects).
 *
 * Backups and the «already done» log are our own, keyed by the path under wp-content: the
 * library's are keyed by the path under uploads, and its restore writes back under uploads.
 *
 * On a network these folders are shared by every site: only the main site, and only a network
 * administrator, may choose them and run it.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

