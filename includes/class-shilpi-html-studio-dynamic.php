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
	);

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
				if ( 'content' === $field ) {
					while ( $node->firstChild ) {
						$node->removeChild( $node->firstChild );
					}
					$node->setAttribute( 'data-shilpi-post-content', '' );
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
}
