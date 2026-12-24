<?php
/**
 * The committed manifest: the files area as the server holds it after the
 * last commit. The scan is classified against it; a commit promotes the
 * scan into it, in the same SQLite transaction as the job's checkpoint.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

/**
 * Manifest repository.
 */
final class Manifest {

	/** @var \PDO */
	private $pdo;
	/** @var \PDOStatement|null */
	private $sel;

	/** @var Files\Manifest|null the file store's table (GitLab #120) */
	private $f;

	public function __construct( Store $store ) {
		if ( $store->is_files() ) {
			$this->f = $store->tables()->manifest();
			return;
		}
		$this->pdo = $store->pdo();
	}

	/**
	 * @return array{type:string,size:int,mtime:int,mode:int,sha256:?string,target:?string}|null
	 */
	public function get( string $path ): ?array {
		if ( null !== $this->f ) {
			return $this->f->get( $path );
		}
		if ( null === $this->sel ) {
			$this->sel = $this->pdo->prepare( 'SELECT type, size, mtime, mode, sha256, target FROM manifest WHERE path = ?' );
		}
		$this->sel->execute( array( $path ) );
		$r = $this->sel->fetch();
		$this->sel->closeCursor();
		if ( ! $r ) {
			return null;
		}
		return array(
			'type'   => (string) $r['type'],
			'size'   => (int) $r['size'],
			'mtime'  => (int) $r['mtime'],
			'mode'   => (int) $r['mode'],
			'sha256' => null === $r['sha256'] ? null : (string) $r['sha256'],
			'target' => null === $r['target'] ? null : (string) $r['target'],
		);
	}

	/**
	 * Committed paths the scan did not see, after $after in path order (on
	 * a file store in manifest order, after the path $after; GitLab #120).
	 * Never anything below a directory that failed to list: its contents
	 * are unknown, not gone.
	 *
	 * @return string[]
	 */
	public function deletions( string $after, int $limit ): array {
		if ( null !== $this->f ) {
			return $this->f->deletions( $after, $limit );
		}
		$st = $this->pdo->prepare(
			'SELECT m.path FROM manifest m WHERE m.path > ?
			 AND NOT EXISTS (SELECT 1 FROM scan s WHERE s.path = m.path)
			 AND NOT EXISTS (' . sprintf( ScanTable::UNDER_FAILED, 'm.path' ) . ')
			 ORDER BY m.path LIMIT ' . (int) $limit
		);
		$st->execute( array( $after ) );
		return array_map( 'strval', $st->fetchAll( \PDO::FETCH_COLUMN ) ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- the plugin's own SQLite state store, not the WordPress database
	}

	/**
	 * Promote the scan after a successful commit. Files whose mtime is at or
	 * after $racy_from are stored with mtime -1, so the next scan re-hashes
	 * them: a write in the same second as the scan is invisible to a
	 * whole-second mtime ("racily clean").
	 */
	public function promote( int $racy_from, int $now ): void {
		if ( null !== $this->f ) {
			$this->f->promote( $racy_from, $now );
			return;
		}
		$this->pdo->exec(
			'DELETE FROM manifest WHERE NOT EXISTS (SELECT 1 FROM scan s WHERE s.path = manifest.path)
			 AND NOT EXISTS (' . sprintf( ScanTable::UNDER_FAILED, 'manifest.path' ) . ')'
		);
		$this->pdo->prepare(
			"INSERT OR REPLACE INTO manifest (path, type, size, mtime, mode, sha256, target, audited_at)
			 SELECT path, type, size, CASE WHEN type = 'f' AND mtime >= ? THEN -1 ELSE mtime END, mode, sha256, target, ?
			 FROM scan WHERE state IN (1, 2) AND done >= 0 AND (type <> 'f' OR sha256 IS NOT NULL)"
		)->execute( array( $racy_from, $now ) );
		$this->pdo->prepare( 'UPDATE manifest SET audited_at = ? WHERE path IN (SELECT path FROM scan WHERE audited = 1 AND state = 0)' )
			->execute( array( $now ) );
	}

	/**
	 * Make the next scan find $paths changed (run/start's recheck, GitLab
	 * #770): the service's copy of each is not the committed one any more.
	 * The mtime -1 that promote() gives a racily clean file does it: the
	 * scan names the entry again (and hashes a file), or as deleted when
	 * the site no longer has it. Paths the manifest does not hold are left
	 * alone. Returns how many rows it marked.
	 *
	 * @param string[] $paths
	 */
	public function recheck( array $paths ): int {
		if ( null !== $this->f ) {
			return $this->f->recheck( $paths );
		}
		$st = $this->pdo->prepare( 'UPDATE manifest SET mtime = -1 WHERE path = ?' );
		$n  = 0;
		foreach ( $paths as $p ) {
			$st->execute( array( $p ) );
			$n += $st->rowCount();
		}
		return $n;
	}

	/**
	 * Forget everything (a new pairing: the server holds nothing yet).
	 */
	public function clear(): void {
		if ( null !== $this->f ) {
			$this->f->clear();
			return;
		}
		$this->pdo->exec( 'DELETE FROM manifest' );
	}

	public function total_bytes(): int {
		if ( null !== $this->f ) {
			return $this->f->total_bytes();
		}
		return (int) $this->pdo->query( "SELECT COALESCE(SUM(size), 0) FROM manifest WHERE type = 'f'" )->fetchColumn();
	}

	public function count(): int {
		if ( null !== $this->f ) {
			return $this->f->count();
		}
		return (int) $this->pdo->query( 'SELECT COUNT(*) FROM manifest' )->fetchColumn();
	}
}
