<?php
/**
 * The backup and restore runs this site took part in (most recent first),
 * as a WP_List_Table. A restore's warnings are found here too (GitLab #656).
 * Its upload and dump columns stay empty: the run's details show what it
 * wrote back.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

defined( 'ABSPATH' ) || exit;

use KamraBackup\Job\Job;
use KamraBackup\Store\Jobs;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Runs list table.
 */
final class RunsTable extends \WP_List_Table {

	const PER_PAGE = 20;

	/** @var Jobs|null */
	private $jobs;

	public function __construct( ?Jobs $jobs ) {
		parent::__construct(
			array(
				'singular' => 'kamra-backup-run',
				'plural'   => 'kamra-backup-runs',
				'ajax'     => false,
			)
		);
		$this->jobs = $jobs;
	}

	public function get_columns() {
		return array(
			'started'  => __( 'Started', 'kamra-backup' ),
			'kind'     => __( 'Type', 'kamra-backup' ),
			'status'   => __( 'Status', 'kamra-backup' ),
			'duration' => __( 'Duration', 'kamra-backup' ),
			'files'    => __( 'Files uploaded', 'kamra-backup' ),
			'tables'   => __( 'Database tables', 'kamra-backup' ),
			'warnings' => __( 'Warnings', 'kamra-backup' ),
		);
	}

	protected function get_primary_column_name() {
		return 'started';
	}

	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'started' );
		$total                 = null === $this->jobs ? 0 : $this->jobs->count( '' );
		$page                  = $this->get_pagenum();
		$this->items           = null === $this->jobs ? array() : $this->jobs->recent( '', self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	public function no_items() {
		esc_html_e( 'No backup has run on this site yet.', 'kamra-backup' );
	}

	/**
	 * @param Job $item
	 */
	protected function column_started( $item ) {
		$url = Admin::url( Admin::SLUG, array( 'run' => $item->id() ) );
		echo '<strong><a href="' . esc_url( $url ) . '">' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $item->created() ) ) . '</a></strong>';
		echo $this->row_actions( array( 'view' => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Details', 'kamra-backup' ) . '</a>' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts
	}

	/**
	 * @param Job $item
	 */
	protected function column_kind( $item ) {
		echo esc_html( Status::kind_label( $item->kind() ) );
	}

	/**
	 * @param Job $item
	 */
	protected function column_status( $item ) {
		$label = Status::state_label( $item->state() );
		if ( Job::RUNNING === $item->state() ) {
			$label .= ': ' . Status::phase_label( $item->phase() );
		}
		echo esc_html( $label );
		if ( Job::FAILED === $item->state() ) {
			echo '<br />' . esc_html( Status::error_label( $item->error_code() ) );
		}
	}

	/**
	 * @param Job $item
	 */
	protected function column_duration( $item ) {
		$end = $item->is_finished() ? $item->finished_at() : $item->updated();
		echo esc_html( human_time_diff( $item->created(), max( $item->created(), $end ) ) );
	}

	/**
	 * @param Job $item
	 */
	protected function column_files( $item ) {
		if ( Job::KIND_RESTORE === $item->kind() ) {
			echo '—';
			return;
		}
		echo esc_html( number_format_i18n( $item->counter( 'upload_files' ) ) . ' (' . size_format( $item->counter( 'upload_bytes' ) ) . ')' );
	}

	/**
	 * @param Job $item
	 */
	protected function column_tables( $item ) {
		if ( Job::KIND_RESTORE === $item->kind() ) {
			echo '—';
			return;
		}
		/* translators: 1: tables dumped, 2: tables unchanged */
		echo esc_html( sprintf( __( '%1$s dumped, %2$s unchanged', 'kamra-backup' ), number_format_i18n( $item->counter( 'db_tables' ) ), number_format_i18n( $item->counter( 'db_tables_unchanged' ) ) ) );
	}

	/**
	 * @param Job $item
	 */
	protected function column_warnings( $item ) {
		echo esc_html( number_format_i18n( $item->counter( 'warnings' ) ) );
	}
}
