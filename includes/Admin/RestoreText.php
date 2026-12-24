<?php
/**
 * The words for the restore this site asked for (Restore\Status), in one
 * place: the Restore screen's progress and result, its REST route's answer
 * (GET kamra-backup/v1/admin/restore) and the strings assets/restore.js
 * shows with it.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Job\Job;
use KamraBackup\Restore\Status as RestoreStatus;

/**
 * Restore status texts.
 */
final class RestoreText {

	/** The REST answer's state when the site asked for no restore. */
	const NONE = 'none';

	/**
	 * The strings restore.js shows (it carries none of its own); the screen
	 * uses the same.
	 *
	 * @return array<string,string>
	 */
	public static function texts(): array {
		return array(
			'queued'    => __( 'The restore is queued. The service prepares the snapshot; this takes a few minutes for a large site.', 'kamra-backup' ),
			'running'   => __( 'Restoring:', 'kamra-backup' ),
			'done'      => __( 'The restore has finished. The site now holds the snapshot’s content.', 'kamra-backup' ),
			'failed'    => __( 'The restore failed:', 'kamra-backup' ),
			'loggedOut' => __( 'The site’s database was restored, which ended your login session. Log in again to see the result.', 'kamra-backup' ),
			'logIn'     => __( 'Log in', 'kamra-backup' ),
			'network'   => __( 'The status could not be loaded; retrying.', 'kamra-backup' ),
		);
	}

	/**
	 * The progress line of a restore that has not finished.
	 */
	public static function line( RestoreStatus $s ): string {
		if ( $s->decision_received() ) {
			return __( 'Your choice was received; the restore continues in a few seconds.', 'kamra-backup' );
		}
		$t = self::texts();
		return RestoreStatus::RUNNING === $s->state() ? $t['running'] . ' ' . self::phase( $s ) : $t['queued'];
	}

	/**
	 * Why a finished restore did not succeed, for people: the local job's
	 * failure, else what the service said.
	 */
	public static function failure( RestoreStatus $s ): string {
		$local = $s->local();
		if ( null !== $local && Job::FAILED === $local->state() ) {
			return Status::error_label( $local->error_code() );
		}
		if ( $s->unknown() ) {
			return __( 'the wpKamra service no longer knows this restore, for example because the site was connected again after it was requested', 'kamra-backup' );
		}
		return __( 'the service could not prepare or run the restore', 'kamra-backup' );
	}

	/**
	 * What a restore that did not finish had changed already (GitLab #547),
	 * also when the service ended it; '' when nothing.
	 */
	public static function partial( RestoreStatus $s ): string {
		return null === $s->local() ? '' : Status::partial_label( $s->local() );
	}

	/**
	 * The REST route's answer: state (queued, running, done, failed or
	 * none); for a failed restore the reason and what it had changed
	 * (partial, when something); for a running one its phase, its work
	 * counter and whether it waits for the administrator's choice (the
	 * screen then reloads to show the choice).
	 *
	 * @return array<string,mixed>
	 */
	public static function rest( ?RestoreStatus $s ): array {
		if ( null === $s ) {
			return array( 'state' => self::NONE );
		}
		$out = array( 'state' => $s->state() );
		if ( RestoreStatus::FAILED === $out['state'] ) {
			$out['reason'] = self::failure( $s );
			$partial       = self::partial( $s );
			if ( '' !== $partial ) {
				$out['partial'] = $partial;
			}
		} elseif ( RestoreStatus::RUNNING === $out['state'] ) {
			$out['phase']   = self::phase( $s );
			$out['work']    = $s->local()->counter( 'work' );
			$out['waiting'] = $s->awaits_decision();
		}
		return $out;
	}

	private static function phase( RestoreStatus $s ): string {
		$local = $s->local();
		return null === $local ? '' : Status::phase_label( $local->phase() );
	}
}
