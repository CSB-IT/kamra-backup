<?php
/**
 * The current scan of the file store (Store\ScanTable's API without
 * SQLite, GitLab #120): fixed-size records numbered from 1 in scan order
 * (the ids SQLite gives), their paths and link targets in a heap file,
 * the directory stack as a file of paths, a bitmap of the manifest
 * records the scan saw (by the manifest's record id, so finding what is
 * gone needs no index of the scan), and the directories that failed to
 * list as a document. Every query walks the records in id order, from a
 * cursor the caller keeps or a floor kept here, so memory stays bounded.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;

/**
 * Scan on files.
 */
final class Scan {

	const REC = 192;

	const FORMAT = 'atype/Chas_sha/Chas_tgt/Chas_prev/cstate/chashed/cneed/cdone/Caudited/Jsize/Jmtime/Nmode/Z64sha/Z64prev/Jpoff/Nplen/Jtoff/Ntlen/Nmid';

	/** @var FileDb */
	private $db;
	/** @var Manifest */
	private $manifest;

	public function __construct( FileDb $db, Manifest $manifest ) {
		$this->db       = $db;
		$this->manifest = $manifest;
	}

	public function size(): int {
		return (int) $this->db->meta( 's.n' );
	}

	/**
	 * The manifest generation the scan's manifest ids belong to.
	 */
	public function manifest_gen(): int {
		return (int) $this->db->meta( 's.mgen' );
	}

	private function file( string $ext ): Pager {
		return $this->db->pager( 's-' . (int) $this->db->meta( 's.gen' ) . '.' . $ext );
	}

	// -- records ------------------------------------------------------------

	/**
	 * The record $id with its path and target, null when there is none.
	 *
	 * @return array<string,mixed>|null
	 */
	public function record( int $id, bool $with_strings = true ): ?array {
		if ( $id < 1 || $id > $this->size() ) {
			return null;
		}
		$v = unpack( self::FORMAT, $this->file( 'rec' )->read( ( $id - 1 ) * self::REC, self::REC ) );
		$r = array(
			'id'       => $id,
			'type'     => $v['type'],
			'size'     => $v['size'],
			'mtime'    => $v['mtime'],
			'mode'     => $v['mode'],
			'sha256'   => $v['has_sha'] ? $v['sha'] : null,
			'prev_sha' => $v['has_prev'] ? $v['prev'] : null,
			'state'    => $v['state'],
			'hashed'   => $v['hashed'],
			'need'     => -1 === $v['need'] ? null : $v['need'],
			'done'     => $v['done'],
			'audited'  => $v['audited'],
			'poff'     => $v['poff'],
			'plen'     => $v['plen'],
			'toff'     => $v['toff'],
			'tlen'     => $v['tlen'],
			'has_tgt'  => $v['has_tgt'],
			'mid'      => $v['mid'],
			'path'     => '',
			'target'   => null,
		);
		if ( $with_strings ) {
			$heap        = $this->file( 'heap' );
			$r['path']   = $heap->read( $r['poff'], $r['plen'] );
			$r['target'] = $r['has_tgt'] ? $heap->read( $r['toff'], $r['tlen'] ) : null;
		}
		return $r;
	}

	/**
	 * @param array<string,mixed> $r
	 * @throws RuntimeException When a hash does not fit.
	 */
	private function write( array $r ): void {
		foreach ( array( 'sha256', 'prev_sha' ) as $k ) {
			if ( null !== $r[ $k ] && strlen( (string) $r[ $k ] ) > 64 ) {
				throw new RuntimeException( 'a scan entry does not fit the state store' );
			}
		}
		if ( 1 !== strlen( (string) $r['type'] ) ) {
			throw new RuntimeException( 'a scan entry does not fit the state store' );
		}
		$raw = $r['type'] . pack(
			'CCCccccC',
			null === $r['sha256'] ? 0 : 1,
			$r['has_tgt'] ? 1 : 0,
			null === $r['prev_sha'] ? 0 : 1,
			$r['state'],
			$r['hashed'],
			null === $r['need'] ? -1 : $r['need'],
			$r['done'],
			$r['audited']
		) . pack( 'JJN', $r['size'], $r['mtime'], $r['mode'] ) . pack( 'a64a64', (string) $r['sha256'], (string) $r['prev_sha'] )
			. pack( 'JNJNN', $r['poff'], $r['plen'], $r['toff'], $r['tlen'], $r['mid'] ) . str_repeat( "\0", 7 );
		$this->file( 'rec' )->write( ( $r['id'] - 1 ) * self::REC, $raw );
		if ( 1 === $r['need'] && 0 === $r['done'] && 'f' === $r['type'] ) {
			// a file to upload: the floors of small_uploads and next_upload
			// must not be past it
			foreach ( array( 's.small_from', 's.next_from' ) as $k ) {
				if ( (int) $this->db->meta( $k ) > $r['id'] ) {
					$this->db->set_meta( $k, $r['id'] );
				}
			}
		}
	}

	/**
	 * Change fields of the record $id.
	 *
	 * @param array<string,mixed> $set
	 */
	private function update( int $id, array $set ): void {
		$this->db->atomic(
			function () use ( $id, $set ) {
				$r = $this->record( $id, false );
				if ( null !== $r ) {
					$this->write( array_merge( $r, $set ) );
				}
			}
		);
	}

	/**
	 * Whether manifest record $id was seen, for the manifest of generation
	 * $gen (nothing was seen when the scan belongs to another).
	 *
	 * @return callable(int):bool
	 */
	public function seen_of( int $gen ): callable {
		if ( $this->manifest_gen() !== $gen ) {
			return static function (): bool {
				return false;
			};
		}
		$bits = $this->file( 'seen' );
		return static function ( int $id ) use ( $bits ): bool {
			$byte = intdiv( $id, 8 );
			return $byte < $bits->length() && 0 !== ( ord( $bits->read( $byte, 1 ) ) & ( 1 << ( $id % 8 ) ) );
		};
	}

	/**
	 * The paths that failed to list or lstat, as keys.
	 *
	 * @return array<string,true>
	 */
	public function failed_set(): array {
		$out = array();
		$doc = $this->db->doc( 'scan_failed' );
		foreach ( is_array( $doc ) ? $doc : array() as $b ) {
			$out[ FileDb::unbin( $b ) ] = true;
		}
		return $out;
	}

	/**
	 * Whether $path is in $failed or below one of its directories
	 * (ScanTable::UNDER_FAILED).
	 *
	 * @param array<string,true> $failed
	 */
	public static function under( string $path, array $failed ): bool {
		if ( ! $failed ) {
			return false;
		}
		if ( isset( $failed[ $path ] ) ) {
			return true;
		}
		$at = strpos( $path, '/' );
		while ( false !== $at ) {
			if ( isset( $failed[ substr( $path, 0, $at ) ] ) ) {
				return true;
			}
			$at = strpos( $path, '/', $at + 1 );
		}
		return false;
	}

	// -- Store\ScanTable's API ------------------------------------------------

	public function reset(): void {
		$this->db->atomic(
			function () {
				$this->clear();
				$this->push_dir( '' );
			}
		);
	}

	public function clear(): void {
		$this->db->atomic(
			function () {
				$gen = (int) $this->db->meta( 's.gen' );
				foreach ( array( 'rec', 'heap', 'dirs', 'seen' ) as $ext ) {
					$this->db->drop_file( 's-' . $gen . '.' . $ext );
				}
				$this->db->set_meta( 's.gen', $gen + 1 );
				$this->db->set_meta( 's.n', 0 );
				$this->db->set_meta( 's.mgen', $this->manifest->gen() );
				$this->db->set_meta( 's.small_from', 1 );
				$this->db->set_meta( 's.small_max', -1 );
				$this->db->set_meta( 's.next_from', 1 );
				$this->db->put_doc( 'scan_failed', null );
			}
		);
	}

	public function push_dir( string $rel ): void {
		$this->db->atomic(
			function () use ( $rel ) {
				$this->file( 'dirs' )->append( $rel . pack( 'N', strlen( $rel ) ) );
			}
		);
	}

	public function pop_dir(): ?string {
		return $this->db->atomic(
			function () {
				$dirs = $this->file( 'dirs' );
				$len  = $dirs->length();
				if ( $len < 4 ) {
					return null;
				}
				$n   = unpack( 'N', $dirs->read( $len - 4, 4 ) )[1];
				$rel = $dirs->read( $len - 4 - $n, $n );
				$dirs->truncate( $len - 4 - $n );
				return $rel;
			}
		);
	}

	public function add_failed( string $rel ): void {
		$this->db->atomic(
			function () use ( $rel ) {
				$doc = $this->db->doc( 'scan_failed' );
				$doc = is_array( $doc ) ? $doc : array();
				$b   = FileDb::bin( $rel );
				if ( ! in_array( $b, $doc, true ) ) {
					$doc[] = $b;
					$this->db->put_doc( 'scan_failed', $doc );
				}
			}
		);
	}

	/**
	 * Add a scanned entry. The scan names each path once (the walk
	 * visits each directory once per scan); a committed path named again
	 * is refused.
	 *
	 * @param array{path:string,type:string,size:int,mtime:int,mode:int,sha256:?string,target:?string,prev_sha:?string,state:int,hashed:int} $r
	 * @throws RuntimeException When the scan saw the path already.
	 */
	public function put( array $r ): void {
		$this->db->atomic(
			function () use ( $r ) {
				$mid = $this->manifest_gen() === $this->manifest->gen() ? $this->manifest->id_of( $r['path'] ) : 0;
				if ( $mid > 0 ) {
					$bits = $this->file( 'seen' );
					$byte = intdiv( $mid, 8 );
					$old  = ord( $bits->read( $byte, 1 ) );
					if ( 0 !== ( $old & ( 1 << ( $mid % 8 ) ) ) ) {
						throw new RuntimeException( 'the scan named a path twice' );
					}
					$bits->write( $byte, chr( $old | ( 1 << ( $mid % 8 ) ) ) );
				}
				$heap = $this->file( 'heap' );
				$id   = $this->size() + 1;
				$this->db->set_meta( 's.n', $id );
				$this->write(
					array(
						'id'       => $id,
						'type'     => $r['type'],
						'size'     => (int) $r['size'],
						'mtime'    => (int) $r['mtime'],
						'mode'     => (int) $r['mode'],
						'sha256'   => $r['sha256'],
						'prev_sha' => $r['prev_sha'],
						'state'    => (int) $r['state'],
						'hashed'   => (int) $r['hashed'],
						'need'     => null,
						'done'     => 0,
						'audited'  => 0,
						'poff'     => $heap->append( $r['path'] ),
						'plen'     => strlen( $r['path'] ),
						'has_tgt'  => null === $r['target'] ? 0 : 1,
						'toff'     => null === $r['target'] ? 0 : $heap->append( (string) $r['target'] ),
						'tlen'     => null === $r['target'] ? 0 : strlen( (string) $r['target'] ),
						'mid'      => $mid,
					)
				);
			}
		);
	}

	/** ScanTable::put_unread_link */
	public function put_unread_link( string $rel ): void {
		$this->db->atomic(
			function () use ( $rel ) {
				$this->put(
					array(
						'path'     => $rel,
						'type'     => 'l',
						'size'     => 0,
						'mtime'    => 0,
						'mode'     => 0,
						'sha256'   => null,
						'target'   => null,
						'prev_sha' => null,
						'state'    => 0,
						'hashed'   => 1,
					)
				);
				$this->failed( $this->size() );
			}
		);
	}

	/**
	 * The live manifest record of the scan record $s, null when none.
	 *
	 * @param array<string,mixed> $s
	 * @return array<string,mixed>|null
	 */
	private function manifest_of( array $s ): ?array {
		if ( $this->manifest_gen() === $this->manifest->gen() ) {
			$mid = (int) $s['mid'];
		} else {
			$mid = $this->manifest->id_of( '' === $s['path'] ? $this->file( 'heap' )->read( $s['poff'], $s['plen'] ) : $s['path'] );
		}
		$m = 0 === $mid ? null : $this->manifest->record( $mid, false );
		return null !== $m && 1 === $m['live'] ? $m : null;
	}

	/**
	 * Rolling audit (ScanTable::pick_audit): unchanged files, least
	 * recently audited first and by id, until $budget bytes are picked.
	 * Two passes in id order: the first sums the sizes per audit time,
	 * which tells the time up to which every file is picked and from what
	 * sum the files of that time are picked by id; the second marks them.
	 *
	 * @return array{files:int,bytes:int}
	 */
	public function pick_audit( int $budget ): array {
		return $this->db->atomic(
			function () use ( $budget ) {
				$n    = $this->size();
				$hist = array();
				for ( $id = 1; $id <= $n; $id++ ) {
					$s = $this->record( $id, false );
					if ( 0 === $s['state'] && 'f' === $s['type'] ) {
						$m = $this->manifest_of( $s );
						if ( null !== $m && null !== $m['sha256'] ) {
							$hist[ $m['audited'] ] = ( $hist[ $m['audited'] ] ?? 0 ) + $s['size'];
						}
					}
				}
				ksort( $hist );
				$until = null; // the audit time whose files are picked in part
				$sum   = 0;
				foreach ( $hist as $at => $bytes ) {
					if ( $sum + $bytes < $budget ) {
						$sum += $bytes;
						continue;
					}
					$until = $at;
					break;
				}
				$files = 0;
				$sum2  = $sum;
				$sum   = 0;
				for ( $id = 1; $id <= $n; $id++ ) {
					$s = $this->record( $id, false );
					if ( 0 !== $s['state'] || 'f' !== $s['type'] ) {
						continue;
					}
					$m = $this->manifest_of( $s );
					if ( null === $m || null === $m['sha256'] ) {
						continue;
					}
					if ( null === $until || $m['audited'] < $until ) {
						$pick = true;
					} elseif ( $m['audited'] === $until && $sum2 < $budget ) {
						$pick  = true;
						$sum2 += $s['size'];
					} else {
						$pick = false;
					}
					if ( $pick ) {
						$this->write(
							array_merge(
								$s,
								array(
									'state'    => 3,
									'hashed'   => 0,
									'sha256'   => null,
									'prev_sha' => $m['sha256'],
								)
							)
						);
						++$files;
						$sum += $s['size'];
					}
				}
				return array(
					'files' => $files,
					'bytes' => $sum,
				);
			}
		);
	}

	/**
	 * Rows of the records from $from on that $want accepts, at most $limit.
	 *
	 * @param callable(array<string,mixed>):bool $want
	 * @param string[]                           $fields
	 * @return array<int,array<string,mixed>>
	 */
	private function select( int $from, int $limit, callable $want, array $fields ): array {
		return $this->db->atomic(
			function () use ( $from, $limit, $want, $fields ) {
				$out   = array();
				$n     = $this->size();
				$found = 0;
				for ( $id = max( 1, $from ); $id <= $n && $found < $limit; $id++ ) {
					$r = $this->record( $id, false );
					if ( $want( $r ) ) {
						$out[] = $this->row( $r, $fields );
						++$found;
					}
				}
				return $out;
			}
		);
	}

	/**
	 * The record $r as the row SQLite returns, with $fields.
	 *
	 * @param array<string,mixed> $r
	 * @param string[]            $fields
	 * @return array<string,mixed>
	 */
	private function row( array $r, array $fields ): array {
		if ( '' === $r['path'] && ( in_array( 'path', $fields, true ) || in_array( 'target', $fields, true ) ) ) {
			$heap        = $this->file( 'heap' );
			$r['path']   = $heap->read( $r['poff'], $r['plen'] );
			$r['target'] = $r['has_tgt'] ? $heap->read( $r['toff'], $r['tlen'] ) : null;
		}
		$out = array();
		foreach ( $fields as $f ) {
			$out[ $f ] = $r[ $f ];
		}
		return $out;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function to_hash( int $from_id, int $limit ): array {
		return $this->select(
			$from_id,
			$limit,
			static function ( array $r ): bool {
				return 'f' === $r['type'] && 0 === $r['hashed'];
			},
			array( 'id', 'path', 'size', 'mtime', 'state', 'prev_sha' )
		);
	}

	public function hashed( int $id, string $sha, int $size, int $mtime, int $state, bool $audited ): void {
		$this->update(
			$id,
			array(
				'sha256'  => $sha,
				'hashed'  => 1,
				'size'    => $size,
				'mtime'   => $mtime,
				'state'   => $state,
				'audited' => $audited ? 1 : 0,
			)
		);
	}

	public function hash_skipped( int $id ): void {
		$this->db->atomic(
			function () use ( $id ) {
				$r = $this->record( $id, false );
				if ( null !== $r ) {
					$r['hashed'] = -1;
					$r['state']  = 3 === $r['state'] ? 2 : $r['state'];
					$this->write( $r );
				}
			}
		);
	}

	public function failed( int $id ): void {
		$this->db->atomic(
			function () use ( $id ) {
				$r = $this->record( $id, false );
				if ( null !== $r ) {
					$r['hashed'] = 0 === $r['hashed'] ? -1 : $r['hashed'];
					$r['done']   = -1;
					$this->write( $r );
				}
			}
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function puts( int $after_id, int $limit ): array {
		return $this->select(
			$after_id + 1,
			$limit,
			static function ( array $r ): bool {
				return ( 1 === $r['state'] || 2 === $r['state'] ) && $r['done'] >= 0;
			},
			array( 'id', 'path', 'type', 'size', 'mtime', 'mode', 'sha256', 'target', 'prev_sha' )
		);
	}

	/**
	 * @param int[] $ids
	 * @return array<int,array<string,mixed>>
	 */
	public function rows_by_id( array $ids ): array {
		$ids = array_unique( array_map( 'intval', $ids ) );
		sort( $ids );
		return $this->db->atomic(
			function () use ( $ids ) {
				$out = array();
				foreach ( $ids as $id ) {
					$r = $this->record( $id, false );
					if ( null !== $r ) {
						$out[] = $this->row( $r, array( 'id', 'path', 'type', 'size', 'mtime', 'mode', 'sha256', 'target', 'prev_sha' ) );
					}
				}
				return $out;
			}
		);
	}

	public function set_need( int $id, bool $need ): void {
		$this->update( $id, array( 'need' => $need ? 1 : 0 ) );
	}

	/**
	 * Files to upload of at most $max bytes, by id. The records before the
	 * floor hold none; it moves to the first one returned.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function small_uploads( int $max, int $limit ): array {
		return $this->db->atomic(
			function () use ( $max, $limit ) {
				$from = (int) $this->db->meta( 's.small_max' ) === $max ? max( 1, (int) $this->db->meta( 's.small_from' ) ) : 1;
				$rows = $this->select(
					$from,
					$limit,
					static function ( array $r ) use ( $max ): bool {
						return 1 === $r['need'] && 0 === $r['done'] && 'f' === $r['type'] && $r['size'] <= $max;
					},
					array( 'id', 'path', 'size', 'mtime', 'mode', 'sha256' )
				);
				$this->db->set_meta( 's.small_max', $max );
				$this->db->set_meta( 's.small_from', $rows ? (int) $rows[0]['id'] : $this->size() + 1 );
				return $rows;
			}
		);
	}

	public function next_upload(): ?int {
		return $this->db->atomic(
			function () {
				$rows = $this->select(
					max( 1, (int) $this->db->meta( 's.next_from' ) ),
					1,
					static function ( array $r ): bool {
						return 1 === $r['need'] && 0 === $r['done'] && 'f' === $r['type'];
					},
					array( 'id' )
				);
				$this->db->set_meta( 's.next_from', $rows ? (int) $rows[0]['id'] : $this->size() + 1 );
				return $rows ? (int) $rows[0]['id'] : null;
			}
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function row_of( int $id ): ?array {
		return $this->db->atomic(
			function () use ( $id ) {
				$r = $this->record( $id, false );
				return null === $r ? null : $this->row( $r, array( 'id', 'path', 'type', 'size', 'mtime', 'mode', 'sha256', 'target', 'state', 'hashed', 'need', 'done' ) );
			}
		);
	}

	public function uploaded( int $id, string $sha ): void {
		$this->update(
			$id,
			array(
				'done'   => 1,
				'sha256' => $sha,
			)
		);
	}

	public function mark_done( int $id ): void {
		$this->update( $id, array( 'done' => 1 ) );
	}

	public function restat( int $id, int $size, int $mtime, ?string $sha ): void {
		$this->update(
			$id,
			array(
				'size'   => $size,
				'mtime'  => $mtime,
				'sha256' => $sha,
			)
		);
	}

	/**
	 * Files-area paths that could not be read but for links (ScanTable::
	 * failed_paths), in path order, at most $limit.
	 *
	 * @return string[]
	 */
	public function failed_paths( int $limit ): array {
		return $this->not_sent( false, $limit );
	}

	/** How many failed_paths there are (ScanTable::failed_count). */
	public function failed_count(): int {
		return $this->db->atomic(
			function () {
				$set  = $this->failed_set();
				$out  = count( $set ) - ( isset( $set[''] ) ? 1 : 0 );
				$n    = $this->size();
				$heap = $this->file( 'heap' );
				for ( $id = 1; $id <= $n; $id++ ) {
					$r = $this->record( $id, false );
					if ( -1 === $r['done'] && 'l' !== $r['type'] && ! isset( $set[ $heap->read( $r['poff'], $r['plen'] ) ] ) ) {
						++$out;
					}
				}
				return $out;
			}
		);
	}

	/**
	 * The links that PHP could not read (ScanTable::unread_links).
	 *
	 * @return string[]
	 */
	public function unread_links( int $limit ): array {
		return $this->not_sent( true, $limit );
	}

	/**
	 * The paths this run could not send, the links or all the others, in
	 * path order, at most $limit: the smallest are kept as the records are
	 * walked.
	 *
	 * @return string[]
	 */
	private function not_sent( bool $links, int $limit ): array {
		if ( $limit < 1 ) {
			return array();
		}
		return $this->db->atomic(
			function () use ( $links, $limit ) {
				$keep = array();
				$add  = static function ( string $p ) use ( &$keep, $limit ) {
					$keep[ $p ] = true;
					if ( count( $keep ) > 2 * $limit ) {
						ksort( $keep, SORT_STRING );
						$keep = array_slice( $keep, 0, $limit, true );
					}
				};
				foreach ( $links ? array() : $this->failed_set() as $p => $t ) {
					if ( '' !== (string) $p ) {
						$add( (string) $p );
					}
				}
				$n    = $this->size();
				$heap = $this->file( 'heap' );
				for ( $id = 1; $id <= $n; $id++ ) {
					$r = $this->record( $id, false );
					if ( -1 === $r['done'] && ( 'l' === $r['type'] ) === $links ) {
						$add( $heap->read( $r['poff'], $r['plen'] ) );
					}
				}
				ksort( $keep, SORT_STRING );
				return array_map( 'strval', array_slice( array_keys( $keep ), 0, $limit ) );
			}
		);
	}

	/**
	 * @return array<string,int>
	 */
	public function stats(): array {
		return $this->db->atomic(
			function () {
				$out = array(
					'entries' => 0,
					'bytes'   => 0,
					'need'    => 0,
					'failed'  => 0,
				);
				$n   = $this->size();
				for ( $id = 1; $id <= $n; $id++ ) {
					$r = $this->record( $id, false );
					++$out['entries'];
					$out['bytes']  += 'f' === $r['type'] ? $r['size'] : 0;
					$out['need']   += 1 === $r['need'] ? 1 : 0;
					$out['failed'] += -1 === $r['done'] ? 1 : 0;
				}
				return $out;
			}
		);
	}
}
