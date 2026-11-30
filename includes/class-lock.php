<?php
/**
 * A short-lived lock shared by every PHP process serving this site.
 *
 * This class exists because of a real outage. On 2026-11-30 two AI sessions
 * worked one site at the same time, one of them saved the settings from a
 * copy loaded before the other had advanced the off-site sequence number, and
 * the counter went backwards. The off-site log already held the next numbers,
 * so every change on the site was refused until a human clicked through it.
 *
 * MySQL's named locks (GET_LOCK) are held per connection, are visible to every
 * PHP worker using the same database, and are released by the server if the
 * process dies, so a crashed request cannot leave the site locked. Where no
 * database is available (the offline test harness) the work runs unlocked,
 * which is exactly how it ran before.
 *
 * @package AIGodmode
 */

namespace AIGodmode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Lock {

	/** @var array<string,int> Lock names this request currently holds. */
	private static array $held = array();

	/**
	 * Run $work while holding the named lock. Re-entrant within one request.
	 *
	 * @param string   $name    Short name, unique per purpose.
	 * @param callable $work    Called with no arguments; its return is passed back.
	 * @param int      $timeout Seconds to wait for another holder.
	 * @return mixed The work's return, or WP_Error when the lock was not acquired.
	 */
	public static function run( string $name, callable $work, int $timeout = 15 ) {
		global $wpdb;
		$full = self::full_name( $name );

		// No database (offline harness), or this request already holds the
		// lock further up the stack: the outer holder releases it.
		if ( ! self::available() || isset( self::$held[ $full ] ) ) {
			return $work();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A named lock has no WordPress API; it must reach MySQL itself and must not be cached.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $full, max( 0, $timeout ) ) );
		if ( '1' !== (string) $got ) {
			return new \WP_Error(
				'godmode_lock_busy',
				sprintf( 'Another request on this site held the "%s" lock for more than %d seconds, so this one stopped rather than risk writing over it. Try again in a moment.', $name, $timeout )
			);
		}
		self::$held[ $full ] = 1;
		try {
			return $work();
		} finally {
			unset( self::$held[ $full ] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $full ) );
		}
	}

	/** True when a real database connection can take named locks. */
	public static function available(): bool {
		global $wpdb;
		return isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' );
	}

	/**
	 * Lock names are global to the MySQL server, so two WordPress installs on
	 * one server must not share them. 64 characters is MySQL's limit.
	 */
	private static function full_name( string $name ): string {
		global $wpdb;
		$scope = ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . ( isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' );
		return substr( 'godmode_' . preg_replace( '/[^a-z0-9_]/', '', strtolower( $name ) ), 0, 40 ) . '_' . substr( md5( $scope ), 0, 16 );
	}
}
