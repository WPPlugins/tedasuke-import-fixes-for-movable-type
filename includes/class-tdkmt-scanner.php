<?php
/**
 * Lists posts that still use images on the old Movable Type server.
 *
 * The importer copies the body as it is. Images inserted with Movable Type's
 * asset manager stay wrapped in <form mt:asset-id="…" class="mt-enclosure …">
 * and keep pointing at the old server (often at a thumbnail in assets_c/).
 * When the old server is turned off, these images disappear. This class only
 * counts them; it does not change any post.
 *
 * @package Tedasuke_Import_Fixes_For_Movable_Type
 */

defined( 'ABSPATH' ) || exit;

/**
 * Counts what is left in the post bodies.
 */
class TDKMT_Scanner {

	/**
	 * Posts read per page of the list.
	 */
	const PER_PAGE = 200;

	/**
	 * Counts what one body still has.
	 *
	 * This does not use WordPress functions, so it can be tested on its own.
	 *
	 * @param string $content Post content.
	 * @param string $origin  Origin of the old server ("https://blog.example.jp"),
	 *                        or an empty string to count only the wrappers.
	 * @return array{enclosures:int,images:int,links:int,hosts:string[]}
	 */
	public static function count( $content, $origin ) {
		$content = (string) $content;
		$result  = array(
			'enclosures' => 0,
			'images'     => 0,
			'links'      => 0,
			'hosts'      => array(),
		);

		// Opening <form> tags that carry the mt-enclosure class. The patterns
		// avoid nested repetition so that unusual bodies stay fast.
		if ( preg_match_all( '/<form\b[^<>]*+>/i', $content, $forms, PREG_OFFSET_CAPTURE ) ) {
			$close = -1; // Position of the next "</form>"; false when there is none left.
			foreach ( $forms[0] as $form ) {
				if ( false === stripos( $form[0], 'mt-enclosure' ) ) {
					continue;
				}
				++$result['enclosures'];
				$start = $form[1] + strlen( $form[0] );
				if ( false !== $close && $close < $start ) {
					$close = stripos( $content, '</form>', $start );
				}
				$end = $close;
				$inner = false === $end ? '' : substr( $content, $start, min( $end - $start, 20000 ) );
				if ( '' !== $inner && preg_match_all( '/\s(?:src|href)\s*=\s*["\'](https?:\/\/[^"\'\/<>\s]+)/i', $inner, $m ) ) {
					foreach ( $m[1] as $origin_found ) {
						$result['hosts'][] = strtolower( $origin_found );
					}
				}
			}
			$result['hosts'] = array_values( array_unique( $result['hosts'] ) );
		}

		$host = self::host_of( $origin );
		if ( '' === $host ) {
			return $result;
		}
		if ( preg_match_all( '/<(img|a)\b[^<>]*?\s(src|href)\s*=\s*(["\'])([^"\'<>]*)\3/i', $content, $tags, PREG_SET_ORDER ) ) {
			foreach ( $tags as $tag ) {
				$element   = strtolower( $tag[1] );
				$attribute = strtolower( $tag[2] );
				if ( ( 'img' === $element && 'src' !== $attribute ) || ( 'a' === $element && 'href' !== $attribute ) ) {
					continue;
				}
				if ( self::host_of( html_entity_decode( $tag[4], ENT_QUOTES ) ) !== $host ) {
					continue;
				}
				if ( 'img' === $element ) {
					++$result['images'];
				} else {
					++$result['links'];
				}
			}
		}
		return $result;
	}

	/**
	 * Host of a URL, lower case, without "www.". Empty for relative URLs.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function host_of( $url ) {
		if ( ! preg_match( '#^(?:https?:)?//([^/:?\#]+)#i', trim( (string) $url ), $m ) ) {
			return '';
		}
		$host = strtolower( $m[1] );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Scans one page of posts.
	 *
	 * @param int    $page   Page number, from 1.
	 * @param string $origin Origin of the old server, or an empty string.
	 * @return array {
	 *     @type array[]  $rows   Posts with something left: id, title, enclosures,
	 *                            images, links.
	 *     @type int      $total  Posts and pages in the site.
	 *     @type int      $pages  Number of pages of the scan.
	 *     @type string[] $hosts  Hosts seen inside the wrappers on this page.
	 * }
	 */
	public static function scan_page( $page, $origin ) {
		$query = new WP_Query(
			array(
				'post_type'              => array( 'post', 'page' ),
				'post_status'            => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page'         => self::PER_PAGE,
				'paged'                  => max( 1, (int) $page ),
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$rows  = array();
		$hosts = array();
		foreach ( $query->posts as $post ) {
			$counts = self::count( $post->post_content, $origin );
			foreach ( $counts['hosts'] as $host ) {
				$hosts[ $host ] = isset( $hosts[ $host ] ) ? $hosts[ $host ] + 1 : 1;
			}
			if ( 0 === $counts['enclosures'] && 0 === $counts['images'] && 0 === $counts['links'] ) {
				continue;
			}
			$rows[] = array(
				'id'         => (int) $post->ID,
				'title'      => get_the_title( $post ),
				'enclosures' => $counts['enclosures'],
				'images'     => $counts['images'],
				'links'      => $counts['links'],
			);
		}
		arsort( $hosts );

		return array(
			'rows'  => $rows,
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
			'hosts' => array_keys( $hosts ),
		);
	}
}
