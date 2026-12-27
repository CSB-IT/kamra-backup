<?php
/**
 * Functions of PHP that hosts switch off (disable_functions in php.ini,
 * GitLab #1226). Since PHP 8 such a function does not exist: calling it
 * ends the process with an Error, which "@" does not silence. What asks for
 * work and what runs a step calls them here; each answers as the function
 * does when it fails.
 *
 * WordPress-free: Restore\SwitchRequest calls it while WordPress cannot
 * start, and the standalone restorer is built with it (restorer/build.php).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use KamraBackup\Wire;

/**
 * What the host's PHP allows.
 */
final class Host {

	/**
	 * The host's name, '' when PHP does not tell it. php_uname() comes
	 * first and its answer is taken as it is: the name is part of what tells
	 * a site from its copy (PollHook::instance).
	 */
	public static function name(): string {
		if ( function_exists( 'php_uname' ) ) {
			return php_uname( 'n' );
		}
		return function_exists( 'gethostname' ) ? (string) gethostname() : '';
	}

	/**
	 * Let $seconds pass. Without any function that sleeps, by looking at the
	 * clock: the pauses are short, and a loop without them would ask the
	 * service without end.
	 */
	public static function pause( float $seconds ): void {
		if ( $seconds <= 0 ) {
			return;
		}
		if ( function_exists( 'usleep' ) ) {
			usleep( (int) ( $seconds * 1000000 ) );
			return;
		}
		$end = microtime( true ) + $seconds;
		if ( function_exists( 'time_nanosleep' ) ) {
			time_nanosleep( (int) $seconds, (int) ( ( $seconds - (int) $seconds ) * 1000000000 ) );
		} elseif ( $seconds >= 1 && function_exists( 'sleep' ) ) {
			sleep( (int) $seconds );
		}
		while ( microtime( true ) < $end ) {
			continue; // the rest, or all of it
		}
	}

	/**
	 * This process goes on when its client has gone. Without the function
	 * PHP ends it at the next output, and there is none before a step's end.
	 */
	public static function outlive_client(): void {
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
	}

	/**
	 * Free bytes where $dir is, null when they are not known.
	 */
	public static function free_space( string $dir ): ?float {
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a quota or open_basedir
		return false === $free ? null : (float) $free;
	}

	/**
	 * What the symlink $path points to, null when it cannot be read.
	 */
	public static function link_target( string $path ): ?string {
		$target = function_exists( 'readlink' ) ? @readlink( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return false === $target ? null : $target;
	}

	/**
	 * The target of the symlink $path as a backup records it, null when the
	 * link cannot be taken up: its target cannot be read, or is none that a
	 * snapshot can hold.
	 */
	public static function stored_target( string $path ): ?string {
		$target = self::link_target( $path );
		return null === $target || '' === $target || strlen( $target ) > Wire::MAX_PATH_BYTES || false !== strpos( $target, "\0" ) ? null : $target;
	}

	/**
	 * Whether PHP may make symlinks here at all.
	 */
	public static function can_link(): bool {
		return function_exists( 'symlink' );
	}

	/**
	 * Make the symlink $path to $target; whether it was made.
	 */
	public static function link( string $target, string $path ): bool {
		return self::can_link() && @symlink( $target, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
