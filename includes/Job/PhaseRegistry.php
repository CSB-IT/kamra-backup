<?php
/**
 * The one place that lists a job kind's phases, in order, with their
 * factories.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use InvalidArgumentException;
use KamraBackup\Backup;
use KamraBackup\Restore;

/**
 * Phase registry.
 */
final class PhaseRegistry {

	/** @var array<string,array<string,callable(Context):Phase>> kind => name => factory */
	private $kinds = array();

	/**
	 * @param array<string,callable(Context):Phase> $phases name => factory, in order
	 */
	public function add_kind( string $kind, array $phases ): void {
		$this->kinds[ $kind ] = $phases;
	}

	/**
	 * The backup job: open the run, files (scan, hash, delta, upload), the
	 * database, commit. The restore job (WP 2.1): plan, download, import the
	 * database into temp tables, then the destructive steps close together:
	 * place the files, swap the tables; then the views and triggers
	 * (#857) and, after a fresh restore, the recovery.
	 */
	public static function standard(): self {
		$r = new self();
		$r->add_kind(
			Job::KIND_BACKUP,
			array(
				'start'  => static function ( Context $c ) {
					return new Backup\StartPhase( $c );
				},
				'scan'   => static function ( Context $c ) {
					return new Backup\ScanPhase( $c );
				},
				'hash'   => static function ( Context $c ) {
					return new Backup\HashPhase( $c );
				},
				'delta'  => static function ( Context $c ) {
					return new Backup\DeltaPhase( $c );
				},
				'upload' => static function ( Context $c ) {
					return new Backup\UploadPhase( $c );
				},
				'db'     => static function ( Context $c ) {
					return new Backup\DbPhase( $c );
				},
				'commit' => static function ( Context $c ) {
					return new Backup\CommitPhase( $c );
				},
			)
		);
		$r->add_kind(
			Job::KIND_RESTORE,
			array(
				'plan'       => static function ( Context $c ) {
					return new Restore\PlanPhase( $c );
				},
				'download'   => static function ( Context $c ) {
					return new Restore\DownloadPhase( $c );
				},
				'db_import'  => static function ( Context $c ) {
					return new Restore\DbImportPhase( $c );
				},
				'db_adapt'   => static function ( Context $c ) {
					return new Restore\DbAdaptPhase( $c );
				},
				'files'      => static function ( Context $c ) {
					return new Restore\FileSwapPhase( $c );
				},
				'db_swap'    => static function ( Context $c ) {
					return new Restore\DbSwapPhase( $c );
				},
				'db_objects' => static function ( Context $c ) {
					return new Restore\DbObjectsPhase( $c );
				},
				'recover'    => static function ( Context $c ) {
					return new Restore\RecoverPhase( $c );
				},
			)
		);
		return $r;
	}

	/**
	 * A copy without the named phases (tests run file-only jobs).
	 */
	public function without( string $kind, string ...$names ): self {
		$r                 = clone $this;
		$r->kinds[ $kind ] = array_diff_key( $r->kinds[ $kind ], array_flip( $names ) );
		return $r;
	}

	/**
	 * @return string[]
	 */
	public function phases( string $kind ): array {
		if ( ! isset( $this->kinds[ $kind ] ) ) {
			throw new InvalidArgumentException( "unknown job kind {$kind}" );
		}
		return array_keys( $this->kinds[ $kind ] );
	}

	public function create( string $kind, string $phase, Context $ctx ): Phase {
		if ( ! isset( $this->kinds[ $kind ][ $phase ] ) ) {
			throw new InvalidArgumentException( "unknown phase {$kind}/{$phase}" );
		}
		return call_user_func( $this->kinds[ $kind ][ $phase ], $ctx );
	}
}
