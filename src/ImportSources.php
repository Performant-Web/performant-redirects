<?php
/**
 * The plugins we can import rules from (SPEC §9 ImportSources).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * One list, so a new importer is one class and one line here. Each class has the shape of
 * RedirectionImporter: available(), check(), label(), missing_message(). Detection runs only
 * on the Tools tab, the command and the import routes, never on a front-end request.
 */
final class ImportSources {

	/**
	 * Importer classes by slug, in the order the Tools tab shows them.
	 *
	 * @return array<string, class-string<RedirectionImporter|Wp301RedirectsImporter|Simple301Importer|SafeRedirectManagerImporter>>
	 */
	public static function all(): array {
		return array(
			'redirection'           => RedirectionImporter::class,
			'wp-301-redirects'      => Wp301RedirectsImporter::class,
			'simple-301-redirects'  => Simple301Importer::class,
			'safe-redirect-manager' => SafeRedirectManagerImporter::class,
		);
	}

	/**
	 * The importer for a slug, or null.
	 *
	 * @param string $slug The source's slug.
	 * @return class-string<RedirectionImporter|Wp301RedirectsImporter|Simple301Importer|SafeRedirectManagerImporter>|null
	 */
	public static function get( string $slug ): ?string {
		return self::all()[ $slug ] ?? null;
	}

	/**
	 * The message for a slug we do not know.
	 *
	 * @return string
	 */
	public static function unknown_message(): string {
		return 'Unknown source. Use one of: ' . implode( ', ', array_keys( self::all() ) ) . '.';
	}
}
