<?php
/**
 * Where a restore puts the snapshot's tables, and what that changes in the
 * phases (GitLab #708): in place (InPlaceTarget: the site's own snapshot
 * under its own table prefix) or onto a fresh WordPress (FreshTarget, WP
 * 2.2, Restore\Fresh). The plan resolves the target (start) and keeps it in
 * the job's run block ('fresh', and the prefixes 'prefix_from' and
 * 'prefix_to' once checked); every later phase reads it back (of) and asks
 * it: the plan's refusals, the tables it takes and the steps it adds, the
 * table prefix mapping, the active plugins before the swap, and whether
 * the tables are adapted before the swap and recovered after it.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\Connection;
use KamraBackup\Job\Context;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Job;

/**
 * A restore's target.
 */
abstract class RestoreTarget {

	/** @var string the snapshot's table prefix ('' when the names are kept) */
	protected $from;
	/** @var string the table prefix its tables get ('' when the names are kept) */
	protected $to;

	protected function __construct( string $from, string $to ) {
		$this->from = $from;
		$this->to   = $to;
	}

	/**
	 * The target of a restore job being planned: onto a fresh WordPress
	 * when the job is the fresh restore this site asked for ($fresh).
	 */
	public static function start( Job $job, bool $fresh ): self {
		if ( $fresh ) {
			$job->set_run( 'fresh', 1 );
		}
		return self::of( $job );
	}

	/**
	 * The target the plan resolved for the job.
	 */
	public static function of( Job $job ): self {
		if ( Fresh::is_fresh( $job ) ) {
			return new FreshTarget( (string) $job->run( 'prefix_from', '' ), (string) $job->run( 'prefix_to', '' ) );
		}
		return new InPlaceTarget( '', '' );
	}

	/**
	 * The snapshot's table prefix and the one its tables get (equal, both
	 * '', when the names are kept).
	 *
	 * @return array{0:string,1:string}
	 */
	public function prefixes(): array {
		return array( $this->from, $this->to );
	}

	/**
	 * The live name a snapshot table is restored under.
	 */
	public function final_name( string $name ): string {
		return Names::final_name( $name, $this->from, $this->to );
	}

	/**
	 * Refuse what the restore must not do (the plan, before anything is
	 * written).
	 *
	 * @param array<string,mixed> $info decoded RestoreInfo
	 * @throws Failure When the restore must not run.
	 */
	abstract public function check( Context $ctx, Job $job, array $info ): void;

	/**
	 * Whether a table of the snapshot's database listing is restored;
	 * the plan keeps the others and lists them ('other_tables').
	 */
	abstract public function takes( string $table ): bool;

	/**
	 * Refuse the snapshot's tables as the plan found them ($names: the
	 * tables taken), before the check of the core tables.
	 *
	 * @param string[] $names
	 * @throws Failure When the restore needs tables the snapshot lacks.
	 */
	abstract public function check_tables( array $names ): void;

	/**
	 * The table prefix whose options and users a full database restore
	 * must bring ($site: this site's prefix).
	 */
	abstract public function core_prefix( string $site ): string;

	/**
	 * The plan's step after the database listing: 'done', or 'compat'
	 * (which leads to 'decide').
	 */
	abstract public function after_db(): string;

	/**
	 * Refuse to replace a live table the restore must not replace (the
	 * swap, before the RENAME).
	 *
	 * @param string[]           $names the final names of the tables swapped
	 * @param array<string,bool> $live  the database's base tables
	 * @throws Failure When a table must not be replaced.
	 */
	abstract public function check_replace( array $names, array $live ): void;

	/**
	 * Adjust the imported active plugins (and theme) of the options table
	 * $dst before the swap.
	 */
	abstract public function adapt_plugins( ActivePlugins $plugins, Job $job, string $dst ): void;

	/**
	 * Adjust the imported list of the plugins that a multisite network has
	 * active on every site, before adapt_plugins(). $live and $dst: the
	 * network's sitemeta table, as it is and as imported (null: not
	 * replaced).
	 */
	abstract public function adapt_network_plugins( ActivePlugins $plugins, Job $job, string $live, ?string $dst ): void;

	/**
	 * Before the first table is switched. True when it stored something, which
	 * the caller commits first.
	 *
	 * @param string|null $blogs the imported blogs table of a network, quoted; null: not restored
	 * @param string[]    $names the final names of the restored tables
	 */
	abstract public function switching( Context $ctx, Connection $db, string $tok, ?string $blogs, array $names ): bool;

	/**
	 * Every table is switched.
	 */
	abstract public function switched( Context $ctx, string $tok ): void;

	/**
	 * Whether the imported tables are adapted to this site before the
	 * swap (DbAdaptPhase).
	 */
	abstract public function adapts(): bool;

	/**
	 * Whether the snapshot's theme and plugins are switched on again,
	 * checked, after the swap (RecoverPhase).
	 */
	abstract public function recovers(): bool;
}
