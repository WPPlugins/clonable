<?php

namespace Clonable\Services;

use Clonable\Objects\Notification;

defined('ABSPATH') || exit;

/**
 * Generic migration service for Clonable plugin upgrades that can be called by any module.
 *
 * Modules register migration callbacks that should run once after the Clonable plugin is updated.
 * On `upgrader_process_complete` (where the OLD plugin code is still active) the service sets a
 * transient. On the next `admin_init` (where the NEW plugin code is active) the registered
 * migrations are executed, gated by a minimum CLONABLE_VERSION and followed by an
 * admin notification.
 */
class MigrationService {

	private const TRANSIENT_KEY = 'clonable_needs_migration';
	private array $migrations   = array();

	// Set singleton pattern in order to prevent duplicate MigrationService objects in concurrency
	private static ?MigrationService $instance = null;
	public static function instance(): MigrationService {
		if (self::$instance === null) {
			self::$instance = new MigrationService();
		}
		return self::$instance;
	}

	private function __construct() {
		/** @see https://developer.wordpress.org/reference/hooks/upgrader_process_complete/ */
		/** @see https://developer.wordpress.org/reference/hooks/admin_init/ */
		add_action('upgrader_process_complete', array($this, 'schedule_migrations'), 10, 2);
		add_action('admin_init', array($this, 'run_pending_migrations'));
	}

	/**
	 * Register a migration to run after a Clonable plugin update.
	 *
	 * @param callable    $callback Function executed once the new plugin version is active.
	 * @param string      $min_version only run when CLONABLE_VERSION is >= this version. Defaults to '0' (always).
	 * @param string|null $success_notice Optional message displayed via Notification on success.
	 * @return void
	 */
	public function register_migration(callable $callback, string $min_version = '0', ?string $success_notice = null): void {
		$this->migrations[] = array(
			'callback'       => $callback,
			'min_version'    => $min_version,
			'success_notice' => $success_notice,
		);
	}

	/**
	 * Hooked to upgrader_process_complete. When the Clonable plugin is updated, sets a transient
	 * so the registered migrations run on the next admin page load (with the NEW plugin code active).
	 *
	 * Note: When this hook fires, the OLD version of the plugin code is still running.
	 *
	 * @param object $upgrader_object the WP_Upgrader instance. Unused here but required by the hook signature (accepted_args = 2).
	 * @param array  $options  the options passed to the upgrader.
	 * @return void
	 */
	public function schedule_migrations($upgrader_object, $options): void {
		if (($options['action'] ?? '') !== 'update' || ($options['type'] ?? '') !== 'plugin') {
			return;
		}

		foreach (($options['plugins'] ?? array()) as $plugin) {
			if ($plugin === CLONABLE_PLUGIN_BASE) {
				/** @see https://developer.wordpress.org/reference/functions/set_transient/ */
				set_transient(self::TRANSIENT_KEY, true, 86400); // 1 day in seconds
				break;
			}
		}
	}

	/**
	 * Hooked to admin_init. If a migration was scheduled, run all registered migrations whose
	 * min_version is met by the active CLONABLE_VERSION. Notifications are emitted per migration.
	 *
	 * @return void
	 */
	public function run_pending_migrations(): void {
		if (!get_transient(self::TRANSIENT_KEY) || !defined('CLONABLE_VERSION')) {
			return;
		}

		$any_migrations_eligible = false;

		foreach ($this->migrations as $migration) {

			if (version_compare(CLONABLE_VERSION, $migration['min_version'], '<')) {
				continue;
			}
			$any_migrations_eligible = true;

			try {
				call_user_func($migration['callback']);

				if (!empty($migration['success_notice'])) {
					Notification::add_notification($migration['success_notice'], 'success');
				}
			} catch (\Throwable $e) {
				// Log and continue so one failing migration doesn't block other registered migrations
				// or leave the transient, preventing re-run.
				error_log('[Clonable] Migration failed: ' . $e->getMessage());
			}
		}

		// Only clear the transient when at least one migration's version gate was met. If all
		// registered migrations require a higher CLONABLE_VERSION than the active one, leave the
		// transient in place so they can run on a future admin_init once the version is bumped.
		if ($any_migrations_eligible) {
			/** @see https://developer.wordpress.org/reference/functions/delete_transient/ */
			delete_transient(self::TRANSIENT_KEY);
		}
	}
}
