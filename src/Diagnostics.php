<?php
/**
 * Copy diagnostics: our section of Site Health → Info, and the text in the Settings tab box (CORE C8).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * Builds the label => value lines for the diagnostics. Counts and states only; never an address.
 */
final class Diagnostics {

	/**
	 * Hook the Site Health section. Admin only, so a front-end request adds nothing (SPEC §6).
	 */
	public static function register(): void {
		if ( is_admin() ) {
			add_filter( 'debug_information', array( self::class, 'debug_information' ) );
		}
	}

	/**
	 * Site Health → Info: our section (CORE C8). Counts and states only; nothing personal.
	 *
	 * @param array<string, mixed> $info The Info sections.
	 * @return array<string, mixed>
	 */
	public static function debug_information( $info ): array {
		$info   = (array) $info;
		$fields = array();
		foreach ( self::diagnostics() as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label'   => $label,
				'value'   => $value,
				'private' => false,
			);
		}
		$info['performant-redirects'] = array(
			'label'  => __( 'Performant Redirects', 'performant-redirects' ),
			'fields' => $fields,
		);

		return $info;
	}

	/**
	 * Label => value for the diagnostics block. Computed when asked, at most 5 queries.
	 *
	 * @return array<string, string>
	 */
	public static function diagnostics(): array {
		wp_prime_option_caches( array( Lifecycle::VERSION_OPTION, 'perfredir_settings', 'perfredir_log_rows' ) );
		$missing = Lifecycle::table_errors();
		$off     = defined( 'PERFORMANT_REDIRECTS_DISABLE' ) && PERFORMANT_REDIRECTS_DISABLE;
		$rows    = (int) get_option( 'perfredir_log_rows', 0 );
		$full    = NotFoundLog::MAX_ROWS <= $rows;

		$out = array_merge(
			self::version_fields( $missing, $off ),
			self::rule_fields( $missing ),
			self::log_fields( $rows, $full )
		);
		$out[ __( 'Problems', 'performant-redirects' ) ] = self::problems( $missing, $off, $full );

		return $out;
	}

	/**
	 * Versions, the tables and the kill switch.
	 *
	 * @param string[] $missing Missing tables.
	 * @param bool     $off     Whether wp-config.php switches the rules off.
	 * @return array<string, string>
	 */
	private static function version_fields( array $missing, bool $off ): array {
		// phpcs:disable Generic.Formatting.MultipleStatementAlignment, WordPress.Arrays.MultipleStatementAlignment -- A long label => value list.
		return array(
			__( 'Plugin version', 'performant-redirects' )                => PERFREDIR_VERSION,
			__( 'Schema version', 'performant-redirects' )                => (string) get_option( Lifecycle::VERSION_OPTION, '0' ),
			/* translators: %s: table names. */
			__( 'Tables', 'performant-redirects' )                        => array() === $missing ? __( 'OK', 'performant-redirects' ) : sprintf( __( 'Missing: %s', 'performant-redirects' ), implode( ', ', $missing ) ),
			__( 'Switched off by wp-config.php', 'performant-redirects' ) => self::yes_no( $off ),
		);
		// phpcs:enable
	}

	/**
	 * The log, the settings that shape it, the prune schedule and the uninstall choice.
	 *
	 * @param int  $rows Rows in the 404 log.
	 * @param bool $full Whether the log has reached its row cap.
	 * @return array<string, string>
	 */
	private static function log_fields( int $rows, bool $full ): array {
		$settings = NotFoundLog::settings();
		$saved    = get_option( 'perfredir_settings', array() );
		$keep     = is_array( $saved ) && ! empty( $saved['keep_data'] );
		$next     = wp_next_scheduled( Lifecycle::PRUNE_HOOK );
		$others   = Companions::others();

		// phpcs:disable Generic.Formatting.MultipleStatementAlignment, WordPress.Arrays.MultipleStatementAlignment -- A long label => value list.
		return array(
			/* translators: 1: rows in the log, 2: most rows. */
			__( '404 log', 'performant-redirects' )                      => sprintf( __( '%1$s of %2$s', 'performant-redirects' ), number_format_i18n( $rows ), number_format_i18n( NotFoundLog::MAX_ROWS ) ),
			__( 'Log full', 'performant-redirects' )                     => self::yes_no( $full ),
			__( 'Keep log for (days)', 'performant-redirects' )          => (string) (int) $settings['retention'],
			__( 'Ignore list items', 'performant-redirects' )            => (string) ( count( (array) $settings['ignored_extensions'] ) + count( (array) $settings['ignored_paths'] ) ),
			__( 'Next prune run (UTC)', 'performant-redirects' )         => $next ? gmdate( 'Y-m-d H:i', $next ) : __( 'Not scheduled', 'performant-redirects' ),
			__( 'Clear in progress', 'performant-redirects' )            => self::yes_no( LogPruner::is_clearing() ),
			__( 'Other redirect modules', 'performant-redirects' )       => array() === $others ? __( 'None detected', 'performant-redirects' ) : implode( ', ', $others ),
			__( 'Keep data on uninstall', 'performant-redirects' )       => self::yes_no( $keep ),
			__( 'Hit counting', 'performant-redirects' )                 => HitCounter::is_on() ? __( 'On', 'performant-redirects' ) : __( 'Off', 'performant-redirects' ),
		);
		// phpcs:enable
	}

	/**
	 * The one-line verdict: what needs the owner's attention, or "None".
	 *
	 * @param string[] $missing Missing tables.
	 * @param bool     $off     Whether wp-config.php switches the rules off.
	 * @param bool     $full    Whether the log has reached its row cap.
	 * @return string
	 */
	private static function problems( array $missing, bool $off, bool $full ): string {
		$problems = array();
		if ( $off ) {
			$problems[] = __( 'All rules are switched off by wp-config.php. Remove PERFORMANT_REDIRECTS_DISABLE to turn them on.', 'performant-redirects' );
		}
		if ( array() !== $missing ) {
			$problems[] = __( 'A table is missing. Deactivate and activate the plugin to create it again.', 'performant-redirects' );
		}
		if ( $full ) {
			$problems[] = __( 'Log full: new addresses are not recorded.', 'performant-redirects' );
		}

		return array() === $problems ? __( 'None', 'performant-redirects' ) : implode( ' ', $problems );
	}

	/**
	 * The translated Yes or No for a flag.
	 *
	 * @param bool $flag The flag.
	 * @return string
	 */
	private static function yes_no( bool $flag ): string {
		return $flag ? __( 'Yes', 'performant-redirects' ) : __( 'No', 'performant-redirects' );
	}

	/**
	 * The rule counts: total, by kind, by match, and in a chain. Skipped when a table is missing.
	 *
	 * @param string[] $missing Missing tables.
	 * @return array<string, string>
	 */
	private static function rule_fields( array $missing ): array {
		global $wpdb;

		list( $table ) = Lifecycle::table_names();
		$kinds         = array_fill_keys( RuleStore::KINDS, 0 );
		$matches       = array(
			'exact'    => 0,
			'wildcard' => 0,
		);
		$chains        = 0;
		if ( ! in_array( $table, $missing, true ) ) {
			$rows = $wpdb->get_results( "SELECT kind, `match`, COUNT(*) AS n FROM {$table} GROUP BY kind, `match`", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table, on the Info and Settings screens only.
			foreach ( (array) $rows as $row ) {
				$kinds[ (int) $row['kind'] ]       = ( $kinds[ (int) $row['kind'] ] ?? 0 ) + (int) $row['n'];
				$matches[ (string) $row['match'] ] = ( $matches[ (string) $row['match'] ] ?? 0 ) + (int) $row['n'];
			}
			$chains = array_sum( $matches ) > 0 ? count( Guard::chains( true ) ) : 0;
		}
		$by_kind = array();
		foreach ( $kinds as $kind => $n ) {
			$by_kind[] = $kind . ': ' . $n;
		}
		$by_match = array();
		foreach ( $matches as $name => $n ) {
			$by_match[] = $name . ': ' . $n;
		}

		// phpcs:disable WordPress.Arrays.MultipleStatementAlignment -- Labels of different length.
		return array(
			__( 'Rules', 'performant-redirects' )            => sprintf( '%d of %d', array_sum( $matches ), RuleStore::MAX_RULES ),
			__( 'Rules by kind', 'performant-redirects' )    => implode( ', ', $by_kind ),
			__( 'Rules by match', 'performant-redirects' )   => implode( ', ', $by_match ),
			__( 'Rules in a chain', 'performant-redirects' ) => (string) $chains,
		);
		// phpcs:enable
	}
}
