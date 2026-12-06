<?php
/**
 * Plugin Name:       Shilpi HTML Studio
 * Plugin URI:        https://shilpibuilder.com/
 * Update URI:        https://shilpibuilder.com/plugins/shilpi-html-studio
 * Description:       Import, stage, audit, visually edit, render and export complete static HTML projects without ever editing the uploaded files. Includes MCP tools and an AI skill for Shilpi.
 * Version:           1.4.1
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Shilpi
 * Author URI:        https://shilpibuilder.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shilpi-html-studio
 *
 * @package Shilpi_HTML_Studio
 */

defined( 'ABSPATH' ) || exit;

define( 'SHILPI_HTML_STUDIO_VERSION', '1.4.1' );
define( 'SHILPI_HTML_STUDIO_FILE', __FILE__ );
define( 'SHILPI_HTML_STUDIO_DIR', plugin_dir_path( __FILE__ ) );
define( 'SHILPI_HTML_STUDIO_URL', plugin_dir_url( __FILE__ ) );

require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-updater.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-packages.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-util.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-store.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-audit.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-staging.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-service.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-dynamic.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-mcp.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-skill.php';
require_once SHILPI_HTML_STUDIO_DIR . 'includes/class-shilpi-html-studio-admin.php';

/** Boot after the active theme has registered Shilpi's integration APIs. */
function shilpi_html_packages_boot() {
	// Not hosted on WordPress.org, so WordPress does not find the translations on its own.
	load_plugin_textdomain( 'shilpi-html-studio', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound

	if ( ! class_exists( 'Shilpi' ) || ! class_exists( 'Shilpi_Builder' ) ) {
		if ( is_admin() ) {
			add_action( 'admin_notices', 'shilpi_html_packages_dependency_notice' );
		}
		return;
	}

	Shilpi_HTML_Packages::register();
	add_action( 'init', array( 'Shilpi_HTML_Studio_Dynamic', 'upgrade' ), 20 );
	Shilpi_HTML_Studio_Staging::register();
	Shilpi_HTML_Studio_MCP::boot();
	Shilpi_HTML_Studio_Skill::boot();
	add_action( 'shilpi_html_studio_delete_export', array( 'Shilpi_HTML_Studio_Service', 'delete_export' ) );

	if ( is_admin() ) {
		Shilpi_HTML_Studio_Admin::register();
		add_action( 'admin_menu', 'shilpi_html_packages_admin_menu', 99 );
	}
}
add_action( 'after_setup_theme', 'shilpi_html_packages_boot', 20 );

// Updates come from shilpibuilder.com, with or without the theme.
Shilpi_HTML_Studio_Updater::boot();

/** Add the package manager to the Shilpi menu owned by the theme. */
function shilpi_html_packages_admin_menu() {
	add_submenu_page(
		'shilpi',
		__( 'Shilpi HTML Studio', 'shilpi-html-studio' ),
		__( 'HTML Studio', 'shilpi-html-studio' ),
		'manage_options',
		Shilpi_HTML_Packages::PAGE_SLUG,
		array( 'Shilpi_HTML_Packages', 'render_admin_page' ),
		2
	);
}

/** Explain why the plugin is dormant when the Shilpi theme is unavailable. */
function shilpi_html_packages_dependency_notice() {
	if ( current_user_can( 'activate_plugins' ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Shilpi HTML Studio requires the Shilpi theme to be active.', 'shilpi-html-studio' ) . '</p></div>';
	}
}

/** Remove the staging clean-up event on deactivation. */
function shilpi_html_studio_deactivate() {
	wp_clear_scheduled_hook( 'shilpi_html_studio_purge_staging' );
}
register_deactivation_hook( __FILE__, 'shilpi_html_studio_deactivate' );
