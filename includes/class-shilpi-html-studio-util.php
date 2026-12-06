<?php
/**
 * Small, dependency-free helpers shared by the HTML Studio features.
 *
 * Package HTML is hand-authored and must never be reserialised through an
 * HTML parser just to find one element, so these helpers work on the source
 * string and return byte offsets. They understand a deliberately small
 * selector language: `tag`, `#id`, `.class`, `[attr]` and combinations such
 * as `div#header.fixed-top`.
 *
 * @package Shilpi_HTML_Studio
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

/** String-level HTML helpers, unified diffs and file-type rules. */
final class Shilpi_HTML_Studio_Util {

	/** Elements that never have a closing tag. */
	const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	/** Text formats an agent may read and, where allowed, override. */
	const TEXT_EXTENSIONS = array( 'css', 'js', 'mjs', 'json', 'svg', 'txt', 'md', 'xml', 'html', 'htm', 'map', 'scss', 'sass', 'less' );

	/** Text formats that may receive an override or a staging edit. */
	const WRITABLE_EXTENSIONS = array( 'css', 'js', 'mjs', 'json', 'svg', 'txt', 'md', 'xml' );

	/**
	 * Parse a simple selector.
	 *
	 * @param string $selector Selector.
	 * @return array|null { tag, id, classes[], attrs[] } or null when unsupported.
	 */
	public static function parse_selector( $selector ) {
		$selector = trim( (string) $selector );
		if ( '' === $selector || ! preg_match( '/^[a-z0-9]*(?:[#.][A-Za-z0-9_-]+|\[[A-Za-z0-9_:-]+\])*$/i', $selector ) ) {
			return null;
		}

		preg_match( '/^[a-z0-9]*/i', $selector, $tag );
		preg_match_all( '/#([A-Za-z0-9_-]+)/', $selector, $ids );
		preg_match_all( '/\.([A-Za-z0-9_-]+)/', $selector, $classes );
		preg_match_all( '/\[([A-Za-z0-9_:-]+)\]/', $selector, $attrs );

		if ( count( $ids[1] ) > 1 ) {
			return null;
		}

		$parsed = array(
			'tag'     => strtolower( $tag[0] ),
			'id'      => $ids[1] ? $ids[1][0] : '',
			'classes' => $classes[1],
			'attrs'   => array_map( 'strtolower', $attrs[1] ),
		);

		if ( '' === $parsed['tag'] && '' === $parsed['id'] && ! $parsed['classes'] && ! $parsed['attrs'] ) {
			return null;
		}

		return $parsed;
	}

	/**
	 * Find every element matching a simple selector, outermost first.
	 *
	 * @param string $html     HTML.
	 * @param string $selector Selector.
	 * @param int    $limit    Maximum matches.
	 * @return array[] Each { start, end, tag, html } with byte offsets.
	 */
	public static function find_elements( $html, $selector, $limit = 50 ) {
		$html   = (string) $html;
		$parsed = self::parse_selector( $selector );
		if ( ! $parsed ) {
			return array();
		}

		$found  = array();
		$offset = 0;
		while ( count( $found ) < $limit && preg_match( '/<([a-z][a-z0-9-]*)\b([^>]*)>/i', $html, $open, PREG_OFFSET_CAPTURE, $offset ) ) {
			$tag        = strtolower( $open[1][0] );
			$attributes = $open[2][0];
			$start      = $open[0][1];
			$offset     = $start + strlen( $open[0][0] );

			if ( in_array( $tag, array( 'script', 'style', 'template', 'textarea' ), true ) && $parsed['tag'] !== $tag ) {
				// Skip raw-text bodies so markup-looking strings inside them never match.
				$close = stripos( $html, '</' . $tag, $offset );
				$offset = false === $close ? strlen( $html ) : $close;
				continue;
			}

			if ( ! self::attributes_match( $tag, $attributes, $parsed ) ) {
				continue;
			}

			$end = self::element_end( $html, $tag, $offset, $open[0][0] );
			$found[] = array(
				'start' => $start,
				'end'   => $end,
				'tag'   => $tag,
				'html'  => substr( $html, $start, $end - $start ),
			);
			$offset = $end;
		}

		return $found;
	}

	/**
	 * First element matching a selector.
	 *
	 * @param string $html     HTML.
	 * @param string $selector Selector.
	 * @return array|null Match or null.
	 */
	public static function find_element( $html, $selector ) {
		$found = self::find_elements( $html, $selector, 1 );

		return $found ? $found[0] : null;
	}

	/**
	 * Replace the first element matching a selector.
	 *
	 * @param string $html        HTML.
	 * @param string $selector    Selector.
	 * @param string $replacement Replacement markup.
	 * @param bool   $found       Set to whether a match was replaced.
	 * @return string HTML.
	 */
	public static function replace_element( $html, $selector, $replacement, &$found = false ) {
		$match = self::find_element( $html, $selector );
		$found = (bool) $match;
		if ( ! $match ) {
			return (string) $html;
		}

		return substr( $html, 0, $match['start'] ) . (string) $replacement . substr( $html, $match['end'] );
	}

	/** Whether one opening tag satisfies a parsed selector. */
	private static function attributes_match( $tag, $attributes, array $parsed ) {
		if ( $parsed['tag'] && $parsed['tag'] !== $tag ) {
			return false;
		}

		if ( $parsed['id'] ) {
			$id = self::attribute_value( $attributes, 'id' );
			if ( null === $id || $id !== $parsed['id'] ) {
				return false;
			}
		}

		if ( $parsed['classes'] ) {
			$class = self::attribute_value( $attributes, 'class' );
			$list  = preg_split( '/\s+/', trim( (string) $class ) );
			foreach ( $parsed['classes'] as $wanted ) {
				if ( ! in_array( $wanted, $list, true ) ) {
					return false;
				}
			}
		}

		foreach ( $parsed['attrs'] as $name ) {
			if ( null === self::attribute_value( $attributes, $name ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Read one attribute from an attribute string.
	 *
	 * @param string $attributes Attribute string.
	 * @param string $name       Attribute name.
	 * @return string|null Value, '' for a bare attribute, null when absent.
	 */
	public static function attribute_value( $attributes, $name ) {
		$pattern = '/(?:^|\s)' . preg_quote( $name, '/' ) . '(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?(?=\s|$|\/)/i';
		if ( ! preg_match( $pattern, (string) $attributes, $match ) ) {
			return null;
		}

		foreach ( array( 1, 2, 3 ) as $group ) {
			if ( isset( $match[ $group ] ) && '' !== $match[ $group ] ) {
				return html_entity_decode( $match[ $group ], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}

		return '';
	}

	/** Byte offset just after the element that opened at $offset. */
	private static function element_end( $html, $tag, $offset, $open_tag ) {
		if ( in_array( $tag, self::VOID, true ) || '/>' === substr( rtrim( $open_tag ), -2 ) ) {
			return $offset;
		}

		if ( in_array( $tag, array( 'script', 'style', 'template', 'textarea' ), true ) ) {
			if ( preg_match( '/<\/' . $tag . '\s*>/i', $html, $close, PREG_OFFSET_CAPTURE, $offset ) ) {
				return $close[0][1] + strlen( $close[0][0] );
			}
			return strlen( $html );
		}

		$depth  = 1;
		$cursor = $offset;
		$pattern = '/<(\/?)' . preg_quote( $tag, '/' ) . '\b[^>]*>/i';
		while ( $depth > 0 && preg_match( $pattern, $html, $next, PREG_OFFSET_CAPTURE, $cursor ) ) {
			$cursor = $next[0][1] + strlen( $next[0][0] );
			if ( '/' === $next[1][0] ) {
				--$depth;
			} elseif ( '/>' !== substr( rtrim( $next[0][0] ), -2 ) ) {
				++$depth;
			}
		}

		return $depth > 0 ? strlen( $html ) : $cursor;
	}

	/**
	 * A compact unified diff.
	 *
	 * @param string $before Old text.
	 * @param string $after  New text.
	 * @param string $label  File label.
	 * @param int    $max    Maximum output lines.
	 * @return string Diff, or '' when identical.
	 */
	public static function unified_diff( $before, $after, $label = 'file', $max = 400 ) {
		if ( (string) $before === (string) $after ) {
			return '';
		}

		$a = preg_split( '/\r\n|\r|\n/', (string) $before );
		$b = preg_split( '/\r\n|\r|\n/', (string) $after );

		$prefix = 0;
		while ( $prefix < count( $a ) && $prefix < count( $b ) && $a[ $prefix ] === $b[ $prefix ] ) {
			++$prefix;
		}
		$suffix = 0;
		while ( $suffix < count( $a ) - $prefix && $suffix < count( $b ) - $prefix && $a[ count( $a ) - 1 - $suffix ] === $b[ count( $b ) - 1 - $suffix ] ) {
			++$suffix;
		}

		$old = array_slice( $a, $prefix, count( $a ) - $prefix - $suffix );
		$new = array_slice( $b, $prefix, count( $b ) - $prefix - $suffix );
		$ops = ( count( $old ) * count( $new ) <= 250000 ) ? self::lcs_ops( $old, $new ) : null;

		$context = 3;
		$from    = max( 0, $prefix - $context );
		$lines   = array( '--- a/' . $label, '+++ b/' . $label, '@@ -' . ( $from + 1 ) . ' +' . ( $from + 1 ) . ' @@' );
		for ( $i = $from; $i < $prefix; $i++ ) {
			$lines[] = ' ' . $a[ $i ];
		}

		if ( null === $ops ) {
			foreach ( $old as $line ) {
				$lines[] = '-' . $line;
			}
			foreach ( $new as $line ) {
				$lines[] = '+' . $line;
			}
		} else {
			foreach ( $ops as $op ) {
				$lines[] = $op;
			}
		}

		$tail = array_slice( $a, count( $a ) - $suffix, $context );
		foreach ( $tail as $line ) {
			$lines[] = ' ' . $line;
		}

		if ( count( $lines ) > $max ) {
			$lines   = array_slice( $lines, 0, $max );
			$lines[] = '… diff truncated';
		}

		return implode( "\n", $lines );
	}

	/** Line operations from a longest-common-subsequence table. */
	private static function lcs_ops( array $old, array $new ) {
		$n = count( $old );
		$m = count( $new );
		$table = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				$table[ $i ][ $j ] = $old[ $i ] === $new[ $j ] ? $table[ $i + 1 ][ $j + 1 ] + 1 : max( $table[ $i + 1 ][ $j ], $table[ $i ][ $j + 1 ] );
			}
		}

		$ops = array();
		$i   = 0;
		$j   = 0;
		while ( $i < $n && $j < $m ) {
			if ( $old[ $i ] === $new[ $j ] ) {
				$ops[] = ' ' . $old[ $i ];
				++$i;
				++$j;
			} elseif ( $table[ $i + 1 ][ $j ] >= $table[ $i ][ $j + 1 ] ) {
				$ops[] = '-' . $old[ $i++ ];
			} else {
				$ops[] = '+' . $new[ $j++ ];
			}
		}
		while ( $i < $n ) {
			$ops[] = '-' . $old[ $i++ ];
		}
		while ( $j < $m ) {
			$ops[] = '+' . $new[ $j++ ];
		}

		return $ops;
	}

	/** Whether a package-relative path is a readable text format. */
	public static function is_text_path( $path ) {
		return in_array( strtolower( (string) pathinfo( (string) $path, PATHINFO_EXTENSION ) ), self::TEXT_EXTENSIONS, true );
	}

	/** Whether a path may receive an override or staging edit. */
	public static function is_writable_path( $path ) {
		return in_array( strtolower( (string) pathinfo( (string) $path, PATHINFO_EXTENSION ) ), self::WRITABLE_EXTENSIONS, true );
	}

	/**
	 * Refuse content that could become server code or active SVG.
	 *
	 * @param string $path    Package path.
	 * @param string $content Proposed content.
	 * @return string|WP_Error Safe content.
	 */
	public static function validate_text_write( $path, $content ) {
		$content = (string) $content;

		if ( false !== strpos( $content, "\0" ) ) {
			return new WP_Error( 'shilpi_html_binary', __( 'Binary content cannot be written as a text file.', 'shilpi-html-studio' ) );
		}
		if ( ! wp_check_invalid_utf8( $content ) && '' !== $content ) {
			return new WP_Error( 'shilpi_html_utf8', __( 'The content is not valid UTF-8.', 'shilpi-html-studio' ) );
		}
		if ( preg_match( '/<\?(?:php|=)?/i', $content ) && 'svg' !== strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
			return new WP_Error( 'shilpi_html_php', __( 'Content that looks like PHP is never written into a package.', 'shilpi-html-studio' ) );
		}
		if ( strlen( $content ) > 4 * MB_IN_BYTES ) {
			return new WP_Error( 'shilpi_html_text_size', __( 'Text files written through HTML Studio are limited to 4 MB.', 'shilpi-html-studio' ) );
		}

		if ( 'svg' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
			if ( ! class_exists( 'Shilpi_Media' ) || ! method_exists( 'Shilpi_Media', 'sanitize_svg' ) ) {
				return new WP_Error( 'shilpi_html_svg', __( 'SVG files can be written only when the Shilpi SVG sanitizer is available.', 'shilpi-html-studio' ) );
			}
			$clean = Shilpi_Media::sanitize_svg( $content );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$content = $clean;
		}

		if ( 'json' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) && null === json_decode( $content ) && 'null' !== trim( $content ) ) {
			return new WP_Error( 'shilpi_html_json', __( 'The JSON is not valid.', 'shilpi-html-studio' ) );
		}

		return $content;
	}

	/**
	 * List files below a directory with sizes and hashes.
	 *
	 * @param string $root      Directory.
	 * @param bool   $with_hash Include sha1 per file.
	 * @return array<string,array> Relative path => { size, sha1? }.
	 */
	public static function list_tree( $root, $with_hash = false ) {
		$files = array();
		if ( ! $root || ! is_dir( $root ) ) {
			return $files;
		}

		$base     = trailingslashit( wp_normalize_path( $root ) );
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $item ) {
			if ( ! $item->isFile() || $item->isLink() ) {
				continue;
			}
			$relative = ltrim( str_replace( $base, '', wp_normalize_path( $item->getPathname() ) ), '/' );
			if ( '' === $relative || 0 === strpos( basename( $relative ), '.shilpi' ) || in_array( basename( $relative ), array( '.htaccess', 'index.php' ), true ) && false === strpos( $relative, '/' ) ) {
				continue;
			}
			$record = array( 'size' => (int) $item->getSize() );
			if ( $with_hash ) {
				$record['sha1'] = sha1_file( $item->getPathname() );
			}
			$files[ $relative ] = $record;
		}
		ksort( $files, SORT_STRING );

		return $files;
	}

	/**
	 * Resolve a package-relative path inside a root, refusing traversal.
	 *
	 * @param string $root Root directory.
	 * @param string $path Relative path.
	 * @param bool   $must_exist Whether the file must already exist.
	 * @return string Absolute path, or ''.
	 */
	public static function contained_path( $root, $path, $must_exist = true ) {
		$path = Shilpi_HTML_Packages::normalize_path( $path );
		if ( ! $root || ! $path ) {
			return '';
		}

		$real_root = realpath( $root );
		if ( ! $real_root ) {
			return '';
		}

		$candidate = trailingslashit( $real_root ) . $path;
		if ( $must_exist ) {
			$real = realpath( $candidate );
			if ( ! $real || ! is_file( $real ) || 0 !== strpos( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $real_root ) ) ) ) {
				return '';
			}
			return $real;
		}

		$parent = realpath( dirname( $candidate ) );
		if ( ! $parent || 0 !== strpos( trailingslashit( wp_normalize_path( $parent ) ), trailingslashit( wp_normalize_path( $real_root ) ) ) ) {
			return '';
		}

		return $candidate;
	}

	/**
	 * Guard a managed directory.
	 *
	 * Staging is never meant to be served, so it gets a deny-all rule: on a
	 * server that refuses the rule the request fails with an error, which still
	 * denies it. Package directories are served as static files, so they only
	 * get an empty index.php; a rewrite rule there could take every asset down
	 * on a host that does not allow the directive.
	 *
	 * @param string $directory Directory.
	 * @param bool   $deny_all  Deny every web request.
	 */
	public static function protect_directory( $directory, $deny_all = false ) {
		if ( ! $directory || ! is_dir( $directory ) ) {
			return;
		}

		if ( $deny_all ) {
			$htaccess = trailingslashit( $directory ) . '.htaccess';
			if ( ! file_exists( $htaccess ) ) {
				file_put_contents( $htaccess, "# Shilpi HTML Studio staging: never served.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- managed guard file.
			}
		}

		$index = trailingslashit( $directory ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- managed guard file.
		}
	}
}
