<?php
/**
 * What the plugin believes the service holds for this site: the committed
 * manifest, the committed table state, the dates of the last full dump and
 * audit, and the last commit the service acknowledged (run/start's base). Forgetting it makes the next run name every entry, dump every
 * table and commit as a full listing.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

/**
 * The service-side state as the plugin knows it.
 */
final class RemoteState {

	/**
	 * Forget it: after a (new) pairing, or when the service answers that it
	 * lost its copy of the site (run/start reset, reset_required; GitLab
	 * #483). Chunk ranges and the job history stay.
	 */
	public static function forget( Store $store ): void {
		( new Manifest( $store ) )->clear();
		( new DbTables( $store ) )->clear();
		$kv = new Kv( $store );
		$kv->delete( Kv::DB_LAST_FULL );
		$kv->delete( Kv::LAST_AUDIT );
		$kv->delete( Kv::LAST_COMMIT );
	}
}
