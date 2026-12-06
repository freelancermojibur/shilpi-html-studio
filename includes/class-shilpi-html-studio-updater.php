<?php
/**
 * Automatic updates, served from shilpibuilder.com.
 *
 * The plugin is free and is not distributed through WordPress.org, so nothing
 * would ever tell a site that a new version exists. This class is the whole of
 * that mechanism: it asks one endpoint what the current release is, hands the
 * answer to WordPress in the shape core expects, and stays quiet otherwise.
 *
 * It uses the `Update URI` header and the `update_plugins_{$hostname}` filter
 * introduced in WordPress 5.8 rather than hijacking the update transient. That
 * is the supported route: core sees the header, skips WordPress.org for this
 * plugin entirely, and calls exactly one filter — ours.
 *
 * No licence key, no phone-home of site data beyond what an update check needs
 * (the installed version, and the WordPress and PHP versions, so the server can
 * withhold a release that would not run here).
 *
 * @package Shilpi_HTML_Studio
 */

defined( 'ABSPATH' ) || exit;

/**
 * The update client.
 */
final class Shilpi_HTML_Studio_Updater {

	/** The host in the plugin's Update URI header. Must match it exactly. */
	const HOST = 'shilpibuilder.com';

	/** Where release metadata comes from. */
	const ENDPOINT = 'https://shilpibuilder.com/wp-json/shilpi/v1/plugin-update/shilpi-html-studio';

	/** Transient holding the last answer. */
	const CACHE_KEY = 'shilpi_html_studio_update_response';

	/** How long a good answer is trusted, in seconds. */
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'update_plugins_' . self::HOST, array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'site_transient_update_plugins', array( __CLASS__, 'declare_supported' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ), 10, 0 );
		add_action( 'admin_post_shilpi_html_studio_check_updates', array( __CLASS__, 'check_now' ) );
	}

	/**
	 * Tell WordPress this plugin has a working update source.
	 *
	 * Core decides whether to offer the "Enable auto-updates" link by looking for
	 * the plugin in the update transient — in `response` when an update is due,
	 * or in `no_update` when it is current. A plugin updated from its own server
	 * appears in neither while it is up to date, so the column sat empty and the
	 * site owner had no way to switch automatic updates on. Adding the row is the
	 * whole fix; it offers no update, it only says where one would come from.
	 *
	 * @param mixed $transient The update transient.
	 * @return mixed
	 */
	public static function declare_supported( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$file = self::basename();

		if ( isset( $transient->response[ $file ] ) ) {
			return $transient;
		}

		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		if ( isset( $transient->no_update[ $file ] ) ) {
			return $transient;
		}

		$transient->no_update[ $file ] = (object) array(
			'id'            => self::HOST . '/shilpi-html-studio',
			'slug'          => 'shilpi-html-studio',
			'plugin'        => $file,
			'new_version'   => SHILPI_HTML_STUDIO_VERSION,
			'url'           => 'https://shilpibuilder.com/plugins/',
			'package'       => '',
			'icons'         => array(),
			'banners'       => array(),
			'banners_rtl'   => array(),
			'requires_php'  => '8.0',
		);

		return $transient;
	}

	/**
	 * This plugin's basename, e.g. shilpi-html-studio/shilpi-html-studio.php.
	 *
	 * @return string
	 */
	public static function basename() {
		return plugin_basename( SHILPI_HTML_STUDIO_FILE );
	}

	/**
	 * Answer core's update check.
	 *
	 * @param array|false $update      The update offer so far, or false.
	 * @param array       $plugin_data The plugin's headers.
	 * @param string      $plugin_file The plugin's basename.
	 * @return array|false
	 */
	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( self::basename() !== $plugin_file ) {
			return $update;
		}

		$release = self::release();

		if ( ! is_array( $release ) || empty( $release['version'] ) || empty( $release['package'] ) ) {
			return $update;
		}

		/* Only a package served over HTTPS is ever offered for install. */
		if ( 'https' !== wp_parse_url( (string) $release['package'], PHP_URL_SCHEME ) ) {
			return $update;
		}

		if ( ! version_compare( $release['version'], SHILPI_HTML_STUDIO_VERSION, '>' ) ) {
			return $update;
		}

		return array(
			'id'           => self::HOST . '/shilpi-html-studio',
			'slug'         => 'shilpi-html-studio',
			'plugin'       => $plugin_file,
			'version'      => $release['version'],
			'new_version'  => $release['version'],
			'url'          => isset( $release['homepage'] ) ? $release['homepage'] : 'https://shilpibuilder.com/',
			'package'      => $release['package'],
			'tested'       => isset( $release['tested'] ) ? $release['tested'] : '',
			'requires'     => isset( $release['requires'] ) ? $release['requires'] : '',
			'requires_php' => isset( $release['requires_php'] ) ? $release['requires_php'] : '',
			'icons'        => isset( $release['icons'] ) && is_array( $release['icons'] ) ? $release['icons'] : array(),
			'banners'      => isset( $release['banners'] ) && is_array( $release['banners'] ) ? $release['banners'] : array(),
		);
	}

	/**
	 * Fill the "View details" screen from the same release data.
	 *
	 * @param false|object|array $result The result object or array.
	 * @param string             $action The API action being performed.
	 * @param object             $args   API arguments.
	 * @return false|object|array
	 */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || 'shilpi-html-studio' !== $args->slug ) {
			return $result;
		}

		$release = self::release();

		if ( ! is_array( $release ) || empty( $release['version'] ) ) {
			return $result;
		}

		$sections = isset( $release['sections'] ) && is_array( $release['sections'] ) ? $release['sections'] : array();

		$info = array(
			'name'           => 'Shilpi HTML Studio',
			'slug'           => 'shilpi-html-studio',
			'version'        => $release['version'],
			'author'         => '<a href="https://shilpibuilder.com/">Shilpi</a>',
			'homepage'       => isset( $release['homepage'] ) ? $release['homepage'] : 'https://shilpibuilder.com/',
			'download_link'  => isset( $release['package'] ) ? $release['package'] : '',
			'trunk'          => isset( $release['package'] ) ? $release['package'] : '',
			'requires'       => isset( $release['requires'] ) ? $release['requires'] : '',
			'tested'         => isset( $release['tested'] ) ? $release['tested'] : '',
			'requires_php'   => isset( $release['requires_php'] ) ? $release['requires_php'] : '',
			'last_updated'   => isset( $release['last_updated'] ) ? $release['last_updated'] : '',
			'sections'       => array_map( 'wp_kses_post', $sections ),
			'banners'        => isset( $release['banners'] ) && is_array( $release['banners'] ) ? $release['banners'] : array(),
			'icons'          => isset( $release['icons'] ) && is_array( $release['icons'] ) ? $release['icons'] : array(),
			'external'       => true,
		);

		return (object) $info;
	}

	/**
	 * A "Check for updates" link on the Plugins screen.
	 *
	 * @param string[] $links Row meta links.
	 * @param string   $file  Plugin basename.
	 * @return string[]
	 */
	public static function row_meta( $links, $file ) {
		if ( self::basename() !== $file || ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}

		$url = wp_nonce_url( admin_url( 'admin-post.php?action=shilpi_html_studio_check_updates' ), 'shilpi_html_studio_check_updates' );

		$links[] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $url ),
			esc_html__( 'Check for updates', 'shilpi-html-studio' )
		);

		return $links;
	}

	/**
	 * Handle that link: drop the cache and let core look again.
	 *
	 * @return void
	 */
	public static function check_now() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to check for updates.', 'shilpi-html-studio' ) );
		}

		check_admin_referer( 'shilpi_html_studio_check_updates' );

		self::flush();

		/*
		 * Both caches, in this order.
		 *
		 * wp_update_plugins() returns early while WordPress's own update
		 * transient is still fresh, and the `update_plugins_{$hostname}` filter
		 * this class hangs on runs inside that function — so dropping only our
		 * cached feed left the button doing nothing for up to twelve hours.
		 */
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();

		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Forget the cached answer.
	 *
	 * @return void
	 */
	public static function flush() {
		delete_site_transient( self::CACHE_KEY );
	}

	/**
	 * The current release, from cache or from the server.
	 *
	 * A failed request is cached briefly too, as `false`, so a site whose
	 * network is down does not retry the endpoint on every admin page load.
	 *
	 * @return array|false
	 */
	private static function release() {
		$cached = get_site_transient( self::CACHE_KEY );

		if ( false !== $cached ) {
			return is_array( $cached ) ? $cached : false;
		}

		$response = wp_remote_get(
			add_query_arg(
				array(
					'version' => SHILPI_HTML_STUDIO_VERSION,
					'wp'      => get_bloginfo( 'version' ),
					'php'     => PHP_VERSION,
				),
				self::ENDPOINT
			),
			array(
				'timeout'    => 10,
				'user-agent' => 'ShilpiHTMLStudio/' . SHILPI_HTML_STUDIO_VERSION . '; ' . home_url( '/' ),
				'headers'    => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient( self::CACHE_KEY, 'none', HOUR_IN_SECONDS );

			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) || empty( $body['version'] ) ) {
			set_site_transient( self::CACHE_KEY, 'none', HOUR_IN_SECONDS );

			return false;
		}

		set_site_transient( self::CACHE_KEY, $body, self::CACHE_TTL );

		return $body;
	}
}
