<?php
/**
 * Restore onto a fresh WordPress (WP 2.2, docs/PLUGIN.md "Restore onto a
 * fresh WordPress"): the state the restore phases share.
 *
 * The site paired with a restore key ("Restore an existing site") and asked
 * the service to restore the key's snapshot. That job runs the WP 2.1
 * phases with these differences, all keyed on the job's run block
 * ('fresh' = 1, set by the plan phase when the job is the one recorded in
 * KV_JOB):
 *
 *  - plan: another table prefix is accepted (the snapshot's tables get this
 *    site's prefix); after the listings it reads the requirement headers of
 *    the snapshot's plugins and themes (compat) and waits for the
 *    administrator's choice of the core mode (decide), the only time a
 *    restore waits for a person; "keep current core" marks every core path
 *    keep (never fetched, written or deleted);
 *  - db_adapt: on the imported tables, before anything of the site changes:
 *    the prefix carried into user_roles and the usermeta keys, and the
 *    serialization-safe search-replace of the snapshot's addresses by this
 *    site's;
 *  - db_swap: the imported active_plugins becomes this plugin alone and the
 *    theme is set aside (the snapshot's lists are kept in the job), so no
 *    old extension runs before it was checked;
 *  - recover: in a fresh request, the WordPress database upgrade, then the
 *    theme and the plugins are switched on one by one, each checked with a
 *    loopback request; one that breaks the site stays off and is listed.
 *
 * The phases ask the job's RestoreTarget (FreshTarget) for these
 * differences rather than testing the flag themselves (GitLab #708); this
 * class keeps the fresh restore's state in the key-value store.
 *
 * WordPress-free: the phases call WordPress only through the Environment.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Job\Job;
use KamraBackup\Store\Kv;

/**
 * Fresh-restore state.
 */
final class Fresh {

	/** Kv: the fresh restore this site asked for (JSON: job_id, mode, snapshot_id, source_site_id, at). */
	const KV_JOB = 'restore_fresh';
	/** Kv: the administrator's core mode for it (JSON: job_id, core). */
	const KV_DECISION = 'restore_decision';
	/** Kv: the last fresh restore's outcome for the admin screens (JSON). */
	const KV_REPORT = 'restore_fresh_report';

	/** Core modes. */
	const EXACT = 'exact';
	const KEEP  = 'keep';

	/** Seconds the service waits between ticks while the administrator decides. */
	const DECISION_POLL = 10;
	/** Seconds the administrator has to decide (the service fails a job without progress after 30 minutes). */
	const DECISION_TIMEOUT = 1500;

	/**
	 * Whether a restore job restores onto a fresh WordPress.
	 */
	public static function is_fresh( Job $job ): bool {
		return 1 === (int) $job->run( 'fresh', 0 );
	}

	/**
	 * The fresh restore recorded for this site, or null.
	 *
	 * @return array{job_id:string,mode:string,snapshot_id:string,source_site_id:string,at:int}|null
	 */
	public static function recorded( Kv $kv ): ?array {
		$v = json_decode( (string) $kv->get( self::KV_JOB ), true );
		if ( ! is_array( $v ) || ! isset( $v['job_id'] ) || ! is_string( $v['job_id'] ) ) {
			return null;
		}
		return array(
			'job_id'         => $v['job_id'],
			'mode'           => isset( $v['mode'] ) ? (string) $v['mode'] : '',
			'snapshot_id'    => isset( $v['snapshot_id'] ) ? (string) $v['snapshot_id'] : '',
			'source_site_id' => isset( $v['source_site_id'] ) ? (string) $v['source_site_id'] : '',
			'at'             => isset( $v['at'] ) ? (int) $v['at'] : 0,
		);
	}

	/**
	 * Record the fresh restore the site asked for.
	 */
	public static function record( Kv $kv, string $job_id, string $mode, string $snapshot_id, string $source_site_id, int $now ): void {
		$kv->set(
			self::KV_JOB,
			(string) json_encode(
				array(
					'job_id'         => $job_id,
					'mode'           => $mode,
					'snapshot_id'    => $snapshot_id,
					'source_site_id' => $source_site_id,
					'at'             => $now,
				)
			)
		);
		$kv->delete( self::KV_DECISION );
	}

	/**
	 * The administrator's core mode for the job ('' while undecided).
	 */
	public static function decision( Kv $kv, string $job_id ): string {
		$v = json_decode( (string) $kv->get( self::KV_DECISION ), true );
		if ( ! is_array( $v ) || ! isset( $v['job_id'], $v['core'] ) || $v['job_id'] !== $job_id ) {
			return '';
		}
		return in_array( $v['core'], array( self::EXACT, self::KEEP ), true ) ? $v['core'] : '';
	}

	/**
	 * Store the administrator's choice for the job: the core mode, and
	 * whether the snapshot's tables without its table prefix are restored
	 * too.
	 */
	public static function decide( Kv $kv, string $job_id, string $core, bool $others = false ): void {
		$kv->set(
			self::KV_DECISION,
			(string) json_encode(
				array(
					'job_id' => $job_id,
					'core'   => $core,
					'others' => $others,
				)
			)
		);
	}

	/**
	 * Whether the administrator chose to restore the snapshot's other tables.
	 */
	public static function include_others( Kv $kv, string $job_id ): bool {
		$v = json_decode( (string) $kv->get( self::KV_DECISION ), true );
		return is_array( $v ) && isset( $v['job_id'] ) && $v['job_id'] === $job_id && ! empty( $v['others'] );
	}

	/**
	 * The recorded fresh restore while it has not completed (no report of
	 * its job yet: never requested, failed, abandoned or running), or null.
	 * The Restore screen offers to start it again; a restore of its snapshot
	 * from the snapshot list runs as a fresh restore.
	 *
	 * @return array{job_id:string,mode:string,snapshot_id:string,source_site_id:string,at:int}|null
	 */
	public static function pending( Kv $kv ): ?array {
		$rec = self::recorded( $kv );
		if ( null === $rec || '' === $rec['snapshot_id'] ) {
			return null;
		}
		$report = json_decode( (string) $kv->get( self::KV_REPORT ), true );
		if ( is_array( $report ) && isset( $report['job_id'] ) && '' !== $rec['job_id'] && $report['job_id'] === $rec['job_id'] ) {
			return null;
		}
		return $rec;
	}

	/**
	 * Whether a restore of $snapshot_id must run as the pending fresh
	 * restore (an in-place restore would skip the table adaptation, the
	 * sandbox and the recover phase).
	 */
	public static function routes( Kv $kv, string $snapshot_id ): bool {
		$p = self::pending( $kv );
		return null !== $p && $p['snapshot_id'] === $snapshot_id;
	}

	/**
	 * Whether the job waits for the administrator's choice.
	 */
	public static function waiting( Job $job ): bool {
		return self::is_fresh( $job ) && 1 === (int) $job->run( 'waiting', 0 );
	}

	/**
	 * The core mode of a decided fresh restore ('' otherwise).
	 */
	public static function core( Job $job ): string {
		return (string) $job->run( 'core', '' );
	}
}
