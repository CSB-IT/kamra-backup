<?php
/**
 * What a restore that did not finish (failed, or ended by the service) has
 * changed already (GitLab #547, #548). The phases note it in the job's run
 * block before it happens: files_changed before the file swap's first
 * change of the site's files (FileSwapPhase), db_swapped once the RENAME
 * put the restored tables live (DbSwapPhase). The Restore screen tells the
 * administrator, and the tick's failure message the service, in what state
 * the site was left:
 *
 *  - files: files were written back, the database was not switched (the
 *    site runs the snapshot's files with its current database);
 *  - database: the tables of a very large network were being switched in
 *    batches (SwapBatches, GitLab #1233); the site's next visits, or the
 *    next backup or restore, finish that (OpenSwap), but not what follows.
 *    One that was taken back (GitLab #1260) is no such state any more;
 *  - some_files: a restore without the database stopped part way;
 *  - extensions: a restore onto a fresh WordPress switched the tables, but
 *    the recover phase did not switch the snapshot's plugins and theme on
 *    again (db_swap had set them aside).
 *
 * An in-place restore that stopped after its tables were switched (a
 * constraint that could not be re-added) is complete apart from what its
 * error names.
 *
 * WordPress-free.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Job\Job;

/**
 * A partly done restore.
 */
final class Partial {

	const NONE       = '';
	const FILES      = 'files';
	const SOME_FILES = 'some_files';
	const EXTENSIONS = 'extensions';
	const DATABASE   = 'database';

	/**
	 * The state a restore job that did not finish left the site in.
	 */
	public static function state( Job $job ): string {
		if ( Job::KIND_RESTORE !== $job->kind() || Job::DONE === $job->state() ) {
			return self::NONE;
		}
		if ( 1 === (int) $job->run( 'db_swapped', 0 ) ) {
			return RestoreTarget::of( $job )->recovers() ? self::EXTENSIONS : self::NONE;
		}
		if ( 1 === (int) $job->run( 'db_switching', 0 ) ) {
			return self::DATABASE;
		}
		if ( 1 !== (int) $job->run( 'files_changed', 0 ) ) {
			return self::NONE;
		}
		return RestoreScope::of( $job )->db ? self::FILES : self::SOME_FILES;
	}

	/**
	 * What the tries of a snapshot's restore onto this WordPress (Fresh),
	 * none of them complete, left here together (GitLab #1255): a try that
	 * ended early takes nothing away from an earlier one that got further.
	 * A restore of the whole database in place since then does.
	 *
	 * @param Job[] $jobs the site's restore jobs, the newest first
	 * @return string EXTENSIONS, DATABASE, FILES or NONE
	 */
	public static function of_fresh( array $jobs, string $snapshot_id ): string {
		$found = self::NONE;
		foreach ( $jobs as $job ) {
			if ( ! Fresh::is_fresh( $job ) ) {
				$scope = RestoreScope::of( $job );
				if ( 1 === (int) $job->run( 'db_swapped', 0 ) && $scope->db && ! $scope->tables ) {
					break;
				}
				continue;
			}
			if ( $snapshot_id !== $job->run( 'snapshot_id', '' ) ) {
				continue;
			}
			$state = self::state( $job );
			if ( self::EXTENSIONS === $state || self::DATABASE === $state ) {
				return $state;
			}
			if ( self::FILES === $state ) {
				$found = $state;
			}
		}
		return $found;
	}

	/**
	 * The state for the service (the tick's failure message), '' when the
	 * site has not changed or the restore is complete.
	 */
	public static function note( Job $job ): string {
		switch ( self::state( $job ) ) {
			case self::FILES:
				return 'files were already written back, but the database was not switched: start the restore again';
			case self::DATABASE:
				return 'the database was being switched table by table, which the site\'s next visits finish: start the restore again';
			case self::SOME_FILES:
				return 'some files were already written back: start the restore again';
			case self::EXTENSIONS:
				return 'the restored tables are live, but the snapshot\'s plugins and theme were not all switched on again';
		}
		return '';
	}

	/**
	 * The snapshot's plugins and theme a fresh restore left switched off:
	 * those of the snapshot (as db_swap recorded them) that are not active
	 * now, by their names from the compatibility listing where it has them.
	 *
	 * @param string[] $active     the active plugins now (option active_plugins, and a network's own)
	 * @param string   $stylesheet the theme now (option stylesheet)
	 * @return array{plugins:string[],theme:string}
	 */
	public static function left_off( Job $job, array $active, string $stylesheet ): array {
		$names = array();
		foreach ( (array) ( ( (array) $job->run( 'compat', array() ) )['extensions'] ?? array() ) as $e ) {
			if ( is_array( $e ) && isset( $e['type'], $e['file'], $e['name'] ) && '' !== (string) $e['name'] ) {
				$names[ $e['type'] . ':' . $e['file'] ] = (string) $e['name'];
			}
		}
		$plugins = array();
		foreach ( array_unique( array_merge( (array) $job->run( 'fresh_network_plugins', array() ), (array) $job->run( 'fresh_plugins', array() ) ) ) as $p ) {
			if ( is_string( $p ) && ! in_array( $p, $active, true ) ) {
				$plugins[] = $names[ 'plugin:' . $p ] ?? $p;
			}
		}
		$t     = (array) $job->run( 'fresh_theme', array() );
		$css   = isset( $t['stylesheet'] ) && '' !== $t['stylesheet'] ? (string) $t['stylesheet'] : ( isset( $t['template'] ) ? (string) $t['template'] : '' );
		$theme = '' !== $css && $css !== $stylesheet ? ( $names[ 'theme:' . $css ] ?? $css ) : '';
		return array(
			'plugins' => $plugins,
			'theme'   => $theme,
		);
	}
}
