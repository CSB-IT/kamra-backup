<?php
/**
 * The site's snapshots on the wpKamra service (newest first), as a native
 * WP_List_Table; one page per request (the service pages by cursor, so the
 * table offers "Older snapshots" instead of numbered pages).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Snapshot list.
 */
final class SnapshotsTable extends \WP_List_Table {

	/** @var array<int,array<string,mixed>> */
	private $snapshots;
	/** @var bool */
	private $downloads;

	/**
	 * @param array<int,array<string,mixed>> $snapshots decoded SnapshotList items
	 * @param bool                           $downloads whether a snapshot's page offers its download (DownloadBox)
	 */
	public function __construct( array $snapshots, bool $downloads = false ) {
		parent::__construct(
			array(
				'singular' => 'snapshot',
				'plural'   => 'snapshots',
				'ajax'     => false,
			)
		);
		$this->snapshots = $snapshots;
		$this->downloads = $downloads;
	}

	public function get_columns() {
		return array(
			'time'    => __( 'Snapshot', 'kamra-backup' ),
			'trigger' => __( 'Started by', 'kamra-backup' ),
			'wp'      => __( 'WordPress', 'kamra-backup' ),
			'php'     => __( 'PHP', 'kamra-backup' ),
			'size'    => __( 'Size added', 'kamra-backup' ),
		);
	}

	protected function get_primary_column_name() {
		return 'time';
	}

	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'time' );
		$this->items           = $this->snapshots;
	}

	public function no_items() {
		esc_html_e( 'The service holds no snapshot of this site yet.', 'kamra-backup' );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	protected function column_time( $item ) {
		$url     = Admin::url(
			Admin::SLUG_RESTORE,
			array(
				'snapshot' => $item['id'],
				'time'     => $item['time'],
				'wp'       => $item['wp_version'],
			)
		);
		$label   = sprintf( /* translators: %s: date and time of the snapshot */ __( 'Restore the snapshot of %s', 'kamra-backup' ), Status::date( (int) $item['time'] ) );
		$actions = array( 'restore' => '<a href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html__( 'Restore…', 'kamra-backup' ) . '</a>' );
		if ( $this->downloads ) {
			$label               = sprintf( /* translators: %s: date and time of the snapshot */ __( 'Download the snapshot of %s', 'kamra-backup' ), Status::date( (int) $item['time'] ) );
			$actions['download'] = '<a href="' . esc_url( $url . '#' . DownloadBox::ANCHOR ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html__( 'Download…', 'kamra-backup' ) . '</a>';
		}
		echo '<strong>' . esc_html( Status::when( (int) $item['time'] ) ) . '</strong>';
		echo $this->row_actions( $actions, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts
	}

	/**
	 * @param array<string,mixed> $item
	 */
	protected function column_trigger( $item ) {
		$labels = array(
			'manual'     => __( 'Manual', 'kamra-backup' ),
			'pre-update' => __( 'Before an update', 'kamra-backup' ),
		);
		echo esc_html( isset( $labels[ $item['trigger'] ] ) ? $labels[ $item['trigger'] ] : __( 'Schedule', 'kamra-backup' ) );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	protected function column_wp( $item ) {
		echo esc_html( '' === $item['wp_version'] ? '—' : (string) $item['wp_version'] );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	protected function column_php( $item ) {
		echo esc_html( '' === $item['php_version'] ? '—' : (string) $item['php_version'] );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	protected function column_size( $item ) {
		echo esc_html( (string) size_format( (int) $item['size'] ) );
	}
}
