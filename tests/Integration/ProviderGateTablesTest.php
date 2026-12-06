<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Provider_Gate;
use ACFCustomDatabaseTables\Intercept\ACFUpdateFieldIntercept;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use UamswpMcp\Tests\Support\SetsAsideSiteTables;

require_once dirname( __DIR__ ) . '/Support/CustomTablesStandIn.php';

/**
 * Provider_Gate's checks of the tables other plugins add: the provider and
 * location tables of ACF Custom Database Tables (uamswp_physicians,
 * uamswp_locations) and FacetWP's index (facetwp_index).
 *
 * The test install has neither plugin, so this class creates the tables, with
 * only the columns the cases need, and drops them after its last test. They are
 * real tables, not WordPress' per-test temporary ones: Provider_Gate finds a
 * table with SHOW TABLES, which does not list temporary tables. Each test's rows
 * are still rolled back with its transaction.
 *
 * ACF Custom Database Tables is not installed either. The table checks run
 * only while its save intercept is hooked, so set_up() hooks a stand-in
 * (tests/Support/CustomTablesStandIn.php) and the tests for a site that has
 * turned the plugin off remove it.
 *
 * Hand mutations of that check, each applied alone and reverted, every one
 * failing at least one test here (October 9, 2026, PHP 8.4, WordPress 7.1.3):
 * always or never skipping the table, dropping the note, and
 * custom_tables_write() answering yes always, with no hook, for any object,
 * for a class merely named after the plugin, or reading acf/pre_load_value.
 *
 * Which columns count as left over comes from Find-a-Doc's real table
 * definition (ACFCDT_JSON_DIR, which Find-a-Doc defines): it lists 55 columns,
 * not physician_hidden.
 *
 * @see includes/services/class-provider-gate.php
 */
final class ProviderGateTablesTest extends IntegrationTestCase {

	use SetsAsideSiteTables;

	private const TABLES = array( 'uamswp_physicians', 'uamswp_locations', 'facetwp_index' );

	public static function wpSetUpBeforeClass(): void {
		global $wpdb;
		self::set_aside_site_tables( self::TABLES );
		$charset = $wpdb->get_charset_collate();
		// phpcs:disable WordPress.DB
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}uamswp_physicians ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, post_id BIGINT UNSIGNED NOT NULL, physician_npi VARCHAR(20) NULL, physician_locations LONGTEXT NULL, physician_prefix VARCHAR(20) NULL, physician_hidden VARCHAR(5) NULL, PRIMARY KEY (id) ) ENGINE=InnoDB {$charset}" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}uamswp_locations ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, post_id BIGINT UNSIGNED NOT NULL, location_physicians LONGTEXT NULL, physician_locations LONGTEXT NULL, PRIMARY KEY (id) ) ENGINE=InnoDB {$charset}" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}facetwp_index ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, post_id BIGINT UNSIGNED NOT NULL, facet_name VARCHAR(50) NULL, PRIMARY KEY (id) ) ENGINE=InnoDB {$charset}" );
		// phpcs:enable
	}

	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		foreach ( self::TABLES as $t ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$t}" ); // phpcs:ignore WordPress.DB
		}
		self::restore_site_tables();
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'acf_get_field_groups' ) || ! post_type_exists( 'provider' ) ) {
			$this->markTestSkipped( 'ACF PRO and Find-a-Doc are required.' );
		}
		if ( ! defined( 'ACFCDT_JSON_DIR' ) ) {
			$this->markTestSkipped( 'Find-a-Doc did not define ACFCDT_JSON_DIR.' );
		}
		$this->intercept = array( new ACFUpdateFieldIntercept(), '_update_value' );
		add_filter( 'acf/pre_update_value', $this->intercept, 5 );
	}

	/** @var array{0: ACFUpdateFieldIntercept, 1: string} ACF Custom Database Tables' save intercept (the stand-in). */
	private $intercept;

	/** As on a site that has turned ACF Custom Database Tables off: its tables stay, nothing writes them. */
	private function turn_custom_tables_off(): void {
		remove_filter( 'acf/pre_update_value', $this->intercept, 5 );
	}

	private function provider( string $status = 'publish' ): int {
		return self::factory()->post->create( array( 'post_type' => 'provider', 'post_status' => $status, 'post_title' => 'Doe, Jane', 'post_excerpt' => '' ) );
	}

	/** A provider table row; returns nothing, the table's own id is not used. */
	private function physician_row( int $post_id, array $cols = array() ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'uamswp_physicians', array_merge( array( 'post_id' => $post_id ), $cols ) ); // phpcs:ignore WordPress.DB
	}

	private function index_rows( int $post_id, int $count ): void {
		global $wpdb;
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert( $wpdb->prefix . 'facetwp_index', array( 'post_id' => $post_id, 'facet_name' => 'f' . $i ) ); // phpcs:ignore WordPress.DB
		}
	}

	/** @return string[] The 'what' of each difference. */
	private static function what( array $out ): array {
		return array_column( $out['diffs'], 'what' );
	}

	/* the provider table ------------------------------------------------- */

	public function test_the_definition_lists_the_columns_saves_still_write(): void {
		$mapped = Provider_Gate::mapped_columns( 'uamswp_physicians' );

		$this->assertCount( 55, $mapped );
		$this->assertContains( 'physician_npi', $mapped );
		$this->assertNotContains( 'physician_hidden', $mapped );
	}

	public function test_a_twin_without_a_table_row_is_reported(): void {
		$ref  = $this->provider();
		$twin = $this->provider( 'draft' );
		$this->physician_row( $ref );

		$this->assertSame(
			array( array( 'what' => 'table:uamswp_physicians', 'reference' => 'row present', 'twin' => 'MISSING' ) ),
			( new Provider_Gate() )->compare( $ref, $twin )['diffs']
		);
	}

	public function test_once_custom_tables_are_off_the_table_is_not_compared_and_a_note_says_so(): void {
		$ref  = $this->provider();
		$twin = $this->provider( 'draft' );
		$this->physician_row( $ref, array( 'physician_npi' => '1234567893' ) );
		$this->turn_custom_tables_off();

		$out = ( new Provider_Gate() )->compare( $ref, $twin );

		$this->assertSame( array(), $out['diffs'], 'no MISSING row and no column differences' );
		$this->assertContains( 'Not compared: the uamswp_physicians table. ACF Custom Database Tables is not active, so saves no longer write it.', $out['notes'] );
	}

	public function test_once_custom_tables_are_off_the_other_checks_still_run(): void {
		$ref  = $this->provider();
		$twin = $this->provider();
		$this->index_rows( $ref, 2 );
		$this->turn_custom_tables_off();

		$this->assertSame( array( 'facetwp_index' ), self::what( ( new Provider_Gate() )->compare( $ref, $twin ) ) );
	}

	public function test_while_custom_tables_are_on_there_is_no_such_note(): void {
		$ref  = $this->provider();
		$twin = $this->provider( 'draft' );
		$this->physician_row( $ref );
		$this->physician_row( $twin );

		$this->assertSame( array(), preg_grep( '/^Not compared: the uamswp_physicians table/', ( new Provider_Gate() )->compare( $ref, $twin )['notes'] ) );
	}

	public function test_only_that_plugins_save_intercept_counts_as_the_plugin_being_on(): void {
		$this->turn_custom_tables_off();
		$this->assertFalse( Provider_Gate::custom_tables_write() );

		add_filter( 'acf/pre_update_value', static fn ( $check ) => $check );
		add_filter( 'acf/pre_update_value', array( new Gate_Not_ACFCustomDatabaseTables(), 'check' ) );
		add_filter( 'acf/pre_update_value', 'acf_get_field' );
		$this->assertFalse( Provider_Gate::custom_tables_write(), 'a closure, another plugin\'s object (even one named after it) and a function name do not count' );

		add_filter( 'acf/pre_update_value', $this->intercept, 5 );
		$this->assertTrue( Provider_Gate::custom_tables_write() );
	}

	public function test_a_reference_without_a_row_is_not_compared_column_by_column(): void {
		$ref  = $this->provider();
		$twin = $this->provider( 'draft' );
		$this->physician_row( $twin, array( 'physician_npi' => '1234567893' ) );

		$this->assertSame( array(), ( new Provider_Gate() )->compare( $ref, $twin )['diffs'] );
	}

	public function test_columns_are_compared_except_ids_deprecated_and_left_over_ones(): void {
		$ref  = $this->provider();
		$twin = $this->provider( 'draft' );
		$this->physician_row( $ref, array( 'physician_npi' => '1234567893', 'physician_prefix' => 'Dr.', 'physician_hidden' => '0' ) );
		$this->physician_row( $twin, array( 'physician_npi' => '1234567890' ) );

		$out = ( new Provider_Gate() )->compare( $ref, $twin );

		$this->assertSame(
			array( array( 'what' => 'column:physician_npi', 'reference' => '1234567893', 'twin' => '1234567890' ) ),
			$out['diffs'],
			'not id or post_id (always different), not physician_prefix (deprecated), not physician_hidden (left over)'
		);
		$this->assertContains( 'Not compared (table columns ACF Custom Database Tables no longer writes): physician_hidden.', $out['notes'] );
	}

	public function test_list_columns_are_compared_as_lists_without_deleted_posts(): void {
		$loc  = self::factory()->post->create( array( 'post_type' => 'location' ) );
		$gone = self::factory()->post->create( array( 'post_type' => 'location' ) );
		wp_delete_post( $gone, true );
		$ref  = $this->provider();
		$twin = $this->provider( 'draft' );
		// JSON on one side, serialized PHP on the other, and a deleted location only on the reference.
		$this->physician_row( $ref, array( 'physician_locations' => wp_json_encode( array( (string) $loc, (string) $gone ) ) ) );
		$this->physician_row( $twin, array( 'physician_locations' => serialize( array( (string) $loc ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$gate = new Provider_Gate();

		$this->assertSame( array(), $gate->compare( $ref, $twin )['diffs'] );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'uamswp_physicians', array( 'physician_locations' => '' ), array( 'post_id' => $twin ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( array( 'column:physician_locations' ), self::what( $gate->compare( $ref, $twin ) ), 'a live location missing on the twin' );
	}

	/* FacetWP ------------------------------------------------------------ */

	public function test_a_draft_twin_is_not_compared_with_the_facetwp_index(): void {
		$ref  = $this->provider();
		$twin = $this->provider( 'draft' );
		$this->physician_row( $ref );
		$this->physician_row( $twin );
		$this->index_rows( $ref, 3 );

		$out = ( new Provider_Gate() )->compare( $ref, $twin );

		$this->assertSame( array(), $out['diffs'] );
		$this->assertContains( 'FacetWP index not compared: the twin is a draft and FacetWP indexes published posts only (reference has 3 rows).', $out['notes'] );
	}

	public function test_a_published_twin_missing_from_the_index_is_reported(): void {
		$ref  = $this->provider();
		$twin = $this->provider();
		$this->physician_row( $ref );
		$this->physician_row( $twin );
		$this->index_rows( $ref, 3 );
		$gate = new Provider_Gate();

		$out = $gate->compare( $ref, $twin );
		$this->assertSame( array( array( 'what' => 'facetwp_index', 'reference' => '3 rows', 'twin' => '0 rows' ) ), $out['diffs'] );
		$this->assertSame( array(), preg_grep( '/^FacetWP/', $out['notes'] ) );

		$this->index_rows( $twin, 1 );
		$this->assertSame( array(), $gate->compare( $ref, $twin )['diffs'], 'indexed at all is enough' );
	}

	public function test_nothing_indexed_on_either_side_is_no_difference(): void {
		$ref  = $this->provider();
		$twin = $this->provider();
		$this->physician_row( $ref );
		$this->physician_row( $twin );

		$this->assertSame( array(), ( new Provider_Gate() )->compare( $ref, $twin )['diffs'] );
	}

	/* remove_twin() ------------------------------------------------------ */

	public function test_remove_twin_cleans_both_tables_and_deletes_its_rows(): void {
		global $wpdb;
		$twin  = $this->provider( 'draft' );
		$twin  = wp_update_post( array( 'ID' => $twin, 'post_title' => 'Doe, Jane' . Provider_Gate::TWIN_SUFFIX ) );
		$other = $this->provider();
		$loc   = self::factory()->post->create( array( 'post_type' => 'location' ) );
		$this->physician_row( $twin );
		$this->physician_row( $other, array( 'physician_locations' => wp_json_encode( array( '12', (string) $twin ) ), 'physician_npi' => $twin . '0' ) );
		$wpdb->insert( $wpdb->prefix . 'uamswp_locations', array( 'post_id' => $loc, 'location_physicians' => serialize( array( (string) $twin ) ) ) ); // phpcs:ignore
		$wpdb->insert( $wpdb->prefix . 'uamswp_locations', array( 'post_id' => $twin, 'location_physicians' => '' ) ); // phpcs:ignore WordPress.DB

		$r = Provider_Gate::remove_twin( $twin );

		$this->assertSame( array( 'lists' => 2, 'rows' => 2 ), $r );
		$this->assertSame( '["12"]', $wpdb->get_var( $wpdb->prepare( "SELECT physician_locations FROM {$wpdb->prefix}uamswp_physicians WHERE post_id = %d", $other ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( $twin . '0', $wpdb->get_var( $wpdb->prepare( "SELECT physician_npi FROM {$wpdb->prefix}uamswp_physicians WHERE post_id = %d", $other ) ), 'a value that only contains the ID is not a list' ); // phpcs:ignore WordPress.DB
		// get_var() reads '' as null; get_row() keeps it.
		$this->assertSame( array( 'location_physicians' => '' ), $wpdb->get_row( $wpdb->prepare( "SELECT location_physicians FROM {$wpdb->prefix}uamswp_locations WHERE post_id = %d", $loc ), ARRAY_A ), 'emptied list stored empty' ); // phpcs:ignore WordPress.DB
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}uamswp_physicians WHERE post_id = %d", $twin ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}uamswp_locations WHERE post_id = %d", $twin ) ) ); // phpcs:ignore WordPress.DB
		$this->assertNull( get_post( $twin ) );
	}

	public function test_remove_twin_refuses_a_real_provider_and_leaves_the_tables_alone(): void {
		global $wpdb;
		$real  = $this->provider();
		$other = $this->provider();
		$this->physician_row( $real );
		$this->physician_row( $other, array( 'physician_locations' => wp_json_encode( array( (string) $real ) ) ) );

		$this->assertWPError( Provider_Gate::remove_twin( $real ) );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}uamswp_physicians WHERE post_id = %d", $real ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( wp_json_encode( array( (string) $real ) ), $wpdb->get_var( $wpdb->prepare( "SELECT physician_locations FROM {$wpdb->prefix}uamswp_physicians WHERE post_id = %d", $other ) ) ); // phpcs:ignore WordPress.DB
	}
}

/** Another plugin's filter object whose class name contains "ACFCustomDatabaseTables" but is not in that plugin's namespace. */
final class Gate_Not_ACFCustomDatabaseTables {

	public function check( $check ) {
		return $check;
	}
}
