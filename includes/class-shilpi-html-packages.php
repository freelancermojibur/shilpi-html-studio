<?php
/**
 * Portable, zero-rewrite HTML packages.
 *
 * A package keeps an ordinary static project exactly as it was authored. Files
 * are copied into one managed uploads directory, and each HTML document gets a
 * WordPress page that renders the source file. A request-time <base> element
 * makes HTML and inline-style paths start in that directory; linked stylesheets
 * keep resolving their own url(...) values relative to themselves. No source
 * file and no CSS declaration needs a WordPress-specific URL.
 *
 * @package Shilpi_HTML_Studio
 * @since   1.10.0
 */

defined( 'ABSPATH' ) || exit;

/** Manage imported static HTML projects and their WordPress page routes. */
class Shilpi_HTML_Packages {

	const FORMAT         = 'shilpi/html-package';
	const FORMAT_VERSION = 1;
	const POST_TYPE      = 'shilpi_html_pack';
	const PAGE_SLUG      = 'shilpi-html-packages';
	const IMPORT_ACTION  = 'shilpi_import_html_package';
	const EXPORT_ACTION  = 'shilpi_export_html_package';
	const DELETE_ACTION  = 'shilpi_delete_html_package';
	const NONCE           = 'shilpi_html_packages';
	const MANIFEST        = 'shilpi-package.json';

	const META_STORAGE    = '_shilpi_html_pack_storage';
	const META_PAGES      = '_shilpi_html_pack_pages';
	const META_ENTRY      = '_shilpi_html_pack_entry';
	const META_AUTO_FORMS = '_shilpi_html_pack_auto_forms';
	const META_FINGERPRINT = '_shilpi_html_pack_fingerprint';
	const PAGE_META_PACKAGE = '_shilpi_html_package_id';
	const PAGE_META_FILE    = '_shilpi_html_package_file';
	const PAGE_META_EDITABLE = '_shilpi_html_package_editable';
	const PAGE_META_DYNAMIC_ROUTE = '_shilpi_html_package_dynamic_route';

	const MAX_ARCHIVE_BYTES = 67108864;  // 64 MB compressed.
	const MAX_EXPANDED_BYTES = 268435456; // 256 MB expanded.
	const MAX_FILE_BYTES     = 33554432;  // 32 MB per file.
	const MAX_FILES          = 3000;
	const MAX_PAGES          = 100;

	/** Register storage, routing and privileged admin actions. */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_filter( 'template_include', array( __CLASS__, 'route_template' ), PHP_INT_MAX - 5 );
		add_filter( 'shilpi_canvas_template', array( __CLASS__, 'route_canvas_template' ), 10, 2 );
		add_filter( 'shilpi_is_shilpi_page', array( __CLASS__, 'is_package_page' ), 10, 2 );
		add_filter( 'shilpi_stored_html', array( __CLASS__, 'stored_html' ), 10, 2 );
		add_filter( 'shilpi_render_context', array( __CLASS__, 'dynamic_route_context' ), 20 );
		add_action( 'shilpi_html_saved', array( __CLASS__, 'mark_editable_copy' ), 10, 2 );

		if ( is_admin() ) {
			add_action( 'add_meta_boxes_page', array( __CLASS__, 'add_dynamic_route_box' ) );
			add_action( 'save_post_page', array( __CLASS__, 'save_dynamic_route' ), 10, 2 );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
			add_action( 'admin_post_' . self::IMPORT_ACTION, array( __CLASS__, 'handle_import' ) );
			add_action( 'admin_post_' . self::EXPORT_ACTION, array( __CLASS__, 'handle_export' ) );
			add_action( 'admin_post_' . self::DELETE_ACTION, array( __CLASS__, 'handle_delete' ) );
		}
	}

	/** Add a package-only route role beside the normal page settings. */
	public static function add_dynamic_route_box( $post ) {
		if ( ! $post instanceof WP_Post || ! self::package_page_details( $post->ID ) ) {
			return;
		}

		add_meta_box(
			'shilpi-html-dynamic-route',
			__( 'Dynamic template route', 'shilpi-html-studio' ),
			array( __CLASS__, 'render_dynamic_route_box' ),
			'page',
			'side',
			'default'
		);
	}

	/** Render the package page's optional WordPress hierarchy role. */
	public static function render_dynamic_route_box( $post ) {
		$value = (string) get_post_meta( $post->ID, self::PAGE_META_DYNAMIC_ROUTE, true );
		wp_nonce_field( 'shilpi_html_dynamic_route', 'shilpi_html_dynamic_route_nonce' );
		?>
		<p><label for="shilpi-html-dynamic-route-select"><?php esc_html_e( 'Use this imported design for:', 'shilpi-html-studio' ); ?></label></p>
		<select id="shilpi-html-dynamic-route-select" name="shilpi_html_dynamic_route" class="widefat">
			<option value="" <?php selected( $value, '' ); ?>><?php esc_html_e( 'Normal WordPress page', 'shilpi-html-studio' ); ?></option>
			<option value="archive-post" <?php selected( $value, 'archive-post' ); ?>><?php esc_html_e( 'Posts archive', 'shilpi-html-studio' ); ?></option>
			<option value="single-post" <?php selected( $value, 'single-post' ); ?>><?php esc_html_e( 'Single post', 'shilpi-html-studio' ); ?></option>
			<option value="notfound" <?php selected( $value, 'notfound' ); ?>><?php esc_html_e( 'Not found (404) page', 'shilpi-html-studio' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'The package keeps its original CSS, JavaScript and images while Shilpi resolves its dynamic post tokens.', 'shilpi-html-studio' ); ?></p>
		<?php
	}

	/** Store one unique package document for each supported dynamic route. */
	public static function save_dynamic_route( $post_id, $post ) {
		if ( ! $post instanceof WP_Post || ! self::package_page_details( $post_id ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( empty( $_POST['shilpi_html_dynamic_route_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['shilpi_html_dynamic_route_nonce'] ) ), 'shilpi_html_dynamic_route' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$route = isset( $_POST['shilpi_html_dynamic_route'] ) ? sanitize_key( wp_unslash( $_POST['shilpi_html_dynamic_route'] ) ) : '';
		$route = in_array( $route, self::DYNAMIC_ROUTES, true ) ? $route : '';
		self::set_dynamic_route( $post_id, $route );
	}

	/** Dynamic WordPress routes a package page can supply the design for. */
	const DYNAMIC_ROUTES = array( 'archive-post', 'single-post', 'notfound' );

	/**
	 * Give one package page a dynamic route, releasing it from any other page.
	 *
	 * @param int    $post_id Page.
	 * @param string $route   Route, or '' for a normal page.
	 * @return void
	 */
	public static function set_dynamic_route( $post_id, $route ) {
		$route = in_array( $route, self::DYNAMIC_ROUTES, true ) ? $route : '';
		if ( $route ) {
			$existing = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'post__not_in'   => array( (int) $post_id ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- one page excluded from a list of at most a few route pages.
					'meta_key'       => self::PAGE_META_DYNAMIC_ROUTE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one row, only on a 404, blog or post request that has a package design. // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- run when a route is assigned, not on page views.
					'meta_value'     => $route, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above. // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
				)
			);
			foreach ( $existing as $other_id ) {
				delete_post_meta( $other_id, self::PAGE_META_DYNAMIC_ROUTE );
			}
			update_post_meta( $post_id, self::PAGE_META_DYNAMIC_ROUTE, $route );
		} else {
			delete_post_meta( $post_id, self::PAGE_META_DYNAMIC_ROUTE );
		}
	}

	/**
	 * Whether WordPress is showing a list of blog posts: the blog itself, a
	 * category, tag, date or author archive, or search results.
	 *
	 * The post_type query variable is an empty string on these, not "post",
	 * so comparing it with "post" sent every category and tag page to the
	 * theme's plain fallback instead of the package's blog design.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	private static function is_post_listing() {
		if ( is_home() || is_category() || is_tag() || is_date() || is_author() ) {
			return true;
		}

		$type = get_query_var( 'post_type' );
		$type = is_array( $type ) ? ( 1 === count( $type ) ? (string) reset( $type ) : 'mixed' ) : (string) $type;

		if ( is_search() ) {
			return in_array( $type, array( '', 'post', 'any' ), true );
		}

		return is_post_type_archive( 'post' ) || ( is_archive() && 'post' === $type );
	}

	/** Let a package page supply the document shell for real post routes. */
	public static function dynamic_route_context( $context ) {
		$route = '';
		if ( is_404() ) {
			$route = 'notfound';
		} elseif ( self::is_post_listing() ) {
			$route = 'archive-post';
		} elseif ( is_singular( 'post' ) ) {
			$route = 'single-post';
		}

		if ( ! $route ) {
			return $context;
		}

		$documents = get_posts(
			array(
				'post_type'      => 'page',
				// A 404 design is usually kept out of the public page list, so a
				// private or draft page may supply it; other routes stay published.
				'post_status'    => 'notfound' === $route ? array( 'publish', 'private', 'draft' ) : 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::PAGE_META_DYNAMIC_ROUTE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one row, only on a 404, blog or post request that has a package design.
				'meta_value'     => $route, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
			)
		);
		$document_id = $documents ? (int) $documents[0] : 0;
		if ( ! $document_id || ! self::package_page_details( $document_id ) ) {
			return $context;
		}

		$context['mode']        = 'single-post' === $route ? 'single' : ( 'notfound' === $route ? 'notfound' : 'archive' );
		$context['document_id'] = $document_id;
		$context['subject_id']  = 'single-post' === $route ? (int) get_queried_object_id() : 0;
		$context['template']    = $route;

		return $context;
	}

	/** Let imported pages use the normal Shilpi Builder entry points. */
	public static function is_package_page( $enabled, $post ) {
		if ( $enabled || ! $post instanceof WP_Post ) {
			return (bool) $enabled;
		}

		return 'page' === $post->post_type && self::package_page_details( $post->ID ) !== array();
	}

	/** Supply the editable package body to Builder, including legacy imports. */
	public static function stored_html( $html, $post ) {
		if ( ! $post instanceof WP_Post ) {
			return (string) $html;
		}

		$details = self::package_page_details( $post->ID );
		if ( ! $details || get_post_meta( $post->ID, self::PAGE_META_EDITABLE, true ) ) {
			return (string) $html;
		}

		$path = self::source_path( $details['package_id'], $details['file'] );
		if ( ! $path ) {
			return (string) $html;
		}

		$source = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- validated managed source.

		return is_string( $source ) ? self::editable_body( $source ) : (string) $html;
	}

	/** Remember that a legacy package page now owns a Builder working copy. */
	public static function mark_editable_copy( $post_id, $html ) {
		unset( $html );

		if ( self::package_page_details( $post_id ) ) {
			update_post_meta( (int) $post_id, self::PAGE_META_EDITABLE, 1 );
		}
	}

	/** Private record type for package metadata. */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => _x( 'HTML packages', 'post type general name', 'shilpi-html-studio' ),
					'singular_name' => _x( 'HTML package', 'post type singular name', 'shilpi-html-studio' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'rewrite'             => false,
				'query_var'           => false,
				'capability_type'     => 'page',
				'map_meta_cap'        => true,
				'supports'            => array( 'title', 'author' ),
			)
		);
	}

	/** Load this screen's small presentation layer only where it is needed. */
	public static function enqueue_admin_assets( $hook_suffix ) {
		if ( 'shilpi_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'shilpi-admin-html-packages',
			SHILPI_HTML_STUDIO_URL . 'assets/admin-html-packages.css',
			array(),
			SHILPI_HTML_STUDIO_VERSION
		);
	}

	/** Select the package renderer for a page or dynamic route using this importer. */
	public static function route_template( $template ) {
		$page_id    = class_exists( 'Shilpi_Renderer' ) ? (int) Shilpi_Renderer::current_document_id() : (int) get_queried_object_id();
		$package_id = (int) get_post_meta( $page_id, self::PAGE_META_PACKAGE, true );
		$file       = (string) get_post_meta( $page_id, self::PAGE_META_FILE, true );

		if ( ! $package_id || ! $file || self::POST_TYPE !== get_post_type( $package_id ) ) {
			return $template;
		}

		$renderer = SHILPI_HTML_STUDIO_DIR . 'templates/html-package.php';

		return is_file( $renderer ) ? $renderer : $template;
	}

	/** Keep a package's complete source shell around its Builder canvas. */
	public static function route_canvas_template( $template, $document_id ) {
		if ( ! self::package_page_details( $document_id ) ) {
			return $template;
		}

		$renderer = SHILPI_HTML_STUDIO_DIR . 'templates/html-package.php';

		return is_file( $renderer ) ? $renderer : $template;
	}

	/** Render the source shell plus its editable body and opt-in bridges. */
	public static function render_current() {
		$canvas     = class_exists( 'Shilpi_Renderer' ) && Shilpi_Renderer::is_canvas();
		$page_id    = class_exists( 'Shilpi_Renderer' ) ? (int) Shilpi_Renderer::current_document_id() : (int) get_queried_object_id();
		$details    = self::package_page_details( $page_id );
		$package_id = $details ? $details['package_id'] : 0;
		$file       = $details ? $details['file'] : '';
		$path       = self::source_path( $package_id, $file );

		if ( ! $page_id || ! $package_id || ! $file || ! $path ) {
			status_header( 404 );
			nocache_headers();
			wp_die( esc_html__( 'This HTML package page is missing its source file.', 'shilpi-html-studio' ), esc_html__( 'HTML package', 'shilpi-html-studio' ), array( 'response' => 404 ) );
		}

		$html = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- trusted local package file.

		if ( ! is_string( $html ) ) {
			status_header( 500 );
			wp_die( esc_html__( 'The HTML package source could not be read.', 'shilpi-html-studio' ), esc_html__( 'HTML package', 'shilpi-html-studio' ), array( 'response' => 500 ) );
		}

		$location = self::package_location( $package_id );
		$pages    = (array) get_post_meta( $package_id, self::META_PAGES, true );
		$context  = array(
			'package_id' => $package_id,
			'page_id'    => $page_id,
			'file'       => $file,
			'base_url'   => self::url_for_path( $location['url'], self::directory_name( $file ) ),
			'canvas'     => $canvas,
		);

		$working = self::working_body( $page_id, $html );
		$working = Shilpi_HTML_Studio_Store::apply_chrome( $working, $package_id, $canvas );
		$working = self::apply_assigned_templates( $working, $page_id, $canvas );
		if ( class_exists( 'Shilpi_Renderer' ) ) {
			$working = Shilpi_Renderer::instance()->expand_placeholders( $working );
		}
		if ( ! $canvas ) {
			// Navigation lists the owner bound to WordPress menus.
			$working = Shilpi_HTML_Studio_Dynamic::apply_menus( $working, $package_id );

			/*
			 * Restore source runtimes last. Placeholder expansion uses DOMDocument;
			 * sending third-party JavaScript through an HTML parser can rewrite its
			 * text and stop the package's mobile menus, sliders and other widgets.
			 * Keeping inert anchors through every HTML transformation also preserves
			 * the source script order byte-for-byte.
			 */
			$working = self::restore_body_scripts( $working, $html );
		}
		$html    = self::replace_body( $html, $working );
		$html    = Shilpi_HTML_Studio_Store::apply_override_references( $html, $package_id, $file );

		if ( $canvas ) {
			$html = self::render_canvas_document( $html, $context );
		} else {
			$html = self::rewrite_page_links( $html, $file, $pages );

			$html = Shilpi_HTML_Studio_Store::apply_page_head( $html, $page_id );
			$html = self::apply_route_title( $html, $page_id );
			$html = self::inject_template_css( $html );

			$form_count = 0;
			if ( class_exists( 'Shilpi_Forms' ) && Shilpi_Forms::enabled() ) {
				// Explicit bridges first: they name a form by selector, whatever its method.
				$html = Shilpi_HTML_Studio_Store::apply_form_bridges( $html, $package_id, $file, $form_count );
				if ( (bool) get_post_meta( $package_id, self::META_AUTO_FORMS, true ) ) {
					$auto_count = 0;
					$html       = self::connect_local_forms( $html, $package_id, $file, $auto_count );
					$form_count = max( $form_count, $auto_count );
				}
			}

			/*
			 * A complete imported document still participates in the WordPress
			 * lifecycle. This is what makes the logged-in admin toolbar, SEO output,
			 * analytics and plugin integrations work without asking the source HTML
			 * to contain WordPress-specific hooks.
			 */
			// The document already has its own <title> (or an HTML Studio one);
			// a second one from WordPress would make browsers and search engines
			// pick either at random.
			if ( preg_match( '/<title\b/i', $html ) ) {
				remove_action( 'wp_head', '_wp_render_title_tag', 1 );
			}

			ob_start();
			wp_head();
			$wp_head = (string) ob_get_clean();

			ob_start();
			do_action( 'shilpi_html_package_head', $context );
			$head = (string) ob_get_clean();

			$base = '<base href="' . esc_url( trailingslashit( $context['base_url'] ) ) . '">';
			$html = self::inject_head( $html, $base . $head );
			$html = self::inject_head_end( $html, $wp_head . self::builder_head_assets( $page_id, false ) );

			ob_start();
			wp_body_open();
			$html = self::inject_body_open( $html, (string) ob_get_clean() );

			ob_start();
			do_action( 'shilpi_html_package_footer', $context );
			$footer = (string) ob_get_clean();

			if ( $form_count > 0 ) {
				$footer .= self::forms_runtime();
			}

			$footer .= self::builder_footer_assets( $page_id );

			ob_start();
			wp_footer();
			$footer .= (string) ob_get_clean();
			$html = self::inject_footer( $html, $footer );
		}

		/**
		 * Filters the rendered document without changing the stored package.
		 *
		 * AI integrations can use this for narrowly scoped dynamic replacements.
		 * Runtime changes never touch the export; deliberate Builder body edits do.
		 *
		 * @since 1.10.0
		 */
		if ( ! $canvas ) {
			$html = (string) apply_filters( 'shilpi_html_package_document', $html, $context );
		}

		status_header( ! $canvas && is_404() ? 404 : 200 );
		if ( $canvas ) {
			nocache_headers();
			header( "Content-Security-Policy: script-src 'self' https: http:; object-src 'none'; base-uri 'self'" );
		}
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- administrator-imported complete HTML document.
		exit;
	}

	/** Build the inert, same-layout document used inside the visual Builder. */
	private static function render_canvas_document( $html, array $context ) {
		// Source runtimes can mutate markup or intercept editing. The Builder
		// preserves their placeholders but executes only its own same-origin file.
		$html = (string) preg_replace( '#<script\b[^>]*(?:>.*?</script\s*>|/\s*>)#is', '', (string) $html );
		$html = (string) preg_replace( '#<meta\b(?=[^>]*http-equiv\s*=\s*([\'\"]?)content-security-policy\1)[^>]*>#i', '', $html );
		$html = self::mark_canvas_body( $html, (int) $context['page_id'] );

		$base = '<base href="' . esc_url( trailingslashit( $context['base_url'] ) ) . '">';
		$html = self::inject_head( $html, $base );
		$html = self::inject_head_end(
			$html,
			self::builder_head_assets( (int) $context['page_id'], true )
			. '<style id="shilpi-package-canvas" data-shilpi-ui="1">.wow,[data-aos]{visibility:visible!important;opacity:1!important;transform:none!important;animation:none!important}</style>'
		);

		// The plugin prints the whole document of an imported page itself, so
		// there is no queue to add this to: it is written into that document.
		$runtime = '<script data-shilpi-ui="1" src="' // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript
			. esc_url( SHILPI_URI . 'assets/canvas.js?ver=' . rawurlencode( Shilpi::asset_version( 'assets/canvas.js' ) ) )
			. '"></script>';

		return self::inject_footer( $html, $runtime );
	}

	/** Add the base before any relative element in the document head. */
	public static function inject_head( $html, $addition ) {
		if ( '' === $addition ) {
			return (string) $html;
		}

		if ( preg_match( '/<head\b[^>]*>/i', (string) $html, $match, PREG_OFFSET_CAPTURE ) ) {
			$end = $match[0][1] + strlen( $match[0][0] );
			return substr( $html, 0, $end ) . "\n" . $addition . substr( $html, $end );
		}

		if ( preg_match( '/<html\b[^>]*>/i', (string) $html, $match, PREG_OFFSET_CAPTURE ) ) {
			$end = $match[0][1] + strlen( $match[0][0] );
			return substr( $html, 0, $end ) . "\n<head>" . $addition . '</head>' . substr( $html, $end );
		}

		return '<head>' . $addition . '</head>' . $html;
	}

	/** Add override styles after the package's own head assets. */
	public static function inject_head_end( $html, $addition ) {
		if ( '' === $addition ) {
			return (string) $html;
		}

		$position = strripos( (string) $html, '</head>' );
		if ( false !== $position ) {
			return substr( $html, 0, $position ) . $addition . "\n" . substr( $html, $position );
		}

		return self::inject_head( $html, $addition );
	}

	/** Insert package runtime immediately before </body>, with safe fallbacks. */
	public static function inject_footer( $html, $addition ) {
		if ( '' === $addition ) {
			return (string) $html;
		}

		$position = strripos( (string) $html, '</body>' );
		if ( false !== $position ) {
			return substr( $html, 0, $position ) . $addition . "\n" . substr( $html, $position );
		}

		return (string) $html . $addition;
	}

	/** Insert WordPress body-open output directly after the source body tag. */
	public static function inject_body_open( $html, $addition ) {
		if ( '' === $addition ) {
			return (string) $html;
		}

		if ( preg_match( '/<body\b[^>]*>/i', (string) $html, $match, PREG_OFFSET_CAPTURE ) ) {
			$end = $match[0][1] + strlen( $match[0][0] );
			return substr( $html, 0, $end ) . "\n" . $addition . substr( $html, $end );
		}

		return $addition . (string) $html;
	}

	/** Extract the body Builder may edit, replacing source runtimes with anchors. */
	public static function editable_body( $document ) {
		$body  = self::body_inner_html( $document );
		$index = 0;

		return (string) preg_replace_callback(
			'#<script\b[^>]*(?:>.*?</script\s*>|/\s*>)#is',
			static function () use ( &$index ) {
				return '<template data-shilpi-package-script="' . $index++ . '"></template>';
			},
			$body
		);
	}

	/** Restore original body scripts without executing them in the Builder. */
	public static function restore_body_scripts( $editable_body, $source_document ) {
		$source_body = self::body_inner_html( $source_document );
		$scripts     = array();
		$used        = array();

		preg_match_all( '#<script\b[^>]*(?:>.*?</script\s*>|/\s*>)#is', $source_body, $matches );
		if ( ! empty( $matches[0] ) ) {
			$scripts = array_values( $matches[0] );
		}

		$body = (string) preg_replace_callback(
			'#<template\b(?=[^>]*\bdata-shilpi-package-script\s*=\s*(?:"(\d+)"|\'(\d+)\'|(\d+)))[^>]*>\s*</template\s*>#is',
			static function ( $match ) use ( &$used, $scripts ) {
				$index = '' !== (string) $match[1] ? (int) $match[1] : ( '' !== (string) $match[2] ? (int) $match[2] : (int) $match[3] );
				if ( isset( $used[ $index ] ) || ! isset( $scripts[ $index ] ) ) {
					return '';
				}

				$used[ $index ] = true;
				return $scripts[ $index ];
			},
			(string) $editable_body
		);

		$missing = array();
		foreach ( $scripts as $index => $script ) {
			if ( ! isset( $used[ $index ] ) ) {
				$missing[] = $script;
			}
		}

		return $missing ? rtrim( $body ) . "\n" . implode( "\n", $missing ) : $body;
	}

	/** Replace only a complete document's body contents, preserving its shell. */
	public static function replace_body( $document, $body ) {
		$document = (string) $document;
		$bounds   = self::body_bounds( $document );
		if ( $bounds ) {
			return substr( $document, 0, $bounds['start'] ) . (string) $body . substr( $document, $bounds['end'] );
		}

		$position = strripos( $document, '</html>' );
		if ( false !== $position ) {
			return substr( $document, 0, $position ) . '<body>' . (string) $body . '</body>' . substr( $document, $position );
		}

		return '<!doctype html><html><head></head><body>' . (string) $body . '</body></html>';
	}

	/** Read the saved working copy, or derive one for a pre-1.11 import. */
	public static function working_body( $page_id, $source_document ) {
		if ( get_post_meta( (int) $page_id, self::PAGE_META_EDITABLE, true ) ) {
			return (string) get_post_field( 'post_content', (int) $page_id, 'raw' );
		}

		return self::editable_body( $source_document );
	}

	/**
	 * Replace an imported document's repeated chrome with its assigned Shilpi
	 * header and footer templates at render time.
	 *
	 * The stored package body remains the portable source of truth. In Builder
	 * mode the source chrome is kept, hidden and non-editable so serialisation
	 * restores it unchanged; the template preview is editor chrome and is
	 * stripped before save. Templates themselves are edited from the document
	 * switcher, once for the whole site.
	 */
	public static function apply_assigned_templates( $body, $page_id, $canvas = false ) {
		$body = (string) $body;
		if ( ! class_exists( 'Shilpi_Templates' ) ) {
			return $body;
		}

		/*
		 * The package's own header and footer stay unless the owner chose the
		 * site's for this package, or picked a template for this one page.
		 */
		$package_id = (int) get_post_meta( (int) $page_id, self::PAGE_META_PACKAGE, true );
		$site_wide  = class_exists( 'Shilpi_HTML_Studio_Dynamic' ) && Shilpi_HTML_Studio_Dynamic::site_chrome( $package_id );
		$chosen     = static function ( $meta_key ) use ( $page_id ) {
			$value = get_post_meta( (int) $page_id, $meta_key, true );

			return '' !== $value && null !== $value && false !== $value && (int) $value > 0;
		};

		$header_id = ( $site_wide || $chosen( Shilpi_Templates::META_HEADER_OVERRIDE ) ) ? Shilpi_Templates::get_header_id( (int) $page_id ) : 0;
		$footer_id = ( $site_wide || $chosen( Shilpi_Templates::META_FOOTER_OVERRIDE ) ) ? Shilpi_Templates::get_footer_id( (int) $page_id ) : 0;

		if ( $header_id ) {
			self::$printed_templates[] = (int) $header_id;
			$header = self::resolved_template_html( $header_id );
			$body = (string) preg_replace_callback(
				'#\A[\s\S]*?</header\s*>#i',
				static function ( $match ) use ( $header, $canvas ) {
					if ( ! $canvas ) {
						return $header;
					}

					return self::mark_fragment_elements( $header, array( 'data-shilpi-ui' => 'template-header' ) )
						. self::mark_fragment_elements( $match[0], array( 'data-shilpi-source-chrome' => 'header' ) );
				},
				$body,
				1
			);
		}

		if ( $footer_id ) {
			self::$printed_templates[] = (int) $footer_id;
			$footer = self::resolved_template_html( $footer_id );
			$body = (string) preg_replace_callback(
				'#<footer\b[^>]*>[\s\S]*?</footer\s*>#i',
				static function ( $match ) use ( $footer, $canvas ) {
					if ( ! $canvas ) {
						return $footer;
					}

					return self::mark_fragment_elements( $footer, array( 'data-shilpi-ui' => 'template-footer' ) )
						. self::mark_fragment_elements( $match[0], array( 'data-shilpi-source-chrome' => 'footer' ) );
				},
				$body,
				1
			);
		}

		return $body;
	}

	/**
	 * Header and footer templates that took the place of the package's own.
	 *
	 * @since 1.2.0
	 * @var int[]
	 */
	private static $printed_templates = array();

	/**
	 * Print the Page CSS of the Shilpi header and footer templates that were
	 * put into this page. Without it the site header arrives on a package
	 * page with no styling at all.
	 *
	 * @since 1.2.0
	 *
	 * @param string $html Document.
	 * @return string
	 */
	private static function inject_template_css( $html ) {
		$css = '';

		foreach ( array_unique( self::$printed_templates ) as $template_id ) {
			$css .= class_exists( 'Shilpi' ) ? (string) Shilpi::get_page_css( $template_id ) : '';
		}

		if ( '' === trim( $css ) || ! class_exists( 'Shilpi_Sanitizer' ) ) {
			return $html;
		}

		$style = '<style id="shilpi-package-templates">' . Shilpi_Sanitizer::sanitize_css( $css ) . '</style>';
		$count = 0;
		$html  = (string) preg_replace( '#</head\s*>#i', $style . "\n</head>", $html, 1, $count );

		return $html;
	}

	/**
	 * Give a real post, or the blog, its own document title.
	 *
	 * A page used as the design of every post keeps the `<title>` of the
	 * template's sample article otherwise, on every post of the site.
	 *
	 * @since 1.2.0
	 *
	 * @param string $html    Document.
	 * @param int    $page_id The package page supplying the design.
	 * @return string
	 */
	private static function apply_route_title( $html, $page_id ) {
		// Only when the page stands in for something else: a post, an archive.
		if ( is_404() || ( is_singular() && (int) get_queried_object_id() === (int) $page_id ) || is_page( $page_id ) ) {
			return $html;
		}

		if ( ! is_singular() && ! is_home() && ! is_archive() && ! is_search() ) {
			return $html;
		}

		$title = wp_get_document_title();

		if ( '' === trim( (string) $title ) ) {
			return $html;
		}

		return (string) preg_replace( '#<title\b[^>]*>.*?</title>#is', '<title>' . esc_html( $title ) . '</title>', $html, 1 );
	}

	/** Resolve dynamic placeholders in one assigned template. */
	private static function resolved_template_html( $template_id ) {
		$html = (string) Shilpi_Templates::get_html( (int) $template_id );

		if ( class_exists( 'Shilpi_Renderer' ) ) {
			$html = Shilpi_Renderer::instance()->expand_placeholders( $html );
		}

		return $html;
	}

	/** Add Builder-only attributes to each top-level element in a fragment. */
	public static function mark_fragment_elements( $html, array $attributes ) {
		$html = (string) $html;
		if ( '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
			return $html;
		}

		$previous = libxml_use_internal_errors( true );
		$document = new DOMDocument( '1.0', 'UTF-8' );
		$wrapper_id = 'shilpi-fragment-' . wp_generate_uuid4();
		$loaded = $document->loadHTML(
			'<?xml encoding="utf-8" ?><div id="' . esc_attr( $wrapper_id ) . '">' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			return $html;
		}

		$wrapper = $document->getElementById( $wrapper_id );
		if ( ! $wrapper ) {
			return $html;
		}

		foreach ( $wrapper->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}
			foreach ( $attributes as $name => $value ) {
				$child->setAttribute( (string) $name, (string) $value );
			}
		}

		$output = '';
		foreach ( $wrapper->childNodes as $child ) {
			$output .= $document->saveHTML( $child );
		}

		return $output;
	}

	/** Body inner HTML without reserialising the rest of a hand-authored file. */
	public static function body_inner_html( $document ) {
		$document = (string) $document;
		$bounds   = self::body_bounds( $document );
		if ( $bounds ) {
			return substr( $document, $bounds['start'], $bounds['end'] - $bounds['start'] );
		}

		return $document;
	}

	/** Locate the body by its opening tag and final closing tag. */
	private static function body_bounds( $document ) {
		if ( ! preg_match( '#<body\b[^>]*>#i', (string) $document, $open, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$start = $open[0][1] + strlen( $open[0][0] );
		$close = strripos( (string) $document, '</body' );
		if ( false === $close || $close < $start ) {
			return array();
		}

		return array( 'start' => $start, 'end' => $close );
	}

	/** Make the source body the Builder's page region without adding a wrapper. */
	private static function mark_canvas_body( $html, $page_id ) {
		return (string) preg_replace_callback(
			'#<body\b([^>]*)>#i',
			static function ( $match ) use ( $page_id ) {
				$attributes = (string) $match[1];
				$attributes = (string) preg_replace( '#\sdata-shilpi-(?:region|scope)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $attributes );

				if ( preg_match( '#\bclass\s*=\s*([\'\"])(.*?)\1#i', $attributes, $class, PREG_OFFSET_CAPTURE ) ) {
					$value      = trim( $class[2][0] . ' shilpi shilpi-body shilpi-canvas' );
					$replacement = 'class=' . $class[1][0] . esc_attr( $value ) . $class[1][0];
					$attributes = substr_replace( $attributes, $replacement, $class[0][1], strlen( $class[0][0] ) );
				} else {
					$attributes .= ' class="shilpi shilpi-body shilpi-canvas"';
				}

				return '<body' . $attributes
					. ' data-shilpi-region="page" data-shilpi-scope="package-' . (int) $page_id . '">';
			},
			(string) $html,
			1
		);
	}

	/** Package-safe variables, menu baseline and deliberate Page CSS. */
	private static function builder_head_assets( $page_id, $canvas ) {
		$design = Shilpi_Design::instance();
		$blocks = array(
			'variables' => $design->render_variables_css(),
			/*
			 * Imported projects own ordinary names such as row, container, card
			 * and button. Printing the site's unscoped class registry here makes
			 * those unrelated rules collide — `.row { gap:… }`, for example,
			 * turns a valid three-column Bootstrap row into 2 + 1. Package pages
			 * therefore opt out of global class/global CSS. Page CSS remains the
			 * explicit, document-local override surface.
			 */
			'classes'   => '',
			'global'    => '',
			'page'      => Shilpi::get_page_css( $page_id ),
		);
		$blocks = (array) apply_filters( 'shilpi_head_css_blocks', $blocks, (int) $page_id );
		$out    = self::style_block( 'variables', $blocks['variables'] ?? '', $canvas );

		/*
		 * Do not infer Builder element styles from class names in an imported
		 * document. Static templates routinely own short names such as `icon`,
		 * `link`, `dropdown` and `image`; loading Shilpi's equally generic element
		 * baselines for those matches changes the source design (for example the
		 * 24px `.icon` baseline shrinks portfolio controls and skill logos).
		 *
		 * Package scripts remain conditional in builder_footer_assets(), so
		 * explicit behaviours such as the form bridge continue to work. The menu
		 * baseline is safe because every selector is scoped to markup generated by
		 * the `{menu:…}` placeholder itself.
		 */
		if ( class_exists( 'Shilpi_Menu' ) ) {
			$out .= self::style_block( 'menu', Shilpi_Menu::css(), true );
		}

		foreach ( array( 'classes', 'global', 'page' ) as $handle ) {
			$out .= self::style_block( $handle, $blocks[ $handle ] ?? '', $canvas );
		}

		return $out;
	}

	/** Page/global JavaScript and any Builder elements added to this page. */
	private static function builder_footer_assets( $page_id ) {
		$out = '';
		foreach ( array( 'page-js' => Shilpi::get_page_js( $page_id ), 'global-js' => Shilpi_Design::instance()->get_global_js() ) as $handle => $javascript ) {
			$javascript = trim( (string) $javascript );
			if ( '' !== $javascript ) {
				$out .= '<script id="shilpi-' . esc_attr( $handle ) . '">' . $javascript . '</script>';
			}
		}

		if ( class_exists( 'Shilpi_Elements' ) ) {
			foreach ( Shilpi::element_assets( $page_id ) as $handle ) {
				if ( ! Shilpi_Elements::is_runtime_enabled( $handle ) ) {
					continue;
				}
				$asset = Shilpi_Elements::asset( $handle, 'js' );
				if ( $asset ) {
					$out .= '<script id="shilpi-el-' . esc_attr( $handle ) . '-js" src="'
						. esc_url( add_query_arg( 'ver', $asset['version'], $asset['url'] ) ) . '" defer></script>';
				}
			}
		}

		return $out;
	}

	/** One Builder-managed stylesheet with the IDs expected by canvas.js. */
	private static function style_block( $handle, $css, $force = false ) {
		$css = Shilpi_Sanitizer::sanitize_css( (string) $css );

		return '' === $css && ! $force ? '' : '<style id="shilpi-' . esc_attr( sanitize_key( $handle ) ) . '">' . $css . '</style>';
	}

	/** Point links between imported HTML documents at their WordPress routes. */
	public static function rewrite_page_links( $html, $current_file, array $pages ) {
		if ( ! $pages || false === stripos( (string) $html, '<a' ) ) {
			return (string) $html;
		}

		return (string) preg_replace_callback(
			'/(<a\b[^>]*?\bhref\s*=\s*)([\'\"])(.*?)\2/is',
			static function ( $match ) use ( $current_file, $pages ) {
				$resolved = self::resolve_page_href( $match[3], $current_file, $pages );

				return $match[1] . $match[2] . ( $resolved ? esc_url( $resolved ) : $match[3] ) . $match[2];
			},
			(string) $html
		);
	}

	/** Resolve one relative HTML href to a generated WordPress page. */
	public static function resolve_page_href( $href, $current_file, array $pages ) {
		$decoded = trim( html_entity_decode( (string) $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		if ( preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//)#i', $decoded ) ) {
			return '';
		}

		$fragment = '';
		$query    = '';
		$path     = $decoded;

		if ( false !== strpos( $path, '#' ) ) {
			list( $path, $fragment ) = explode( '#', $path, 2 );
			$fragment = '#' . $fragment;
		}
		if ( false !== strpos( $path, '?' ) ) {
			list( $path, $query ) = explode( '?', $path, 2 );
			$query = '?' . $query;
		}

		$path = rawurldecode( trim( $path ) );

		if ( '' === $path ) {
			$candidate = self::normalize_path( $current_file );
		} elseif ( '/' === $path ) {
			$candidate = 'index.html';
		} elseif ( '/' === substr( $path, 0, 1 ) ) {
			$candidate = self::normalize_path( ltrim( $path, '/' ) );
		} else {
			$directory = self::directory_name( $current_file );
			$candidate = self::normalize_path( ( $directory ? $directory . '/' : '' ) . $path );
		}

		$candidates = array( $candidate );
		if ( $candidate && '/' === substr( $path, -1 ) ) {
			$candidates[] = $candidate . '/index.html';
		} elseif ( $candidate && '' === pathinfo( $candidate, PATHINFO_EXTENSION ) ) {
			$candidates[] = $candidate . '.html';
			$candidates[] = $candidate . '/index.html';
		}

		foreach ( $candidates as $candidate ) {
			$page_id = isset( $pages[ $candidate ] ) ? (int) $pages[ $candidate ] : 0;
			if ( $page_id && 'trash' !== get_post_status( $page_id ) ) {
				$url = (string) get_permalink( $page_id );
				if ( '' === $url ) {
					return '';
				}

				if ( $query ) {
					$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . ltrim( $query, '?' );
				}

				return $url . $fragment;
			}
		}

		return '';
	}

	/** Attach local POST forms to Shilpi Forms in the rendered copy only. */
	public static function connect_local_forms( $html, $package_id, $file, &$count = 0 ) {
		$package = get_post( (int) $package_id );
		$prefix  = sanitize_key( ( $package ? $package->post_name : 'package' ) . '-' . pathinfo( $file, PATHINFO_FILENAME ) );

		return (string) preg_replace_callback(
			'/<form\b([^>]*)>/is',
			static function ( $match ) use ( &$count, $prefix ) {
				$attributes = (string) $match[1];
				if ( preg_match( '/\bdata-shilpi-form\s*=/i', $attributes ) ) {
					++$count;
					return $match[0];
				}

				$method = '';
				$action = '';
				if ( preg_match( '/\bmethod\s*=\s*([\'\"])(.*?)\1/i', $attributes, $found ) ) {
					$method = strtolower( trim( $found[2] ) );
				}
				if ( preg_match( '/\baction\s*=\s*([\'\"])(.*?)\1/i', $attributes, $found ) ) {
					$action = trim( html_entity_decode( $found[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				}

				$local_action = '' === $action
					|| '#' === $action
					|| ! preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//)#i', $action );

				if ( 'post' !== $method || ! $local_action ) {
					return $match[0];
				}

				++$count;
				$name = sanitize_key( $prefix . '-' . $count );

				return '<form' . $attributes . ' data-shilpi-form="' . esc_attr( $name ) . '">';
			},
			(string) $html
		);
	}

	/** The existing form runtime, configured without loading WordPress CSS. */
	private static function forms_runtime() {
		$config = array(
			'endpoint'  => esc_url_raw( rest_url( 'shilpi/v1/form' ) ),
			'nonce'     => wp_create_nonce( Shilpi_Forms::NONCE_ACTION ),
			'restNonce' => wp_create_nonce( 'wp_rest' ),
			'honeypot'  => Shilpi_Forms::HONEYPOT,
			'sending'   => __( 'Sending…', 'shilpi-html-studio' ),
			'success'   => __( 'Thank you — your message has been sent.', 'shilpi-html-studio' ),
			'error'     => __( 'That did not send. Please try again.', 'shilpi-html-studio' ),
		);

		return '<script>window.shilpiForms=' . wp_json_encode( $config ) . ';</script>'
			. '<script src="' . esc_url( SHILPI_URI . 'assets/forms.js?ver=' . rawurlencode( Shilpi::asset_version( 'assets/forms.js' ) ) ) . '"></script>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- written into the package document the plugin serves itself.
	}

	/* ------------------------------------------------------------------
	 * Import
	 * ---------------------------------------------------------------- */

	/** Handle the privileged ZIP upload. */
	public static function handle_import() {
		self::require_manager();
		check_admin_referer( self::NONCE );

		// The Import form's second button sends the same upload to private staging.
		if ( ! empty( $_POST['shilpi_to_staging'] ) ) {
			Shilpi_HTML_Studio_Admin::handle_stage();
		}

		$upload = isset( $_FILES['html_package'] ) && is_array( $_FILES['html_package'] ) ? $_FILES['html_package'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- temp upload validated below.
		$name   = sanitize_text_field( wp_unslash( $_POST['package_name'] ?? '' ) );

		if ( empty( $upload['tmp_name'] ) || UPLOAD_ERR_OK !== (int) ( $upload['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( $upload['tmp_name'] ) ) {
			self::redirect_notice( 'error', __( 'Choose a valid ZIP package and try again.', 'shilpi-html-studio' ) );
		}

		$options = array(
			'source_name' => sanitize_file_name( (string) ( $upload['name'] ?? 'package.zip' ) ),
			'status'      => 'publish' === sanitize_key( wp_unslash( $_POST['page_status'] ?? '' ) ) ? 'publish' : 'draft',
			'front_page'  => ! empty( $_POST['front_page'] ),
			'auto_forms'  => ! empty( $_POST['auto_forms'] ),
		);
		$result = self::import_zip( $upload['tmp_name'], $name, $options );

		if ( is_wp_error( $result ) ) {
			self::redirect_notice( 'error', $result->get_error_message(), 'import' );
		}

		Shilpi_HTML_Studio_Store::record(
			$result['package_id'],
			array( 'action' => 'import', 'target' => $result['title'], 'via' => 'admin', 'summary' => sprintf( 'Imported unchanged from %s with %d pages.', $options['source_name'], count( $result['pages'] ) ) )
		);

		$message = sprintf(
			/* translators: 1: package title, 2: page count. */
			__( 'Imported “%1$s” and created %2$d WordPress pages.', 'shilpi-html-studio' ),
			$result['title'],
			count( $result['pages'] )
		);
		self::redirect_notice( 'success', $message );
	}

	/** Import a raw static-project ZIP or an exported Shilpi package. */
	public static function import_zip( $zip_file, $requested_name = '', array $options = array() ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'shilpi_html_zip_missing', __( 'This server cannot read ZIP packages. Enable PHP ZipArchive and try again.', 'shilpi-html-studio' ) );
		}
		if ( ! is_readable( $zip_file ) || filesize( $zip_file ) > self::MAX_ARCHIVE_BYTES ) {
			return new WP_Error( 'shilpi_html_zip_size', __( 'The package is missing or exceeds the 64 MB compressed limit.', 'shilpi-html-studio' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_file ) ) {
			return new WP_Error( 'shilpi_html_zip_invalid', __( 'The uploaded file is not a readable ZIP archive.', 'shilpi-html-studio' ) );
		}

		$scan = self::scan_archive( $zip );
		if ( is_wp_error( $scan ) ) {
			$zip->close();
			return $scan;
		}

		$manifest = $scan['manifest'];
		$html     = array_values(
			array_filter(
				array_keys( $scan['entries'] ),
				static function ( $path ) {
					return in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), array( 'html', 'htm' ), true );
				}
			)
		);

		if ( ! $html ) {
			$zip->close();
			return new WP_Error( 'shilpi_html_no_pages', __( 'The ZIP contains no HTML pages.', 'shilpi-html-studio' ) );
		}
		if ( count( $html ) > self::MAX_PAGES ) {
			$zip->close();
			return new WP_Error( 'shilpi_html_many_pages', __( 'An HTML package may contain at most 100 pages.', 'shilpi-html-studio' ) );
		}

		$options = wp_parse_args(
			$options,
			array(
				'source_name' => basename( $zip_file ),
				'status'      => 'draft',
				'front_page'  => false,
				'auto_forms'  => isset( $manifest['auto_forms'] ) ? (bool) $manifest['auto_forms'] : true,
			)
		);
		$title = trim( (string) $requested_name );
		if ( '' === $title ) {
			$title = trim( (string) ( $manifest['title'] ?? '' ) );
		}
		if ( '' === $title ) {
			$title = self::title_from_filename( (string) $options['source_name'] );
		}
		$title = sanitize_text_field( $title ?: __( 'HTML package', 'shilpi-html-studio' ) );

		$package_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $title,
				'post_author' => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $package_id ) ) {
			$zip->close();
			return $package_id;
		}

		// Opaque and strictly validated: a corrupted title can never widen a
		// later delete from this one package to the shared package directory.
		$storage  = $package_id . '-' . strtolower( wp_generate_password( 12, false, false ) );
		$location = self::storage_location( $storage );
		$temp     = trailingslashit( dirname( $location['path'] ) ) . '.tmp-' . $storage;

		if ( ! wp_mkdir_p( $temp ) ) {
			$zip->close();
			wp_delete_post( $package_id, true );
			return new WP_Error( 'shilpi_html_write', __( 'WordPress could not create the package directory.', 'shilpi-html-studio' ) );
		}

		$written = self::extract_entries( $zip, $scan['entries'], $temp );
		$zip->close();
		if ( is_wp_error( $written ) || ! @rename( $temp, $location['path'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- WP_Filesystem::move() copies and deletes; this must be one atomic filesystem operation with explicit error handling.
			self::delete_tree( $temp );
			wp_delete_post( $package_id, true );
			return is_wp_error( $written ) ? $written : new WP_Error( 'shilpi_html_write', __( 'The extracted package could not be moved into place.', 'shilpi-html-studio' ) );
		}

		$entry = self::normalize_path( (string) ( $manifest['entry'] ?? '' ) );
		if ( ! in_array( $entry, $html, true ) ) {
			$entry = in_array( 'index.html', $html, true ) ? 'index.html' : $html[0];
		}

		Shilpi_HTML_Studio_Util::protect_directory( $location['path'] );

		update_post_meta( $package_id, self::META_STORAGE, $storage );
		update_post_meta( $package_id, self::META_ENTRY, $entry );
		update_post_meta( $package_id, self::META_AUTO_FORMS, ! empty( $options['auto_forms'] ) ? 1 : 0 );
		update_post_meta( $package_id, self::META_FINGERPRINT, self::fingerprint( $scan['entries'] ) );

		$configured = array();
		foreach ( (array) ( $manifest['pages'] ?? array() ) as $page ) {
			$file = self::normalize_path( (string) ( $page['file'] ?? '' ) );
			if ( $file ) {
				$configured[ $file ] = $page;
			}
		}

		// Choices made in staging (titles, slugs, routes) win over the manifest.
		foreach ( (array) ( $options['page_config'] ?? array() ) as $file => $page ) {
			$file = self::normalize_path( (string) $file );
			if ( $file && is_array( $page ) ) {
				$configured[ $file ] = array_merge( $configured[ $file ] ?? array(), $page );
			}
		}

		/*
		 * Every HTML file is always stored, byte for byte. `pages` only decides
		 * which of them also become WordPress pages; the rest stay reachable as
		 * plain files (a font specimen, a vendor demo) without a public route.
		 */
		if ( ! empty( $options['pages'] ) && is_array( $options['pages'] ) ) {
			$wanted = array_map( array( __CLASS__, 'normalize_path' ), $options['pages'] );
			$chosen = array_values( array_intersect( $html, $wanted ) );
			if ( $chosen ) {
				if ( ! in_array( $entry, $chosen, true ) ) {
					$entry = $chosen[0];
					update_post_meta( $package_id, self::META_ENTRY, $entry );
				}
				$html = $chosen;
			}
		}

		// AI instructions travel with an exported package.
		if ( ! empty( $manifest['ai'] ) && is_array( $manifest['ai'] ) ) {
			Shilpi_HTML_Studio_Store::save_ai_settings(
				$package_id,
				(string) ( $manifest['ai']['brief'] ?? '' ),
				(array) ( $manifest['ai']['locked_files'] ?? array() ),
				(array) ( $manifest['ai']['locked_selectors'] ?? array() ),
				(string) ( $manifest['ai']['permission'] ?? '' )
			);
		}
		if ( ! empty( $manifest['form_bridges'] ) && is_array( $manifest['form_bridges'] ) ) {
			update_post_meta( $package_id, Shilpi_HTML_Studio_Store::META_FORM_BRIDGES, Shilpi_HTML_Studio_Staging::clean_bridges( $manifest['form_bridges'] ) );
		}
		if ( ! empty( $options['ai'] ) && is_array( $options['ai'] ) ) {
			Shilpi_HTML_Studio_Store::save_ai_settings(
				$package_id,
				(string) ( $options['ai']['brief'] ?? '' ),
				(array) ( $options['ai']['locked_files'] ?? array() ),
				(array) ( $options['ai']['locked_selectors'] ?? array() ),
				(string) ( $options['ai']['permission'] ?? '' )
			);
		}

		$status  = 'publish' === $options['status'] ? 'publish' : 'draft';
		$created = array();
		$map     = array();
		foreach ( $html as $file ) {
			$source = file_get_contents( trailingslashit( $location['path'] ) . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- newly validated local file.
			$config = isset( $configured[ $file ] ) && is_array( $configured[ $file ] ) ? $configured[ $file ] : array();
			$page_title = sanitize_text_field( (string) ( $config['title'] ?? '' ) );
			if ( '' === $page_title ) {
				$page_title = self::document_title( (string) $source, $file );
			}
			$slug = sanitize_title( (string) ( $config['slug'] ?? '' ) );
			if ( '' === $slug ) {
				$slug = $entry === $file ? sanitize_title( $title ) : self::slug_from_path( $file );
			}

			$page_id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => $status,
					'post_title'   => $page_title,
					'post_name'    => $slug,
					'post_author'  => get_current_user_id(),
					'post_content' => wp_slash( self::editable_body( (string) $source ) ),
				),
				true
			);
			if ( is_wp_error( $page_id ) ) {
				continue;
			}

			update_post_meta( $page_id, self::PAGE_META_PACKAGE, $package_id );
			update_post_meta( $page_id, self::PAGE_META_FILE, $file );
			update_post_meta( $page_id, self::PAGE_META_EDITABLE, 1 );

			if ( class_exists( 'Shilpi' ) ) {
				if ( array_key_exists( 'css', $config ) ) {
					Shilpi::set_page_css( $page_id, (string) $config['css'] );
				}
				if ( array_key_exists( 'js', $config ) ) {
					Shilpi::set_page_js( $page_id, (string) $config['js'], array( 'user_id' => get_current_user_id() ) );
				}
			}
			if ( ! empty( $config['route'] ) && in_array( $config['route'], self::DYNAMIC_ROUTES, true ) ) {
				self::set_dynamic_route( $page_id, (string) $config['route'] );
			}
			if ( ! empty( $config['head'] ) && is_array( $config['head'] ) ) {
				update_post_meta(
					$page_id,
					Shilpi_HTML_Studio_Store::PAGE_META_HEAD,
					array(
						'title'       => sanitize_text_field( (string) ( $config['head']['title'] ?? '' ) ),
						'description' => sanitize_text_field( (string) ( $config['head']['description'] ?? '' ) ),
						'noindex'     => ! empty( $config['head']['noindex'] ),
					)
				);
			}

			$map[ $file ] = $page_id;
			$created[] = array(
				'id'    => $page_id,
				'file'  => $file,
				'title' => $page_title,
				'url'   => get_permalink( $page_id ),
			);
		}

		if ( ! $map ) {
			self::delete_tree( $location['path'] );
			wp_delete_post( $package_id, true );
			return new WP_Error( 'shilpi_html_page_create', __( 'The files were valid, but WordPress could not create any pages.', 'shilpi-html-studio' ) );
		}

		update_post_meta( $package_id, self::META_PAGES, $map );

		/**
		 * Fires after a package and its pages exist.
		 *
		 * @since 1.1.0 (HTML Studio)
		 *
		 * @param int   $package_id Package.
		 * @param array $map        Source file => page id.
		 * @param array $options    Import options.
		 */
		do_action( 'shilpi_html_package_imported', $package_id, $map, $options );

		if ( ! empty( $options['front_page'] ) && 'publish' === $status && ! empty( $map[ $entry ] ) ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', (int) $map[ $entry ] );
		}

		return array(
			'package_id' => $package_id,
			'title'      => $title,
			'entry'      => $entry,
			'pages'      => $created,
			'storage'    => $storage,
		);
	}

	/** Validate archive entries without extracting any attacker-controlled path. */
	public static function scan_archive( ZipArchive $zip ) {
		$raw      = array();
		$total    = 0;
		$file_num = 0;

		for ( $index = 0; $index < $zip->numFiles; ++$index ) {
			$name = str_replace( '\\', '/', (string) $zip->getNameIndex( $index ) );
			if ( '' === $name || '/' === substr( $name, -1 ) || self::ignored_archive_path( $name ) ) {
				continue;
			}

			$path = self::normalize_path( $name );
			if ( '' === $path || $path !== ltrim( $name, '/' ) || self::is_link_entry( $zip, $index ) ) {
				return new WP_Error( 'shilpi_html_path', __( 'The ZIP contains an unsafe path or symbolic link.', 'shilpi-html-studio' ) );
			}

			$stat = $zip->statIndex( $index );
			$size = isset( $stat['size'] ) ? (int) $stat['size'] : 0;
			$compressed = isset( $stat['comp_size'] ) ? (int) $stat['comp_size'] : 0;
			if ( $size < 0 || $size > self::MAX_FILE_BYTES || ( $size > 10485760 && $compressed > 0 && $size / $compressed > 200 ) ) {
				return new WP_Error( 'shilpi_html_file_size', __( 'A file in the package is too large or suspiciously compressed.', 'shilpi-html-studio' ) );
			}

			$total += $size;
			++$file_num;
			if ( $total > self::MAX_EXPANDED_BYTES || $file_num > self::MAX_FILES ) {
				return new WP_Error( 'shilpi_html_expanded_size', __( 'The expanded package exceeds the 256 MB or 3,000-file limit.', 'shilpi-html-studio' ) );
			}

			$raw[] = array( 'index' => $index, 'path' => $path, 'size' => $size, 'crc' => (int) ( $stat['crc'] ?? 0 ) );
		}

		$root       = self::common_archive_root( wp_list_pluck( $raw, 'path' ) );
		$entries    = array();
		$case_paths = array();
		$manifest   = array();

		foreach ( $raw as $record ) {
			$logical = $root ? substr( $record['path'], strlen( $root ) + 1 ) : $record['path'];
			$logical = self::normalize_path( $logical );
			if ( '' === $logical ) {
				continue;
			}

			if ( self::MANIFEST === $logical ) {
				$decoded = json_decode( (string) $zip->getFromIndex( $record['index'] ), true, 16 );
				if ( ! is_array( $decoded ) || self::FORMAT !== ( $decoded['format'] ?? '' ) || self::FORMAT_VERSION !== (int) ( $decoded['version'] ?? 0 ) ) {
					return new WP_Error( 'shilpi_html_manifest', __( 'The package manifest is invalid or uses an unsupported version.', 'shilpi-html-studio' ) );
				}
				$manifest = $decoded;
				continue;
			}

			$extension = strtolower( (string) pathinfo( $logical, PATHINFO_EXTENSION ) );
			if ( ! self::extension_allowed( $extension ) ) {
				return new WP_Error(
					'shilpi_html_file_type',
					sprintf(
						/* translators: %s: rejected archive path. */
						__( 'The package contains a file type that is not allowed: %s', 'shilpi-html-studio' ),
						$logical
					)
				);
			}

			$folded = strtolower( $logical );
			if ( isset( $case_paths[ $folded ] ) ) {
				return new WP_Error( 'shilpi_html_duplicate_path', __( 'The package contains duplicate file paths.', 'shilpi-html-studio' ) );
			}
			$case_paths[ $folded ] = true;
			$entries[ $logical ] = $record;
		}

		return array( 'entries' => $entries, 'manifest' => $manifest );
	}

	/** Stream validated files into a new directory, preserving every byte. */
	public static function extract_entries( ZipArchive $zip, array $entries, $directory ) {
		foreach ( $entries as $logical => $record ) {
			$destination = trailingslashit( $directory ) . $logical;
			if ( ! wp_mkdir_p( dirname( $destination ) ) ) {
				return new WP_Error( 'shilpi_html_write', __( 'A package directory could not be created.', 'shilpi-html-studio' ) );
			}

			$input  = $zip->getStream( (string) $zip->getNameIndex( $record['index'] ) );
			$output = fopen( $destination, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed archive extraction.
			if ( ! is_resource( $input ) || ! is_resource( $output ) ) {
				if ( is_resource( $input ) ) {
					fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above.
				}
				if ( is_resource( $output ) ) {
					fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above.
				}
				return new WP_Error( 'shilpi_html_write', __( 'A package file could not be written.', 'shilpi-html-studio' ) );
			}

			$bytes = stream_copy_to_stream( $input, $output );
			fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above.
			fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above.
			if ( false === $bytes || (int) $record['size'] !== (int) $bytes ) {
				return new WP_Error( 'shilpi_html_write', __( 'A package file was truncated while being written.', 'shilpi-html-studio' ) );
			}
			chmod( $destination, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- public static package asset.
		}

		return true;
	}

	/* ------------------------------------------------------------------
	 * Export and deletion
	 * ---------------------------------------------------------------- */

	/** Stream a portable ZIP containing exact files plus one small manifest. */
	public static function handle_export() {
		self::require_manager();
		$package_id = absint( $_GET['package'] ?? 0 );
		check_admin_referer( self::EXPORT_ACTION . '_' . $package_id );

		$file = self::export_to_file( $package_id, ! empty( $_GET['original'] ) );
		if ( is_wp_error( $file ) ) {
			self::redirect_notice( 'error', $file->get_error_message() );
		}

		$title = get_the_title( $package_id );
		$download = sanitize_file_name( sanitize_title( $title ) . '-shilpi-html-package.zip' );
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $download . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- local generated download.
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- generated temporary export.
		exit;
	}

	/** Build an exported package in a temporary file. */
	public static function export_to_file( $package_id, $use_original = false ) {
		$package = get_post( (int) $package_id );
		$location = self::package_location( $package_id );
		if ( ! $package || self::POST_TYPE !== $package->post_type || ! is_dir( $location['path'] ) ) {
			return new WP_Error( 'shilpi_html_missing', __( 'That HTML package no longer exists.', 'shilpi-html-studio' ) );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'shilpi_html_zip_missing', __( 'This server cannot create ZIP packages.', 'shilpi-html-studio' ) );
		}

		// wp_tempnam() lives in an admin file that a REST or MCP request has not loaded.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$temp = wp_tempnam( 'shilpi-html-package.zip' );
		$zip  = new ZipArchive();
		if ( ! $temp || true !== $zip->open( $temp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'shilpi_html_export', __( 'The export archive could not be created.', 'shilpi-html-studio' ) );
		}

		$pages    = (array) get_post_meta( $package_id, self::META_PAGES, true );
		$manifest = array(
			'format'     => self::FORMAT,
			'version'    => self::FORMAT_VERSION,
			'title'      => $package->post_title,
			'entry'      => (string) get_post_meta( $package_id, self::META_ENTRY, true ),
			'auto_forms' => (bool) get_post_meta( $package_id, self::META_AUTO_FORMS, true ),
			'generator'  => array( 'shilpi' => SHILPI_VERSION, 'html_studio' => SHILPI_HTML_STUDIO_VERSION, 'exported' => gmdate( 'c' ) ),
			'ai'         => array(
				'brief'            => Shilpi_HTML_Studio_Store::brief( $package_id ),
				'locked_files'     => Shilpi_HTML_Studio_Store::locked_files( $package_id ),
				'locked_selectors' => Shilpi_HTML_Studio_Store::locked_selectors( $package_id ),
				'permission'       => Shilpi_HTML_Studio_Store::ai_level( $package_id ),
			),
			'form_bridges' => Shilpi_HTML_Studio_Store::form_bridges( $package_id ),
			'pages'      => array(),
		);
		foreach ( $pages as $source => $page_id ) {
			$page = get_post( (int) $page_id );
			if ( $page ) {
				$manifest['pages'][] = array(
					'file'   => $source,
					'title'  => $page->post_title,
					'slug'   => $page->post_name,
					'status' => $page->post_status,
					'route'  => (string) get_post_meta( $page->ID, self::PAGE_META_DYNAMIC_ROUTE, true ),
					'head'   => Shilpi_HTML_Studio_Store::page_head( $page->ID ),
					'css'    => class_exists( 'Shilpi' ) ? Shilpi::get_page_css( $page->ID ) : '',
					'js'     => class_exists( 'Shilpi' ) ? Shilpi::get_page_js( $page->ID ) : '',
				);
			}
		}
		$zip->addFromString( self::MANIFEST, wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

		$overrides = Shilpi_HTML_Studio_Store::overrides( $package_id );
		$iterator  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $location['path'], FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $item ) {
			if ( ! $item->isFile() || $item->isLink() ) {
				continue;
			}
			$relative = ltrim( str_replace( wp_normalize_path( $location['path'] ), '', wp_normalize_path( $item->getPathname() ) ), '/' );
			if ( self::MANIFEST === $relative || in_array( $relative, array( 'index.php', '.htaccess' ), true ) || Shilpi_HTML_Studio_Store::is_override_file( $relative ) ) {
				continue;
			}

			// The export carries what visitors see: an override replaces its original.
			if ( ! $use_original && isset( $overrides[ $relative ] ) ) {
				$current = Shilpi_HTML_Studio_Store::read_file( $package_id, $relative );
				if ( is_string( $current ) ) {
					$zip->addFromString( $relative, $current );
					continue;
				}
			}

			if ( isset( $pages[ $relative ] ) ) {
				$source = file_get_contents( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- validated managed source.
				if ( is_string( $source ) ) {
					$working = self::working_body( (int) $pages[ $relative ], $source );
					$zip->addFromString( $relative, self::replace_body( $source, self::restore_body_scripts( $working, $source ) ) );
					continue;
				}
			}

			$zip->addFile( $item->getPathname(), $relative );
		}
		$zip->close();

		return $temp;
	}

	/** Delete managed files and move the generated pages to Trash. */
	public static function handle_delete() {
		self::require_manager();
		$package_id = absint( $_POST['package'] ?? 0 );
		check_admin_referer( self::DELETE_ACTION . '_' . $package_id );

		$package = get_post( $package_id );
		if ( ! $package || self::POST_TYPE !== $package->post_type ) {
			self::redirect_notice( 'error', __( 'That HTML package no longer exists.', 'shilpi-html-studio' ) );
		}

		self::delete_package( $package_id );
		self::redirect_notice( 'success', __( 'The package files were removed and its generated pages were moved to Trash.', 'shilpi-html-studio' ) );
	}

	/**
	 * Remove a package's files and move its pages to Trash.
	 *
	 * @param int $package_id Package.
	 * @return true|WP_Error
	 */
	public static function delete_package( $package_id ) {
		$package = get_post( (int) $package_id );
		if ( ! $package || self::POST_TYPE !== $package->post_type ) {
			return new WP_Error( 'shilpi_html_missing', __( 'That HTML package no longer exists.', 'shilpi-html-studio' ) );
		}

		foreach ( (array) get_post_meta( $package_id, self::META_PAGES, true ) as $page_id ) {
			if ( get_post( (int) $page_id ) ) {
				wp_trash_post( (int) $page_id );
			}
		}
		$location = self::package_location( $package_id );
		self::delete_tree( $location['path'] );
		wp_delete_post( $package_id, true );

		return true;
	}

	/* ------------------------------------------------------------------
	 * Admin screen
	 * ---------------------------------------------------------------- */

	/** Render the tabbed HTML Studio screen. */
	public static function render_admin_page() {
		self::require_manager();
		Shilpi_HTML_Studio_Admin::render();
	}

	/* ------------------------------------------------------------------
	 * Filesystem and value helpers
	 * ---------------------------------------------------------------- */

	/** Allowed browser assets and editable source companions; never server code. */
	public static function extension_allowed( $extension ) {
		return in_array(
			strtolower( (string) $extension ),
			array( 'html', 'htm', 'css', 'scss', 'sass', 'less', 'js', 'mjs', 'json', 'map', 'txt', 'md', 'xml', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp4', 'webm', 'ogv', 'mp3', 'wav', 'ogg', 'm4a', 'pdf' ),
			true
		);
	}

	/** Collapse a relative path without ever allowing traversal above its root. */
	public static function normalize_path( $path ) {
		$path = str_replace( '\\', '/', trim( (string) $path ) );
		if ( '' === $path || '/' === substr( $path, 0, 1 ) || false !== strpos( $path, "\0" ) ) {
			return '';
		}

		$clean = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				if ( ! $clean ) {
					return '';
				}
				array_pop( $clean );
				continue;
			}
			if ( preg_match( '/[\x00-\x1F\x7F]/', $segment ) ) {
				return '';
			}
			$clean[] = $segment;
		}

		return implode( '/', $clean );
	}

	/** Upload-base path and URL for one opaque storage key. */
	private static function storage_location( $storage ) {
		$uploads = wp_upload_dir();
		$relative = 'shilpi/html-packages/' . sanitize_file_name( $storage );

		return array(
			'path' => trailingslashit( $uploads['basedir'] ) . $relative,
			'url'  => trailingslashit( $uploads['baseurl'] ) . $relative,
		);
	}

	/** Managed package location, or empty path/URL for an invalid record. */
	public static function package_location( $package_id ) {
		$storage = (string) get_post_meta( (int) $package_id, self::META_STORAGE, true );

		return preg_match( '/^\d+-[a-z0-9]{12}$/', $storage )
			? self::storage_location( $storage )
			: array( 'path' => '', 'url' => '' );
	}

	/** Validated package relationship for one generated WordPress page. */
	public static function package_page_details( $page_id ) {
		$page_id    = (int) $page_id;
		$package_id = (int) get_post_meta( $page_id, self::PAGE_META_PACKAGE, true );
		$file       = self::normalize_path( (string) get_post_meta( $page_id, self::PAGE_META_FILE, true ) );

		if ( ! $page_id || ! $package_id || ! $file || self::POST_TYPE !== get_post_type( $package_id ) ) {
			return array();
		}

		return array( 'package_id' => $package_id, 'file' => $file );
	}

	/** Resolve a validated package-relative file path to disk. */
	public static function source_path( $package_id, $file ) {
		$location = self::package_location( $package_id );
		$file     = self::normalize_path( $file );
		if ( ! $location['path'] || ! $file ) {
			return '';
		}

		$root = realpath( $location['path'] );
		$path = realpath( trailingslashit( $location['path'] ) . $file );
		if ( ! $root || ! $path || 0 !== strpos( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( $root ) ) ) || ! is_file( $path ) ) {
			return '';
		}

		return $path;
	}

	/** URL-encode path segments while retaining the package directory tree. */
	public static function url_for_path( $base, $path ) {
		$segments = array_filter( explode( '/', self::normalize_path( $path ) ), 'strlen' );
		$encoded  = implode( '/', array_map( 'rawurlencode', $segments ) );

		return trailingslashit( $base ) . $encoded;
	}

	/** POSIX dirname without returning a dot for a root document. */
	public static function directory_name( $path ) {
		$directory = dirname( self::normalize_path( $path ) );

		return '.' === $directory ? '' : trim( $directory, '/' );
	}

	/** Ignore operating-system metadata, never real project files. */
	private static function ignored_archive_path( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		return 0 === strpos( $path, '__MACOSX/' ) || false !== strpos( $path, '/__MACOSX/' ) || '.DS_Store' === basename( $path );
	}

	/** Detect Unix symbolic links recorded inside a ZIP. */
	private static function is_link_entry( ZipArchive $zip, $index ) {
		$opsys = 0;
		$attr  = 0;
		if ( method_exists( $zip, 'getExternalAttributesIndex' ) && $zip->getExternalAttributesIndex( $index, $opsys, $attr ) ) {
			return 0120000 === ( ( $attr >> 16 ) & 0170000 );
		}

		return false;
	}

	/** Strip one wrapping folder when every useful file shares it. */
	public static function common_archive_root( array $paths ) {
		if ( ! $paths ) {
			return '';
		}
		$first = explode( '/', reset( $paths ) );
		if ( count( $first ) < 2 ) {
			return '';
		}
		$root = $first[0];
		foreach ( $paths as $path ) {
			if ( 0 !== strpos( $path, $root . '/' ) ) {
				return '';
			}
		}

		return $root;
	}

	/** Stable source fingerprint used to identify byte-identical imports. */
	private static function fingerprint( array $entries ) {
		$parts = array();
		foreach ( $entries as $path => $record ) {
			$parts[] = $path . ':' . (int) $record['size'] . ':' . (int) $record['crc'];
		}
		sort( $parts, SORT_STRING );

		return hash( 'sha256', implode( "\n", $parts ) );
	}

	/** Human title from an archive filename. */
	private static function title_from_filename( $filename ) {
		$name = preg_replace( '/\.zip$/i', '', basename( (string) $filename ) );
		$name = preg_replace( '/[-_]+/', ' ', (string) $name );

		return ucwords( trim( $name ) );
	}

	/** Prefer a meaningful <title>; generic template titles fall back to file. */
	public static function document_title( $html, $file ) {
		$title = '';
		if ( preg_match( '/<title\b[^>]*>(.*?)<\/title>/is', (string) $html, $match ) ) {
			$title = trim( wp_strip_all_tags( html_entity_decode( $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		}
		$fallback = ucwords( str_replace( array( '-', '_' ), ' ', pathinfo( $file, PATHINFO_FILENAME ) ) );

		return sanitize_text_field( $title ?: $fallback ?: __( 'Page', 'shilpi-html-studio' ) );
	}

	/** Unique-looking default slug for nested source paths. */
	private static function slug_from_path( $file ) {
		$without = preg_replace( '/\.(?:html?|HTML?)$/', '', self::normalize_path( $file ) );
		$without = preg_replace( '#/(?:index)$#i', '', (string) $without );
		$without = str_replace( '/', '-', trim( (string) $without, '/' ) );

		return sanitize_title( $without ?: 'page' );
	}

	/** Recursively remove only a resolved package/temp directory. */
	public static function delete_tree( $directory ) {
		if ( ! $directory || ! is_dir( $directory ) || is_link( $directory ) ) {
			return;
		}
		$items = new FilesystemIterator( $directory, FilesystemIterator::SKIP_DOTS );
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				self::delete_tree( $item->getPathname() );
			} else {
				unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- exact managed package target.
			}
		}
		rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- exact managed package target.
	}

	/** Enforce the capability appropriate for executable project imports. */
	public static function require_manager() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage executable HTML packages.', 'shilpi-html-studio' ), esc_html__( 'Shilpi', 'shilpi-html-studio' ), array( 'response' => 403 ) );
		}
	}

	/** Store one redirect-safe admin notice. */
	public static function redirect_notice( $type, $message, $tab = '', array $args = array() ) {
		set_transient(
			'shilpi_html_package_notice_' . get_current_user_id(),
			array( 'type' => 'error' === $type ? 'error' : 'success', 'message' => (string) $message ),
			MINUTE_IN_SECONDS
		);
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		if ( $tab ) {
			$args['tab'] = sanitize_key( $tab );
		}
		wp_safe_redirect( $args ? add_query_arg( $args, $url ) : $url );
		exit;
	}
}
