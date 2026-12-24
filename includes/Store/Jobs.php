<?php
/**
 * Jobs: the current job and the history of finished ones.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

use KamraBackup\Job\Job;

/**
 * Job repository.
 */
final class Jobs {

	/** Finished jobs kept for the admin pages. */
	const KEEP = 50;

	/** @var \PDO */
	private $pdo;

	/** @var Files\Jobs|null the file store's table (GitLab #120) */
	private $f;

	public function __construct( Store $store ) {
		if ( $store->is_files() ) {
			$this->f = $store->tables()->jobs();
			return;
		}
		$this->pdo = $store->pdo();
	}

	public function current(): ?Job {
		if ( null !== $this->f ) {
			return $this->f->current();
		}
		$row = $this->pdo->query( 'SELECT data FROM jobs WHERE current = 1 LIMIT 1' )->fetch();
		return $row ? Job::from_json( (string) $row['data'] ) : null;
	}

	public function get( string $id ): ?Job {
		if ( null !== $this->f ) {
			return $this->f->get( $id );
		}
		$st = $this->pdo->prepare( 'SELECT data FROM jobs WHERE id = ?' );
		$st->execute( array( $id ) );
		$row = $st->fetch();
		return $row ? Job::from_json( (string) $row['data'] ) : null;
	}

	/**
	 * Save $job; $make_current moves the current marker to it.
	 */
	public function save( Job $job, bool $make_current = false ): void {
		if ( null !== $this->f ) {
			$this->f->save( $job, $make_current );
			return;
		}
		if ( $make_current ) {
			$this->pdo->exec( 'UPDATE jobs SET current = 0 WHERE current = 1' );
		}
		$created = $job->created();
		$vals    = array( $job->kind(), $job->state(), $job->phase(), $job->to_json(), $job->updated(), 0 === $job->finished_at() ? null : $job->finished_at() );
		// No UPSERT: hosts with SQLite < 3.24 are still common.
		$up = $this->pdo->prepare(
			'UPDATE jobs SET kind = ?, state = ?, phase = ?, data = ?, updated = ?, finished = ?' . ( $make_current ? ', current = 1, created = ?' : '' ) . ' WHERE id = ?'
		);
		$up->execute( array_merge( $vals, $make_current ? array( $created ) : array(), array( $job->id() ) ) );
		if ( 0 === $up->rowCount() ) {
			$this->pdo->prepare( 'INSERT INTO jobs (kind, state, phase, data, updated, finished, created, current, id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)' )
				->execute( array_merge( $vals, array( $created, $make_current ? 1 : 0, $job->id() ) ) );
		}
		if ( $make_current ) {
			$this->pdo->exec(
				'DELETE FROM jobs WHERE current = 0 AND id NOT IN (SELECT id FROM jobs WHERE current = 0 ORDER BY created DESC LIMIT ' . self::KEEP . ')'
			);
		}
	}

	/**
	 * Most recent jobs of a kind first ('' for every kind).
	 *
	 * @return Job[]
	 */
	public function recent( string $kind, int $limit, int $offset = 0 ): array {
		if ( null !== $this->f ) {
			return $this->f->recent( $kind, $limit, $offset );
		}
		$st = $this->pdo->prepare( 'SELECT data FROM jobs WHERE ? IN (\'\', kind) ORDER BY created DESC, id DESC LIMIT ? OFFSET ?' );
		$st->bindValue( 1, $kind );
		$st->bindValue( 2, $limit, \PDO::PARAM_INT ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- the plugin's own SQLite state store, not the WordPress database
		$st->bindValue( 3, $offset, \PDO::PARAM_INT ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- the plugin's own SQLite state store, not the WordPress database
		$st->execute();
		$out = array();
		foreach ( $st->fetchAll() as $row ) {
			$job = Job::from_json( (string) $row['data'] );
			if ( null !== $job ) {
				$out[] = $job;
			}
		}
		return $out;
	}

	/**
	 * The number of jobs of a kind ('' for every kind).
	 */
	public function count( string $kind ): int {
		if ( null !== $this->f ) {
			return $this->f->count( $kind );
		}
		$st = $this->pdo->prepare( 'SELECT COUNT(*) FROM jobs WHERE ? IN (\'\', kind)' );
		$st->execute( array( $kind ) );
		return (int) $st->fetchColumn();
	}

	/**
	 * The most recent job of a kind that finished in state $state.
	 */
	public function last_with_state( string $state, string $kind ): ?Job {
		if ( null !== $this->f ) {
			return $this->f->last_with_state( $state, $kind );
		}
		$st = $this->pdo->prepare( 'SELECT data FROM jobs WHERE state = ? AND kind = ? ORDER BY finished DESC LIMIT 1' );
		$st->execute( array( $state, $kind ) );
		$row = $st->fetch();
		return $row ? Job::from_json( (string) $row['data'] ) : null;
	}
}
