<?php
/**
 * Cache facade without a cache.
 *
 * There is no backend any more. The previous version talked to the cache server, and a
 * busy search box filled that the cache server until the kernel killed it; the owner's
 * decision was to remove the cache entirely and let the index answer instead.
 *
 * The class stays because callers ask it for a generation number and expect a
 * rate limiter to exist. Everything that used to read or write a cache is a
 * no-op now: get() returns null, set() returns false, is_available() is false.
 * A miss is not an error — it is the only possible outcome.
 *
 * @package WP_Smart_Search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WSS_Cache {

	/** Autoloaded option holding the cache generation counter. */
	private const GENERATION_OPTION = 'wss_cache_generation';

	/**
	 * Registers the invalidation hooks.
	 *
	 * They are kept so a future backend can reuse them; the counter they bump
	 * is still part of cache keys and of the diagnostics screen.
	 */
	public function register_hooks(): void {
		add_action( 'save_post', array( $this, 'maybe_bump_after_post_save' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'bump_generation' ) );
		add_action( 'set_object_terms', array( $this, 'bump_generation' ) );
		add_action( 'created_term', array( $this, 'bump_generation' ) );
		add_action( 'edited_term', array( $this, 'bump_generation' ) );
		add_action( 'delete_term', array( $this, 'bump_generation' ) );
		add_action( 'transition_post_status', array( $this, 'handle_status_transition' ), 10, 3 );
	}

	/**
	 * Active backend. There is none, and the answer says so.
	 */
	public static function backend(): string {
		return 'none';
	}

	/**
	 * Whether a backend exists.
	 */
	public static function is_available(): bool {
		return false;
	}

	/**
	 * Cache generation counter.
	 */
	public function generation(): int {
		return (int) get_option( self::GENERATION_OPTION, 0 );
	}

	/**
	 * Invalidates everything built from the previous generation.
	 */
	public function bump_generation(): void {
		$value = (int) get_option( self::GENERATION_OPTION, 0 );
		update_option( self::GENERATION_OPTION, $value + 1, true );
	}

	/**
	 * Bumps the generation when a post is saved for real.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post object.
	 * @param bool|null    $update  Whether this is an update.
	 */
	public function maybe_bump_after_post_save( $post_id, $post = null, $update = null ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$this->bump_generation();
	}

	/**
	 * Bumps the generation when a post changes status.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post object.
	 */
	public function handle_status_transition( $new_status, $old_status, $post = null ): void {
		if ( $new_status === $old_status ) {
			return;
		}

		$this->bump_generation();
	}

	/**
	 * Cached value: always absent.
	 *
	 * @param string $key Cache key.
	 */
	public function get( string $key ): ?array {
		return null;
	}

	/**
	 * Stores a value: never stored.
	 *
	 * @param string $key   Cache key.
	 * @param array  $value Value.
	 * @param int    $ttl   Seconds.
	 */
	public function set( string $key, array $value, int $ttl ): bool {
		return false;
	}

	/**
	 * Increments a counter and returns [count, ttl].
	 *
	 * The limiter must exist even without a cache: a limiter without storage
	 * would silently let every request through. Counters live in transients,
	 * which is a few rows in wp_options, not a the cache server database.
	 *
	 * @param string $key  Counter key.
	 * @param int    $ttl  Window, seconds.
	 * @return array{count:int,ttl:int}
	 */
	public function rate_limit_incr( string $key, int $ttl ): array {
		$ttl = max( 1, $ttl );

		// Namespaced: a generic name like "rl:5" would collide with another
		// plugin's transient, and uninstall.php sweeps _transient_wss_*.
		$transient = 'wss_' . $key;

		$count = (int) get_transient( $transient );
		$count++;
		set_transient( $transient, $count, $ttl );

		return array( 'count' => $count, 'ttl' => $ttl );
	}

	/**
	 * Removes cache rows of older plugin versions from wp_options.
	 *
	 * @param string $prefix Key prefix.
	 */
	public function delete_transients_by_prefix( string $prefix ): int {
		if ( ! preg_match( '/^[a-zA-Z0-9_]+$/', $prefix ) ) {
			return 0;
		}

		global $wpdb;

		$like = $wpdb->esc_like( '_transient_wss_' . $prefix ) . '%';
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like
			)
		);

		$removed = 0;

		foreach ( (array) $rows as $name ) {
			$key = substr( (string) $name, strlen( '_transient_' ) );

			if ( delete_transient( $key ) ) {
				$removed++;
			}
		}

		return $removed;
	}
}
