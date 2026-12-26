<?php
/**
 * Tables, schema version, deactivation and per-site tables on multisite.
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Site;

/**
 * Creates and verifies the two tables (SPEC §9 Data, §14). Nothing here runs on a front-end page load.
 */
final class Lifecycle {

	/**
	 * The schema version of this code. Raise it, and add a step to install_site(), when a table changes.
	 */
	public const DB_VERSION = '1';

	/**
	 * Option holding the installed schema version (autoload no).
	 */
	public const VERSION_OPTION = 'perfredir_db_version';

	/**
	 * The daily prune event; the LogPruner schedules it.
	 */
	public const PRUNE_HOOK = 'perfredir_prune';

	/**
	 * Options this plugin keeps on a site (SPEC §9 Data).
	 */
	private const OPTIONS = array( self::VERSION_OPTION, 'perfredir_settings', 'perfredir_log_rows' );

	/**
	 * Scheduled events this plugin uses: the daily prune and the "Clear log" steps.
	 */
	private const EVENT_HOOKS = array( self::PRUNE_HOOK, LogPruner::CLEAR_HOOK );

	/**
	 * Hook the admin-only upgrade check and the multisite site events.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade_on_our_screen' ) );
		if ( is_admin() ) {
			add_filter( 'debug_information', array( self::class, 'debug_information' ) );
		}
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 900 );
		add_action( 'wp_uninitialize_site', array( self::class, 'uninitialize_site' ), 900 );
	}

	/**
	 * Plugin activation: create the tables here, or on every site for a network activation.
	 *
	 * @param bool $network_wide Whether it is a network activation.
	 */
	public static function activate( $network_wide = false ): void {
		self::for_each_site( $network_wide, array( self::class, 'install_site' ) );
	}

	/**
	 * Plugin deactivation: stop the prune event, keep all data.
	 *
	 * @param bool $network_wide Whether it is a network deactivation.
	 */
	public static function deactivate( $network_wide = false ): void {
		self::for_each_site(
			$network_wide,
			static function (): void {
				wp_clear_scheduled_hook( self::PRUNE_HOOK );
			}
		);
	}

	/**
	 * The admin_init callback: check the schema version on our own screen only, so every other admin
	 * screen gets +0 queries (SPEC §10; the version option is not autoloaded, so reading it costs one).
	 */
	public static function maybe_upgrade_on_our_screen(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only compared with our screen's slug; nothing changes because of it.
		if ( RulesScreen::SLUG === $page ) {
			self::maybe_upgrade();
		}
	}

	/**
	 * Run the migrations when the stored version is lower than the code's. Admin only.
	 */
	public static function maybe_upgrade(): void {
		if ( version_compare( (string) get_option( self::VERSION_OPTION, '0' ), self::DB_VERSION, '<' ) ) {
			self::install_site();
		}
	}

	/**
	 * Create or update this site's tables (idempotent) and record the version when both exist.
	 */
	public static function install_site(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( self::schemas() as $sql ) {
			dbDelta( $sql );
		}

		if ( array() === self::table_errors() ) {
			update_option( self::VERSION_OPTION, self::DB_VERSION, false );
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
		wp_prime_option_caches( array( self::VERSION_OPTION, 'perfredir_settings', 'perfredir_log_rows' ) );
		$missing  = self::table_errors();
		$settings = NotFoundLog::settings();
		$saved    = get_option( 'perfredir_settings', array() );
		$keep     = is_array( $saved ) && ! empty( $saved['keep_data'] );
		$off      = defined( 'PERFORMANT_REDIRECTS_DISABLE' ) && PERFORMANT_REDIRECTS_DISABLE;
		$rows     = (int) get_option( 'perfredir_log_rows', 0 );
		$full     = NotFoundLog::MAX_ROWS <= $rows;
		$next     = wp_next_scheduled( self::PRUNE_HOOK );
		$others   = Companions::others();
		$yes_no   = static function ( bool $flag ): string {
			return $flag ? __( 'Yes', 'performant-redirects' ) : __( 'No', 'performant-redirects' );
		};

		// phpcs:disable Generic.Formatting.MultipleStatementAlignment, WordPress.Arrays.MultipleStatementAlignment -- A long label => value list.
		$out = array(
			__( 'Plugin version', 'performant-redirects' ) => PERFREDIR_VERSION,
			__( 'Schema version', 'performant-redirects' ) => (string) get_option( self::VERSION_OPTION, '0' ),
			/* translators: %s: table names. */
			__( 'Tables', 'performant-redirects' )         => array() === $missing ? __( 'OK', 'performant-redirects' ) : sprintf( __( 'Missing: %s', 'performant-redirects' ), implode( ', ', $missing ) ),
			__( 'Switched off by wp-config.php', 'performant-redirects' ) => $yes_no( $off ),
		);
		$out = array_merge( $out, self::rule_fields( $missing ) );
		/* translators: 1: rows in the log, 2: most rows. */
		$out[ __( '404 log', 'performant-redirects' ) ]         = sprintf( __( '%1$s of %2$s', 'performant-redirects' ), number_format_i18n( $rows ), number_format_i18n( NotFoundLog::MAX_ROWS ) );
		$out[ __( 'Log full', 'performant-redirects' ) ]        = $yes_no( $full );
		$out[ __( 'Keep log for (days)', 'performant-redirects' ) ] = (string) (int) $settings['retention'];
		$out[ __( 'Ignore list items', 'performant-redirects' ) ]   = (string) ( count( (array) $settings['ignored_extensions'] ) + count( (array) $settings['ignored_paths'] ) );
		$out[ __( 'Next prune run (UTC)', 'performant-redirects' ) ] = $next ? gmdate( 'Y-m-d H:i', $next ) : __( 'Not scheduled', 'performant-redirects' );
		$out[ __( 'Clear in progress', 'performant-redirects' ) ]    = $yes_no( LogPruner::is_clearing() );
		$out[ __( 'Other redirect modules', 'performant-redirects' ) ] = array() === $others ? __( 'None detected', 'performant-redirects' ) : implode( ', ', $others );
		$out[ __( 'Keep data on uninstall', 'performant-redirects' ) ] = $yes_no( $keep );

		// phpcs:enable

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
		$out[ __( 'Problems', 'performant-redirects' ) ] = array() === $problems ? __( 'None', 'performant-redirects' ) : implode( ' ', $problems );

		return $out;
	}

	/**
	 * The rule counts: total, by kind, by match, and in a chain. Skipped when a table is missing.
	 *
	 * @param string[] $missing Missing tables.
	 * @return array<string, string>
	 */
	private static function rule_fields( array $missing ): array {
		global $wpdb;

		list( $table ) = self::table_names();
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

	/**
	 * Tables that should exist on this site and don't. For our screen to show; never a fatal or a notice elsewhere.
	 *
	 * @return string[] Table names.
	 */
	public static function table_errors(): array {
		global $wpdb;

		$missing = array();
		foreach ( self::table_names() as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A schema check, run on our screens and at install only.
			if ( $found !== $table ) {
				$missing[] = $table;
			}
		}
		return $missing;
	}

	/**
	 * A new site on a network that has the plugin network-active gets its tables.
	 *
	 * @param WP_Site $new_site The new site.
	 */
	public static function initialize_site( $new_site ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! is_plugin_active_for_network( plugin_basename( PERFREDIR_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $new_site->blog_id );
		self::install_site();
		restore_current_blog();
	}

	/**
	 * A deleted site loses its two tables. Its options went with its options table, which WordPress drops first.
	 *
	 * @param WP_Site $old_site The site being deleted.
	 */
	public static function uninitialize_site( $old_site ): void {
		switch_to_blog( (int) $old_site->blog_id );
		self::drop_tables();
		restore_current_blog();
	}

	/**
	 * Plugin uninstall (uninstall.php), on every site of a network, 100 sites at a time (SPEC §14).
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 100,
					'offset' => $offset,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::uninstall_site();
				restore_current_blog();
			}
			$offset   += 100;
			$full_page = 100 === count( $site_ids );
		} while ( $full_page );
	}

	/**
	 * This site's events always go; its tables, options and transients too unless the owner ticked "keep data".
	 */
	public static function uninstall_site(): void {
		foreach ( self::EVENT_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		$settings = get_option( 'perfredir_settings' );
		if ( is_array( $settings ) && ! empty( $settings['keep_data'] ) ) {
			return;
		}
		self::remove_site_data();
	}

	/**
	 * Drop this site's two tables and delete its options and transients.
	 */
	private static function remove_site_data(): void {
		global $wpdb;

		self::drop_tables();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		// Transient names carry a token or a user ID, so they are found by prefix. With an object cache they expire on their own.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Once, at uninstall.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_perfredir_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_perfredir_' ) . '%'
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Drop this site's two tables.
	 */
	private static function drop_tables(): void {
		global $wpdb;

		foreach ( self::table_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table names, at uninstall or site deletion.
		}
	}

	/**
	 * The two table names for the current site.
	 *
	 * @return string[]
	 */
	public static function table_names(): array {
		global $wpdb;
		return array( $wpdb->prefix . 'perfredir_rules', $wpdb->prefix . 'perfredir_log' );
	}

	/**
	 * The CREATE TABLE statements for the current site, in the shape dbDelta needs.
	 *
	 * @return string[]
	 */
	private static function schemas(): array {
		global $wpdb;

		$charset             = $wpdb->get_charset_collate();
		list( $rules, $log ) = self::table_names();

		return array(
			"CREATE TABLE {$rules} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  lookup_key char(40) NOT NULL,
  source varchar(1000) NOT NULL,
  `match` varchar(8) NOT NULL,
  target varchar(2000) NOT NULL,
  kind smallint(5) unsigned NOT NULL,
  created datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY lookup_key (lookup_key)
) {$charset};",
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  address_key char(40) NOT NULL,
  address varchar(255) NOT NULL,
  referrer_host varchar(191) NULL,
  hits int(10) unsigned NOT NULL,
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY address_key (address_key),
  KEY last_seen (last_seen),
  KEY hits (hits)
) {$charset};",
		);
	}

	/**
	 * Run a callback on this site, or on every site for a network-wide action.
	 *
	 * @param bool     $network_wide Whether to visit every site.
	 * @param callable $callback     What to run on each site.
	 */
	private static function for_each_site( $network_wide, callable $callback ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			$callback();
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) { // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_number -- Every site, once, at activation.
			switch_to_blog( (int) $site_id );
			$callback();
			restore_current_blog();
		}
	}
}
