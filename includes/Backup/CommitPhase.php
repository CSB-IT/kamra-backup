<?php
/**
 * Ends the collection: run/commit with the tables, the unreadable paths
 * (files and the directories that failed to list) and the site metadata
 * (wp_version, php_version, database server, layout, ...), then promotes
 * the scan into the committed manifest and the run's table results into
 * the committed table state, in the same SQLite transaction as the job's
 * checkpoint.
 *
 * A kill between the server's commit and the checkpoint (REVIEW-PHASE0 §2
 * L2) re-sends the commit on the next tick; the server answers
 * run_committed for this run, which counts as success.
 *
 * reset_required (the service lost content this commit relies on, GitLab
 * #483) fails the job after forgetting the service-side state, so the next
 * run sends everything.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Store\Kv;
use KamraBackup\Store\RemoteState;
use KamraBackup\Wire;
use KamraBackup\Wire\Json;
use KamraBackup\Wire\Paths;
use KamraBackup\Wire\Text;

defined( 'ABSPATH' ) || exit;

/**
 * The commit phase.
 */
final class CommitPhase implements Phase {

	/** @var Context */
	private $ctx;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
	}

	public function step( Job $job, Deadline $deadline ): bool {
		$facts = new RunFacts( $job );
		$full  = true === $facts->full_listing();
		$paths = $this->ctx->scan()->failed_paths( Wire::MAX_COMMIT_FAILED + 1 );
		if ( count( $paths ) > Wire::MAX_COMMIT_FAILED ) {
			if ( $full ) {
				// A full listing drops what it neither names nor reports
				// failed: a cut list would lose the previous versions of
				// the paths left out (GitLab #541).
				throw new Failure( Failure::TOO_MANY_FAILED, 'more than ' . Wire::MAX_COMMIT_FAILED . ' paths could not be read; a full listing cannot report them all' );
			}
			// a delta run deletes only what it names: the rest is kept anyway,
			// but a restore goes by this list (GitLab #1264, #1270)
			$paths = array_slice( $paths, 0, Wire::MAX_COMMIT_FAILED );
			$this->left_out( $job, 'unreadable_left_out', $this->ctx->scan()->failed_count() - Wire::MAX_COMMIT_FAILED );
		}
		$failed = array();
		foreach ( $paths as $p ) {
			$failed[] = Paths::encode_path( $p );
		}
		$meta           = $this->ctx->env->site_meta();
		$meta['layout'] = $facts->layout();
		if ( null !== $facts->db_server() ) {
			$meta['db_server'] = $facts->db_server();
		}
		$out = $facts->not_dumped();
		if ( $out['views'] ) {
			$meta['db_views'] = $out['views'];
		}
		if ( $out['triggers'] ) {
			$meta['db_triggers'] = $out['triggers'];
		}
		$meta['collected_at'] = $facts->collected_at() ?? $job->created();
		$meta['excludes']     = array_slice( $this->ctx->config->excludes(), 0, 1000 );
		$body                 = array(
			'run_id' => $job->id(),
			'files'  => true,
			'db'     => true,
			'tables' => $this->ctx->tables()->run_infos(),
			'failed' => $failed,
			'meta'   => (object) self::clean_meta( $meta ),
		);
		if ( $full ) {
			$body['full'] = true;
		} else {
			$body['failed'] = array_merge( $failed, $this->links( $job, $body ) );
		}
		$r = $this->ctx->client()->post( 'run/commit', $body );
		if ( Wire::E_RESET_REQUIRED === $r->code() ) {
			// the service lost (part of) its copy of the site, so this run
			// cannot commit (GitLab #483): the next run sends everything
			RemoteState::forget( $this->ctx->store );
			$this->ctx->checkpoint( $job );
			throw new Failure( Failure::SERVER_REFUSED, 'run/commit: ' . Wire::E_RESET_REQUIRED . ' (' . $r->message() . ')' );
		}
		if ( Wire::E_RUN_COMMITTED === $r->code() ) {
			$job->count( 'commit_repeated' );
		} else {
			$r->expect_ok( 'run/commit' );
			foreach ( array( 'files', 'file_bytes', 'db_files', 'db_bytes', 'removed' ) as $k ) {
				if ( is_int( $r->get( $k ) ) ) {
					$facts->set_committed( $k, $r->get( $k ) );
				}
			}
		}
		// the commit the service acknowledged: the next run's base (#505)
		$this->ctx->kv()->set( Kv::LAST_COMMIT, $job->id() );
		$now = $this->ctx->now();
		$this->ctx->manifest()->promote( ( $facts->scan_started() ?? $now ) - 1, $now );
		$this->ctx->scan()->clear();
		$this->ctx->kv()->set( Kv::LAST_AUDIT, (string) $now );
		$this->ctx->tables()->promote_run();
		if ( true === $facts->db_full() ) {
			$this->ctx->kv()->set( Kv::DB_LAST_FULL, (string) ( $facts->collected_at() ?? $now ) );
		}
		return true;
	}

	/**
	 * The links that PHP could not read, as far as the commit $body has room
	 * for them after the other failed paths (GitLab #1264): a restore then
	 * knows that they were there. They never make a commit fail: those left
	 * out are a warning. Not for a full listing, whose service may still
	 * hold what stood there before, another installation's directory for
	 * example, and would keep it below a path reported as failed.
	 *
	 * @param array<string,mixed> $body
	 * @return array<int,mixed>
	 */
	private function links( Job $job, array $body ): array {
		$out   = array();
		$links = $this->ctx->scan()->unread_links( Wire::MAX_COMMIT_FAILED - count( $body['failed'] ) );
		$bytes = $links ? Wire::MAX_JSON_BODY_BYTES - strlen( Json::encode( $body ) ) : 0;
		foreach ( $links as $rel ) {
			$p      = Paths::encode_path( $rel );
			$bytes -= strlen( Json::encode( $p ) ) + 1;
			if ( $bytes < 0 ) {
				break;
			}
			$out[] = $p;
		}
		$this->left_out( $job, 'bad_symlinks_left_out', $job->counter( 'scan_unread_links' ) - count( $out ) );
		return $out;
	}

	/** Warn once that the commit does not report $n paths. */
	private function left_out( Job $job, string $code, int $n ): void {
		if ( $n > 0 && ! $job->cursor( $code ) ) {
			$job->warn( $code, '', (string) $n );
			$job->set_cursor( $code, true );
		}
	}

	/**
	 * Keep the metadata within what the server accepts: printable UTF-8
	 * strings of at most 512 bytes, known shapes.
	 *
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>
	 */
	public static function clean_meta( array $meta ): array {
		$text = static function ( $v ): string {
			$s = is_scalar( $v ) ? (string) $v : '';
			if ( ! Text::is_utf8( $s ) ) {
				$s = (string) preg_replace( '/[^\x20-\x7e]/', '?', $s );
			}
			$s = (string) preg_replace( '/[\x00-\x1f\x7f]|\xc2[\x80-\x9f]/', '', $s );
			return Text::cut_utf8( $s, 512 );
		};
		$out  = array();
		foreach ( $meta as $k => $v ) {
			if ( is_bool( $v ) || is_int( $v ) ) {
				$out[ $k ] = $v;
			} elseif ( 'excludes' === $k && is_array( $v ) ) {
				// the backup's excludes, recorded in wpkamra.json: a restore never deletes below them
				$out[ $k ] = array_values(
					array_map(
						array( Paths::class, 'encode_path' ),
						array_filter( array_map( 'strval', $v ), array( Paths::class, 'validate_rel' ) )
					)
				);
			} elseif ( 'layout' === $k && is_array( $v ) ) {
				$out[ $k ] = (object) array_map( $text, array_slice( $v, 0, 16, true ) );
			} elseif ( 'active_theme' === $k && is_array( $v ) ) {
				if ( isset( $v['slug'] ) && '' !== $text( $v['slug'] ) ) {
					$out[ $k ] = array(
						'slug'    => $text( $v['slug'] ),
						'version' => isset( $v['version'] ) ? $text( $v['version'] ) : '',
					);
				}
			} elseif ( 'network' === $k && is_array( $v ) ) {
				// without a number of sites (the query failed) it says nothing
				if ( isset( $v['sites'] ) && (int) $v['sites'] > 0 ) {
					$out[ $k ] = array(
						'sites'        => (int) $v['sites'],
						'subdomain'    => ! empty( $v['subdomain'] ),
						'domain'       => $text( $v['domain'] ?? '' ),
						'path'         => $text( $v['path'] ?? '' ),
						// a new network's are 1 and 1: onto it this one can be restored (snapshot.SiteMeta.FreshLayout)
						'main_network' => max( 0, (int) ( $v['main_network'] ?? 0 ) ),
						'main_site'    => max( 0, (int) ( $v['main_site'] ?? 0 ) ),
					) + ( empty( $v['main_elsewhere'] ) ? array() : array( 'main_elsewhere' => true ) );
				}
			} elseif ( 'plugins' === $k && is_array( $v ) ) {
				$out[ $k ] = array();
				foreach ( array_slice( $v, 0, 2000 ) as $c ) {
					$c = array_map( $text, (array) $c );
					if ( isset( $c['slug'] ) && '' !== $c['slug'] ) {
						$out[ $k ][] = array(
							'slug'    => $c['slug'],
							'version' => isset( $c['version'] ) ? $c['version'] : '',
							'active'  => ! empty( $c['active'] ),
						);
					}
				}
			} elseif ( 'db_views' === $k && is_array( $v ) ) {
				$out[ $k ] = array_values( array_filter( array_map( $text, array_slice( $v, 0, RunFacts::NOT_DUMPED ) ), 'strlen' ) );
			} elseif ( 'db_triggers' === $k && is_array( $v ) ) {
				$out[ $k ] = array();
				foreach ( array_slice( $v, 0, RunFacts::NOT_DUMPED ) as $t ) {
					$t = array_map( $text, (array) $t );
					if ( isset( $t['name'], $t['table'] ) && '' !== $t['name'] && '' !== $t['table'] ) {
						$out[ $k ][] = array(
							'name'  => $t['name'],
							'table' => $t['table'],
						);
					}
				}
			} else {
				$out[ $k ] = $text( $v );
			}
		}
		foreach ( array( 'wp_version', 'php_version' ) as $k ) {
			if ( isset( $out[ $k ] ) && 1 !== preg_match( '/^[0-9A-Za-z][0-9A-Za-z.+_~-]{0,31}$/D', $out[ $k ] ) ) {
				$out[ $k ] = (string) preg_replace( '/[^0-9A-Za-z.+_~-]/', '', substr( $out[ $k ], 0, 32 ) );
			}
		}
		return $out;
	}
}
