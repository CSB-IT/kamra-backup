<?php
/**
 * The job table of the file store (Store\Jobs's API without SQLite,
 * GitLab #120): a document per job with its JSON, and an index document
 * of the jobs (id, kind, state, created, finished, current) that the
 * queries sort; Store\Jobs::KEEP finished jobs are kept, as there.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

use KamraBackup\Job\Job;
use KamraBackup\Store\Jobs as SqlJobs;

/**
 * Jobs on files.
 */
final class Jobs {

	/** @var FileDb */
	private $db;

	public function __construct( FileDb $db ) {
		$this->db = $db;
	}

	/**
	 * @return array<int,array{id:string,kind:string,state:string,created:int,finished:?int,current:int}>
	 */
	private function index(): array {
		$d = $this->db->doc( 'jobs' );
		return is_array( $d ) ? $d : array();
	}

	private static function doc( string $id ): string {
		return 'job.' . md5( $id );
	}

	private function load( string $id ): ?Job {
		$d = $this->db->doc( self::doc( $id ) );
		return is_string( $d ) ? Job::from_json( FileDb::unbin( $d ) ) : null;
	}

	public function current(): ?Job {
		foreach ( $this->index() as $e ) {
			if ( 1 === $e['current'] ) {
				return $this->load( $e['id'] );
			}
		}
		return null;
	}

	public function get( string $id ): ?Job {
		foreach ( $this->index() as $e ) {
			if ( $e['id'] === $id ) {
				return $this->load( $id );
			}
		}
		return null;
	}

	public function save( Job $job, bool $make_current = false ): void {
		$this->db->atomic(
			function () use ( $job, $make_current ) {
				$index = $this->index();
				$was   = $index;
				$found = false;
				foreach ( $index as $i => $e ) {
					if ( $make_current ) {
						$index[ $i ]['current'] = 0;
					}
					if ( $e['id'] === $job->id() ) {
						$found                   = true;
						$index[ $i ]['kind']     = $job->kind();
						$index[ $i ]['state']    = $job->state();
						$index[ $i ]['finished'] = 0 === $job->finished_at() ? null : $job->finished_at();
						if ( $make_current ) {
							$index[ $i ]['current'] = 1;
							$index[ $i ]['created'] = $job->created();
						}
					}
				}
				if ( ! $found ) {
					$index[] = array(
						'id'       => $job->id(),
						'kind'     => $job->kind(),
						'state'    => $job->state(),
						'created'  => $job->created(),
						'finished' => 0 === $job->finished_at() ? null : $job->finished_at(),
						'current'  => $make_current ? 1 : 0,
					);
				}
				if ( $make_current ) {
					$old = array();
					foreach ( $index as $i => $e ) {
						if ( 0 === $e['current'] ) {
							$old[ $i ] = $e;
						}
					}
					uasort( $old, array( self::class, 'newest_first' ) );
					foreach ( array_slice( $old, SqlJobs::KEEP, null, true ) as $i => $e ) {
						$this->db->put_doc( self::doc( $e['id'] ), null );
						unset( $index[ $i ] );
					}
					$index = array_values( $index );
				}
				if ( $index !== $was ) {
					$this->db->put_doc( 'jobs', $index );
				}
				$this->db->put_doc( self::doc( $job->id() ), FileDb::bin( $job->to_json() ) );
			}
		);
	}

	/**
	 * ORDER BY created DESC, id DESC.
	 *
	 * @param array<string,mixed> $a
	 * @param array<string,mixed> $b
	 */
	public static function newest_first( array $a, array $b ): int {
		$c = (int) $b['created'] <=> (int) $a['created'];
		return 0 !== $c ? $c : strcmp( (string) $b['id'], (string) $a['id'] );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function of_kind( string $kind ): array {
		$out = array();
		foreach ( $this->index() as $e ) {
			if ( '' === $kind || $e['kind'] === $kind ) {
				$out[] = $e;
			}
		}
		return $out;
	}

	/**
	 * @return Job[]
	 */
	public function recent( string $kind, int $limit, int $offset = 0 ): array {
		$all = $this->of_kind( $kind );
		usort( $all, array( self::class, 'newest_first' ) );
		$out = array();
		foreach ( array_slice( $all, max( 0, $offset ), max( 0, $limit ) ) as $e ) {
			$job = $this->load( $e['id'] );
			if ( null !== $job ) {
				$out[] = $job;
			}
		}
		return $out;
	}

	public function count( string $kind ): int {
		return count( $this->of_kind( $kind ) );
	}

	public function last_with_state( string $state, string $kind ): ?Job {
		$best = null;
		foreach ( $this->of_kind( $kind ) as $e ) {
			if ( $e['state'] === $state && ( null === $best || (int) $e['finished'] > (int) $best['finished'] ) ) {
				$best = $e;
			}
		}
		return null === $best ? null : $this->load( $best['id'] );
	}
}
