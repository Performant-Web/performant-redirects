<?php
/**
 * An in-memory index of rules, so Guard can follow a chain without scanning every rule (SPEC §9 RuleIndex).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * Pure logic, no database access. Finds a rule by the same keys a request uses, and the rules whose target
 * an address would catch. A rule can be added and removed, so a bulk import keeps one index for the whole file.
 */
final class RuleIndex {

	/**
	 * Rules by id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $rules = array();

	/**
	 * Rule ids by lookup key.
	 *
	 * @var array<string, int>
	 */
	private $by_key = array();

	/**
	 * For each target path, the ids of the rules that lead there, with the order they were added in.
	 *
	 * @var array<string, array<int, int>>
	 */
	private $by_target = array();

	/**
	 * The order the next rule gets.
	 *
	 * @var int
	 */
	private $seq = 0;

	/**
	 * Builds the index.
	 *
	 * @param array<int, array<string, mixed>> $rules Rule rows.
	 */
	public function __construct( array $rules = array() ) {
		foreach ( $rules as $rule ) {
			$this->add( $rule );
		}
	}

	/**
	 * The lookup key of a rule row.
	 *
	 * @param array<string, mixed> $rule A rule row.
	 * @return string
	 */
	public static function key_of( array $rule ): string {
		if ( 'query' === $rule['match'] ) {
			return Matcher::key( 'query', $rule['source'] );
		}
		$wild = 'wildcard' === $rule['match'];

		return Matcher::key( $wild ? 'wildcard' : 'exact', $wild ? Matcher::wildcard_prefix( $rule['source'] ) : $rule['source'] );
	}

	/**
	 * Adds a rule.
	 *
	 * @param array<string, mixed> $rule A rule row with an id.
	 */
	public function add( array $rule ): void {
		$id                                    = (int) $rule['id'];
		$this->rules[ $id ]                    = $rule;
		$this->by_key[ self::key_of( $rule ) ] = $id;
		$path                                  = Guard::target_path( $rule );
		if ( null !== $path ) {
			$this->by_target[ $path ][ $id ] = $this->seq;
		}
		++$this->seq;
	}

	/**
	 * Removes a rule by id.
	 *
	 * @param int $id The rule's id.
	 */
	public function remove( int $id ): void {
		if ( ! isset( $this->rules[ $id ] ) ) {
			return;
		}
		$rule = $this->rules[ $id ];
		$key  = self::key_of( $rule );
		if ( isset( $this->by_key[ $key ] ) && $this->by_key[ $key ] === $id ) {
			unset( $this->by_key[ $key ] );
		}
		$path = Guard::target_path( $rule );
		if ( null !== $path ) {
			unset( $this->by_target[ $path ][ $id ] );
			if ( empty( $this->by_target[ $path ] ) ) {
				unset( $this->by_target[ $path ] );
			}
		}
		unset( $this->rules[ $id ] );
	}

	/**
	 * The rule that wins for a path: an exact rule, else the longest wildcard prefix (the same as Matcher::pick()).
	 *
	 * @param string                    $path      A normalised path.
	 * @param int|null                  $ignore_id A rule to leave out.
	 * @param array<string, mixed>|null $extra     A rule that is not in the index (the one being checked).
	 * @return array<string, mixed>|null
	 */
	public function find( string $path, ?int $ignore_id = null, ?array $extra = null ): ?array {
		$extra_key = null === $extra ? null : self::key_of( $extra );
		$keys      = false === strpos( $path, '?' ) ? Matcher::keys( $path ) : array( Matcher::key( 'query', $path ) );
		foreach ( $keys as $key ) {
			if ( isset( $this->by_key[ $key ] ) && $this->by_key[ $key ] !== $ignore_id ) {
				return $this->rules[ $this->by_key[ $key ] ];
			}
			if ( $key === $extra_key ) {
				return $extra;
			}
		}

		return null;
	}

	/**
	 * The first rule added whose target the candidate would catch.
	 *
	 * @param array<string, mixed> $candidate The rule being checked.
	 * @param int|null             $ignore_id A rule to leave out.
	 * @return array<string, mixed>|null
	 */
	public function leading_to( array $candidate, ?int $ignore_id = null ): ?array {
		$wild   = 'wildcard' === $candidate['match'];
		$prefix = $wild ? Matcher::wildcard_prefix( $candidate['source'] ) : $candidate['source'];
		$folder = rtrim( $prefix, '/' ) . '/';
		$best   = null;
		$order  = PHP_INT_MAX;
		foreach ( $wild ? $this->by_target : array_intersect_key( $this->by_target, array( $prefix => true ) ) as $path => $ids ) {
			if ( $wild && $path !== $prefix && 0 !== strpos( (string) $path, $folder ) ) {
				continue;
			}
			foreach ( $ids as $id => $seq ) {
				if ( $id !== $ignore_id && $seq < $order ) {
					$best  = $id;
					$order = $seq;
				}
			}
		}

		return null === $best ? null : $this->rules[ $best ];
	}
}
