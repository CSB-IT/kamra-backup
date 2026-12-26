<?php
/**
 * Restore scopes (Go siteproto.RestoreScope): validation, wire form and
 * whether a scope writes WordPress core files.
 *
 * Plain PHP 7.4, no WordPress dependency; checked against Go's vectors by
 * tests/vectors-test.php.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Wire;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use InvalidArgumentException;
use KamraBackup\Wire;

/**
 * Restore scope codec.
 */
final class Scope {

	/**
	 * Validate a restore scope array('kind' => ..., 'tables' => string[],
	 * 'paths' => string[]) (raw bytes) and return it normalised.
	 *
	 * @param mixed $scope
	 * @return array{kind:string,tables:string[],paths:string[]}
	 * @throws InvalidArgumentException When the scope violates the protocol.
	 */
	public static function check( $scope ): array {
		if ( ! is_array( $scope ) || ! isset( $scope['kind'] ) || ! in_array( $scope['kind'], Wire::SCOPE_KINDS, true ) ) {
			throw new InvalidArgumentException( 'unknown scope kind' );
		}
		$tables = isset( $scope['tables'] ) ? $scope['tables'] : array();
		$paths  = isset( $scope['paths'] ) ? $scope['paths'] : array();
		if ( ! is_array( $tables ) || ! is_array( $paths ) ) {
			throw new InvalidArgumentException( 'tables and paths must be lists' );
		}
		if ( Wire::SCOPE_SELECTED !== $scope['kind'] ) {
			if ( $tables || $paths ) {
				throw new InvalidArgumentException( 'tables and paths belong to the selected scope' );
			}
		} elseif ( ! $tables && ! $paths ) {
			throw new InvalidArgumentException( 'a selective scope needs tables or paths' );
		}
		if ( count( $tables ) > Wire::MAX_SCOPE_TABLES || count( $paths ) > Wire::MAX_SCOPE_PATHS ) {
			throw new InvalidArgumentException( 'too many tables or paths' );
		}
		foreach ( $tables as $t ) {
			if ( ! is_string( $t ) ) {
				throw new InvalidArgumentException( 'invalid table name' );
			}
			Paths::db_schema_path( $t );
		}
		foreach ( $paths as $p ) {
			if ( ! is_string( $p ) || ! Paths::validate_rel( $p ) || strpbrk( $p, '*?[\\' ) !== false ) {
				throw new InvalidArgumentException( 'invalid scope path' );
			}
		}
		if ( count( array_unique( $tables ) ) !== count( $tables ) || count( array_unique( $paths ) ) !== count( $paths ) ) {
			throw new InvalidArgumentException( 'duplicate table or path' );
		}
		return array(
			'kind'   => $scope['kind'],
			'tables' => array_values( $tables ),
			'paths'  => array_values( $paths ),
		);
	}

	/**
	 * @param array{kind:string,tables:string[],paths:string[]} $scope
	 * @return array<string,mixed> wire form (empty lists omitted)
	 */
	public static function encode( array $scope ): array {
		$out = array( 'kind' => $scope['kind'] );
		if ( $scope['tables'] ) {
			$out['tables'] = array_map( array( Paths::class, 'encode_path' ), $scope['tables'] );
		}
		if ( $scope['paths'] ) {
			$out['paths'] = array_map( array( Paths::class, 'encode_path' ), $scope['paths'] );
		}
		return $out;
	}

	/**
	 * @param mixed $j decoded wire scope
	 * @return array{kind:string,tables:string[],paths:string[]}
	 * @throws InvalidArgumentException When the scope violates the protocol.
	 */
	public static function decode( $j ): array {
		if ( ! is_array( $j ) ) {
			throw new InvalidArgumentException( 'scope must be an object' );
		}
		Json::check_keys( $j, array( 'kind', 'tables', 'paths' ) );
		foreach ( array( 'tables', 'paths' ) as $k ) {
			if ( isset( $j[ $k ] ) ) {
				if ( ! is_array( $j[ $k ] ) ) {
					throw new InvalidArgumentException( "{$k} must be a list" );
				}
				$j[ $k ] = array_map( array( Paths::class, 'decode_path' ), $j[ $k ] );
			}
		}
		return self::check( $j );
	}

	/**
	 * Whether a scope writes core files (Go RestoreScope.TouchesCore).
	 *
	 * @param array{kind:string,tables:string[],paths:string[]} $scope
	 */
	public static function touches_core( array $scope ): bool {
		if ( Wire::SCOPE_ALL === $scope['kind'] || Wire::SCOPE_FILES === $scope['kind'] ) {
			return true;
		}
		foreach ( $scope['paths'] as $p ) {
			if ( Paths::is_core_path( $p ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a restore of a scope must be refused because the snapshot and
	 * the site are not the same kind of WordPress, one a multisite network
	 * and the other a single site (Go RestoreScope.CrossesNetwork, GitLab
	 * #1173): everything and the database both ways; of a single site's
	 * snapshot on a network also all files, the paths that are, hold or lie in
	 * the other sites' uploads, and the tables of all sites' users.
	 *
	 * @param array{kind:string,tables:string[],paths:string[]} $scope
	 * @param bool                                              $snapshot whether the snapshot is a network's
	 * @param bool                                              $site     whether this site is a network
	 * @param string                                            $prefix   the snapshot's table prefix
	 * @param string                                            $content  the content directory's area path
	 */
	public static function crosses_network( array $scope, bool $snapshot, bool $site, string $prefix, string $content = 'wp-content' ): bool {
		if ( $snapshot === $site ) {
			return false;
		}
		if ( Wire::SCOPE_ALL === $scope['kind'] || Wire::SCOPE_DB === $scope['kind'] ) {
			return true;
		}
		if ( ! $site ) {
			return false;
		}
		if ( Wire::SCOPE_FILES === $scope['kind'] ) {
			return true;
		}
		foreach ( $scope['tables'] as $t ) {
			if ( 0 === strcasecmp( $t, $prefix . 'users' ) || 0 === strcasecmp( $t, $prefix . 'usermeta' ) ) {
				return true;
			}
		}
		foreach ( $scope['paths'] as $p ) {
			foreach ( array( $content . '/uploads/sites', $content . '/blogs.dir' ) as $d ) {
				if ( $p === $d || 0 === strpos( $d, $p . '/' ) || 0 === strpos( $p, $d . '/' ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
