<?php
/**
 * A multisite network's own addresses at a restore under another address
 * (GitLab #126; docs/RESTORER.md "A network at a new address"). The tables
 * <prefix>site and <prefix>blogs hold a domain and a path, not a URL, so the
 * URL search-replace does not see them. WordPress-free, shared with the
 * standalone restorer.
 *
 *  - The network's main domain becomes the new one, its path prefix the new
 *    folder. Its other form, with "www." or without, is the network's too:
 *    WordPress runs a network whose table names example.com and whose sites
 *    are at www.example.com (GitLab #1234). Not where two sites stand at the
 *    two forms: then only the form in the network's table is its own.
 *  - Of a network whose sites are subdomains, <name>.<base> becomes
 *    <name>.<new base>; the base is the main domain without "www.", as in
 *    WordPress.
 *  - Any other domain is a site's own (mapped) and stays.
 *
 * What each row gets is worked out once and kept in the progress table
 * before the first row changes, so a step that died is repeated with the
 * same values: worked out again it could change a row twice, as the new
 * domain may lie below the old one, and an old MyISAM table keeps what a
 * dead step wrote.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Db\Connection;
use RuntimeException;

/**
 * The addresses of a network's sites.
 */
final class NetworkAddress {

	/** The tables whose rows have a domain and a path => their key; signups are sites asked for and not yet made. */
	const TABLES = array(
		'site'    => 'id',
		'blogs'   => 'blog_id',
		'signups' => 'signup_id',
	);

	/** Rows changed by one statement, and kept in one progress row. */
	const BATCH = 200;

	/** Mapped domains named in the report; the others are counted. */
	const NAMED = 100;

	/** @var Connection */
	private $db;
	/** @var Progress */
	private $p;
	/** @var string */
	private $prefix;
	/** @var array<string,string>|null */
	private $tables;

	/**
	 * @param array<string,string>|null $tables where the tables are now, by their names without the prefix (a restore's
	 *                                          temp tables); one that is not among them does not exist. Null: under $prefix.
	 */
	public function __construct( Connection $db, Progress $p, string $prefix, ?array $tables = null ) {
		$this->db     = $db;
		$this->p      = $p;
		$this->prefix = $prefix;
		$this->tables = $tables;
	}

	// ---- addresses --------------------------------------------------------------

	/**
	 * The domain and path WordPress knows the address $url by: the host in
	 * lower case without its scheme's own port, the path with a slash at both
	 * ends. Null for an address a network cannot have: WordPress cuts only
	 * the ports 80 and 443 off a request's host, and compares the rest as it
	 * is, so a name written with a dot at its end is found by no usual request
	 * (GitLab #1238).
	 *
	 * @return array{scheme:string,domain:string,path:string}|null
	 */
	public static function parts( string $url ): ?array {
		if ( 1 !== preg_match( '#^(https?)://(\[[0-9a-f:.]+\]|[a-z0-9\-]+(?:\.[a-z0-9\-]+)*)(?::([0-9]+))?(/[^?\#]*)?$#iD', $url, $m ) ) {
			return null;
		}
		$scheme = strtolower( $m[1] );
		$port   = $m[3] ?? '';
		if ( '' !== $port && ( 'https' === $scheme ? 443 : 80 ) !== (int) $port ) {
			return null;
		}
		$path = trim( $m[4] ?? '', '/' );
		return array(
			'scheme' => $scheme,
			'domain' => strtolower( $m[2] ),
			'path'   => '' === $path ? '/' : '/' . $path . '/',
		);
	}

	/**
	 * Whether a network can be moved to $url. $subdomain: its sites are
	 * subdomains, which WordPress refuses in a folder, at localhost and at an
	 * IP address (allow_subdomain_install); null: not known, so as if they
	 * were. The service has the same rule (egressproto.NetworkURL, shared
	 * vectors in internal/egressproto/testdata/network-url-vectors.json).
	 */
	public static function allowed( string $url, ?bool $subdomain ): bool {
		$a = self::parts( $url );
		if ( null === $a ) {
			return false;
		}
		return false === $subdomain
			|| ( '/' === $a['path'] && 'localhost' !== $a['domain'] && 1 !== preg_match( '/^(?:[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+|\[.*\])$/D', $a['domain'] ) );
	}

	/** The domain that a network's subdomains are below. */
	private static function base( string $domain ): string {
		return (string) preg_replace( '/^www\./', '', $domain );
	}

	/** The other form of a name: without its "www.", or with it. */
	private static function twin( string $domain ): string {
		$base = self::base( $domain );
		return $base === $domain ? 'www.' . $domain : $base;
	}

	/**
	 * Whether a site at $site stands at the address $net of a network, with
	 * "www." or without. Another site that stands exactly there is the
	 * network's main one: the caller looks for it.
	 *
	 * @param array{domain:string,path:string} $site
	 * @param array{domain:string,path:string} $net
	 */
	public static function at_home( array $site, array $net ): bool {
		return self::base( strtolower( $site['domain'] ) ) === self::base( strtolower( $net['domain'] ) ) && strtolower( $site['path'] ) === strtolower( $net['path'] );
	}

	/**
	 * The names of the network itself: its domain, and the other form of it
	 * unless two sites of $sites stand at the two forms with the same path.
	 *
	 * @param string                                                $domain the network's, in lower case
	 * @param array<int,array{d:string,p:string}|array<string,mixed>> $sites  the table blogs
	 * @return string[]
	 */
	private static function names( string $domain, array $sites ): array {
		$twin = self::twin( $domain );
		$at   = array(
			$domain => array(),
			$twin   => array(),
		);
		foreach ( $sites as $r ) {
			$d = strtolower( (string) $r['d'] );
			if ( isset( $at[ $d ] ) ) {
				$at[ $d ][ strtolower( (string) $r['p'] ) ] = true;
			}
		}
		return array_intersect_key( $at[ $domain ], $at[ $twin ] ) ? array( $domain ) : array( $domain, $twin );
	}

	/**
	 * The new domain and path of a row; null when it keeps its own. A site
	 * below the old domain whose new name would be the network's own (www. of
	 * a network that moves to www.) keeps it too.
	 *
	 * @param array{domain:string,path:string} $old       the network's
	 * @param array{domain:string,path:string} $target    the network's
	 * @param bool                             $subdomain the sites are subdomains
	 * @param string[]                         $own       the names of the network itself (names())
	 * @return array{0:string,1:string}|null
	 */
	public static function moved( string $domain, string $path, array $old, array $target, bool $subdomain, array $own ): ?array {
		$d      = strtolower( $domain );
		$below  = '.' . self::base( $old['domain'] );
		$inside = 0 === strncasecmp( $path, $old['path'], strlen( $old['path'] ) );
		if ( in_array( $d, $own, true ) ) {
			$to = $target['domain'];
		} elseif ( $subdomain && strlen( $d ) > strlen( $below ) && substr( $d, -strlen( $below ) ) === $below ) {
			$to = substr( $d, 0, -strlen( $below ) ) . '.' . self::base( $target['domain'] );
			if ( $to === $target['domain'] ) {
				return null;
			}
		} else {
			return null;
		}
		return $inside ? array( $to, $target['path'] . substr( $path, strlen( $old['path'] ) ) ) : null;
	}

	// ---- the tables ----------------------------------------------------------------

	/**
	 * Change the addresses of the network's sites to $url. Repeatable; what
	 * was changed is answered again.
	 *
	 * @param bool|null $subdomain the sites are subdomains; null: as the network's own table says
	 * @return array{old:array{domain:string,path:string},new:array{domain:string,path:string},subdomain:bool,mapped:string[],mapped_n:int,own:string[],names:array<string,string>}
	 *         mapped: the domains of sites that keep their own (NAMED of them), mapped_n: how many there are;
	 *         own: the names of the network itself, names: the URLs at that one which is not the main site's (hosts())
	 * @throws RuntimeException When the network's tables do not allow it; nothing is changed then.
	 */
	public function change( string $url, ?bool $subdomain ): array {
		if ( $this->p->v( 'net' ) < 1 ) {
			$this->plan( $url, $subdomain );
		}
		$done = json_decode( (string) $this->p->s( 'net' ), true );
		if ( ! is_array( $done ) ) {
			throw new RuntimeException( 'the network\'s new addresses cannot be read' );
		}
		if ( $this->p->v( 'net' ) < 2 ) {
			$this->transaction(
				function () use ( $done ): void {
					foreach ( $this->rows() as $rows ) {
						$this->update( $rows );
					}
					$this->p->put( 'net', 2, self::json( $done ) );
				}
			);
		}
		return $done;
	}

	/** Work out every row's new address and keep it. */
	private function plan( string $url, ?bool $subdomain ): void {
		$new = self::parts( $url );
		if ( null === $new ) {
			throw new RuntimeException( 'a network cannot have the address ' . $url );
		}
		$main = $this->db->all( 'SELECT domain AS d, path AS p FROM ' . $this->table( 'site' ) . ' ORDER BY id LIMIT 1' );
		if ( ! $main || '' === (string) $main[0]['d'] ) {
			throw new RuntimeException( 'the table ' . $this->prefix . 'site has no row for the main network, so the addresses of its sites cannot be changed; restore the network at its own address' );
		}
		$old = array(
			'domain' => strtolower( (string) $main[0]['d'] ),
			'path'   => (string) $main[0]['p'],
		);
		if ( null === $subdomain ) {
			$subdomain = '1' === (string) $this->db->scalar( 'SELECT meta_value FROM ' . $this->table( 'sitemeta' ) . " WHERE meta_key = 'subdomain_install' ORDER BY site_id LIMIT 1" );
		}
		if ( ! self::allowed( $url, $subdomain ) ) {
			throw new RuntimeException( 'the sites of this network are subdomains, which are not possible at ' . $url );
		}
		$rows   = array();
		$at     = array();
		$mapped = array();
		$used   = array( $old['domain'] => true );
		$home   = '';
		$sites  = $this->read( 'blogs', self::TABLES['blogs'] );
		$own    = self::names( $old['domain'], $sites );
		foreach ( self::TABLES as $t => $id ) {
			foreach ( 'blogs' === $t ? $sites : $this->read( $t, $id ) as $r ) {
				$to = self::moved( (string) $r['d'], (string) $r['p'], $old, $new, $subdomain, $own );
				if ( null !== $to ) {
					$rows[] = array( $t, (int) $r['id'], strtolower( (string) $r['d'] ), $to[0], $to[1] );
				}
				if ( 'blogs' !== $t ) {
					continue;
				}
				$was     = strtolower( $r['d'] . $r['p'] );
				$address = strtolower( null === $to ? $was : $to[0] . $to[1] );
				if ( isset( $at[ $address ] ) && $was !== $at[ $address ][1] ) {
					throw new RuntimeException( 'the sites ' . $at[ $address ][0] . ' and ' . $r['id'] . ' of the network would both have the address ' . $address . '; cancel, and restore at another address' );
				}
				$at[ $address ] = array( (int) $r['id'], $was );
				$d              = strtolower( (string) $r['d'] );
				if ( in_array( $d, $own, true ) ) {
					$used[ $d ] = true;
					if ( strtolower( (string) $r['p'] ) === strtolower( $old['path'] ) ) {
						$home = $d;
					}
				} elseif ( null === $to && ! $r['gone'] ) {
					$mapped[ $d ] = true;
				}
			}
		}
		if ( '' === $home ) {
			throw new RuntimeException( 'no site of the network is at the network\'s own address ' . $old['domain'] . $old['path'] . ', so it cannot be moved; restore the network at its own address' );
		}
		// the URL replace knows the address of the main site; the network's other name has the same one
		$names = array();
		foreach ( array_keys( $used ) as $d ) {
			if ( (string) $d !== $home ) {
				$names[ 'http://' . $d . rtrim( $old['path'], '/' ) ] = $new['scheme'] . '://' . $new['domain'] . rtrim( $new['path'], '/' );
			}
		}
		unset( $new['scheme'] );
		$done = array(
			'old'       => $old,
			'new'       => $new,
			'subdomain' => $subdomain,
			'mapped'    => array_slice( array_map( 'strval', array_keys( $mapped ) ), 0, self::NAMED ),
			'mapped_n'  => count( $mapped ),
			'own'       => $own,
			'names'     => $names,
		);
		$this->transaction(
			function () use ( $rows, $done ): void {
				$this->p->delete_like( 'net:' );
				foreach ( array_chunk( $rows, self::BATCH ) as $i => $c ) {
					$this->p->put( sprintf( 'net:%08d', $i ), count( $c ), self::json( $c ) );
				}
				$this->p->put( 'net', 1, self::json( $done ) );
			}
		);
	}

	/**
	 * The rows of one of TABLES; none where the table, or a column it needs,
	 * is missing (signups only: an old network's has no key).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function read( string $t, string $id ): array {
		$gone  = 'blogs' === $t ? "(archived <> '0' OR spam <> 0 OR deleted <> 0)" : '0';
		$where = '';
		if ( 'signups' === $t ) {
			$has = $this->db->all( 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $this->db->quote( $this->name( $t ) ) . " AND COLUMN_NAME IN ('signup_id', 'domain', 'path', 'active')" );
			if ( 4 !== count( $has ) ) {
				return array();
			}
			$where = " WHERE active = 0 AND domain <> ''";
		}
		return $this->db->all( "SELECT {$id} AS id, domain AS d, path AS p, {$gone} AS gone FROM " . $this->table( $t ) . "{$where} ORDER BY {$id}" );
	}

	/**
	 * The rows kept by plan(), in their batches.
	 *
	 * @return array<int,array<int,array{0:string,1:int,2:string,3:string,4:string}>>
	 */
	private function rows(): array {
		$out = array();
		foreach ( $this->p->rows( 'net:' ) as $r ) {
			$out[] = (array) json_decode( (string) $r['s'], true );
		}
		return $out;
	}

	/** Write a batch's new addresses. */
	private function update( array $rows ): void {
		$by = array();
		foreach ( $rows as $r ) {
			$by[ $r[0] ][] = $r;
		}
		foreach ( $by as $t => $list ) {
			$id     = self::TABLES[ $t ];
			$domain = '';
			$path   = '';
			foreach ( $list as $r ) {
				$domain .= ' WHEN ' . (int) $r[1] . ' THEN ' . $this->db->quote( $r[3] );
				$path   .= ' WHEN ' . (int) $r[1] . ' THEN ' . $this->db->quote( $r[4] );
			}
			$this->db->query( 'UPDATE ' . $this->table( $t ) . " SET domain = CASE {$id}{$domain} END, path = CASE {$id}{$path} END WHERE {$id} IN (" . implode( ', ', array_map( 'intval', array_column( $list, 1 ) ) ) . ')' );
		}
	}

	/**
	 * For the URL replace, after change(): the hosts of the network's
	 * subdomains, old => new. Only hosts that are sites of the network, so a
	 * link to another service below the same domain (mail., cdn.) stays.
	 * And the network's address with or without "www.", where its table or
	 * sites have that form and the main site has the other, old URL => new.
	 *
	 * @return array{base:string,hosts:array<string,string>,names:array<string,string>} base: the domain the hosts were below; no hosts: the sites are folders
	 */
	public function hosts(): array {
		$out  = array(
			'base'  => '',
			'hosts' => array(),
			'names' => array(),
		);
		$done = json_decode( (string) $this->p->s( 'net' ), true );
		if ( ! is_array( $done ) ) {
			return $out;
		}
		$out['names'] = $done['names'];
		if ( ! $done['subdomain'] ) {
			return $out;
		}
		$out['base'] = self::base( $done['old']['domain'] );
		foreach ( $this->rows() as $rows ) {
			foreach ( $rows as $r ) {
				if ( 'blogs' === $r[0] && ! in_array( $r[2], $done['own'], true ) ) {
					$out['hosts'][ $r[2] ] = $r[3];
				}
			}
		}
		return $out;
	}

	/** @param array<int|string,mixed> $v */
	private static function json( array $v ): string {
		$s = json_encode( $v, JSON_UNESCAPED_SLASHES );
		if ( false === $s ) {
			throw new RuntimeException( 'a site of the network has an address that is not UTF-8' );
		}
		return $s;
	}

	private function table( string $t ): string {
		return Connection::ident( $this->name( $t ) );
	}

	private function name( string $t ): string {
		return null === $this->tables ? $this->prefix . $t : (string) ( $this->tables[ $t ] ?? '' );
	}

	private function transaction( callable $work ): void {
		$this->db->query( 'SET autocommit = 0' );
		try {
			$work();
			$this->db->query( 'COMMIT' );
		} catch ( \Throwable $e ) {
			$this->db->try_query( 'ROLLBACK' );
			throw $e;
		} finally {
			$this->db->query( 'SET autocommit = 1' );
		}
	}
}
