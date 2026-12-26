<?php
/**
 * The plugins active on a multisite network's other sites (GitLab #1177).
 * A backup's facts said a plugin was active only when the main site or the
 * whole network had it active, while a subsite can activate one alone. The
 * option is read from each subsite's options table directly, 100 tables a
 * query: switch_to_blog() would load every site's options, in a network
 * with thousands of them. Shared with the standalone restorer.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

/**
 * Plugins active on subsites.
 */
final class SubsitePlugins {

	const PER_QUERY = 100;
	/** Seconds after which the sites not read yet are left out: the facts are not worth a tick. */
	const TIME_LIMIT = 5.0;

	/**
	 * Those of the plugin files in $unknown that a subsite has active.
	 *
	 * @param string[] $unknown plugin files not known to be active
	 * @return string[]
	 * @throws SqlError On an SQL error.
	 */
	public static function active( Connection $db, string $prefix, array $unknown, float $limit = self::TIME_LIMIT ): array {
		$found = array();
		$left  = array_fill_keys( $unknown, true );
		foreach ( self::each( $db, $prefix, $limit ) as $site ) {
			foreach ( $site['plugins'] as $f ) {
				if ( isset( $left[ $f ] ) ) {
					$found[] = $f;
					unset( $left[ $f ] );
				}
			}
			if ( ! $left ) {
				break;
			}
		}
		return $found;
	}

	/**
	 * The subsites that have plugins active, by their number, with the
	 * plugin files; also what the restorer's recovery check goes by (GitLab
	 * #1179). The main site has no number in its tables' names and is not
	 * among them.
	 *
	 * @param float $limit seconds after which no further site is read
	 * @return \Generator<int,array{table:string,plugins:string[]}> blog id => its options table, its active plugins
	 * @throws SqlError On an SQL error.
	 */
	public static function each( Connection $db, string $prefix, float $limit ): \Generator {
		$end  = microtime( true ) + $limit;
		$ci   = $db->case_insensitive_names();
		$have = array();
		foreach ( $db->all( 'SHOW TABLES LIKE ' . $db->quote( addcslashes( $prefix, '\\_%' ) . '%\\_options' ) ) as $row ) {
			$name                                      = (string) reset( $row );
			$have[ $ci ? strtolower( $name ) : $name ] = $name;
		}
		$tables = array();
		foreach ( $db->all( 'SELECT blog_id FROM ' . Connection::ident( $prefix . 'blogs' ) . ' ORDER BY blog_id' ) as $row ) {
			$id   = (int) reset( $row );
			$name = $prefix . $id . '_options';
			$name = $ci ? strtolower( $name ) : $name;
			if ( isset( $have[ $name ] ) ) {
				$tables[ $id ] = $have[ $name ];
			}
		}
		foreach ( array_chunk( $tables, self::PER_QUERY, true ) as $some ) {
			if ( microtime( true ) >= $end ) {
				return;
			}
			// as bytes, in the connection's charset: a UNION of two collations
			// of one charset is an error (1271), and a network from before
			// WordPress 4.6 has both, its older sites' and its newer sites'
			// (GitLab #1190)
			$v   = 'CAST(CONVERT(option_value USING ' . $db->charset() . ') AS BINARY)';
			$sql = array();
			foreach ( $some as $id => $t ) {
				$sql[] = 'SELECT ' . $id . ' AS b, ' . $v . ' AS v FROM ' . Connection::ident( $t ) . " WHERE option_name = 'active_plugins'";
			}
			foreach ( $db->all( implode( ' UNION ALL ', $sql ) ) as $row ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- WordPress's own format, no objects; a broken value is no list
				$files = @unserialize( (string) $row['v'], array( 'allowed_classes' => false ) );
				$files = array_values( array_filter( is_array( $files ) ? $files : array(), 'is_string' ) );
				if ( $files ) {
					yield (int) $row['b'] => array(
						'table'   => $some[ (int) $row['b'] ],
						'plugins' => $files,
					);
				}
			}
		}
	}
}
