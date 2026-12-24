<?php
/**
 * The committed manifest of the file store (Store\Manifest's API without
 * SQLite, GitLab #120): fixed-size records numbered from 1 in a records
 * file, their paths and link targets in a heap file, and a hash index of
 * the paths. A path that goes is marked dead in place; when the dead
 * outnumber the living (and at least 1,024 are dead), promote() writes
 * the live records anew. The files carry a generation number in their
 * names, which every rewrite and clear() increases, so a scan's record
 * ids (Scan::put) are known to belong to the manifest they came from.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;

/**
 * Manifest on files.
 */
final class Manifest {

	const REC = 128;

	/** @var FileDb */
	private $db;
	/** @var Scan|null */
	private $scan;
	/** @var array{0:string,1:int,2:int}|null the last path looked up, its id and the transaction */
	private $last;

	public function __construct( FileDb $db ) {
		$this->db = $db;
	}

	public function attach( Scan $scan ): void {
		$this->scan = $scan;
	}

	/**
	 * The generation of the files: a scan's record ids are valid only for
	 * the generation it began with.
	 */
	public function gen(): int {
		return (int) $this->db->meta( 'm.gen' );
	}

	private function n(): int {
		return (int) $this->db->meta( 'm.n' );
	}

	private function rec(): Pager {
		return $this->db->pager( 'm-' . $this->gen() . '.rec' );
	}

	private function heap(): Pager {
		return $this->db->pager( 'm-' . $this->gen() . '.heap' );
	}

	private function index(): HashIndex {
		return new HashIndex( $this->db->pager( 'm-' . $this->gen() . '-' . (int) $this->db->meta( 'm.igen' ) . '.idx' ) );
	}

	// -- records ------------------------------------------------------------

	/**
	 * @param array<string,mixed> $r live, type, size, mtime, mode, audited, sha256, has_tgt, poff, plen, toff, tlen
	 */
	private static function pack( array $r ): string {
		$sha = null === $r['sha256'] ? '' : (string) $r['sha256'];
		if ( strlen( $sha ) > 64 || 1 !== strlen( $r['type'] ) ) {
			throw new RuntimeException( 'a manifest entry does not fit the state store' );
		}
		return pack( 'C', $r['live'] ) . $r['type'] . pack( 'CC', null === $r['sha256'] ? 0 : 1, $r['has_tgt'] ? 1 : 0 )
			. pack( 'JJNJ', $r['size'], $r['mtime'], $r['mode'], $r['audited'] ) . pack( 'a64', $sha )
			. pack( 'JNJN', $r['poff'], $r['plen'], $r['toff'], $r['tlen'] ) . str_repeat( "\0", 8 );
	}

	/**
	 * The record $id with its path and target, null past the end.
	 *
	 * @return array<string,mixed>|null id, live, type, size, mtime, mode, audited, sha256, poff, plen, toff, tlen, has_tgt, path, target
	 */
	public function record( int $id, bool $with_strings = true ): ?array {
		if ( $id < 1 || $id > $this->n() ) {
			return null;
		}
		$r = self::decode( $id, $this->rec()->read( ( $id - 1 ) * self::REC, self::REC ) );
		if ( $with_strings ) {
			self::strings( $r, $this->heap() );
		}
		return $r;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function decode( int $id, string $raw ): array {
		$v = unpack( 'Clive/atype/Chas_sha/Chas_tgt/Jsize/Jmtime/Nmode/Jaudited/Z64sha/Jpoff/Nplen/Jtoff/Ntlen', $raw );
		return array(
			'id'      => $id,
			'live'    => $v['live'],
			'type'    => $v['type'],
			'size'    => $v['size'],
			'mtime'   => $v['mtime'],
			'mode'    => $v['mode'],
			'audited' => $v['audited'],
			'sha256'  => $v['has_sha'] ? $v['sha'] : null,
			'poff'    => $v['poff'],
			'plen'    => $v['plen'],
			'toff'    => $v['toff'],
			'tlen'    => $v['tlen'],
			'has_tgt' => $v['has_tgt'],
			'target'  => null,
			'path'    => '',
		);
	}

	/**
	 * Read the path and the target of the decoded record $r from $heap.
	 *
	 * @param array<string,mixed> $r
	 */
	private static function strings( array &$r, Pager $heap ): void {
		$r['path']   = $heap->read( $r['poff'], $r['plen'] );
		$r['target'] = $r['has_tgt'] ? $heap->read( $r['toff'], $r['tlen'] ) : null;
	}

	/**
	 * @param array<string,mixed> $r a record() array
	 */
	private function write( array $r ): void {
		$this->rec()->write( ( $r['id'] - 1 ) * self::REC, self::pack( $r ) );
	}

	/**
	 * The live record id of $path, 0 when the manifest does not hold it.
	 */
	public function id_of( string $path ): int {
		if ( null !== $this->last && $this->last[0] === $path && $this->last[2] === $this->db->epoch() && $this->db->in_transaction() ) {
			return $this->last[1];
		}
		$id         = $this->db->atomic(
			function () use ( $path ) {
				return $this->index()->find(
					$path,
					function ( int $id ) use ( $path ): bool {
						$r = $this->record( $id, false );
						return null !== $r && 1 === $r['live'] && strlen( $path ) === $r['plen'] && $this->heap()->read( $r['poff'], $r['plen'] ) === $path;
					}
				);
			}
		);
		$this->last = array( $path, $id, $this->db->epoch() );
		return $id;
	}

	private function forget_last(): void {
		$this->last = null;
	}

	// -- Store\Manifest's API -------------------------------------------------

	/**
	 * @return array{type:string,size:int,mtime:int,mode:int,sha256:?string,target:?string}|null
	 */
	public function get( string $path ): ?array {
		return $this->db->atomic(
			function () use ( $path ) {
				$id = $this->id_of( $path );
				$r  = 0 === $id ? null : $this->record( $id );
				if ( null === $r ) {
					return null;
				}
				return array(
					'type'   => $r['type'],
					'size'   => $r['size'],
					'mtime'  => $r['mtime'],
					'mode'   => $r['mode'],
					'sha256' => $r['sha256'],
					'target' => $r['target'],
				);
			}
		);
	}

	/**
	 * Committed paths the scan did not see, in record order after the path
	 * $after (the last one of the previous batch). Never anything below a
	 * directory that failed to list.
	 *
	 * @return string[]
	 * @throws RuntimeException When $after is not a committed path.
	 */
	public function deletions( string $after, int $limit ): array {
		return $this->db->atomic(
			function () use ( $after, $limit ) {
				$id = 1;
				if ( '' !== $after ) {
					$at = $this->id_of( $after );
					if ( 0 === $at ) {
						throw new RuntimeException( 'the deletions cursor is not in the manifest' );
					}
					$id = $at + 1;
				}
				$out    = array();
				$n      = $this->n();
				$seen   = $this->scan()->seen_of( $this->gen() );
				$failed = $this->scan()->failed_set();
				$found  = 0;
				for ( ; $id <= $n && $found < $limit; $id++ ) {
					$r = $this->record( $id, false );
					if ( 1 !== $r['live'] || $seen( $id ) ) {
						continue;
					}
					$path = $this->heap()->read( $r['poff'], $r['plen'] );
					if ( ! Scan::under( $path, $failed ) ) {
						$out[] = $path;
						++$found;
					}
				}
				return $out;
			}
		);
	}

	/**
	 * Promote the scan after a successful commit (Store\Manifest::promote):
	 * paths the scan did not see go (unless below a failed directory), new
	 * and changed entries are written, racily clean files with mtime -1,
	 * and the audited ones get their audit time.
	 */
	public function promote( int $racy_from, int $now ): void {
		$this->db->atomic(
			function () use ( $racy_from, $now ) {
				$this->forget_last();
				$scan   = $this->scan();
				$gen    = $this->gen();
				$seen   = $scan->seen_of( $gen );
				$failed = $scan->failed_set();
				$n      = $this->n();
				for ( $id = 1; $id <= $n; $id++ ) {
					$r = $this->record( $id );
					if ( 1 === $r['live'] && ! $seen( $id ) && ! Scan::under( $r['path'], $failed ) ) {
						$this->kill( $r );
					}
				}
				$valid = $scan->manifest_gen() === $gen;
				$sn    = $scan->size();
				for ( $sid = 1; $sid <= $sn; $sid++ ) {
					$s = $scan->record( $sid );
					if ( in_array( $s['state'], array( 1, 2 ), true ) && $s['done'] >= 0 && ( 'f' !== $s['type'] || null !== $s['sha256'] ) ) {
						$mid = $valid && $s['mid'] > 0 ? $s['mid'] : $this->id_of( $s['path'] );
						$this->put(
							$mid,
							array(
								'type'    => $s['type'],
								'size'    => $s['size'],
								'mtime'   => 'f' === $s['type'] && $s['mtime'] >= $racy_from ? -1 : $s['mtime'],
								'mode'    => $s['mode'],
								'sha256'  => $s['sha256'],
								'target'  => $s['target'],
								'audited' => $now,
							),
							$s['path']
						);
					} elseif ( 1 === $s['audited'] && 0 === $s['state'] ) {
						$mid = $valid && $s['mid'] > 0 ? $s['mid'] : $this->id_of( $s['path'] );
						$r   = 0 === $mid ? null : $this->record( $mid, false );
						if ( null !== $r && 1 === $r['live'] ) {
							$r['audited'] = $now;
							$this->write( $r );
						}
					}
				}
				$dead = (int) $this->db->meta( 'm.dead' );
				if ( $dead > max( 1024, (int) $this->db->meta( 'm.live' ) ) ) {
					$this->rewrite();
				}
				$this->forget_last();
			}
		);
	}

	/**
	 * @param array<string,mixed> $r a live record
	 */
	private function kill( array $r ): void {
		$r['live'] = 0;
		$this->write( $r );
		$this->add_meta( 'm.live', -1 );
		$this->add_meta( 'm.dead', 1 );
		if ( 'f' === $r['type'] ) {
			$this->add_meta( 'm.bytes', -$r['size'] );
		}
	}

	/**
	 * Write $v as the record $mid (0: a new record for $path).
	 *
	 * @param array{type:string,size:int,mtime:int,mode:int,sha256:?string,target:?string,audited:int} $v
	 */
	private function put( int $mid, array $v, string $path ): void {
		$heap = $this->heap();
		$old  = 0 === $mid ? null : $this->record( $mid );
		if ( null !== $old && 1 === $old['live'] ) {
			if ( 'f' === $old['type'] ) {
				$this->add_meta( 'm.bytes', -$old['size'] );
			}
			$r            = array_merge( $old, $v );
			$r['has_tgt'] = null === $v['target'] ? 0 : 1;
			if ( null !== $v['target'] && $v['target'] !== $old['target'] ) {
				$r['toff'] = $heap->append( $v['target'] );
				$r['tlen'] = strlen( $v['target'] );
			}
		} else {
			$id   = $this->n() + 1;
			$poff = $heap->append( $path );
			$r    = array_merge(
				$v,
				array(
					'id'      => $id,
					'live'    => 1,
					'has_tgt' => null === $v['target'] ? 0 : 1,
					'poff'    => $poff,
					'plen'    => strlen( $path ),
					'toff'    => null === $v['target'] ? 0 : $heap->append( $v['target'] ),
					'tlen'    => null === $v['target'] ? 0 : strlen( $v['target'] ),
				)
			);
			$this->db->set_meta( 'm.n', $id );
			$this->add_meta( 'm.live', 1 );
			$this->index_add( $path, $id );
		}
		$this->write( $r );
		if ( 'f' === $r['type'] ) {
			$this->add_meta( 'm.bytes', $r['size'] );
		}
	}

	/**
	 * Add $id to the index, building a larger one first when it is full.
	 */
	private function index_add( string $path, int $id ): void {
		$entries = (int) $this->db->meta( 'm.icount' ) + 1;
		$index   = $this->index();
		if ( ! $index->fits( $entries ) ) {
			$index   = $this->build_index( (int) $this->db->meta( 'm.live' ) );
			$entries = (int) $this->db->meta( 'm.icount' ) + 1;
		}
		$index->insert( $path, $id );
		$this->db->set_meta( 'm.icount', $entries );
		$this->last = null;
	}

	/**
	 * A new index file of the live records (record ids unchanged).
	 */
	private function build_index( int $live ): HashIndex {
		$old = 'm-' . $this->gen() . '-' . (int) $this->db->meta( 'm.igen' ) . '.idx';
		$this->db->set_meta( 'm.igen', (int) $this->db->meta( 'm.igen' ) + 1 );
		$index = HashIndex::create( $this->db->pager( 'm-' . $this->gen() . '-' . (int) $this->db->meta( 'm.igen' ) . '.idx' ), $live + 1 );
		$count = 0;
		$n     = $this->n();
		for ( $id = 1; $id <= $n; $id++ ) {
			$r = $this->record( $id );
			if ( 1 === $r['live'] ) {
				$index->insert( $r['path'], $id );
				++$count;
			}
		}
		$this->db->drop_file( $old );
		$this->db->set_meta( 'm.icount', $count );
		return $index;
	}

	/**
	 * Write the live records anew (new ids, a new generation), leaving
	 * the dead ones and the heap's unused strings behind.
	 */
	private function rewrite(): void {
		$gen   = $this->gen();
		$igen  = (int) $this->db->meta( 'm.igen' );
		$n     = $this->n();
		$live  = (int) $this->db->meta( 'm.live' );
		$names = array( 'm-' . $gen . '.rec', 'm-' . $gen . '.heap', 'm-' . $gen . '-' . $igen . '.idx' );
		$from  = $this->rec();
		$fheap = $this->heap();
		$this->db->set_meta( 'm.gen', $gen + 1 );
		$this->db->set_meta( 'm.igen', 0 );
		$rec   = $this->rec();
		$heap  = $this->heap();
		$index = HashIndex::create( $this->db->pager( 'm-' . ( $gen + 1 ) . '-0.idx' ), $live + 1 );
		$id    = 0;
		for ( $old = 1; $old <= $n; $old++ ) {
			$r = self::decode( $old, $from->read( ( $old - 1 ) * self::REC, self::REC ) );
			if ( 1 !== $r['live'] ) {
				continue;
			}
			self::strings( $r, $fheap );
			$r['id']   = ++$id;
			$r['poff'] = $heap->append( $r['path'] );
			$r['toff'] = null === $r['target'] ? 0 : $heap->append( $r['target'] );
			$rec->write( ( $id - 1 ) * self::REC, self::pack( $r ) );
			$index->insert( $r['path'], $id );
		}
		foreach ( $names as $f ) {
			$this->db->drop_file( $f );
		}
		$this->db->set_meta( 'm.n', $id );
		$this->db->set_meta( 'm.dead', 0 );
		$this->db->set_meta( 'm.icount', $id );
		$this->forget_last();
	}

	/**
	 * Make the next scan find $paths changed (Store\Manifest::recheck).
	 *
	 * @param string[] $paths
	 */
	public function recheck( array $paths ): int {
		return $this->db->atomic(
			function () use ( $paths ) {
				$n = 0;
				foreach ( $paths as $p ) {
					$id = $this->id_of( (string) $p );
					if ( 0 !== $id ) {
						$r          = $this->record( $id, false );
						$r['mtime'] = -1;
						$this->write( $r );
						++$n;
					}
				}
				return $n;
			}
		);
	}

	/**
	 * Forget everything (a new pairing).
	 */
	public function clear(): void {
		$this->db->atomic(
			function () {
				$gen = $this->gen();
				foreach ( array( 'm-' . $gen . '.rec', 'm-' . $gen . '.heap', 'm-' . $gen . '-' . (int) $this->db->meta( 'm.igen' ) . '.idx' ) as $f ) {
					$this->db->drop_file( $f );
				}
				$this->db->set_meta( 'm.gen', $gen + 1 );
				foreach ( array( 'm.igen', 'm.n', 'm.live', 'm.dead', 'm.bytes', 'm.icount' ) as $k ) {
					$this->db->set_meta( $k, 0 );
				}
				$this->forget_last();
			}
		);
	}

	public function total_bytes(): int {
		return (int) $this->db->meta( 'm.bytes' );
	}

	public function count(): int {
		return (int) $this->db->meta( 'm.live' );
	}

	private function add_meta( string $k, int $d ): void {
		$this->db->set_meta( $k, (int) $this->db->meta( $k ) + $d );
	}

	/**
	 * @throws RuntimeException When no scan is attached.
	 */
	private function scan(): Scan {
		if ( null === $this->scan ) {
			throw new RuntimeException( 'the manifest has no scan' );
		}
		return $this->scan;
	}
}
