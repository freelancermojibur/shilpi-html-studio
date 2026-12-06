<?php
/**
 * Turn the static parts of an imported page into live WordPress content.
 *
 * A template arrives with three copies of the same blog card, each holding
 * sample text. Making that list real used to mean an agent reading the whole
 * body, cutting two cards out by hand, typing tokens into the third and
 * sending the whole body back. This class does that work from a description:
 * "this repeated block is a list of posts; its heading is the title".
 *
 * Nothing here renders anything. It rewrites the page's working copy with the
 * Shilpi theme's own dynamic syntax (`data-shilpi-loop`, `{post:title}`,
 * `data-shilpi-post-content`), and saves it through
 * Shilpi_HTML_Studio_Service::page_update_body(), so the owner's locks, the AI
 * permission level, the diff and the rollback receipt all apply as they do to
 * any other body edit. The uploaded file is never touched.
 *
 * @package Shilpi_HTML_Studio
 * @since   1.2.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Detect repeated blocks and bind them to WordPress content.
 */
final class Shilpi_HTML_Studio_Dynamic {

	/**
	 * Field names an agent may use, and the token each one writes.
	 */
	const FIELDS = array(
		'title'     => '{post:title}',
		'url'       => '{post:url}',
		'image'     => '{post:image:large}',
		'image_alt' => '{post:image_alt}',
		'date'      => '{post:date}',
		'excerpt'   => '{post:excerpt}',
		'author'    => '{post:author}',
		'terms'     => '{post:terms}',
		'content'   => '',
		'pagination' => '',
	);

	/** Package meta: navigation lists bound to WordPress menus. */
	const META_MENUS = '_shilpi_html_pack_menus';

	/** Package meta: "yes" when the site's Shilpi header and footer replace the package's own. */
	const META_SITE_CHROME = '_shilpi_html_pack_site_chrome';

	/** Classes templates use to mark the current menu item. */
	const ACTIVE_CLASSES = array( 'active', 'current', 'is-active', 'selected', 'current-menu-item', 'current_page_item', 'nav-active', 'is-current' );

	/**
	 * Find what on a page looks like a list of sample entries.
	 *
	 * @param int $page_id Package page.
	 * @return array|WP_Error
	 */
	public static function detect( $page_id ) {
		$page = Shilpi_HTML_Studio_Service::page_get( (int) $page_id );
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$doc = self::load( (string) $page['body'] );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}

		$body  = Shilpi_Sanitizer::body( $doc );
		$xpath = new DOMXPath( $doc );
		$loops = array();
		$bound = array();

		foreach ( $xpath->query( './/*[@data-shilpi-loop]', $body ) as $node ) {
			$bound[] = array(
				'selector' => self::selector_for( $node ),
				'query'    => (string) $node->getAttribute( 'data-shilpi-loop' ),
			);
		}

		foreach ( $xpath->query( './/*', $body ) as $parent ) {
			$groups = array();

			foreach ( $parent->childNodes as $child ) {
				if ( XML_ELEMENT_NODE !== $child->nodeType || $child->hasAttribute( 'data-shilpi-loop' ) ) {
					continue;
				}

				$name = strtolower( $child->nodeName );
				if ( in_array( $name, array( 'script', 'style', 'template', 'br', 'option', 'li', 'tr', 'td', 'th', 'input', 'label', 'p', 'span', 'a' ), true ) ) {
					continue;
				}

				$groups[ $name . '.' . self::class_signature( $child ) ][] = $child;
			}

			foreach ( $groups as $nodes ) {
				if ( count( $nodes ) < 2 ) {
					continue;
				}

				$guess = self::guess_map( $nodes[0], $xpath );

				// A repeated block with no heading and no link is layout, not a list.
				if ( empty( $guess['title'] ) && empty( $guess['url'] ) ) {
					continue;
				}

				$loops[] = array(
					'selector'      => self::selector_for( $nodes[0] ),
					'count'         => count( $nodes ),
					'sample_title'  => self::text_of( $nodes[0], $xpath, array( './/h1', './/h2', './/h3', './/h4', './/h5', './/h6' ) ),
					'suggested_map' => $guess,
				);
			}
		}

		$single = array();
		if ( 'single-post' === (string) ( $page['route'] ?? '' ) ) {
			$single = self::guess_map( $body, $xpath, true );
		}

		return array(
			'page_id'        => (int) $page_id,
			'file'           => (string) $page['file'],
			'route'          => (string) ( $page['route'] ?? '' ),
			'already_bound'  => $bound,
			'repeated'       => $loops,
			'single_fields'  => $single,
			'fields'         => array_keys( self::FIELDS ),
			'next'           => 'bind_loop with one selector from "repeated" (dry_run first), or bind_fields with a map on a single-post design. A map value is a selector inside the block, with @attribute for an attribute: {"title": "h3 a", "url": "a@href", "image": "img@src"}.',
		);
	}

	/**
	 * Make a repeated block a live list.
	 *
	 * The first matching block becomes the template for every entry; its
	 * siblings that match the same selector are removed.
	 *
	 * @param int    $page_id  Package page.
	 * @param string $selector The repeated block, e.g. "article.post-card".
	 * @param array  $query    post_type, count, category, tag, orderby, order, offset, inherit.
	 * @param array  $map      Field => target inside the block. Empty means "guess".
	 * @param array  $options  dry_run, via.
	 * @return array|WP_Error
	 */
	public static function bind_loop( $page_id, $selector, array $query, array $map, array $options = array() ) {
		$page = Shilpi_HTML_Studio_Service::page_get( (int) $page_id );
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$doc = self::load( (string) $page['body'] );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}

		$body  = Shilpi_Sanitizer::body( $doc );
		$xpath = new DOMXPath( $doc );
		$nodes = self::query( $xpath, $body, $selector );

		if ( is_wp_error( $nodes ) ) {
			return $nodes;
		}

		if ( ! $nodes ) {
			return new WP_Error( 'shilpi_html_dynamic', sprintf( 'Nothing on this page matches "%s". Call detect for the selectors of its repeated blocks.', $selector ), array( 'status' => 404 ) );
		}

		$item    = $nodes[0];
		$removed = 0;

		foreach ( array_slice( $nodes, 1 ) as $other ) {
			// Only copies beside the first one: the same card in another
			// section is another list, and stays as it is.
			if ( $other->parentNode && $other->parentNode->isSameNode( $item->parentNode ) ) {
				$other->parentNode->removeChild( $other );
				++$removed;
			}
		}

		$loop = self::loop_query( $query );
		if ( is_wp_error( $loop ) ) {
			return $loop;
		}

		$item->setAttribute( 'data-shilpi-loop', $loop );

		$map     = $map ? $map : self::guess_map( $item, $xpath );
		$applied = self::apply_map( $item, $xpath, $map );

		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		$saved = Shilpi_HTML_Studio_Service::page_update_body(
			(int) $page_id,
			Shilpi_Sanitizer::inner_html( $body ),
			array(
				'dry_run' => ! empty( $options['dry_run'] ),
				'via'     => (string) ( $options['via'] ?? 'admin' ),
			)
		);

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array(
			'bound'          => $selector,
			'query'          => $loop,
			'copies_removed' => $removed,
			'mapped'         => $applied['mapped'],
			'not_found'      => $applied['missing'],
			'note'           => $applied['missing']
				? 'Some map targets matched nothing inside the block and were skipped; the block still shows its sample text there. Fix the selectors and call again, or edit the body.'
				: 'Open the page with wp_view_page: each entry should show its own title and link. Sample text left in the block is repeated on every entry.',
		) + $saved;
	}

	/**
	 * Put the current post's fields into a single-post design.
	 *
	 * @param int   $page_id Package page.
	 * @param array $map     Field => target. Empty means "guess".
	 * @param array $options dry_run, via.
	 * @return array|WP_Error
	 */
	public static function bind_fields( $page_id, array $map, array $options = array() ) {
		$page = Shilpi_HTML_Studio_Service::page_get( (int) $page_id );
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$doc = self::load( (string) $page['body'] );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}

		$body    = Shilpi_Sanitizer::body( $doc );
		$xpath   = new DOMXPath( $doc );
		$map     = $map ? $map : self::guess_map( $body, $xpath, true );
		$applied = self::apply_map( $body, $xpath, $map );

		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		if ( ! $applied['mapped'] ) {
			return new WP_Error( 'shilpi_html_dynamic', 'None of the map targets matched anything on this page. Read the body with html_package_page get and name the elements by tag and class.', array( 'status' => 400 ) );
		}

		$saved = Shilpi_HTML_Studio_Service::page_update_body(
			(int) $page_id,
			Shilpi_Sanitizer::inner_html( $body ),
			array(
				'dry_run' => ! empty( $options['dry_run'] ),
				'via'     => (string) ( $options['via'] ?? 'admin' ),
			)
		);

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$out = array(
			'mapped'    => $applied['mapped'],
			'not_found' => $applied['missing'],
		) + $saved;

		if ( 'single-post' !== (string) ( $page['route'] ?? '' ) ) {
			$out['note'] = 'This page is not the single-post design, so the fields show this page\'s own title and content. Use html_package_page set_route with single-post to make it the design of every post.';
		}

		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------- */

	/**
	 * Parse a body fragment.
	 *
	 * @param string $html Body HTML.
	 * @return DOMDocument|WP_Error
	 */
	private static function load( $html ) {
		if ( ! class_exists( 'Shilpi_Sanitizer' ) || ! class_exists( 'DOMDocument' ) ) {
			return new WP_Error( 'shilpi_html_dynamic', 'This server cannot parse HTML (the DOM extension is missing).', array( 'status' => 500 ) );
		}

		$doc = Shilpi_Sanitizer::load_document( $html );

		if ( is_wp_error( $doc ) || ! Shilpi_Sanitizer::body( $doc ) ) {
			return new WP_Error( 'shilpi_html_dynamic', 'The page body could not be parsed.', array( 'status' => 500 ) );
		}

		return $doc;
	}

	/**
	 * The classes of an element, sorted, as one string.
	 *
	 * @param DOMElement $node Element.
	 * @return string
	 */
	private static function class_signature( $node ) {
		$classes = preg_split( '/\s+/', trim( (string) $node->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY );
		sort( $classes );

		return implode( '.', $classes );
	}

	/**
	 * A selector an agent can send back for an element.
	 *
	 * @param DOMElement $node Element.
	 * @return string
	 */
	private static function selector_for( $node ) {
		$own = static function ( $element ) {
			$id = (string) $element->getAttribute( 'id' );
			if ( '' !== $id && preg_match( '/^[A-Za-z][\w-]*$/', $id ) ) {
				return '#' . $id;
			}

			$classes = array_filter(
				preg_split( '/\s+/', trim( (string) $element->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY ),
				static function ( $class ) {
					return (bool) preg_match( '/^-?[_a-zA-Z][\w-]*$/', $class );
				}
			);

			return strtolower( $element->nodeName ) . ( $classes ? '.' . implode( '.', $classes ) : '' );
		};

		$selector = $own( $node );
		$parent   = $node->parentNode;

		// One step of context, so "article.post-card" in two sections can be told apart.
		if ( $parent && XML_ELEMENT_NODE === $parent->nodeType && 'body' !== strtolower( $parent->nodeName ) && '#' !== $selector[0] ) {
			$grand = $parent->parentNode;
			if ( $grand && XML_ELEMENT_NODE === $grand->nodeType && 'body' !== strtolower( $grand->nodeName ) && '' !== trim( (string) $grand->getAttribute( 'class' ) . $grand->getAttribute( 'id' ) ) ) {
				$selector = $own( $grand ) . ' ' . $selector;
			} elseif ( '' !== trim( (string) $parent->getAttribute( 'class' ) . $parent->getAttribute( 'id' ) ) ) {
				$selector = $own( $parent ) . ' ' . $selector;
			}
		}

		return $selector;
	}

	/**
	 * Elements matching a simple selector: tag, .class, #id, joined by spaces
	 * for "inside".
	 *
	 * @param DOMXPath $xpath    XPath.
	 * @param DOMNode  $context  Where to look.
	 * @param string   $selector Selector.
	 * @return DOMElement[]|WP_Error
	 */
	private static function query( DOMXPath $xpath, $context, $selector ) {
		$selector = trim( (string) $selector );
		$path     = '.';

		if ( '' === $selector ) {
			return new WP_Error( 'shilpi_html_dynamic', 'Pass a selector such as article.post-card or .blog .card.', array( 'status' => 400 ) );
		}

		foreach ( preg_split( '/\s+/', $selector ) as $part ) {
			if ( ! preg_match( '/^([a-zA-Z][a-zA-Z0-9]*)?((?:[.#]-?[_a-zA-Z][\w-]*)*)$/', $part, $match ) || '' === $part ) {
				return new WP_Error( 'shilpi_html_dynamic', sprintf( 'The selector "%s" is not understood. Use a tag, .class and #id, with spaces for "inside": section.blog article.post-card.', $selector ), array( 'status' => 400 ) );
			}

			$path .= '//' . ( '' !== $match[1] ? strtolower( $match[1] ) : '*' );

			if ( preg_match_all( '/([.#])(-?[_a-zA-Z][\w-]*)/', $match[2], $bits, PREG_SET_ORDER ) ) {
				foreach ( $bits as $bit ) {
					$path .= '#' === $bit[1]
						? '[@id="' . $bit[2] . '"]'
						: '[contains(concat(" ", normalize-space(@class), " "), " ' . $bit[2] . ' ")]';
				}
			}
		}

		$found = $xpath->query( $path, $context );

		return $found ? iterator_to_array( $found ) : array();
	}

	/**
	 * The text of the first element matching one of several paths.
	 *
	 * @param DOMNode  $node  Context.
	 * @param DOMXPath $xpath XPath.
	 * @param string[] $paths Relative XPaths.
	 * @return string
	 */
	private static function text_of( $node, DOMXPath $xpath, array $paths ) {
		foreach ( $paths as $path ) {
			$found = $xpath->query( $path, $node );
			if ( $found && $found->length ) {
				return trim( (string) preg_replace( '/\s+/', ' ', (string) $found->item( 0 )->textContent ) );
			}
		}

		return '';
	}

	/**
	 * A sensible field map for a block, read from its markup.
	 *
	 * @param DOMNode  $item   The block.
	 * @param DOMXPath $xpath  XPath.
	 * @param bool     $single Whether this is a whole single-post page.
	 * @return array<string,string> Field => target.
	 */
	private static function guess_map( $item, DOMXPath $xpath, $single = false ) {
		$map  = array();
		$name = static function ( $node ) {
			$classes = array_values(
				array_filter(
					preg_split( '/\s+/', trim( (string) $node->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY ),
					static function ( $class ) {
						return (bool) preg_match( '/^-?[_a-zA-Z][\w-]*$/', $class );
					}
				)
			);

			return strtolower( $node->nodeName ) . ( $classes ? '.' . $classes[0] : '' );
		};

		$first = static function ( $path ) use ( $xpath, $item ) {
			$found = $xpath->query( $path, $item );

			return $found && $found->length ? $found->item( 0 ) : null;
		};

		$heading = $first( './/h1|.//h2|.//h3|.//h4|.//h5|.//h6' );
		if ( $heading ) {
			$link         = $xpath->query( './/a', $heading );
			$map['title'] = $name( $heading ) . ( $link && $link->length ? ' a' : '' );
		}

		if ( ! $single && $first( './/a[@href]' ) ) {
			$map['url'] = 'a@href';
		}

		$image = $first( './/img' );
		if ( $image ) {
			$map['image'] = $name( $image ) . '@src';
		}

		$date = $first( './/time|.//*[contains(@class,"date") or contains(@class,"time") or contains(@class,"posted")]' );
		if ( $date ) {
			$map['date'] = $name( $date );
		}

		$author = $first( './/*[contains(@class,"author") or contains(@class,"byline")]' );
		if ( $author ) {
			$map['author'] = $name( $author );
		}

		$terms = $first( './/*[contains(@class,"categor") or contains(@class,"cats") or contains(@class,"tags")]' );
		if ( $terms ) {
			$map['terms'] = $name( $terms );
		}

		if ( $single ) {
			$content = $first( './/*[contains(@class,"content") or contains(@class,"entry") or contains(@class,"post-body") or contains(@class,"article-body")][not(self::body)]' );
			if ( $content ) {
				$map['content'] = $name( $content );
			}
		} else {
			foreach ( $xpath->query( './/p', $item ) as $paragraph ) {
				if ( $date && ( $paragraph->isSameNode( $date ) || $xpath->query( './/*', $paragraph )->length && $paragraph->getElementsByTagName( 'a' )->length && '' === trim( (string) preg_replace( '/\s+/', '', $paragraph->textContent ) ) ) ) {
					continue;
				}

				if ( strlen( trim( (string) $paragraph->textContent ) ) > 20 ) {
					$map['excerpt'] = $name( $paragraph );
					break;
				}
			}
		}

		return $map;
	}

	/**
	 * Write tokens into a block.
	 *
	 * @param DOMNode  $item  The block.
	 * @param DOMXPath $xpath XPath.
	 * @param array    $map   Field => target.
	 * @return array{mapped:array,missing:array}|WP_Error
	 */
	private static function apply_map( $item, DOMXPath $xpath, array $map ) {
		$mapped  = array();
		$missing = array();

		foreach ( $map as $field => $target ) {
			$field  = trim( (string) $field );
			$target = trim( (string) $target );

			if ( isset( self::FIELDS[ $field ] ) ) {
				$token = self::FIELDS[ $field ];
			} elseif ( preg_match( '/^\{[a-z][a-z0-9_:.-]*\}$/i', $field ) && class_exists( 'Shilpi_Dynamic' ) && Shilpi_Dynamic::is_known_token( trim( $field, '{}' ) ) ) {
				// Any token the theme knows, such as {post:meta:price}.
				$token = $field;
			} else {
				return new WP_Error( 'shilpi_html_dynamic', sprintf( '"%1$s" is not a field. Use one of %2$s, or a Shilpi token in braces such as {post:meta:price}.', $field, implode( ', ', array_keys( self::FIELDS ) ) ), array( 'status' => 400 ) );
			}

			$attribute = '';
			if ( false !== strpos( $target, '@' ) ) {
				list( $target, $attribute ) = array_map( 'trim', explode( '@', $target, 2 ) );

				if ( ! preg_match( '/^[a-zA-Z][\w:-]*$/', $attribute ) || 0 === stripos( $attribute, 'on' ) || in_array( strtolower( $attribute ), array( 'style', 'srcdoc' ), true ) ) {
					return new WP_Error( 'shilpi_html_dynamic', sprintf( 'The attribute "%s" cannot hold a field.', $attribute ), array( 'status' => 400 ) );
				}
			}

			$nodes = '' === $target ? array( $item ) : self::query( $xpath, $item, $target );
			if ( is_wp_error( $nodes ) ) {
				return $nodes;
			}

			if ( ! $nodes ) {
				$missing[] = $field . ' → ' . ( '' !== $target ? $target : '(the block)' ) . ( $attribute ? '@' . $attribute : '' );
				continue;
			}

			// A link is usually repeated in a card (image, heading, "read
			// more"): every one of them goes to the entry. Text goes in once.
			foreach ( 'url' === $field ? $nodes : array( $nodes[0] ) as $node ) {
				if ( 'content' === $field || 'pagination' === $field ) {
					while ( $node->firstChild ) {
						$node->removeChild( $node->firstChild );
					}
					$node->setAttribute( 'content' === $field ? 'data-shilpi-post-content' : 'data-shilpi-pagination', '' );
					continue;
				}

				if ( '' !== $attribute ) {
					$node->setAttribute( $attribute, $token );

					if ( 'image' === $field && 'src' === strtolower( $attribute ) ) {
						// A responsive source list would keep showing the sample picture.
						$node->removeAttribute( 'srcset' );
						$node->removeAttribute( 'sizes' );
						$node->setAttribute( 'alt', '{post:title}' );
					}
					continue;
				}

				while ( $node->firstChild ) {
					$node->removeChild( $node->firstChild );
				}
				$node->appendChild( $node->ownerDocument->createTextNode( $token ) );
			}

			$mapped[ $field ] = ( '' !== $target ? $target : '(the block)' ) . ( $attribute ? '@' . $attribute : '' );
		}

		return array(
			'mapped'  => $mapped,
			'missing' => $missing,
		);
	}

	/**
	 * The value of data-shilpi-loop for a description of what to list.
	 *
	 * @param array $query post_type, count, category, tag, orderby, order, offset, inherit.
	 * @return string|WP_Error
	 */
	public static function loop_query( array $query ) {
		// On the posts archive design the list is whatever WordPress is showing.
		if ( ! empty( $query['inherit'] ) ) {
			return 'inherit=1';
		}

		$type = isset( $query['post_type'] ) ? sanitize_key( (string) $query['post_type'] ) : 'post';

		if ( ! post_type_exists( $type ) || ! is_post_type_viewable( $type ) ) {
			return new WP_Error( 'shilpi_html_dynamic', sprintf( 'There is no public content type called "%s". Call list_content_types for the names.', $type ), array( 'status' => 400 ) );
		}

		$parts = array(
			'post_type' => $type,
			'posts'     => isset( $query['count'] ) ? max( 1, min( 50, (int) $query['count'] ) ) : 6,
		);

		foreach ( array( 'category', 'tag' ) as $key ) {
			if ( ! empty( $query[ $key ] ) ) {
				$parts[ $key ] = sanitize_title( (string) $query[ $key ] );
			}
		}

		if ( ! empty( $query['orderby'] ) && in_array( $query['orderby'], array( 'date', 'title', 'menu_order', 'rand', 'modified' ), true ) ) {
			$parts['orderby'] = $query['orderby'];
		}

		if ( ! empty( $query['order'] ) ) {
			$parts['order'] = 'asc' === strtolower( (string) $query['order'] ) ? 'asc' : 'desc';
		}

		if ( ! empty( $query['offset'] ) ) {
			$parts['offset'] = max( 0, (int) $query['offset'] );
		}

		return http_build_query( $parts, '', '&' );
	}

	/* ---------------------------------------------------------------------
	 * The site's header and footer
	 * ------------------------------------------------------------------- */

	/**
	 * Whether the site's Shilpi header and footer templates replace this
	 * package's own.
	 *
	 * A package keeps its own header and footer unless the owner says
	 * otherwise: a template is imported to look the way it was designed, and
	 * a site that already has a default Shilpi header would otherwise swap
	 * the design's header out without a word.
	 *
	 * @param int $package_id Package.
	 * @return bool
	 */
	public static function site_chrome( $package_id ) {
		return 'yes' === (string) get_post_meta( (int) $package_id, self::META_SITE_CHROME, true );
	}

	/**
	 * Switch that choice.
	 *
	 * @param int    $package_id Package.
	 * @param bool   $enabled    Use the site's header and footer.
	 * @param string $via        admin|mcp.
	 * @return array|WP_Error
	 */
	public static function set_site_chrome( $package_id, $enabled, $via = 'admin' ) {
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

		$previous = (string) get_post_meta( $package_id, self::META_SITE_CHROME, true );
		update_post_meta( $package_id, self::META_SITE_CHROME, $enabled ? 'yes' : 'no' );

		$receipt = Shilpi_HTML_Studio_Store::record(
			$package_id,
			array(
				'action'  => 'site_chrome',
				'target'  => $enabled ? 'site header and footer' : 'package header and footer',
				'via'     => $via,
				'summary' => $enabled ? 'Pages now show the site\'s Shilpi header and footer instead of the package\'s own.' : 'Pages show the package\'s own header and footer.',
			),
			array(
				'type'  => 'settings',
				'key'   => self::META_SITE_CHROME,
				'value' => '' !== $previous ? $previous : 'no',
			)
		);

		$has_default = class_exists( 'Shilpi_Templates' ) && ( Shilpi_Templates::get_header_id( 0 ) || Shilpi_Templates::get_footer_id( 0 ) );

		return array(
			'site_chrome' => (bool) $enabled,
			'receipt'     => $receipt['receipt'],
			'note'        => $enabled && ! $has_default ? 'The site has no default Shilpi header or footer yet, so the pages still show their own. Set one with set_globals.' : '',
		);
	}

	/**
	 * Keep packages imported before this choice existed looking as they do.
	 *
	 * Until 1.3.0 a site-wide Shilpi header or footer always replaced a
	 * package's own. A package that was live under that rule keeps it; only
	 * packages imported from now on start with their own header and footer.
	 *
	 * @return void
	 */
	public static function upgrade() {
		if ( version_compare( (string) get_option( 'shilpi_html_studio_version', '0' ), '1.3.0', '>=' ) ) {
			return;
		}

		$has_default = class_exists( 'Shilpi_Templates' ) && ( Shilpi_Templates::get_header_id( 0 ) || Shilpi_Templates::get_footer_id( 0 ) );

		foreach ( $has_default ? Shilpi_HTML_Studio_Store::packages() : array() as $package ) {
			$package_id = is_object( $package ) ? (int) $package->ID : (int) $package;

			if ( $package_id && '' === (string) get_post_meta( $package_id, self::META_SITE_CHROME, true ) ) {
				update_post_meta( $package_id, self::META_SITE_CHROME, 'yes' );
			}
		}

		update_option( 'shilpi_html_studio_version', SHILPI_HTML_STUDIO_VERSION, false );
	}

	/* ---------------------------------------------------------------------
	 * Menus
	 * ------------------------------------------------------------------- */

	/**
	 * The navigation lists of a package that are bound to WordPress menus.
	 *
	 * @param int $package_id Package.
	 * @return array[] Each: selector, menu (term id), active_class, active_on.
	 */
	public static function menus( $package_id ) {
		$stored = get_post_meta( (int) $package_id, self::META_MENUS, true );

		return is_array( $stored ) ? array_values( $stored ) : array();
	}

	/**
	 * Bind a navigation list to a WordPress menu.
	 *
	 * The list keeps its own markup: its first item is the pattern for every
	 * menu item, and the class the template used for the current page is put
	 * on whichever item is current. Nothing in the page or the file changes;
	 * the items are swapped when a page is served, so the owner edits the
	 * menu under Appearance → Menus from then on.
	 *
	 * @param int    $package_id Package.
	 * @param string $selector   The list, e.g. "nav.main-nav ul".
	 * @param mixed  $menu       Menu id, slug or name; empty to create one from the list's own links.
	 * @param array  $options    active_class, via, dry_run.
	 * @return array|WP_Error
	 */
	public static function bind_menu( $package_id, $selector, $menu, array $options = array() ) {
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

		$found   = null;
		$matched = 0;

		foreach ( Shilpi_HTML_Studio_Store::pages( $package_id ) as $file => $page_id ) {
			$page = Shilpi_HTML_Studio_Service::page_get( (int) $page_id );
			if ( is_wp_error( $page ) ) {
				continue;
			}

			$doc = self::load( (string) $page['body'] );
			if ( is_wp_error( $doc ) ) {
				continue;
			}

			$xpath = new DOMXPath( $doc );
			$nodes = self::query( $xpath, Shilpi_Sanitizer::body( $doc ), $selector );

			if ( is_wp_error( $nodes ) ) {
				return $nodes;
			}

			if ( $nodes ) {
				++$matched;

				if ( null === $found ) {
					$found = array(
						'file'  => (string) $file,
						'list'  => $nodes[0],
						'xpath' => $xpath,
					);
				}
			}
		}

		if ( null === $found ) {
			return new WP_Error( 'shilpi_html_dynamic', sprintf( 'No page of this package has an element matching "%s". Name the list that holds the links, for example "nav ul" or "ul.navbar-nav".', $selector ), array( 'status' => 404 ) );
		}

		// A list of links and nothing else: binding a section that happens to
		// hold one button would replace its whole content with a menu.
		$tag   = strtolower( $found['list']->nodeName );
		$plain = true;

		foreach ( $found['list']->childNodes as $child ) {
			if ( XML_ELEMENT_NODE === $child->nodeType && 'a' !== strtolower( $child->nodeName ) ) {
				$plain = false;
			}
		}

		if ( ! in_array( $tag, array( 'ul', 'ol', 'menu' ), true ) && ! $plain ) {
			return new WP_Error( 'shilpi_html_dynamic', sprintf( '"%1$s" is a <%2$s> with other content in it, not a list of links. Name the <ul> that holds the links, or the element whose children are only links.', $selector, $tag ), array( 'status' => 400 ) );
		}

		$items = self::read_links( $found['list'], $found['xpath'] );

		if ( count( $items['links'] ) < 1 ) {
			return new WP_Error( 'shilpi_html_dynamic', sprintf( '"%s" holds no links. Name the list itself, not a wrapper with other content.', $selector ), array( 'status' => 400 ) );
		}

		$active = isset( $options['active_class'] ) && '' !== trim( (string) $options['active_class'] )
			? array(
				'class' => sanitize_html_class( (string) $options['active_class'] ),
				'on'    => $items['active']['on'] ? $items['active']['on'] : 'link',
			)
			: $items['active'];

		$created = false;
		$term    = null;

		if ( '' !== trim( (string) $menu ) ) {
			$term = wp_get_nav_menu_object( is_numeric( $menu ) ? (int) $menu : (string) $menu );

			if ( ! $term ) {
				return new WP_Error( 'shilpi_html_dynamic', sprintf( 'There is no WordPress menu called "%s". Leave menu out to create one from the links already in the list.', (string) $menu ), array( 'status' => 404 ) );
			}
		}

		if ( ! empty( $options['dry_run'] ) ) {
			return array(
				'dry_run'       => true,
				'selector'      => $selector,
				'pages_matched' => $matched,
				'links_found'   => $items['links'],
				'active'        => $active,
				'menu'          => $term ? $term->name : '(a new menu would be created from links_found)',
			);
		}

		if ( ! $term ) {
			$term = self::create_menu( $package_id, $package->post_title, $items['links'], $found['file'] );

			if ( is_wp_error( $term ) ) {
				return $term;
			}

			$created = true;
		}

		$previous = self::menus( $package_id );
		$menus    = array_values(
			array_filter(
				$previous,
				static function ( $existing ) use ( $selector ) {
					return $existing['selector'] !== $selector;
				}
			)
		);
		$menus[]  = array(
			'selector'     => $selector,
			'menu'         => (int) $term->term_id,
			'active_class' => (string) $active['class'],
			'active_on'    => (string) $active['on'],
		);

		update_post_meta( $package_id, self::META_MENUS, $menus );

		$receipt = Shilpi_HTML_Studio_Store::record(
			$package_id,
			array(
				'action'  => 'bind_menu',
				'target'  => $selector,
				'via'     => $via,
				'summary' => sprintf( 'The list %1$s on %2$d page(s) now shows the WordPress menu "%3$s".', $selector, $matched, $term->name ),
			),
			array(
				'type'  => 'settings',
				'key'   => self::META_MENUS,
				'value' => $previous,
			)
		);

		return array(
			'bound'         => $selector,
			'menu'          => array(
				'id'      => (int) $term->term_id,
				'name'    => $term->name,
				'created' => $created,
			),
			'pages_matched' => $matched,
			'active'        => $active,
			'receipt'       => $receipt['receipt'],
			'note'          => 'The owner now edits this navigation under Appearance → Menus; every page of the package follows. Check one page with wp_view_page. In Shilpi Builder the list still shows the template\'s own sample links.',
		);
	}

	/**
	 * Stop a list following a WordPress menu.
	 *
	 * @param int    $package_id Package.
	 * @param string $selector   The list.
	 * @param string $via        admin|mcp.
	 * @return array|WP_Error
	 */
	public static function unbind_menu( $package_id, $selector, $via = 'admin' ) {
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

		$previous = self::menus( $package_id );
		$menus    = array_values(
			array_filter(
				$previous,
				static function ( $existing ) use ( $selector ) {
					return $existing['selector'] !== $selector;
				}
			)
		);

		if ( count( $menus ) === count( $previous ) ) {
			return new WP_Error( 'shilpi_html_dynamic', 'No list with that selector is bound to a menu.', array( 'status' => 404 ) );
		}

		update_post_meta( $package_id, self::META_MENUS, $menus );

		$receipt = Shilpi_HTML_Studio_Store::record(
			$package_id,
			array(
				'action'  => 'unbind_menu',
				'target'  => $selector,
				'via'     => $via,
				'summary' => sprintf( 'The list %s shows the template\'s own links again. The WordPress menu was kept.', $selector ),
			),
			array(
				'type'  => 'settings',
				'key'   => self::META_MENUS,
				'value' => $previous,
			)
		);

		return array(
			'unbound' => $selector,
			'receipt' => $receipt['receipt'],
		);
	}

	/**
	 * The items of a list: its links, and how it marks the current one.
	 *
	 * @param DOMElement $list  The list.
	 * @param DOMXPath   $xpath XPath.
	 * @return array{links:array,active:array}
	 */
	private static function read_links( $list, DOMXPath $xpath ) {
		$links  = array();
		$active = array(
			'class' => '',
			'on'    => '',
		);

		foreach ( $list->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}

			$link = 'a' === strtolower( $child->nodeName ) ? $child : $xpath->query( './/a[@href]', $child )->item( 0 );
			if ( ! $link ) {
				continue;
			}

			foreach ( array( 'item' => $child, 'link' => $link ) as $where => $node ) {
				foreach ( preg_split( '/\s+/', trim( (string) $node->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $class ) {
					if ( '' === $active['class'] && in_array( strtolower( $class ), self::ACTIVE_CLASSES, true ) ) {
						$active = array(
							'class' => $class,
							'on'    => $child->isSameNode( $link ) ? 'link' : $where,
						);
					}
				}
			}

			$links[] = array(
				'label' => trim( (string) preg_replace( '/\s+/', ' ', (string) $link->textContent ) ),
				'href'  => (string) $link->getAttribute( 'href' ),
			);
		}

		return array(
			'links'  => $links,
			'active' => $active,
		);
	}

	/**
	 * Create a WordPress menu from a list's own links.
	 *
	 * @param int    $package_id Package.
	 * @param string $title      Package title.
	 * @param array  $links      label, href.
	 * @param string $file       The page file the links were read from.
	 * @return WP_Term|WP_Error
	 */
	private static function create_menu( $package_id, $title, array $links, $file ) {
		$name = trim( (string) $title ) . ' menu';

		for ( $n = 2; wp_get_nav_menu_object( $name ); $n++ ) {
			$name = trim( (string) $title ) . ' menu ' . $n;
		}

		$menu_id = wp_create_nav_menu( $name );
		if ( is_wp_error( $menu_id ) ) {
			return $menu_id;
		}

		$pages = Shilpi_HTML_Studio_Store::pages( $package_id );

		foreach ( $links as $at => $link ) {
			$url     = Shilpi_HTML_Packages::resolve_page_href( $link['href'], $file, $pages );
			$page_id = $url ? url_to_postid( $url ) : 0;

			// A link to a page of the package follows that page if its address
			// changes; anything else is kept as the address it was.
			$item = $page_id
				? array(
					'menu-item-object-id' => $page_id,
					'menu-item-object'    => get_post_type( $page_id ),
					'menu-item-type'      => 'post_type',
				)
				: array(
					'menu-item-url'  => '' !== $url ? $url : esc_url_raw( $link['href'] ),
					'menu-item-type' => 'custom',
				);

			wp_update_nav_menu_item(
				$menu_id,
				0,
				$item + array(
					'menu-item-title'    => '' !== $link['label'] ? $link['label'] : $link['href'],
					'menu-item-position' => $at + 1,
					'menu-item-status'   => 'publish',
				)
			);
		}

		return wp_get_nav_menu_object( $menu_id );
	}

	/**
	 * Put the bound menus into a page body as it is served.
	 *
	 * @param string $body       Page body.
	 * @param int    $package_id Package.
	 * @return string
	 */
	public static function apply_menus( $body, $package_id ) {
		$menus = self::menus( $package_id );

		if ( ! $menus || ! class_exists( 'Shilpi_Sanitizer' ) ) {
			return (string) $body;
		}

		$doc = self::load( (string) $body );
		if ( is_wp_error( $doc ) ) {
			return (string) $body;
		}

		$root    = Shilpi_Sanitizer::body( $doc );
		$xpath   = new DOMXPath( $doc );
		$changed = false;

		foreach ( $menus as $binding ) {
			$lists = self::query( $xpath, $root, (string) $binding['selector'] );
			$items = wp_get_nav_menu_items( (int) $binding['menu'] );

			if ( is_wp_error( $lists ) || ! $lists || ! is_array( $items ) || ! $items ) {
				// A deleted or empty menu leaves the template's own links in place.
				continue;
			}

			if ( function_exists( '_wp_menu_item_classes_by_context' ) ) {
				_wp_menu_item_classes_by_context( $items );
			}

			$children = array();
			foreach ( $items as $item ) {
				$children[ (int) $item->menu_item_parent ][] = $item;
			}

			foreach ( $lists as $list ) {
				$pattern = null;
				$sublist = null;

				foreach ( $list->childNodes as $child ) {
					if ( XML_ELEMENT_NODE === $child->nodeType ) {
						if ( null === $pattern ) {
							$pattern = $child->cloneNode( true );
						}

						if ( null === $sublist ) {
							$nested  = $xpath->query( './/ul|.//ol', $child )->item( 0 );
							$sublist = $nested ? $nested->cloneNode( false ) : null;
						}
					}
				}

				if ( ! $pattern ) {
					continue;
				}

				// The pattern is one plain item: no dropdown of its own, not current.
				foreach ( iterator_to_array( $xpath->query( './/ul|.//ol', $pattern ) ) as $nested ) {
					$nested->parentNode->removeChild( $nested );
				}
				self::strip_active( $pattern, $xpath );

				while ( $list->firstChild ) {
					$list->removeChild( $list->firstChild );
				}

				self::fill_list( $list, $pattern, $sublist, $children, 0, $binding, $xpath, 0 );
				$changed = true;
			}
		}

		return $changed ? Shilpi_Sanitizer::inner_html( $root ) : (string) $body;
	}

	/**
	 * Remove the "current" classes from an item pattern.
	 *
	 * @param DOMElement $pattern Item.
	 * @param DOMXPath   $xpath   XPath.
	 * @return void
	 */
	private static function strip_active( $pattern, DOMXPath $xpath ) {
		$nodes   = iterator_to_array( $xpath->query( './/*[@class]', $pattern ) );
		$nodes[] = $pattern;

		foreach ( $nodes as $node ) {
			$kept = array();

			foreach ( preg_split( '/\s+/', trim( (string) $node->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $class ) {
				if ( ! in_array( strtolower( $class ), self::ACTIVE_CLASSES, true ) ) {
					$kept[] = $class;
				}
			}

			if ( $kept ) {
				$node->setAttribute( 'class', implode( ' ', $kept ) );
			} elseif ( $node->hasAttribute( 'class' ) ) {
				$node->removeAttribute( 'class' );
			}

			$node->removeAttribute( 'aria-current' );
		}
	}

	/**
	 * Add the items of one level of a menu to a list.
	 *
	 * @param DOMElement      $list     Where the items go.
	 * @param DOMElement      $pattern  One item of the template.
	 * @param DOMElement|null $sublist  The template's own nested list, empty, if it had one.
	 * @param array           $children Menu items by parent id.
	 * @param int             $parent   Parent menu item id.
	 * @param array           $binding  Binding.
	 * @param DOMXPath        $xpath    XPath.
	 * @param int             $depth    Current depth.
	 * @return void
	 */
	private static function fill_list( $list, $pattern, $sublist, array $children, $parent, array $binding, DOMXPath $xpath, $depth ) {
		if ( empty( $children[ $parent ] ) || $depth > 3 ) {
			return;
		}

		foreach ( $children[ $parent ] as $item ) {
			$node = $pattern->cloneNode( true );
			$link = 'a' === strtolower( $node->nodeName ) ? $node : $xpath->query( './/a', $node )->item( 0 );

			if ( $link ) {
				$link->setAttribute( 'href', (string) $item->url );

				if ( ! empty( $item->target ) ) {
					$link->setAttribute( 'target', (string) $item->target );
				} else {
					$link->removeAttribute( 'target' );
				}

				// Keep an icon or a caret inside the link: only the words change.
				$text = null;
				foreach ( $xpath->query( './/text()[normalize-space()]', $link ) as $candidate ) {
					$text = $candidate;
					break;
				}

				$label = html_entity_decode( wp_strip_all_tags( (string) $item->title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

				if ( $text ) {
					$text->nodeValue = $label;
				} else {
					$link->appendChild( $link->ownerDocument->createTextNode( $label ) );
				}
			}

			$current = ! empty( $item->current ) || ! empty( $item->current_item_ancestor ) || ! empty( $item->current_item_parent );

			if ( $current && '' !== (string) $binding['active_class'] ) {
				$holder = 'item' === $binding['active_on'] || ! $link ? $node : $link;
				$holder->setAttribute( 'class', trim( $holder->getAttribute( 'class' ) . ' ' . $binding['active_class'] ) );
			}

			if ( ! empty( $item->current ) && $link ) {
				$link->setAttribute( 'aria-current', 'page' );
			}

			$list->appendChild( $node );

			if ( ! empty( $children[ (int) $item->ID ] ) && 'a' !== strtolower( $node->nodeName ) ) {
				$inner = $sublist ? $sublist->cloneNode( false ) : $list->ownerDocument->createElement( 'ul' );

				if ( ! $sublist ) {
					$inner->setAttribute( 'class', 'sub-menu' );
				}

				$node->appendChild( $inner );
				self::fill_list( $inner, $pattern, $sublist, $children, (int) $item->ID, $binding, $xpath, $depth + 1 );
			}
		}
	}
}
