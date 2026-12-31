<?php
/**
 * The list of addresses on the 404 log tab (SPEC §9 LogScreen).
 *
 * @package Performant\Redirects
 */

// Every query here reads our own table, whose name comes from Lifecycle, never from a request.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

namespace Performant\Redirects;

use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * 50 addresses a page, most hits first. Row buttons post to admin-post.php.
 */
final class LogTable extends WP_List_Table {

	/**
	 * Addresses per page.
	 */
	public const PER_PAGE = 50;

	/*
	 * Fixed statements, so no request text is ever part of the SQL. Arguments: table, has-search flag, LIKE
	 * pattern, column (hits or last_seen), then the page size and offset. The flag is 0 for an empty search,
	 * which matches every row, and 1 otherwise; it is set in PHP because a padding collation finds '  ' = ''.
	 */
	private const ROWS_ASC  = 'SELECT id, address, referrer_host, hits, first_seen, last_seen FROM %i WHERE (%d = 0 OR address LIKE %s) ORDER BY %i ASC, id ASC LIMIT %d OFFSET %d';
	private const ROWS_DESC = 'SELECT id, address, referrer_host, hits, first_seen, last_seen FROM %i WHERE (%d = 0 OR address LIKE %s) ORDER BY %i DESC, id ASC LIMIT %d OFFSET %d';
	private const COUNT     = 'SELECT COUNT(*) FROM %i WHERE (%d = 0 OR address LIKE %s)';

	/**
	 * Build the table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'address',
				'plural'   => 'addresses',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Load one page of rows.
	 */
	public function prepare_items(): void {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();

		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A search, not a change.
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) && 'last_seen' === $_GET['orderby'] ? 'last_seen' : 'hits'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$asc     = isset( $_GET['order'] ) && 'asc' === $_GET['order']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$like    = '%' . $wpdb->esc_like( $search ) . '%';
		$flag    = '' === $search ? 0 : 1;

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'address' );
		$this->items           = (array) $wpdb->get_results(
			$wpdb->prepare( $asc ? self::ROWS_ASC : self::ROWS_DESC, $table, $flag, $like, $orderby, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ),
			ARRAY_A
		);
		$this->set_pagination_args(
			array(
				'total_items' => (int) $wpdb->get_var( $wpdb->prepare( self::COUNT, $table, $flag, $like ) ),
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * The columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'            => '<input type="checkbox" />',
			'address'       => __( 'Address', 'performant-redirects' ),
			'hits'          => __( 'Hits', 'performant-redirects' ),
			'referrer_host' => __( 'Referrer', 'performant-redirects' ),
			'first_seen'    => __( 'First seen', 'performant-redirects' ),
			'last_seen'     => __( 'Last seen', 'performant-redirects' ),
		);
	}

	/**
	 * Hits and Last seen sort.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'hits'      => array( 'hits', true ),
			'last_seen' => array( 'last_seen', true ),
		);
	}

	/**
	 * The bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'redirect' => __( 'Redirect to…', 'performant-redirects' ),
			'delete'   => __( 'Delete', 'performant-redirects' ),
		);
	}

	/**
	 * The empty state (F4).
	 */
	public function no_items(): void {
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $search ) {
			esc_html_e( 'No addresses match your search.', 'performant-redirects' );
			return;
		}
		esc_html_e( "The 404 log lists addresses visitors asked for that don't exist on this site, with how often. Nothing is logged yet.", 'performant-redirects' );
		if ( defined( 'PERFORMANT_REDIRECTS_DISABLE' ) && PERFORMANT_REDIRECTS_DISABLE ) {
			echo ' ' . wp_kses( __( 'Logging is switched off by <code>wp-config.php</code>.', 'performant-redirects' ), array( 'code' => array() ) );
		}
	}

	/**
	 * The checkbox.
	 *
	 * @param array<string, mixed> $item A row.
	 */
	protected function column_cb( $item ): string {
		// A labelled checkbox: screen readers announce which address a row's box selects.
		$id = 'cb-select-' . (int) $item['id'];
		/* translators: %s: the address of the log row. */
		$label = sprintf( __( 'Select %s', 'performant-redirects' ), (string) $item['address'] );
		return '<input id="' . $id . '" type="checkbox" name="ids[]" value="' . esc_attr( (string) $item['id'] ) . '" />'
			. '<label for="' . $id . '" class="screen-reader-text">' . esc_html( $label ) . '</label>';
	}

	/**
	 * The address and the row buttons.
	 *
	 * @param array<string, mixed> $item A row.
	 */
	protected function column_address( $item ): string {
		$id   = (int) $item['id'];
		$add  = RulesScreen::url(
			array(
				'tab'        => 'rules',
				'add_source' => $item['address'],
				'from_log'   => $id,
			)
		) . '#perfredir-form';
		$cut  = NotFoundLog::is_cut( (string) $item['address'] );
		$acts = array(
			'redirect' => '<a href="' . esc_url( $add ) . '">' . esc_html__( 'Redirect this', 'performant-redirects' ) . '</a>',
			'ignore'   => $this->button( 'ignore:' . $id, __( 'Ignore', 'performant-redirects' ), '' ),
			'delete'   => $this->button( 'delete:' . $id, __( 'Delete', 'performant-redirects' ), 'button-link-delete' ),
		);

		if ( $cut ) {
			// A rule made from the cut text would never match the real address.
			unset( $acts['redirect'] );
		}
		$note = $cut ? ' <em>' . esc_html( sprintf( /* translators: %d: number of characters. */ __( '(address cut at %d characters)', 'performant-redirects' ), NotFoundLog::ADDRESS_LENGTH ) ) . '</em>' : '';

		return '<strong><code>' . esc_html( $item['address'] ) . '</code></strong>' . $note . $this->row_actions( $acts );
	}

	/**
	 * A submit button that looks like a link.
	 *
	 * @param string $value The action and the id.
	 * @param string $label The words.
	 * @param string $css   Extra class.
	 */
	private function button( string $value, string $label, string $css ): string {
		return '<button type="submit" name="perfredir_do" value="' . esc_attr( $value ) . '" class="button-link ' . esc_attr( $css ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Any other column.
	 *
	 * @param array<string, mixed> $item        A row.
	 * @param string               $column_name The column.
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'hits':
				return esc_html( number_format_i18n( (int) $item['hits'] ) );
			case 'referrer_host':
				return empty( $item['referrer_host'] ) ? '—' : esc_html( $item['referrer_host'] );
			case 'first_seen':
			case 'last_seen':
				$time = strtotime( $item[ $column_name ] . ' UTC' );
				return esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), false === $time ? null : $time ) );
		}
		return '';
	}
}
