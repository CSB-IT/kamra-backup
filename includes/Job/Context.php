<?php
/**
 * Services shared by the phases of one tick, injected (no static state):
 * the main store and its repositories, the tunables, the site environment,
 * the server client (created on first use), the hooks and the temp
 * directory.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use KamraBackup\Backup\Environment;
use KamraBackup\Config;
use KamraBackup\Protocol\Client;
use KamraBackup\State\StateDir;
use KamraBackup\Store\DbRanges;
use KamraBackup\Store\DbTables;
use KamraBackup\Store\Jobs;
use KamraBackup\Store\Kv;
use KamraBackup\Store\Manifest;
use KamraBackup\Store\RestoreState;
use KamraBackup\Store\ScanTable;
use KamraBackup\Store\Store;

/**
 * Tick context.
 */
final class Context {

	/** @var Store */
	public $store;
	/** @var Config */
	public $config;
	/** @var Environment */
	public $env;
	/** @var Hooks */
	public $hooks;
	/** @var callable():Client */
	private $client_factory;
	/** @var Client|null */
	private $client;
	/** @var string */
	private $tmp;
	/** @var array<string,object> */
	private $repos = array();

	/**
	 * @param callable():Client $client_factory
	 */
	public function __construct( Store $store, Config $config, Environment $env, callable $client_factory, string $tmp_dir, ?Hooks $hooks = null ) {
		$this->store          = $store;
		$this->config         = $config;
		$this->env            = $env;
		$this->client_factory = $client_factory;
		$this->tmp            = rtrim( $tmp_dir, '/' );
		$this->hooks          = null === $hooks ? new NoHooks() : $hooks;
	}

	public function client(): Client {
		if ( null === $this->client ) {
			$this->client = call_user_func( $this->client_factory );
		}
		return $this->client;
	}

	public function now(): int {
		return time();
	}

	/**
	 * A directory for temp files below the state directory (created 0700).
	 */
	public function tmp( string $sub ): string {
		$dir = $this->tmp . '/' . $sub;
		if ( ! is_dir( $dir ) ) {
			$old = umask( 0077 );
			@mkdir( $dir, 0700, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- private 0700 state directory, see above
			umask( $old );
		}
		return $dir;
	}

	/**
	 * A file of the state directory itself (the temp directory's parent),
	 * e.g. Backup\PreUpdate::FILE.
	 */
	public function state_file( string $name ): string {
		return dirname( $this->tmp ) . '/' . $name;
	}

	/**
	 * Remove every temp file (job start, end, reset), also what end_tmp()
	 * left of a job whose process was killed.
	 */
	public function clean_tmp(): void {
		$names = @scandir( dirname( $this->tmp ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		foreach ( false === $names ? array() : $names as $n ) {
			if ( 0 === strpos( $n, basename( $this->tmp ) . '-' ) ) {
				StateDir::remove( dirname( $this->tmp ) . '/' . $n );
			}
		}
		StateDir::remove( $this->tmp );
	}

	/**
	 * Remove $job's temp files before its end is saved, which may need their
	 * room. A restore's get another name first, in one rename, with the
	 * reason of its end among them: while a directory of that name is there
	 * (ended; until the next clean_tmp()) the restore does not go on, as it
	 * would take what a killed removal left for the whole (GitLab #1286).
	 */
	public function end_tmp( Job $job ): void {
		$end = $this->end_dir( $job );
		if ( '' !== $end ) {
			// phpcs:disable WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions -- the plugin's own directory; a full disk has no room for the reason
			@file_put_contents( $this->tmp . '/why', $job->error_code() . "\n" . $job->error_message() );
			@rename( $this->tmp, $end );
			// phpcs:enable
			foreach ( array( 'restore', 'units', 'trash' ) as $sub ) {
				StateDir::remove( $end . '/' . $sub );
			}
		}
		StateDir::remove( $this->tmp );
	}

	/** Why $job, which runs, has ended: the removal of its temp files began. Null when it did not. */
	public function ended( Job $job ): ?Failure {
		$end = $this->end_dir( $job );
		if ( '' === $end || ! is_dir( $end ) ) {
			return null;
		}
		$why = explode( "\n", (string) @file_get_contents( $end . '/why' ), 2 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions -- a local file
		return '' !== $why[0] && isset( $why[1] ) ? new Failure( $why[0], $why[1] )
			: new Failure( Failure::RESTORE_FILES, 'the restore had ended, and its process was stopped before it could say so: what it had downloaded and made is gone' );
	}

	/** The name of a restore's temp directory once the restore ends; '' before its plan began, and for a backup. */
	private function end_dir( Job $job ): string {
		return null === $job->run( 'tok' ) ? '' : $this->tmp . '-' . $job->run( 'tok' );
	}

	/**
	 * Persist $job together with every row written since the last
	 * checkpoint, then open a new transaction.
	 */
	public function checkpoint( Job $job ): void {
		$job->touch( $this->now() );
		$this->jobs()->save( $job );
		$this->store->commit();
		$this->store->begin();
		$this->hooks->checkpointed( $job, $job->phase() );
	}

	public function kv(): Kv {
		return $this->repo( Kv::class );
	}

	public function jobs(): Jobs {
		return $this->repo( Jobs::class );
	}

	public function scan(): ScanTable {
		return $this->repo( ScanTable::class );
	}

	public function manifest(): Manifest {
		return $this->repo( Manifest::class );
	}

	public function ranges(): DbRanges {
		return $this->repo( DbRanges::class );
	}

	public function restore(): RestoreState {
		return $this->repo( RestoreState::class );
	}

	public function tables(): DbTables {
		return $this->repo( DbTables::class );
	}

	/**
	 * @template T
	 * @param class-string<T> $cls
	 * @return T
	 */
	private function repo( string $cls ) {
		if ( ! isset( $this->repos[ $cls ] ) ) {
			$this->repos[ $cls ] = new $cls( $this->store );
		}
		return $this->repos[ $cls ];
	}
}
