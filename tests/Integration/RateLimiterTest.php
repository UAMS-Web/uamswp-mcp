<?php

namespace UamswpMcp\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Rate_Limiter;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use WP_Error;
use WP_Object_Cache;

/**
 * Rate_Limiter::check(): per user, per minute, reads and writes counted apart.
 *
 * The test site has no persistent object cache, as production may not, so
 * the transient is what carries a count from one request to the next;
 * wp_cache_flush() stands in for a new request.
 *
 * Equivalent mutants, found by a Pest mutation run on #31 (35 mutants, every
 * killable one dead; Pest 3.8.7 with pest-plugin-mutate 3.0.5, PHP 8.2, WordPress
 * 7.0.6, macOS, October 7, 2026), which this suite cannot rerun:
 * - the ABSPATH guard runs once, as WordPress includes the file, before any test
 *   can observe it;
 * - the int cast of the limit: Settings::sanitize() saves both limits as ints;
 * - the int cast of the cached count: a miss is replaced by the transient's
 *   count, and a hit is the int check() stored.
 *
 * @see includes/services/class-rate-limiter.php
 */
final class RateLimiterTest extends IntegrationTestCase {

	private static function limits( int $reads, int $writes ): void {
		update_option(
			Plugin::OPTION,
			array(
				'rate_limit_reads'  => $reads,
				'rate_limit_writes' => $writes,
			)
		);
	}

	private static function login(): int {
		$id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $id );

		return $id;
	}

	private static function key( int $user, string $kind, int $minutes_ago = 0 ): string {
		return sprintf( 'uamswp_mcp_rl_%d_%s_%d', $user, $kind, intdiv( time(), 60 ) - $minutes_ago );
	}

	/**
	 * @return array<string, array{0: int}>
	 */
	public static function no_limits(): array {
		return array(
			'zero'     => array( 0 ),
			'negative' => array( -1 ),
		);
	}

	#[DataProvider('no_limits')]
	public function test_never_limits_when_the_limit_is_zero_or_less( int $limit ): void {
		self::limits( $limit, $limit );
		self::login();

		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
			$this->assertTrue( Rate_Limiter::check( 'uamswp/update-page', true ) );
		}
	}

	public function test_limits_from_a_limit_of_one(): void {
		self::limits( 1, 1 );
		self::login();
		self::same_minute();

		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
		$this->assertInstanceOf( WP_Error::class, Rate_Limiter::check( 'uamswp/search-content', false ) );
	}

	public function test_allows_the_limit_and_refuses_the_next_call_with_a_429(): void {
		self::limits( 2, 20 );
		self::login();
		self::same_minute();

		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );

		$before = 60 - ( time() % 60 );
		$out    = Rate_Limiter::check( 'uamswp/search-content', false );
		$after  = 60 - ( time() % 60 );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'uamswp_rate_limited', $out->get_error_code() );
		$this->assertSame( 'Rate limit exceeded: 2 read calls per minute.', $out->get_error_message() );
		$this->assertSame( 429, $out->get_error_data()['status'] );
		$this->assertContains( $out->get_error_data()['retry_after'], array_unique( array( $before, $after ) ) );
		$this->assertSame( array( 'status', 'retry_after' ), array_keys( $out->get_error_data() ) );
	}

	public function test_counts_writes_apart_from_reads_and_names_them_in_the_refusal(): void {
		self::limits( 3, 1 );
		$user = self::login();
		self::same_minute();

		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
		$this->assertTrue( Rate_Limiter::check( 'uamswp/update-page', true ) );
		$this->assertSame( 1, get_transient( self::key( $user, 'r' ) ) );
		$this->assertSame( 1, get_transient( self::key( $user, 'w' ) ) );

		$out = Rate_Limiter::check( 'uamswp/create-page', true );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'Rate limit exceeded: 1 write calls per minute.', $out->get_error_message() );
		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
	}

	public function test_counts_every_ability_of_a_kind_together(): void {
		self::limits( 1, 20 );
		self::login();
		self::same_minute();

		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
		$this->assertInstanceOf( WP_Error::class, Rate_Limiter::check( 'uamswp/describe-site', false ) );
	}

	public function test_counts_each_user_apart(): void {
		self::limits( 1, 20 );
		self::same_minute();

		self::login();
		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
		$this->assertInstanceOf( WP_Error::class, Rate_Limiter::check( 'uamswp/search-content', false ) );

		self::login();
		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
	}

	public function test_keeps_the_count_in_the_object_cache_and_a_transient_for_two_minutes(): void {
		self::limits( 5, 20 );
		$user = self::login();
		self::same_minute();
		$key = self::key( $user, 'r' );

		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
		$this->assertSame( 1, wp_cache_get( $key, 'uamswp_mcp' ) );
		$this->assertSame( 1, get_transient( $key ) );
		$this->assertContains( (int) get_option( '_transient_timeout_' . $key ) - time(), array( 119, 120 ) );
	}

	public function test_keeps_the_cached_count_for_two_minutes(): void {
		self::limits( 5, 20 );
		self::login();

		// The test site's object cache ignores expiry, so record what is asked of it.
		$cache    = $GLOBALS['wp_object_cache'];
		$recorder = new class() extends WP_Object_Cache {
			/** @var array<string, int> */
			public $expires = array();

			public function set( $key, $data, $group = 'default', $expire = 0 ) {
				$this->expires[ $group . ':' . $key ] = $expire;

				return parent::set( $key, $data, $group, $expire );
			}
		};
		$GLOBALS['wp_object_cache'] = $recorder; // phpcs:ignore WordPress.WP.GlobalVariablesOverride

		try {
			Rate_Limiter::check( 'uamswp/search-content', false );
		} finally {
			$GLOBALS['wp_object_cache'] = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}

		$ours = array_filter(
			$recorder->expires,
			static function ( $k ) {
				return str_starts_with( $k, 'uamswp_mcp:' );
			},
			ARRAY_FILTER_USE_KEY
		);
		$this->assertSame( array( 120 ), array_values( $ours ) );
	}

	public function test_carries_the_count_to_the_next_request_in_the_transient(): void {
		self::limits( 2, 20 );
		$user = self::login();
		self::same_minute();
		$key = self::key( $user, 'r' );

		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );

		wp_cache_flush();
		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );

		wp_cache_flush();
		$this->assertInstanceOf( WP_Error::class, Rate_Limiter::check( 'uamswp/search-content', false ) );
		$this->assertSame( 3, get_transient( $key ) );
	}

	public function test_prefers_the_object_cache_count_to_the_transient_within_a_request(): void {
		self::limits( 2, 20 );
		$user = self::login();
		self::same_minute();
		$key = self::key( $user, 'r' );
		set_transient( $key, 0, 120 );
		wp_cache_set( $key, 1, 'uamswp_mcp' );

		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
		$this->assertInstanceOf( WP_Error::class, Rate_Limiter::check( 'uamswp/search-content', false ) );
	}

	public function test_starts_a_new_count_in_the_next_minute(): void {
		self::limits( 1, 20 );
		$user = self::login();
		self::same_minute();

		foreach ( array( 1, -1 ) as $minutes_ago ) {
			$other = self::key( $user, 'r', $minutes_ago );
			set_transient( $other, 5, 120 );
			wp_cache_set( $other, 5, 'uamswp_mcp' );
		}

		$this->assertTrue( Rate_Limiter::check( 'uamswp/search-content', false ) );
	}

	public function test_has_a_one_minute_window(): void {
		$this->assertSame( 60, Rate_Limiter::WINDOW );
	}
}
