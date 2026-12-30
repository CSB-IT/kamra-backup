<?php
/**
 * sha256 of every new, changed or audited regular file: the hash the server
 * trusts (PLAN §0). It lets the server skip touched-but-identical files and
 * content it already holds elsewhere.
 *
 * Torn reads: fstat before and after hashing (size, mtime, ctime, inode);
 * if anything moved the hash is discarded and the file re-read, up to
 * MAX_TRIES; a file that never holds still gets no hash and the server
 * hashes what it receives (its upload is guarded the same way). The row
 * keeps the pre-read size and mtime, so a later change is seen by the next
 * scan.
 *
 * Large files are hashed across ticks on PHP >= 8.0 (HashContext is
 * serialisable; only HashContext may be unserialised). On PHP 7.4 a file
 * that does not fit into one full tick is left to the server.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Store\ScanTable;

defined( 'ABSPATH' ) || exit;

/**
 * The hash phase.
 */
final class HashPhase implements Phase {

	const MAX_TRIES = 3;

	/** @var Context */
	private $ctx;
	/** @var Roots */
	private $roots;

	public function __construct( Context $ctx ) {
		$this->ctx   = $ctx;
		$this->roots = Roots::from_env( $ctx->env, $ctx->config->excludes() );
	}

	public static function can_resume(): bool {
		return PHP_VERSION_ID >= 80000;
	}

	public function step( Job $job, Deadline $deadline ): bool {
		$scan  = $this->ctx->scan();
		$buf   = max( 65536, $this->ctx->config->int( 'hash_buffer' ) );
		$first = true; // the first file of a tick has the whole budget
		$since = 0;
		while ( true ) {
			$rows = $scan->to_hash( (int) $job->cursor( 'next_id', 0 ), 500 );
			if ( ! $rows ) {
				return true;
			}
			foreach ( $rows as $row ) {
				$id  = (int) $row['id'];
				$rel = (string) $row['path'];
				$cur = $job->cursor( 'cur' );
				if ( ! is_array( $cur ) || $cur['id'] !== $id ) {
					$cur = self::fresh( $id, 0 );
				}
				while ( true ) {
					$res = $this->hash_file( $this->roots->abs( $rel ), $cur, $buf, $deadline );
					if ( 'moved' !== $res['status'] || ++$cur['tries'] >= self::MAX_TRIES ) {
						break;
					}
					$job->count( 'hash_retries' );
					$cur = self::fresh( $id, $cur['tries'] );
					if ( $deadline->expired() ) {
						$job->set_cursor( 'cur', $cur );
						return false;
					}
				}
				$job->count( 'hash_bytes', $res['bytes'] );
				$job->work( (int) ceil( $res['bytes'] / 1048576 ) );
				if ( 'partial' === $res['status'] ) {
					if ( self::can_resume() ) {
						$job->set_cursor( 'cur', $res['cur'] );
						return false;
					}
					if ( ! $first ) {
						$job->set_cursor( 'next_id', $id ); // retry with a whole tick
						return false;
					}
					$job->count( 'hash_left_to_server' );
					$scan->hash_skipped( $id );
				} elseif ( 'unreadable' === $res['status'] ) {
					$job->warn( 'unreadable', $rel );
					$scan->failed( $id );
				} elseif ( 'moved' === $res['status'] ) {
					$job->warn( 'changing', $rel, 'no stable read for hashing' );
					$scan->hash_skipped( $id );
				} else {
					$state   = (int) $row['state'];
					$audited = ScanTable::AUDIT === $state;
					if ( $audited ) {
						$state = $res['sha'] === $row['prev_sha'] ? ScanTable::UNCHANGED : ScanTable::CHANGED;
						if ( ScanTable::CHANGED === $state ) {
							$job->count( 'audit_mismatch' );
							$job->warn( 'audit_mismatch', $rel, 'content changed without a size or mtime change' );
						}
					}
					$mtime = max( ScanPhase::MTIME_MIN, min( ScanPhase::MTIME_MAX, $res['pre']['mtime'] ) );
					$scan->hashed( $id, $res['sha'], $res['pre']['size'], $mtime, $state, $audited );
					$job->count( 'hash_files' );
				}
				$job->set_cursor( 'cur', null );
				$job->set_cursor( 'next_id', $id + 1 );
				$first  = false;
				$since += $res['bytes'] + 4096;
				if ( $since > 64 * 1048576 ) {
					$this->ctx->checkpoint( $job );
					$since = 0;
				}
				if ( $deadline->expired() ) {
					return false;
				}
			}
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function fresh( int $id, int $tries ): array {
		return array(
			'id'     => $id,
			'offset' => 0,
			'ctx'    => null,
			'pre'    => null,
			'tries'  => $tries,
		);
	}

	/**
	 * Hash from the cursor position until EOF or the deadline.
	 *
	 * @param array<string,mixed> $cur
	 * @return array<string,mixed> status: done | partial | moved | unreadable
	 */
	private function hash_file( string $abs, array $cur, int $buf, Deadline $deadline ): array {
		$fh = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		if ( false === $fh ) {
			return array(
				'status' => 'unreadable',
				'bytes'  => 0,
			);
		}
		$now = FileStat::of( $fh );
		$pre = is_array( $cur['pre'] ) ? array_map( 'intval', $cur['pre'] ) : $now;
		if ( ! FileStat::same( $pre, $now ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return array(
				'status' => 'moved',
				'bytes'  => 0,
			);
		}
		$ctx = null;
		if ( null !== $cur['ctx'] ) {
			$ctx = @unserialize( (string) base64_decode( (string) $cur['ctx'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions,WordPress.PHP.NoSilencedErrors
		}
		$off = (int) $cur['offset'];
		if ( ! ( $ctx instanceof \HashContext ) ) {
			$ctx = hash_init( 'sha256' );
			$off = 0;
		}
		if ( $off > 0 ) {
			fseek( $fh, $off );
		}
		$read = 0;
		while ( ! feof( $fh ) ) {
			$data = fread( $fh, $buf ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $data || '' === $data ) {
				break;
			}
			hash_update( $ctx, $data );
			$read += strlen( $data );
			if ( $deadline->expired() && $off + $read < $pre['size'] ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$out = array(
					'status' => 'partial',
					'bytes'  => $read,
				);
				if ( self::can_resume() ) {
					$out['cur'] = array(
						'id'     => $cur['id'],
						'offset' => $off + $read,
						'ctx'    => base64_encode( serialize( $ctx ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
						'pre'    => $pre,
						'tries'  => $cur['tries'],
					);
				}
				return $out;
			}
		}
		$post = FileStat::of( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! FileStat::same( $pre, $post ) || $off + $read !== $pre['size'] ) {
			return array(
				'status' => 'moved',
				'bytes'  => $read,
			);
		}
		return array(
			'status' => 'done',
			'sha'    => hash_final( $ctx ),
			'pre'    => $pre,
			'bytes'  => $read,
		);
	}
}
