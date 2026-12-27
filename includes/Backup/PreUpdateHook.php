<?php
/**
 * The WordPress glue of the backup before automatic updates (GitLab #115,
 * #466–#468; docs/PLUGIN.md "Backup before automatic updates"): the actions
 * pre_auto_update, upgrader_process_complete and automatic_updates_complete
 * around the WordPress-free PreUpdate, and the last outcome for Settings.
 * One instance per request (Plugin::pre_update): the first automatic update
 * of the request asks for the backup, and only a request that asked closes
 * the fence.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

use KamraBackup\Job\TimeBudget;
use KamraBackup\Plugin;
use KamraBackup\Wire;

/**
 * Pre-update backup hooks.
 */
final class PreUpdateHook {

	/** @var Plugin */
	private $plugin;
	/** @var bool the first automatic update of this request asked for the backup */
	private $asked = false;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register(): void {
		add_action( 'pre_auto_update', array( $this, 'before_auto_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'after_auto_update_item' ), 10, 0 );
		add_action( 'automatic_updates_complete', array( $this, 'after_auto_updates' ), 10, 0 );
	}

	/**
	 * The action pre_auto_update: before the first automatic core, plugin or
	 * theme update of a run, ask the service for a backup and wait for it
	 * (PreUpdate: at most pre_update_wait, 120 s by default, within PHP's
	 * time limit; the update goes ahead whatever happens). The run's later
	 * updates follow that backup.
	 *
	 * @param string $type 'core', 'plugin', 'theme' or 'translation'
	 * @param mixed  $item the update offer (WordPress's)
	 */
	public function before_auto_update( $type, $item = null ): void {
		if ( $this->asked || ! in_array( $type, PreUpdate::TYPES, true ) || ! $this->plugin->settings()['pre_update'] ) {
			return;
		}
		$this->asked = true;
		try {
			if ( ! $this->plugin->state_ok() || ! $this->plugin->pairing()->is_paired() ) {
				return;
			}
			$client = $this->plugin->client();
			$limit  = (int) ini_get( 'max_execution_time' );
			$start  = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
			$wait   = PreUpdate::wait(
				(float) $this->plugin->config()->get( 'pre_update_wait' ),
				$limit,
				TimeBudget::can_extend(),
				static function () use ( $start ) {
					return microtime( true ) - $start;
				},
				static function ( int $seconds ) {
					return @set_time_limit( $seconds ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,Squiz.PHP.DiscouragedFunctions.Discouraged -- the update must not die of our wait; when refused, budget() keeps the wait within the limit
				}
			);
			$until  = microtime( true ) + $wait;
			$pre    = new PreUpdate(
				$this->file(),
				static function ( int $timeout ) use ( $client ) {
					$r = $client->request_backup( wp_generate_uuid4(), Wire::BACKUP_PRE_UPDATE, $timeout );
					return array(
						'job_id'  => (string) $r['job_id'],
						'created' => ! empty( $r['created'] ),
					);
				},
				static function ( string $job_id, int $timeout ) use ( $client ) {
					return (string) $client->job( $job_id, $timeout )['state'];
				},
				static function () {
					return microtime( true );
				},
				function ( float $s ) use ( $until, $limit ) {
					// a site that asks for its steps asks while the update waits
					// (GitLab #122); the steps it runs here set PHP's limit to
					// their own, so the update gets its time back
					if ( $this->plugin->asking()->while_waiting( $s, $until - microtime( true ) ) && TimeBudget::can_extend() ) {
						@set_time_limit( $limit > 0 ? (int) ceil( max( 0, $until - microtime( true ) ) ) + max( $limit, 300 ) : 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,Squiz.PHP.DiscouragedFunctions.Discouraged -- as above
					}
				}
			);
			$pre->run( (string) $type, self::update_name( (string) $type, $item ), $wait );
		} catch ( \Throwable $e ) {
			unset( $e ); // never stop an update (the state directory or the store is broken: the admin notice says so)
		}
	}

	/**
	 * The action upgrader_process_complete: an item was upgraded; a fence of
	 * this run's backup lasts a while longer (PreUpdate::close).
	 */
	public function after_auto_update_item(): void {
		$this->close( false );
	}

	/**
	 * The action automatic_updates_complete: the run's updates are done; the
	 * fence's window ends now.
	 */
	public function after_auto_updates(): void {
		$this->close( true );
	}

	private function close( bool $done ): void {
		if ( ! $this->asked ) {
			return; // nothing of ours in this request
		}
		try {
			PreUpdate::close( $this->file(), time(), $done );
		} catch ( \Throwable $e ) {
			unset( $e ); // the fence's cap ends it
		}
	}

	/**
	 * The state file (PreUpdate::FILE in the state directory).
	 *
	 * @throws \RuntimeException When the state directory is not usable.
	 */
	public function file(): PreUpdateFile {
		return new PreUpdateFile( $this->plugin->require_state() . '/' . PreUpdate::FILE );
	}

	/**
	 * What an automatic update updates, for the record: the plugin's file,
	 * the theme's directory or the new WordPress version.
	 *
	 * @param mixed $item
	 */
	public static function update_name( string $type, $item ): string {
		$field = array(
			'plugin' => 'plugin',
			'theme'  => 'theme',
			'core'   => 'current',
		);
		if ( ! isset( $field[ $type ] ) || ! is_object( $item ) || ! isset( $item->{$field[ $type ]} ) || ! is_scalar( $item->{$field[ $type ]} ) ) {
			return '';
		}
		return (string) $item->{$field[ $type ]};
	}

	/**
	 * The last backup before an automatic update (Settings), or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function last(): ?array {
		try {
			return $this->plugin->state_ok() ? $this->file()->last() : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
