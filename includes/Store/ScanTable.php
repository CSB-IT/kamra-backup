<?php
/**
 * The current file scan: one row per entry with its classification against
 * the committed manifest, plus the directory stack and the directories that
 * failed to list (and entries that could not be lstat-ed).
 *
 *  state:  UNCHANGED, NEW, CHANGED, AUDIT (unchanged by stat, re-hashed by
 *          the rolling audit; becomes UNCHANGED or CHANGED once hashed);
 *  hashed: HASH_PENDING, HASH_DONE, HASH_SKIPPED (the server hashes it);
 *  need:   NULL unknown, 0 the server has the content, 1 upload;
 *  done:   UP_PENDING, UP_DONE, UP_FAILED (unreadable: the server keeps the
 *          previous version).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

/**
 * Scan repository.
 */
final class ScanTable {

	const UNCHANGED = 0;
	const NEW_ENTRY = 1;
	const CHANGED   = 2;
	const AUDIT     = 3;

	const HASH_PENDING = 0;
	const HASH_DONE    = 1;
	const HASH_SKIPPED = -1;

	const UP_PENDING = 0;
	const UP_DONE    = 1;
	const UP_FAILED  = -1;

	/**
	 * SQL: alias "x" of scan_failed holds $col or a directory above it (an
	 * entry that could not be lstat-ed is failed itself, GitLab #537).
	 */
	const UNDER_FAILED = "SELECT 1 FROM scan_failed x WHERE %1\$s = x.path OR (%1\$s >= x.path || '/' AND %1\$s < x.path || '0')";

	/** @var \PDO */
	private $pdo;
	/** @var \PDOStatement|null */
	private $ins;

	/** @var Files\Scan|null the file store's table (GitLab #120) */
	private $f;

	public function __construct( Store $store ) {
		if ( $store->is_files() ) {
			$this->f = $store->tables()->scan();
			return;
		}
		$this->pdo = $store->pdo();
	}

	/**
	 * Start a new scan at the root directory ''.
	 */
	public function reset(): void {
		if ( null !== $this->f ) {
			$this->f->reset();
			return;
		}
		$this->pdo->exec( 'DELETE FROM scan; DELETE FROM scan_dirs; DELETE FROM scan_failed;' );
		$this->push_dir( '' );
	}

	public function clear(): void {
		if ( null !== $this->f ) {
			$this->f->clear();
			return;
		}
		$this->pdo->exec( 'DELETE FROM scan; DELETE FROM scan_dirs; DELETE FROM scan_failed;' );
	}

	public function push_dir( string $rel ): void {
		if ( null !== $this->f ) {
			$this->f->push_dir( $rel );
			return;
		}
		$this->pdo->prepare( 'INSERT INTO scan_dirs (path) VALUES (?)' )->execute( array( $rel ) );
	}

	/**
	 * Take the most recently pushed directory (depth first), or null when
	 * the walk is complete.
	 */
	public function pop_dir(): ?string {
		if ( null !== $this->f ) {
			return $this->f->pop_dir();
		}
		$row = $this->pdo->query( 'SELECT id, path FROM scan_dirs ORDER BY id DESC LIMIT 1' )->fetch();
		if ( ! $row ) {
			return null;
		}
		$this->pdo->prepare( 'DELETE FROM scan_dirs WHERE id = ?' )->execute( array( $row['id'] ) );
		return (string) $row['path'];
	}

	public function add_failed( string $rel ): void {
		if ( null !== $this->f ) {
			$this->f->add_failed( $rel );
			return;
		}
		$this->pdo->prepare( 'INSERT OR IGNORE INTO scan_failed (path) VALUES (?)' )->execute( array( $rel ) );
	}

	/**
	 * @param array{path:string,type:string,size:int,mtime:int,mode:int,sha256:?string,target:?string,prev_sha:?string,state:int,hashed:int} $r
	 */
	public function put( array $r ): void {
		if ( null !== $this->f ) {
			$this->f->put( $r );
			return;
		}
		if ( null === $this->ins ) {
			$this->ins = $this->pdo->prepare(
				'INSERT OR REPLACE INTO scan (path, type, size, mtime, mode, sha256, target, prev_sha, state, hashed) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
			);
		}
		$this->ins->execute( array( $r['path'], $r['type'], $r['size'], $r['mtime'], $r['mode'], $r['sha256'], $r['target'], $r['prev_sha'], $r['state'], $r['hashed'] ) );
	}

	/**
	 * A link that PHP cannot read (GitLab #1264): it is there, and a version
	 * of it that the manifest holds stays there and on the server, but this
	 * run cannot send it.
	 */
	public function put_unread_link( string $rel ): void {
		if ( null !== $this->f ) {
			$this->f->put_unread_link( $rel );
			return;
		}
		$this->pdo->prepare( "INSERT OR REPLACE INTO scan (path, type, size, mtime, mode, state, hashed, done) VALUES (?, 'l', 0, 0, 0, 0, 1, -1)" )->execute( array( $rel ) );
	}

	/**
	 * Rolling audit: mark unchanged files for re-hashing, least recently
	 * audited first, until $budget bytes are picked.
	 *
	 * @return array{files:int,bytes:int}
	 */
	public function pick_audit( int $budget ): array {
		if ( null !== $this->f ) {
			return $this->f->pick_audit( $budget );
		}
		$st   = $this->pdo->query(
			"SELECT s.id, s.size, m.sha256 FROM scan s JOIN manifest m ON m.path = s.path
			 WHERE s.state = 0 AND s.type = 'f' AND m.sha256 IS NOT NULL ORDER BY m.audited_at, s.id"
		);
		$pick = array();
		$sum  = 0;
		while ( $sum < $budget ) {
			$r = $st->fetch();
			if ( ! $r ) {
				break;
			}
			$pick[ (int) $r['id'] ] = (string) $r['sha256'];
			$sum                   += (int) $r['size'];
		}
		$st->closeCursor();
		$up = $this->pdo->prepare( 'UPDATE scan SET state = 3, hashed = 0, sha256 = NULL, prev_sha = ? WHERE id = ?' );
		foreach ( $pick as $id => $sha ) {
			$up->execute( array( $sha, $id ) );
		}
		return array(
			'files' => count( $pick ),
			'bytes' => $sum,
		);
	}

	/**
	 * @return array<int,array<string,mixed>> files waiting for a hash, by id
	 */
	public function to_hash( int $from_id, int $limit ): array {
		if ( null !== $this->f ) {
			return $this->f->to_hash( $from_id, $limit );
		}
		$st = $this->pdo->prepare( "SELECT id, path, size, mtime, state, prev_sha FROM scan WHERE type = 'f' AND hashed = 0 AND id >= ? ORDER BY id LIMIT " . (int) $limit );
		$st->execute( array( $from_id ) );
		return $st->fetchAll();
	}

	public function hashed( int $id, string $sha, int $size, int $mtime, int $state, bool $audited ): void {
		if ( null !== $this->f ) {
			$this->f->hashed( $id, $sha, $size, $mtime, $state, $audited );
			return;
		}
		$this->pdo->prepare( 'UPDATE scan SET sha256 = ?, hashed = 1, size = ?, mtime = ?, state = ?, audited = ? WHERE id = ?' )
			->execute( array( $sha, $size, $mtime, $state, $audited ? 1 : 0, $id ) );
	}

	/**
	 * No stable read or too large to hash here: the server hashes it.
	 */
	public function hash_skipped( int $id ): void {
		if ( null !== $this->f ) {
			$this->f->hash_skipped( $id );
			return;
		}
		$this->pdo->prepare( 'UPDATE scan SET hashed = -1, state = CASE state WHEN 3 THEN 2 ELSE state END WHERE id = ?' )->execute( array( $id ) );
	}

	/**
	 * Unreadable: left out of this run, the server keeps the previous version.
	 */
	public function failed( int $id ): void {
		if ( null !== $this->f ) {
			$this->f->failed( $id );
			return;
		}
		$this->pdo->prepare( 'UPDATE scan SET hashed = CASE hashed WHEN 0 THEN -1 ELSE hashed END, done = -1 WHERE id = ?' )->execute( array( $id ) );
	}

	/**
	 * @return array<int,array<string,mixed>> new and changed entries after $after_id
	 */
	public function puts( int $after_id, int $limit ): array {
		if ( null !== $this->f ) {
			return $this->f->puts( $after_id, $limit );
		}
		$st = $this->pdo->prepare(
			'SELECT id, path, type, size, mtime, mode, sha256, target, prev_sha FROM scan
			 WHERE state IN (1, 2) AND done >= 0 AND id > ? ORDER BY id LIMIT ' . (int) $limit
		);
		$st->execute( array( $after_id ) );
		return $st->fetchAll();
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 */
	public function rows_by_id( array $ids ): array {
		if ( null !== $this->f ) {
			return $this->f->rows_by_id( $ids );
		}
		if ( ! $ids ) {
			return array();
		}
		$ids = array_map( 'intval', $ids );
		return $this->pdo->query(
			'SELECT id, path, type, size, mtime, mode, sha256, target, prev_sha FROM scan WHERE id IN (' . implode( ',', $ids ) . ') ORDER BY id'
		)->fetchAll();
	}

	public function set_need( int $id, bool $need ): void {
		if ( null !== $this->f ) {
			$this->f->set_need( $id, $need );
			return;
		}
		$this->pdo->prepare( 'UPDATE scan SET need = ? WHERE id = ?' )->execute( array( $need ? 1 : 0, $id ) );
	}

	/**
	 * @return array<int,array<string,mixed>> needed files up to $max bytes
	 */
	public function small_uploads( int $max, int $limit ): array {
		if ( null !== $this->f ) {
			return $this->f->small_uploads( $max, $limit );
		}
		$st = $this->pdo->prepare(
			"SELECT id, path, size, mtime, mode, sha256 FROM scan WHERE need = 1 AND done = 0 AND type = 'f' AND size <= ? ORDER BY id LIMIT " . (int) $limit
		);
		$st->execute( array( $max ) );
		return $st->fetchAll();
	}

	public function next_upload(): ?int {
		if ( null !== $this->f ) {
			return $this->f->next_upload();
		}
		$row = $this->pdo->query( "SELECT id FROM scan WHERE need = 1 AND done = 0 AND type = 'f' ORDER BY id LIMIT 1" )->fetch();
		return $row ? (int) $row['id'] : null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function row( int $id ): ?array {
		if ( null !== $this->f ) {
			return $this->f->row_of( $id );
		}
		$st = $this->pdo->prepare( 'SELECT id, path, type, size, mtime, mode, sha256, target, state, hashed, need, done FROM scan WHERE id = ?' );
		$st->execute( array( $id ) );
		$r = $st->fetch();
		return $r ? $r : null;
	}

	public function uploaded( int $id, string $sha ): void {
		if ( null !== $this->f ) {
			$this->f->uploaded( $id, $sha );
			return;
		}
		$this->pdo->prepare( 'UPDATE scan SET done = 1, sha256 = ? WHERE id = ?' )->execute( array( $sha, $id ) );
	}

	public function mark_done( int $id ): void {
		if ( null !== $this->f ) {
			$this->f->mark_done( $id );
			return;
		}
		$this->pdo->prepare( 'UPDATE scan SET done = 1 WHERE id = ?' )->execute( array( $id ) );
	}

	/**
	 * The file changed since it was scanned: record what is there now.
	 */
	public function restat( int $id, int $size, int $mtime, ?string $sha ): void {
		if ( null !== $this->f ) {
			$this->f->restat( $id, $size, $mtime, $sha );
			return;
		}
		$this->pdo->prepare( 'UPDATE scan SET size = ?, mtime = ?, sha256 = ? WHERE id = ?' )->execute( array( $size, $mtime, $sha, $id ) );
	}

	/**
	 * Files-area paths that could not be read: unreadable files and the
	 * directories that failed to list (GitLab #541). The commit sends them
	 * so the service keeps what it holds at or below them; a full listing
	 * would otherwise drop the contents of an unlistable directory. The
	 * links are not among them (unread_links).
	 *
	 * @return string[]
	 */
	public function failed_paths( int $limit ): array {
		if ( null !== $this->f ) {
			return $this->f->failed_paths( $limit );
		}
		return array_map(
			'strval',
			$this->pdo->query( 'SELECT path FROM scan WHERE done = -1 AND type <> \'l\' UNION SELECT path FROM scan_failed WHERE length(path) > 0 ORDER BY path LIMIT ' . (int) $limit )->fetchAll( \PDO::FETCH_COLUMN ) // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- the plugin's own SQLite state store, not the WordPress database
		);
	}

	/** How many failed_paths there are. */
	public function failed_count(): int {
		if ( null !== $this->f ) {
			return $this->f->failed_count();
		}
		return (int) $this->pdo->query( "SELECT COUNT(*) FROM (SELECT path FROM scan WHERE done = -1 AND type <> 'l' UNION SELECT path FROM scan_failed WHERE length(path) > 0)" )->fetchColumn();
	}

	/**
	 * The links that PHP could not read (put_unread_link), in path order.
	 *
	 * @return string[]
	 */
	public function unread_links( int $limit ): array {
		if ( null !== $this->f ) {
			return $this->f->unread_links( $limit );
		}
		return array_map(
			'strval',
			$this->pdo->query( "SELECT path FROM scan WHERE done = -1 AND type = 'l' ORDER BY path LIMIT " . (int) $limit )->fetchAll( \PDO::FETCH_COLUMN ) // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- the plugin's own SQLite state store, not the WordPress database
		);
	}

	/**
	 * @return array<string,int> counts for progress and the admin pages
	 */
	public function stats(): array {
		if ( null !== $this->f ) {
			return $this->f->stats();
		}
		$r = $this->pdo->query(
			"SELECT COUNT(*) AS entries, SUM(CASE WHEN type = 'f' THEN size ELSE 0 END) AS bytes,
			 SUM(CASE WHEN need = 1 THEN 1 ELSE 0 END) AS need, SUM(CASE WHEN done = -1 THEN 1 ELSE 0 END) AS failed FROM scan"
		)->fetch();
		return array_map( 'intval', $r ? $r : array() );
	}
}
