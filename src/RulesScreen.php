<?php
/**
 * Tools → Redirects, the Rules tab (SPEC §9 RulesScreen, CORE C3).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * The menu, the page and the form handlers. Nothing here runs outside wp-admin.
 */
final class RulesScreen {

	/**
	 * The page slug.
	 */
	public const SLUG = 'performant-redirects';

	/**
	 * The nonce action for every change made on this screen.
	 */
	public const NONCE = 'perfredir_rules';

	/**
	 * Hook the menu and the handlers.
	 */
	public static function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_perfredir_save_rule', array( self::class, 'handle_save' ) );
		add_action( 'admin_post_perfredir_dismiss_skipped', array( self::class, 'handle_dismiss_skipped' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Load the Reset counts progress script on the Rules tab.
	 *
	 * @param string $hook The admin page's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( 'tools_page_' . self::SLUG !== $hook || 'rules' !== self::current_tab() ) {
			return;
		}
		wp_enqueue_script( 'perfredir-rules-screen', plugins_url( 'assets/js/rules-screen.js', PERFREDIR_FILE ), array(), PERFREDIR_VERSION, true );
		wp_localize_script(
			'perfredir-rules-screen',
			'perfredirRules',
			array(
				'url'     => rest_url( RestApi::NAMESPACE . '/rules/hits/reset' ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'confirm' => __( 'Reset the counts of all your redirects, not only the ticked ones? This cannot be undone.', 'performant-redirects' ),
				/* translators: %s: the number of redirects reset so far. */
				'working' => __( 'Resetting counts: %s redirects done.', 'performant-redirects' ),
				'done'    => __( 'Counts reset.', 'performant-redirects' ),
				'failed'  => __( 'The counts could not be reset.', 'performant-redirects' ),
			)
		);
	}

	/**
	 * Add Tools → Redirects.
	 */
	public static function menu(): void {
		$hook = add_management_page( __( 'Redirects', 'performant-redirects' ), __( 'Redirects', 'performant-redirects' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'handle_list_action' ) );
		}
	}

	/**
	 * The screen's address.
	 *
	 * @param array<string, mixed> $args Query arguments to add.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'tools.php?page=' . self::SLUG ) );
	}

	/**
	 * Stop anyone but an administrator.
	 */
	private static function require_admin(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You need to be an administrator to manage redirects.', 'performant-redirects' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * The save form's handler (admin-post.php), then back to the screen.
	 */
	public static function handle_save(): void {
		self::require_admin();
		check_admin_referer( self::NONCE, 'perfredir_nonce' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked just above.
		$notice = self::save( wp_unslash( $_POST ) );
		self::finish( $notice, 'error' === $notice['type'] ? array( 'typed' => 1 ) : array() );
	}

	/**
	 * Keep what was typed in a refused form for the next load.
	 *
	 * @param array<string, mixed> $post The form fields.
	 */
	private static function keep_typed( array $post ): void {
		$typed = array(
			'id'     => isset( $post['id'] ) ? absint( $post['id'] ) : 0,
			'source' => isset( $post['source'] ) ? (string) $post['source'] : '',
			'target' => isset( $post['target'] ) ? (string) $post['target'] : '',
			'kind'   => isset( $post['kind'] ) ? (int) $post['kind'] : 301,
			'match'  => isset( $post['match'] ) && 'regex' === $post['match'] ? 'regex' : 'exact',
		);
		set_transient( 'perfredir_typed_' . get_current_user_id(), $typed, 120 );
	}

	/**
	 * The not-redirected notice's Dismiss button (admin-post.php), then back to the Rules tab.
	 */
	public static function handle_dismiss_skipped(): void {
		self::require_admin();
		check_admin_referer( self::NONCE, 'perfredir_nonce' );
		AddressWatcher::clear_skipped();
		self::finish( null );
	}

	/**
	 * The list's handler: a row button or the bulk action, on the screen's own load.
	 */
	public static function handle_list_action(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}
		if ( LogScreen::is_current() ) {
			LogScreen::handle_do();
			return;
		}
		self::require_admin();
		check_admin_referer( self::NONCE, 'perfredir_nonce' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked just above.
		self::finish( self::list_action( wp_unslash( $_POST ) ) );
	}

	/**
	 * Keep the notice for the next load and go back (post, redirect, get).
	 *
	 * @param array{type: string, message: string, link?: array{0: string, 1: string}}|null $notice What to say.
	 * @param array<string, mixed>                                                          $args   Query arguments of the screen to return to.
	 */
	public static function finish( ?array $notice, array $args = array() ): void {
		if ( $notice ) {
			set_transient( 'perfredir_notice_' . get_current_user_id(), $notice, 120 );
		}
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Save a rule from the form.
	 *
	 * @param array<string, mixed> $post The form fields.
	 * @return array{type: string, message: string, link?: array{0: string, 1: string}}
	 */
	public static function save( array $post ): array {
		$id    = isset( $post['id'] ) ? absint( $post['id'] ) : 0;
		$input = array(
			'source' => isset( $post['source'] ) ? (string) $post['source'] : '',
			'target' => isset( $post['target'] ) ? (string) $post['target'] : '',
			'kind'   => isset( $post['kind'] ) ? (int) $post['kind'] : 301,
		);
		if ( isset( $post['match'] ) && 'regex' === $post['match'] ) {
			$input['match'] = 'regex';
		}
		$valid = RuleStore::validate( $input );
		if ( is_wp_error( $valid ) ) {
			self::keep_typed( $post );
			return self::error( $valid );
		}
		$check = Guard::check( $input, $id ? $id : null );
		if ( in_array( $check['status'], array( 'protected', 'loop', 'too_long' ), true ) ) {
			self::keep_typed( $post );
			return array(
				'type'    => 'error',
				'message' => $check['message'],
			);
		}
		$done = $id ? RuleStore::update( $id, $input ) : RuleStore::add( $input );
		if ( is_wp_error( $done ) ) {
			self::keep_typed( $post );
			return self::error( $done );
		}
		if ( isset( $post['from_log'] ) && absint( $post['from_log'] ) ) {
			RestApiLog::remove( absint( $post['from_log'] ) ); // The address has a rule now; an error here means the row was gone already.
		}
		$warning = Guard::live_page_warning( $input['source'] );
		if ( $warning ) {
			return array(
				'type'    => 'warning',
				'message' => __( 'Saved.', 'performant-redirects' ) . ' ' . $warning,
			);
		}

		return array(
			'type'    => 'success',
			'message' => __( 'Saved.', 'performant-redirects' ),
		);
	}

	/**
	 * Delete, bulk delete or flatten, from the list's form.
	 *
	 * @param array<string, mixed> $post The form fields.
	 * @return array{type: string, message: string}|null
	 */
	public static function list_action( array $post ): ?array {
		$do = isset( $post['perfredir_do'] ) ? explode( ':', (string) $post['perfredir_do'] ) : array();
		if ( 2 === count( $do ) && 'delete' === $do[0] ) {
			$ids = array( absint( $do[1] ) );
		} elseif ( 2 === count( $do ) && 'flatten' === $do[0] ) {
			$done = Guard::flatten( absint( $do[1] ) );
			return is_wp_error( $done ) ? self::error( $done ) : array(
				'type'    => 'success',
				'message' => __( 'Saved.', 'performant-redirects' ),
			);
		} elseif ( ( isset( $post['action'] ) && 'delete' === $post['action'] ) || ( isset( $post['action2'] ) && 'delete' === $post['action2'] ) ) {
			$ids = isset( $post['ids'] ) ? array_map( 'absint', (array) $post['ids'] ) : array();
		} elseif ( ( isset( $post['action'] ) && 'reset_counts' === $post['action'] ) || ( isset( $post['action2'] ) && 'reset_counts' === $post['action2'] ) ) {
			// Without the script, one step of 500 rules; the script runs every step.
			HitCounter::reset_batch( 0 );
			return array(
				'type'    => 'success',
				'message' => __( 'Counts reset for the first 500 redirects. Turn on JavaScript to reset them all.', 'performant-redirects' ),
			);
		} else {
			return null;
		}
		$removed = 0;
		foreach ( array_filter( $ids ) as $id ) {
			if ( true === RuleStore::delete( $id ) ) {
				++$removed;
			}
		}

		return array(
			'type'    => 'success',
			/* translators: %s: the number of redirects deleted. */
			'message' => sprintf( _n( '%s redirect deleted.', '%s redirects deleted.', $removed, 'performant-redirects' ), number_format_i18n( $removed ) ),
		);
	}

	/**
	 * A WP_Error as a notice. The cap error gets the link to the export.
	 *
	 * @param WP_Error $error The error.
	 * @return array{type: string, message: string, link?: array{0: string, 1: string}}
	 */
	private static function error( WP_Error $error ): array {
		if ( 'perfredir_rule_cap' === $error->get_error_code() ) {
			$cap = RuleStore::$cap_override ?? RuleStore::MAX_RULES;
			return array(
				'type'    => 'error',
				/* translators: %s: the most redirects the plugin keeps. */
				'message' => sprintf( __( 'You have %s redirects, the most this plugin keeps. Delete some, or export them first.', 'performant-redirects' ), number_format_i18n( $cap ) ),
				'link'    => array( add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( RestApi::NAMESPACE . '/export' ) ), __( 'Export your redirects', 'performant-redirects' ) ),
			);
		}

		return array(
			'type'    => 'error',
			'message' => $error->get_error_message(),
		);
	}

	/**
	 * The page.
	 */
	public static function render(): void {
		self::require_admin();
		echo '<div class="wrap"><h1>' . esc_html__( 'Redirects', 'performant-redirects' ) . '</h1>';
		$tab = self::current_tab();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( self::tabs() as $slug => $label ) {
			echo '<a class="nav-tab' . ( $slug === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => $slug ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		self::render_notices();
		self::render_companions();
		$errors = Lifecycle::table_errors();
		if ( 'tools' === $tab ) {
			ToolsTab::render();
		} elseif ( 'settings' === $tab ) {
			SettingsTab::render();
		} elseif ( 'log' === $tab ) {
			LogScreen::render( $errors );
		} elseif ( array() !== $errors ) {
			self::render_missing_table( $errors );
		} else {
			self::render_skipped();
			self::render_form();
			self::render_list();
		}
		echo '</div>';
	}

	/**
	 * The tabs, slug to label.
	 *
	 * @return array<string, string>
	 */
	private static function tabs(): array {
		return array(
			'rules'    => __( 'Rules', 'performant-redirects' ),
			'log'      => __( '404 log', 'performant-redirects' ),
			'tools'    => __( 'Tools', 'performant-redirects' ),
			'settings' => __( 'Settings', 'performant-redirects' ),
		);
	}

	/**
	 * The tab asked for; Rules when it is not one of ours.
	 */
	public static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'rules'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Picks a tab.
		return isset( self::tabs()[ $tab ] ) ? $tab : 'rules';
	}

	/**
	 * The kill-switch line and the saved notice.
	 */
	private static function render_notices(): void {
		if ( defined( 'PERFORMANT_REDIRECTS_DISABLE' ) && PERFORMANT_REDIRECTS_DISABLE ) {
			echo '<div class="notice notice-warning inline"><p>' . wp_kses( __( 'All rules are switched off by <code>wp-config.php</code>.', 'performant-redirects' ), array( 'code' => array() ) ) . '</p></div>';
		}
		$key    = 'perfredir_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( is_array( $notice ) && isset( $notice['type'], $notice['message'] ) ) {
			delete_transient( $key );
			$link = isset( $notice['link'] ) ? ' <a href="' . esc_url( $notice['link'][0] ) . '">' . esc_html( $notice['link'][1] ) . '</a>' : '';
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' inline"><p>' . esc_html( $notice['message'] ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link is escaped above.
		}
	}

	/**
	 * The line shown when another plugin also redirects.
	 */
	private static function render_companions(): void {
		$line = Companions::notice();
		if ( '' !== $line ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $line ) . '</p></div>';
		}
	}

	/**
	 * The Rules tab's line for address changes that were not redirected, until dismissed (F12).
	 */
	private static function render_skipped(): void {
		$list = AddressWatcher::skipped();
		if ( array() === $list ) {
			return;
		}
		$count = count( $list );
		/* translators: %s: how many address changes were not redirected. */
		$head = sprintf( _n( '%s address change was not redirected', '%s address changes were not redirected', $count, 'performant-redirects' ), number_format_i18n( $count ) );
		$body = '';
		if ( 1 === $count ) {
			$head .= ': ' . self::skip_reason( (string) $list[0]['reason'] );
		} else {
			$head .= ':';
			$items = array();
			foreach ( array_slice( $list, 0, 5 ) as $entry ) {
				$items[] = '<li>' . esc_html( $entry['old'] . ' → ' . $entry['new'] . ': ' . self::skip_reason( (string) $entry['reason'] ) ) . '</li>';
			}
			$body = '<ul>' . implode( '', $items ) . '</ul>';
		}
		$link = '';
		if ( in_array( 'cap', array_column( $list, 'reason' ), true ) ) {
			$link = '<p><a href="' . esc_url( self::url( array( 'tab' => 'tools' ) ) ) . '">' . esc_html__( 'Export your redirects', 'performant-redirects' ) . '</a></p>';
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $head ) . '</p>' . $body . $link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $body and $link are escaped above.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="perfredir_dismiss_skipped" />';
		wp_nonce_field( self::NONCE, 'perfredir_nonce' );
		submit_button( __( 'Dismiss', 'performant-redirects' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	/**
	 * A plain-words reason a change was not redirected.
	 *
	 * @param string $reason The reason AddressWatcher stored.
	 */
	private static function skip_reason( string $reason ): string {
		switch ( $reason ) {
			case 'front_page':
				return __( 'it is the front page', 'performant-redirects' );
			case 'protected':
				return __( 'the old address is protected', 'performant-redirects' );
			case 'loop':
				return __( 'it would make a loop', 'performant-redirects' );
			case 'cap':
				/* translators: %s: the most redirects the plugin keeps. */
				return sprintf( __( 'the %s-redirect limit is reached', 'performant-redirects' ), number_format_i18n( RuleStore::cap() ) );
			case 'invalid':
				return __( 'the new address is not valid', 'performant-redirects' );
		}
		return __( 'the redirect could not be saved', 'performant-redirects' );
	}

	/**
	 * The origin the list shows: 'auto', 'manual', or '' for both.
	 */
	public static function current_origin(): string {
		$origin = isset( $_GET['origin'] ) ? sanitize_key( wp_unslash( $_GET['origin'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A view, not a change.
		return in_array( $origin, RuleStore::ORIGINS, true ) ? $origin : '';
	}

	/**
	 * Whether the list shows only rules never used. Only while counting is on.
	 */
	public static function never_used(): bool {
		return isset( $_GET['never_used'] ) && HitCounter::is_on(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A view, not a change.
	}

	/**
	 * The error box for a missing table.
	 *
	 * @param string[] $tables The missing tables.
	 */
	private static function render_missing_table( array $tables ): void {
		echo '<div class="notice notice-error inline"><p>' . esc_html(
			/* translators: %s: table names. */
			sprintf( __( 'The redirects table is missing (%s), so no rules can be saved or applied. Deactivate and activate the plugin to create it again; if that does not help, check that the database user may create tables.', 'performant-redirects' ), implode( ', ', $tables ) )
		) . ' <a href="https://performantweb.com/guides/performant-redirects/">' . esc_html__( 'Learn more', 'performant-redirects' ) . '</a></p></div>';
	}

	/**
	 * The add and edit form.
	 */
	private static function render_form(): void {
		$edit_id = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pre-fills a form.
		$rule    = $edit_id ? RuleStore::get( $edit_id ) : null;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Pre-fills a form.
		$fill = Companions::prefill();
		$from = isset( $_GET['from_log'] ) ? absint( $_GET['from_log'] ) : 0;
		// phpcs:enable
		if ( $from && NotFoundLog::row_is_cut( $from ) ) {
			$from = 0;
			$fill = array(
				'source' => '',
				'target' => $fill['target'],
			);
		}
		$rule  = is_array( $rule ) ? $rule : array(
			'id'     => 0,
			'source' => $fill['source'],
			'target' => $fill['target'],
			'kind'   => 301,
		);
		$key   = 'perfredir_typed_' . get_current_user_id();
		$typed = isset( $_GET['typed'] ) ? get_transient( $key ) : false; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pre-fills a form; reading only after a refusal keeps the page to its query budget.
		if ( is_array( $typed ) && isset( $typed['source'], $typed['target'], $typed['kind'], $typed['match'] ) ) {
			delete_transient( $key );
			$rule = $typed;
		}
		$is_regex = 'regex' === ( $rule['match'] ?? '' );
		echo '<form id="perfredir-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="perfredir_save_rule" />';
		echo '<input type="hidden" name="id" value="' . esc_attr( (string) $rule['id'] ) . '" />';
		wp_nonce_field( self::NONCE, 'perfredir_nonce' );
		if ( $from && ! $rule['id'] ) {
			echo '<input type="hidden" name="from_log" value="' . esc_attr( (string) $from ) . '" />';
		}
		echo '<h2>' . esc_html( $rule['id'] ? __( 'Edit redirect', 'performant-redirects' ) : __( 'Add a redirect', 'performant-redirects' ) ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th><label for="perfredir-source">' . esc_html__( 'Source', 'performant-redirects' ) . '</label></th><td><input id="perfredir-source" name="source" type="text" class="regular-text code" required value="' . esc_attr( $rule['source'] ) . '" placeholder="/old-page" /></td></tr>';
		echo '<tr><th><label for="perfredir-target">' . esc_html__( 'Target', 'performant-redirects' ) . '</label></th><td><input id="perfredir-target" name="target" type="text" class="regular-text code" value="' . esc_attr( $rule['target'] ) . '" placeholder="/new-page" /><p class="description">' . esc_html__( 'Ignored for 410 Gone.', 'performant-redirects' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Kind', 'performant-redirects' ) . '</th><td>';
		foreach ( RuleStore::KINDS as $kind ) {
			$label = self::kind_label( $kind );
			echo '<label><input type="radio" name="kind" value="' . esc_attr( (string) $kind ) . '"' . checked( (int) $rule['kind'], $kind, false ) . ' /> ' . esc_html( $label ) . '</label> ';
		}
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Match', 'performant-redirects' ) . '</th><td>';
		echo '<label><input type="radio" name="match" value="exact"' . checked( $is_regex, false, false ) . ' /> ' . esc_html__( 'Exact or wildcard', 'performant-redirects' ) . '</label> ';
		echo '<label><input type="radio" name="match" value="regex"' . checked( $is_regex, true, false ) . ' /> ' . esc_html__( 'Regular expression', 'performant-redirects' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Regular expression: matches the whole path. Use $1 to $9 in the target for the parts in brackets. Back-references, lookarounds and nested repeats are not allowed.', 'performant-redirects' ) . '</p>';
		echo '</td></tr></table>';
		submit_button( $rule['id'] ? __( 'Save redirect', 'performant-redirects' ) : __( 'Add redirect', 'performant-redirects' ) );
		echo '<p class="description">' . esc_html__( 'If your site uses a page cache or CDN, a new rule may not apply until that cache is cleared.', 'performant-redirects' ) . '</p></form>';
	}

	/**
	 * The radio label for a kind: the number, with a name for the codes people often ask about.
	 *
	 * @param int $kind A value from RuleStore::KINDS.
	 * @return string The label.
	 */
	private static function kind_label( int $kind ): string {
		switch ( $kind ) {
			case 410:
				return __( '410 Gone', 'performant-redirects' );
			case 303:
				return __( '303 See other', 'performant-redirects' );
			case 308:
				return __( '308 Permanent (method kept)', 'performant-redirects' );
			default:
				return (string) $kind;
		}
	}

	/**
	 * The two views: every rule, or only those AddressWatcher added.
	 */
	private static function render_views(): void {
		$links = array();
		foreach ( array(
			''     => __( 'All', 'performant-redirects' ),
			'auto' => __( 'Added automatically', 'performant-redirects' ),
		) as $origin => $label ) {
			$current = self::current_origin() === $origin && ! self::never_used() ? ' aria-current="page" class="current"' : '';
			$links[] = '<a href="' . esc_url( self::url( '' === $origin ? array() : array( 'origin' => $origin ) ) ) . '"' . $current . '>' . esc_html( $label ) . '</a>';
		}
		if ( HitCounter::is_on() ) {
			$current = self::never_used() ? ' aria-current="page" class="current"' : '';
			$links[] = '<a href="' . esc_url( self::url( array( 'never_used' => 1 ) ) ) . '"' . $current . '>' . esc_html__( 'Never used', 'performant-redirects' ) . '</a>';
		}
		echo '<p class="perfredir-views">' . implode( ' | ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each link is escaped above.
	}

	/**
	 * The list, its search box and its bulk action.
	 */
	private static function render_list(): void {
		$table = new RulesTable( Guard::chains(), self::url() );
		$table->prepare_items();
		self::render_views();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		if ( '' !== self::current_origin() ) {
			echo '<input type="hidden" name="origin" value="' . esc_attr( self::current_origin() ) . '" />';
		}
		$table->search_box( __( 'Search redirects', 'performant-redirects' ), 'perfredir-search' );
		echo '</form><form method="post" action="' . esc_url( self::url() ) . '">';
		wp_nonce_field( self::NONCE, 'perfredir_nonce' );
		$table->display();
		echo '</form><p class="description">' . esc_html__( 'Browsers remember a 301 for a long time: visitors who already followed it may still be sent on.', 'performant-redirects' ) . '</p>';
	}
}
