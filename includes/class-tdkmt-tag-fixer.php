<?php
/**
 * Puts back the tags of Movable Type entries.
 *
 * The Movable Type and TypePad Importer does not read the TAGS: field of the
 * export file. Instead it passes the KEYWORDS: text to wp_add_post_tags(), so
 * the posts end up with the meta keywords as tags and without their tags.
 * This class reads the export file again, finds the post of each entry and
 * replaces the tags made from the keywords with the entry's tags. Tags added
 * by hand after the import are kept.
 *
 * @package Tedasuke_Import_Fixes_For_Movable_Type
 */

defined( 'ABSPATH' ) || exit;

/**
 * Matches entries with posts and fixes their tags.
 */
class TDKMT_Tag_Fixer {

	/**
	 * Post meta key for the record of what was changed.
	 */
	const LOG_META = '_tdkmt_tag_fix';

	/**
	 * How many posts one request changes.
	 */
	const BATCH = 200;

	/**
	 * How many unmatched entries are kept for the screen.
	 */
	const MAX_UNMATCHED = 200;

	/**
	 * Builds the list of changes for an export file.
	 *
	 * @param array[] $entries         Entries from TDKMT_Export_Parser::parse().
	 * @param bool    $include_private Whether to add Movable Type's private tags
	 *                                 (names starting with "@").
	 * @return array {
	 *     @type array[] $changes   Posts whose tags change. Each has post_id,
	 *                              title, current, new, added and removed.
	 *     @type array[] $unmatched Entries with no post or more than one. Each
	 *                              has title, date, basename and reason
	 *                              ('none' or 'many').
	 *     @type int     $same      Posts whose tags are already right.
	 *     @type int     $entries   Entries in the file.
	 * }
	 */
	public static function plan( array $entries, $include_private = false ) {
		$plan = array(
			'changes'         => array(),
			'unmatched'       => array(),
			'same'            => 0,
			'entries'         => count( $entries ),
			'include_private' => (bool) $include_private,
			'private_skipped' => 0,
			'unmatched_count' => 0,
			'matches'         => array(),
		);
		$used = array();

		foreach ( $entries as $index => $entry ) {
			$match = self::find_post( $entry );
			if ( ! is_int( $match ) ) {
				self::add_unmatched( $plan, $entry, $match );
				continue;
			}
			if ( isset( $used[ $match ] ) ) {
				// A second entry points at a post already matched with an earlier
				// entry. The post keeps the change for the first entry; this entry
				// is listed as not matched.
				self::add_unmatched( $plan, $entry, 'many' );
				continue;
			}
			$used[ $match ]             = true;
			$plan['matches'][ $index ] = $match;

			foreach ( $entry['tags'] as $name ) {
				if ( ! $include_private && 0 === strpos( TDKMT_Export_Parser::normalize_name( $name ), '@' ) ) {
					++$plan['private_skipped'];
				}
			}
			$change = self::change_for( $match, $entry, $include_private );
			if ( null === $change ) {
				++$plan['same'];
				continue;
			}
			$plan['changes'][] = $change;
		}

		return $plan;
	}

	/**
	 * Notes an entry that could not be matched. Only the first ones are kept,
	 * with their text cut short, so that the preview stays small.
	 *
	 * @param array  $plan   Plan being built.
	 * @param array  $entry  Entry.
	 * @param string $reason 'none' or 'many'.
	 */
	private static function add_unmatched( array &$plan, array $entry, $reason ) {
		++$plan['unmatched_count'];
		if ( count( $plan['unmatched'] ) >= self::MAX_UNMATCHED ) {
			return;
		}
		$cut = static function ( $value ) {
			$value = (string) $value;
			return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 200 ) : substr( $value, 0, 200 );
		};
		$plan['unmatched'][] = array(
			'title'    => $cut( $entry['title'] ),
			'date'     => $cut( '' !== $entry['date'] ? $entry['date'] : $entry['date_raw'] ),
			'basename' => $cut( $entry['basename'] ),
			'reason'   => $reason,
		);
	}

	/**
	 * Finds the post the importer made from an entry.
	 *
	 * The importer stores the entry's date in post_date as it is, puts the
	 * basename in post_name and skips an entry when a post with the same
	 * title and date exists. So the candidates are the posts with the same
	 * date, and among them the one with the basename as its slug (WordPress
	 * adds "-2" and so on when the slug was taken), or else the one with the
	 * same title.
	 *
	 * @param array $entry One entry.
	 * @return int|string Post ID, or 'none' / 'many'.
	 */
	public static function find_post( array $entry ) {
		global $wpdb;

		if ( '' === $entry['date'] ) {
			return 'none';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matching by exact post_date; runs once per entry while the user previews.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_name, post_title FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND post_date = %s",
				$entry['date']
			)
		);
		if ( empty( $rows ) ) {
			return 'none';
		}

		if ( '' !== $entry['basename'] ) {
			$slug = sanitize_title( $entry['basename'] );
			$hits = self::filter_rows(
				$rows,
				static function ( $row ) use ( $slug ) {
					return $row->post_name === $slug;
				}
			);
			if ( 1 === count( $hits ) ) {
				return (int) $hits[0]->ID;
			}
			if ( count( $hits ) > 1 ) {
				return 'many';
			}
		}

		if ( '' !== $entry['title'] ) {
			$title = $entry['title'];
			$hits  = self::filter_rows(
				$rows,
				static function ( $row ) use ( $title ) {
					return $row->post_title === $title;
				}
			);
			if ( 1 === count( $hits ) ) {
				return (int) $hits[0]->ID;
			}
			if ( count( $hits ) > 1 ) {
				return 'many';
			}
		}

		if ( '' !== $entry['basename'] ) {
			$pattern = '/^' . preg_quote( sanitize_title( $entry['basename'] ), '/' ) . '-\d+$/';
			$hits    = self::filter_rows(
				$rows,
				static function ( $row ) use ( $pattern ) {
					return 1 === preg_match( $pattern, $row->post_name );
				}
			);
			if ( 1 === count( $hits ) ) {
				return (int) $hits[0]->ID;
			}
			if ( count( $hits ) > 1 ) {
				return 'many';
			}
		}

		return 'none';
	}

	/**
	 * Keeps the rows a callback accepts.
	 *
	 * @param object[] $rows     Database rows.
	 * @param callable $callback Test for one row.
	 * @return object[] Rows, reindexed.
	 */
	private static function filter_rows( array $rows, $callback ) {
		return array_values( array_filter( $rows, $callback ) );
	}

	/**
	 * Works out the new tags of one post.
	 *
	 * @param int   $post_id         Post ID.
	 * @param array $entry           Entry of the post.
	 * @param bool  $include_private Whether to add tags starting with "@".
	 * @return array|null The change, or null when the tags are already right.
	 */
	public static function change_for( $post_id, array $entry, $include_private = false ) {
		$current = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );
		if ( is_wp_error( $current ) ) {
			$current = array();
		}
		$current = array_map( array( __CLASS__, 'tag_name' ), $current );

		// wp_add_post_tags() also splits at the tag delimiter of the site's
		// language, so the importer did too. The delimiter is read from the
		// translations WordPress has loaded for itself (it is "," in English
		// and in Japanese), without calling a translation function.
		$keywords = $entry['keywords'];
		$comma    = get_translations_for_domain( 'default' )->translate( ',', 'tag delimiter' );
		if ( ',' !== $comma && '' !== $comma ) {
			$keywords = str_replace( $comma, ',', $keywords );
		}

		$from_keywords = array();
		foreach ( TDKMT_Export_Parser::keyword_tags( $keywords ) as $name ) {
			$from_keywords[] = self::tag_name( sanitize_text_field( $name ) );
		}
		$wanted = array();
		foreach ( TDKMT_Export_Parser::public_tags( $entry['tags'], $include_private ) as $name ) {
			$name = self::tag_name( $name );
			if ( '' !== $name ) {
				$wanted[ $name ] = true;
			}
		}
		$keyword_set = array_fill_keys( $from_keywords, true );

		$new = array();
		foreach ( $current as $name ) {
			if ( isset( $keyword_set[ $name ] ) && ! isset( $wanted[ $name ] ) ) {
				continue;
			}
			$new[ $name ] = true;
		}
		foreach ( array_keys( $wanted ) as $name ) {
			$new[ $name ] = true;
		}
		$new = array_map( 'strval', array_keys( $new ) );

		$added   = array_values( array_diff( $new, $current ) );
		$removed = array_values( array_diff( $current, $new ) );
		if ( empty( $added ) && empty( $removed ) ) {
			return null;
		}

		return array(
			'post_id' => (int) $post_id,
			'title'   => get_the_title( $post_id ),
			'current' => $current,
			'new'     => $new,
			'added'   => $added,
			'removed' => $removed,
		);
	}

	/**
	 * Name of a tag as compared by this class.
	 *
	 * Term names are stored with "&" as "&amp;", so they are decoded before
	 * they are compared with the names in the export file.
	 *
	 * @param string $name Tag name.
	 * @return string
	 */
	public static function tag_name( $name ) {
		return TDKMT_Export_Parser::normalize_name( wp_specialchars_decode( (string) $name, ENT_QUOTES ) );
	}

	/**
	 * Applies changes to posts.
	 *
	 * @param array[] $changes        Changes from plan().
	 * @param bool    $delete_unused  Whether to delete tags that no post uses
	 *                                after the change.
	 * @return array{done:int,failed:int,deleted:int}
	 */
	public static function apply( array $changes, $delete_unused ) {
		$result  = array(
			'done'    => 0,
			'failed'  => 0,
			'deleted' => 0,
		);
		$removed = array();

		foreach ( $changes as $change ) {
			$post_id = (int) $change['post_id'];
			if ( ! get_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
				++$result['failed'];
				continue;
			}
			// Work from the tags the post has now, so that tags added between the
			// preview and this moment are kept.
			$now = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );
			$now = is_wp_error( $now ) ? array() : array_map( array( __CLASS__, 'tag_name' ), $now );
			$new = array();
			foreach ( $now as $name ) {
				if ( ! in_array( $name, $change['removed'], true ) ) {
					$new[ $name ] = true;
				}
			}
			foreach ( $change['added'] as $name ) {
				$new[ $name ] = true;
			}
			$set = wp_set_post_terms( $post_id, array_map( 'strval', array_keys( $new ) ), 'post_tag', false );
			if ( false === $set || is_wp_error( $set ) ) {
				++$result['failed'];
				continue;
			}
			$log   = get_post_meta( $post_id, self::LOG_META, true );
			$log   = is_array( $log ) ? $log : array();
			$log[] = array(
				'time'    => time(),
				'user'    => get_current_user_id(),
				'added'   => $change['added'],
				'removed' => $change['removed'],
			);
			update_post_meta( $post_id, self::LOG_META, $log );
			++$result['done'];
			foreach ( $change['removed'] as $name ) {
				$removed[ $name ] = true;
			}
		}

		if ( $delete_unused ) {
			foreach ( array_keys( $removed ) as $name ) {
				$term = get_term_by( 'name', $name, 'post_tag' );
				// The term count only counts published posts, so check that no post
				// of any status still has the tag.
				if ( ! $term || ! current_user_can( 'delete_term', $term->term_id ) ) {
					continue;
				}
				$objects = get_objects_in_term( (int) $term->term_id, 'post_tag' );
				if ( is_array( $objects ) && empty( $objects ) ) {
					$deleted = wp_delete_term( $term->term_id, 'post_tag' );
					if ( true === $deleted ) {
						++$result['deleted'];
					}
				}
			}
		}

		return $result;
	}
}
