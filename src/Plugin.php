<?php
/**
 * Plugin entry point.
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Diagnostics::register();
		RequestHandler::register();
		LogPruner::register();
		RestApi::register();
		RulesScreen::register();
		LogScreen::register();
		ToolsTab::register();
		SettingsTab::register();
		Privacy::register();
		AddressWatcher::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-redirects', Cli::class );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfredir_loaded' );
	}
}
