<?php
/**
 * Tools → Redirects, the 404 log tab (SPEC §9 LogScreen, F4, F5).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * The tab and its form handlers (nonce and manage_options; the list on the screen's load, Clear log on admin-post.php). No delete runs here
 * over more than the rows asked for; "Clear log" only schedules LogPruner's steps (F5).
 */
final class LogScreen {

	/**
	 * Script handle.
	 */
	private const HANDLE = 'perfredir-log-screen';

	/**
	 * Hook the handlers and the script.
	 */
	public static function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_post_perfredir_log_clear', array( self::class, 'handle_clear' ) );
		add_action( 'admin_post_perfredir_log_export', array( self::class, 'handle_export' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Whether the request is for the 404 log tab.
	 */
	public static function is_current(): bool {
		return isset( $_GET['tab'] ) && 'log' === $_GET['tab']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Picks a tab.
	}

	/**
	 * Load the progress script on this tab only.
	 *
	 * @param string $hook The admin page's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( 'tools_page_' . RulesScreen::SLUG !== $hook || ! self::is_current() ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/log-screen.js', PERFREDIR_FILE ), array(), PERFREDIR_VERSION, true );
		wp_localize_script(
			self::HANDLE,
			'perfredirLog',
			array(
				'url'   => rest_url( RestApi::NAMESPACE . '/log?per_page=1' ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				/* translators: %s: the number of addresses left. */
				'left'  => __( 'Clearing the log: %s addresses left.', 'performant-redirects' ),
			)
		);
	}

	/**
	 * Stop anyone but an administrator, and check the nonce.
	 */
	private static function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You need to be an administrator to manage redirects.', 'performant-redirects' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( RulesScreen::NONCE, 'perfredir_nonce' );
	}

	/**
	 * Delete, Ignore and bulk Delete. Called from the screen's load hook (RulesScreen::handle_list_action),
	 * not admin-post.php: the list's bulk <select name="action"> would clash with a hidden "action" field.
	 */
	public static function handle_do(): void {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		RulesScreen::finish( self::apply( wp_unslash( $_POST ) ), array( 'tab' => 'log' ) );
	}

	/**
	 * Clear log: schedule the steps and go back.
	 */
	public static function handle_clear(): void {
		self::guard();
		LogPruner::start_clear();
		RulesScreen::finish(
			array(
				'type'    => 'success',
				'message' => __( 'The log is being cleared in small steps.', 'performant-redirects' ),
			),
			array( 'tab' => 'log' )
		);
	}

	/**
	 * Download log (CSV): the same fields as the table, nothing else (SPEC §6.7, F4).
	 */
	public static function handle_export(): void {
		self::guard();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::file_name() . '"' );
		echo self::csv(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV text, not HTML; CsvPorter::line escapes formulas.
		exit;
	}

	/**
	 * The export's file name, dated in the site's time zone.
	 */
	public static function file_name(): string {
		return 'performant-redirects-404-log-' . wp_date( 'Y-m-d' ) . '.csv';
	}

	/**
	 * The log as CSV: at most MAX_ROWS rows, most hits first, then oldest row first; dates in the site's time zone.
	 */
	public static function csv(): string {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our table; fixed columns, one read.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT address, referrer_host, hits, first_seen, last_seen FROM %i ORDER BY hits DESC, id ASC LIMIT %d', $table, NotFoundLog::MAX_ROWS ), ARRAY_A );
		$out  = CsvPorter::line( array( 'address', 'referrer_host', 'hits', 'first_seen', 'last_seen' ) );
		foreach ( $rows as $row ) {
			$out .= CsvPorter::line(
				array(
					(string) $row['address'],
					(string) $row['referrer_host'],
					(string) $row['hits'],
					(string) get_date_from_gmt( (string) $row['first_seen'] ),
					(string) get_date_from_gmt( (string) $row['last_seen'] ),
				)
			);
		}

		return $out;
	}

	/**
	 * The tab and the list's paging, search and sorting, so the form posts back to the same view.
	 *
	 * @return array<string, string>
	 */
	private static function list_args(): array {
		$args = array( 'tab' => 'log' );
		foreach ( array( 'paged', 's', 'orderby', 'order' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only rebuilds the view's address.
				$args[ $key ] = sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		return $args;
	}

	/**
	 * Do what the form asked.
	 *
	 * @param array<string, mixed> $post The form fields.
	 * @return array{type: string, message: string}|null
	 */
	public static function apply( array $post ): ?array {
		$do = isset( $post['perfredir_do'] ) ? explode( ':', (string) $post['perfredir_do'] ) : array();
		if ( 2 === count( $do ) && 'ignore' === $do[0] ) {
			$done = RestApiLog::ignore( absint( $do[1] ) );
			return $done instanceof WP_Error ? self::error( $done ) : array(
				'type'    => 'success',
				/* translators: %s: an address. */
				'message' => sprintf( __( '%s is no longer logged.', 'performant-redirects' ), $done ),
			);
		}
		if ( self::is_bulk( $post, 'redirect' ) ) {
			return self::bulk_redirect( $post );
		}
		if ( 2 === count( $do ) && 'delete' === $do[0] ) {
			$ids = array( absint( $do[1] ) );
		} elseif ( self::is_bulk( $post, 'delete' ) ) {
			$ids = isset( $post['ids'] ) ? array_map( 'absint', (array) $post['ids'] ) : array();
		} else {
			return null;
		}
		$removed = 0;
		foreach ( array_filter( $ids ) as $id ) {
			if ( true === RestApiLog::remove( $id ) ) {
				++$removed;
			}
		}

		return array(
			'type'    => 'success',
			/* translators: %s: the number of addresses deleted. */
			'message' => sprintf( _n( '%s address deleted from the log.', '%s addresses deleted from the log.', $removed, 'performant-redirects' ), number_format_i18n( $removed ) ),
		);
	}

	/**
	 * Whether the list's bulk menu (top or bottom) chose an action.
	 *
	 * @param array<string, mixed> $post   The form fields.
	 * @param string               $action The action.
	 */
	private static function is_bulk( array $post, string $action ): bool {
		return ( isset( $post['action'] ) && $action === $post['action'] ) || ( isset( $post['action2'] ) && $action === $post['action2'] );
	}

	/**
	 * Bulk "Redirect to…": one target for the ticked addresses, each through RuleStore::add and Guard (F1, F3).
	 *
	 * @param array<string, mixed> $post The form fields.
	 * @return array{type: string, message: string}
	 */
	private static function bulk_redirect( array $post ): array {
		$ids    = isset( $post['ids'] ) ? array_slice( array_unique( array_filter( array_map( 'absint', (array) $post['ids'] ) ) ), 0, LogTable::PER_PAGE ) : array();
		$target = isset( $post['bulk_target'] ) ? trim( sanitize_text_field( (string) $post['bulk_target'] ) ) : '';
		$kind   = isset( $post['bulk_kind'] ) ? (int) $post['bulk_kind'] : 301;
		if ( ! $ids ) {
			return array(
				'type'    => 'error',
				'message' => __( 'Choose at least one address.', 'performant-redirects' ),
			);
		}
		if ( 410 === $kind ) {
			$target = '';
		}
		$valid = RuleStore::validate(
			array(
				'source' => '/bulk-check',
				'target' => $target,
				'kind'   => $kind,
			)
		);
		if ( is_wp_error( $valid ) ) {
			return self::error( $valid );
		}
		sort( $ids );
		$saved   = 0;
		$refused = array();
		foreach ( self::log_addresses( $ids ) as $id => $address ) {
			$done = self::redirect_one( $address, $target, $kind );
			if ( true === $done ) {
				RestApiLog::remove( $id );
				++$saved;
				continue;
			}
			$refused[] = $address . ': ' . $done->get_error_message();
			if ( 'perfredir_rule_cap' === $done->get_error_code() ) {
				break;
			}
		}
		/* translators: %s: the number of redirects saved. */
		$message = sprintf( _n( '%s redirect saved.', '%s redirects saved.', $saved, 'performant-redirects' ), number_format_i18n( $saved ) );
		if ( $refused ) {
			$message .= ' ' . __( 'Not saved:', 'performant-redirects' ) . ' ' . implode( ' | ', $refused );
		}

		return array(
			'type'    => $refused ? 'error' : 'success',
			'message' => $message,
		);
	}

	/**
	 * Save one exact rule after the loop and protected-address checks.
	 *
	 * @param string $address The logged address.
	 * @param string $target  The target.
	 * @param int    $kind    The status code.
	 * @return true|WP_Error
	 */
	private static function redirect_one( string $address, string $target, int $kind ) {
		$input = array(
			'source' => $address,
			'target' => $target,
			'kind'   => $kind,
		);
		$check = Guard::check( $input );
		if ( in_array( $check['status'], array( 'protected', 'loop', 'too_long' ), true ) ) {
			return new WP_Error( 'perfredir_refused', $check['message'] );
		}
		$added = RuleStore::add( $input );

		return is_wp_error( $added ) ? $added : true;
	}

	/**
	 * The addresses of log rows, by id ascending.
	 *
	 * @param int[] $ids Row ids.
	 * @return array<int, string>
	 */
	private static function log_addresses( array $ids ): array {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$marks           = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Our table; placeholders only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, address FROM %i WHERE id IN ($marks) ORDER BY id ASC", array_merge( array( $table ), $ids ) ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['address'];
		}

		return $out;
	}

	/**
	 * A WP_Error as a notice.
	 *
	 * @param WP_Error $error The error.
	 * @return array{type: string, message: string}
	 */
	private static function error( WP_Error $error ): array {
		return array(
			'type'    => 'error',
			'message' => $error->get_error_message(),
		);
	}

	/**
	 * The tab.
	 *
	 * @param string[] $errors Missing tables.
	 */
	public static function render( array $errors ): void {
		list( , $table ) = Lifecycle::table_names();
		if ( in_array( $table, $errors, true ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The log table is missing. Deactivate and activate the plugin to create it again.', 'performant-redirects' ) . '</p></div>';
			return;
		}
		$rows = LogPruner::remaining();
		self::render_status( $rows );
		$table = new LogTable();
		$table->prepare_items();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( RulesScreen::SLUG ) . '" /><input type="hidden" name="tab" value="log" />';
		$table->search_box( __( 'Search addresses', 'performant-redirects' ), 'perfredir-log-search' );
		echo '</form><form method="post" action="' . esc_url( RulesScreen::url( self::list_args() ) ) . '">';
		wp_nonce_field( RulesScreen::NONCE, 'perfredir_nonce' );
		self::render_bulk_fields();
		$table->display();
		echo '</form>';
		self::render_clear_button( $rows );
		self::render_export_button( $rows );
		/* translators: %s: the number of days. */
		$privacy = _n( 'The log keeps the address and the linking site only: no IP address, no cookie, no browser details. Kept for %s day.', 'The log keeps the address and the linking site only: no IP address, no cookie, no browser details. Kept for %s days.', (int) NotFoundLog::settings()['retention'], 'performant-redirects' );
		echo '<p class="description">' . esc_html( sprintf( $privacy, number_format_i18n( (int) NotFoundLog::settings()['retention'] ) ) ) . '</p>';
	}

	/**
	 * The target and kind the bulk "Redirect to…" uses.
	 */
	private static function render_bulk_fields(): void {
		echo '<p><label for="perfredir-bulk-target">' . esc_html__( 'Redirect to… target', 'performant-redirects' ) . '</label> ';
		echo '<input type="text" id="perfredir-bulk-target" name="bulk_target" class="regular-text" placeholder="/new-page" /> ';
		echo '<label for="perfredir-bulk-kind" class="screen-reader-text">' . esc_html__( 'Redirect type', 'performant-redirects' ) . '</label><select id="perfredir-bulk-kind" name="bulk_kind">';
		foreach ( RuleStore::KINDS as $kind ) {
			echo '<option value="' . esc_attr( (string) $kind ) . '">' . esc_html( (string) $kind ) . '</option>';
		}
		echo '</select> <span class="description">' . esc_html__( 'Used by the bulk action "Redirect to…" for the addresses you tick (up to one page).', 'performant-redirects' ) . '</span></p>';
	}

	/**
	 * The "Log full" line and the clearing progress.
	 *
	 * @param int $rows Rows in the log.
	 */
	private static function render_status( int $rows ): void {
		if ( LogPruner::is_clearing() ) {
			/* translators: %s: the number of addresses left. */
			$text = sprintf( __( 'Clearing the log: %s addresses left.', 'performant-redirects' ), number_format_i18n( $rows ) );
			echo '<div class="notice notice-info inline"><p id="perfredir-clearing">' . esc_html( $text ) . '</p></div>';
		}
		if ( NotFoundLog::MAX_ROWS <= $rows ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Log full: new addresses are not recorded.', 'performant-redirects' ) . ' ';
			echo '<a href="' . esc_url( RulesScreen::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'performant-redirects' ) . '</a></p></div>';
		}
	}

	/**
	 * Clear log: always there when the log has rows. The script asks first.
	 *
	 * @param int $rows Rows in the log.
	 */
	private static function render_clear_button( int $rows ): void {
		if ( 0 === $rows ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="perfredir_log_clear" />';
		wp_nonce_field( RulesScreen::NONCE, 'perfredir_nonce' );
		submit_button( __( 'Clear log', 'performant-redirects' ), 'secondary', 'submit', false, array( 'data-confirm' => __( 'Delete every address in the log?', 'performant-redirects' ) ) );
		echo '</form>';
	}

	/**
	 * Download log (CSV): only when the log has rows, since a file with only a header helps nobody.
	 *
	 * @param int $rows Rows in the log.
	 */
	private static function render_export_button( int $rows ): void {
		if ( 0 === $rows ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="perfredir_log_export" />';
		wp_nonce_field( RulesScreen::NONCE, 'perfredir_nonce' );
		submit_button( __( 'Download log (CSV)', 'performant-redirects' ), 'secondary', 'submit', false );
		echo '</form>';
	}
}
