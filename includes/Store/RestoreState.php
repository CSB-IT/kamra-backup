<?php
/**
 * The restore's rows (migration 2): the listed snapshot entries and the
 * local deletions with their action, the plugin and theme directories
 * swapped whole, the walk queue for deletions, and the tables.
 *
 * Item actions: fetch (download, then place), meta (same content: mtime
 * and mode only), same (nothing), dir (a directory: create, metadata at the
 * end), link (a symlink), delete (a local entry the snapshot lacks), keep
 * (in the listing, but never written: wp-config.php, excludes). What the
 * snapshot's backup could not take up is noted beside them (add_failed).
 * A dir item's target is that of the link the site has there (linked_dirs).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

use KamraBackup\Job\Failure;
use KamraBackup\Wire;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

// phpcs:disable WordPress.DB.RestrictedClasses.mysql__PDO -- the plugin's own SQLite state store, not the WordPress database

/**
 * Restore repository.
 */
final class RestoreState {

	const FETCH  = 'fetch';
	const META   = 'meta';
	const SAME   = 'same';
	const DIR    = 'dir';
	const LINK   = 'link';
	const DELETE = 'delete';
	const KEEP   = 'keep';

	/** @var \PDO */
	private $pdo;
	/** @var bool|null whether anything is noted as failed (add_failed); null: not looked up yet */
	private $any_failed;

	/**
	 * @throws Failure When the store is a file store: restores need pdo_sqlite (GitLab #120).
	 */
	public function __construct( Store $store ) {
		if ( $store->is_files() ) {
			throw new Failure( Failure::STATE_UNAVAILABLE, 'restores need the PHP extension pdo_sqlite (the state store is a file store)' );
		}
		$this->pdo = $store->pdo();
	}

	public function reset(): void {
		$this->any_failed = null;
		$this->pdo->exec( 'DELETE FROM restore_items; DELETE FROM restore_units; DELETE FROM restore_walk; DELETE FROM restore_tables;' );
	}

	// -- items ---------------------------------------------------------------

	/**
	 * @param array{path:string,type:string,size:int,mtime:int,mode:int,sha256:string,target:string} $it
	 */
	public function add( string $area, array $it, string $action, ?int $unit = null ): void {
		$st = $this->pdo->prepare(
			'INSERT OR REPLACE INTO restore_items (area, path, type, size, mtime, mode, sha256, target, action, unit) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
		);
		$st->bindValue( 1, $area );
		$st->bindValue( 2, $it['path'], \PDO::PARAM_LOB );
		$st->bindValue( 3, $it['type'] );
		$st->bindValue( 4, $it['size'], \PDO::PARAM_INT );
		$st->bindValue( 5, $it['mtime'], \PDO::PARAM_INT );
		$st->bindValue( 6, $it['mode'], \PDO::PARAM_INT );
		$st->bindValue( 7, '' === $it['sha256'] ? null : $it['sha256'] );
		$st->bindValue( 8, $it['target'], \PDO::PARAM_LOB );
		$st->bindValue( 9, $action );
		$st->bindValue( 10, $unit, null === $unit ? \PDO::PARAM_NULL : \PDO::PARAM_INT );
		$st->execute();
	}

	public function has( string $area, string $path ): bool {
		$st = $this->pdo->prepare( 'SELECT 1 FROM restore_items WHERE area = ? AND path = ?' );
		$st->bindValue( 1, $area );
		$st->bindValue( 2, $path, \PDO::PARAM_LOB );
		$st->execute();
		return false !== $st->fetchColumn();
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function item( string $area, string $path ): ?array {
		$st = $this->pdo->prepare( 'SELECT * FROM restore_items WHERE area = ? AND path = ?' );
		$st->bindValue( 1, $area );
		$st->bindValue( 2, $path, \PDO::PARAM_LOB );
		$st->execute();
		$r = $st->fetch( \PDO::FETCH_ASSOC );
		return $r ? self::row( $r ) : null;
	}

	/**
	 * Note that the snapshot's backup could not take up $path of the files
	 * area (GitLab #1264). The rows' own area, Wire::LIST_FAILED, keeps them
	 * out of everything that is restored or deleted.
	 */
	public function add_failed( string $path ): void {
		$st = $this->pdo->prepare( "INSERT OR IGNORE INTO restore_items (area, path, type, size, mtime, mode, target, action) VALUES (?, ?, '', 0, 0, 0, '', 'keep')" );
		$st->bindValue( 1, Wire::LIST_FAILED );
		$st->bindValue( 2, $path, \PDO::PARAM_LOB );
		$st->execute();
		$this->any_failed = null;
	}

	/**
	 * Whether the snapshot's backup could not take up $path.
	 */
	public function is_failed( string $path ): bool {
		if ( null === $this->any_failed ) {
			$this->any_failed = false !== $this->pdo->query( "SELECT 1 FROM restore_items WHERE area = '" . Wire::LIST_FAILED . "' LIMIT 1" )->fetchColumn();
		}
		return $this->any_failed && $this->has( Wire::LIST_FAILED, $path );
	}

	/**
	 * Whether the snapshot's backup could not take up $path or a directory
	 * above it: the snapshot does not tell what the site had below $path.
	 */
	public function under_failed( string $path ): bool {
		while ( ! $this->is_failed( $path ) ) {
			$at = strrpos( $path, '/' );
			if ( false === $at ) {
				return false;
			}
			$path = substr( $path, 0, $at );
		}
		return true;
	}

	/**
	 * What the snapshot's backup could not take up below $prefix (a directory
	 * path with a trailing slash).
	 *
	 * @return string[]
	 */
	public function failed_below( string $prefix ): array {
		$st = $this->pdo->prepare( "SELECT path FROM restore_items WHERE area = '" . Wire::LIST_FAILED . "' AND substr(path, 1, ?) = ?" );
		$st->bindValue( 1, strlen( $prefix ), \PDO::PARAM_INT );
		$st->bindValue( 2, $prefix, \PDO::PARAM_LOB );
		$st->execute();
		return array_map( 'strval', $st->fetchAll( \PDO::FETCH_COLUMN ) );
	}

	/**
	 * Items to download, in id order (the files first: they were listed
	 * first); the item $first, when still to download, before all others.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function to_fetch( int $limit, ?int $first = null ): array {
		$st = $this->pdo->prepare( "SELECT * FROM restore_items WHERE action = 'fetch' AND fetched = 0 ORDER BY id = ? DESC, id LIMIT ?" );
		$st->bindValue( 1, null === $first ? -1 : $first, \PDO::PARAM_INT );
		$st->bindValue( 2, $limit, \PDO::PARAM_INT );
		$st->execute();
		return array_map( array( self::class, 'row' ), $st->fetchAll( \PDO::FETCH_ASSOC ) );
	}

	/**
	 * Bytes still to download.
	 */
	public function fetch_bytes(): int {
		return (int) $this->pdo->query( "SELECT COALESCE(SUM(size - got), 0) FROM restore_items WHERE action = 'fetch' AND fetched = 0" )->fetchColumn();
	}

	/**
	 * Bytes of the files to download below $prefix (a directory path with a
	 * trailing slash).
	 */
	public function bytes_below( string $prefix ): int {
		$st = $this->pdo->prepare( "SELECT COALESCE(SUM(size), 0) FROM restore_items WHERE area = 'files' AND action = 'fetch' AND substr(path, 1, ?) = ?" );
		$st->bindValue( 1, strlen( $prefix ), \PDO::PARAM_INT );
		$st->bindValue( 2, $prefix, \PDO::PARAM_LOB );
		$st->execute();
		return (int) $st->fetchColumn();
	}

	public function set_got( int $id, int $got ): void {
		$this->pdo->prepare( 'UPDATE restore_items SET got = ? WHERE id = ?' )->execute( array( $got, $id ) );
	}

	public function set_action( int $id, string $action ): void {
		$this->pdo->prepare( 'UPDATE restore_items SET action = ? WHERE id = ?' )->execute( array( $action, $id ) );
	}

	public function set_fetched( int $id ): void {
		$this->pdo->prepare( 'UPDATE restore_items SET fetched = 1 WHERE id = ?' )->execute( array( $id ) );
	}

	public function set_not_done( int $id ): void {
		$this->pdo->prepare( 'UPDATE restore_items SET done = 0 WHERE id = ?' )->execute( array( $id ) );
	}

	public function set_done( int $id ): void {
		$this->pdo->prepare( 'UPDATE restore_items SET done = 1 WHERE id = ?' )->execute( array( $id ) );
	}

	/**
	 * The next files-area items not done, outside any unit, in path order
	 * (parents before children); deletions children first. $core picks the
	 * WordPress core entries (Wire\Paths::is_core_path) or all the others.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function pending_files( bool $deletes, int $limit, bool $core ): array {
		$p       = 'CAST(path AS TEXT)'; // path is a BLOB: compared as text
		$is_core = self::core_sql( $p );
		$sql     = "SELECT * FROM restore_items WHERE area = 'files' AND done = 0 AND unit IS NULL AND " . ( $core ? '' : 'NOT ' ) . $is_core . ' AND action '
			. ( $deletes ? "= 'delete' ORDER BY path DESC" : "NOT IN ('delete', 'same', 'keep') ORDER BY path" ) . ' LIMIT ?';
		$st      = $this->pdo->prepare( $sql );
		$st->execute( array( $limit ) );
		return array_map( array( self::class, 'row' ), $st->fetchAll( \PDO::FETCH_ASSOC ) );
	}

	/**
	 * The snapshot's directories that are a link on the site (Restore\
	 * LinkedDirs): the plan notes the link's target in their items, which
	 * have none otherwise.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function linked_dirs(): array {
		return $this->rows( "SELECT * FROM restore_items WHERE area = 'files' AND type = 'd' AND length(target) > 0 ORDER BY path" );
	}

	/**
	 * The snapshot's links that the site does not have.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function links_to_make(): array {
		return $this->rows( "SELECT * FROM restore_items WHERE area = 'files' AND action = 'link' ORDER BY path" );
	}

	/** @return array<int,array<string,mixed>> */
	private function rows( string $sql ): array {
		return array_map( array( self::class, 'row' ), $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC ) );
	}

	/**
	 * Files of the files area below $prefix (a directory path with a
	 * trailing slash), after item id $after_id, in listing order.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function files_below( string $prefix, int $after_id, int $limit ): array {
		$st = $this->pdo->prepare( "SELECT * FROM restore_items WHERE area = 'files' AND type = 'f' AND substr(path, 1, ?) = ? AND id > ? ORDER BY id LIMIT ?" );
		$st->bindValue( 1, strlen( $prefix ), \PDO::PARAM_INT );
		$st->bindValue( 2, $prefix, \PDO::PARAM_LOB );
		$st->bindValue( 3, $after_id, \PDO::PARAM_INT );
		$st->bindValue( 4, $limit, \PDO::PARAM_INT );
		$st->execute();
		return array_map( array( self::class, 'row' ), $st->fetchAll( \PDO::FETCH_ASSOC ) );
	}

	/**
	 * "Keep current core" (WP 2.2): every files-area entry for which
	 * $kept says so (given its path, type and planned action) becomes keep
	 * (never fetched, written or deleted) and leaves its unit; the core
	 * directories' units are dropped, and what they still hold (the
	 * snapshot's own files there, #1091) goes to the per-file core step.
	 * Returns the number of entries changed.
	 *
	 * @param callable(string,string,string):bool $kept
	 */
	public function keep_where( callable $kept ): int {
		$ids = array();
		$q   = $this->pdo->query( "SELECT id, path, type, action FROM restore_items WHERE area = 'files' AND action != 'keep' ORDER BY path" );
		foreach ( $q as $r ) {
			if ( $kept( (string) $r['path'], (string) $r['type'], (string) $r['action'] ) ) {
				$ids[] = (int) $r['id'];
			}
		}
		$up = $this->pdo->prepare( "UPDATE restore_items SET action = 'keep', unit = NULL WHERE id = ?" );
		foreach ( $ids as $id ) {
			$up->execute( array( $id ) );
		}
		$units = $this->pdo->prepare( "UPDATE restore_units SET state = 'done' WHERE path = ?" );
		$free  = $this->pdo->prepare( 'UPDATE restore_items SET unit = NULL WHERE unit IN (SELECT id FROM restore_units WHERE path = ?)' );
		foreach ( array( 'wp-admin', 'wp-includes' ) as $core ) {
			foreach ( array( $units, $free ) as $st ) {
				$st->bindValue( 1, $core, \PDO::PARAM_LOB );
				$st->execute();
			}
		}
		return count( $ids );
	}

	/**
	 * The SQL condition for a WordPress core entry (Wire\Paths::is_core_path)
	 * on the path expression $p.
	 */
	private static function core_sql( string $p ): string {
		return "({$p} = 'wp-admin' OR {$p} = 'wp-includes' OR substr({$p}, 1, 9) = 'wp-admin/' OR substr({$p}, 1, 12) = 'wp-includes/'"
			. " OR (instr({$p}, '/') = 0 AND substr({$p}, -4) = '.php' AND {$p} != 'wp-config.php'))";
	}

	/**
	 * Whether a core entry outside any unit, other than $but, still gets
	 * other content (a file or a link; not only a mode or a time).
	 */
	public function core_content_pending( string $but ): bool {
		$p  = 'CAST(path AS TEXT)';
		$st = $this->pdo->prepare(
			"SELECT 1 FROM restore_items WHERE area = 'files' AND done = 0 AND unit IS NULL AND action IN ('fetch', 'link') AND {$p} != ? AND " . self::core_sql( $p ) . ' LIMIT 1'
		);
		$st->execute( array( $but ) );
		return false !== $st->fetchColumn();
	}

	/**
	 * Directories of the files area after $after_id, in id order (their metadata; the order does not matter: setting a directory's mtime changes no other).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	/**
	 * Pending core entries of one group, in the order the core step applies
	 * them (GitLab #108): writes of group 0 (wp-admin and wp-includes below
	 * its top level), then 1 (wp-includes' top-level files, which
	 * wp-settings.php loads first), then 2 (the root files: wp-settings.php,
	 * wp-load.php, index.php), so the bootstrap switches last; deletions
	 * (group null) children first, after every write. The entry $but is left
	 * out (wp-settings.php while the stand-in is there, #1180).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function pending_core( bool $deletes, ?int $group, int $limit, string $but = '' ): array {
		$p       = 'CAST(path AS TEXT)';
		$is_core = self::core_sql( $p );
		$top     = "(substr({$p}, 1, 12) = 'wp-includes/' AND instr(substr({$p}, 13), '/') = 0)";
		$root    = "(instr({$p}, '/') = 0)";
		$groups  = array(
			0 => "NOT {$top} AND NOT {$root}",
			1 => $top,
			2 => $root,
		);
		$sql     = "SELECT * FROM restore_items WHERE area = 'files' AND done = 0 AND unit IS NULL AND {$is_core}"
			. ( null === $group ? '' : ' AND ' . $groups[ $group ] ) . " AND {$p} != ?"
			. ' AND action ' . ( $deletes ? "= 'delete' ORDER BY path DESC" : "NOT IN ('delete', 'same', 'keep') ORDER BY path" ) . ' LIMIT ?';
		$st      = $this->pdo->prepare( $sql );
		$st->execute( array( $but, $limit ) );
		return array_map( array( self::class, 'row' ), $st->fetchAll( \PDO::FETCH_ASSOC ) );
	}

	public function dirs_after( int $after_id, int $limit ): array {
		$st = $this->pdo->prepare( "SELECT * FROM restore_items WHERE area = 'files' AND type = 'd' AND action != 'keep' AND id > ? ORDER BY id LIMIT ?" );
		$st->execute( array( $after_id, $limit ) );
		return array_map( array( self::class, 'row' ), $st->fetchAll( \PDO::FETCH_ASSOC ) );
	}

	/**
	 * Counts of the files area by action.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		$out = array();
		foreach ( $this->pdo->query( 'SELECT action, COUNT(*) AS n FROM restore_items GROUP BY action' ) as $r ) {
			$out[ (string) $r['action'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Database files of a table: its schema file and its chunks in order.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function db_files( string $schema_path, string $data_prefix ): array {
		$st = $this->pdo->prepare( "SELECT * FROM restore_items WHERE area = 'database' AND type = 'f' AND (path = ? OR substr(path, 1, ?) = ?) ORDER BY path" );
		$st->bindValue( 1, $schema_path, \PDO::PARAM_LOB );
		$st->bindValue( 2, strlen( $data_prefix ), \PDO::PARAM_INT );
		$st->bindValue( 3, $data_prefix, \PDO::PARAM_LOB );
		$st->execute();
		return array_map( array( self::class, 'row' ), $st->fetchAll( \PDO::FETCH_ASSOC ) );
	}

	/**
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>
	 */
	private static function row( array $r ): array {
		foreach ( array( 'id', 'size', 'mtime', 'mode', 'got', 'fetched', 'done' ) as $k ) {
			$r[ $k ] = (int) $r[ $k ];
		}
		$r['unit']   = null === $r['unit'] ? null : (int) $r['unit'];
		$r['path']   = (string) $r['path'];
		$r['target'] = (string) $r['target'];
		$r['sha256'] = (string) $r['sha256'];
		return $r;
	}

	// -- units ---------------------------------------------------------------

	public function add_unit( string $path ): int {
		$st = $this->pdo->prepare( "INSERT INTO restore_units (path, state) VALUES (?, 'new')" );
		$st->bindValue( 1, $path, \PDO::PARAM_LOB );
		$st->execute();
		return (int) $this->pdo->lastInsertId();
	}

	/**
	 * The id of the unit (add_unit) of $path that is still to be switched
	 * as a whole, or null.
	 */
	public function unit_id( string $path ): ?int {
		$st = $this->pdo->prepare( "SELECT id FROM restore_units WHERE path = ? AND state != 'done'" );
		$st->bindValue( 1, $path, \PDO::PARAM_LOB );
		$st->execute();
		$id = $st->fetchColumn();
		return false === $id ? null : (int) $id;
	}

	/**
	 * Those still to be switched, or $all.
	 *
	 * @return array<int,array{id:int,path:string,state:string}>
	 */
	public function units( bool $all = false ): array {
		$out = array();
		foreach ( $this->pdo->query( 'SELECT id, path, state FROM restore_units' . ( $all ? '' : " WHERE state != 'done'" ) . ' ORDER BY id' ) as $r ) {
			$out[] = array(
				'id'    => (int) $r['id'],
				'path'  => (string) $r['path'],
				'state' => (string) $r['state'],
			);
		}
		return $out;
	}

	public function set_unit_state( int $id, string $state ): void {
		$this->pdo->prepare( 'UPDATE restore_units SET state = ? WHERE id = ?' )->execute( array( $state, $id ) );
	}

	/**
	 * Bytes the whole-directory swaps copy from the site (unchanged files
	 * of the units), for the space check.
	 */
	public function unit_copy_bytes(): int {
		return (int) $this->pdo->query( "SELECT COALESCE(SUM(size), 0) FROM restore_items WHERE unit IS NOT NULL AND action IN ('same', 'meta')" )->fetchColumn();
	}

	/**
	 * Release a unit's items to the per-file swap (the unit cannot be
	 * swapped whole).
	 */
	public function dissolve_unit( int $id ): void {
		$this->pdo->prepare( 'UPDATE restore_items SET unit = NULL WHERE unit = ?' )->execute( array( $id ) );
		$this->set_unit_state( $id, 'done' );
	}

	/**
	 * @return array<int,array<string,mixed>> a unit's items in path order
	 */
	public function unit_items( int $id ): array {
		$st = $this->pdo->prepare( 'SELECT * FROM restore_items WHERE unit = ? ORDER BY path' );
		$st->execute( array( $id ) );
		return array_map( array( self::class, 'row' ), $st->fetchAll( \PDO::FETCH_ASSOC ) );
	}

	/**
	 * Whether a unit holds anything to change (a directory that is a link on
	 * the site is, linked_dirs).
	 */
	public function unit_changes( int $id ): bool {
		$st = $this->pdo->prepare( "SELECT 1 FROM restore_items WHERE unit = ? AND (action IN ('fetch', 'link', 'delete', 'meta') OR (type = 'd' AND length(target) > 0)) LIMIT 1" );
		$st->execute( array( $id ) );
		return false !== $st->fetchColumn();
	}

	/**
	 * Whether a unit holds a link that only a file by file switch leaves as
	 * it is: one the plan left out (the new directory would lack what stands
	 * in its place) or, with $any, every link (they cannot be made again in
	 * the new directory; GitLab #1239).
	 */
	public function unit_keeps_links( int $id, bool $any ): bool {
		$st = $this->pdo->prepare( "SELECT 1 FROM restore_items WHERE unit = ? AND type = ? AND action != 'delete'" . ( $any ? '' : " AND action = 'keep'" ) . ' LIMIT 1' );
		$st->execute( array( $id, Wire::TYPE_SYMLINK ) );
		return false !== $st->fetchColumn();
	}

	public function finish_unit( int $id ): void {
		$this->pdo->prepare( 'UPDATE restore_items SET done = 1 WHERE unit = ?' )->execute( array( $id ) );
		$this->set_unit_state( $id, 'done' );
	}

	// -- walk queue ------------------------------------------------------------

	public function push_dir( string $path ): void {
		$st = $this->pdo->prepare( 'INSERT INTO restore_walk (path) VALUES (?)' );
		$st->bindValue( 1, $path, \PDO::PARAM_LOB );
		$st->execute();
	}

	public function pop_dir(): ?string {
		$row = $this->pdo->query( 'SELECT id, path FROM restore_walk ORDER BY id DESC LIMIT 1' )->fetch();
		if ( ! $row ) {
			return null;
		}
		$this->pdo->prepare( 'DELETE FROM restore_walk WHERE id = ?' )->execute( array( $row['id'] ) );
		return (string) $row['path'];
	}

	// -- tables ------------------------------------------------------------------

	public function add_table( string $name ): void {
		$ord = (int) $this->pdo->query( 'SELECT COALESCE(MAX(ord), 0) + 1 FROM restore_tables' )->fetchColumn();
		$st  = $this->pdo->prepare( "INSERT OR IGNORE INTO restore_tables (name, ord, state) VALUES (?, ?, 'pending')" );
		$st->bindValue( 1, $name, \PDO::PARAM_LOB );
		$st->bindValue( 2, $ord, \PDO::PARAM_INT );
		$st->execute();
	}

	/** Take a planned table out of the restore (GitLab #850). */
	public function remove_table( string $name ): void {
		$st = $this->pdo->prepare( 'DELETE FROM restore_tables WHERE name = ?' );
		$st->bindValue( 1, $name, \PDO::PARAM_LOB );
		$st->execute();
	}

	/**
	 * @return array<int,array{name:string,ord:int,state:string,engine:string,fks:string[],checks:array<int,array<string,string>>}>
	 */
	public function tables(): array {
		$out = array();
		foreach ( $this->pdo->query( 'SELECT * FROM restore_tables ORDER BY ord' ) as $r ) {
			$out[] = array(
				'name'   => (string) $r['name'],
				'ord'    => (int) $r['ord'],
				'state'  => (string) $r['state'],
				'engine' => (string) $r['engine'],
				'fks'    => (array) json_decode( (string) $r['fks'], true ),
				'checks' => (array) json_decode( (string) $r['checks'], true ),
			);
		}
		return $out;
	}

	/**
	 * @param string[]                         $fks
	 * @param array<int,array<string,string>> $checks
	 */
	public function table_created( string $name, string $engine, array $fks, array $checks ): void {
		$st = $this->pdo->prepare( "UPDATE restore_tables SET state = 'created', engine = ?, fks = ?, checks = ? WHERE name = ?" );
		$st->bindValue( 1, $engine );
		$st->bindValue( 2, (string) json_encode( $fks, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) );
		$st->bindValue( 3, (string) json_encode( $checks, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) );
		$st->bindValue( 4, $name, \PDO::PARAM_LOB );
		$st->execute();
	}

	public function set_table_state( string $name, string $state ): void {
		$st = $this->pdo->prepare( 'UPDATE restore_tables SET state = ? WHERE name = ?' );
		$st->bindValue( 1, $state );
		$st->bindValue( 2, $name, \PDO::PARAM_LOB );
		$st->execute();
	}
}
