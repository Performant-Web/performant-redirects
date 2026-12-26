<?php
/**
 * Tools → Redirects, the Settings tab (SPEC §9 RulesScreen, F5, §14).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * One form, one handler (admin-post.php, nonce and manage_options). Stored in `perfredir_settings`, autoload no.
 */
final class SettingsTab {

	/**
	 * Days the log may be kept.
	 */
	public const RETENTIONS = array( 7, 30, 90 );

	/**
	 * Most lines in the ignore list, and most characters in one.
	 */
	private const MAX_LINES = 200;
	private const MAX_CHARS = 255;

	/**
	 * Hook the handler.
	 */
	public static function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_post_perfredir_save_settings', array( self::class, 'handle' ) );
	}

	/**
	 * Save and go back.
	 */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You need to be an administrator to manage redirects.', 'performant-redirects' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( RulesScreen::NONCE, 'perfredir_nonce' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked just above.
		self::save( wp_unslash( $_POST ) );
		RulesScreen::finish(
			array(
				'type'    => 'success',
				'message' => __( 'Settings saved.', 'performant-redirects' ),
			),
			array( 'tab' => 'settings' )
		);
	}

	/**
	 * Validate and store the form.
	 *
	 * @param array<string, mixed> $post The form fields.
	 */
	public static function save( array $post ): void {
		$days = isset( $post['retention'] ) ? absint( $post['retention'] ) : 30;
		$list = self::parse_list( isset( $post['ignored'] ) ? (string) $post['ignored'] : '' );
		$old  = get_option( 'perfredir_settings', array() );
		$new  = is_array( $old ) ? $old : array();

		$new['retention']          = in_array( $days, self::RETENTIONS, true ) ? $days : 30;
		$new['ignored_extensions'] = $list['extensions'];
		$new['ignored_paths']      = $list['paths'];
		$new['keep_data']          = ! empty( $post['keep_data'] );
		$new['redirect_on_change'] = ! empty( $post['redirect_on_change'] );
		$new['count_hits']         = ! empty( $post['count_hits'] );
		update_option( 'perfredir_settings', $new, false );
	}

	/**
	 * Split the textarea into extensions (".jpg") and paths ("/favicon.ico", "/x*").
	 *
	 * @param string $text One item per line.
	 * @return array{extensions: string[], paths: string[]}
	 */
	private static function parse_list( string $text ): array {
		$out   = array(
			'extensions' => array(),
			'paths'      => array(),
		);
		$lines = array_slice( array_map( 'strval', (array) preg_split( '/\R/', $text ) ), 0, self::MAX_LINES );
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line || strlen( $line ) > self::MAX_CHARS ) {
				continue;
			}
			if ( '.' === $line[0] && false === strpos( $line, '/' ) ) {
				$out['extensions'][] = strtolower( ltrim( $line, '.' ) );
				continue;
			}
			$star = '*' === substr( $line, -1 );
			$head = $star ? substr( $line, 0, -1 ) : $line;
			$path = Normalizer::path( $head );
			if ( '' === $path ) {
				continue;
			}
			// A prefix such as "/tmp/*" keeps its slash: the normal form drops it, and "/tmp*" would match "/tmpfoo" too.
			$slash = $star && '/' !== $path && '/' === substr( $head, -1 ) ? '/' : '';

			$out['paths'][] = $star ? $path . $slash . '*' : $path;
		}
		$out['extensions'] = array_values( array_unique( array_filter( $out['extensions'] ) ) );
		$out['paths']      = array_values( array_unique( $out['paths'] ) );

		return $out;
	}

	/**
	 * The tab.
	 */
	public static function render(): void {
		$settings = NotFoundLog::settings();
		$lines    = array_merge(
			array_map(
				static function ( $ext ) {
					return '.' . $ext;
				},
				(array) $settings['ignored_extensions']
			),
			(array) $settings['ignored_paths']
		);
		$saved    = get_option( 'perfredir_settings', array() );
		$keep     = is_array( $saved ) && ! empty( $saved['keep_data'] );
		$watch    = is_array( $saved ) && ! empty( $saved['redirect_on_change'] );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="perfredir_save_settings" />';
		wp_nonce_field( RulesScreen::NONCE, 'perfredir_nonce' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th><label for="perfredir-retention">' . esc_html__( 'Keep log for', 'performant-redirects' ) . '</label></th><td><select id="perfredir-retention" name="retention">';
		foreach ( self::RETENTIONS as $days ) {
			/* translators: %d: number of days. */
			echo '<option value="' . esc_attr( (string) $days ) . '"' . selected( (int) $settings['retention'], $days, false ) . '>' . esc_html( sprintf( _n( '%d day', '%d days', $days, 'performant-redirects' ), $days ) ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Maximum addresses logged: 2,000', 'performant-redirects' ) . '</p></td></tr>';
		echo '<tr><th><label for="perfredir-ignored">' . esc_html__( "Don't log these", 'performant-redirects' ) . '</label></th><td><textarea id="perfredir-ignored" name="ignored" rows="8" class="large-text code">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One per line: an extension like .jpg, a path like /favicon.ico, or a path ending in *. Empty means nothing is ignored.', 'performant-redirects' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Changed addresses', 'performant-redirects' ) . '</th><td><label><input type="checkbox" name="redirect_on_change" value="1"' . checked( $watch, true, false ) . ' /> ' . esc_html__( 'When a published post or page changes its address, add a redirect from the old address', 'performant-redirects' ) . '</label></td></tr>';
		echo '<tr><th>' . esc_html__( 'Hit counts', 'performant-redirects' ) . '</th><td><label><input type="checkbox" name="count_hits" value="1"' . checked( HitCounter::is_on(), true, false ) . ' /> ' . esc_html__( 'Count how often each rule is used', 'performant-redirects' ) . '</label></td></tr>';
		echo '<tr><th>' . esc_html__( 'When the plugin is deleted', 'performant-redirects' ) . '</th><td><label><input type="checkbox" name="keep_data" value="1"' . checked( $keep, true, false ) . ' /> ' . esc_html__( 'Keep redirects and the log when the plugin is deleted', 'performant-redirects' ) . '</label></td></tr>';
		echo '</table>';
		submit_button( __( 'Save settings', 'performant-redirects' ) );
		echo '</form>';
		self::render_diagnostics();
	}

	/**
	 * The diagnostics as plain text: our section of Site Health → Info, plus one line for the environment.
	 */
	public static function diagnostics_text(): string {
		global $wpdb;

		$lines = array();
		foreach ( Diagnostics::diagnostics() as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		$server  = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$lines[] = sprintf( 'WordPress %s, PHP %s, database %s, web server %s', get_bloginfo( 'version' ), PHP_VERSION, $wpdb->db_version(), '' === $server ? 'unknown' : $server );
		$parts   = wp_parse_url( home_url() );
		$lines[] = 'Site: ' . ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' );

		return implode( "\n", $lines );
	}

	/**
	 * The "Copy diagnostics" box. The text is selected on focus, so it works without JavaScript.
	 */
	private static function render_diagnostics(): void {
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-redirects' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste this into a support request. It holds versions, counts and settings, never your addresses.', 'performant-redirects' ) . '</p>';
		echo '<p><label for="perfredir-diagnostics" class="screen-reader-text">' . esc_html__( 'Diagnostics', 'performant-redirects' ) . '</label>';
		echo '<textarea id="perfredir-diagnostics" readonly rows="14" class="large-text code" onfocus="this.select()">' . esc_textarea( self::diagnostics_text() ) . '</textarea></p>';
		echo '<p><button type="button" class="button" id="perfredir-copy">' . esc_html__( 'Copy', 'performant-redirects' ) . '</button> <span id="perfredir-copied" aria-live="polite"></span></p>';
		$done = wp_json_encode( __( 'Copied.', 'performant-redirects' ) );
		echo '<script>document.getElementById("perfredir-copy").addEventListener("click",function(){var t=document.getElementById("perfredir-diagnostics");t.select();if(navigator.clipboard){navigator.clipboard.writeText(t.value);}else{document.execCommand("copy");}document.getElementById("perfredir-copied").textContent=' . $done . ';});</script>'; // phpcs:ignore WordPress.Security.EscapeOutput -- A JSON-encoded string.
	}
}
