<?php
/**
 * The screen under Tools.
 *
 * @package Tedasuke_Import_Fixes_For_Movable_Type
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen with three tabs: tags, redirects and images.
 */
class TDKMT_Admin {

	/**
	 * Page slug.
	 */
	const PAGE = 'tdkmt-import-fixes';

	/**
	 * Capability needed for everything on the screen.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * How long a preview is kept, in seconds.
	 */
	const PLAN_TTL = DAY_IN_SECONDS;

	/**
	 * Hooks into WordPress.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_post_tdkmt_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_tdkmt_apply', array( __CLASS__, 'handle_apply' ) );
		add_action( 'admin_post_tdkmt_discard', array( __CLASS__, 'handle_discard' ) );
		add_action( 'admin_post_tdkmt_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_tdkmt_undo_body', array( __CLASS__, 'handle_undo_body' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TDKMT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Adds the page under Tools.
	 */
	public static function add_page() {
		add_management_page(
			__( 'Movable Type Import Fixes', 'tedasuke-import-fixes-for-movable-type' ),
			__( 'Movable Type Import Fixes', 'tedasuke-import-fixes-for-movable-type' ),
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Adds a link to the screen on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( self::url( 'tags' ) ), esc_html__( 'Open', 'tedasuke-import-fixes-for-movable-type' ) )
		);
		return $links;
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab  Tab name.
	 * @param array  $args More query arguments.
	 * @return string
	 */
	public static function url( $tab, array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::PAGE,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'tools.php' )
		);
	}

	/**
	 * Transient key of the current user's preview.
	 *
	 * @return string
	 */
	private static function plan_key() {
		return 'tdkmt_plan_' . get_current_user_id();
	}

	/**
	 * Stops when the current user may not use the screen.
	 *
	 * The nonce is checked in each handler right after this, with
	 * check_admin_referer().
	 */
	private static function require_capability() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'tedasuke-import-fixes-for-movable-type' ), 403 );
		}
	}

	/**
	 * Reads the uploaded export file and keeps the preview.
	 */
	public static function handle_upload() {
		self::require_capability();
		check_admin_referer( 'tdkmt_upload' );
		// admin-post.php does not raise the memory limit the way wp-admin/admin.php does.
		wp_raise_memory_limit( 'admin' );

		$error = '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- File array; only tmp_name, size and error are used, and the file is only read.
		$file = isset( $_FILES['tdkmt_file'] ) && is_array( $_FILES['tdkmt_file'] ) ? $_FILES['tdkmt_file'] : null;
		if ( ! $file || ! isset( $file['error'], $file['tmp_name'], $file['size'] ) || UPLOAD_ERR_OK !== (int) $file['error'] ) {
			$error = 'upload';
		} elseif ( (int) $file['size'] <= 0 || (int) $file['size'] > wp_max_upload_size() ) {
			$error = 'size';
		} elseif ( ! is_uploaded_file( $file['tmp_name'] ) ) {
			$error = 'upload';
		}

		if ( '' === $error ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading PHP's temporary upload file; it is not moved or kept.
			$text    = file_get_contents( $file['tmp_name'] );
			$entries = false === $text ? array() : TDKMT_Export_Parser::parse( $text );
			unset( $text );
			if ( empty( $entries ) ) {
				$error = 'empty';
			} else {
				$plan                = TDKMT_Tag_Fixer::plan( $entries, ! empty( $_POST['tdkmt_include_private'] ) );
				$plan['body']        = TDKMT_Body_Fixer::plan( $entries, $plan['matches'], TDKMT_Body_Fixer::can_write() );
				$plan['body_result'] = array(
					'done'    => 0,
					'changed' => 0,
					'failed'  => 0,
					'altered' => 0,
				);
				$plan['entry_formats'] = self::count_formats( $entries );
				unset( $plan['matches'] );
				$plan['result']      = array(
					'done'    => 0,
					'failed'  => 0,
					'deleted' => 0,
				);
				$plan['created']     = time();
				if ( ! set_transient( self::plan_key(), $plan, self::PLAN_TTL ) ) {
					$error = 'toolarge';
					TDKMT_Body_Fixer::clear_pending();
				}
			}
		}

		wp_safe_redirect( self::url( 'tags', '' === $error ? array() : array( 'tdkmt_error' => $error ) ) );
		exit;
	}

	/**
	 * Counts the entries of the file by text format.
	 *
	 * @param array[] $entries Entries.
	 * @return array{all:int,convert:int}
	 */
	private static function count_formats( array $entries ) {
		$convert = 0;
		foreach ( $entries as $entry ) {
			if ( in_array( (string) $entry['convert_breaks'], TDKMT_Body_Fixer::FORMATS, true ) ) {
				++$convert;
			}
		}
		return array(
			'all'     => count( $entries ),
			'convert' => $convert,
		);
	}

	/**
	 * Puts back the text from before the paragraph change.
	 */
	public static function handle_undo_body() {
		self::require_capability();
		check_admin_referer( 'tdkmt_undo_body' );

		$one = isset( $_POST['tdkmt_post'] ) ? absint( $_POST['tdkmt_post'] ) : 0;
		if ( ! empty( $_POST['tdkmt_forget'] ) ) {
			// Only one post at a time, and only a post changed after the fix (checked in forget()).
			$forgot = $one ? TDKMT_Body_Fixer::forget( array( $one ) ) : 0;
			wp_safe_redirect( self::url( 'tags', array( 'tdkmt_forgot' => $forgot ) ) );
			exit;
		}
		if ( $one ) {
			$ids  = array( $one );
			$more = false;
		} else {
			// All posts not changed since the fix, a batch at a time.
			$ids  = TDKMT_Body_Fixer::undoable_ids( TDKMT_Body_Fixer::BATCH + 1 );
			$more = count( $ids ) > TDKMT_Body_Fixer::BATCH;
			$ids  = array_slice( $ids, 0, TDKMT_Body_Fixer::BATCH );
		}
		$result = TDKMT_Body_Fixer::undo( $ids );

		wp_safe_redirect(
			self::url(
				'tags',
				array(
					'tdkmt_undone'      => $result['done'],
					'tdkmt_undo_kept'   => $result['changed'],
					'tdkmt_undo_failed' => $result['failed'],
					'tdkmt_undo_more'   => $more ? 1 : 0,
				)
			)
		);
		exit;
	}

	/**
	 * Applies the next batch of the preview.
	 */
	public static function handle_apply() {
		self::require_capability();
		check_admin_referer( 'tdkmt_apply' );

		$plan = get_transient( self::plan_key() );
		if ( ! is_array( $plan ) ) {
			wp_safe_redirect( self::url( 'tags', array( 'tdkmt_error' => 'expired' ) ) );
			exit;
		}

		if ( ! isset( $plan['result'] ) || ! is_array( $plan['result'] ) ) {
			$plan['result'] = array(
				'done'    => 0,
				'failed'  => 0,
				'deleted' => 0,
			);
		}
		$plan['changes'] = isset( $plan['changes'] ) ? (array) $plan['changes'] : array();
		if ( ! isset( $plan['body'] ) || ! is_array( $plan['body'] ) ) {
			$plan['body'] = array( 'ids' => array() );
		}
		$plan['body_result'] = array_merge(
			array(
				'done'    => 0,
				'changed' => 0,
				'failed'  => 0,
				'altered' => 0,
			),
			isset( $plan['body_result'] ) && is_array( $plan['body_result'] ) ? $plan['body_result'] : array()
		);
		$plan['body']['ids'] = isset( $plan['body']['ids'] ) ? array_map( 'intval', (array) $plan['body']['ids'] ) : array();
		$delete              = ! empty( $_POST['tdkmt_delete_unused'] );
		$do_tags             = ! empty( $_POST['tdkmt_apply_tags'] );
		$do_body             = ! empty( $_POST['tdkmt_apply_body'] ) && TDKMT_Body_Fixer::can_write();
		$plan['delete_unused'] = $delete;
		$plan['apply_tags']    = $do_tags;
		$plan['apply_body']    = $do_body;
		if ( ! $do_tags ) {
			$plan['changes'] = array();
		}
		if ( ! $do_body ) {
			TDKMT_Body_Fixer::clear_pending();
			$plan['body']['ids'] = array();
		}

		if ( ! empty( $plan['changes'] ) ) {
			$batch  = array_splice( $plan['changes'], 0, TDKMT_Tag_Fixer::BATCH );
			$result = TDKMT_Tag_Fixer::apply( $batch, $delete );
			foreach ( $result as $key => $count ) {
				$plan['result'][ $key ] += $count;
			}
		} elseif ( ! empty( $plan['body']['ids'] ) ) {
			$batch  = array_splice( $plan['body']['ids'], 0, TDKMT_Body_Fixer::BATCH );
			$result = TDKMT_Body_Fixer::apply( $batch, isset( $plan['body']['hashes'] ) ? (array) $plan['body']['hashes'] : array() );
			foreach ( $result as $key => $count ) {
				$plan['body_result'][ $key ] += $count;
			}
		}

		if ( empty( $plan['changes'] ) && empty( $plan['body']['ids'] ) ) {
			delete_transient( self::plan_key() );
			$args = array(
				'tdkmt_done'        => $plan['result']['done'],
				'tdkmt_failed'      => $plan['result']['failed'],
				'tdkmt_deleted'     => $plan['result']['deleted'],
				'tdkmt_body_done'    => $plan['body_result']['done'],
				'tdkmt_body_changed' => $plan['body_result']['changed'],
				'tdkmt_body_failed'  => $plan['body_result']['failed'],
				'tdkmt_body_altered' => $plan['body_result']['altered'],
			);
		} else {
			set_transient( self::plan_key(), $plan, self::PLAN_TTL );
			$args = array( 'tdkmt_more' => 1 );
		}
		wp_safe_redirect( self::url( 'tags', $args ) );
		exit;
	}

	/**
	 * Throws away the preview.
	 */
	public static function handle_discard() {
		self::require_capability();
		check_admin_referer( 'tdkmt_discard' );
		delete_transient( self::plan_key() );
		TDKMT_Body_Fixer::clear_pending();
		wp_safe_redirect( self::url( 'tags' ) );
		exit;
	}

	/**
	 * Saves the settings of the redirects and images tabs.
	 */
	public static function handle_save() {
		self::require_capability();
		check_admin_referer( 'tdkmt_save' );

		$tab      = isset( $_POST['tdkmt_tab'] ) && 'images' === $_POST['tdkmt_tab'] ? 'images' : 'redirects';
		$settings = TDKMT_Settings::get();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every value is checked in TDKMT_Settings::sanitize().
		$input = isset( $_POST['tdkmt'] ) && is_array( $_POST['tdkmt'] ) ? wp_unslash( $_POST['tdkmt'] ) : array();
		$text = static function ( $key, $fallback ) use ( $input ) {
			return isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? $input[ $key ] : $fallback;
		};
		if ( 'images' === $tab ) {
			$settings['old_url'] = $text( 'old_url', '' );
		} else {
			$settings['redirect_enabled'] = ! empty( $input['redirect_enabled'] );
			$settings['redirect_style']   = $text( 'redirect_style', 'both' );
			$settings['redirect_prefix']  = $text( 'redirect_prefix', '' );
			$settings['redirect_ext']     = isset( $input['redirect_ext'] ) && is_array( $input['redirect_ext'] ) ? array_filter( $input['redirect_ext'], 'is_string' ) : array();
		}
		TDKMT_Settings::save( $settings );

		wp_safe_redirect( self::url( $tab, array( 'tdkmt_saved' => 1 ) ) );
		exit;
	}

	/**
	 * Prints the screen.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which tab to show.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'tags';
		$tabs = array(
			'tags'      => __( 'Tags and paragraphs', 'tedasuke-import-fixes-for-movable-type' ),
			'redirects' => __( 'Old URLs', 'tedasuke-import-fixes-for-movable-type' ),
			'images'    => __( 'Images left on the old server', 'tedasuke-import-fixes-for-movable-type' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'tags';
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Movable Type Import Fixes', 'tedasuke-import-fixes-for-movable-type' ) . '</h1>';
		echo '<p>' . esc_html__( 'Use this after importing a Movable Type blog with the Movable Type and TypePad Importer.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::url( $key ) ),
				$key === $tab ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		self::notices();

		if ( 'redirects' === $tab ) {
			self::render_redirects();
		} elseif ( 'images' === $tab ) {
			self::render_images();
		} else {
			self::render_tags();
		}
		echo '</div>';
	}

	/**
	 * Prints the messages of the last action.
	 */
	private static function notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Messages after a redirect; nothing is changed here.
		if ( isset( $_GET['tdkmt_error'] ) ) {
			$messages = array(
				'upload'   => __( 'The file could not be uploaded. Choose the mt-export.txt file and try again.', 'tedasuke-import-fixes-for-movable-type' ),
				'size'     => __( 'The file is empty or larger than the upload limit of this site.', 'tedasuke-import-fixes-for-movable-type' ),
				'empty'    => __( 'No entries were found in the file. Choose the file exported from Movable Type (mt-export.txt).', 'tedasuke-import-fixes-for-movable-type' ),
				'expired'  => __( 'The preview has expired. Upload the file again.', 'tedasuke-import-fixes-for-movable-type' ),
				'toolarge' => __( 'The preview could not be saved because it is too large. Split the export file into smaller files and upload them one by one.', 'tedasuke-import-fixes-for-movable-type' ),
			);
			$key = sanitize_key( wp_unslash( $_GET['tdkmt_error'] ) );
			if ( isset( $messages[ $key ] ) ) {
				printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $messages[ $key ] ) );
			}
		}
		if ( isset( $_GET['tdkmt_done'] ) && ( absint( $_GET['tdkmt_done'] ) || ! empty( $_GET['tdkmt_failed'] ) || empty( $_GET['tdkmt_body_done'] ) ) ) {
			$done    = absint( $_GET['tdkmt_done'] );
			$failed  = isset( $_GET['tdkmt_failed'] ) ? absint( $_GET['tdkmt_failed'] ) : 0;
			$deleted = isset( $_GET['tdkmt_deleted'] ) ? absint( $_GET['tdkmt_deleted'] ) : 0;
			/* translators: %d: number of posts. */
			$text = sprintf( _n( 'The tags of %d post were fixed.', 'The tags of %d posts were fixed.', $done, 'tedasuke-import-fixes-for-movable-type' ), $done );
			if ( $deleted ) {
				/* translators: %d: number of tags. */
				$text .= ' ' . sprintf( _n( '%d unused tag was deleted.', '%d unused tags were deleted.', $deleted, 'tedasuke-import-fixes-for-movable-type' ), $deleted );
			}
			if ( $failed ) {
				/* translators: %d: number of posts. */
				$text .= ' ' . sprintf( _n( '%d post could not be changed.', '%d posts could not be changed.', $failed, 'tedasuke-import-fixes-for-movable-type' ), $failed );
			}
			printf( '<div class="notice notice-%s"><p>%s</p></div>', $failed ? 'warning' : 'success', esc_html( $text ) );
		}
		if ( isset( $_GET['tdkmt_body_done'] ) && ( absint( $_GET['tdkmt_body_done'] ) || ! empty( $_GET['tdkmt_body_failed'] ) || ! empty( $_GET['tdkmt_body_changed'] ) ) ) {
			$done    = absint( $_GET['tdkmt_body_done'] );
			$changed = isset( $_GET['tdkmt_body_changed'] ) ? absint( $_GET['tdkmt_body_changed'] ) : 0;
			$failed  = isset( $_GET['tdkmt_body_failed'] ) ? absint( $_GET['tdkmt_body_failed'] ) : 0;
			/* translators: %d: number of posts. */
			$text = sprintf( _n( 'The paragraphs of %d post were put back.', 'The paragraphs of %d posts were put back.', $done, 'tedasuke-import-fixes-for-movable-type' ), $done );
			if ( $changed ) {
				/* translators: %d: number of posts. */
				$text .= ' ' . sprintf( _n( '%d post was left alone because its text changed after the preview.', '%d posts were left alone because their text changed after the preview.', $changed, 'tedasuke-import-fixes-for-movable-type' ), $changed );
			}
			if ( $failed ) {
				/* translators: %d: number of posts. */
				$text .= ' ' . sprintf( _n( '%d post could not be changed. Upload the file again to make a new preview.', '%d posts could not be changed. Upload the file again to make a new preview.', $failed, 'tedasuke-import-fixes-for-movable-type' ), $failed );
			}
			$failed += $changed;
			$altered = isset( $_GET['tdkmt_body_altered'] ) ? absint( $_GET['tdkmt_body_altered'] ) : 0;
			if ( $altered ) {
				/* translators: %d: number of posts. */
				$text .= ' ' . sprintf( _n( 'In %d post, the saved text differs from the text of the export file, because another plugin changed it while saving. Check it; you can put back the text from before.', 'In %d posts, the saved text differs from the text of the export file, because another plugin changed it while saving. Check them; you can put back the text from before.', $altered, 'tedasuke-import-fixes-for-movable-type' ), $altered );
				$failed = max( $failed, $altered );
			}
			printf( '<div class="notice notice-%s"><p>%s</p></div>', $failed ? 'warning' : 'success', esc_html( $text ) );
		}
		if ( isset( $_GET['tdkmt_undone'] ) ) {
			$done = absint( $_GET['tdkmt_undone'] );
			$kept = isset( $_GET['tdkmt_undo_kept'] ) ? absint( $_GET['tdkmt_undo_kept'] ) : 0;
			$fail = isset( $_GET['tdkmt_undo_failed'] ) ? absint( $_GET['tdkmt_undo_failed'] ) : 0;
			/* translators: %d: number of posts. */
			$text = sprintf( _n( 'The text of %d post was put back.', 'The text of %d posts was put back.', $done, 'tedasuke-import-fixes-for-movable-type' ), $done );
			if ( $kept ) {
				/* translators: %d: number of posts. */
				$text .= ' ' . sprintf( _n( '%d post was not put back because it was changed after the paragraphs were put back.', '%d posts were not put back because they were changed after the paragraphs were put back.', $kept, 'tedasuke-import-fixes-for-movable-type' ), $kept );
			}
			if ( $fail ) {
				/* translators: %d: number of posts. */
				$text .= ' ' . sprintf( _n( '%d post could not be put back.', '%d posts could not be put back.', $fail, 'tedasuke-import-fixes-for-movable-type' ), $fail );
			}
			if ( ! empty( $_GET['tdkmt_undo_more'] ) ) {
				$text .= ' ' . __( 'More posts are left. Press the button again to continue.', 'tedasuke-import-fixes-for-movable-type' );
			}
			printf( '<div class="notice notice-%s"><p>%s</p></div>', ( $kept || $fail ) ? 'warning' : 'success', esc_html( $text ) );
		}
		if ( isset( $_GET['tdkmt_forgot'] ) ) {
			$forgot = absint( $_GET['tdkmt_forgot'] );
			/* translators: %d: number of posts. */
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( sprintf( _n( '%d post is kept as it is. The text from before was removed.', '%d posts are kept as they are. The text from before was removed.', $forgot, 'tedasuke-import-fixes-for-movable-type' ), $forgot ) ) );
		}
		if ( isset( $_GET['tdkmt_saved'] ) ) {
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html__( 'Settings saved.', 'tedasuke-import-fixes-for-movable-type' ) );
		}
		// phpcs:enable
	}

	/**
	 * Tags tab.
	 */
	private static function render_tags() {
		echo '<h2>' . esc_html__( 'Put back the tags and the paragraphs', 'tedasuke-import-fixes-for-movable-type' ) . '</h2>';
		echo '<p>' . esc_html__( 'The Movable Type and TypePad Importer does not read the tags (TAGS:) of the export file. It makes tags from the meta keywords (KEYWORDS:) instead. Upload the same mt-export.txt again: each entry is matched with its post by date, basename and title, the tags made from the keywords are removed and the entry\'s tags are added. Tags you added after the import are kept.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
		echo '<p>' . esc_html__( 'The importer also drops the empty lines and the indentation of the body. Entries written with the text format "Convert Line Breaks" separate paragraphs with empty lines, so their paragraphs run together. For these entries, the text of the export file is put back (with its empty lines and indentation, and body lines the importer dropped because they looked like export fields, such as a line starting with "URL:"), but only when the post content is still exactly what the importer made.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';

		$plan = get_transient( self::plan_key() );
		if ( ! is_array( $plan ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" enctype="multipart/form-data">';
			wp_nonce_field( 'tdkmt_upload' );
			echo '<input type="hidden" name="action" value="tdkmt_upload" />';
			echo '<p><label for="tdkmt-file">' . esc_html__( 'Export file (mt-export.txt)', 'tedasuke-import-fixes-for-movable-type' ) . '</label><br />';
			echo '<input type="file" id="tdkmt-file" name="tdkmt_file" accept=".txt,text/plain" required /></p>';
			echo '<p><label><input type="checkbox" name="tdkmt_include_private" value="1" /> ' . esc_html__( 'Also add Movable Type\'s private tags (names starting with @)', 'tedasuke-import-fixes-for-movable-type' ) . '</label><br />';
			echo '<span class="description">' . esc_html__( 'WordPress has no private tags, so these would be shown to visitors. They are left out unless you check this.', 'tedasuke-import-fixes-for-movable-type' ) . '</span></p>';
			echo '<p class="description">' . esc_html__( 'The file is only read to make the preview. It is not saved on this site.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
			submit_button( __( 'Show the preview', 'tedasuke-import-fixes-for-movable-type' ), 'primary', 'submit', false );
			echo '</form>';
			self::render_body_undo();
			return;
		}

		$plan      = array_merge(
			array(
				'changes'   => array(),
				'unmatched' => array(),
				'same'      => 0,
				'entries'   => 0,
				'result'    => array(
					'done'    => 0,
					'failed'  => 0,
					'deleted' => 0,
				),
			),
			$plan
		);
		$changes   = (array) $plan['changes'];
		$unmatched = (array) $plan['unmatched'];
		echo '<p>';
		printf(
			/* translators: 1: entries in the file, 2: posts to change, 3: posts already right, 4: entries not matched. */
			esc_html__( 'Entries in the file: %1$d. Posts to change: %2$d. Already right: %3$d. Not matched: %4$d.', 'tedasuke-import-fixes-for-movable-type' ),
			(int) $plan['entries'],
			count( $changes ) + (int) $plan['result']['done'] + (int) $plan['result']['failed'],
			(int) $plan['same'],
			isset( $plan['unmatched_count'] ) ? (int) $plan['unmatched_count'] : count( $unmatched )
		);
		echo '</p>';

		if ( ! empty( $plan['private_skipped'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of private tags left out. */
					_n( '%d private tag (starting with @) is left out.', '%d private tags (starting with @) are left out.', (int) $plan['private_skipped'], 'tedasuke-import-fixes-for-movable-type' ),
					(int) $plan['private_skipped']
				)
			) . '</p>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a message.
		if ( isset( $_GET['tdkmt_more'] ) ) {
			printf(
				'<div class="notice notice-info"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: posts changed so far, 2: posts left. */
						__( '%1$d posts have been changed so far. %2$d are left. Press the button again to continue.', 'tedasuke-import-fixes-for-movable-type' ),
						(int) $plan['result']['done'] + ( isset( $plan['body_result']['done'] ) ? (int) $plan['body_result']['done'] : 0 ),
						count( $changes ) + ( isset( $plan['body']['ids'] ) ? count( (array) $plan['body']['ids'] ) : 0 )
					)
				)
			);
		}

		$body     = isset( $plan['body'] ) && is_array( $plan['body'] ) ? $plan['body'] : array();
		$body_ids = isset( $body['ids'] ) ? array_map( 'intval', (array) $body['ids'] ) : array();
		self::render_body_summary( $plan, $body, $body_ids );

		if ( ! empty( $changes ) || ! empty( $body_ids ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'tdkmt_apply' );
			echo '<input type="hidden" name="action" value="tdkmt_apply" />';
			$do_tags = isset( $plan['apply_tags'] ) ? ! empty( $plan['apply_tags'] ) : ! empty( $changes );
			$do_body = isset( $plan['apply_body'] ) ? ! empty( $plan['apply_body'] ) : ! empty( $body_ids );
			if ( ! empty( $changes ) ) {
				/* translators: %d: number of posts. */
				echo '<p><label><input type="checkbox" name="tdkmt_apply_tags" value="1"' . checked( $do_tags, true, false ) . ' /> ' . esc_html( sprintf( _n( 'Fix the tags of %d post', 'Fix the tags of %d posts', count( $changes ), 'tedasuke-import-fixes-for-movable-type' ), count( $changes ) ) ) . '</label></p>';
				echo '<p style="margin-left:1.5em"><label><input type="checkbox" name="tdkmt_delete_unused" value="1"' . checked( ! empty( $plan['delete_unused'] ), true, false ) . ' /> ' . esc_html__( 'Delete tags that no post uses after the change', 'tedasuke-import-fixes-for-movable-type' ) . '</label></p>';
			}
			if ( ! empty( $body_ids ) && TDKMT_Body_Fixer::can_write() ) {
				/* translators: %d: number of posts. */
				echo '<p><label><input type="checkbox" name="tdkmt_apply_body" value="1"' . checked( $do_body, true, false ) . ' /> ' . esc_html( sprintf( _n( 'Put back the paragraphs of %d post', 'Put back the paragraphs of %d posts', count( $body_ids ), 'tedasuke-import-fixes-for-movable-type' ), count( $body_ids ) ) ) . '</label><br />';
				echo '<span class="description" style="margin-left:1.5em">' . esc_html__( 'The last modified date of these posts becomes today. Some themes show this date.', 'tedasuke-import-fixes-for-movable-type' ) . '</span><br />';
				echo '<span class="description" style="margin-left:1.5em">' . esc_html__( 'If a plugin sends e-mail, posts to social media or notifies search engines each time a post is updated, pause it first: it would run for every changed post.', 'tedasuke-import-fixes-for-movable-type' ) . '</span></p>';
			} elseif ( ! empty( $body_ids ) ) {
				echo '<p>' . esc_html__( 'Your account cannot save post content without it being filtered (the unfiltered_html capability), so the paragraphs are not put back: saving would remove embedded videos, scripts and similar parts, and they could not be put back. Ask a user who can (for example the network administrator) to do it.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
			}
			echo '<p class="description">' . esc_html__( 'Make a backup of the database before you apply the changes.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
			submit_button(
				/* translators: 1: number of posts whose tags change at a time, 2: number of posts whose paragraphs change at a time. */
				sprintf( __( 'Apply (up to %1$d posts for tags or %2$d for paragraphs at a time)', 'tedasuke-import-fixes-for-movable-type' ), TDKMT_Tag_Fixer::BATCH, TDKMT_Body_Fixer::BATCH ),
				'primary',
				'submit',
				false
			);
			echo '</form>';
		} else {
			echo '<p>' . esc_html__( 'There is nothing to change.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
		}

		if ( ! empty( $changes ) ) {
			echo '<h3>' . esc_html__( 'Tags', 'tedasuke-import-fixes-for-movable-type' ) . '</h3>';
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th>' . esc_html__( 'Post', 'tedasuke-import-fixes-for-movable-type' ) . '</th>';
			echo '<th>' . esc_html__( 'Tags now', 'tedasuke-import-fixes-for-movable-type' ) . '</th>';
			echo '<th>' . esc_html__( 'Tags after', 'tedasuke-import-fixes-for-movable-type' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( array_slice( $changes, 0, 500 ) as $change ) {
				echo '<tr><td>';
				$edit = get_edit_post_link( $change['post_id'] );
				if ( $edit ) {
					printf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( '' !== $change['title'] ? $change['title'] : '#' . $change['post_id'] ) );
				} else {
					echo esc_html( $change['title'] );
				}
				echo '</td><td>' . wp_kses( self::tag_list( $change['current'], $change['removed'], 'del' ), array( 'del' => array() ) ) . '</td>';
				echo '<td>' . wp_kses( self::tag_list( $change['new'], $change['added'], 'ins' ), array( 'ins' => array() ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
			if ( count( $changes ) > 500 ) {
				/* translators: %d: number of posts not shown. */
				echo '<p>' . esc_html( sprintf( __( 'And %d more posts.', 'tedasuke-import-fixes-for-movable-type' ), count( $changes ) - 500 ) ) . '</p>';
			}
		}

		if ( ! empty( $body_ids ) ) {
			self::render_body_samples( $body_ids );
		}

		if ( ! empty( $unmatched ) ) {
			echo '<h3>' . esc_html__( 'Entries not matched with a post', 'tedasuke-import-fixes-for-movable-type' ) . '</h3>';
			echo '<p>' . esc_html__( 'These entries are left alone. "No post" means no post has the same date and basename or title. "More than one" means several posts could be the entry.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th>' . esc_html__( 'Title', 'tedasuke-import-fixes-for-movable-type' ) . '</th><th>' . esc_html__( 'Date', 'tedasuke-import-fixes-for-movable-type' ) . '</th><th>' . esc_html__( 'Basename', 'tedasuke-import-fixes-for-movable-type' ) . '</th><th>' . esc_html__( 'Reason', 'tedasuke-import-fixes-for-movable-type' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( array_slice( $unmatched, 0, 200 ) as $row ) {
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
					esc_html( $row['title'] ),
					esc_html( $row['date'] ),
					esc_html( $row['basename'] ),
					'many' === $row['reason'] ? esc_html__( 'More than one', 'tedasuke-import-fixes-for-movable-type' ) : esc_html__( 'No post', 'tedasuke-import-fixes-for-movable-type' )
				);
			}
			echo '</tbody></table>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:1em">';
		wp_nonce_field( 'tdkmt_discard' );
		echo '<input type="hidden" name="action" value="tdkmt_discard" />';
		submit_button( __( 'Discard the preview and upload another file', 'tedasuke-import-fixes-for-movable-type' ), 'secondary', 'submit', false );
		echo '</form>';
		self::render_body_undo();
	}

	/**
	 * Prints the numbers of the paragraph part of the preview.
	 *
	 * @param array $plan     Preview.
	 * @param array $body     Paragraph part of the preview.
	 * @param int[] $body_ids Posts whose paragraphs will be put back.
	 */
	private static function render_body_summary( array $plan, array $body, array $body_ids ) {
		$formats = isset( $plan['entry_formats'] ) ? (array) $plan['entry_formats'] : array();
		echo '<p>';
		printf(
			/* translators: 1: entries written with Convert Line Breaks, 2: entries in the file. */
			esc_html__( 'Entries written with "Convert Line Breaks": %1$d of %2$d.', 'tedasuke-import-fixes-for-movable-type' ),
			isset( $formats['convert'] ) ? (int) $formats['convert'] : 0,
			isset( $formats['all'] ) ? (int) $formats['all'] : 0
		);
		echo ' ';
		printf(
			/* translators: 1: posts whose paragraphs will be put back, 2: posts left alone because the text changed, 3: posts with nothing to put back, 4: posts already put back. */
			esc_html__( 'Paragraphs to put back: %1$d posts. Left alone because the text is not what the importer made: %2$d. Nothing to put back: %3$d. Already put back: %4$d.', 'tedasuke-import-fixes-for-movable-type' ),
			count( $body_ids ) + ( isset( $plan['body_result']['done'] ) ? (int) $plan['body_result']['done'] : 0 ),
			isset( $body['edited'] ) ? (int) $body['edited'] : 0,
			isset( $body['same'] ) ? (int) $body['same'] : 0,
			isset( $body['already'] ) ? (int) $body['already'] : 0
		);
		echo '</p>';
		if ( ! empty( $body['other_lost'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of posts. */
					_n( '%d post in another text format also lost empty lines or indentation (for example in <pre>) when it was imported. This version does not change it.', '%d posts in other text formats also lost empty lines or indentation (for example in <pre>) when they were imported. This version does not change them.', (int) $body['other_lost'], 'tedasuke-import-fixes-for-movable-type' ),
					(int) $body['other_lost']
				)
			) . '</p>';
		}
		if ( ! empty( $body['no_convert'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of posts. */
					_n( '%d post was written with the text format "None". Movable Type showed its line breaks as they were, but WordPress adds paragraphs and line breaks to it when it shows it. This plugin does not change it.', '%d posts were written with the text format "None". Movable Type showed their line breaks as they were, but WordPress adds paragraphs and line breaks to them when it shows them. This plugin does not change them.', (int) $body['no_convert'], 'tedasuke-import-fixes-for-movable-type' ),
					(int) $body['no_convert']
				)
			) . '</p>';
		}
	}

	/**
	 * Prints some posts whose paragraphs will be put back, before and after.
	 *
	 * @param int[] $body_ids Posts.
	 */
	private static function render_body_samples( array $body_ids ) {
		echo '<h3>' . esc_html__( 'Paragraphs', 'tedasuke-import-fixes-for-movable-type' ) . '</h3>';
		foreach ( array_slice( $body_ids, 0, 3 ) as $post_id ) {
			$post  = get_post( $post_id );
			$after = get_post_meta( $post_id, TDKMT_Body_Fixer::pending_key(), true );
			if ( ! $post || ! is_string( $after ) ) {
				continue;
			}
			echo '<h4>' . esc_html( get_the_title( $post ) ) . '</h4>';
			echo '<div style="display:flex;gap:1em"><div style="flex:1"><strong>' . esc_html__( 'Now', 'tedasuke-import-fixes-for-movable-type' ) . '</strong><pre style="white-space:pre-wrap;max-height:16em;overflow:auto;background:#fff;padding:.5em">' . esc_html( self::cut( $post->post_content ) ) . '</pre></div>';
			echo '<div style="flex:1"><strong>' . esc_html__( 'After', 'tedasuke-import-fixes-for-movable-type' ) . '</strong><pre style="white-space:pre-wrap;max-height:16em;overflow:auto;background:#fff;padding:.5em">' . esc_html( self::cut( $after ) ) . '</pre></div></div>';
		}
		echo '<ul>';
		foreach ( array_slice( $body_ids, 0, 200 ) as $post_id ) {
			$edit = get_edit_post_link( $post_id );
			$name = get_the_title( $post_id );
			echo '<li>' . ( $edit ? sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( '' !== $name ? $name : '#' . $post_id ) ) : esc_html( $name ) ) . '</li>';
		}
		echo '</ul>';
		if ( count( $body_ids ) > 200 ) {
			/* translators: %d: number of posts not shown. */
			echo '<p>' . esc_html( sprintf( __( 'And %d more posts.', 'tedasuke-import-fixes-for-movable-type' ), count( $body_ids ) - 200 ) ) . '</p>';
		}
	}

	/**
	 * Prints the posts whose paragraphs were put back, with undo buttons.
	 */
	private static function render_body_undo() {
		$ids = TDKMT_Body_Fixer::restored_ids( 200 );
		if ( empty( $ids ) ) {
			return;
		}
		_prime_post_caches( $ids, false, true );
		$can = TDKMT_Body_Fixer::can_write();
		echo '<h3>' . esc_html__( 'Posts whose paragraphs were put back', 'tedasuke-import-fixes-for-movable-type' ) . '</h3>';
		echo '<p>' . esc_html__( 'The text from before the change is kept for each post. You can put it back. A post changed after the paragraphs were put back is not put back, so that the changes are not lost.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
		if ( $can ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'tdkmt_undo_body' );
			echo '<input type="hidden" name="action" value="tdkmt_undo_body" />';
			submit_button( __( 'Put back the text of all these posts', 'tedasuke-import-fixes-for-movable-type' ), 'secondary', 'submit', false );
			echo '</form>';
		} else {
			echo '<p>' . esc_html__( 'Your account cannot save post content without it being filtered (the unfiltered_html capability), so it cannot put the text back.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
		}
		echo '<table class="widefat striped" style="margin-top:.5em"><tbody>';
		foreach ( $ids as $post_id ) {
			$edit    = get_edit_post_link( $post_id );
			$name    = get_the_title( $post_id );
			$changed = TDKMT_Body_Fixer::changed_since( $post_id );
			echo '<tr><td>' . ( $edit ? sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( '' !== $name ? $name : '#' . $post_id ) ) : esc_html( $name ) ) . '</td><td>';
			if ( $changed ) {
				echo esc_html__( 'Changed after the paragraphs were put back', 'tedasuke-import-fixes-for-movable-type' ) . ' ';
			}
			if ( $can || $changed ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
				wp_nonce_field( 'tdkmt_undo_body' );
				echo '<input type="hidden" name="action" value="tdkmt_undo_body" /><input type="hidden" name="tdkmt_post" value="' . esc_attr( (string) $post_id ) . '" />';
				if ( $changed ) {
					echo '<input type="hidden" name="tdkmt_forget" value="1" />';
					submit_button( __( 'Keep as it is and stop listing', 'tedasuke-import-fixes-for-movable-type' ), 'small', 'submit', false );
				} else {
					submit_button( __( 'Put back', 'tedasuke-import-fixes-for-movable-type' ), 'small', 'submit', false );
				}
				echo '</form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * First part of a text for the preview.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function cut( $text ) {
		$text = (string) $text;
		$cut  = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 600 ) : substr( $text, 0, 600 );
		return strlen( $cut ) < strlen( $text ) ? $cut . "\n…" : $cut;
	}

	/**
	 * Tag names as HTML, with the changed ones marked.
	 *
	 * @param string[] $names   Tag names.
	 * @param string[] $changed Names to mark.
	 * @param string   $element "ins" or "del".
	 * @return string Escaped HTML.
	 */
	private static function tag_list( array $names, array $changed, $element ) {
		if ( empty( $names ) ) {
			return '&mdash;';
		}
		$out = array();
		foreach ( $names as $name ) {
			$out[] = in_array( $name, $changed, true ) ? '<' . $element . '>' . esc_html( $name ) . '</' . $element . '>' : esc_html( $name );
		}
		return implode( ', ', $out );
	}

	/**
	 * Redirects tab.
	 */
	private static function render_redirects() {
		$settings = TDKMT_Settings::get();
		echo '<h2>' . esc_html__( 'Send old entry URLs to the new posts', 'tedasuke-import-fixes-for-movable-type' ) . '</h2>';
		echo '<p>' . esc_html__( 'When a visitor or a search engine opens the URL of an entry on the old blog and WordPress has no page there, the visitor is sent to the post with a permanent (301) redirect. The post is found by its slug, year and month. Only requests that would show "not found" are looked at.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
		echo '<p>' . esc_html__( 'This works when the old entry URLs had the form year/month/basename.html (Movable Type\'s usual setting) and the blog is moved to the same domain. URLs with the entry number (such as archives/000123.html) cannot be matched, because the export file has no entry numbers.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tdkmt_save' );
		echo '<input type="hidden" name="action" value="tdkmt_save" /><input type="hidden" name="tdkmt_tab" value="redirects" />';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Redirects', 'tedasuke-import-fixes-for-movable-type' ) . '</th><td>';
		echo '<label><input type="checkbox" name="tdkmt[redirect_enabled]" value="1"' . checked( $settings['redirect_enabled'], 1, false ) . ' /> ' . esc_html__( 'Send old entry URLs to the new posts', 'tedasuke-import-fixes-for-movable-type' ) . '</label>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Basename in the old URLs', 'tedasuke-import-fixes-for-movable-type' ) . '</th><td><fieldset>';
		$styles = array(
			'both'       => __( 'Try both (recommended)', 'tedasuke-import-fixes-for-movable-type' ),
			'hyphen'     => __( 'Underscores were written as hyphens (moving-notice.html)', 'tedasuke-import-fixes-for-movable-type' ),
			'underscore' => __( 'Written as it is (moving_notice.html)', 'tedasuke-import-fixes-for-movable-type' ),
		);
		foreach ( $styles as $value => $label ) {
			printf(
				'<label><input type="radio" name="tdkmt[redirect_style]" value="%s"%s /> %s</label><br />',
				esc_attr( $value ),
				checked( $settings['redirect_style'], $value, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row"><label for="tdkmt-prefix">' . esc_html__( 'Folder of the old blog', 'tedasuke-import-fixes-for-movable-type' ) . '</label></th><td>';
		printf( '<code>/</code><input type="text" id="tdkmt-prefix" name="tdkmt[redirect_prefix]" value="%s" class="regular-text" placeholder="blog" /><code>/2010/05/basename.html</code>', esc_attr( $settings['redirect_prefix'] ) );
		echo '<p class="description">' . esc_html__( 'Leave this empty when the old blog was at the top of the domain.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'File extension', 'tedasuke-import-fixes-for-movable-type' ) . '</th><td>';
		foreach ( TDKMT_Settings::EXTENSIONS as $ext ) {
			printf(
				'<label style="margin-right:1em"><input type="checkbox" name="tdkmt[redirect_ext][]" value="%s"%s /> .%s</label>',
				esc_attr( $ext ),
				checked( in_array( $ext, $settings['redirect_ext'], true ), true, false ),
				esc_html( $ext )
			);
		}
		echo '</td></tr>';
		echo '</tbody></table>';
		submit_button();
		echo '</form>';

		$stats = get_option( TDKMT_Redirects::STATS_OPTION );
		echo '<h3>' . esc_html__( 'Recent redirects', 'tedasuke-import-fixes-for-movable-type' ) . '</h3>';
		if ( ! is_array( $stats ) || empty( $stats['recent'] ) ) {
			echo '<p>' . esc_html__( 'No redirects yet.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
			return;
		}
		/* translators: %d: number of redirects. */
		echo '<p>' . esc_html( sprintf( _n( '%d redirect so far.', '%d redirects so far.', (int) $stats['count'], 'tedasuke-import-fixes-for-movable-type' ), (int) $stats['count'] ) ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time', 'tedasuke-import-fixes-for-movable-type' ) . '</th><th>' . esc_html__( 'Old URL', 'tedasuke-import-fixes-for-movable-type' ) . '</th><th>' . esc_html__( 'Post', 'tedasuke-import-fixes-for-movable-type' ) . '</th></tr></thead><tbody>';
		foreach ( $stats['recent'] as $row ) {
			$link = get_permalink( (int) $row['post_id'] );
			printf(
				'<tr><td>%s</td><td><code>%s</code></td><td>%s</td></tr>',
				esc_html( wp_date( 'Y-m-d H:i', (int) $row['time'] ) ),
				esc_html( $row['path'] ),
				$link ? sprintf( '<a href="%s">%s</a>', esc_url( $link ), esc_html( get_the_title( (int) $row['post_id'] ) ) ) : '&mdash;'
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Images tab.
	 */
	private static function render_images() {
		$settings = TDKMT_Settings::get();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Page number of a read-only list.
		$page = isset( $_GET['scan_page'] ) ? max( 1, absint( $_GET['scan_page'] ) ) : 1;
		$scan = TDKMT_Scanner::scan_page( $page, $settings['old_url'] );

		echo '<h2>' . esc_html__( 'Images left on the old server', 'tedasuke-import-fixes-for-movable-type' ) . '</h2>';
		echo '<p>' . esc_html__( 'The importer copies the text of each entry as it is. Images inserted with Movable Type stay in a wrapper (<form class="mt-enclosure">) and still point at the old server, often at a small copy in assets_c/. When the old server is turned off, these images will no longer be shown. This list only counts them; it does not change any post.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tdkmt_save' );
		echo '<input type="hidden" name="action" value="tdkmt_save" /><input type="hidden" name="tdkmt_tab" value="images" />';
		echo '<p><label for="tdkmt-old-url">' . esc_html__( 'Address of the old blog', 'tedasuke-import-fixes-for-movable-type' ) . '</label><br />';
		printf( '<input type="url" id="tdkmt-old-url" name="tdkmt[old_url]" value="%s" class="regular-text" placeholder="https://blog.example.jp" /> ', esc_attr( $settings['old_url'] ) );
		submit_button( __( 'Save and count', 'tedasuke-import-fixes-for-movable-type' ), 'secondary', 'submit', false );
		echo '</p>';
		if ( '' === $settings['old_url'] && ! empty( $scan['hosts'] ) ) {
			/* translators: %s: addresses found in the posts. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Addresses found in the image wrappers: %s', 'tedasuke-import-fixes-for-movable-type' ), implode( ', ', array_slice( $scan['hosts'], 0, 5 ) ) ) ) . '</p>';
		}
		echo '</form>';

		if ( empty( $scan['rows'] ) ) {
			echo '<p>' . esc_html__( 'Nothing was found on this page of posts.', 'tedasuke-import-fixes-for-movable-type' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th>' . esc_html__( 'Post', 'tedasuke-import-fixes-for-movable-type' ) . '</th>';
			echo '<th>' . esc_html__( 'Image wrappers', 'tedasuke-import-fixes-for-movable-type' ) . '</th>';
			echo '<th>' . esc_html__( 'Images on the old server', 'tedasuke-import-fixes-for-movable-type' ) . '</th>';
			echo '<th>' . esc_html__( 'Links to the old server', 'tedasuke-import-fixes-for-movable-type' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $scan['rows'] as $row ) {
				$edit = get_edit_post_link( $row['id'] );
				printf(
					'<tr><td>%s</td><td>%d</td><td>%d</td><td>%d</td></tr>',
					$edit ? sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( '' !== $row['title'] ? $row['title'] : '#' . $row['id'] ) ) : esc_html( $row['title'] ),
					(int) $row['enclosures'],
					(int) $row['images'],
					(int) $row['links']
				);
			}
			echo '</tbody></table>';
		}

		if ( $scan['pages'] > 1 ) {
			echo '<p>';
			printf(
				/* translators: 1: first post number, 2: last post number, 3: number of posts. */
				esc_html__( 'Posts %1$d to %2$d of %3$d.', 'tedasuke-import-fixes-for-movable-type' ),
				(int) ( ( $page - 1 ) * TDKMT_Scanner::PER_PAGE + 1 ),
				(int) min( $page * TDKMT_Scanner::PER_PAGE, $scan['total'] ),
				(int) $scan['total']
			);
			if ( $page > 1 ) {
				printf( ' <a class="button" href="%s">%s</a>', esc_url( self::url( 'images', array( 'scan_page' => $page - 1 ) ) ), esc_html__( 'Previous', 'tedasuke-import-fixes-for-movable-type' ) );
			}
			if ( $page < $scan['pages'] ) {
				printf( ' <a class="button" href="%s">%s</a>', esc_url( self::url( 'images', array( 'scan_page' => $page + 1 ) ) ), esc_html__( 'Next', 'tedasuke-import-fixes-for-movable-type' ) );
			}
			echo '</p>';
		}
	}
}
