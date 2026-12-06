<?php
/**
 * Plugin Name:       Tedasuke Import Fixes for Movable Type
 * Description:       Fixes what the Movable Type and TypePad Importer leaves behind: puts back the entries' tags (the importer turns the meta keywords into tags instead) and the paragraphs of entries written with Convert Line Breaks, sends old entry URLs to the new posts with a 301 redirect, and lists posts still using images on the old server.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            tedasuke
 * Author URI:        https://profiles.wordpress.org/tedasuke/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tedasuke-import-fixes-for-movable-type
 *
 * @package Tedasuke_Import_Fixes_For_Movable_Type
 */

defined( 'ABSPATH' ) || exit;

define( 'TDKMT_VERSION', '1.0.0' );
define( 'TDKMT_FILE', __FILE__ );
define( 'TDKMT_DIR', plugin_dir_path( __FILE__ ) );

require_once TDKMT_DIR . 'includes/class-tdkmt-export-parser.php';
require_once TDKMT_DIR . 'includes/class-tdkmt-settings.php';
require_once TDKMT_DIR . 'includes/class-tdkmt-tag-fixer.php';
require_once TDKMT_DIR . 'includes/class-tdkmt-body-fixer.php';
require_once TDKMT_DIR . 'includes/class-tdkmt-redirects.php';
require_once TDKMT_DIR . 'includes/class-tdkmt-scanner.php';

TDKMT_Redirects::register();

if ( is_admin() ) {
	require_once TDKMT_DIR . 'includes/class-tdkmt-admin.php';
	TDKMT_Admin::register();
}
