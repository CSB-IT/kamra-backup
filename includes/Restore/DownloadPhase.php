<?php
/**
 * Downloads the files that differ (and the database files) into the
 * private temp directory below the state directory, in signed chunks
 * (restore/file), resumable per chunk: the bytes received so far are
 * recorded with the checkpoint, and a file longer than that (a tick died
 * after writing) is cut back. A complete file must match the listing's
 * sha256; a mismatch downloads it again once, then fails the job.
 *
 * The sha256 is computed as the chunks arrive (GitLab #554), so a large
 * file is never read again in one go after its last chunk, which a tick
 * could not finish: on PHP >= 8.0 the hash state (a serialised
 * HashContext) is kept in the cursor with the bytes received. Where it
 * cannot be kept (PHP 7.4, a download that spans ticks), the complete file
 * is hashed within the deadline (FileHash), deferred to the next tick when
 * cut; a file that cannot be hashed even with a whole tick is accepted on
 * its chunks, each signed by the service over its bytes, with a warning
 * (restore_download_unverified).
 *
 * Before the first byte the free space of the temp directory is checked
 * against what is still to come (PLAN §6.1).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- private temp files below the 0700 state directory, written in chunks as the PHP user
// phpcs:disable WordPress.PHP.NoSilencedErrors -- failures are reported by return value
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Host;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Store\RestoreState;
use KamraBackup\Wire;
use KamraBackup\Wire\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * The download phase.
 */
final class DownloadPhase implements Phase {

	/** Bytes per request (the server allows up to Wire::MAX_RESTORE_CHUNK). */
	const CHUNK = 4194304;

	/** @var bool|null tests: whether to keep the hash across ticks (null: as the PHP version allows) */
	private static $resume_hash;

	/** Whether a HashContext can be kept across ticks (serialisable on PHP >= 8.0). */
	public static function can_resume_hash(): bool {
		return null === self::$resume_hash ? PHP_VERSION_ID >= 80000 : self::$resume_hash;
	}

	/**
	 * Tests: keep the hash across ticks or not (false: as on PHP 7.4);
	 * null restores the default.
	 */
	public static function set_resume_hash( ?bool $on ): void {
		self::$resume_hash = null === $on ? null : ( $on && PHP_VERSION_ID >= 80000 );
	}

	/** @var Context */
	private $ctx;
	/** @var RestoreState */
	private $rs;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
		$this->rs  = $ctx->restore();
	}

	/**
	 * The temp file of an item.
	 */
	public static function tmp_file( Context $ctx, int $id ): string {
		return $ctx->tmp( 'restore' ) . '/' . $id;
	}

	public function step( Job $job, Deadline $deadline ): bool {
		if ( ! $job->cursor( 'space_checked' ) ) {
			// downloads plus the unchanged files copied into whole-directory swaps (L4)
			$need = $this->rs->fetch_bytes() + $this->rs->unit_copy_bytes();
			$free = Host::free_space( $this->ctx->tmp( 'restore' ) );
			if ( null !== $free && $free < $need * 1.1 + 64 * 1024 * 1024 ) {
				throw new Failure( Failure::RESTORE_NO_SPACE, sprintf( 'the restore needs %d bytes of temp space, %d are free', $need, (int) $free ) );
			}
			foreach ( LinkedDirs::bytes_elsewhere( $job, $this->rs, Setup::fs( $this->ctx, $job ), $this->ctx->tmp( 'restore' ) ) as $need ) {
				$free = Host::free_space( $need['dir'] );
				if ( null !== $free && $free < $need['bytes'] * 1.1 ) {
					throw new Failure( Failure::RESTORE_NO_SPACE, sprintf( 'the restore needs %d bytes in the directory %s, %d are free', $need['bytes'], $need['dir'], (int) $free ) );
				}
			}
			$job->set_cursor( 'space_checked', true );
		}
		$client = $this->ctx->client();
		// The tick begins with this step (an unfinished one ends the tick),
		// so the first item it takes had the whole tick: a hash the deadline
		// cut is taken first (hash_deferred), before a lower id.
		$deferred = $job->cursor( 'hash_deferred' );
		$first    = true;
		while ( ! $deadline->expired() ) {
			$batch = $this->rs->to_fetch( 50, null === $deferred ? null : (int) $deferred );
			if ( ! $batch ) {
				return true;
			}
			foreach ( $batch as $it ) {
				if ( $deadline->expired() ) {
					return false;
				}
				$began = $first;
				$first = false;

				$file = self::tmp_file( $this->ctx, $it['id'] );
				$got  = $it['got'];
				$hash = $this->hash_state( $job, $it );
				$fh   = @fopen( $file, 'c' );
				if ( false === $fh || ! ftruncate( $fh, $got ) || -1 === fseek( $fh, $got ) ) {
					throw new RuntimeException( 'restore: cannot write the temp file of ' . Paths::display_path( $it['path'] ) );
				}
				try {
					while ( $got < $it['size'] && ! $deadline->expired() ) {
						$len  = min( self::CHUNK, $it['size'] - $got );
						$data = $client->restore_chunk( $it['area'], $it['path'], $job->id(), $got, $len );
						if ( '' === $data || strlen( $data ) > $len || strlen( $data ) !== fwrite( $fh, $data ) || ! fflush( $fh ) ) {
							throw new RuntimeException( 'restore: short read or write for ' . Paths::display_path( $it['path'] ) );
						}
						$got += strlen( $data );
						if ( null !== $hash ) {
							hash_update( $hash, $data );
							$this->keep_hash( $job, (int) $it['id'], $got, $hash );
						}
						$this->rs->set_got( $it['id'], $got );
						$job->count( 'restore_bytes_downloaded', strlen( $data ) );
						$job->work();
						$this->ctx->checkpoint( $job );
					}
				} finally {
					fclose( $fh );
				}
				if ( $got < $it['size'] ) {
					return false;
				}
				$sha = null !== $hash ? hash_final( $hash ) : $this->hash_file( $job, $it, $file, $deadline, $began );
				if ( null === $sha ) {
					return false; // hashed first thing next tick
				}
				$job->set_cursor( 'hash_' . $it['id'], null );
				if ( '' !== $sha && $sha !== $it['sha256'] ) {
					$this->rs->set_got( $it['id'], 0 );
					$bad = (int) $job->cursor( 'mismatch_' . $it['id'], 0 ) + 1;
					$job->set_cursor( 'mismatch_' . $it['id'], $bad );
					$this->ctx->checkpoint( $job );
					if ( $bad >= 2 ) {
						throw new Failure( Failure::RESTORE_CORRUPT, 'the download of ' . Paths::display_path( $it['path'] ) . ' does not match its sha256' );
					}
					continue;
				}
				$this->rs->set_fetched( $it['id'] );
				$job->count( 'restore_files_downloaded' );
				$this->ctx->checkpoint( $job );
			}
		}
		return false;
	}

	/**
	 * The running hash of an item's bytes so far: a new one for a download
	 * that starts, the one kept in the cursor for the bytes received, or
	 * null (the complete file is hashed then).
	 *
	 * @param array<string,mixed> $it
	 * @return \HashContext|null
	 */
	private function hash_state( Job $job, array $it ) {
		if ( 0 === (int) $it['got'] ) {
			return hash_init( 'sha256' );
		}
		$kept = $job->cursor( 'hash_' . $it['id'] );
		if ( ! self::can_resume_hash() || ! is_array( $kept ) || (int) $kept['got'] !== (int) $it['got'] ) {
			return null;
		}
		$ctx = @unserialize( (string) base64_decode( (string) $kept['ctx'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- only a HashContext may be unserialised (base64 in the job cursor)
		return $ctx instanceof \HashContext ? $ctx : null;
	}

	/**
	 * Keep the running hash with the bytes received (checkpointed with
	 * them), where it can be kept.
	 *
	 * @param \HashContext $hash
	 */
	private function keep_hash( Job $job, int $id, int $got, $hash ): void {
		if ( ! self::can_resume_hash() ) {
			return;
		}
		$job->set_cursor(
			'hash_' . $id,
			array(
				'got' => $got,
				'ctx' => base64_encode( serialize( $hash ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a HashContext (PHP >= 8.0), base64 in the job cursor
			)
		);
	}

	/**
	 * The sha256 of a complete download without a running hash (FileHash),
	 * or null when the deadline cut it and the next tick should begin with
	 * it; '' when even a whole tick did not suffice: accepted on its signed
	 * chunks, with a warning. Only a hash deferred so ("hash_deferred" names
	 * its item) that began the tick ($began: the first item the step took)
	 * had the whole tick: one that began later, even with more than half of
	 * the tick left, is deferred when cut.
	 *
	 * @param array<string,mixed> $it
	 */
	private function hash_file( Job $job, array $it, string $file, Deadline $deadline, bool $began ): ?string {
		$deferred = $job->cursor( 'hash_deferred' );
		$whole    = $began && null !== $deferred && (int) $it['id'] === (int) $deferred;
		$sha      = FileHash::sha256( $file, $deadline );
		if ( null === $sha && ! $whole ) {
			$job->set_cursor( 'hash_deferred', (int) $it['id'] );
			$this->ctx->checkpoint( $job );
			return null;
		}
		$job->set_cursor( 'hash_deferred', null );
		if ( null !== $sha ) {
			return '' === $sha ? 'unreadable' : $sha; // unreadable: never a match, downloaded again
		}
		$job->count( 'restore_downloads_unverified' );
		$job->warn( 'restore_download_unverified', $it['path'], 'too large to hash in one tick; each chunk was verified as it arrived' );
		return '';
	}
}
