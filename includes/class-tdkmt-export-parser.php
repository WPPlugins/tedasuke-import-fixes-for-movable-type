<?php
/**
 * Reads a Movable Type export file (mt-export.txt).
 *
 * The parser only keeps what this plugin needs to match entries with the
 * posts the Movable Type and TypePad Importer created: the basename, the
 * title, the date, the tags and the keywords.
 *
 * It does not use any WordPress function, so it can be tested on its own.
 *
 * @package Tedasuke_Import_Fixes_For_Movable_Type
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parser for the Movable Type export format.
 */
class TDKMT_Export_Parser {

	/**
	 * Line that separates entries.
	 */
	const ENTRY_SEPARATOR = '--------';

	/**
	 * Line that separates the sections of one entry.
	 */
	const SECTION_SEPARATOR = '-----';

	/**
	 * Most tags kept for one entry (a guard against broken files).
	 */
	const MAX_TAGS = 500;

	/**
	 * Lines the importer reads as fields even inside the body, so they never
	 * reach the post content (movabletype-importer.php 0.6.4, import_posts()).
	 */
	const IMPORTER_FIELDS = array( 'AUTHOR:', 'TITLE:', 'BASENAME:', 'STATUS:', 'ALLOW COMMENTS:', 'ALLOW PINGS:', 'CATEGORY:', 'PRIMARY CATEGORY:', 'DATE:', 'EMAIL:', 'IP:', 'URL:', 'BLOG NAME:' );

	/**
	 * Parses the text of an export file.
	 *
	 * The rules follow the Movable Type and TypePad Importer 0.6.4, so that the
	 * values match what the importer saved: every line is trimmed, "-----" ends
	 * a multi-line section, "--------" ends an entry, and the header fields are
	 * read only outside the multi-line sections (BASENAME and STATUS are read
	 * anywhere, as the importer does).
	 *
	 * To keep memory low for large files, the post content the importer
	 * builds is kept only as its md5 (imported_md5), and the text of the
	 * export file (content_original) only for entries written with Convert
	 * Line Breaks whose text the importer changed.
	 *
	 * @param string $text         Contents of mt-export.txt.
	 * @param bool   $keep_content Also keep content_imported, the post content
	 *                             as the importer builds it (for tests).
	 * @return array[] One array per entry with the keys basename, title, date,
	 *                 date_raw, status, tags, keywords, convert_breaks,
	 *                 imported_md5, lost_lines (whether the importer drops
	 *                 lines or spaces of the body) and content_original (the
	 *                 text of the export file, or null).
	 */
	public static function parse( $text, $keep_content = false ) {
		$text = self::to_utf8( (string) $text );
		if ( 0 === strpos( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		}
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );

		$entries = array();
		$entry   = self::new_entry();
		$context = '';
		// Walk the lines without splitting the whole file into an array (large files).
		$length = strlen( $text );
		$pos    = 0;
		while ( $pos <= $length ) {
			$next = strpos( $text, "\n", $pos );
			if ( false === $next ) {
				$raw = (string) substr( $text, $pos );
				$pos = $length + 1;
			} else {
				$raw = (string) substr( $text, $pos, $next - $pos );
				$pos = $next + 1;
			}
			$line = trim( $raw );

			if ( self::SECTION_SEPARATOR === $line ) {
				$context = '';
				continue;
			}
			if ( self::ENTRY_SEPARATOR === $line ) {
				if ( self::has_content( $entry ) ) {
					$entries[] = self::finish_entry( $entry, $keep_content );
				}
				$entry   = self::new_entry();
				$context = '';
				continue;
			}

			$markers = array(
				'BODY:'          => 'body',
				'EXTENDED BODY:' => 'extended',
				'EXCERPT:'       => 'excerpt',
				'KEYWORDS:'      => 'keywords',
				'COMMENT:'       => 'comment',
				'PING:'          => 'ping',
			);
			if ( isset( $markers[ $line ] ) ) {
				$context = $markers[ $line ];
				continue;
			}

			if ( 'body' === $context || 'extended' === $context ) {
				$entry[ $context . '_raw' ][] = rtrim( $raw );
				if ( ! self::importer_reads_as_field( $line ) ) {
					// The importer adds a line break only after a line that is not
					// empty() — so "" and "0" get none.
					$entry[ $context . '_imported' ] .= ( '' !== $line && '0' !== $line ) ? $line . "\n" : $line;
				}
			}

			if ( 0 === strpos( $line, 'BASENAME:' ) ) {
				$value = trim( substr( $line, strlen( 'BASENAME:' ) ) );
				if ( '' !== $value ) {
					$entry['basename'] = $value;
				}
				continue;
			}
			if ( 0 === strpos( $line, 'STATUS:' ) ) {
				$entry['status'] = strtolower( trim( substr( $line, strlen( 'STATUS:' ) ) ) );
				continue;
			}

			if ( '' === $context ) {
				foreach ( array( 'TITLE', 'DATE', 'TAGS', 'CONVERT BREAKS' ) as $key ) {
					if ( 0 === strpos( $line, $key . ':' ) ) {
						$value = trim( substr( $line, strlen( $key ) + 1 ) );
						if ( 'TITLE' === $key ) {
							$entry['title'] = $value;
						} elseif ( 'DATE' === $key ) {
							$entry['date_raw'] = $value;
							$entry['date']     = self::parse_date( $value );
						} elseif ( 'TAGS' === $key ) {
							$entry['tags'] = self::split_tags( $value );
						} else {
							$entry['convert_breaks'] = $value;
						}
						break;
					}
				}
				continue;
			}

			if ( 'keywords' === $context && '' !== $line ) {
				$entry['keywords'] .= ( '0' !== $line ) ? $line . "\n" : $line;
			}
		}
		// The importer saves an entry only when it reaches "--------". An entry
		// after the last separator was not imported, so it is left out here too.

		return $entries;
	}

	/**
	 * Returns an empty entry.
	 *
	 * @return array
	 */
	private static function new_entry() {
		return array(
			'basename'       => '',
			'title'          => '',
			'date'           => '',
			'date_raw'       => '',
			'status'         => '',
			'tags'           => array(),
			'keywords'       => '',
			'convert_breaks' => '',
			'body_raw'       => array(),
			'extended_raw'   => array(),
			'body_imported'  => '',
			'extended_imported' => '',
		);
	}

	/**
	 * Whether anything was read for the entry.
	 *
	 * @param array $entry Entry being read.
	 * @return bool
	 */
	private static function has_content( array $entry ) {
		return '' !== $entry['title'] || '' !== $entry['basename'] || '' !== $entry['date_raw'];
	}

	/**
	 * Tidies an entry after its separator was reached.
	 *
	 * @param array $entry Entry being read.
	 * @return array
	 */
	private static function finish_entry( array $entry, $keep_content = false ) {
		if ( '' === $entry['status'] ) {
			$entry['status'] = 'publish';
		}

		// save_post() adds the extended body only when it is not empty after trim().
		$has_extended          = '' !== trim( $entry['extended_imported'] );
		$imported              = $entry['body_imported'] . ( $has_extended ? "\n<!--more-->\n" . $entry['extended_imported'] : '' );
		$original              = self::join_original( $entry['body_raw'] ) . ( $has_extended ? "\n<!--more-->\n" . self::join_original( $entry['extended_raw'] ) : '' );
		$entry['imported_md5'] = md5( $imported );
		$entry['lost_lines']   = $original !== $imported;
		$convert               = in_array( (string) $entry['convert_breaks'], array( '__default__', '1' ), true );
		// Kept only where the paragraphs can be put back, to save memory.
		$entry['content_original'] = ( $entry['lost_lines'] && ( $convert || $keep_content ) ) ? $original : null;
		if ( $keep_content ) {
			$entry['content_imported'] = $imported;
			$entry['content_original'] = $original;
		}
		unset( $entry['body_raw'], $entry['extended_raw'], $entry['body_imported'], $entry['extended_imported'] );
		return $entry;
	}

	/**
	 * Joins the lines of a section as they were in the file, without the empty
	 * lines at the start and the end.
	 *
	 * @param string[] $lines Lines with their indentation.
	 * @return string Text ending with one line break, or an empty string.
	 */
	private static function join_original( array $lines ) {
		while ( ! empty( $lines ) && '' === trim( reset( $lines ) ) ) {
			array_shift( $lines );
		}
		while ( ! empty( $lines ) && '' === trim( end( $lines ) ) ) {
			array_pop( $lines );
		}
		return empty( $lines ) ? '' : implode( "\n", $lines ) . "\n";
	}

	/**
	 * Whether the importer takes a line as a field instead of body text.
	 *
	 * @param string $line Trimmed line.
	 * @return bool
	 */
	private static function importer_reads_as_field( $line ) {
		foreach ( self::IMPORTER_FIELDS as $field ) {
			if ( 0 === strpos( $line, $field ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Splits the value of a TAGS: line into tag names.
	 *
	 * Movable Type writes the tags separated by commas. A tag that contains a
	 * comma, a space or a double quote is put in double quotes, and a double
	 * quote inside is written twice.
	 *
	 * @param string $value Value after "TAGS:".
	 * @return string[] Tag names, without duplicates, in the order they appear.
	 */
	public static function split_tags( $value ) {
		$tags   = array();
		$seen   = array();
		$length = strlen( $value );
		$i      = 0;
		while ( $i < $length ) {
			// Skip the spaces before a tag.
			while ( $i < $length && ( ' ' === $value[ $i ] || "\t" === $value[ $i ] ) ) {
				++$i;
			}
			if ( $i >= $length ) {
				break;
			}

			$tag = '';
			if ( '"' === $value[ $i ] ) {
				++$i;
				while ( $i < $length ) {
					if ( '"' === $value[ $i ] ) {
						if ( $i + 1 < $length && '"' === $value[ $i + 1 ] ) {
							$tag .= '"';
							$i   += 2;
							continue;
						}
						++$i;
						break;
					}
					$tag .= $value[ $i ];
					++$i;
				}
				// Anything between the closing quote and the next comma is ignored.
				while ( $i < $length && ',' !== $value[ $i ] ) {
					++$i;
				}
			} else {
				while ( $i < $length && ',' !== $value[ $i ] ) {
					$tag .= $value[ $i ];
					++$i;
				}
			}
			++$i; // The comma.

			$tag = trim( $tag );
			if ( '' !== $tag && ! isset( $seen[ $tag ] ) ) {
				$seen[ $tag ] = true;
				$tags[]       = $tag;
				if ( count( $tags ) >= self::MAX_TAGS ) {
					break;
				}
			}
		}
		return $tags;
	}

	/**
	 * Tags of an entry that should be put on the post.
	 *
	 * Movable Type exports private tags too (names starting with "@", such as
	 * "@draft"). WordPress has no private tags, so they would become public.
	 * They are left out unless asked for.
	 *
	 * @param string[] $tags            Tag names from split_tags().
	 * @param bool     $include_private Whether to keep names starting with "@".
	 * @return string[]
	 */
	public static function public_tags( array $tags, $include_private = false ) {
		$out  = array();
		$seen = array();
		foreach ( array_slice( $tags, 0, self::MAX_TAGS ) as $tag ) {
			$tag = self::normalize_name( $tag );
			if ( '' === $tag || ( ! $include_private && 0 === strpos( $tag, '@' ) ) || isset( $seen[ $tag ] ) ) {
				continue;
			}
			$seen[ $tag ] = true;
			$out[]        = $tag;
		}
		return $out;
	}

	/**
	 * Splits the KEYWORDS: text the way the importer made tags from it.
	 *
	 * The importer joins the lines of the section with line breaks and, when
	 * the result is longer than one byte, passes it to wp_add_post_tags().
	 * WordPress splits that at commas, and the name of each new tag goes
	 * through sanitize_text_field(), which turns line breaks and runs of
	 * spaces into one space. So "WordPress 移行" (no comma) became one tag.
	 *
	 * @param string $keywords Keywords of an entry, as read by parse().
	 * @return string[] Tag names the importer would have added.
	 */
	public static function keyword_tags( $keywords ) {
		$keywords = (string) $keywords;
		if ( strlen( $keywords ) <= 1 ) {
			return array();
		}
		$keywords = trim( $keywords, " \n\t\r\0\x0B," );
		$tags     = array();
		$seen     = array();
		foreach ( explode( ',', $keywords, self::MAX_TAGS + 1 ) as $part ) {
			$part = self::normalize_name( $part );
			if ( '' !== $part && ! isset( $seen[ $part ] ) ) {
				$seen[ $part ] = true;
				$tags[]        = $part;
			}
		}
		return array_slice( $tags, 0, self::MAX_TAGS );
	}

	/**
	 * Normalizes a tag name the way sanitize_text_field() does with spaces.
	 *
	 * @param string $name Tag name.
	 * @return string Name with runs of white space turned into one space and
	 *                trimmed.
	 */
	public static function normalize_name( $name ) {
		$name = preg_replace( '/[\r\n\t ]+/', ' ', (string) $name );
		return trim( (string) $name );
	}

	/**
	 * Turns a Movable Type date into the form WordPress stores in post_date.
	 *
	 * Movable Type writes "MM/DD/YYYY hh:mm:ss AM" (or PM). Older exports and
	 * hand-made files can use a 24-hour time without AM or PM.
	 *
	 * @param string $value Value after "DATE:".
	 * @return string Date as "YYYY-MM-DD HH:MM:SS", or an empty string when it
	 *                cannot be read.
	 */
	public static function parse_date( $value ) {
		if ( ! preg_match( '#^(\d{1,2})/(\d{1,2})/(\d{4})\s+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([AaPp][Mm])?$#', trim( $value ), $m ) ) {
			return self::parse_date_like_importer( $value );
		}
		$month  = (int) $m[1];
		$day    = (int) $m[2];
		$year   = (int) $m[3];
		$hour   = (int) $m[4];
		$minute = (int) $m[5];
		$second = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;
		$ampm   = isset( $m[7] ) ? strtoupper( $m[7] ) : '';

		if ( 'AM' === $ampm || 'PM' === $ampm ) {
			if ( $hour < 1 || $hour > 12 ) {
				return '';
			}
			if ( 'AM' === $ampm && 12 === $hour ) {
				$hour = 0;
			} elseif ( 'PM' === $ampm && 12 !== $hour ) {
				$hour += 12;
			}
		}

		if ( ! checkdate( $month, $day, $year ) || $hour > 23 || $minute > 59 || $second > 59 ) {
			return '';
		}
		return sprintf( '%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second );
	}

	/**
	 * Reads a date the way the importer does: strtotime() in UTC.
	 *
	 * WordPress sets PHP's default time zone to UTC, so the importer stored the
	 * time written in the file as it is. This is used only for dates that are
	 * not in Movable Type's usual form.
	 *
	 * @param string $value Value after "DATE:".
	 * @return string Date as "YYYY-MM-DD HH:MM:SS", or an empty string.
	 */
	private static function parse_date_like_importer( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		try {
			$date = new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return '';
		}
		return $date->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Converts the text to UTF-8 when it is in a Japanese legacy encoding.
	 *
	 * Old Japanese Movable Type blogs were often in Shift_JIS or EUC-JP, and
	 * the export file is written in the blog's encoding.
	 *
	 * @param string $text Raw file contents.
	 * @return string Text in UTF-8, or the text as it is when it cannot be
	 *                converted.
	 */
	public static function to_utf8( $text ) {
		if ( '' === $text || ! function_exists( 'mb_check_encoding' ) || mb_check_encoding( $text, 'UTF-8' ) ) {
			return $text;
		}
		$encoding = mb_detect_encoding( $text, array( 'EUC-JP', 'SJIS-win', 'SJIS' ), true );
		if ( false === $encoding ) {
			return $text;
		}
		$converted = mb_convert_encoding( $text, 'UTF-8', $encoding );
		return is_string( $converted ) ? $converted : $text;
	}
}
