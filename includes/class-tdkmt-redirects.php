<?php
/**
 * Sends old Movable Type entry URLs to the new posts.
 *
 * Only requests that WordPress answers with "not found" are looked at. When
 * the path has the form of a Movable Type entry archive (year/month/basename
 * followed by .html), the post with that slug and that year and month is
 * looked up, and the visitor is sent there with a 301 redirect.
 *
 * @package Tedasuke_Import_Fixes_For_Movable_Type
 */

defined( 'ABSPATH' ) || exit;

/**
 * 301 redirects from old entry URLs.
 */
class TDKMT_Redirects {

	/**
	 * Option that keeps the count and the latest redirects.
	 */
	const STATS_OPTION = 'tdkmt_redirect_stats';

	/**
	 * How many recent redirects are kept.
	 */
	const RECENT = 50;

	/**
	 * Hooks into WordPress.
	 */
	public static function register() {
		// Before redirect_canonical() (priority 10), which can guess a different post.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 1 );
	}

	/**
	 * Redirects the current request when it is an old entry URL.
	 */
	public static function maybe_redirect() {
		if ( ! is_404() ) {
			return;
		}
		$settings = TDKMT_Settings::get();
		if ( empty( $settings['redirect_enabled'] ) ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only parsed with wp_parse_url() and matched against a pattern; never printed.
		$path = wp_parse_url( (string) $uri, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return;
		}

		$post_id = self::find( $path, $settings );
		if ( ! $post_id ) {
			return;
		}
		$url = wp_validate_redirect( (string) get_permalink( $post_id ), '' );
		if ( '' === $url ) {
			return;
		}
		self::record( $path, $post_id );
		wp_safe_redirect( $url, 301, 'Tedasuke Import Fixes for Movable Type' );
		exit;
	}

	/**
	 * Finds the post for an old entry path.
	 *
	 * @param string $path     Path of the request (without the query string).
	 * @param array  $settings Settings from TDKMT_Settings::get().
	 * @return int Post ID, or 0.
	 */
	public static function find( $path, array $settings ) {
		$parts = self::match_path( $path, $settings, (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( null === $parts ) {
			return 0;
		}

		foreach ( self::candidates( $parts['basename'], $settings['redirect_style'] ) as $slug ) {
			$ids = get_posts(
				array(
					'name'             => $slug,
					'post_type'        => 'post',
					'post_status'      => 'publish',
					'year'             => (int) $parts['year'],
					'monthnum'         => (int) $parts['month'],
					'posts_per_page'   => 2,
					'fields'           => 'ids',
					'no_found_rows'    => true,
				)
			);
			if ( 1 === count( $ids ) ) {
				return (int) $ids[0];
			}
			if ( count( $ids ) > 1 ) {
				return 0;
			}
		}
		return 0;
	}

	/**
	 * Splits a path into year, month and basename when it has the old form.
	 *
	 * This does not use WordPress functions, so it can be tested on its own.
	 *
	 * @param string $path      Request path, for example "/blog/2010/05/moving-notice.html".
	 * @param array  $settings  Settings (redirect_prefix, redirect_ext).
	 * @param string $home_path Path of the site's home, for example "/" or "/wp/".
	 * @return array|null Array with year, month and basename, or null.
	 */
	public static function match_path( $path, array $settings, $home_path = '/' ) {
		$path = rawurldecode( (string) $path );

		// The old blog may have been at the root while WordPress is in a
		// subdirectory, or the other way round. Try the path as it is first,
		// then without the WordPress subdirectory.
		$paths     = array( $path );
		$home_path = '/' . trim( (string) $home_path, '/' ) . '/';
		if ( '/' !== $home_path && 0 === strpos( $path, $home_path ) ) {
			$paths[] = '/' . substr( $path, strlen( $home_path ) );
		}

		$prefix = trim( (string) $settings['redirect_prefix'], '/' );
		$prefix = '' === $prefix ? '/' : '/' . $prefix . '/';
		$exts   = array();
		foreach ( (array) $settings['redirect_ext'] as $ext ) {
			if ( preg_match( '/^[a-z]{2,5}$/', $ext ) ) {
				$exts[] = $ext;
			}
		}
		if ( empty( $exts ) ) {
			return null;
		}

		$regex = '#^' . preg_quote( $prefix, '#' ) . '(\d{4})/(\d{2})/([A-Za-z0-9_\-]+)\.(?:' . implode( '|', $exts ) . ')$#';
		foreach ( $paths as $candidate ) {
			if ( preg_match( $regex, $candidate, $m ) ) {
				$month = (int) $m[2];
				if ( $month < 1 || $month > 12 ) {
					return null;
				}
				return array(
					'year'     => $m[1],
					'month'    => $m[2],
					'basename' => $m[3],
				);
			}
		}
		return null;
	}

	/**
	 * Slugs to try for a basename from the URL.
	 *
	 * Movable Type stores basenames with underscores and, with the usual
	 * archive setting (%-f), writes them with hyphens in the URL. The
	 * importer saved the basename with the underscores as the slug.
	 *
	 * @param string $basename Basename from the URL.
	 * @param string $style    'hyphen' (the URL has hyphens where the slug has
	 *                          underscores), 'underscore' (the URL has the slug
	 *                          as it is) or 'both'.
	 * @return string[]
	 */
	public static function candidates( $basename, $style ) {
		$basename = strtolower( (string) $basename );
		if ( 'underscore' === $style ) {
			return array( $basename );
		}
		$converted = str_replace( '-', '_', $basename );
		if ( 'hyphen' === $style ) {
			return array( $converted );
		}
		return array_values( array_unique( array( $converted, $basename ) ) );
	}

	/**
	 * Remembers a redirect for the settings screen.
	 *
	 * @param string $path    Old path.
	 * @param int    $post_id Post it was sent to.
	 */
	private static function record( $path, $post_id ) {
		// Write at most once a minute for the same old URL.
		$lock = 'tdkmt_rlock_' . md5( (string) $path );
		if ( get_transient( $lock ) ) {
			return;
		}
		set_transient( $lock, 1, MINUTE_IN_SECONDS );
		$stats = get_option( self::STATS_OPTION );
		if ( ! is_array( $stats ) ) {
			$stats = array(
				'count'  => 0,
				'recent' => array(),
			);
		}
		$stats['count'] = (int) $stats['count'] + 1;
		array_unshift(
			$stats['recent'],
			array(
				'time'    => time(),
				'path'    => substr( (string) $path, 0, 300 ),
				'post_id' => (int) $post_id,
			)
		);
		$stats['recent'] = array_slice( $stats['recent'], 0, self::RECENT );
		update_option( self::STATS_OPTION, $stats, false );
	}
}
