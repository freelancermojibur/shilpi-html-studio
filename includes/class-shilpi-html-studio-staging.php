<?php
/**
 * Staging: look at an upload, and change it if the owner agrees, before import.
 *
 * A staged upload is kept twice: the original ZIP exactly as received, and a
 * working copy of its files. Nothing is public and no WordPress page exists
 * until the upload is committed. Committing an untouched staging imports the
 * original ZIP byte for byte; committing an edited one imports the working
 * copy, and the diff of every change stays visible until then.
 *
 * @package Shilpi_HTML_Studio
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

/** Private pre-import area for HTML packages. */
final class Shilpi_HTML_Studio_Staging {

	const POST_TYPE   = 'shilpi_html_stage';
	const META_DIR    = '_shilpi_html_stage_dir';
	const META_CONFIG = '_shilpi_html_stage_config';
	const META_ENTRIES = '_shilpi_html_stage_entries';
	const META_MANIFEST = '_shilpi_html_stage_manifest';
	const META_EDITS  = '_shilpi_html_stage_edits';
	const META_SOURCE = '_shilpi_html_stage_source';
	const TTL         = 3 * DAY_IN_SECONDS;
	const CRON        = 'shilpi_html_studio_purge_staging';

	/** Register the private record type and the daily clean-up. */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( self::CRON, array( __CLASS__, 'purge_expired' ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/** Private record type for staged uploads. */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'public'          => false,
				'show_ui'         => false,
				'show_in_rest'    => false,
				'rewrite'         => false,
				'query_var'       => false,
				'capability_type' => 'page',
				'map_meta_cap'    => true,
				'supports'        => array( 'title', 'author' ),
			)
		);
	}

	/** Root of all staging directories. */
	private static function base_directory() {
		$uploads = wp_upload_dir();
		$base    = trailingslashit( $uploads['basedir'] ) . 'shilpi/html-studio-staging';
		if ( ! is_dir( $base ) ) {
			wp_mkdir_p( $base );
		}
		Shilpi_HTML_Studio_Util::protect_directory( $base, true );

		return $base;
	}

	/** Absolute directory for one staging record, or ''. */
	public static function directory( $stage_id ) {
		$key = (string) get_post_meta( (int) $stage_id, self::META_DIR, true );
		if ( ! preg_match( '/^[a-z0-9]{32}$/', $key ) ) {
			return '';
		}
		$directory = trailingslashit( self::base_directory() ) . $key;

		return is_dir( $directory ) ? $directory : '';
	}

	/** The working-copy directory. */
	public static function work_directory( $stage_id ) {
		$directory = self::directory( $stage_id );

		return $directory ? $directory . '/work' : '';
	}

	/**
	 * Stage a ZIP file.
	 *
	 * @param string $zip_file    Path to a readable ZIP (it is copied).
	 * @param string $name        Package name.
	 * @param string $source_name Original filename.
	 * @param string $via         admin or mcp.
	 * @return array|WP_Error Staging summary.
	 */
	public static function stage( $zip_file, $name = '', $source_name = '', $via = 'admin' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'shilpi_html_zip_missing', __( 'This server cannot read ZIP packages.', 'shilpi-html-studio' ) );
		}
		if ( ! is_readable( $zip_file ) || filesize( $zip_file ) > Shilpi_HTML_Packages::MAX_ARCHIVE_BYTES ) {
			return new WP_Error( 'shilpi_html_zip_size', __( 'The package is missing or exceeds the 64 MB compressed limit.', 'shilpi-html-studio' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_file ) ) {
			return new WP_Error( 'shilpi_html_zip_invalid', __( 'The file is not a readable ZIP archive.', 'shilpi-html-studio' ) );
		}

		$scan = Shilpi_HTML_Packages::scan_archive( $zip );
		if ( is_wp_error( $scan ) ) {
			$zip->close();
			return $scan;
		}

		$html = array_values(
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

		$key       = strtolower( wp_generate_password( 32, false, false ) );
		$directory = trailingslashit( self::base_directory() ) . $key;
		if ( ! wp_mkdir_p( $directory . '/work' ) ) {
			$zip->close();
			return new WP_Error( 'shilpi_html_write', __( 'The staging directory could not be created.', 'shilpi-html-studio' ) );
		}
		Shilpi_HTML_Studio_Util::protect_directory( $directory, true );

		$written = Shilpi_HTML_Packages::extract_entries( $zip, $scan['entries'], $directory . '/work' );
		$zip->close();
		if ( is_wp_error( $written ) || ! copy( $zip_file, $directory . '/original.zip' ) ) {
			self::remove_directory( $directory );
			return is_wp_error( $written ) ? $written : new WP_Error( 'shilpi_html_write', __( 'The original ZIP could not be kept.', 'shilpi-html-studio' ) );
		}

		$source_name = sanitize_file_name( $source_name ? $source_name : basename( $zip_file ) );
		$manifest    = $scan['manifest'];
		$title       = sanitize_text_field( $name ? $name : ( ! empty( $manifest['title'] ) ? $manifest['title'] : ucwords( trim( (string) preg_replace( '/[-_]+/', ' ', (string) preg_replace( '/\.zip$/i', '', $source_name ) ) ) ) ) );
		$entry       = Shilpi_HTML_Packages::normalize_path( (string) ( $manifest['entry'] ?? '' ) );
		if ( ! in_array( $entry, $html, true ) ) {
			$entry = in_array( 'index.html', $html, true ) ? 'index.html' : $html[0];
		}

		$stage_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'private',
				'post_title'  => $title ? $title : __( 'HTML package', 'shilpi-html-studio' ),
				'post_author' => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $stage_id ) ) {
			self::remove_directory( $directory );
			return $stage_id;
		}

		$index = array();
		foreach ( $scan['entries'] as $logical => $record ) {
			$index[ $logical ] = array( 'index' => (int) $record['index'], 'size' => (int) $record['size'] );
		}

		update_post_meta( $stage_id, self::META_DIR, $key );
		update_post_meta( $stage_id, self::META_ENTRIES, $index );
		update_post_meta( $stage_id, self::META_MANIFEST, $manifest ? wp_slash( wp_json_encode( $manifest ) ) : '' );
		update_post_meta( $stage_id, self::META_EDITS, array() );
		update_post_meta( $stage_id, self::META_SOURCE, array( 'name' => $source_name, 'sha256' => hash_file( 'sha256', $directory . '/original.zip' ), 'via' => $via, 'expires' => time() + self::TTL ) );
		update_post_meta(
			$stage_id,
			self::META_CONFIG,
			array(
				'entry'        => $entry,
				'pages'        => $html,
				'page_config'  => array(),
				'auto_forms'   => isset( $manifest['auto_forms'] ) ? (bool) $manifest['auto_forms'] : true,
				'form_bridges' => array(),
				'status'       => 'draft',
				'front_page'   => false,
				'ai'           => array(),
			)
		);

		return self::summary( $stage_id );
	}

	/** Staged record or error. */
	public static function get( $stage_id ) {
		$post = get_post( (int) $stage_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type || ! self::directory( $post->ID ) ) {
			return new WP_Error( 'shilpi_html_stage_missing', __( 'That staged upload does not exist or has expired.', 'shilpi-html-studio' ), array( 'status' => 404 ) );
		}

		return $post;
	}

	/** All staged uploads, newest first. */
	public static function all() {
		self::purge_expired();

		return get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 50,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
	}

	/** Configuration of a staged upload. */
	public static function config( $stage_id ) {
		$config = get_post_meta( (int) $stage_id, self::META_CONFIG, true );

		return is_array( $config ) ? $config : array();
	}

	/** Edit log of a staged upload. */
	public static function edits( $stage_id ) {
		$edits = get_post_meta( (int) $stage_id, self::META_EDITS, true );

		return is_array( $edits ) ? $edits : array();
	}

	/** Compact description of a staged upload. */
	public static function summary( $stage_id ) {
		$post = self::get( $stage_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$source = (array) get_post_meta( $post->ID, self::META_SOURCE, true );
		$files  = Shilpi_HTML_Studio_Util::list_tree( self::work_directory( $post->ID ) );
		$html   = array();
		foreach ( array_keys( $files ) as $path ) {
			if ( preg_match( '/\.html?$/i', $path ) ) {
				$html[] = $path;
			}
		}

		return array(
			'stage_id'  => (int) $post->ID,
			'name'      => $post->post_title,
			'source'    => $source,
			'files'     => count( $files ),
			'bytes'     => array_sum( wp_list_pluck( $files, 'size' ) ),
			'html'      => $html,
			'config'    => self::config( $post->ID ),
			'edited'    => array_values( array_unique( wp_list_pluck( self::edits( $post->ID ), 'path' ) ) ),
			'expires'   => isset( $source['expires'] ) ? gmdate( 'c', (int) $source['expires'] ) : '',
		);
	}

	/** File list of the working copy with change flags. */
	public static function tree( $stage_id ) {
		$post = self::get( $stage_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$edited = array_flip( array_values( array_unique( wp_list_pluck( self::edits( $post->ID ), 'path' ) ) ) );
		$out    = array();
		foreach ( Shilpi_HTML_Studio_Util::list_tree( self::work_directory( $post->ID ) ) as $path => $info ) {
			$out[] = array(
				'path'     => $path,
				'size'     => $info['size'],
				'text'     => Shilpi_HTML_Studio_Util::is_text_path( $path ),
				'editable' => self::editable_path( $path ),
				'edited'   => isset( $edited[ $path ] ),
			);
		}

		return $out;
	}

	/** Whether a staged file may be edited. */
	private static function editable_path( $path ) {
		return Shilpi_HTML_Studio_Util::is_writable_path( $path ) || (bool) preg_match( '/\.html?$/i', $path );
	}

	/** Read one staged file (the working copy, or the original with $original). */
	public static function read( $stage_id, $path, $original = false ) {
		$post = self::get( $stage_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$path = Shilpi_HTML_Packages::normalize_path( $path );
		if ( $original ) {
			$content = self::original_content( $post->ID, $path );
			return null === $content ? new WP_Error( 'shilpi_html_file', __( 'That file is not in the original upload.', 'shilpi-html-studio' ), array( 'status' => 404 ) ) : $content;
		}

		$absolute = Shilpi_HTML_Studio_Util::contained_path( self::work_directory( $post->ID ), $path );
		if ( ! $absolute ) {
			return new WP_Error( 'shilpi_html_file', __( 'That file is not in the staged upload.', 'shilpi-html-studio' ), array( 'status' => 404 ) );
		}

		return (string) file_get_contents( $absolute ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- private staging file.
	}

	/** A file exactly as it was in the uploaded ZIP. */
	private static function original_content( $stage_id, $path ) {
		$entries = (array) get_post_meta( (int) $stage_id, self::META_ENTRIES, true );
		if ( ! isset( $entries[ $path ] ) ) {
			return null;
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( self::directory( $stage_id ) . '/original.zip' ) ) {
			return null;
		}
		$content = $zip->getFromIndex( (int) $entries[ $path ]['index'] );
		$zip->close();

		return false === $content ? null : $content;
	}

	/**
	 * Change one staged file.
	 *
	 * @param int    $stage_id Staging id.
	 * @param string $path     File.
	 * @param array  $change   { content } or { find, replace, all? }.
	 * @param string $via      admin or mcp.
	 * @return array|WP_Error { path, replacements, diff }.
	 */
	public static function edit( $stage_id, $path, array $change, $via = 'admin' ) {
		$post = self::get( $stage_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$path = Shilpi_HTML_Packages::normalize_path( $path );
		if ( ! $path || ! self::editable_path( $path ) ) {
			return new WP_Error( 'shilpi_html_file_type', __( 'Only HTML, CSS, JavaScript, JSON, SVG and text files can be edited.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
		}

		$work     = self::work_directory( $post->ID );
		$absolute = Shilpi_HTML_Studio_Util::contained_path( $work, $path );
		$creating = ! $absolute;
		if ( $creating ) {
			if ( empty( $change['create'] ) ) {
				return new WP_Error( 'shilpi_html_file', __( 'That file is not in the staged upload. Pass create: true to add it.', 'shilpi-html-studio' ), array( 'status' => 404 ) );
			}
			wp_mkdir_p( dirname( trailingslashit( $work ) . $path ) );
			$absolute = Shilpi_HTML_Studio_Util::contained_path( $work, $path, false );
			if ( ! $absolute ) {
				return new WP_Error( 'shilpi_html_file', __( 'That path cannot be created.', 'shilpi-html-studio' ) );
			}
		}

		$before = $creating ? '' : (string) file_get_contents( $absolute ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- private staging file.
		$count  = 0;

		if ( array_key_exists( 'content', $change ) && null !== $change['content'] ) {
			$after = (string) $change['content'];
			$count = 1;
		} elseif ( isset( $change['find'] ) && '' !== (string) $change['find'] ) {
			$find  = (string) $change['find'];
			$count = substr_count( $before, $find );
			if ( 0 === $count ) {
				return new WP_Error( 'shilpi_html_find_none', __( 'The text to replace was not found in that file. Read the file again and quote it exactly.', 'shilpi-html-studio' ), array( 'status' => 409 ) );
			}
			if ( $count > 1 && empty( $change['all'] ) ) {
				return new WP_Error( 'shilpi_html_find_many', sprintf( /* translators: %d: matches. */ __( 'The text appears %d times. Quote a longer, unique passage or pass all: true.', 'shilpi-html-studio' ), $count ), array( 'status' => 409 ) );
			}
			$after = empty( $change['all'] ) ? self::replace_once( $before, $find, (string) ( $change['replace'] ?? '' ) ) : str_replace( $find, (string) ( $change['replace'] ?? '' ), $before );
			$count = empty( $change['all'] ) ? 1 : $count;
		} else {
			return new WP_Error( 'shilpi_html_edit_shape', __( 'Pass either content, or find and replace.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
		}

		if ( preg_match( '/\.html?$/i', $path ) ) {
			if ( preg_match( '/<\?(?:php|=)?/i', $after ) ) {
				return new WP_Error( 'shilpi_html_php', __( 'Content that looks like PHP is never written into a package.', 'shilpi-html-studio' ) );
			}
		} else {
			$after = Shilpi_HTML_Studio_Util::validate_text_write( $path, $after );
			if ( is_wp_error( $after ) ) {
				return $after;
			}
		}

		if ( false === file_put_contents( $absolute, $after, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- private staging copy.
			return new WP_Error( 'shilpi_html_write', __( 'The staged file could not be written.', 'shilpi-html-studio' ) );
		}

		$edits   = self::edits( $post->ID );
		$edits[] = array( 'path' => $path, 'time' => time(), 'via' => $via, 'user' => wp_get_current_user()->user_login, 'created' => $creating );
		update_post_meta( $post->ID, self::META_EDITS, $edits );

		return array(
			'path'         => $path,
			'replacements' => $count,
			'diff'         => Shilpi_HTML_Studio_Util::unified_diff( $before, $after, $path, 120 ),
		);
	}

	/** Replace the first occurrence only. */
	private static function replace_once( $haystack, $needle, $replacement ) {
		$position = strpos( $haystack, $needle );

		return false === $position ? $haystack : substr_replace( $haystack, $replacement, $position, strlen( $needle ) );
	}

	/**
	 * Undo every edit to one file (or all files).
	 *
	 * @return array|WP_Error Restored paths.
	 */
	public static function revert( $stage_id, $path = '' ) {
		$post = self::get( $stage_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$restored = array();
		$edits    = self::edits( $post->ID );
		$targets  = $path ? array( Shilpi_HTML_Packages::normalize_path( $path ) ) : array_values( array_unique( wp_list_pluck( $edits, 'path' ) ) );
		$work     = self::work_directory( $post->ID );

		foreach ( $targets as $target ) {
			$original = self::original_content( $post->ID, $target );
			$absolute = Shilpi_HTML_Studio_Util::contained_path( $work, $target, null !== $original );
			if ( ! $absolute ) {
				continue;
			}
			if ( null === $original ) {
				wp_delete_file( $absolute );
			} else {
				file_put_contents( $absolute, $original ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- restore staged copy from its own original.
			}
			$restored[] = $target;
		}

		update_post_meta(
			$post->ID,
			self::META_EDITS,
			array_values(
				array_filter(
					$edits,
					static function ( $edit ) use ( $restored ) {
						return ! in_array( $edit['path'], $restored, true );
					}
				)
			)
		);

		return array( 'restored' => $restored );
	}

	/**
	 * Difference between the upload and the working copy.
	 *
	 * @param int    $stage_id Staging id.
	 * @param string $path     One file, or '' for all.
	 * @return array|WP_Error { changed[], added[], removed[], diffs{} }.
	 */
	public static function diff( $stage_id, $path = '' ) {
		$post = self::get( $stage_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$entries = (array) get_post_meta( $post->ID, self::META_ENTRIES, true );
		$work    = Shilpi_HTML_Studio_Util::list_tree( self::work_directory( $post->ID ) );
		$paths   = $path ? array( Shilpi_HTML_Packages::normalize_path( $path ) ) : array_values( array_unique( array_merge( array_keys( $entries ), array_keys( $work ) ) ) );
		$result  = array( 'changed' => array(), 'added' => array(), 'removed' => array(), 'diffs' => array() );
		$budget  = 1200;

		foreach ( $paths as $file ) {
			$in_original = isset( $entries[ $file ] );
			$in_work     = isset( $work[ $file ] );
			if ( $in_original && ! $in_work ) {
				$result['removed'][] = $file;
				continue;
			}
			if ( ! $in_original && $in_work ) {
				$result['added'][] = $file;
			}
			if ( ! $in_work ) {
				continue;
			}

			if ( $in_original && (int) $entries[ $file ]['size'] === (int) $work[ $file ]['size'] && ! in_array( $file, wp_list_pluck( self::edits( $post->ID ), 'path' ), true ) ) {
				continue;
			}

			$before = $in_original ? (string) self::original_content( $post->ID, $file ) : '';
			$after  = (string) self::read( $post->ID, $file );
			if ( $before === $after ) {
				continue;
			}
			if ( $in_original ) {
				$result['changed'][] = $file;
			}
			if ( Shilpi_HTML_Studio_Util::is_text_path( $file ) && $budget > 0 ) {
				$diff = Shilpi_HTML_Studio_Util::unified_diff( $before, $after, $file, min( 300, $budget ) );
				$budget -= substr_count( $diff, "\n" ) + 1;
				$result['diffs'][ $file ] = $diff;
			}
		}

		$result['unchanged'] = ! $result['changed'] && ! $result['added'] && ! $result['removed'];

		return $result;
	}

	/**
	 * Change import choices (never file contents).
	 *
	 * @param int   $stage_id Staging id.
	 * @param array $changes  pages, entry, page_config, auto_forms, form_bridges, status, front_page, name, ai.
	 * @return array|WP_Error Summary.
	 */
	public static function configure( $stage_id, array $changes ) {
		$post = self::get( $stage_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$config = self::config( $post->ID );
		$html   = array();
		foreach ( array_keys( Shilpi_HTML_Studio_Util::list_tree( self::work_directory( $post->ID ) ) ) as $path ) {
			if ( preg_match( '/\.html?$/i', $path ) ) {
				$html[] = $path;
			}
		}

		if ( isset( $changes['pages'] ) && is_array( $changes['pages'] ) ) {
			$pages = array_values( array_intersect( $html, array_map( array( 'Shilpi_HTML_Packages', 'normalize_path' ), $changes['pages'] ) ) );
			if ( ! $pages ) {
				return new WP_Error( 'shilpi_html_pages', __( 'Choose at least one HTML file to become a page.', 'shilpi-html-studio' ), array( 'status' => 400 ) );
			}
			$config['pages'] = $pages;
		}
		if ( isset( $changes['entry'] ) ) {
			$entry = Shilpi_HTML_Packages::normalize_path( (string) $changes['entry'] );
			if ( in_array( $entry, $html, true ) ) {
				$config['entry'] = $entry;
			}
		}
		if ( ! in_array( $config['entry'], $config['pages'], true ) ) {
			$config['pages'][] = $config['entry'];
		}
		if ( isset( $changes['page_config'] ) && is_array( $changes['page_config'] ) ) {
			foreach ( $changes['page_config'] as $file => $page ) {
				$file = Shilpi_HTML_Packages::normalize_path( (string) $file );
				if ( ! in_array( $file, $html, true ) || ! is_array( $page ) ) {
					continue;
				}
				$clean = array();
				if ( isset( $page['title'] ) ) {
					$clean['title'] = sanitize_text_field( (string) $page['title'] );
				}
				if ( isset( $page['slug'] ) ) {
					$clean['slug'] = sanitize_title( (string) $page['slug'] );
				}
				if ( isset( $page['route'] ) ) {
					$clean['route'] = in_array( $page['route'], Shilpi_HTML_Packages::DYNAMIC_ROUTES, true ) ? $page['route'] : '';
				}
				if ( isset( $page['head'] ) && is_array( $page['head'] ) ) {
					$clean['head'] = array(
						'title'       => sanitize_text_field( (string) ( $page['head']['title'] ?? '' ) ),
						'description' => sanitize_text_field( (string) ( $page['head']['description'] ?? '' ) ),
						'noindex'     => ! empty( $page['head']['noindex'] ),
					);
				}
				$config['page_config'][ $file ] = array_merge( $config['page_config'][ $file ] ?? array(), $clean );
			}
		}
		if ( isset( $changes['auto_forms'] ) ) {
			$config['auto_forms'] = (bool) $changes['auto_forms'];
		}
		if ( isset( $changes['form_bridges'] ) && is_array( $changes['form_bridges'] ) ) {
			$config['form_bridges'] = self::clean_bridges( $changes['form_bridges'] );
		}
		if ( isset( $changes['status'] ) ) {
			$config['status'] = 'publish' === $changes['status'] ? 'publish' : 'draft';
		}
		if ( isset( $changes['front_page'] ) ) {
			$config['front_page'] = (bool) $changes['front_page'];
		}
		if ( isset( $changes['ai'] ) && is_array( $changes['ai'] ) ) {
			$config['ai'] = array(
				'brief'            => sanitize_textarea_field( (string) ( $changes['ai']['brief'] ?? '' ) ),
				'locked_files'     => array_values( array_filter( array_map( array( 'Shilpi_HTML_Packages', 'normalize_path' ), (array) ( $changes['ai']['locked_files'] ?? array() ) ) ) ),
				'locked_selectors' => array_values( array_filter( (array) ( $changes['ai']['locked_selectors'] ?? array() ), array( 'Shilpi_HTML_Studio_Util', 'parse_selector' ) ) ),
				'permission'       => in_array( $changes['ai']['permission'] ?? '', Shilpi_HTML_Studio_Store::LEVELS, true ) ? $changes['ai']['permission'] : '',
			);
		}
		if ( isset( $changes['name'] ) && '' !== trim( (string) $changes['name'] ) ) {
			wp_update_post( array( 'ID' => $post->ID, 'post_title' => sanitize_text_field( (string) $changes['name'] ) ) );
		}

		update_post_meta( $post->ID, self::META_CONFIG, $config );

		return self::summary( $post->ID );
	}

	/** Normalise form bridge definitions. */
	public static function clean_bridges( array $bridges ) {
		$clean = array();
		foreach ( $bridges as $bridge ) {
			if ( ! is_array( $bridge ) || null === Shilpi_HTML_Studio_Util::parse_selector( (string) ( $bridge['selector'] ?? '' ) ) ) {
				continue;
			}
			$file    = (string) ( $bridge['file'] ?? '*' );
			$clean[] = array(
				'file'     => '*' === $file ? '*' : Shilpi_HTML_Packages::normalize_path( $file ),
				'selector' => trim( (string) $bridge['selector'] ),
				'name'     => sanitize_key( (string) ( $bridge['name'] ?? 'contact' ) ) ?: 'contact',
				'success'  => sanitize_text_field( (string) ( $bridge['success'] ?? '' ) ),
				'error'    => sanitize_text_field( (string) ( $bridge['error'] ?? '' ) ),
			);
		}

		return $clean;
	}

	/**
	 * Import a staged upload.
	 *
	 * @param int    $stage_id Staging id.
	 * @param string $via      admin or mcp.
	 * @return array|WP_Error Import result with receipt.
	 */
	public static function commit( $stage_id, $via = 'admin' ) {
		$post = self::get( $stage_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$config    = self::config( $post->ID );
		$diff      = self::diff( $post->ID );
		$directory = self::directory( $post->ID );
		$zip_file  = $directory . '/original.zip';
		$temporary = '';

		if ( ! $diff['unchanged'] ) {
			// wp_tempnam() lives in an admin file that a REST or MCP request has not loaded.
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$temporary = wp_tempnam( 'shilpi-html-staged.zip' );
			$zip       = new ZipArchive();
			if ( ! $temporary || true !== $zip->open( $temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				return new WP_Error( 'shilpi_html_export', __( 'The edited package could not be assembled.', 'shilpi-html-studio' ) );
			}
			$manifest = (string) get_post_meta( $post->ID, self::META_MANIFEST, true );
			if ( '' !== $manifest ) {
				$zip->addFromString( Shilpi_HTML_Packages::MANIFEST, $manifest );
			}
			$work = self::work_directory( $post->ID );
			foreach ( array_keys( Shilpi_HTML_Studio_Util::list_tree( $work ) ) as $path ) {
				$zip->addFile( trailingslashit( $work ) . $path, $path );
			}
			$zip->close();
			$zip_file = $temporary;
		}

		$ai     = ! empty( $config['ai'] ) ? $config['ai'] : array();
		$result = Shilpi_HTML_Packages::import_zip(
			$zip_file,
			$post->post_title,
			array(
				'source_name' => (string) ( get_post_meta( $post->ID, self::META_SOURCE, true )['name'] ?? 'package.zip' ),
				'status'      => $config['status'],
				'front_page'  => $config['front_page'],
				'auto_forms'  => $config['auto_forms'],
				'pages'       => $config['pages'],
				'page_config' => $config['page_config'],
				'ai'          => $ai,
			)
		);

		if ( $temporary ) {
			wp_delete_file( $temporary );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( $config['form_bridges'] ) {
			update_post_meta( $result['package_id'], Shilpi_HTML_Studio_Store::META_FORM_BRIDGES, $config['form_bridges'] );
		}
		if ( $config['entry'] && isset( $config['pages'] ) ) {
			update_post_meta( $result['package_id'], Shilpi_HTML_Packages::META_ENTRY, $config['entry'] );
		}

		$edited  = array_values( array_unique( wp_list_pluck( self::edits( $post->ID ), 'path' ) ) );
		$receipt = Shilpi_HTML_Studio_Store::record(
			$result['package_id'],
			array(
				'action'  => 'import',
				'target'  => $result['title'],
				'via'     => $via,
				'summary' => $diff['unchanged']
					? sprintf( 'Imported unchanged from staging (%d pages).', count( $result['pages'] ) )
					: sprintf( 'Imported from staging with %d edited file(s): %s', count( $edited ), implode( ', ', array_slice( $edited, 0, 10 ) ) ),
			),
			array( 'type' => 'import', 'package_id' => $result['package_id'] )
		);

		self::discard( $post->ID );
		$result['receipt']        = $receipt['receipt'];
		$result['edited_files']   = $edited;
		$result['byte_identical'] = $diff['unchanged'];

		return $result;
	}

	/** Remove a staged upload completely. */
	public static function discard( $stage_id ) {
		$post = get_post( (int) $stage_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'shilpi_html_stage_missing', __( 'That staged upload does not exist.', 'shilpi-html-studio' ) );
		}
		$directory = self::directory( $post->ID );
		if ( $directory ) {
			self::remove_directory( $directory );
		}
		wp_delete_post( $post->ID, true );

		return true;
	}

	/** Delete expired staging records. */
	public static function purge_expired() {
		$posts = get_posts( array( 'post_type' => self::POST_TYPE, 'post_status' => 'private', 'posts_per_page' => 100, 'fields' => 'ids' ) );
		foreach ( $posts as $id ) {
			$source = (array) get_post_meta( $id, self::META_SOURCE, true );
			if ( ! self::directory( $id ) || ( ! empty( $source['expires'] ) && (int) $source['expires'] < time() ) ) {
				self::discard( $id );
			}
		}
	}

	/** Remove one staging directory, and nothing outside the staging base. */
	private static function remove_directory( $directory ) {
		$base = trailingslashit( wp_normalize_path( self::base_directory() ) );
		if ( 0 !== strpos( trailingslashit( wp_normalize_path( (string) $directory ) ), $base ) || trailingslashit( wp_normalize_path( (string) $directory ) ) === $base ) {
			return;
		}
		Shilpi_HTML_Packages::delete_tree( $directory );
	}
}
