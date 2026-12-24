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
		if ( 1 !== (int) $job->run( 'files_changed', 0 ) ) {
			return self::NONE;
		}
		return RestoreScope::of( $job )->db ? self::FILES : self::SOME_FILES;
	}

	/**
	 * The state for the service (the tick's failure message), '' when the
	 * site has not changed or the restore is complete.
	 */
	public static function note( Job $job ): string {
		switch ( self::state( $job ) ) {
			case self::FILES:
				return 'files were already written back, but the database was not switched: start the restore again';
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
	 * @param string[] $active     the active plugins now (option active_plugins)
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
		foreach ( (array) $job->run( 'fresh_plugins', array() ) as $p ) {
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
