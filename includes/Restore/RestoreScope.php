<?php
/**
 * A restore's scope (restore/info), as the phases read it: the wire scope's
 * kind, tables and paths, and whether the restore touches the files and the
 * database. Decoded once from the job's run block, where the tables and
 * paths are kept as base64 (raw bytes survive the JSON job state).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Job\Job;
use KamraBackup\Wire;

/**
 * A restore's scope.
 */
final class RestoreScope {

	/** @var string Wire::SCOPE_* */
	public $kind = Wire::SCOPE_ALL;
	/** @var string[] the selected tables (none: all, or none at all by kind) */
	public $tables = array();
	/** @var string[] the selected paths of the files area */
	public $paths = array();
	/** @var bool whether the restore touches the files */
	public $files = true;
	/** @var bool whether the restore touches the database */
	public $db = true;

	/**
	 * The scope of a decoded restore/info for the job's run block.
	 *
	 * @param array{kind:string,tables:string[],paths:string[]} $scope
	 * @return array<string,mixed>
	 */
	public static function to_run( array $scope ): array {
		return array(
			'kind'   => $scope['kind'],
			'tables' => array_map( 'base64_encode', $scope['tables'] ),
			'paths'  => array_map( 'base64_encode', $scope['paths'] ),
		);
	}

	/**
	 * The job's scope (to_run); everything when the run block has none.
	 */
	public static function of( Job $job ): self {
		$r         = (array) $job->run( 'scope', array() );
		$s         = new self();
		$s->kind   = isset( $r['kind'] ) ? (string) $r['kind'] : Wire::SCOPE_ALL;
		$s->tables = array_map( 'base64_decode', isset( $r['tables'] ) ? (array) $r['tables'] : array() );
		$s->paths  = array_map( 'base64_decode', isset( $r['paths'] ) ? (array) $r['paths'] : array() );
		$s->files  = Wire::SCOPE_ALL === $s->kind || Wire::SCOPE_FILES === $s->kind || array() !== $s->paths;
		$s->db     = Wire::SCOPE_ALL === $s->kind || Wire::SCOPE_DB === $s->kind || array() !== $s->tables;
		return $s;
	}

	/**
	 * Whether a files-area path is in the scope.
	 */
	public function has_path( string $rel ): bool {
		if ( ! $this->files ) {
			return false;
		}
		if ( ! $this->paths ) {
			return true;
		}
		foreach ( $this->paths as $p ) {
			if ( $rel === $p || 0 === strpos( $rel, $p . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a table of the snapshot is in the scope (a database scope
	 * without selected tables takes all).
	 */
	public function has_table( string $table ): bool {
		return $this->db && ( ! $this->tables || in_array( $table, $this->tables, true ) );
	}
}
