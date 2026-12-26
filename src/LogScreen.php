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
		if ( 2 === count( $do ) && 'delete' === $do[0] ) {
			$ids = array( absint( $do[1] ) );
		} elseif ( ( isset( $post['action'] ) && 'delete' === $post['action'] ) || ( isset( $post['action2'] ) && 'delete' === $post['action2'] ) ) {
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
		$table->display();
		echo '</form>';
		self::render_clear_button( $rows );
		/* translators: %s: the number of days. */
		$privacy = _n( 'The log keeps the address and the linking site only: no IP address, no cookie, no browser details. Kept for %s day.', 'The log keeps the address and the linking site only: no IP address, no cookie, no browser details. Kept for %s days.', (int) NotFoundLog::settings()['retention'], 'performant-redirects' );
		echo '<p class="description">' . esc_html( sprintf( $privacy, number_format_i18n( (int) NotFoundLog::settings()['retention'] ) ) ) . '</p>';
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
}
