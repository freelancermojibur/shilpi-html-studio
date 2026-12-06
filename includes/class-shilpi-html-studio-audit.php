<?php
/**
 * Read-only package audit.
 *
 * The same checks run on a live package and on a staged upload, so problems
 * can be found before anything is imported. Nothing here writes; every issue
 * names the tool call that would fix it, and the owner decides.
 *
 * @package Shilpi_HTML_Studio
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

/** Find broken references, unconnected forms, placeholder content and more. */
final class Shilpi_HTML_Studio_Audit {

	/** Selectors commonly used for repeated site chrome. */
	const CHROME_CANDIDATES = array( 'header', '#header', '.header', '.navbar', 'nav', 'footer', '#footer', '.footer' );

	/**
	 * Audit a live package.
	 *
	 * @param int $package_id Package.
	 * @return array|WP_Error Report.
	 */
	public static function package( $package_id ) {
		$package = Shilpi_HTML_Studio_Store::package( $package_id );
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		$root  = Shilpi_HTML_Studio_Store::root( $package_id );
		$pages = Shilpi_HTML_Studio_Store::pages( $package_id );
		if ( ! $root ) {
			return new WP_Error( 'shilpi_html_missing', __( 'The package files are missing.', 'shilpi-html-studio' ) );
		}

		$documents = array();
		foreach ( Shilpi_HTML_Studio_Util::list_tree( $root ) as $path => $info ) {
			if ( ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), array( 'html', 'htm' ), true ) || Shilpi_HTML_Studio_Store::is_override_file( $path ) ) {
				continue;
			}
			$source = (string) file_get_contents( trailingslashit( $root ) . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- managed package file.
			$page   = isset( $pages[ $path ] ) ? (int) $pages[ $path ] : 0;
			if ( $page && get_post( $page ) ) {
				$working = (string) get_post_field( 'post_content', $page, 'raw' );
				$html    = Shilpi_HTML_Packages::replace_body( $source, $working );
				$head    = Shilpi_HTML_Studio_Store::page_head( $page );
				$documents[ $path ] = array( 'html' => $html, 'source' => $source, 'working' => $working, 'page_id' => $page, 'head' => $head );
			} else {
				$documents[ $path ] = array( 'html' => $source, 'source' => $source, 'working' => '', 'page_id' => 0, 'head' => array() );
			}
		}

		$routes = array();
		foreach ( $pages as $file => $page_id ) {
			$routes[ $file ] = (string) get_post_meta( (int) $page_id, Shilpi_HTML_Packages::PAGE_META_DYNAMIC_ROUTE, true );
		}

		$report = self::run(
			$root,
			$documents,
			array(
				'live'       => true,
				'package_id' => (int) $package_id,
				'entry'      => (string) get_post_meta( $package_id, Shilpi_HTML_Packages::META_ENTRY, true ),
				'auto_forms' => (bool) get_post_meta( $package_id, Shilpi_HTML_Packages::META_AUTO_FORMS, true ),
				'bridges'    => Shilpi_HTML_Studio_Store::form_bridges( $package_id ),
				'chrome'     => Shilpi_HTML_Studio_Store::chrome( $package_id ),
				'overrides'  => Shilpi_HTML_Studio_Store::overrides( $package_id ),
				'routes'     => $routes,
				'pages'      => $pages,
			)
		);

		$report['package'] = array( 'id' => (int) $package_id, 'title' => $package->post_title );

		return $report;
	}

	/**
	 * Audit a staged, not-yet-imported tree.
	 *
	 * @param string $root   Staging work directory.
	 * @param array  $config Staging configuration.
	 * @return array Report.
	 */
	public static function staged( $root, array $config = array() ) {
		$documents = array();
		foreach ( Shilpi_HTML_Studio_Util::list_tree( $root ) as $path => $info ) {
			if ( ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), array( 'html', 'htm' ), true ) ) {
				continue;
			}
			$source = (string) file_get_contents( trailingslashit( $root ) . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- private staging file.
			$head   = isset( $config['page_config'][ $path ]['head'] ) ? (array) $config['page_config'][ $path ]['head'] : array();
			$documents[ $path ] = array( 'html' => $source, 'source' => $source, 'working' => '', 'page_id' => 0, 'head' => $head );
		}

		$routes = array();
		foreach ( (array) ( $config['page_config'] ?? array() ) as $file => $page ) {
			$routes[ $file ] = (string) ( $page['route'] ?? '' );
		}

		return self::run(
			$root,
			$documents,
			array(
				'live'       => false,
				'package_id' => 0,
				'entry'      => (string) ( $config['entry'] ?? '' ),
				'auto_forms' => ! isset( $config['auto_forms'] ) || ! empty( $config['auto_forms'] ),
				'bridges'    => (array) ( $config['form_bridges'] ?? array() ),
				'chrome'     => array(),
				'overrides'  => array(),
				'routes'     => $routes,
				'pages'      => array_fill_keys( (array) ( $config['pages'] ?? array_keys( $documents ) ), 1 ),
			)
		);
	}

	/**
	 * The checks.
	 *
	 * @param string $root      Directory holding the files.
	 * @param array  $documents path => { html, source, working, page_id, head }.
	 * @param array  $context   live, package_id, entry, auto_forms, bridges, chrome, overrides, routes, pages.
	 * @return array Report.
	 */
	private static function run( $root, array $documents, array $context ) {
		$files  = Shilpi_HTML_Studio_Util::list_tree( $root );
		$issues = array();
		$tool   = $context['live'] ? 'package' : 'staging';

		$exists = static function ( $path ) use ( $files ) {
			return isset( $files[ $path ] );
		};

		/* ---- Link graph from the entry page ---- */
		$entry = $context['entry'] && isset( $documents[ $context['entry'] ] ) ? $context['entry'] : ( isset( $documents['index.html'] ) ? 'index.html' : (string) array_key_first( $documents ) );
		$links = array();
		foreach ( $documents as $path => $doc ) {
			$links[ $path ] = array();
			foreach ( self::references( $doc['html'], array( 'a' ) ) as $ref ) {
				$target = self::resolve( $path, $ref['value'] );
				if ( $target && isset( $documents[ $target ] ) ) {
					$links[ $path ][] = $target;
				}
			}
		}
		$reachable = array();
		$queue     = $entry ? array( $entry ) : array();
		while ( $queue ) {
			$current = array_shift( $queue );
			if ( isset( $reachable[ $current ] ) ) {
				continue;
			}
			$reachable[ $current ] = true;
			foreach ( $links[ $current ] ?? array() as $next ) {
				$queue[] = $next;
			}
		}

		$titles         = array();
		$external       = array();
		$no_description = array();

		foreach ( $documents as $path => $doc ) {
			$html    = $doc['html'];
			$page_id = (int) $doc['page_id'];
			$is_page = $context['live'] ? $page_id > 0 : isset( $context['pages'][ $path ] );

			/* ---- Pages that are probably not pages ---- */
			$vendor = (bool) preg_match( '#(^|/)(vendors?|node_modules|fonts?|plugins|libs?|assets/vendor)/#i', $path ) || (bool) preg_match( '#(^|/)demo[^/]*\.html?$#i', $path );
			$is_404 = (bool) preg_match( '#(^|/)404\.html?$#i', $path );
			if ( $is_page && ! $is_404 && ( $vendor || ! isset( $reachable[ $path ] ) ) ) {
				$issues[] = self::issue(
					'probably_not_a_page',
					'warning',
					$path,
					$page_id,
					$vendor
						? 'This HTML file lives in a vendor/font folder or is a demo file, yet it is a public page.'
						: 'No page links to this file from the entry page, yet it is a public page.',
					$context['live']
						? 'Ask the owner; if agreed, set the WordPress page to draft or private (the file itself stays in the package).'
						: 'Ask the owner; if agreed, remove it from `pages` with html_package_staging configure (the file is still stored).'
				);
			}

			/* ---- 404 design ---- */
			if ( preg_match( '#(^|/)404\.html?$#i', $path ) && 'notfound' !== ( $context['routes'][ $path ] ?? '' ) ) {
				$issues[] = self::issue(
					'unrouted_404',
					'warning',
					$path,
					$page_id,
					'This looks like the template\'s 404 design, but it is an ordinary page and WordPress does not use it for missing URLs.',
					$context['live']
						? 'html_package_page set_route with route "notfound" (then the page can be private).'
						: 'html_package_staging configure with page_config["' . $path . '"].route = "notfound".'
				);
			}

			/* ---- Broken references ---- */
			$missing = array();
			foreach ( self::references( $html, array( 'link', 'script', 'img', 'source', 'video', 'audio', 'iframe', 'embed', 'object', 'use' ) ) as $ref ) {
				foreach ( self::split_srcset( $ref ) as $value ) {
					$target = self::resolve( $path, $value );
					if ( null !== $target && '' !== $target && ! $exists( $target ) ) {
						$missing[ $target ] = $value;
					}
				}
			}
			foreach ( self::style_urls( $html ) as $value ) {
				$target = self::resolve( $path, $value );
				if ( null !== $target && '' !== $target && ! $exists( $target ) ) {
					$missing[ $target ] = $value;
				}
			}
			if ( $missing ) {
				$issues[] = self::issue( 'broken_asset', 'error', $path, $page_id, 'Referenced files are missing from the package: ' . implode( ', ', array_slice( array_keys( $missing ), 0, 10 ) ) . ( count( $missing ) > 10 ? ' …' : '' ), 'Upload the missing files in a new version, or correct the path in the page body (html_package_page update_body).' );
			}

			$dead = array();
			$unrouted = array();
			foreach ( self::references( $html, array( 'a' ) ) as $ref ) {
				$target = self::resolve( $path, $ref['value'] );
				if ( null === $target || '' === $target ) {
					continue;
				}
				if ( ! $exists( $target ) && ! $exists( $target . '.html' ) && ! $exists( rtrim( $target, '/' ) . '/index.html' ) ) {
					$dead[ $target ] = true;
				} elseif ( isset( $documents[ $target ] ) && empty( $context['pages'][ $target ] ) ) {
					$unrouted[ $target ] = true;
				}
			}
			if ( $dead ) {
				$issues[] = self::issue( 'broken_link', 'error', $path, $page_id, 'Links point at files that do not exist: ' . implode( ', ', array_slice( array_keys( $dead ), 0, 10 ) ), 'Fix the href in the page body (html_package_page update_body).' );
			}
			if ( $unrouted ) {
				$issues[] = self::issue( 'unrouted_link', 'info', $path, $page_id, 'Links open HTML files that are not WordPress pages, so they show the raw file: ' . implode( ', ', array_keys( $unrouted ) ), 'Make those files pages, or change the links.' );
			}

			/* ---- External dependencies ---- */
			$hosts = array();
			foreach ( self::references( $html, array( 'link', 'script' ) ) as $ref ) {
				if ( preg_match( '#^(?:https?:)?//([^/]+)#i', $ref['value'], $host ) ) {
					$hosts[ strtolower( $host[1] ) ] = true;
				}
			}
			foreach ( array_keys( $hosts ) as $host ) {
				$external[ $host ][] = $path;
			}

			/* ---- Forms ---- */
			foreach ( self::forms( $html ) as $form ) {
				$connected = self::form_bridged( $form, $path, $html, (array) $context['bridges'] );
				$reason    = '';
				if ( ! $connected ) {
					$local = '' === $form['action'] || '#' === $form['action'] || ! preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//)#i', $form['action'] );
					if ( $context['auto_forms'] && 'post' === $form['method'] && $local ) {
						$connected = true;
					} elseif ( ! $local ) {
						$reason = 'it submits to another server (' . $form['action'] . ')';
					} elseif ( preg_match( '/\.php(\?|$)/i', $form['action'] ) ) {
						$reason = 'it posts to a PHP file, which packages cannot contain';
					} elseif ( 'post' !== $form['method'] ) {
						$reason = 'it has no method="post", so the automatic bridge skips it';
					} else {
						$reason = 'the automatic form bridge is switched off for this package';
					}
				}
				if ( ! $connected ) {
					$issues[] = self::issue(
						'form_not_connected',
						'warning',
						$path,
						$page_id,
						'A form (' . $form['selector'] . ') is not connected to Shilpi Forms because ' . $reason . '. Submissions are probably lost.',
						'html_package_structure connect_form with selector "' . $form['selector'] . '"' . ( $context['live'] ? '' : ' (after import), or configure form_bridges in staging' ) . '.'
					);
				}
			}

			/* ---- Placeholder content ---- */
			$text  = wp_strip_all_tags( self::body( $html ) );
			$found = array();
			if ( preg_match( '/lorem ipsum/i', $text ) ) {
				$found[] = 'Lorem ipsum text';
			}
			if ( preg_match_all( '/[A-Z0-9._%+-]+@(?:example\.(?:com|org|net)|domain(?:site)?\.com|yourdomain\.[a-z]+|email\.com|mail\.com|company\.com)/i', $text, $emails ) ) {
				$found[] = 'placeholder e-mail ' . implode( ', ', array_unique( $emails[0] ) );
			}
			if ( preg_match( '/(?:www\.)?(?:hello)?domain(?:site)?\.com|yourwebsite|your-?domain/i', $text, $site ) ) {
				$found[] = 'placeholder website ' . $site[0];
			}
			if ( preg_match( '/(?:designed|developed|template|theme)\s+by\s+[A-Z][\w-]+|©\s*(?:copyright\s*)?20\d\d[^.\n]{0,60}by\s+[A-Z][\w-]+/i', $text, $credit ) ) {
				$found[] = 'template credit "' . trim( $credit[0] ) . '"';
			}
			if ( $found ) {
				$issues[] = self::issue( 'placeholder_content', 'warning', $path, $page_id, 'Demo content is still present: ' . implode( '; ', $found ) . '.', 'Replace it with the owner\'s real details (see owner_brief) in the page body.' );
			}

			/* ---- Images ---- */
			$no_alt = 0;
			foreach ( self::tags( $html, 'img' ) as $attributes ) {
				if ( null === Shilpi_HTML_Studio_Util::attribute_value( $attributes, 'alt' ) ) {
					++$no_alt;
				}
			}
			if ( $no_alt ) {
				$issues[] = self::issue( 'missing_alt', 'info', $path, $page_id, $no_alt . ' image(s) have no alt attribute.', 'Add alt text (empty alt="" for decorative images).' );
			}

			/* ---- Head ---- */
			$title = ! empty( $doc['head']['title'] ) ? $doc['head']['title'] : ( preg_match( '/<title\b[^>]*>(.*?)<\/title>/is', $html, $t ) ? trim( wp_strip_all_tags( $t[1] ) ) : '' );
			if ( $is_page ) {
				if ( '' === $title ) {
					$issues[] = self::issue( 'missing_title', 'warning', $path, $page_id, 'The page has no <title>.', 'html_package_page set_meta with a title.' );
				} else {
					$titles[ $title ][] = $path;
				}
				$has_description = ! empty( $doc['head']['description'] ) || preg_match( '/<meta\b(?=[^>]*\bname\s*=\s*([\'"]?)description\1)[^>]*\bcontent\s*=\s*([\'"])\s*\S/i', $html );
				if ( ! $has_description ) {
					$no_description[] = $path;
				}
			}

			/* ---- Script anchors in the working copy ---- */
			if ( $context['live'] && $page_id && '' !== $doc['working'] ) {
				preg_match_all( '#<script\b#i', Shilpi_HTML_Packages::body_inner_html( $doc['source'] ), $scripts );
				preg_match_all( '#data-shilpi-package-script\s*=#i', $doc['working'], $anchors );
				if ( count( $scripts[0] ) > count( $anchors[0] ) ) {
					$issues[] = self::issue( 'missing_script_markers', 'warning', $path, $page_id, sprintf( '%d of the page\'s original scripts lost their position markers; they still load, but at the end of the page.', count( $scripts[0] ) - count( $anchors[0] ) ), 'Restore the <template data-shilpi-package-script="N"> markers, or reset the body with html_package_page reset_to_source.' );
				}
			}
		}

		foreach ( $external as $host => $paths ) {
			$issues[] = self::issue( 'external_dependency', 'info', implode( ', ', array_slice( $paths, 0, 6 ) ) . ( count( $paths ) > 6 ? ' …' : '' ), 0, sprintf( '%d page(s) load CSS/JS from %s.', count( $paths ), $host ), 'Fine if intended. That server sees every visitor and must stay online.' );
		}
		if ( $no_description ) {
			$issues[] = self::issue( 'missing_description', 'info', implode( ', ', array_slice( $no_description, 0, 6 ) ) . ( count( $no_description ) > 6 ? ' …' : '' ), 0, sprintf( '%d page(s) have no meta description.', count( $no_description ) ), $context['live'] ? 'html_package_page set_meta with a description for each.' : 'configure page_config.<file>.head.description, or after import html_package_page set_meta.' );
		}

		foreach ( $titles as $title => $paths ) {
			if ( count( $paths ) > 1 ) {
				$issues[] = self::issue( 'duplicate_title', 'info', implode( ', ', $paths ), 0, 'Several pages share the title "' . $title . '".', 'Give each page its own title with html_package_page set_meta.' );
			}
		}

		/* ---- Repeated chrome ---- */
		foreach ( self::chrome_candidates( $documents, $context ) as $candidate ) {
			$issues[] = self::issue(
				'repeated_chrome',
				'info',
				$candidate['selector'],
				0,
				sprintf( 'The same "%s" block (%s) is copied into %d pages, so one change means editing every page.', $candidate['selector'], $candidate['part'], $candidate['count'] ),
				$context['live'] ? 'html_package_structure extract_chrome with part "' . $candidate['part'] . '" and selector "' . $candidate['selector'] . '".' : 'After import, html_package_structure extract_chrome.'
			);
		}

		/* ---- Files ---- */
		$spaces = array();
		$large  = array();
		foreach ( $files as $path => $info ) {
			if ( false !== strpos( $path, ' ' ) ) {
				$spaces[] = $path;
			}
			if ( preg_match( '/\.(?:jpe?g|png|gif|webp)$/i', $path ) && $info['size'] > 500 * KB_IN_BYTES ) {
				$large[] = $path . ' (' . size_format( $info['size'] ) . ')';
			}
		}
		if ( $spaces ) {
			$issues[] = self::issue( 'spaces_in_names', 'info', '', 0, count( $spaces ) . ' file names contain spaces (for example ' . $spaces[0] . '). They work, but some servers and CDNs handle them badly.', 'Only rename in a new upload; the package itself is not changed.' );
		}
		if ( $large ) {
			$issues[] = self::issue( 'large_image', 'info', '', 0, 'Large images slow the page: ' . implode( ', ', array_slice( $large, 0, 8 ) ), 'Upload optimised versions in a new package version.' );
		}

		// One line per identical finding, listing every file it appears in.
		$merged = array();
		foreach ( $issues as $issue ) {
			$key = $issue['code'] . '|' . $issue['message'];
			if ( 'placeholder_content' === $issue['code'] && isset( $merged[ $key ] ) ) {
				$merged[ $key ]['file']   .= ', ' . $issue['file'];
				$merged[ $key ]['page_id'] = 0;
				continue;
			}
			$merged[ isset( $merged[ $key ] ) ? $key . '|' . count( $merged ) : $key ] = $issue;
		}
		$issues = array_values( $merged );

		$order = array( 'error' => 0, 'warning' => 1, 'info' => 2 );
		usort(
			$issues,
			static function ( $a, $b ) use ( $order ) {
				return $order[ $a['severity'] ] <=> $order[ $b['severity'] ];
			}
		);

		$counts = array( 'error' => 0, 'warning' => 0, 'info' => 0 );
		foreach ( $issues as $issue ) {
			++$counts[ $issue['severity'] ];
		}

		return array(
			'checked'   => array( 'files' => count( $files ), 'html' => count( $documents ), 'entry' => $entry, 'tool' => $tool ),
			'counts'    => $counts,
			'issues'    => $issues,
			'reminder'  => 'Report these to the owner and ask before changing anything. Uploaded files are never edited; fixes go to the page working copy, an override, or a new upload.',
		);
	}

	/** One issue record. */
	private static function issue( $code, $severity, $file, $page_id, $message, $fix ) {
		return array(
			'code'     => $code,
			'severity' => $severity,
			'file'     => (string) $file,
			'page_id'  => (int) $page_id,
			'message'  => $message,
			'fix'      => $fix,
		);
	}

	/** Body markup, or the whole document when there is no body. */
	private static function body( $html ) {
		return Shilpi_HTML_Packages::body_inner_html( $html );
	}

	/**
	 * URL-bearing attributes on the given tags.
	 *
	 * @return array[] { tag, attr, value }.
	 */
	private static function references( $html, array $tags ) {
		$refs = array();
		$html = (string) preg_replace( '/<!--.*?-->/s', '', (string) $html );
		if ( ! preg_match_all( '/<(' . implode( '|', array_map( 'preg_quote', $tags ) ) . ')\b([^>]*)>/i', $html, $matches, PREG_SET_ORDER ) ) {
			return $refs;
		}

		foreach ( $matches as $match ) {
			$tag = strtolower( $match[1] );
			foreach ( array( 'href', 'src', 'srcset', 'poster', 'data', 'xlink:href' ) as $attr ) {
				if ( 'link' === $tag && 'href' === $attr ) {
					$rel = strtolower( (string) Shilpi_HTML_Studio_Util::attribute_value( $match[2], 'rel' ) );
					if ( preg_match( '/\b(?:preconnect|dns-prefetch|canonical|alternate)\b/', $rel ) ) {
						continue;
					}
				}
				$value = Shilpi_HTML_Studio_Util::attribute_value( $match[2], $attr );
				if ( null !== $value && '' !== trim( $value ) ) {
					$refs[] = array( 'tag' => $tag, 'attr' => $attr, 'value' => trim( $value ) );
				}
			}
		}

		return $refs;
	}

	/** Every candidate URL in a srcset or a plain reference. */
	private static function split_srcset( array $ref ) {
		if ( 'srcset' !== $ref['attr'] ) {
			return array( $ref['value'] );
		}

		$urls = array();
		foreach ( explode( ',', $ref['value'] ) as $candidate ) {
			$parts = preg_split( '/\s+/', trim( $candidate ) );
			if ( ! empty( $parts[0] ) ) {
				$urls[] = $parts[0];
			}
		}

		return $urls;
	}

	/** url(...) values in inline styles and style elements. */
	private static function style_urls( $html ) {
		$urls = array();
		if ( preg_match_all( '/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', (string) $html, $matches ) ) {
			foreach ( $matches[2] as $url ) {
				$urls[] = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}

		return $urls;
	}

	/** Attribute strings of every tag with a name. */
	private static function tags( $html, $tag ) {
		preg_match_all( '/<' . preg_quote( $tag, '/' ) . '\b([^>]*)>/i', (string) $html, $matches );

		return $matches[1];
	}

	/**
	 * Resolve a reference against the file that contains it.
	 *
	 * @return string|null Package path, '' for an in-page reference, null for external.
	 */
	public static function resolve( $from, $value ) {
		$value = trim( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $value || '#' === $value[0] || preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//)#i', $value ) || false !== strpos( $value, '{' ) ) {
			return null;
		}

		$value = (string) preg_replace( '/[?#].*$/', '', $value );
		if ( '' === $value ) {
			return '';
		}

		$value = rawurldecode( $value );
		if ( '/' === $value[0] ) {
			return Shilpi_HTML_Packages::normalize_path( ltrim( $value, '/' ) );
		}

		$directory = dirname( (string) $from );
		$directory = '.' === $directory ? '' : $directory;

		return Shilpi_HTML_Packages::normalize_path( ( $directory ? $directory . '/' : '' ) . $value );
	}

	/**
	 * Forms in a document with a stable selector for each.
	 *
	 * @return array[] { selector, method, action }.
	 */
	public static function forms( $html ) {
		$forms = array();
		$seen  = array();
		foreach ( self::tags( $html, 'form' ) as $attributes ) {
			$id       = (string) Shilpi_HTML_Studio_Util::attribute_value( $attributes, 'id' );
			$class    = trim( (string) Shilpi_HTML_Studio_Util::attribute_value( $attributes, 'class' ) );
			$selector = 'form';
			if ( '' !== $id && preg_match( '/^[A-Za-z0-9_-]+$/', $id ) ) {
				$selector = 'form#' . $id;
			} elseif ( '' !== $class ) {
				foreach ( preg_split( '/\s+/', $class ) as $name ) {
					if ( preg_match( '/^[A-Za-z0-9_-]+$/', $name ) ) {
						$selector .= '.' . $name;
					}
				}
			}
			$seen[ $selector ] = ( $seen[ $selector ] ?? 0 ) + 1;
			$forms[] = array(
				'selector' => $selector,
				'index'    => $seen[ $selector ],
				'method'   => strtolower( trim( (string) Shilpi_HTML_Studio_Util::attribute_value( $attributes, 'method' ) ) ),
				'action'   => trim( (string) Shilpi_HTML_Studio_Util::attribute_value( $attributes, 'action' ) ),
				'bridged'  => null !== Shilpi_HTML_Studio_Util::attribute_value( $attributes, 'data-shilpi-form' ),
			);
		}

		return $forms;
	}

	/** Whether a configured bridge covers this form. */
	private static function form_bridged( array $form, $path, $html, array $bridges ) {
		if ( $form['bridged'] ) {
			return true;
		}

		foreach ( $bridges as $bridge ) {
			$file = (string) ( $bridge['file'] ?? '*' );
			if ( '*' !== $file && Shilpi_HTML_Packages::normalize_path( $file ) !== $path ) {
				continue;
			}
			$match = Shilpi_HTML_Studio_Util::find_element( $html, (string) ( $bridge['selector'] ?? '' ) );
			if ( $match && 'form' === $match['tag'] && 1 === $form['index'] && Shilpi_HTML_Studio_Util::parse_selector( $bridge['selector'] ) && null !== Shilpi_HTML_Studio_Util::find_element( $html, $form['selector'] ) && Shilpi_HTML_Studio_Util::find_element( $html, $form['selector'] )['start'] === $match['start'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Blocks repeated across pages.
	 *
	 * @return array[] { part, selector, count }.
	 */
	public static function chrome_candidates( array $documents, array $context ) {
		$found = array();
		$taken = array();
		$configured = array();
		foreach ( (array) $context['chrome'] as $part => $config ) {
			$configured[ $part ] = true;
		}

		foreach ( self::CHROME_CANDIDATES as $selector ) {
			$part = preg_match( '/foot/i', $selector ) ? 'footer' : 'header';
			if ( isset( $taken[ $part ] ) || isset( $configured[ $part ] ) ) {
				continue;
			}

			$keys = array();
			foreach ( $documents as $path => $doc ) {
				$match = Shilpi_HTML_Studio_Util::find_element( self::body( $doc['html'] ), $selector );
				if ( $match ) {
					$keys[ self::chrome_key( $match['html'] ) ][] = $path;
				}
			}

			if ( ! $keys ) {
				continue;
			}
			$largest = max( array_map( 'count', $keys ) );
			if ( $largest >= 2 ) {
				$found[]        = array( 'part' => $part, 'selector' => $selector, 'count' => $largest );
				$taken[ $part ] = true;
			}
		}

		return $found;
	}

	/** Comparison key that ignores per-page "active" states and whitespace. */
	public static function chrome_key( $html ) {
		$html = (string) preg_replace( '/\s(?:aria-current)\s*=\s*("[^"]*"|\'[^\']*\')/i', '', (string) $html );
		$html = (string) preg_replace( '/\b(?:active|current|current-menu-item|selected)\b/i', '', $html );

		return md5( (string) preg_replace( '/\s+/', '', $html ) );
	}
}
