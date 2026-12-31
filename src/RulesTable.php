<?php
/**
 * The list of rules on the Rules tab (SPEC §9 RulesScreen).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * 50 rules a page, newest first. Row buttons post back to the screen, which checks the nonce.
 */
final class RulesTable extends WP_List_Table {

	/**
	 * Rules per page.
	 */
	public const PER_PAGE = 50;

	/**
	 * Chains by rule id, from Guard::chains(), read once per page.
	 *
	 * @var array<int, string[]>
	 */
	private array $chains;

	/**
	 * The screen's address, for the Edit links.
	 *
	 * @var string
	 */
	private string $base_url;

	/**
	 * Build the table.
	 *
	 * @param array<int, string[]> $chains   Chains by rule id.
	 * @param string               $base_url The Rules tab's address.
	 */
	public function __construct( array $chains, string $base_url ) {
		parent::__construct(
			array(
				'singular' => 'redirect',
				'plural'   => 'redirects',
				'ajax'     => false,
			)
		);
		$this->chains   = $chains;
		$this->base_url = $base_url;
	}

	/**
	 * Load one page of rules.
	 */
	public function prepare_items(): void {
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A search, not a change.
		$paged  = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$by     = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order  = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$list   = RuleStore::list( max( 1, $paged ), self::PER_PAGE, $search, RulesScreen::current_origin(), $by, $order, RulesScreen::never_used() );
		$total  = is_wp_error( $list ) ? 0 : $list['total'];

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'source' );
		$this->items           = is_wp_error( $list ) ? array() : $list['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $total,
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
			'cb'       => '<input type="checkbox" />',
			'source'   => __( 'Source', 'performant-redirects' ),
			'target'   => __( 'Target', 'performant-redirects' ),
			'kind'     => __( 'Kind', 'performant-redirects' ),
			'match'    => __( 'Match', 'performant-redirects' ),
			'created'  => __( 'Created', 'performant-redirects' ),
			'hits'     => __( 'Used', 'performant-redirects' ),
			'last_hit' => __( 'Last used', 'performant-redirects' ),
		);
	}

	/**
	 * The columns that sort. Newest first stays the default.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'hits'     => array( 'hits', true ),
			'last_hit' => array( 'last_hit', true ),
		);
	}

	/**
	 * The bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'delete'       => __( 'Delete', 'performant-redirects' ),
			'reset_counts' => __( 'Reset counts', 'performant-redirects' ),
		);
	}

	/**
	 * The empty state.
	 */
	public function no_items(): void {
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $search ) {
			esc_html_e( 'No redirects match your search.', 'performant-redirects' );
			return;
		}
		esc_html_e( 'No redirects yet. Add one, or import a CSV.', 'performant-redirects' );
	}

	/**
	 * The checkbox.
	 *
	 * @param array<string, mixed> $item A rule.
	 */
	protected function column_cb( $item ): string {
		// A labelled checkbox: screen readers announce which rule a row's box selects.
		$id = 'cb-select-' . (int) $item['id'];
		/* translators: %s: the source address of the rule on this row. */
		$label = sprintf( __( 'Select %s', 'performant-redirects' ), (string) $item['source'] );
		return '<input id="' . $id . '" type="checkbox" name="ids[]" value="' . esc_attr( (string) $item['id'] ) . '" />'
			. '<label for="' . $id . '" class="screen-reader-text">' . esc_html( $label ) . '</label>';
	}

	/**
	 * The source, the chain line and the row buttons.
	 *
	 * @param array<string, mixed> $item A rule.
	 */
	protected function column_source( $item ): string {
		$id  = (int) $item['id'];
		$out = '<strong><code>' . esc_html( $item['source'] ) . '</code></strong>';
		if ( 'auto' === ( $item['origin'] ?? '' ) ) {
			$out .= '<br /><span class="perfredir-auto">' . esc_html__( 'Added automatically', 'performant-redirects' ) . '</span>';
		}
		if ( 'regex' === ( $item['match'] ?? '' ) ) {
			$out .= '<br /><span class="perfredir-pattern">' . esc_html__( 'Pattern', 'performant-redirects' ) . '</span>';
		}
		$edit = add_query_arg( 'edit', $id, $this->base_url ) . '#perfredir-form';
		$acts = array(
			'edit'   => '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'performant-redirects' ) . '</a>',
			'delete' => $this->button( 'delete:' . $id, __( 'Delete', 'performant-redirects' ), 'button-link-delete' ),
		);
		if ( isset( $this->chains[ $id ] ) ) {
			$chain = $this->chains[ $id ];
			$out  .= '<br /><span class="perfredir-chain">' . esc_html(
				/* translators: %s: addresses joined by arrows. */
				sprintf( __( 'Chain: %s', 'performant-redirects' ), implode( ' → ', $chain ) )
			) . '</span>';
			$end = (string) end( $chain );
			if ( '' !== $end ) {
				/* translators: 1: this rule's source, 2: the end of the chain. */
				$label           = sprintf( __( 'Point %1$s to %2$s', 'performant-redirects' ), $item['source'], $end );
				$acts['flatten'] = $this->button( 'flatten:' . $id, $label, '' );
			}
		}

		return $out . $this->row_actions( $acts );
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
	 * The words for a rule's match.
	 *
	 * @param string $kind exact, wildcard or query.
	 * @return string
	 */
	private static function match_label( string $kind ): string {
		if ( 'query' === $kind ) {
			return esc_html__( 'Exact, with query', 'performant-redirects' );
		}

		if ( 'regex' === $kind ) {
			return esc_html__( 'regular expression', 'performant-redirects' );
		}

		return 'wildcard' === $kind ? esc_html__( 'wildcard', 'performant-redirects' ) : esc_html__( 'exact', 'performant-redirects' );
	}

	/**
	 * Any other column.
	 *
	 * @param array<string, mixed> $item        A rule.
	 * @param string               $column_name The column.
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'target':
				return 410 === (int) $item['kind'] ? '—' : '<code>' . esc_html( $item['target'] ) . '</code>';
			case 'kind':
				return 410 === (int) $item['kind'] ? esc_html__( '410 Gone', 'performant-redirects' ) : esc_html( (string) $item['kind'] );
			case 'match':
				return self::match_label( (string) $item['match'] );
			case 'created':
				return esc_html( (string) mysql2date( get_option( 'date_format' ), get_date_from_gmt( (string) $item['created'] ) ) );
			case 'hits':
				return HitCounter::is_on() ? esc_html( number_format_i18n( (int) $item['hits'] ) ) : esc_html__( 'Not counting', 'performant-redirects' );
			case 'last_hit':
				return $this->last_used( $item );
		}
		return '';
	}

	/**
	 * The last-used cell: the date, "Never", or "Not counting".
	 *
	 * @param array<string, mixed> $item A rule.
	 */
	private function last_used( array $item ): string {
		if ( ! HitCounter::is_on() ) {
			return esc_html__( 'Not counting', 'performant-redirects' );
		}
		if ( empty( $item['last_hit'] ) ) {
			return esc_html__( 'Never', 'performant-redirects' );
		}

		return esc_html( (string) mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), get_date_from_gmt( (string) $item['last_hit'] ) ) );
	}
}
