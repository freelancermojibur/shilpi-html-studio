<?php
/**
 * Operations shared by the admin screen and the MCP tools.
 *
 * One implementation per operation, so a person clicking a button and an
 * agent calling a tool get the same validation, the same receipts and the
 * same result. None of these functions writes to an uploaded file.
 *
 * @package Shilpi_HTML_Studio
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

/** Page, structure and source operations for HTML packages. */
final class Shilpi_HTML_Studio_Service {

	/** Largest base64 payload accepted from an agent (decoded). */
	const MAX_INLINE_BYTES = 30 * MB_IN_BYTES;

	/* ------------------------------------------------------------------
	 * Sources
	 * ---------------------------------------------------------------- */

	/**
	 * Resolve a ZIP from an attachment, a URL or base64 into a local file.
	 *
	 * @param array $args attachment_id | url | base64, filename?.
	 * @return array|WP_Error { path, name, temporary }.
	 */
	public static function fetch_zip( array $args ) {
		if ( ! empty( $args['attachment_id'] ) ) {
			$id   = absint( $args['attachment_id'] );
			$path = get_attached_file( $id );
			if ( ! $path || ! is_readable( $path ) || 'zip' !== strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
				return new WP_Error( 'shilpi_html_source', __( 'That Media Library item is not a readable ZIP file.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
			}
			return array( 'path' => $path, 'name' => basename( $path ), 'temporary' => false );
		}

		if ( ! empty( $args['url'] ) ) {
			$url = esc_url_raw( (string) $args['url'] );
			if ( ! wp_http_validate_url( $url ) ) {
				return new WP_Error( 'shilpi_html_source', __( 'That URL is not a valid public address.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$temporary = download_url( $url, 60 );
			if ( is_wp_error( $temporary ) ) {
				return $temporary;
			}
			$name = sanitize_file_name( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
			return array( 'path' => $temporary, 'name' => $name ? $name : 'package.zip', 'temporary' => true );
		}

		if ( ! empty( $args['base64'] ) ) {
			$data = base64_decode( (string) $args['base64'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- transport encoding for an uploaded ZIP.
			if ( false === $data || strlen( $data ) > self::MAX_INLINE_BYTES ) {
				return new WP_Error( 'shilpi_html_source', __( 'The base64 data is invalid or larger than 30 MB. Upload the ZIP to the Media Library and pass attachment_id instead.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
			}
			// wp_tempnam() lives in an admin file that a REST or MCP request has not loaded.
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$temporary = wp_tempnam( 'shilpi-html-inline.zip' );
			file_put_contents( $temporary, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temporary upload.
			return array( 'path' => $temporary, 'name' => sanitize_file_name( (string) ( $args['filename'] ?? 'package.zip' ) ), 'temporary' => true );
		}

		return new WP_Error( 'shilpi_html_source', __( 'Pass attachment_id, url or base64 for the ZIP.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
	}

	/* ------------------------------------------------------------------
	 * Package summaries
	 * ---------------------------------------------------------------- */

	/** Short description of one package. */
	public static function package_summary( $package_id, $with_pages = false ) {
		$package = Shilpi_HTML_Studio_Store::package( $package_id );
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		$pages   = Shilpi_HTML_Studio_Store::pages( $package_id );
		$root    = Shilpi_HTML_Studio_Store::root( $package_id );
		$files   = Shilpi_HTML_Studio_Util::list_tree( $root );
		$summary = array(
			'package_id'  => (int) $package_id,
			'title'       => $package->post_title,
			'entry'       => (string) get_post_meta( $package_id, Shilpi_HTML_Packages::META_ENTRY, true ),
			'page_count'  => count( $pages ),
			'files'       => count( array_filter( array_keys( $files ), static function ( $p ) { return ! Shilpi_HTML_Studio_Store::is_override_file( $p ); } ) ),
			'bytes'       => array_sum( wp_list_pluck( $files, 'size' ) ),
			'base_url'    => Shilpi_HTML_Packages::package_location( $package_id )['url'],
			'auto_forms'  => (bool) get_post_meta( $package_id, Shilpi_HTML_Packages::META_AUTO_FORMS, true ),
			'overrides'   => array_keys( Shilpi_HTML_Studio_Store::overrides( $package_id ) ),
			'chrome'      => Shilpi_HTML_Studio_Store::chrome( $package_id ),
			'site_chrome' => Shilpi_HTML_Studio_Dynamic::site_chrome( $package_id ),
			'menus'       => Shilpi_HTML_Studio_Dynamic::menus( $package_id ),
			'form_bridges' => Shilpi_HTML_Studio_Store::form_bridges( $package_id ),
			'imported'    => $package->post_date_gmt,
			'ai'          => Shilpi_HTML_Studio_Store::ai_context( $package_id ),
		);

		if ( $with_pages ) {
			$summary['pages'] = array();
			foreach ( $pages as $file => $page_id ) {
				$page = get_post( (int) $page_id );
				if ( ! $page ) {
					continue;
				}
				$summary['pages'][] = array(
					'page_id' => (int) $page_id,
					'file'    => $file,
					'title'   => $page->post_title,
					'slug'    => $page->post_name,
					'status'  => $page->post_status,
					'url'     => get_permalink( $page ),
					'route'   => (string) get_post_meta( $page_id, Shilpi_HTML_Packages::PAGE_META_DYNAMIC_ROUTE, true ),
					'front'   => 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $page_id,
				);
			}
		}

		return $summary;
	}

	/* ------------------------------------------------------------------
	 * Pages
	 * ---------------------------------------------------------------- */

	/** Package page details, or an error explaining what to use instead. */
	private static function page_details( $page_id ) {
		$details = Shilpi_HTML_Packages::package_page_details( (int) $page_id );
		if ( ! $details ) {
			return new WP_Error( 'shilpi_html_not_package_page', __( 'That page is not part of an HTML Studio package. Use the regular Shilpi page tools for it.', 'shilpi-html-studio' ), array( 'status' => 404 ) );
		}

		return $details;
	}

	/** The page's current working body. */
	private static function current_body( $page_id, $details ) {
		$path   = Shilpi_HTML_Packages::source_path( $details['package_id'], $details['file'] );
		$source = $path ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- managed package file.

		return array( Shilpi_HTML_Packages::working_body( (int) $page_id, $source ), $source );
	}

	/**
	 * Everything an agent needs to edit one package page safely.
	 *
	 * @param int $page_id Page.
	 * @return array|WP_Error
	 */
	public static function page_get( $page_id ) {
		$details = self::page_details( $page_id );
		if ( is_wp_error( $details ) ) {
			return $details;
		}

		list( $body, $source ) = self::current_body( $page_id, $details );
		$package_id = $details['package_id'];
		$location   = Shilpi_HTML_Packages::package_location( $package_id );
		$directory  = Shilpi_HTML_Packages::directory_name( $details['file'] );

		preg_match( '/<head\b[^>]*>(.*?)<\/head>/is', $source, $head_match );
		$head    = $head_match[1] ?? '';
		$styles  = array();
		$scripts = array();
		if ( preg_match_all( '/<link\b[^>]*>/i', $head, $links ) ) {
			foreach ( $links[0] as $link ) {
				if ( preg_match( '/stylesheet/i', (string) Shilpi_HTML_Studio_Util::attribute_value( $link, 'rel' ) ) ) {
					$styles[] = (string) Shilpi_HTML_Studio_Util::attribute_value( $link, 'href' );
				}
			}
		}
		if ( preg_match_all( '/<script\b([^>]*)>/i', $source, $found ) ) {
			foreach ( $found[1] as $attributes ) {
				$src       = Shilpi_HTML_Studio_Util::attribute_value( $attributes, 'src' );
				$scripts[] = null === $src ? '(inline script)' : $src;
			}
		}
		preg_match( '/<title\b[^>]*>(.*?)<\/title>/is', $source, $title );
		preg_match( '/<meta\b(?=[^>]*\bname\s*=\s*([\'"]?)description\1)[^>]*>/i', $source, $description );
		preg_match_all( '#data-shilpi-package-script\s*=\s*["\']?(\d+)#i', $body, $markers );

		$page = get_post( $page_id );

		return array(
			'page_id'        => (int) $page_id,
			'package_id'     => (int) $package_id,
			'file'           => $details['file'],
			'title'          => $page->post_title,
			'status'         => $page->post_status,
			'url'            => get_permalink( $page ),
			'builder_url'    => class_exists( 'Shilpi_Builder' ) ? Shilpi_Builder::url( $page_id ) : '',
			'route'          => (string) get_post_meta( $page_id, Shilpi_HTML_Packages::PAGE_META_DYNAMIC_ROUTE, true ),
			'relative_paths' => 'Relative URLs in the body resolve from ' . trailingslashit( $location['url'] ) . ( $directory ? $directory . '/' : '' ) . ' (the folder of ' . $details['file'] . ').',
			'head'           => array(
				'source_title'       => isset( $title[1] ) ? trim( wp_strip_all_tags( $title[1] ) ) : '',
				'source_description' => isset( $description[0] ) ? (string) Shilpi_HTML_Studio_Util::attribute_value( $description[0], 'content' ) : '',
				'override'           => Shilpi_HTML_Studio_Store::page_head( $page_id ),
				'stylesheets'        => $styles,
				'scripts'            => $scripts,
			),
			'script_markers' => array_map( 'intval', $markers[1] ),
			'body'           => $body,
			'page_css'       => class_exists( 'Shilpi' ) ? Shilpi::get_page_css( $page_id ) : '',
			'overrides'      => array_keys( Shilpi_HTML_Studio_Store::overrides( $package_id ) ),
			'ai'             => Shilpi_HTML_Studio_Store::ai_context( $package_id ),
			'rules'          => array(
				'Keep every <template data-shilpi-package-script="N"></template> marker: it is where the original script N runs.',
				'Do not add <script> to the body; put page JavaScript in Page JS (set_page_code).',
				'Styles: prefer page_css for small overrides; use html_package_files write for a package stylesheet.',
				'The uploaded file ' . $details['file'] . ' is never changed; this body is the WordPress working copy.',
			),
		);
	}

	/**
	 * Replace a package page's working body.
	 *
	 * @param int    $page_id Page.
	 * @param string $html    New body HTML.
	 * @param array  $options dry_run, allow_script_removal, via.
	 * @return array|WP_Error
	 */
	public static function page_update_body( $page_id, $html, array $options = array() ) {
		$details = self::page_details( $page_id );
		if ( is_wp_error( $details ) ) {
			return $details;
		}

		$via = (string) ( $options['via'] ?? 'admin' );
		if ( 'mcp' === $via ) {
			$allowed = Shilpi_HTML_Studio_Store::ai_allows( $details['package_id'], 'edit' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}

		$html = (string) $html;
		if ( '' === trim( $html ) ) {
			return new WP_Error( 'shilpi_html_empty', __( 'The new body is empty.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
		}
		if ( preg_match( '/<body\b/i', $html ) ) {
			$html = Shilpi_HTML_Packages::body_inner_html( $html );
		}

		list( $before, $source ) = self::current_body( $page_id, $details );

		preg_match_all( '#data-shilpi-package-script\s*=\s*["\']?(\d+)#i', $before, $had );
		preg_match_all( '#data-shilpi-package-script\s*=\s*["\']?(\d+)#i', $html, $has );
		$lost = array_values( array_diff( $had[1], $has[1] ) );
		if ( $lost && empty( $options['allow_script_removal'] ) ) {
			return new WP_Error(
				'shilpi_html_script_markers',
				sprintf(
					/* translators: %s: marker numbers. */
					__( 'The new body drops script markers %s. Keep every <template data-shilpi-package-script="N"></template> in place, or pass allow_script_removal: true if the owner asked for those scripts to move to the end of the page.', 'shilpi-html-studio' ),
					implode( ', ', $lost )
				),
				array( 'status' => 409 )
			);
		}

		if ( 'mcp' === $via ) {
			$locked = Shilpi_HTML_Studio_Store::check_selector_locks( $details['package_id'], $before, $html );
			if ( is_wp_error( $locked ) ) {
				return $locked;
			}
		}

		$warnings = array();
		if ( preg_match( '/<script\b/i', $html ) ) {
			$warnings[] = 'The body contains a new <script>. It runs for visitors; Page JS is the usual place for page code.';
		}
		$root = Shilpi_HTML_Studio_Store::root( $details['package_id'] );
		foreach ( array( 'src', 'href' ) as $attr ) {
			if ( preg_match_all( '/\b' . $attr . '\s*=\s*(["\'])(.*?)\1/i', $html, $refs ) ) {
				foreach ( array_unique( $refs[2] ) as $ref ) {
					$target = Shilpi_HTML_Studio_Audit::resolve( $details['file'], $ref );
					if ( $target && ! preg_match( '/\.html?$/i', $target ) && ! Shilpi_HTML_Studio_Util::contained_path( $root, $target ) ) {
						$warnings[] = 'Missing file referenced: ' . $ref;
					}
				}
			}
		}

		if ( ! empty( $options['dry_run'] ) ) {
			return array(
				'dry_run'  => true,
				'diff'     => Shilpi_HTML_Studio_Util::unified_diff( $before, $html, $details['file'] . ' (body)', 300 ),
				'warnings' => $warnings,
			);
		}

		$saved = Shilpi::save_html( $page_id, $html, array( 'user_id' => get_current_user_id() ) );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		update_post_meta( $page_id, Shilpi_HTML_Packages::PAGE_META_EDITABLE, 1 );

		$after   = (string) get_post_field( 'post_content', $page_id, 'raw' );
		$receipt = Shilpi_HTML_Studio_Store::record(
			$details['package_id'],
			array( 'action' => 'update_body', 'target' => $details['file'], 'via' => $via, 'summary' => 'Page body updated: ' . $details['file'] ),
			array( 'type' => 'body', 'page_id' => (int) $page_id, 'content' => $before )
		);

		return array(
			'saved'    => true,
			'receipt'  => $receipt['receipt'],
			'url'      => get_permalink( $page_id ),
			'diff'     => Shilpi_HTML_Studio_Util::unified_diff( $before, $after, $details['file'] . ' (body)', 200 ),
			'warnings' => $warnings,
		);
	}

	/** Put a page back to the body of its uploaded file. */
	public static function page_reset( $page_id, $via = 'admin' ) {
		$details = self::page_details( $page_id );
		if ( is_wp_error( $details ) ) {
			return $details;
		}
		if ( 'mcp' === $via ) {
			$allowed = Shilpi_HTML_Studio_Store::ai_allows( $details['package_id'], 'edit' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}

		list( $before, $source ) = self::current_body( $page_id, $details );
		$fresh = Shilpi_HTML_Packages::editable_body( $source );
		wp_update_post( array( 'ID' => (int) $page_id, 'post_content' => wp_slash( $fresh ) ) );
		update_post_meta( $page_id, Shilpi_HTML_Packages::PAGE_META_EDITABLE, 1 );

		$receipt = Shilpi_HTML_Studio_Store::record(
			$details['package_id'],
			array( 'action' => 'reset_to_source', 'target' => $details['file'], 'via' => $via, 'summary' => 'Page body reset to the uploaded file: ' . $details['file'] ),
			array( 'type' => 'body', 'page_id' => (int) $page_id, 'content' => $before )
		);

		return array( 'reset' => true, 'receipt' => $receipt['receipt'] );
	}

	/**
	 * Title, description and indexing for one page, without editing the file.
	 *
	 * @param int   $page_id Page.
	 * @param array $meta    title, description, noindex, wp_title.
	 * @param string $via    admin or mcp.
	 * @return array|WP_Error
	 */
	public static function page_set_meta( $page_id, array $meta, $via = 'admin' ) {
		$details = self::page_details( $page_id );
		if ( is_wp_error( $details ) ) {
			return $details;
		}
		if ( 'mcp' === $via ) {
			$allowed = Shilpi_HTML_Studio_Store::ai_allows( $details['package_id'], 'edit' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}

		$previous = Shilpi_HTML_Studio_Store::page_head( $page_id );
		$head     = $previous;
		foreach ( array( 'title', 'description' ) as $key ) {
			if ( array_key_exists( $key, $meta ) ) {
				$head[ $key ] = sanitize_text_field( (string) $meta[ $key ] );
			}
		}
		if ( array_key_exists( 'noindex', $meta ) ) {
			$head['noindex'] = (bool) $meta['noindex'];
		}
		update_post_meta( $page_id, Shilpi_HTML_Studio_Store::PAGE_META_HEAD, $head );

		$undo = array( 'type' => 'page_head', 'page_id' => (int) $page_id, 'head' => $previous );
		if ( ! empty( $meta['wp_title'] ) ) {
			$undo['title'] = get_the_title( $page_id );
			wp_update_post( array( 'ID' => (int) $page_id, 'post_title' => sanitize_text_field( (string) $meta['wp_title'] ) ) );
		}

		$receipt = Shilpi_HTML_Studio_Store::record(
			$details['package_id'],
			array( 'action' => 'set_meta', 'target' => $details['file'], 'via' => $via, 'summary' => 'Title/description set for ' . $details['file'] ),
			$undo
		);

		return array( 'head' => $head, 'receipt' => $receipt['receipt'] );
	}

	/**
	 * Route a page: normal, front, archive-post, single-post or notfound.
	 *
	 * @return array|WP_Error
	 */
	public static function page_set_route( $page_id, $route, $via = 'admin' ) {
		$details = self::page_details( $page_id );
		if ( is_wp_error( $details ) ) {
			return $details;
		}
		if ( 'mcp' === $via ) {
			$allowed = Shilpi_HTML_Studio_Store::ai_allows( $details['package_id'], 'edit' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}

		$route = (string) $route;
		if ( ! in_array( $route, array_merge( array( 'normal', 'front' ), Shilpi_HTML_Packages::DYNAMIC_ROUTES ), true ) ) {
			return new WP_Error( 'shilpi_html_route', __( 'Route must be normal, front, archive-post, single-post or notfound.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
		}

		$undo = array(
			'type'          => 'route',
			'page_id'       => (int) $page_id,
			'route'         => (string) get_post_meta( $page_id, Shilpi_HTML_Packages::PAGE_META_DYNAMIC_ROUTE, true ),
			'show_on_front' => (string) get_option( 'show_on_front' ),
			'page_on_front' => (int) get_option( 'page_on_front' ),
		);

		if ( 'front' === $route ) {
			if ( 'publish' !== get_post_status( $page_id ) ) {
				return new WP_Error( 'shilpi_html_route', __( 'Only a published page can be the homepage.', 'shilpi-html-studio' ), array( 'status' => 409 ) );
			}
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', (int) $page_id );
		} else {
			Shilpi_HTML_Packages::set_dynamic_route( $page_id, 'normal' === $route ? '' : $route );
		}

		$receipt = Shilpi_HTML_Studio_Store::record(
			$details['package_id'],
			array( 'action' => 'set_route', 'target' => $details['file'], 'via' => $via, 'summary' => sprintf( '%s now serves the "%s" route.', $details['file'], $route ) ),
			$undo
		);

		return array( 'route' => $route, 'receipt' => $receipt['receipt'] );
	}

	/* ------------------------------------------------------------------
	 * Shared chrome
	 * ---------------------------------------------------------------- */

	/**
	 * Repeated header/footer blocks across a package's pages.
	 *
	 * @return array|WP_Error
	 */
	public static function detect_chrome( $package_id ) {
		$package = Shilpi_HTML_Studio_Store::package( $package_id );
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		$documents = array();
		foreach ( Shilpi_HTML_Studio_Store::pages( $package_id ) as $file => $page_id ) {
			$details = Shilpi_HTML_Packages::package_page_details( (int) $page_id );
			if ( $details ) {
				list( $body ) = self::current_body( (int) $page_id, $details );
				$documents[ $file ] = array( 'html' => $body );
			}
		}

		return array(
			'configured' => Shilpi_HTML_Studio_Store::chrome( $package_id ),
			'candidates' => Shilpi_HTML_Studio_Audit::chrome_candidates( $documents, array( 'chrome' => array() ) ),
		);
	}

	/**
	 * Move a repeated block into one Shilpi template that every page renders.
	 *
	 * The page files and working copies keep their own copy (so an export is
	 * still the complete static site); at render time the matching element
	 * is replaced by the template, and the Builder edits the template once.
	 *
	 * @param int    $package_id Package.
	 * @param string $part       header or footer.
	 * @param string $selector   Simple selector of the block.
	 * @param array  $options    source_file, dry_run, via.
	 * @return array|WP_Error
	 */
	public static function extract_chrome( $package_id, $part, $selector, array $options = array() ) {
		$package = Shilpi_HTML_Studio_Store::package( $package_id );
		if ( is_wp_error( $package ) ) {
			return $package;
		}
		$via = (string) ( $options['via'] ?? 'admin' );
		if ( 'mcp' === $via ) {
			$allowed = Shilpi_HTML_Studio_Store::ai_allows( $package_id, 'edit' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}

		$part = in_array( $part, array( 'header', 'footer' ), true ) ? $part : '';
		if ( ! $part || null === Shilpi_HTML_Studio_Util::parse_selector( $selector ) ) {
			return new WP_Error( 'shilpi_html_chrome', __( 'Pass part (header or footer) and a simple selector such as #header or footer.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
		}

		$pages  = Shilpi_HTML_Studio_Store::pages( $package_id );
		$source = ! empty( $options['source_file'] ) ? Shilpi_HTML_Packages::normalize_path( (string) $options['source_file'] ) : (string) get_post_meta( $package_id, Shilpi_HTML_Packages::META_ENTRY, true );
		if ( empty( $pages[ $source ] ) ) {
			return new WP_Error( 'shilpi_html_chrome', __( 'The source file is not a page of this package.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
		}

		$details = Shilpi_HTML_Packages::package_page_details( (int) $pages[ $source ] );
		list( $body ) = self::current_body( (int) $pages[ $source ], $details );
		$match = Shilpi_HTML_Studio_Util::find_element( $body, $selector );
		if ( ! $match ) {
			return new WP_Error( 'shilpi_html_chrome', __( 'No element matches that selector on the source page.', 'shilpi-html-studio' ), array( 'status' => 404 ) );
		}
		if ( false !== stripos( $match['html'], 'data-shilpi-package-script' ) || false !== stripos( $match['html'], '<script' ) ) {
			return new WP_Error( 'shilpi_html_chrome', __( 'That block contains scripts; it cannot move into a template without changing how they run.', 'shilpi-html-studio' ), array( 'status' => 409 ) );
		}
		if ( 'mcp' === $via ) {
			foreach ( Shilpi_HTML_Studio_Store::locked_selectors( $package_id ) as $locked ) {
				if ( Shilpi_HTML_Studio_Util::find_element( $match['html'], $locked ) || $locked === $selector ) {
					return new WP_Error( 'shilpi_html_locked_selector', __( 'The site owner locked part of that block.', 'shilpi-html-studio' ), array( 'status' => 403 ) );
				}
			}
		}

		$covered = array();
		foreach ( $pages as $file => $page_id ) {
			$page_details = Shilpi_HTML_Packages::package_page_details( (int) $page_id );
			if ( ! $page_details ) {
				continue;
			}
			list( $page_body ) = self::current_body( (int) $page_id, $page_details );
			if ( Shilpi_HTML_Studio_Util::find_element( $page_body, $selector ) ) {
				$covered[] = $file;
			}
		}

		// Assets become absolute so the template renders the same in the Builder,
		// in other documents and in subfolders. Links stay relative: the package
		// renderer maps them to WordPress pages.
		$base     = trailingslashit( Shilpi_HTML_Packages::package_location( $package_id )['url'] );
		$template = self::absolutize_assets( $match['html'], $base, $source );
		$template = (string) preg_replace( '/\s(?:aria-current\s*=\s*("[^"]*"|\'[^\']*\'))/i', '', $template );

		if ( ! empty( $options['dry_run'] ) ) {
			return array(
				'dry_run'       => true,
				'part'          => $part,
				'selector'      => $selector,
				'source_file'   => $source,
				'pages_covered' => $covered,
				'template_html' => $template,
				'note'          => 'Per-page "active" menu states become the same on every page once the block is shared.',
			);
		}

		$template_id = wp_insert_post(
			array(
				'post_type'   => class_exists( 'Shilpi_Templates' ) ? Shilpi_Templates::POST_TYPE : 'shilpi_template',
				'post_status' => 'publish',
				'post_title'  => sprintf( '%s %s', $package->post_title, ucfirst( $part ) ),
				'post_name'   => sanitize_title( $package->post_name . '-' . $part ),
			),
			true
		);
		if ( is_wp_error( $template_id ) ) {
			return $template_id;
		}
		update_post_meta( $template_id, class_exists( 'Shilpi_Templates' ) ? Shilpi_Templates::META_TYPE : '_shilpi_template_type', 'part' );
		Shilpi::enable( $template_id );
		$saved = Shilpi::save_html( $template_id, $template, array( 'user_id' => get_current_user_id() ) );
		if ( is_wp_error( $saved ) ) {
			wp_delete_post( $template_id, true );
			return $saved;
		}

		$previous        = Shilpi_HTML_Studio_Store::chrome( $package_id );
		$chrome          = $previous;
		$chrome[ $part ] = array( 'selector' => $selector, 'template_id' => (int) $template_id );
		update_post_meta( $package_id, Shilpi_HTML_Studio_Store::META_CHROME, $chrome );

		$receipt = Shilpi_HTML_Studio_Store::record(
			$package_id,
			array( 'action' => 'extract_chrome', 'target' => $part, 'via' => $via, 'summary' => sprintf( 'Shared %s (%s) moved into template #%d for %d pages.', $part, $selector, $template_id, count( $covered ) ) ),
			array( 'type' => 'settings', 'key' => Shilpi_HTML_Studio_Store::META_CHROME, 'value' => $previous, 'trash_template' => (int) $template_id )
		);

		return array(
			'template_id'   => (int) $template_id,
			'edit_url'      => class_exists( 'Shilpi_Builder' ) ? Shilpi_Builder::url( $template_id ) : '',
			'pages_covered' => $covered,
			'receipt'       => $receipt['receipt'],
		);
	}

	/** Stop sharing a block; pages show their own copy again. */
	public static function release_chrome( $package_id, $part, $via = 'admin' ) {
		if ( 'mcp' === $via ) {
			$allowed = Shilpi_HTML_Studio_Store::ai_allows( $package_id, 'edit' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}
		$previous = Shilpi_HTML_Studio_Store::chrome( $package_id );
		if ( ! isset( $previous[ $part ] ) ) {
			return new WP_Error( 'shilpi_html_chrome', __( 'That part is not shared.', 'shilpi-html-studio' ), array( 'status' => 404 ) );
		}
		$chrome = $previous;
		unset( $chrome[ $part ] );
		update_post_meta( $package_id, Shilpi_HTML_Studio_Store::META_CHROME, $chrome );

		$receipt = Shilpi_HTML_Studio_Store::record(
			$package_id,
			array( 'action' => 'release_chrome', 'target' => $part, 'via' => $via, 'summary' => sprintf( 'Pages show their own %s again (the template is kept).', $part ) ),
			array( 'type' => 'settings', 'key' => Shilpi_HTML_Studio_Store::META_CHROME, 'value' => $previous )
		);

		return array( 'released' => $part, 'receipt' => $receipt['receipt'] );
	}

	/** Make relative asset URLs absolute, leaving links alone. */
	private static function absolutize_assets( $html, $base, $from_file ) {
		return (string) preg_replace_callback(
			'/(<(?:img|source|video|audio|image|use)\b[^>]*?\b(?:src|srcset|poster|xlink:href)\s*=\s*)(["\'])(.*?)\2/is',
			static function ( $match ) use ( $base, $from_file ) {
				$parts = array();
				foreach ( explode( ',', $match[3] ) as $candidate ) {
					$candidate = trim( $candidate );
					$bits      = preg_split( '/\s+/', $candidate, 2 );
					$target    = Shilpi_HTML_Studio_Audit::resolve( $from_file, $bits[0] );
					if ( $target ) {
						$bits[0] = $base . implode( '/', array_map( 'rawurlencode', explode( '/', $target ) ) );
					}
					$parts[] = implode( ' ', $bits );
				}

				return $match[1] . $match[2] . esc_attr( implode( ', ', $parts ) ) . $match[2];
			},
			(string) preg_replace_callback(
				'/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i',
				static function ( $match ) use ( $base, $from_file ) {
					$target = Shilpi_HTML_Studio_Audit::resolve( $from_file, $match[2] );
					return $target ? 'url(' . $match[1] . $base . implode( '/', array_map( 'rawurlencode', explode( '/', $target ) ) ) . $match[1] . ')' : $match[0];
				},
				(string) $html
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Forms
	 * ---------------------------------------------------------------- */

	/** Every form in a package and whether it reaches Shilpi Forms. */
	public static function list_forms( $package_id ) {
		$report = Shilpi_HTML_Studio_Audit::package( $package_id );
		if ( is_wp_error( $report ) ) {
			return $report;
		}

		$forms = array();
		foreach ( Shilpi_HTML_Studio_Store::pages( $package_id ) as $file => $page_id ) {
			$details = Shilpi_HTML_Packages::package_page_details( (int) $page_id );
			if ( ! $details ) {
				continue;
			}
			list( $body ) = self::current_body( (int) $page_id, $details );
			foreach ( Shilpi_HTML_Studio_Audit::forms( $body ) as $form ) {
				$form['file'] = $file;
				$forms[]      = $form;
			}
		}

		$unconnected = array_values(
			array_filter(
				$report['issues'],
				static function ( $issue ) {
					return 'form_not_connected' === $issue['code'];
				}
			)
		);

		return array( 'forms' => $forms, 'bridges' => Shilpi_HTML_Studio_Store::form_bridges( $package_id ), 'not_connected' => $unconnected, 'forms_enabled' => class_exists( 'Shilpi_Forms' ) && Shilpi_Forms::enabled() );
	}

	/**
	 * Connect a form to Shilpi Forms by selector, at render time only.
	 *
	 * @return array|WP_Error
	 */
	public static function connect_form( $package_id, array $bridge, $via = 'admin' ) {
		$package = Shilpi_HTML_Studio_Store::package( $package_id );
		if ( is_wp_error( $package ) ) {
			return $package;
		}
		if ( 'mcp' === $via ) {
			$allowed = Shilpi_HTML_Studio_Store::ai_allows( $package_id, 'edit' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}

		$clean = Shilpi_HTML_Studio_Staging::clean_bridges( array( $bridge ) );
		if ( ! $clean ) {
			return new WP_Error( 'shilpi_html_form', __( 'Pass a simple selector such as form#contact or form.contact-form.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
		}
		$clean = $clean[0];

		$matches = 0;
		foreach ( Shilpi_HTML_Studio_Store::pages( $package_id ) as $file => $page_id ) {
			if ( '*' !== $clean['file'] && $clean['file'] !== $file ) {
				continue;
			}
			$details = Shilpi_HTML_Packages::package_page_details( (int) $page_id );
			if ( ! $details ) {
				continue;
			}
			list( $body ) = self::current_body( (int) $page_id, $details );
			$match = Shilpi_HTML_Studio_Util::find_element( $body, $clean['selector'] );
			if ( $match && 'form' === $match['tag'] ) {
				++$matches;
			}
		}
		if ( ! $matches ) {
			return new WP_Error( 'shilpi_html_form', __( 'No form on the chosen page(s) matches that selector.', 'shilpi-html-studio' ), array( 'status' => 404 ) );
		}

		$previous = Shilpi_HTML_Studio_Store::form_bridges( $package_id );
		$bridges  = array_values(
			array_filter(
				$previous,
				static function ( $existing ) use ( $clean ) {
					return ! ( $existing['file'] === $clean['file'] && $existing['selector'] === $clean['selector'] );
				}
			)
		);
		$bridges[] = $clean;
		update_post_meta( $package_id, Shilpi_HTML_Studio_Store::META_FORM_BRIDGES, $bridges );

		$receipt = Shilpi_HTML_Studio_Store::record(
			$package_id,
			array( 'action' => 'connect_form', 'target' => $clean['selector'], 'via' => $via, 'summary' => sprintf( 'Form %s on %s now sends to Shilpi Forms as "%s".', $clean['selector'], '*' === $clean['file'] ? 'every page' : $clean['file'], $clean['name'] ) ),
			array( 'type' => 'settings', 'key' => Shilpi_HTML_Studio_Store::META_FORM_BRIDGES, 'value' => $previous )
		);

		return array(
			'connected'     => $clean,
			'pages_matched' => $matches,
			'receipt'       => $receipt['receipt'],
			'note'          => class_exists( 'Shilpi_Forms' ) && Shilpi_Forms::enabled() ? 'Submissions appear under Shilpi → Forms. If the template also runs its own submit JavaScript, test once to make sure only one handler sends.' : 'Shilpi Forms is switched off on this site; turn it on in Shilpi settings.',
		);
	}

	/** Remove a form bridge. */
	public static function disconnect_form( $package_id, $selector, $file = '*', $via = 'admin' ) {
		if ( 'mcp' === $via ) {
			$allowed = Shilpi_HTML_Studio_Store::ai_allows( $package_id, 'edit' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}
		$previous = Shilpi_HTML_Studio_Store::form_bridges( $package_id );
		$file     = '*' === $file ? '*' : Shilpi_HTML_Packages::normalize_path( (string) $file );
		$bridges  = array_values(
			array_filter(
				$previous,
				static function ( $existing ) use ( $selector, $file ) {
					return ! ( $existing['selector'] === $selector && $existing['file'] === $file );
				}
			)
		);
		if ( count( $bridges ) === count( $previous ) ) {
			return new WP_Error( 'shilpi_html_form', __( 'No bridge with that selector exists.', 'shilpi-html-studio' ), array( 'status' => 404 ) );
		}
		update_post_meta( $package_id, Shilpi_HTML_Studio_Store::META_FORM_BRIDGES, $bridges );

		$receipt = Shilpi_HTML_Studio_Store::record(
			$package_id,
			array( 'action' => 'disconnect_form', 'target' => $selector, 'via' => $via, 'summary' => 'Form bridge removed: ' . $selector ),
			array( 'type' => 'settings', 'key' => Shilpi_HTML_Studio_Store::META_FORM_BRIDGES, 'value' => $previous )
		);

		return array( 'disconnected' => $selector, 'receipt' => $receipt['receipt'] );
	}

	/* ------------------------------------------------------------------
	 * Export for agents
	 * ---------------------------------------------------------------- */

	/**
	 * Build an export and return a short-lived download URL.
	 *
	 * @return array|WP_Error
	 */
	public static function export_link( $package_id, $use_original = false ) {
		$file = Shilpi_HTML_Packages::export_to_file( $package_id, $use_original );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$uploads   = wp_upload_dir();
		$directory = trailingslashit( $uploads['basedir'] ) . 'shilpi/html-studio-exports';
		wp_mkdir_p( $directory );
		Shilpi_HTML_Studio_Util::protect_directory( $directory );

		foreach ( glob( $directory . '/*.zip' ) ?: array() as $old ) {
			if ( filemtime( $old ) < time() - 15 * MINUTE_IN_SECONDS ) {
				wp_delete_file( $old );
			}
		}

		$name   = strtolower( wp_generate_password( 32, false, false ) ) . '.zip';
		$target = $directory . '/' . $name;
		if ( ! @rename( $file, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- explicit fallback below.
			copy( $file, $target );
			wp_delete_file( $file );
		}
		wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, 'shilpi_html_studio_delete_export', array( $target ) );

		return array(
			'url'      => trailingslashit( $uploads['baseurl'] ) . 'shilpi/html-studio-exports/' . $name,
			'bytes'    => filesize( $target ),
			'expires'  => gmdate( 'c', time() + 15 * MINUTE_IN_SECONDS ),
			'contents' => $use_original ? 'uploaded originals + Builder page edits' : 'what visitors see: overrides applied + Builder page edits',
		);
	}

	/** Cron callback: remove one expired export. */
	public static function delete_export( $path ) {
		$uploads = wp_upload_dir();
		$base    = trailingslashit( wp_normalize_path( trailingslashit( $uploads['basedir'] ) . 'shilpi/html-studio-exports' ) );
		if ( 0 === strpos( wp_normalize_path( (string) $path ), $base ) && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
