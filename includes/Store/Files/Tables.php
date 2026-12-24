<?php
/**
 * The tables of a file store (GitLab #120), created once per store: the
 * manifest and the scan know each other (the scan records which manifest
 * entries it saw; the manifest's promote reads the scan).
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

/**
 * Table registry.
 */
final class Tables {

	/** @var FileDb */
	private $db;
	/** @var array<string,object> */
	private $t = array();

	public function __construct( FileDb $db ) {
		$this->db = $db;
	}

	public function db(): FileDb {
		return $this->db;
	}

	public function manifest(): Manifest {
		$this->pair();
		return $this->t['manifest'];
	}

	public function scan(): Scan {
		$this->pair();
		return $this->t['scan'];
	}

	private function pair(): void {
		if ( ! isset( $this->t['manifest'] ) ) {
			$m = new Manifest( $this->db );
			$s = new Scan( $this->db, $m );
			$m->attach( $s );
			$this->t['manifest'] = $m;
			$this->t['scan']     = $s;
		}
	}

	public function kv(): Kv {
		if ( ! isset( $this->t['kv'] ) ) {
			$this->t['kv'] = new Kv( $this->db );
		}
		return $this->t['kv'];
	}

	public function jobs(): Jobs {
		if ( ! isset( $this->t['jobs'] ) ) {
			$this->t['jobs'] = new Jobs( $this->db );
		}
		return $this->t['jobs'];
	}

	public function ranges(): DbRanges {
		if ( ! isset( $this->t['ranges'] ) ) {
			$this->t['ranges'] = new DbRanges( $this->db );
		}
		return $this->t['ranges'];
	}

	public function tables(): DbTables {
		if ( ! isset( $this->t['tables'] ) ) {
			$this->t['tables'] = new DbTables( $this->db );
		}
		return $this->t['tables'];
	}
}
