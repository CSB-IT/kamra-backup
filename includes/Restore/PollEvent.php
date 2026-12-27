<?php
/**
 * The WP-Cron event of a site that asks for its steps (Job\PollHook), kept
 * through a restore of the database (DbSwapPhase, GitLab #122). The cron
 * list is the snapshot's, which has no such event when an older version of
 * the plugin made it. The steps after the switch are asked for, and when the
 * process that switched the tables is killed, nobody would ask before
 * WordPress's next event of its own, up to an hour later (keep_event). So
 * the event is in the imported list before the switch.
 *
 * On a site that the service drives itself the event only watches; nothing
 * is changed there.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\Connection;
use KamraBackup\Job\PollHook;

/**
 * The event in the imported cron list.
 */
final class PollEvent {

	/**
	 * Take the event over from the live options table $src into the imported
	 * one $dst (both quoted). Whether $dst was changed. A list that cannot be
	 * read and written back as it was stays as it is.
	 */
	public static function keep( Connection $db, string $src, string $dst ): bool {
		$live = self::read( $db, $src );
		$list = self::read( $db, $dst );
		if ( null === $live || null === $list ) {
			return false;
		}
		$mine = self::take( $live );
		if ( ! $mine ) {
			return false;
		}
		self::take( $list );
		foreach ( $mine as $at => $event ) {
			$list[ $at ][ PollHook::EVENT ] = $event;
		}
		uksort( $list, 'strnatcasecmp' ); // as WordPress does: it looks at the first entry only to see whether anything is due
		$db->query( "UPDATE {$dst} SET option_value = " . $db->quote( serialize( $list ) ) . " WHERE option_name = 'cron'" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress stores its cron list serialized
		return true;
	}

	/**
	 * The cron list of an options table; null when there is none or it
	 * cannot be written back as it was (an argument that is an object of a
	 * class with a serialization of its own).
	 *
	 * @return array<int|string,mixed>|null
	 */
	private static function read( Connection $db, string $table ): ?array {
		$raw = $db->scalar( "SELECT option_value FROM {$table} WHERE option_name = 'cron'" );
		$val = null === $raw ? null : @unserialize( (string) $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WordPress's own serialized option value, no objects allowed
		return is_array( $val ) && serialize( $val ) === $raw ? $val : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- as above
	}

	/**
	 * Take the event out of $cron: its entries by time. Of the live list only
	 * those at the interval of a site that asks count (a site that the
	 * service drives itself has it once an hour).
	 *
	 * @param array<int|string,mixed> $cron
	 * @return array<int|string,array<string,mixed>>
	 */
	private static function take( array &$cron ): array {
		$out = array();
		foreach ( $cron as $at => $hooks ) {
			if ( ! is_array( $hooks ) || ! isset( $hooks[ PollHook::EVENT ] ) ) {
				continue;
			}
			foreach ( (array) $hooks[ PollHook::EVENT ] as $e ) {
				if ( is_array( $e ) && isset( $e['schedule'] ) && PollHook::SCHEDULE === $e['schedule'] ) {
					$out[ $at ] = $hooks[ PollHook::EVENT ];
				}
			}
			unset( $cron[ $at ][ PollHook::EVENT ] );
			if ( ! $cron[ $at ] ) {
				unset( $cron[ $at ] );
			}
		}
		return $out;
	}
}
