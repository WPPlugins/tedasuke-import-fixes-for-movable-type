<?php
/**
 * Settings of the plugin.
 *
 * @package Tedasuke_Import_Fixes_For_Movable_Type
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and saves the settings.
 */
class TDKMT_Settings {

	/**
	 * Option name.
	 */
	const OPTION = 'tdkmt_settings';

	/**
	 * File extensions an entry archive can have.
	 */
	const EXTENSIONS = array( 'html', 'htm', 'php' );

	/**
	 * Default settings.
	 *
	 * The redirects only look at requests WordPress answers with "not found",
	 * so they are on from the start.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'redirect_enabled' => 1,
			'redirect_style'   => 'both',
			'redirect_prefix'  => '',
			'redirect_ext'     => array( 'html' ),
			'old_url'          => '',
		);
	}

	/**
	 * Current settings, with defaults for missing keys.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION );
		return self::sanitize( is_array( $saved ) ? array_merge( self::defaults(), $saved ) : self::defaults() );
	}

	/**
	 * Cleans settings before they are saved or used.
	 *
	 * @param array $input Raw settings.
	 * @return array
	 */
	public static function sanitize( array $input ) {
		$out = self::defaults();
		foreach ( array( 'redirect_style', 'redirect_prefix', 'old_url' ) as $key ) {
			if ( isset( $input[ $key ] ) && ! is_string( $input[ $key ] ) ) {
				unset( $input[ $key ] );
			}
		}

		$out['redirect_enabled'] = empty( $input['redirect_enabled'] ) ? 0 : 1;

		$style = isset( $input['redirect_style'] ) ? (string) $input['redirect_style'] : 'both';
		if ( in_array( $style, array( 'both', 'hyphen', 'underscore' ), true ) ) {
			$out['redirect_style'] = $style;
		}

		$prefix = isset( $input['redirect_prefix'] ) ? (string) $input['redirect_prefix'] : '';
		$prefix = trim( $prefix, " /\t\n\r\0\x0B" );
		if ( '' === $prefix || preg_match( '#^[A-Za-z0-9_\-./]+$#', $prefix ) ) {
			$out['redirect_prefix'] = str_replace( '..', '', $prefix );
		}

		$exts = isset( $input['redirect_ext'] ) ? (array) $input['redirect_ext'] : array();
		$exts = array_values( array_intersect( self::EXTENSIONS, array_map( 'strval', $exts ) ) );
		if ( ! empty( $exts ) ) {
			$out['redirect_ext'] = $exts;
		}

		$old = isset( $input['old_url'] ) ? trim( (string) $input['old_url'] ) : '';
		$out['old_url'] = '' === $old ? '' : self::origin( $old );

		return $out;
	}

	/**
	 * Saves settings.
	 *
	 * @param array $input Raw settings from the form.
	 */
	public static function save( array $input ) {
		update_option( self::OPTION, self::sanitize( $input ), false );
	}

	/**
	 * Scheme and host of a URL, such as "https://blog.example.jp".
	 *
	 * @param string $url URL as typed.
	 * @return string Origin, or an empty string when the URL has no host.
	 */
	public static function origin( $url ) {
		$url = (string) $url;
		if ( ! preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $url ) ) {
			$url = 'http://' . $url;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || ! preg_match( '/^[A-Za-z0-9.\-]+$/', $host ) ) {
			return '';
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$scheme = in_array( $scheme, array( 'http', 'https' ), true ) ? $scheme : 'http';
		$port   = wp_parse_url( $url, PHP_URL_PORT );
		return $scheme . '://' . strtolower( $host ) . ( $port ? ':' . (int) $port : '' );
	}
}
