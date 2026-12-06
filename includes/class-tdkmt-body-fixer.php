<?php
/**
 * Puts back the paragraphs of entries written with "Convert Line Breaks".
 *
 * The Movable Type and TypePad Importer trims every line of the body and
 * drops the empty lines (movabletype-importer.php 0.6.4, lines 401 and
 * 518-519). It also drops body lines that look like export fields (such as
 * a line starting with "URL:"). Entries written with Movable Type's
 * "Convert Line Breaks" text format separate paragraphs with empty lines, so
 * after the import all of their paragraphs run together, and indentation
 * (for example in <pre>) is lost.
 *
 * This class reads the export file again and, for each post whose content is
 * still exactly what the importer made from the entry, puts back the text of
 * the export file. Posts whose content differs in any way are left alone. The
 * content before the change is kept in post meta so that it can be put back.
 *
 * @package Tedasuke_Import_Fixes_For_Movable_Type
 */

defined( 'ABSPATH' ) || exit;

/**
 * Restores paragraphs.
 */
class TDKMT_Body_Fixer {

	/**
	 * Start of the post meta key with the content to write while a preview is
	 * open. The user ID is added, so that two users' previews never mix.
	 */
	const PENDING_PREFIX = '_tdkmt_body_pending_';

	/**
	 * Post meta with the content before the change, for undo.
	 */
	const BEFORE_META = '_tdkmt_body_before';

	/**
	 * Post meta with the md5 of the content this plugin wrote. Undo puts the
	 * text back only while the content is still this, so that changes made
	 * by hand after the fix are never lost.
	 */
	const AFTER_META = '_tdkmt_body_after';

	/**
	 * How many posts one request changes.
	 */
	const BATCH = 50;

	/**
	 * How many posts are read from the database at a time.
	 */
	const READ_CHUNK = 100;

	/**
	 * Values of CONVERT BREAKS that mean "Convert Line Breaks".
	 */
	const FORMATS = array( '__default__', '1' );

	/**
	 * Post meta key with the current user's pending content.
	 *
	 * @return string
	 */
	public static function pending_key() {
		return self::PENDING_PREFIX . get_current_user_id();
	}

	/**
	 * Whether the current user may change post content without it being
	 * filtered.
	 *
	 * Without the unfiltered_html capability (site administrators in a
	 * multisite network, or sites with DISALLOW_UNFILTERED_HTML), WordPress
	 * filters the content through kses when it is saved, which removes
	 * iframes, scripts and other elements the importer kept. Undo would be
	 * filtered the same way and could not bring them back, so the fix and
	 * the undo are refused instead.
	 *
	 * @return bool
	 */
	public static function can_write() {
		return current_user_can( 'unfiltered_html' );
	}

	/**
	 * Builds the list of posts whose paragraphs can be put back.
	 *
	 * The new content is kept in post meta under the current user's key (not
	 * in the preview itself), so that the preview stays small even for large
	 * blogs. The preview keeps, for each post, the md5 of the content it
	 * expects to replace and of the content it will write; apply() checks both.
	 *
	 * @param array[] $entries Entries from TDKMT_Export_Parser::parse().
	 * @param int[]   $matches Post ID for each matched entry, by entry index.
	 * @param bool    $write   Whether to keep the new content for apply(). Pass
	 *                         false to only count (for users who cannot apply).
	 * @return array {
	 *     @type int[]   $ids        Posts to change.
	 *     @type array[] $hashes     For each post ID: md5 of the content now and
	 *                               md5 of the content to write.
	 *     @type int     $convert    Matched entries written with Convert Line Breaks.
	 *     @type int     $edited     Of those, posts whose content is not what the
	 *                               importer made (left alone).
	 *     @type int     $same       Of those, entries with nothing to put back.
	 *     @type int     $already    Of those, posts already put back.
	 *     @type int     $no_convert Matched entries with the format "none" (0).
	 *     @type int     $other      Matched entries in other formats (left alone).
	 *     @type int     $other_lost Entries in other formats (including "none")
	 *                               that also lost lines or indentation.
	 * }
	 */
	public static function plan( array $entries, array $matches, $write = true ) {
		if ( $write ) {
			self::clear_pending();
		}

		$plan  = array(
			'ids'        => array(),
			'hashes'     => array(),
			'convert'    => 0,
			'edited'     => 0,
			'same'       => 0,
			'already'    => 0,
			'no_convert' => 0,
			'other'      => 0,
			'other_lost' => 0,
		);
		$check = array();
		foreach ( $matches as $index => $post_id ) {
			if ( ! isset( $entries[ $index ] ) ) {
				continue;
			}
			$entry = $entries[ $index ];
			if ( ! in_array( (string) $entry['convert_breaks'], self::FORMATS, true ) ) {
				if ( '0' === (string) $entry['convert_breaks'] ) {
					++$plan['no_convert'];
				} else {
					++$plan['other'];
				}
				if ( ! empty( $entry['lost_lines'] ) ) {
					++$plan['other_lost'];
				}
				continue;
			}
			++$plan['convert'];
			if ( empty( $entry['lost_lines'] ) || ! is_string( $entry['content_original'] ) ) {
				++$plan['same'];
				continue;
			}
			$check[ (int) $post_id ] = $index;
		}

		global $wpdb;
		$key = self::pending_key();
		foreach ( array_chunk( array_keys( $check ), self::READ_CHUNK ) as $chunk ) {
			// Read the content directly, so that thousands of posts are not kept in the object cache.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin action; reads post_content in chunks without filling the object cache.
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $chunk ) );
			$found = 0;
			foreach ( (array) $rows as $row ) {
				++$found;
				$post_id  = (int) $row->ID;
				$entry    = $entries[ $check[ $post_id ] ];
				$now      = md5( (string) $row->post_content );
				$original = md5( $entry['content_original'] );
				if ( $now === $original ) {
					++$plan['already'];
					continue;
				}
				if ( $now !== $entry['imported_md5'] ) {
					++$plan['edited'];
					continue;
				}
				if ( $write ) {
					add_post_meta( $post_id, $key, wp_slash( $entry['content_original'] ) );
				}
				$plan['ids'][]              = $post_id;
				$plan['hashes'][ $post_id ] = array( $now, $original );
			}
			$plan['edited'] += count( $chunk ) - $found;
			unset( $rows );
		}
		return $plan;
	}

	/**
	 * Writes the new content of some posts.
	 *
	 * A post is changed only when its content is still what the preview saw
	 * and the content kept for it is the one the preview made.
	 *
	 * @param int[]   $ids    Posts to change.
	 * @param array[] $hashes Hashes from plan(), by post ID.
	 * @return array{done:int,changed:int,failed:int,altered:int} changed counts
	 *         posts whose content changed after the preview (left alone);
	 *         altered counts posts whose saved content differs from the text
	 *         written (another plugin changed it while saving; they can still
	 *         be undone).
	 */
	public static function apply( array $ids, array $hashes ) {
		$result = array(
			'done'    => 0,
			'changed' => 0,
			'failed'  => 0,
			'altered' => 0,
		);
		if ( ! self::can_write() ) {
			$result['failed'] = count( $ids );
			return $result;
		}
		$key  = self::pending_key();
		$hook = self::pause_publish_hook();
		foreach ( $ids as $post_id ) {
			$post_id = (int) $post_id;
			$post    = get_post( $post_id );
			$pending = get_post_meta( $post_id, $key, true );
			delete_post_meta( $post_id, $key );
			$hash = isset( $hashes[ $post_id ] ) && is_array( $hashes[ $post_id ] ) ? array_values( $hashes[ $post_id ] ) : array();

			if ( ! $post || 2 !== count( $hash ) || ! is_string( $pending ) || md5( $pending ) !== $hash[1] || ! current_user_can( 'edit_post', $post_id ) ) {
				++$result['failed'];
				continue;
			}
			if ( md5( $post->post_content ) !== $hash[0] ) {
				++$result['changed'];
				continue;
			}

			// Keep the text from before, and make sure it was really kept.
			update_post_meta( $post_id, self::BEFORE_META, wp_slash( $post->post_content ) );
			wp_cache_delete( $post_id, 'post_meta' );
			if ( ! metadata_exists( 'post', $post_id, self::BEFORE_META ) || get_post_meta( $post_id, self::BEFORE_META, true ) !== $post->post_content ) {
				delete_post_meta( $post_id, self::BEFORE_META );
				++$result['failed'];
				continue;
			}
			// Written before saving, so that undo still works if the request stops after the save.
			update_post_meta( $post_id, self::AFTER_META, md5( $pending ) );

			$updated = wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => wp_slash( $pending ),
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				delete_post_meta( $post_id, self::BEFORE_META );
				delete_post_meta( $post_id, self::AFTER_META );
				++$result['failed'];
				continue;
			}
			clean_post_cache( $post_id );
			$saved = get_post( $post_id );
			$saved = $saved ? $saved->post_content : '';
			update_post_meta( $post_id, self::AFTER_META, md5( $saved ) );
			if ( $saved !== $pending ) {
				++$result['altered'];
			}
			++$result['done'];
		}
		self::resume_publish_hook( $hook );
		return $result;
	}

	/**
	 * Puts back the content from before the change.
	 *
	 * Only posts whose content is still exactly what this plugin wrote are
	 * put back. A post changed after the fix is left as it is, so that the
	 * changes are not lost.
	 *
	 * @param int[] $ids Posts to put back.
	 * @return array{done:int,changed:int,failed:int} changed counts posts left
	 *         alone because they were changed after the fix.
	 */
	public static function undo( array $ids ) {
		$result = array(
			'done'    => 0,
			'changed' => 0,
			'failed'  => 0,
		);
		if ( ! self::can_write() ) {
			$result['failed'] = count( $ids );
			return $result;
		}
		$hook = self::pause_publish_hook();
		foreach ( $ids as $post_id ) {
			$post_id = (int) $post_id;
			$post    = get_post( $post_id );
			if ( ! $post || ! metadata_exists( 'post', $post_id, self::BEFORE_META ) || ! current_user_can( 'edit_post', $post_id ) ) {
				++$result['failed'];
				continue;
			}
			if ( self::changed_since( $post_id ) ) {
				++$result['changed'];
				continue;
			}
			$updated = wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => wp_slash( (string) get_post_meta( $post_id, self::BEFORE_META, true ) ),
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				++$result['failed'];
				continue;
			}
			delete_post_meta( $post_id, self::BEFORE_META );
			delete_post_meta( $post_id, self::AFTER_META );
			++$result['done'];
		}
		self::resume_publish_hook( $hook );
		return $result;
	}

	/**
	 * Stops keeping the text from before the change, for posts changed after
	 * the fix that the user decided to keep as they are.
	 *
	 * Posts not changed since the fix are skipped, so that their text from
	 * before is never lost by mistake.
	 *
	 * @param int[] $ids Posts.
	 * @return int Number of posts.
	 */
	public static function forget( array $ids ) {
		$done = 0;
		foreach ( $ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( ! current_user_can( 'edit_post', $post_id ) || ! metadata_exists( 'post', $post_id, self::BEFORE_META ) || ! self::changed_since( $post_id ) ) {
				continue;
			}
			delete_post_meta( $post_id, self::BEFORE_META );
			delete_post_meta( $post_id, self::AFTER_META );
			++$done;
		}
		return $done;
	}

	/**
	 * Whether a post whose paragraphs were put back has been changed since.
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public static function changed_since( $post_id ) {
		$post  = get_post( (int) $post_id );
		$after = get_post_meta( (int) $post_id, self::AFTER_META, true );
		return ! $post || ! is_string( $after ) || '' === $after || md5( $post->post_content ) !== $after;
	}

	/**
	 * Posts whose paragraphs were put back (the text from before is kept).
	 *
	 * @param int $limit  Most posts to return.
	 * @param int $offset Posts to skip.
	 * @return int[]
	 */
	public static function restored_ids( $limit = 200, $offset = 0 ) {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'post',
					'post_status'    => 'any',
					'meta_key'       => self::BEFORE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin screen only; finds the posts this plugin changed.
					'posts_per_page' => (int) $limit,
					'offset'         => (int) $offset,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			)
		);
	}

	/**
	 * Posts that undo would put back: put back by this plugin and not changed
	 * since. Looks through all such posts, a page at a time, so that many
	 * posts changed since the fix do not hide the others.
	 *
	 * @param int $limit Most posts to return.
	 * @return int[]
	 */
	public static function undoable_ids( $limit ) {
		$found  = array();
		$offset = 0;
		do {
			$page = self::restored_ids( 500, $offset );
			_prime_post_caches( $page, false, true );
			foreach ( $page as $post_id ) {
				if ( ! self::changed_since( $post_id ) ) {
					$found[] = $post_id;
					if ( count( $found ) >= $limit ) {
						return $found;
					}
				}
			}
			$offset += 500;
		} while ( 500 === count( $page ) );
		return $found;
	}

	/**
	 * Removes the current user's content kept for an open preview.
	 */
	public static function clear_pending() {
		delete_metadata( 'post', 0, self::pending_key(), '', true );
	}

	/**
	 * Stops WordPress from scheduling pingbacks and enclosure checks for each
	 * updated post (_publish_post_hook), while many old posts are changed.
	 *
	 * @return int|false Priority to restore, or false.
	 */
	private static function pause_publish_hook() {
		$priority = has_action( 'publish_post', '_publish_post_hook' );
		if ( false !== $priority ) {
			remove_action( 'publish_post', '_publish_post_hook', $priority );
		}
		return $priority;
	}

	/**
	 * Puts the hook removed by pause_publish_hook() back.
	 *
	 * @param int|false $priority Priority, or false.
	 */
	private static function resume_publish_hook( $priority ) {
		if ( false !== $priority ) {
			add_action( 'publish_post', '_publish_post_hook', $priority );
		}
	}
}
