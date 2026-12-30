<?php
/**
 * Database dump in the PLAN §4 layout, table by table, resumable across
 * ticks (TableCursor), chunked by ChunkPolicy, uploaded in batches
 * (BatchUploader).
 *
 *  - Batches: finished tables wait for one another, so a batch (a delta and
 *    its packs) takes up to db_flush_bytes or BATCH_FILES files however
 *    small the tables are, not one table (GitLab #1175). What a tick leaves
 *    in the batch the next one sends first.
 *  - Checkpoints: between tables at most one every CHECKPOINT_EVERY, and
 *    always before a batch is sent, so a killed tick dumps again only
 *    tables the server has not seen. Within a table as the dumper asks.
 *  - Scope: the tables of this install's $wpdb->base_prefix; others only
 *    when enabled (REVIEW-PHASE0 §2 H3).
 *  - Session: pinned sql_mode and time_zone (Connection, M1).
 *  - Consistency: every tick runs inside START TRANSACTION WITH CONSISTENT
 *    SNAPSHOT; a table read in several ticks counts its snapshots, and its
 *    dumped_at is the first one's start minus 1 s (H2).
 *  - Clock: snapshot times come from the database server
 *    (UNIX_TIMESTAMP() read right before the snapshot starts), never from
 *    PHP, so the comparison with UPDATE_TIME uses one clock.
 *  - Unchanged tables are skipped when UPDATE_TIME is older than the
 *    committed dumped_at, it and CREATE_TIME are the same as at that dump
 *    (another table under the name has its own, GitLab #1182), neither the
 *    columns and key nor the CREATE TABLE (indexes, defaults, options)
 *    changed and the table was not emptied since; only for InnoDB tables
 *    without partitions on MySQL >= 8.0 or MariaDB (times()), and only
 *    after a self-check showed that UNIX_TIMESTAMP(UPDATE_TIME) does not
 *    depend on the session time zone; otherwise every table is dumped. The
 *    first table whose time decides anything is the one checked
 *    (times_hold()), so no query looks at every table. A full dump runs at
 *    least every db_full_interval.
 *  - A column change between ticks restarts the table (M4), and so do temp
 *    files of it that are gone or cut (GitLab #1200); chunk indexes
 *    already placed in this run and not produced again are overwritten with
 *    header-only files, so no stale INSERTs survive.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Db\BatchUploader;
use KamraBackup\Db\ChunkPolicy;
use KamraBackup\Db\Connection;
use KamraBackup\Db\ObjectDumper;
use KamraBackup\Db\SqlError;
use KamraBackup\Db\TableCursor;
use KamraBackup\Db\TableDumper;
use KamraBackup\Db\TableInfo;
use KamraBackup\Db\TableLister;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Job\Transient;
use KamraBackup\Protocol\BatchSender;
use KamraBackup\Protocol\Uploader;
use KamraBackup\Restore\SqlObjects;
use KamraBackup\Store\Kv;
use KamraBackup\Wire;
use KamraBackup\Wire\Paths;

/**
 * The database phase.
 */
final class DbPhase implements Phase {

	/**
	 * Files a batch holds between two tables: 200 small tables (a schema
	 * and a chunk each). The batch is part of the job's cursor, which a
	 * checkpoint writes, and its delta request carries an entry for each.
	 */
	const BATCH_FILES = 400;
	/**
	 * Seconds of work between tables that a killed tick may do again: a
	 * checkpoint writes the whole job with a sync to disk, several
	 * milliseconds, more than a small table's dump takes.
	 */
	const CHECKPOINT_EVERY = 1.0;
	/** A table whose temp files are lost starts over at most this often; then the ticks fail. */
	const MAX_LOST = 3;

	/** @var Context */
	private $ctx;
	/** @var Connection */
	private $db;
	/** @var TableDumper */
	private $dumper;
	/** @var BatchUploader */
	private $batch;
	/** @var Job */
	private $job;
	/** @var RunFacts */
	private $facts;
	/** @var int */
	private $tick = 0;
	/** @var int */
	private $snap_at = 0;
	/** @var float when this tick checkpointed last (microtime) */
	private $saved_at = 0.0;
	/** @var bool the job holds work since then */
	private $unsaved = false;

	public function __construct( Context $ctx ) {
		$this->ctx    = $ctx;
		$c            = $ctx->config;
		$this->dumper = new TableDumper( $ctx->tmp( 'dump' ), $c->int( 'db_chunk_bytes' ), $c->int( 'db_stmt_bytes' ), $c->int( 'db_batch_bytes' ), $c->int( 'db_flush_bytes' ) );
	}

	public function step( Job $job, Deadline $deadline ): bool {
		$this->job   = $job;
		$this->facts = new RunFacts( $job );
		try {
			$this->db = Connection::open( $this->ctx->env->db_params() );
		} catch ( SqlError $e ) {
			throw new Transient( $e->getMessage() );
		}
		$this->dumper->set_charset( $this->db->charset() );
		$this->tick = (int) $job->cursor( 'tick', 0 ) + 1;
		$job->set_cursor( 'tick', $this->tick );
		// The server's clock, taken before the snapshot starts: the snapshot
		// sees everything committed before this second.
		$this->snap_at = (int) $this->db->scalar( 'SELECT UNIX_TIMESTAMP()' );
		if ( ! $this->db->try_query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' ) ) {
			$this->db->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' );
		}
		$job->count( 'db_snapshots' );
		try {
			return $this->run( $deadline );
		} finally {
			$this->db->try_query( 'COMMIT' );
			$this->db->close();
		}
	}

	private function run( Deadline $deadline ): bool {
		$job = $this->job;
		if ( null === $job->cursor( 'tables' ) ) {
			$this->batch = new BatchUploader( array(), $job->cursor( 'session' ) );
			$this->init();
		} else {
			$this->batch = new BatchUploader( (array) $job->cursor( 'pending', array() ), $job->cursor( 'session' ) );
		}
		$tables = (array) $job->cursor( 'tables' );
		$begins = true;
		while ( true ) {
			$ti = (int) $job->cursor( 'ti', 0 );
			$tc = $job->cursor( 't' );
			$t  = is_array( $tc ) ? TableCursor::from_array( $tc ) : null;
			// what an earlier tick queued, looked at before any of it is sent
			$lost = $begins && null !== $t && ( $this->batch->lost( self::data_dir( $t->name ) ) || $this->batch->lost( Paths::db_schema_path( $t->name ) ) );
			if ( ! $lost && $this->flush_due( null === $t, $begins, $ti >= count( $tables ), $deadline ) ) {
				if ( ! $this->flush( $deadline ) ) {
					return false;
				}
				$begins = false;
				continue;
			}
			$begins = false;
			if ( $deadline->expired() ) {
				return false;
			}
			if ( $ti >= count( $tables ) ) {
				if ( true !== $this->facts->db_times_hold() ) {
					$this->facts->set_db_full(); // no time was trusted, so every table was dumped
				}
				return true;
			}
			$name = (string) $tables[ $ti ];
			try {
				$info = TableInfo::load( $this->db, $name );
				if ( null === $info ) {
					$this->vanished( $name, $t );
					continue;
				}
				if ( null === $t ) {
					$this->start_table( $info );
					continue;
				}
				if ( $info->signature() !== $t->sig ) {
					$job->warn( 'db_schema_changed', $name, 'the table restarts' );
					$this->restart( $t, $info );
					continue;
				}
				if ( $lost ) {
					$this->dump_again( $t, $info );
					continue;
				}
				if ( TableCursor::POLICY_OFFSET === $t->policy && TableCursor::ORDER_EXACT !== $t->order ) {
					// An offset counted in another order (a dump begun by
					// 1.0.0 and resumed after the update) points at other
					// rows in this one: the table starts over (GitLab #538).
					$this->restart( $t, $info );
					continue;
				}
				if ( TableCursor::POLICY_OFFSET === $t->policy && ! $t->shifted && $t->tick !== $this->tick && $this->changed_since( $info->name, $t->first_snap ) ) {
					// Offsets of an earlier snapshot may now point elsewhere.
					$t->shifted = true;
					$job->warn( 'db_table_offset_inconsistent', $name, 'changed between the snapshots of a dump without a key; rows may be missing or doubled' );
				}
				$t->snapshot( $this->tick, $this->snap_at );
				$policy = ChunkPolicy::for_cursor( $t, $this->ctx->ranges(), $this->ctx->config->int( 'db_chunk_bytes' ) );
				$rows0  = $t->rows;
				$out    = $this->dumper->dump( $this->db, $info, $t, $policy, $this->batch, $deadline, $this->checkpointer( $t ) );
				$job->work( (int) ceil( ( $t->rows - $rows0 ) / 1000 ) );
				$job->count( 'db_rows', $t->rows - $rows0 );
				if ( TableDumper::LOST === $out ) {
					$this->dump_again( $t, $info );
					continue;
				}
				if ( TableDumper::DONE === $out ) {
					$this->finish_table( $t, $info );
					continue;
				}
				$this->save( $t );
				if ( TableDumper::PAUSED === $out ) {
					return false;
				}
			} catch ( SqlError $e ) {
				if ( SqlError::NO_SUCH_TABLE === $e->getCode() ) {
					$this->vanished( $name, $t );
					continue;
				}
				if ( SqlError::TABLE_DEF_CHANGED === $e->getCode() && null !== $t ) {
					// The table was altered under the snapshot: start it over
					// in the next tick's snapshot.
					$job->warn( 'db_schema_changed', $name, 'altered during the dump' );
					$info = TableInfo::load( $this->db, $name );
					if ( null !== $info ) {
						$this->restart( $t, $info );
					}
					return false;
				}
				throw $e;
			}
		}
	}

	/**
	 * Whether the batch goes now: when it is full; between two tables also
	 * when the tick begins (what the last one left, which then has the tick
	 * to itself, BatchSender) and after the last table; within a table also
	 * at the tick's end. Between tables a tick that is over leaves the batch
	 * to the next one: nothing more would fit.
	 *
	 * @param bool $between no table is begun
	 * @param bool $begins  nothing was done in this tick yet
	 * @param bool $last    no table is left
	 */
	private function flush_due( bool $between, bool $begins, bool $last, Deadline $deadline ): bool {
		if ( $this->batch->is_empty() ) {
			return false;
		}
		$full = $this->batch->pending_bytes() >= $this->ctx->config->int( 'db_flush_bytes' );
		if ( ! $between ) {
			return $full || $deadline->expired();
		}
		return ! $deadline->expired() && ( $full || $begins || $last || $this->batch->count() >= self::BATCH_FILES );
	}

	/**
	 * The warning's text: how many views and triggers are left out, the
	 * first ten of each named with the reason, and why.
	 *
	 * @param string[]                                  $views
	 * @param array<int,array{name:string,table:string}> $triggers
	 * @param array<string,string>                      $reasons view name or "trigger name on table" => reason
	 * @param bool                                      $service_old the service does not take them (tick version < 3)
	 */
	public static function not_dumped_detail( array $views, array $triggers, array $reasons = array(), bool $service_old = true ): string {
		$why   = static function ( string $key ) use ( $reasons ): string {
			return isset( $reasons[ $key ] ) ? $key . ': ' . $reasons[ $key ] : $key;
		};
		$parts = array();
		if ( $views ) {
			$parts[] = count( $views ) . ( 1 === count( $views ) ? ' view' : ' views' ) . ' (' . implode( '; ', array_map( $why, array_slice( $views, 0, 10 ) ) ) . ( count( $views ) > 10 ? '; ...' : '' ) . ')';
		}
		if ( $triggers ) {
			$named = array();
			foreach ( array_slice( $triggers, 0, 10 ) as $t ) {
				$named[] = $why( $t['name'] . ' on ' . $t['table'] );
			}
			$parts[] = count( $triggers ) . ( 1 === count( $triggers ) ? ' trigger' : ' triggers' ) . ' (' . implode( '; ', $named ) . ( count( $triggers ) > 10 ? '; ...' : '' ) . ')';
		}
		if ( $service_old ) {
			return implode( ' and ', $parts ) . ': not backed up, as the server does not take views and triggers yet; a restore does not recreate them';
		}
		return implode( ' and ', $parts ) . ': not backed up, as they are outside what a restore may run (docs: "Views and triggers"); a restore does not recreate them';
	}

	/**
	 * The warning's text for the tables left out (TableLister::filter's
	 * skipped), by why: without this site's prefix, of another install whose
	 * longer prefix begins with it (GitLab #1184), or with a name that fits
	 * no file. The first ten of each named.
	 *
	 * @param string[] $tables
	 * @param bool     $others other installs' tables are backed up too, so only the name can be why
	 */
	public static function left_out_detail( array $tables, string $prefix, bool $others, bool $case_insensitive ): string {
		$why = array();
		foreach ( $tables as $t ) {
			$start = substr( $t, 0, strlen( $prefix ) );
			if ( ! $others && 0 !== ( $case_insensitive ? strcasecmp( $start, $prefix ) : strcmp( $start, $prefix ) ) ) {
				$why[ 'without the prefix ' . $prefix ][] = $t;
				continue;
			}
			try {
				Paths::db_schema_path( $t );
				$why[ 'of another installation, whose longer prefix begins with ' . $prefix ][] = $t;
			} catch ( \InvalidArgumentException $e ) {
				$why['whose name is too long for a file of the backup'][] = $t;
			}
		}
		$parts = array();
		foreach ( $why as $reason => $names ) {
			$n       = count( $names );
			$parts[] = $n . ( 1 === $n ? ' table ' : ' tables ' ) . $reason . ': ' . implode( ', ', array_slice( $names, 0, 10 ) ) . ( $n > 10 ? ', ...' : '' );
		}
		return implode( '; ', $parts );
	}

	/**
	 * The warning's text for the triggers backed up whose sql_mode holds
	 * modes a restore does not carry (#1071): a restore creates them under
	 * sql_mode '', and a trigger runs under the mode it was created under.
	 * The first ten named with those modes.
	 *
	 * @param array<int,array{name:string,table:string,modes:string[]}> $triggers
	 */
	public static function modes_detail( array $triggers ): string {
		$named = array();
		foreach ( array_slice( $triggers, 0, 10 ) as $t ) {
			$named[] = $t['name'] . ' on ' . $t['table'] . ': ' . implode( ', ', $t['modes'] );
		}
		return count( $triggers ) . ( 1 === count( $triggers ) ? ' trigger' : ' triggers' ) . ' (' . implode( '; ', $named ) . ( count( $triggers ) > 10 ? '; ...' : '' ) . "): backed up, but a restore recreates them without these SQL modes of their creation, and they then run as under sql_mode '' (without STRICT_TRANS_TABLES, for one, a value too long for its column is cut instead of refused)";
	}

	/**
	 * The warning's text for the tables whose triggers the database user
	 * cannot read (#1079): the first ten named.
	 *
	 * @param string[] $tables
	 * @param int      $all    the dump's tables
	 */
	public static function blind_detail( array $tables, int $all ): string {
		$n     = count( $tables );
		$which = $n === $all ? 'any of the ' . $n . ( 1 === $n ? ' table' : ' tables' ) : $n . ' of the ' . $all . ' tables';
		return 'the database user has no TRIGGER privilege on ' . $which . ' (' . implode( ', ', array_slice( $tables, 0, 10 ) ) . ( $n > 10 ? ', ...' : '' ) . '): the server does not give it their triggers (MySQL does not even list them), so they are not backed up and a restore does not recreate them; grant the user TRIGGER on the database to back them up';
	}

	/**
	 * The warning's text when the views and triggers cannot be listed.
	 */
	public static function unlisted_detail( SqlError $e ): string {
		return 'the views and triggers could not be listed (' . $e->getMessage() . '): none is backed up, and a restore does not recreate them';
	}

	/**
	 * The views and triggers of the dump's scope: those within the grammar
	 * into Paths::DB_OBJECTS_PATH when the service takes the file (tick
	 * version Wire::DB_OBJECTS_TICK_VERSION; an older one refuses it and
	 * would fail the backup), the others named in the run's facts and the
	 * warning. Never a reason to fail the backup: a listing that fails
	 * leaves them all out, unnamed, and says so (db_views_triggers_unlisted,
	 * #1068).
	 *
	 * @param string[] $tables
	 */
	private function objects( array $tables ): void {
		$job = $this->job;
		try {
			$out = ObjectDumper::dump( $this->db, $this->ctx->env->table_prefix(), $this->ctx->config->bool( 'db_other_tables' ), $tables );
		} catch ( SqlError $e ) {
			$this->facts->set_not_dumped( array(), array() );
			$job->warn( 'db_views_triggers_unlisted', '', self::unlisted_detail( $e ) );
			return;
		}
		$service_old = $this->ctx->kv()->int( Kv::SERVICE_TICK_VERSION ) < Wire::DB_OBJECTS_TICK_VERSION;
		$views       = array();
		$triggers    = array();
		$reasons     = array();
		if ( $service_old ) {
			$views    = $out['views'];
			$triggers = $out['triggers'];
		} elseif ( $out['stmts'] ) {
			$this->batch->add( $this->dumper->write_objects( $out['stmts'] ), Paths::DB_OBJECTS_PATH );
			$job->count( 'db_views', count( $out['views'] ) );
			$job->count( 'db_triggers', count( $out['triggers'] ) );
			if ( $out['modes'] ) {
				$modes = $out['modes'];
				usort(
					$modes,
					static function ( array $a, array $b ): int {
						return strcmp( $a['name'], $b['name'] );
					}
				);
				$job->warn( 'db_triggers_sql_mode', '', self::modes_detail( $modes ) );
			}
		}
		if ( $out['blind'] ) {
			$job->warn( 'db_triggers_not_visible', '', self::blind_detail( $out['blind'], count( $tables ) ) );
		}
		foreach ( $out['refused'] as $r ) {
			if ( SqlObjects::VIEW === $r['kind'] ) {
				$views[]               = $r['name'];
				$reasons[ $r['name'] ] = $r['reason'];
			} else {
				$triggers[]                                   = array(
					'name'  => $r['name'],
					'table' => $r['table'],
				);
				$reasons[ $r['name'] . ' on ' . $r['table'] ] = $r['reason'];
			}
		}
		sort( $views, SORT_STRING );
		usort(
			$triggers,
			static function ( array $a, array $b ): int {
				return strcmp( $a['name'], $b['name'] );
			}
		);
		$this->facts->set_not_dumped( $views, $triggers );
		if ( $views || $triggers ) {
			$job->warn( 'db_views_triggers_not_dumped', '', self::not_dumped_detail( $views, $triggers, $service_old ? array() : $reasons, $service_old ) );
		}
	}

	private function init(): void {
		$job  = $this->job;
		$list = TableLister::tables( $this->db, $this->ctx->env->table_prefix(), $this->ctx->config->bool( 'db_other_tables' ) );
		if ( $list['skipped'] ) {
			$job->warn( 'db_tables_left_out', '', self::left_out_detail( $list['skipped'], $this->ctx->env->table_prefix(), $this->ctx->config->bool( 'db_other_tables' ), $this->db->case_insensitive_names() ) );
		}
		$this->objects( $list['tables'] );
		$this->facts->set_db( ! $this->skip_allowed(), $this->knows_times() ? null : false, $this->db->server_info() );
		$this->ctx->tables()->clear_run();
		$this->ctx->ranges()->retain( $list['tables'] );
		$job->set_cursor( 'tables', $list['tables'] );
		$job->set_cursor( 'ti', 0 );
		$this->persist_batch();
	}

	/**
	 * Whether the server keeps UPDATE_TIME for InnoDB tables: MySQL >= 8.0 or
	 * MariaDB.
	 */
	private function knows_times(): bool {
		$version = (string) $this->db->scalar( 'SELECT VERSION()' );
		return false !== stripos( $version, 'mariadb' ) || version_compare( $version, '8.0', '>=' );
	}

	/**
	 * Whether UPDATE_TIME can be trusted here: UNIX_TIMESTAMP(UPDATE_TIME)
	 * is the same under two session time zones (the value is converted, not
	 * a wall-clock string) and not in the future. That is a property of the
	 * server, so one table shows it for the whole run: $table, the first
	 * whose known time (times(): InnoDB, without partitions) decides
	 * something. A run without such a table trusts nothing and skips
	 * nothing. To look for a table instead, the newest of all, makes
	 * MariaDB open every one, a minute for 49,000 (GitLab #1245).
	 */
	private function times_hold( string $table ): bool {
		$known = $this->facts->db_times_hold();
		if ( null !== $known ) {
			return $known;
		}
		$q = 'SELECT UNIX_TIMESTAMP(UPDATE_TIME), UNIX_TIMESTAMP() FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $this->db->quote( $table );
		$a = $this->db->query( $q )->fetch_row();
		$this->db->query( "SET SESSION time_zone = '+05:30'" );
		$b = $this->db->query( $q )->fetch_row();
		$this->db->query( "SET SESSION time_zone = '" . Connection::TIME_ZONE . "'" );
		if ( ! isset( $a[0], $b[0] ) ) {
			return false; // InnoDB forgot it meanwhile (times()): this table is dumped, the next one is asked
		}
		$holds = (string) $a[0] === (string) $b[0] && (int) $a[0] <= (int) $a[1] + 1;
		$this->facts->set_db_times_hold( $holds );
		if ( ! $holds ) {
			$this->facts->set_db_full(); // nothing was skipped yet, and nothing will be
		}
		return $holds;
	}

	private function skip_allowed(): bool {
		if ( ! $this->ctx->config->bool( 'db_skip_unchanged' ) ) {
			return false;
		}
		$last = $this->ctx->kv()->int( Kv::DB_LAST_FULL );
		return $last > 0 && $this->ctx->now() - $last < $this->ctx->config->int( 'db_full_interval' );
	}

	/**
	 * The UPDATE_TIME rule: unchanged iff the server reports a last change
	 * strictly before the committed dumped_at and the columns and the whole
	 * CREATE TABLE are the same (a DDL that changes no row, such as ADD
	 * INDEX, need not move UPDATE_TIME; GitLab #597). An unknown last change
	 * means "dump".
	 *
	 * A last change before the dump is not enough (GitLab #1182): a table
	 * renamed into the place of another keeps its own, older one, and the
	 * server's clock can be set back. So the times must be the very ones the
	 * dump saw, whichever way they moved. MariaDB's TRUNCATE moves neither;
	 * what it leaves is an empty table, and rows added since have their time.
	 * While the server's clock is behind the dump's, a change could get the
	 * very second of the old one again: then the table is dumped.
	 *
	 * @param array{created:?int,changed:?int} $times times() of the table now
	 */
	private function unchanged( TableInfo $info, array $times ): ?array {
		if ( $this->facts->db_full() ?? true ) {
			return null;
		}
		$prev = $this->ctx->tables()->committed( $info->name );
		if ( null === $prev || 0 !== strpos( $prev['sig'], $info->signature() . ':' ) ) {
			return null;
		}
		if ( null === $times['changed'] || $times['changed'] >= $prev['dumped_at'] || $prev['dumped_at'] > $this->snap_at ) {
			return null;
		}
		$schema = TableDumper::schema_signature( TableDumper::create_table( $this->db, $info->name ) );
		if ( self::table_sig( $info->signature(), $schema, self::stamp( $times ) ) !== $prev['sig'] || ! $this->times_hold( $info->name ) ) {
			return null;
		}
		return 0 === $prev['rows'] || $this->has_rows( $info->name ) ? $prev : null;
	}

	/**
	 * Whether this tick's snapshot sees a row in $table; false also when
	 * the table was altered or truncated under the snapshot (its dump then
	 * finds that out and starts over).
	 */
	private function has_rows( string $table ): bool {
		try {
			return null !== $this->db->scalar( 'SELECT 1 FROM ' . Connection::ident( $table ) . ' LIMIT 1' );
		} catch ( SqlError $e ) {
			if ( SqlError::TABLE_DEF_CHANGED === $e->getCode() ) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * The server's times of $table: when it was created and when it was
	 * changed last (CREATE_TIME, UPDATE_TIME). changed is null when the
	 * server does not know it, which never means "unchanged" (GitLab #1181):
	 *
	 *  - NULL: InnoDB keeps the time in memory only. It is gone after a
	 *    restart, after a rebuild of the table and when InnoDB evicts the
	 *    table from its dictionary cache (more tables than
	 *    table_definition_cache), and is back with the next change.
	 *  - A table with partitions: the server reports the newest time of its
	 *    partitions and leaves out those it has none of, so when it evicted
	 *    the partition that changed last, an older time of another one hides
	 *    the change.
	 *  - Another engine than InnoDB.
	 *
	 * @return array{created:?int,changed:?int}
	 */
	private function times( string $table ): array {
		$row   = $this->db->query(
			'SELECT UNIX_TIMESTAMP(UPDATE_TIME), ENGINE, CREATE_OPTIONS, UNIX_TIMESTAMP(CREATE_TIME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $this->db->quote( $table )
		)->fetch_row();
		$known = $row && null !== $row[0] && 0 === strcasecmp( (string) $row[1], 'InnoDB' ) && false === stripos( (string) $row[2], 'partitioned' );
		return array(
			'created' => $row && null !== $row[3] ? (int) $row[3] : null,
			'changed' => $known ? (int) $row[0] : null,
		);
	}

	/**
	 * The times as recorded with a dumped table: "<created>-<changed>", a
	 * time the server does not know left out.
	 *
	 * @param array{created:?int,changed:?int} $times
	 */
	private static function stamp( array $times ): string {
		return $times['created'] . '-' . $times['changed'];
	}

	/**
	 * The signature recorded with a dumped table (db_run/db_tables sig): its
	 * columns and key, its schema file, and the server's times of it when
	 * its dump began. A record of an older plugin lacks the last part (up to
	 * 1.3.1) or the last two (1.0.0) and so never matches: such a table is
	 * dumped once.
	 */
	private static function table_sig( string $columns, string $schema, string $stamp ): string {
		return $columns . ':' . $schema . ':' . $stamp;
	}

	/**
	 * Queue $info's schema file and remember what it holds in $t.
	 *
	 * @throws SqlError On an SQL error.
	 */
	private function add_schema( TableCursor $t, TableInfo $info ): void {
		$create        = TableDumper::create_table( $this->db, $info->name );
		$t->schema_sig = TableDumper::schema_signature( $create );
		$this->batch->add( $this->dumper->write_schema( $info->name, $create ), Paths::db_schema_path( $info->name ) );
	}

	/**
	 * The table at the cursor's index, not begun yet: recorded unchanged,
	 * skipped, or begun.
	 */
	private function start_table( TableInfo $info ): void {
		$job   = $this->job;
		$times = $this->times( $info->name );
		$prev  = $this->unchanged( $info, $times );
		if ( null !== $prev ) {
			$this->ctx->tables()->record( $info->name, $prev['rows'], $prev['chunks'], Wire::TABLE_UNCHANGED, $prev['key'], $prev['dumped_at'], 0, $prev['sig'] );
			$job->count( 'db_tables_unchanged' );
			$this->next_table();
			return;
		}
		if ( Wire::TABLE_KEY_NONE === $info->key_type && $info->has_lob() && $this->data_length( $info->name ) > $this->ctx->config->int( 'db_single_max' ) ) {
			// No key, too big for one file, and not exactly orderable.
			$job->warn( 'db_table_skipped', $info->name, 'no primary or unique key, TEXT/BLOB columns, larger than ' . (int) ( $this->ctx->config->int( 'db_single_max' ) / 1048576 ) . ' MiB' );
			$job->count( 'db_tables_skipped' );
			$this->next_table();
			return;
		}
		$t       = new TableCursor();
		$t->name = $info->name;
		$this->begin_table( $t, $info, $times );
		$this->checkpoint_soon();
	}

	/**
	 * Begin the dump of $t (new, or started over) with $info's columns,
	 * key and schema: the chunk policy, this tick's snapshot, the schema
	 * file queued; the caller checkpoints the cursor. $times are read before
	 * the first row: a change or a swap after that shows in the next run.
	 *
	 * @param array{created:?int,changed:?int} $times
	 * @throws SqlError On an SQL error.
	 */
	private function begin_table( TableCursor $t, TableInfo $info, array $times ): void {
		$t->stamp   = self::stamp( $times );
		$t->key     = $info->key_type;
		$t->sig     = $info->signature();
		$t->key_sig = $info->key_signature();
		$this->choose_policy( $t, $info ); // drops ranges cut by another key
		$t->snapshot( $this->tick, $this->snap_at );
		$this->add_schema( $t, $info );
		$this->job->set_cursor( 't', $t->to_array() );
		$this->persist_batch();
	}

	/**
	 * Move on to the next table: the table cursor cleared, the index
	 * advanced, the batch persisted with them in one checkpoint, now or
	 * soon (every way a table ends goes through here).
	 */
	private function next_table(): void {
		$this->job->set_cursor( 't', null );
		$this->job->set_cursor( 'ti', (int) $this->job->cursor( 'ti', 0 ) + 1 );
		$this->persist_batch();
		$this->checkpoint_soon();
	}

	private function checkpoint(): void {
		$this->ctx->checkpoint( $this->job );
		$this->saved_at = microtime( true );
		$this->unsaved  = false;
	}

	/**
	 * Checkpoint unless the last one is less than CHECKPOINT_EVERY old. The
	 * store's rows and the job are committed together by the next one, so a
	 * killed tick takes both back; the temp files of the tables dumped again
	 * are written over.
	 */
	private function checkpoint_soon(): void {
		$this->unsaved = true;
		if ( microtime( true ) - $this->saved_at >= self::CHECKPOINT_EVERY ) {
			$this->checkpoint();
		}
	}

	private function choose_policy( TableCursor $t, TableInfo $info ): void {
		if ( Wire::TABLE_KEY_NONE === $info->key_type ) {
			$size         = $this->data_length( $info->name );
			$t->policy    = $size <= $this->ctx->config->int( 'db_single_max' ) ? TableCursor::POLICY_SINGLE : TableCursor::POLICY_OFFSET;
			$t->order     = TableCursor::ORDER_EXACT;
			$t->est_bytes = $size;
			$this->job->warn( 'db_table_without_key', $info->name, $t->policy );
			return;
		}
		$t->policy = TableCursor::POLICY_RANGE;
		$kv        = $this->ctx->kv();
		$ranges    = $this->ctx->ranges();
		if ( null !== $kv->get( 'db_rebaseline:' . $info->name ) ) {
			$ranges->drop( $info->name );
			$kv->delete( 'db_rebaseline:' . $info->name );
			$this->job->count( 'db_tables_rebaselined' );
		}
		// Recorded bounds belong to the key they were cut by: after a key
		// change (also between runs) the table is cut anew (GitLab #524).
		// Ranges of 1.0.0 carry no key; the committed signature (columns
		// and key; "<sig>" from 1.0.0, "<sig>:..." since) tells whether
		// the key is still the one they were cut by.
		$prev   = $this->ctx->tables()->committed( $info->name );
		$sig    = $info->signature();
		$same   = null !== $prev && ( $sig === $prev['sig'] || 0 === strpos( $prev['sig'], $sig . ':' ) );
		$had    = (bool) $ranges->of( $info->name );
		$t->cut = ! $ranges->for_key( $info->name, $info->key_signature(), count( $info->key_columns ), $same );
		if ( $had && $t->cut ) {
			$this->job->count( 'db_tables_rebaselined' );
		}
	}

	/**
	 * Whether $table may have changed since the snapshot taken at $since
	 * (GitLab #538): yes unless UPDATE_TIME can be trusted (the run's
	 * self-check), the last change is known and it is older.
	 */
	private function changed_since( string $table, int $since ): bool {
		if ( $since <= 0 || false === $this->facts->db_times_hold() ) {
			return true;
		}
		$at = $this->times( $table )['changed'];
		return null === $at || $at >= $since || ! $this->times_hold( $table );
	}

	private function data_length( string $table ): int {
		return (int) $this->db->scalar( 'SELECT DATA_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $this->db->quote( $table ) );
	}

	/**
	 * Start $t over: temp files of it are gone or cut (GitLab #1200), by a
	 * cleaner of the host or a crash of the server. The ticks fail when that
	 * happens again and again, and the runner ends the job.
	 */
	private function dump_again( TableCursor $t, TableInfo $info ): void {
		if ( ++$t->lost > self::MAX_LOST ) {
			throw new \RuntimeException( 'temp files of the table ' . $t->name . ' were lost ' . $t->lost . ' times during its dump' );
		}
		$this->restart( $t, $info );
	}

	/** Where the chunks of table $name are in the database area. */
	private static function data_dir( string $name ): string {
		return 'data/' . Paths::encode_table_name( $name ) . '/';
	}

	/** @param string[] $files temp files no checkpoint names any more */
	private static function delete( array $files ): void {
		foreach ( $files as $f ) {
			@unlink( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * Start $t over with the current schema.
	 */
	private function restart( TableCursor $t, TableInfo $info ): void {
		$gone   = $this->batch->drop( self::data_dir( $t->name ) );
		$gone[] = $this->dumper->local( Paths::db_chunk_path( $t->name, $t->idx ) );
		$t->restart( $info->signature() );
		$this->job->count( 'db_tables_restarted' );
		$this->begin_table( $t, $info, $this->times( $info->name ) );
		// not soon: the last one goes on with the files (GitLab #1196)
		$this->checkpoint();
		self::delete( $gone );
	}

	private function finish_table( TableCursor $t, TableInfo $info ): void {
		$job = $this->job;
		foreach ( $t->stale as $idx ) {
			$this->batch->add( $this->dumper->write_placeholder( $t->name, (int) $idx ), Paths::db_chunk_path( $t->name, (int) $idx ) );
		}
		if ( TableCursor::POLICY_RANGE === $t->policy && $t->files >= 8 && $t->small * 2 > $t->files ) {
			// Most ranges shrank below a quarter of the target (mass deletes):
			// re-cut on the next dump, which re-uploads the table.
			$this->ctx->kv()->set( 'db_rebaseline:' . $t->name, '1' );
			$job->warn( 'db_rebaseline_scheduled', $t->name, $t->small . '/' . $t->files . ' small chunks' );
		}
		if ( $t->snapshots > 1 ) {
			$job->count( 'db_tables_multi_snapshot' );
		}
		$this->ctx->tables()->record( $t->name, $t->rows, $t->files, Wire::TABLE_DUMPED, $t->key, $t->dumped_at(), $t->snapshots, self::table_sig( $info->signature(), $t->schema_sig, $t->stamp ) );
		$job->count( 'db_tables' );
		$this->next_table();
	}

	/**
	 * @param TableCursor|null $t
	 */
	private function vanished( string $name, $t ): void {
		// Dropped while the job ran: not in this dump.
		$this->job->warn( 'db_table_vanished', $name );
		$gone = null === $t ? array() : array_merge( $this->batch->drop( self::data_dir( $name ) ), $this->batch->drop( Paths::db_schema_path( $name ) ) );
		$this->next_table();
		if ( null !== $t && $this->unsaved ) {
			// not soon: the last one goes on with the files, and with the old
			// table's rows in a new one of the name (GitLab #1196)
			$this->checkpoint();
		}
		self::delete( $gone );
	}

	private function flush( Deadline $deadline ): bool {
		if ( $this->unsaved ) {
			// a table the server gets files of is never dumped again from its
			// start: it could have fewer chunks then, and the rest would stay
			$this->checkpoint();
		}
		$up = new Uploader( $this->ctx->client(), $this->job, $this->ctx->config->int( 'chunk_size' ) );
		return $this->batch->flush(
			new BatchSender( $up, $deadline, $this->ctx->config->int( 'chunk_size' ), true ),
			$this->job,
			$this->facts->collected_at() ?? $this->ctx->now(),
			$this->ctx->config->int( 'chunk_size' ),
			function () {
				$this->persist_batch();
				$this->checkpoint();
			}
		);
	}

	/**
	 * @return callable():void
	 */
	private function checkpointer( TableCursor $t ): callable {
		return function () use ( $t ) {
			$this->save( $t );
		};
	}

	private function save( TableCursor $t ): void {
		$this->job->set_cursor( 't', $t->to_array() );
		$this->persist_batch();
		$this->checkpoint();
	}

	private function persist_batch(): void {
		$this->job->set_cursor( 'pending', $this->batch->pending() );
		$this->job->set_cursor( 'session', $this->batch->session_state() );
	}
}
