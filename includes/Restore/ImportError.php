<?php
/**
 * A final refusal of the database import or swap engine (TableImporter,
 * TableSwapper): a file that is not the dumper's, a primary key the
 * snapshot holds twice, a temp table set found incomplete before its
 * RENAME. Nothing of the site was switched; the plugin turns it into the
 * job's failure (its code by kind), the standalone restorer reports it as
 * it reports any RuntimeException.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use RuntimeException;

/**
 * An import refusal.
 */
final class ImportError extends RuntimeException {

	/** A statement or schema the dumper never writes. */
	const STATEMENT = 1;
	/** A primary key value twice in one table. */
	const PRIMARY_TWICE = 2;
	/** Only some of the set's temp tables are there before the RENAME. */
	const INCOMPLETE = 3;
	/** Two tables of the set would get one name (GitLab #850; the plans leave one out first). */
	const NAME_TWICE = 4;
	/** A value larger than the database server takes (LargeInsert). */
	const TOO_LARGE = 5;

	public function __construct( int $kind, string $message ) {
		parent::__construct( $message, $kind );
	}

	/** STATEMENT, PRIMARY_TWICE, INCOMPLETE, NAME_TWICE or TOO_LARGE. */
	public function kind(): int {
		return (int) $this->getCode();
	}
}
