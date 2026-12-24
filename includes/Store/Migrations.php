<?php
/**
 * Migration chains of the plugin's SQLite stores. A chain is numbered from
 * 1 without gaps; a released step is never edited, changes are new steps.
 * Store::open() applies the steps above the database's user_version.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

use PDO;

/**
 * Schema definitions.
 */
final class Migrations {

	/**
	 * The main store.
	 *
	 * @return array<int,callable(PDO):void>
	 */
	public static function main(): array {
		return array(
			1 => static function ( PDO $pdo ) {
				$pdo->exec(
					'CREATE TABLE kv (k TEXT PRIMARY KEY, v TEXT NOT NULL);

					-- Jobs: the current one has current = 1; finished ones are history.
					CREATE TABLE jobs (
						id TEXT PRIMARY KEY, kind TEXT NOT NULL, state TEXT NOT NULL, phase TEXT NOT NULL,
						data TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL,
						finished INTEGER, current INTEGER NOT NULL DEFAULT 0
					);
					CREATE INDEX jobs_created ON jobs (created);

					-- Committed manifest: what the server holds after the last commit.
					-- audited_at: when the content was last hashed (rolling audit).
					CREATE TABLE manifest (
						path BLOB PRIMARY KEY, type TEXT NOT NULL, size INTEGER NOT NULL, mtime INTEGER NOT NULL,
						mode INTEGER NOT NULL, sha256 TEXT, target BLOB, audited_at INTEGER NOT NULL DEFAULT 0
					);

					-- Current scan (see ScanTable for the state columns).
					CREATE TABLE scan (
						id INTEGER PRIMARY KEY, path BLOB NOT NULL UNIQUE, type TEXT NOT NULL, size INTEGER NOT NULL,
						mtime INTEGER NOT NULL, mode INTEGER NOT NULL, sha256 TEXT, target BLOB, prev_sha TEXT,
						state INTEGER NOT NULL, hashed INTEGER NOT NULL DEFAULT 0, need INTEGER,
						done INTEGER NOT NULL DEFAULT 0, audited INTEGER NOT NULL DEFAULT 0
					);
					CREATE INDEX scan_work ON scan (state, need, done);
					CREATE TABLE scan_dirs (id INTEGER PRIMARY KEY AUTOINCREMENT, path BLOB NOT NULL);
					CREATE TABLE scan_failed (path BLOB PRIMARY KEY);

					-- Database chunk ranges: range idx of table tbl covers keys
					-- (hi of idx-1, hi]; the last range has hi NULL (open).
					CREATE TABLE db_ranges (tbl TEXT NOT NULL, idx INTEGER NOT NULL, hi TEXT, PRIMARY KEY (tbl, idx));

					-- Tables as of the last commit, and the results of the current run.
					CREATE TABLE db_tables (
						tbl TEXT PRIMARY KEY, rows INTEGER NOT NULL, chunks INTEGER NOT NULL, key TEXT NOT NULL,
						dumped_at INTEGER NOT NULL, sig TEXT NOT NULL
					);
					CREATE TABLE db_run (
						tbl TEXT PRIMARY KEY, rows INTEGER NOT NULL, chunks INTEGER NOT NULL, status TEXT NOT NULL,
						key TEXT NOT NULL, dumped_at INTEGER NOT NULL, snapshots INTEGER NOT NULL, sig TEXT NOT NULL
					);'
				);
			},
			2 => static function ( PDO $pdo ) {
				$pdo->exec(
					"-- Restore (WP 2.1, Store/RestoreState): the listed snapshot entries and
					-- the local deletions, with what the restore does to each.
					CREATE TABLE restore_items (
						id INTEGER PRIMARY KEY, area TEXT NOT NULL, path BLOB NOT NULL, type TEXT NOT NULL,
						size INTEGER NOT NULL, mtime INTEGER NOT NULL, mode INTEGER NOT NULL, sha256 TEXT, target BLOB,
						action TEXT NOT NULL, unit INTEGER, got INTEGER NOT NULL DEFAULT 0,
						fetched INTEGER NOT NULL DEFAULT 0, done INTEGER NOT NULL DEFAULT 0
					);
					CREATE UNIQUE INDEX restore_items_path ON restore_items (area, path);
					CREATE INDEX restore_items_work ON restore_items (action, fetched, done);
					-- Plugin and theme directories swapped as a whole.
					CREATE TABLE restore_units (id INTEGER PRIMARY KEY, path BLOB NOT NULL UNIQUE, state TEXT NOT NULL);
					-- Directories still to walk for local deletions.
					CREATE TABLE restore_walk (id INTEGER PRIMARY KEY AUTOINCREMENT, path BLOB NOT NULL);
					-- The restore's tables: their stripped foreign keys and renamed CHECKs.
					CREATE TABLE restore_tables (
						name BLOB PRIMARY KEY, ord INTEGER NOT NULL, state TEXT NOT NULL, engine TEXT NOT NULL DEFAULT '',
						fks TEXT NOT NULL DEFAULT '[]', checks TEXT NOT NULL DEFAULT '[]'
					);"
				);
			},
		);
	}

	/**
	 * The nonce store.
	 *
	 * @return array<int,callable(PDO):void>
	 */
	public static function nonces(): array {
		return array(
			1 => static function ( PDO $pdo ) {
				$pdo->exec(
					'CREATE TABLE nonces (n TEXT PRIMARY KEY, key_id TEXT NOT NULL, expires INTEGER NOT NULL);
					CREATE INDEX nonces_expires ON nonces (expires);
					CREATE TABLE meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);'
				);
				$pdo->prepare( "INSERT INTO meta (k, v) VALUES ('created', ?)" )->execute( array( (string) time() ) );
			},
		);
	}
}
