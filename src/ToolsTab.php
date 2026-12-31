<?php
/**
 * Tools → Redirects, the Tools tab: export, and the import check (SPEC §9 RulesScreen, F6).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * Export and the no-JS check are admin-post.php handlers (nonce, manage_options). The batched
 * import itself runs from assets/js/import.js against the REST routes.
 */
final class ToolsTab {

	/**
	 * Script handle.
	 */
	private const HANDLE = 'perfredir-import';

	/**
	 * Hook the handlers and the script.
	 */
	public static function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_post_perfredir_export', array( self::class, 'handle_export' ) );
		add_action( 'admin_post_perfredir_check', array( self::class, 'handle_check' ) );
		add_action( 'admin_post_perfredir_check_redirection', array( self::class, 'handle_check_redirection' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Ends the export. Tests replace it so they never reach exit.
	 *
	 * @var callable|null
	 */
	public static $terminator = null;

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
	 * Send the CSV as a download.
	 */
	public static function handle_export(): void {
		self::guard();
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$json = isset( $_REQUEST['format'] ) && 'json' === $_REQUEST['format']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Checked in guard(); compared, not stored.
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: ' . ( $json ? 'application/json' : 'text/csv' ) . '; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( "redirects-{$host}-" . gmdate( 'Y-m-d' ) . ( $json ? '.json' : '.csv' ) ) . '"' );
		}
		echo $json ? CsvPorter::export_json() : CsvPorter::export(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A download, not HTML.
		if ( is_callable( self::$terminator ) ) {
			call_user_func( self::$terminator );
			return;
		}
		exit;
	}

	/**
	 * Without JS: check the file, keep the report for the next load, save nothing.
	 */
	public static function handle_check(): void {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Checked in guard(); a temp file path.
		$path   = isset( $_FILES['file']['tmp_name'] ) && is_string( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : '';
		$result = self::check_file( $path, ! empty( $_POST['replace'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		set_transient( 'perfredir_check_' . get_current_user_id(), $result, 300 );
		RulesScreen::finish( null, array( 'tab' => 'tools' ) );
	}

	/**
	 * Without JS: check Redirection's rules, keep the report for the next load, save nothing.
	 */
	public static function handle_check_redirection(): void {
		self::guard();
		$result = RedirectionImporter::check( ! empty( $_POST['replace'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$report = is_wp_error( $result )
			? array( 'error' => $result->get_error_message() )
			: array(
				'valid'       => count( $result['valid'] ),
				'errors'      => $result['errors'],
				'redirection' => true,
			);
		set_transient( 'perfredir_check_' . get_current_user_id(), $report, 300 );
		RulesScreen::finish( null, array( 'tab' => 'tools' ) );
	}

	/**
	 * The "Import from Redirection" box, only when its table exists.
	 */
	private static function render_redirection_box(): void {
		if ( ! RedirectionImporter::available() ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Import from Redirection', 'performant-redirects' ) . '</h2>';
		echo '<form id="perfredir-import-redirection" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="perfredir_check_redirection" />';
		wp_nonce_field( RulesScreen::NONCE, 'perfredir_nonce' );
		echo '<p>' . esc_html__( "Reads the Redirection plugin's rules and changes nothing there. Nothing is saved until you import.", 'performant-redirects' ) . '</p>';
		echo '<p><label><input type="checkbox" name="replace" value="1" /> ' . esc_html__( 'Replace rules with the same source', 'performant-redirects' ) . '</label></p>';
		submit_button( __( "Check Redirection's rules", 'performant-redirects' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * The report for a file.
	 *
	 * @param string $path    The uploaded file.
	 * @param bool   $replace Whether the same source replaces the rule.
	 * @return array{error?: string, valid?: int, errors?: array<int, array<string, mixed>>}
	 */
	public static function check_file( string $path, bool $replace ): array {
		if ( '' === $path || ! is_readable( $path ) ) {
			return array( 'error' => __( 'Choose a CSV or JSON file to check.', 'performant-redirects' ) );
		}
		if ( filesize( $path ) > CsvPorter::MAX_BYTES ) {
			return array( 'error' => __( 'That file is over 2 MB. Split it into smaller files.', 'performant-redirects' ) );
		}
		$result = CsvPorter::check( (string) file_get_contents( $path ), $replace ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- An uploaded temp file.
		if ( is_wp_error( $result ) ) {
			return array( 'error' => $result->get_error_message() );
		}

		return array(
			'valid'  => count( $result['valid'] ),
			'errors' => $result['errors'],
		);
	}

	/**
	 * Load the import script on this tab only.
	 *
	 * @param string $hook The admin page's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( 'tools_page_' . RulesScreen::SLUG !== $hook || 'tools' !== RulesScreen::current_tab() ) {
			return;
		}
		// wp-i18n gives the script _n() for the singular and plural counts; its strings ship as JSON.
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/import.js', PERFREDIR_FILE ), array( 'wp-i18n' ), PERFREDIR_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'performant-redirects' );
		wp_localize_script(
			self::HANDLE,
			'perfredirImport',
			array(
				'base'  => rest_url( RestApi::NAMESPACE . '/import' ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'text'  => array(
					/* translators: 1: rows done, 2: rows in all. */
					'progress'      => __( 'Imported %1$s of %2$s', 'performant-redirects' ),
					/* translators: 1: imported, 2: skipped. */
					'done'          => __( 'Done. Imported: %1$s. Skipped: %2$s.', 'performant-redirects' ),
					'cancelButton'  => __( 'Cancel', 'performant-redirects' ),
					'cancel'        => __( 'Import cancelled.', 'performant-redirects' ),
					'failed'        => __( 'The import stopped. Check the file again.', 'performant-redirects' ),
					'noRedirection' => __( 'No redirects to import from Redirection.', 'performant-redirects' ),
					'line'          => __( 'Line', 'performant-redirects' ),
					'reason'        => __( 'Reason', 'performant-redirects' ),
				),
			)
		);
	}

	/**
	 * The tab.
	 */
	public static function render(): void {
		echo '<h2>' . esc_html__( 'Export', 'performant-redirects' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="perfredir_export" />';
		wp_nonce_field( RulesScreen::NONCE, 'perfredir_nonce' );
		echo '<p><label for="perfredir-format">' . esc_html__( 'Format', 'performant-redirects' ) . '</label> <select id="perfredir-format" name="format"><option value="csv">CSV</option><option value="json">JSON</option></select></p>';
		submit_button( __( 'Export redirects', 'performant-redirects' ), 'secondary', 'submit', false );
		echo '</form><h2>' . esc_html__( 'Import', 'performant-redirects' ) . '</h2>';
		echo '<form id="perfredir-import" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="perfredir_check" />';
		wp_nonce_field( RulesScreen::NONCE, 'perfredir_nonce' );
		echo '<p><label for="perfredir-file">' . esc_html__( 'CSV or JSON file', 'performant-redirects' ) . '</label> <input id="perfredir-file" type="file" name="file" accept=".csv,.json,text/csv,application/json" required /></p>';
		echo '<p><label><input type="checkbox" name="replace" value="1" /> ' . esc_html__( 'Replace rules with the same source', 'performant-redirects' ) . '</label></p>';
		submit_button( __( 'Check file', 'performant-redirects' ), 'secondary', 'submit', false );
		echo '</form>';
		self::render_redirection_box();
		echo '<div id="perfredir-report" aria-live="polite">';
		self::render_report();
		echo '</div><p class="description">' . wp_kses( __( 'The import button needs JavaScript. Without it, use <code>wp performant-redirects import</code>.', 'performant-redirects' ), array( 'code' => array() ) ) . '</p>';
	}

	/**
	 * The report kept by handle_check().
	 */
	private static function render_report(): void {
		$key    = 'perfredir_check_' . get_current_user_id();
		$report = get_transient( $key );
		if ( ! is_array( $report ) ) {
			return;
		}
		delete_transient( $key );
		if ( isset( $report['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $report['error'] ) . '</p></div>';
			return;
		}
		if ( ! empty( $report['redirection'] ) && 0 === (int) $report['valid'] ) {
			echo '<p>' . esc_html__( 'No redirects to import from Redirection.', 'performant-redirects' ) . '</p>';
		} else {
			/* translators: %s: number of rows. */
			echo '<p>' . esc_html( sprintf( _n( '%s row can be imported.', '%s rows can be imported.', (int) $report['valid'], 'performant-redirects' ), number_format_i18n( (int) $report['valid'] ) ) ) . '</p>';
		}
		if ( array() === $report['errors'] ) {
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Line', 'performant-redirects' ) . '</th><th>' . esc_html__( 'Reason', 'performant-redirects' ) . '</th></tr></thead><tbody>';
		foreach ( $report['errors'] as $row ) {
			echo '<tr><td>' . esc_html( (string) ( $row['label'] ?? $row['line'] ) ) . '</td><td>' . esc_html( $row['reason'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
