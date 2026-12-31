<?php
/**
 * The rules table: add, update, delete, get, count, list and the one lookup (SPEC §9 Data, F1).
 *
 * @package Performant\Redirects
 */

// Every query here reads or writes our own table, whose name comes from Lifecycle, never from a request.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

namespace Performant\Redirects;

use WP_Error;

/**
 * Stores rules. It does not look for loops or chains: Guard does, before a caller saves.
 */
final class RuleStore {

	/**
	 * The most rules a site can hold (SPEC §7).
	 */
	public const MAX_RULES = 10000;

	/**
	 * The redirect kinds we accept: 303 and 308 came in v0.3 (SPEC §4), listed after 307 as the UI shows them.
	 */
	public const KINDS = array( 301, 302, 307, 303, 308, 410 );

	/**
	 * Who made a rule: the owner, or AddressWatcher.
	 */
	public const ORIGINS = array( 'auto', 'manual' );

	/*
	 * The admin list's statements, as fixed text (no request text in the SQL). The filter is the same in each:
	 * table, has-search flag, LIKE pattern, LIKE pattern, has-origin flag, origin; then the sort column, if any;
	 * then the page. The flags are 0 or 1 from PHP, not a SQL test of the text: a padding collation finds
	 * '  ' = '' true, and a search of only spaces must still search.
	 */
	private const LIST_FILTER      = '(%d = 0 OR (source LIKE %s OR target LIKE %s)) AND (%d = 0 OR origin = %s)';
	private const LIST_COUNT       = 'SELECT COUNT(*) FROM %i WHERE ' . self::LIST_FILTER;
	private const LIST_COUNT_NEVER = 'SELECT COUNT(*) FROM %i WHERE ' . self::LIST_FILTER . ' AND hits = 0';
	private const LIST_NEWEST      = 'SELECT * FROM %i WHERE ' . self::LIST_FILTER . ' ORDER BY id DESC LIMIT %d OFFSET %d';
	private const LIST_NEVER_USED  = 'SELECT * FROM %i WHERE ' . self::LIST_FILTER . ' AND hits = 0 ORDER BY created ASC, id ASC LIMIT %d OFFSET %d';

	private const LIST_BY_COLUMN_ASC  = 'SELECT * FROM %i WHERE ' . self::LIST_FILTER . ' ORDER BY %i ASC, id DESC LIMIT %d OFFSET %d';
	private const LIST_BY_COLUMN_DESC = 'SELECT * FROM %i WHERE ' . self::LIST_FILTER . ' ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d';

	/*
	 * The one lookup, as fixed text. Arguments: the count-hits LIKE pattern, the options table, the rules table,
	 * then MAX_KEYS keys (padded with a repeat of the first). A path key adds the last argument. The count-hits
	 * flag rides on this query, so the setting costs none of its own (SPEC §10).
	 */
	private const FIND_KEYS         = "SELECT *, (SELECT option_value LIKE %s FROM %i WHERE option_name = 'perfredir_settings' LIMIT 1) AS count_hits FROM %i WHERE lookup_key IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)";
	private const FIND_KEYS_OR_PATH = self::FIND_KEYS . ' OR query_path_key = %s';

	/**
	 * Test-only seam: a lower cap. Null means MAX_RULES.
	 *
	 * @var int|null
	 */
	public static $cap_override = null;

	/**
	 * Add a rule.
	 *
	 * @param array{source: string, target: string, kind: int} $input What the owner typed.
	 * @return int|WP_Error The new rule's id.
	 */
	public static function add( array $input ) {
		$checked = self::prepare_row( $input, 0 );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$full = PatternList::refuse_if_full( $checked['match'], '' );
		if ( $full ) {
			return $full;
		}
		$count = self::count();
		if ( is_wp_error( $count ) ) {
			return $count;
		}
		$cap = self::cap();
		if ( $count >= $cap ) {
			return new WP_Error(
				'perfredir_rule_cap',
				/* translators: %s: the highest number of rules. */
				sprintf( __( 'A site can have up to %s redirects. Export your rules from the Tools tab, then delete the ones you no longer need.', 'performant-redirects' ), number_format_i18n( $cap ) )
			);
		}

		return self::insert( $checked );
	}

	/**
	 * The most rules this site may hold.
	 */
	public static function cap(): int {
		return null === self::$cap_override ? self::MAX_RULES : (int) self::$cap_override;
	}

	/**
	 * Insert columns already checked by validate(), with no further query: the caller has checked the key and the cap.
	 *
	 * @param array<string, mixed> $checked The columns validate() returned.
	 * @param string               $origin  'manual', or 'auto' for a rule AddressWatcher made.
	 * @return int|WP_Error The new rule's id.
	 */
	public static function insert( array $checked, string $origin = 'manual' ) {
		global $wpdb;
		$row = array(
			'lookup_key' => $checked['lookup_key'],
			'source'     => $checked['source'],
			'match'      => $checked['match'],
			'target'     => $checked['target'],
			'kind'       => $checked['kind'],
			'created'    => current_time( 'mysql', true ),
			'origin'     => 'auto' === $origin ? 'auto' : 'manual',
		);
		if ( ! empty( $checked['query_path_key'] ) ) {
			$row['query_path_key'] = $checked['query_path_key'];
		}

		$was  = $wpdb->suppress_errors( 'auto' === $origin );
		$done = $wpdb->insert( self::table(), $row, array_merge( array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' ), isset( $row['query_path_key'] ) ? array( '%s' ) : array() ) );
		$wpdb->suppress_errors( $was );
		if ( false === $done ) {
			return new WP_Error( 'perfredir_db', __( 'The redirect could not be saved.', 'performant-redirects' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete rules the plugin added automatically, in one query. A rule the owner typed is never touched (SPEC F12).
	 *
	 * @param int[] $ids Rule ids.
	 */
	public static function delete_automatic( array $ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		// One statement for the whole list: FIND_IN_SET takes the ids as one placeholder (intval above).
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE origin = 'auto' AND FIND_IN_SET(id, %s)", self::table(), implode( ',', $ids ) ) );
	}

	/**
	 * Change a rule.
	 *
	 * @param int                                              $id    The rule's id.
	 * @param array{source: string, target: string, kind: int} $input What the owner typed.
	 * @return true|WP_Error
	 */
	public static function update( $id, array $input ) {
		$existing = self::get( $id );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( null === $existing ) {
			return self::not_found();
		}
		$checked = self::prepare_row( $input, (int) $id );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$full = PatternList::refuse_if_full( $checked['match'], (string) $existing['match'] );
		if ( $full ) {
			return $full;
		}

		// The owner has taken the rule over, so a later change back never deletes it (SPEC F12).
		$checked['origin'] = 'manual';
		$formats           = array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' );
		// A new source is a new rule as far as use goes: its count starts again (SPEC F10). A new target keeps it.
		if ( $existing['lookup_key'] !== $checked['lookup_key'] ) {
			$checked['hits']     = 0;
			$checked['last_hit'] = null;
			array_push( $formats, '%d', '%s' );
		}

		global $wpdb;
		$done = $wpdb->update( self::table(), $checked, array( 'id' => (int) $id ), $formats, array( '%d' ) );
		if ( false === $done ) {
			return new WP_Error( 'perfredir_db', __( 'The redirect could not be saved.', 'performant-redirects' ) );
		}

		return true;
	}

	/**
	 * Delete a rule.
	 *
	 * @param int $id The rule's id.
	 * @return true|WP_Error
	 */
	public static function delete( $id ) {
		$missing = self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		global $wpdb;
		$done = $wpdb->delete( self::table(), array( 'id' => (int) $id ), array( '%d' ) );

		return $done ? true : self::not_found();
	}

	/**
	 * One rule.
	 *
	 * @param int $id The rule's id.
	 * @return array<string, mixed>|null|WP_Error Null when there is no such rule.
	 */
	public static function get( $id ) {
		$missing = self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), (int) $id ), ARRAY_A );

		return is_array( $row ) ? self::typed( $row ) : null;
	}

	/**
	 * How many rules there are.
	 *
	 * @return int|WP_Error
	 */
	public static function count() {
		$missing = self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
	}

	/**
	 * One page of rules, newest first.
	 *
	 * @param int    $page     Page number, from 1.
	 * @param int    $per_page Rules per page.
	 * @param string $search   Text to find in a source or a target.
	 * @param string $origin   'auto' or 'manual' to list only that kind; anything else lists both.
	 * @param string $orderby  'hits' or 'last_hit'; anything else is newest first.
	 * @param string $order    'asc' or 'desc'.
	 * @param bool   $never_used List only rules with no hits, oldest first.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}|WP_Error
	 */
	public static function list( $page, $per_page = 50, $search = '', string $origin = '', string $orderby = '', string $order = 'desc', bool $never_used = false ) {
		$missing = self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		global $wpdb;
		$per_page = max( 1, (int) $per_page );
		$offset   = ( max( 1, (int) $page ) - 1 ) * $per_page;
		$search   = (string) $search;
		$like     = '%' . $wpdb->esc_like( $search ) . '%';
		$by_col   = ! $never_used && in_array( $orderby, array( 'hits', 'last_hit' ), true );
		$origin   = in_array( $origin, self::ORIGINS, true ) ? $origin : '';
		$where    = array( self::table(), '' === $search ? 0 : 1, $like, $like, '' === $origin ? 0 : 1, $origin );
		$columns  = $by_col ? array( $orderby ) : array();

		$total = (int) $wpdb->get_var( $wpdb->prepare( $never_used ? self::LIST_COUNT_NEVER : self::LIST_COUNT, $where ) );
		$asc   = 'asc' === strtolower( $order );
		$args  = array_merge( $where, $columns, array( $per_page, $offset ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				$never_used ? self::LIST_NEVER_USED : ( $by_col ? ( $asc ? self::LIST_BY_COLUMN_ASC : self::LIST_BY_COLUMN_DESC ) : self::LIST_NEWEST ),
				...$args
			),
			ARRAY_A
		);

		return array(
			'rows'  => array_map( array( self::class, 'typed' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Every rule, in one query (at most MAX_RULES rows).
	 *
	 * @param bool $table_checked The caller has just checked that the table exists.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function all( bool $table_checked = false ) {
		$missing = $table_checked ? null : self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		global $wpdb;
		$was  = $wpdb->suppress_errors( $table_checked ? true : $wpdb->suppress_errors );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', self::table(), self::MAX_RULES ), ARRAY_A );
		$wpdb->suppress_errors( $was );

		return array_map( array( self::class, 'typed' ), (array) $rows );
	}

	/**
	 * The one lookup: every rule stored under any of these keys. Never an error: a visitor must not see one.
	 *
	 * @param string[]    $keys     From Matcher::keys().
	 * @param string|null $path_key From Matcher::path_key(), when the request has a query string: adds query rules for that path.
	 * @return array<int, array<string, mixed>>
	 */
	public static function find( array $keys, ?string $path_key = null ): array {
		$keys = array_slice( array_values( array_map( 'strval', $keys ) ), 0, Matcher::MAX_KEYS );
		if ( array() === $keys ) {
			return array();
		}
		global $wpdb;
		// One fixed statement: the key list is padded to MAX_KEYS with a repeat of the first key (same rows, same index use).
		$padded = array_pad( $keys, Matcher::MAX_KEYS, $keys[0] );
		$args   = array_merge(
			array( HitCounter::flag_needle(), $wpdb->options, self::table() ),
			$padded,
			null === $path_key ? array() : array( $path_key )
		);

		$was  = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( null === $path_key ? self::FIND_KEYS : self::FIND_KEYS_OR_PATH, ...$args ), ARRAY_A );
		$wpdb->suppress_errors( $was );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as $i => $row ) {
			$rows[ $i ][ HitCounter::SETTING ] = ! empty( $row[ HitCounter::SETTING ] );
		}

		return array_map( array( self::class, 'typed' ), $rows );
	}

	/**
	 * Checks an input and returns the columns to write, or the reason it is refused.
	 *
	 * @param array<string, mixed> $input      What the owner typed.
	 * @param int                  $exclude_id A rule that may keep its own key (the one being updated), or 0.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function prepare_row( array $input, $exclude_id ) {
		$row = self::validate( $input );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$twin = self::id_for_key( $row['lookup_key'] );
		if ( $twin && $twin !== $exclude_id ) {
			return new WP_Error(
				'perfredir_duplicate',
				__( 'There is already a redirect for this address.', 'performant-redirects' ),
				array( 'id' => $twin )
			);
		}

		return $row;
	}

	/**
	 * Checks an input the way add() does, without looking for an existing rule at the same address.
	 *
	 * @param array<string, mixed> $input         What the owner typed.
	 * @param bool                 $table_checked Skip the table check (a post save keeps to its query budget).
	 * @return array<string, mixed>|WP_Error The columns to write (with the lookup key), or the reason it is refused.
	 */
	public static function validate( array $input, bool $table_checked = false ) {
		$missing = $table_checked ? null : self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		if ( isset( $input['match'] ) && 'regex' === $input['match'] ) {
			return self::validate_pattern( $input );
		}
		$source = self::parse_source( isset( $input['source'] ) ? (string) $input['source'] : '' );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$kind   = isset( $input['kind'] ) ? (int) $input['kind'] : 0;
		$target = self::check_target( isset( $input['target'] ) ? trim( (string) $input['target'] ) : '', $kind, 'wildcard' === $source['match'] );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		return array(
			'lookup_key'     => Matcher::key( $source['match'], $source['key_path'] ),
			'source'         => $source['source'],
			'match'          => $source['match'],
			'target'         => $target,
			'kind'           => $kind,
			'query_path_key' => 'query' === $source['match'] ? Matcher::path_key( $source['path'] ) : null,
		);
	}

	/**
	 * Checks a pattern rule: the pattern as typed, then the target as for any rule.
	 *
	 * @param array<string, mixed> $input What the owner typed.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function validate_pattern( array $input ) {
		$pattern = trim( isset( $input['source'] ) ? (string) $input['source'] : '' );
		$checked = Pattern::check( $pattern );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$kind   = isset( $input['kind'] ) ? (int) $input['kind'] : 0;
		$target = self::check_target( isset( $input['target'] ) ? trim( (string) $input['target'] ) : '', $kind, true );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		return array(
			'lookup_key'     => Matcher::key( 'regex', $pattern ),
			'source'         => $pattern,
			'match'          => 'regex',
			'target'         => $target,
			'kind'           => $kind,
			'query_path_key' => null,
		);
	}

	/**
	 * Reads what the owner typed as a source.
	 *
	 * @param string $typed A path or a full URL on this site; a path may end in "/*".
	 * @return array{source: string, match: string, key_path: string, path: string}|WP_Error
	 */
	private static function parse_source( $typed ) {
		$typed = trim( $typed );
		if ( '' === $typed ) {
			return new WP_Error( 'perfredir_empty_source', __( 'Enter the address to redirect.', 'performant-redirects' ) );
		}
		if ( Normalizer::is_other_host( $typed ) ) {
			return new WP_Error( 'perfredir_other_host', __( 'A redirect can only start from an address on this site.', 'performant-redirects' ) );
		}
		$path = Normalizer::path( $typed );
		if ( '/' === $path ) {
			return new WP_Error( 'perfredir_empty_source', __( 'The home page cannot be redirected. Enter another address.', 'performant-redirects' ) );
		}
		$wildcard = '/*' === substr( $path, -2 );
		$body     = $wildcard ? substr( $path, 0, -2 ) : $path;
		if ( false !== strpos( $body, '*' ) || ( ! $wildcard && false !== strpos( $path, '*' ) ) ) {
			return new WP_Error( 'perfredir_bad_wildcard', __( 'A wildcard goes after a slash, like /blog/*', 'performant-redirects' ) );
		}
		if ( strlen( $path ) > 1000 ) {
			return new WP_Error( 'perfredir_source_too_long', __( 'That address is too long.', 'performant-redirects' ) );
		}

		$has_query = false !== strpos( (string) strstr( $typed . '#', '#', true ), '?' );
		if ( $has_query ) {
			return self::parse_query_source( $typed, $path, $wildcard );
		}

		return array(
			'source'   => $path,
			'path'     => $path,
			'match'    => $wildcard ? 'wildcard' : 'exact',
			'key_path' => $wildcard ? Matcher::wildcard_prefix( $path ) : $path,
		);
	}

	/**
	 * Reads a source that ends in ?name=value pairs.
	 *
	 * @param string $typed    The source as typed.
	 * @param string $path     Its normalised path.
	 * @param bool   $wildcard Whether the path is a wildcard.
	 * @return array{source: string, match: string, key_path: string, path: string}|WP_Error
	 */
	private static function parse_query_source( $typed, $path, $wildcard ) {
		if ( $wildcard ) {
			return new WP_Error( 'perfredir_query_wildcard', __( 'A wildcard address cannot include ?name=value.', 'performant-redirects' ) );
		}
		$query = QueryKey::encode( Normalizer::split( $typed )['query'] );
		if ( is_wp_error( $query ) ) {
			return $query;
		}
		$source = $path . '?' . $query;
		if ( strlen( $source ) > 1000 ) {
			return new WP_Error( 'perfredir_source_too_long', __( 'That address is too long.', 'performant-redirects' ) );
		}

		return array(
			'source'   => $source,
			'match'    => 'query',
			'path'     => $path,
			'key_path' => $source,
		);
	}

	/**
	 * Checks the kind and the target together.
	 *
	 * @param string $target   The target as typed.
	 * @param int    $kind     The status code.
	 * @param bool   $wildcard Whether the rule's source is a wildcard.
	 * @return string|WP_Error The target to store ('' for 410).
	 */
	private static function check_target( $target, $kind, $wildcard ) {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return new WP_Error( 'perfredir_bad_kind', __( 'Choose 301, 302, 303, 307, 308 or 410.', 'performant-redirects' ) );
		}
		if ( 410 === $kind ) {
			return '';
		}
		if ( '' === $target ) {
			return new WP_Error( 'perfredir_missing_target', __( 'Enter where this address should go.', 'performant-redirects' ) );
		}
		$is_url  = 1 === preg_match( Normalizer::URL_PREFIX, $target );
		$is_path = '/' === substr( $target, 0, 1 ) && 1 !== preg_match( '#^/[/\\\\]#', $target );
		if ( ( $is_url && ! wp_http_validate_url( $target ) ) || ( ! $is_url && ! $is_path ) ) {
			return new WP_Error( 'perfredir_bad_target', __( 'The target must be a full web address or a path starting with a slash.', 'performant-redirects' ) );
		}
		if ( ! $wildcard && false !== strpos( $target, '*' ) ) {
			return new WP_Error( 'perfredir_bad_target', __( 'A * in the target only works when the address to redirect ends in /*', 'performant-redirects' ) );
		}
		if ( strlen( $target ) > 2000 ) {
			return new WP_Error( 'perfredir_target_too_long', __( 'The target is too long.', 'performant-redirects' ) );
		}

		return $target;
	}

	/**
	 * The id of the rule stored under a key, or 0.
	 *
	 * @param string $key A lookup key.
	 * @return int
	 */
	private static function id_for_key( $key ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE lookup_key = %s', self::table(), $key ) );
	}

	/**
	 * Gives a database row its numeric types.
	 *
	 * @param array<string, mixed> $row A row as the database returned it.
	 * @return array<string, mixed>
	 */
	private static function typed( array $row ) {
		$row['id']   = (int) $row['id'];
		$row['kind'] = (int) $row['kind'];

		return $row;
	}

	/**
	 * An error when the rules table is not there, so a caller never gets a database error.
	 *
	 * @return WP_Error|null
	 */
	private static function missing_table() {
		if ( in_array( self::table(), Lifecycle::table_errors(), true ) ) {
			return new WP_Error( 'perfredir_no_table', __( 'The redirects table is missing. Deactivate and activate the plugin to create it again.', 'performant-redirects' ) );
		}

		return null;
	}

	/**
	 * The error for a rule that is not there.
	 *
	 * @return WP_Error
	 */
	private static function not_found() {
		return new WP_Error( 'perfredir_not_found', __( 'That redirect no longer exists.', 'performant-redirects' ) );
	}

	/**
	 * The rules table's name on this site.
	 *
	 * @return string
	 */
	private static function table() {
		return Lifecycle::table_names()[0];
	}
}
