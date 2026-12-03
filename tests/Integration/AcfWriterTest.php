<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Acf_Writer;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Acf_Writer: how field values given by name become the values the admin form
 * would post (field keys, term and post IDs as strings, rows, links), and every
 * way a write is refused before anything is saved.
 *
 * The tests register a post type and a local ACF field group of their own,
 * removed again after each test. Most use a dry run, whose would_write is the
 * converted submission. ClinicalWriterTest runs the writer against Find-a-Doc's
 * real providers.
 *
 * Hand mutations, each applied alone and reverted: 77 of 81 fail at least one
 * test here or in ClinicalWriterTest (October 9, 2026, PHP 8.4, WordPress
 * 7.1.3, ACF PRO). They cover:
 * - the Custom Database Tables guard: picking the wrong filter object, adding
 *   a guard with no intercept, resetting before every read or none, eating
 *   the value, the wrong priority or argument count, or not removing it;
 * - do_write(): accepting an unknown type, a post of another type, an unknown
 *   or derived field, going on after a conversion error, checking a gallery
 *   as one image, ignoring image sizes, or ignoring a refused post row;
 * - to_key_value(): every type's conversion, empty-reference handling, error
 *   and candidate reporting, row numbering and paths;
 * - convert_sub_fields(): accepting a value for a layout field, stopping at
 *   an unknown sub-field, or a wrong path;
 * - input_to_name() and result(): row numbers, field names, the derived
 *   report and warnings().
 *
 * Four survive as equivalent:
 * - the guard's is_array() check: "parent" read from a non-array gives ""
 *   through ?? anyway;
 * - the draft default for a new post: wp_insert_post() makes it a draft too;
 * - array_values() on rows: the writer numbers rows itself;
 * - returning the value for flexible content: its error already stops the
 *   write.
 *
 * @see includes/services/class-acf-writer.php
 */
final class AcfWriterTest extends IntegrationTestCase {

	const TYPE = 'zz_writer';

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Needs ACF PRO.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		register_post_type( self::TYPE, array( 'public' => true, 'supports' => array( 'title' ) ) );
		$f = static fn ( string $name, string $type, array $more = array() ): array => array_merge( array( 'key' => "field_zzw_{$name}", 'name' => $name, 'label' => $name, 'type' => $type ), $more );
		acf_add_local_field_group(
			array(
				'key'      => 'group_zz_writer',
				'title'    => 'ZZ writer',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => self::TYPE ) ) ),
				'fields'   => array(
					$f( 'plain', 'text' ),
					$f( 'count', 'number' ),
					$f( 'flag', 'true_false' ),
					$f( 'cat', 'taxonomy', array( 'taxonomy' => 'category', 'field_type' => 'select' ) ),
					$f( 'cats', 'taxonomy', array( 'taxonomy' => 'category', 'field_type' => 'multi_select' ) ),
					$f( 'ticks', 'taxonomy', array( 'taxonomy' => 'category', 'field_type' => 'checkbox' ) ),
					$f( 'one_post', 'post_object', array( 'post_type' => array( 'page' ) ) ),
					$f( 'many_posts', 'post_object', array( 'post_type' => array( 'page' ), 'multiple' => 1 ) ),
					$f( 'links', 'relationship', array( 'post_type' => array( 'page' ) ) ),
					$f( 'photo', 'image', array( 'min_width' => 100 ) ),
					$f( 'doc', 'file' ),
					$f( 'pics', 'gallery', array( 'min_width' => 100 ) ),
					$f( 'owner', 'user' ),
					$f( 'more', 'link' ),
					$f( 'boxes', 'checkbox', array( 'choices' => array( 'a' => 'A', 'b' => 'B' ) ) ),
					$f( 'pick', 'select', array( 'choices' => array( 'a' => 'A', '2' => 'Two' ) ) ),
					$f( 'picks', 'select', array( 'choices' => array( 'a' => 'A', 'b' => 'B' ), 'multiple' => 1 ) ),
					$f( 'where', 'google_map' ),
					$f( 'rich', 'wysiwyg' ),
					$f( 'site', 'url' ),
					$f(
						'info',
						'group',
						array(
							'sub_fields' => array(
								$f( 'note', 'message' ),
								$f( 'phone', 'text' ),
								$f( 'info_cat', 'taxonomy', array( 'taxonomy' => 'category', 'field_type' => 'select' ) ),
							),
						)
					),
					$f(
						'rows',
						'repeater',
						array(
							'sub_fields' => array(
								$f( 'row_text', 'text' ),
								$f( 'row_need', 'text', array( 'required' => 1 ) ),
							),
						)
					),
					$f( 'flex', 'flexible_content', array( 'layouts' => array() ) ),
					$f( 'derived_thing', 'text' ),
				),
			)
		);
	}

	public function tear_down(): void {
		if ( function_exists( 'acf_remove_local_field_group' ) ) {
			acf_remove_local_field_group( 'group_zz_writer' );
		}
		unregister_post_type( self::TYPE );
		parent::tear_down();
	}

	private static function write( array $fields, array $args = array() ) {
		return ( new Acf_Writer() )->write(
			array_merge(
				array(
					'post_type' => self::TYPE,
					'post'      => array( 'post_title' => 'ZZ' ),
					'fields'    => $fields,
					'reject'    => array( 'derived_thing' ),
					'dry_run'   => true,
				),
				$args
			)
		);
	}

	/** The errors of a refused write, or a failure if it was not refused. */
	private function errors( $result ): array {
		$this->assertWPError( $result );
		$this->assertSame( 'uamswp_validation', $result->get_error_code() );
		$this->assertSame( 'Validation failed.', $result->get_error_message() );
		return $result->get_error_data()['errors'];
	}

	/** An image in the media library of the given width. */
	private function image( int $width ): int {
		$id = self::factory()->attachment->create_object( array( 'file' => "zz-{$width}.jpg", 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata( $id, array( 'width' => $width, 'height' => $width ) );
		return $id;
	}

	/* Conversion ---------------------------------------------------------------- */

	public function test_each_field_type_is_posted_the_way_the_admin_form_posts_it(): void {
		$heart  = self::factory()->category->create( array( 'name' => 'Heart' ) );
		$lungs  = self::factory()->category->create( array( 'name' => 'Lungs' ) );
		$page   = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Cancer Institute', 'post_name' => 'cancer-institute' ) );
		$other  = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Eye Institute' ) );
		$photo  = $this->image( 200 );
		$doc    = self::factory()->attachment->create_object( array( 'file' => 'zz.pdf', 'post_mime_type' => 'application/pdf' ) );
		$owner  = self::factory()->user->create( array( 'user_login' => 'zz-owner' ) );

		$out = self::write(
			array(
				'plain'      => 'Hello',
				'count'      => 7,
				'flag'       => 'yes',
				'cat'        => 'Heart',
				'cats'       => array( 'Heart', (string) $lungs ),
				'ticks'      => 'Lungs',
				'one_post'   => 'cancer-institute',
				'many_posts' => array( $page, 'Eye Institute' ),
				'links'      => $other,
				'photo'      => $photo,
				'doc'        => (string) $doc,
				'pics'       => array( $photo ),
				'owner'      => 'zz-owner',
				'more'       => 'https://example.org/a b',
				'boxes'      => array( 'a', '', 'b' ),
				'pick'       => 2,
				'picks'      => array( 'a', 1 ),
				'where'      => '4301 W Markham St',
				'rich'       => '<p>Hi</p><script>bad()</script>',
				'site'       => 'https://example.org',
				'info'       => array( 'phone' => '501-555-0100', 'info_cat' => 'Lungs' ),
				'rows'       => array( array( 'row_text' => 'One', 'row_need' => 'x' ), array( 'row_need' => 'y' ) ),
			)
		);

		$this->assertTrue( $out['dry_run'] );
		$this->assertSame( 0, $out['post_id'] );
		$this->assertSame( array( 'post_title' => 'ZZ' ), $out['post'] );
		$this->assertSame( array(), $out['warnings'] );
		$this->assertSame(
			array(
				'plain'      => 'Hello',
				'count'      => '7',
				'flag'       => '1',
				'cat'        => (string) $heart,
				'cats'       => array( (string) $heart, (string) $lungs ),
				'ticks'      => array( (string) $lungs ),
				'one_post'   => (string) $page,
				'many_posts' => array( (string) $page, (string) $other ),
				'links'      => array( (string) $other ),
				'photo'      => (string) $photo,
				'doc'        => (string) $doc,
				'pics'       => array( (string) $photo ),
				'owner'      => (string) $owner,
				'more'       => array( 'title' => '', 'url' => 'https://example.org/a%20b', 'target' => '' ),
				'boxes'      => array( 'a', 'b' ),
				'pick'       => '2',
				'picks'      => array( 'a', '1' ),
				'where'      => array( 'address' => '4301 W Markham St' ),
				'rich'       => '<p>Hi</p>bad()',
				'site'       => 'https://example.org',
				'info'       => array( 'field_zzw_phone' => '501-555-0100', 'field_zzw_info_cat' => (string) $lungs ),
				'rows'       => array(
					'row-0' => array( 'field_zzw_row_text' => 'One', 'field_zzw_row_need' => 'x' ),
					'row-1' => array( 'field_zzw_row_need' => 'y' ),
				),
			),
			$out['would_write']
		);
	}

	public function test_other_shapes_of_the_same_types(): void {
		$out = self::write(
			array(
				'flag'     => 'no',
				'cat'      => '',
				'cats'     => array( '', null, false ),
				'one_post' => null,
				'links'    => array(),
				'photo'    => '',
				'doc'      => null,
				'pics'     => array(),
				'more'     => array( 'title' => 'Read', 'url' => 'https://example.org', 'target' => '_blank' ),
				'boxes'    => array( '' ),
				'pick'     => array( 'a' ),
				'where'    => array( 'address' => 'Little Rock', 'lat' => 34.7 ),
				'plain'    => array( 'kept' ),
				'site'     => null,
				'rows'     => array( 'x' => array( 'row_need' => 'z' ) ),
			)
		)['would_write'];

		$this->assertSame(
			array(
				'plain'    => array( 'kept' ),
				'flag'     => '0',
				'cat'      => '',
				'cats'     => array(),
				'one_post' => '',
				'links'    => array(),
				'photo'    => '',
				'doc'      => '',
				'pics'     => array(),
				'more'     => array( 'title' => 'Read', 'url' => 'https://example.org', 'target' => '_blank' ),
				'boxes'    => '',
				'pick'     => '',
				'where'    => array( 'address' => 'Little Rock', 'lat' => 34.7 ),
				'site'     => '',
				'rows'     => array( 'row-0' => array( 'field_zzw_row_need' => 'z' ) ),
			),
			$out,
			'empty references give "" or none; nothing checked gives ""; a select given a list gives ""; rows renumbered from 0'
		);
	}

	/* Refusals ------------------------------------------------------------------ */

	public function test_unknown_and_derived_fields_are_refused_together(): void {
		$this->assertSame(
			array(
				array( 'field' => 'derived_thing', 'message' => 'This field is derived on save and cannot be set directly.' ),
				array( 'field' => 'nope', 'message' => 'Unknown field for post type zz_writer. Call get-schema.' ),
			),
			$this->errors( self::write( array( 'derived_thing' => 'x', 'plain' => 'ok', 'nope' => 'y' ) ) )
		);
	}

	public function test_a_derived_field_is_refused_even_though_it_exists(): void {
		$this->assertSame( 'derived_thing', $this->errors( self::write( array( 'derived_thing' => 'x' ) ) )[0]['field'] );
		$this->assertSame( 'x', self::write( array( 'derived_thing' => 'x' ), array( 'reject' => array() ) )['would_write']['derived_thing'] );
	}

	public function test_every_value_that_cannot_be_converted_is_reported_with_its_path(): void {
		self::factory()->category->create( array( 'name' => 'Heart care' ) );
		self::factory()->category->create( array( 'name' => 'Heart surgery' ) );

		$errors = $this->errors(
			self::write(
				array(
					'info'     => 'not an object',
					'rows'     => 'not rows',
					'flex'     => array(),
					'cat'      => 'Heart',
					'one_post' => 'zz no such page',
					'photo'    => 'https://elsewhere.example/a.jpg',
					'pics'     => array( 'not an image' ),
					'owner'    => 'zz-no-such-user',
				)
			)
		);

		$this->assertSame(
			array(
				array( 'field' => 'info', 'message' => 'Expected an object.' ),
				array( 'field' => 'rows', 'message' => 'Expected an array of rows.' ),
				array( 'field' => 'flex', 'message' => 'Flexible content is not supported by the writer in this version.' ),
				array( 'field' => 'cat', 'message' => '"Heart" matches several category terms; use the id or slug.' ),
				array( 'field' => 'one_post', 'message' => 'No post matches "zz no such page".', 'candidates' => null ),
				array( 'field' => 'photo', 'message' => 'URL is not in the media library. Use media-from-url first (alt text is required).' ),
				array( 'field' => 'pics', 'message' => 'Expected an attachment ID or media library URL.' ),
				array( 'field' => 'owner', 'message' => 'No user "zz-no-such-user".' ),
			),
			array_map(
				static function ( array $e ): array {
					if ( 'cat' === $e['field'] ) {
						unset( $e['candidates'] );
					}
					return $e;
				},
				$errors
			)
		);
		$this->assertSame( array( 'Heart care', 'Heart surgery' ), array_column( $errors[3]['candidates'], 'name' ), 'term candidates are passed on' );
	}

	public function test_a_bad_row_or_sub_field_is_reported_by_its_path(): void {
		$this->assertSame(
			array( array( 'field' => 'rows[1]', 'message' => 'Each row must be an object.' ) ),
			$this->errors( self::write( array( 'rows' => array( array( 'row_need' => 'x' ), 'oops' ) ) ) )
		);
		$this->assertSame(
			array(
				array( 'field' => 'info.nope', 'message' => 'Unknown sub-field.' ),
				array( 'field' => 'info.', 'message' => 'Unknown sub-field.' ),
				array( 'field' => 'info.info_cat', 'message' => 'No category term matches "zz none".', 'candidates' => null ),
			),
			$this->errors( self::write( array( 'info' => array( 'nope' => 1, '' => 'ACF names a message field "", and it takes no value', 'phone' => 'ok', 'info_cat' => 'zz none' ) ) ) )
		);
	}

	public function test_a_reference_that_is_not_there_is_refused_for_each_kind(): void {
		$errors = $this->errors(
			self::write(
				array(
					'cats'       => array( 999999 ),
					'many_posts' => array( 999999 ),
					'doc'        => 999999,
					'owner'      => 999999,
				)
			)
		);

		$this->assertSame(
			array(
				array( 'field' => 'cats', 'message' => 'No term 999999 in category.', 'candidates' => null ),
				array( 'field' => 'many_posts', 'message' => 'No post 999999 of type page.', 'candidates' => null ),
				array( 'field' => 'doc', 'message' => 'No attachment 999999.' ),
				array( 'field' => 'owner', 'message' => 'No user 999999.' ),
			),
			$errors
		);
	}

	public function test_acf_validation_of_a_row_names_the_row_and_sub_field(): void {
		$this->assertSame(
			array( array( 'field' => 'rows.[0].row_need', 'message' => 'row_need value is required' ) ),
			$this->errors( self::write( array( 'rows' => array( array( 'row_text' => 'a', 'row_need' => '' ) ) ) ) )
		);
	}

	public function test_a_value_that_cannot_be_converted_stops_the_write_before_acf_validates(): void {
		$this->assertSame(
			array( array( 'field' => 'owner', 'message' => 'No user "zz-no-such-user".' ) ),
			$this->errors( self::write( array( 'owner' => 'zz-no-such-user', 'rows' => array( array( 'row_need' => '' ) ) ) ) )
		);
	}

	public function test_images_sent_in_the_call_must_be_large_enough(): void {
		$small = $this->image( 50 );
		$big   = $this->image( 200 );

		$this->assertSame(
			array(
				array( 'field' => 'photo', 'message' => "Image {$small} is 50x50; this field needs at least 100 pixels wide." ),
				array( 'field' => 'pics', 'message' => "Image {$small} is 50x50; this field needs at least 100 pixels wide." ),
			),
			$this->errors( self::write( array( 'photo' => $small, 'pics' => array( $big, $small ) ) ) )
		);
	}

	public function test_an_unknown_type_or_a_post_of_another_type_is_refused(): void {
		$bad = ( new Acf_Writer() )->write( array( 'post_type' => 'zz_no_such_type' ) );
		$this->assertSame( 'uamswp_bad_type', $bad->get_error_code() );
		$this->assertSame( 'Unknown post type: zz_no_such_type', $bad->get_error_message() );

		$page     = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$mismatch = self::write( array(), array( 'post_id' => $page ) );
		$this->assertSame( 'uamswp_type_mismatch', $mismatch->get_error_code() );
		$this->assertSame( "Post {$page} is not a zz_writer.", $mismatch->get_error_message() );
	}

	public function test_a_post_row_wordpress_refuses_is_passed_on_and_nothing_is_saved(): void {
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$saved = 0;

		$out = self::write(
			array( 'plain' => 'x' ),
			array(
				'dry_run'    => false,
				'after_save' => static function () use ( &$saved ) {
					++$saved;
				},
			)
		);

		$this->assertSame( 'empty_content', $out->get_error_code() );
		$this->assertSame( 0, $saved );
	}

	public function test_a_new_post_is_a_draft_with_no_warnings(): void {
		$writer = new Acf_Writer();
		$out    = $writer->write( array( 'post_type' => self::TYPE, 'post' => array( 'post_title' => 'New' ), 'fields' => array( 'plain' => 'Saved' ) ) );

		$this->assertSame( 'draft', $out['status'] );
		$this->assertSame( 'Saved', get_field( 'plain', $out['post_id'] ) );
		$this->assertSame( array(), $writer->warnings() );
	}

	public function test_values_the_save_chain_fills_in_are_reported_as_derived(): void {
		add_action(
			'acf/save_post',
			static function ( $id ) {
				update_field( 'field_zzw_count', 5, $id );
				update_field( 'field_zzw_pick', 'a', $id );
				update_field( 'field_zzw_flag', 1, $id );
				update_field( 'field_zzw_plain', 'changed', $id );
				update_field( 'field_zzw_derived_thing', '', $id );
			},
			20
		);

		$out = self::write( array( 'plain' => 'given' ), array( 'dry_run' => false ) );

		$this->assertSame( array( 'count' => '5', 'pick' => 'a' ), $out['derived'], 'not the field the caller wrote, a yes/no field, or an empty one' );
	}

	/* ACF Custom Database Tables guard ------------------------------------------ */

	public function test_with_custom_tables_each_top_level_read_starts_fresh_during_the_write_only(): void {
		$intercept = new Fake_ACFCustomDatabaseTables_Intercept();
		add_filter( 'acf/pre_load_value', static fn ( $v ) => $v ); // Not an object method: passed over.
		add_filter( 'acf/pre_load_value', array( $intercept, 'pre_load' ), 10, 3 );
		add_filter( 'acf/pre_load_value', array( new Fake_Other_Filter(), 'reset' ) ); // Has reset() but is another plugin: passed over, though it comes later.
		$seen = array();

		$out = self::write(
			array( 'plain' => 'x' ),
			array(
				'dry_run'    => false,
				'after_save' => static function () use ( &$seen, $intercept ) {
					$guards = $GLOBALS['wp_filter']['acf/pre_load_value']->callbacks[9] ?? array();
					$guard  = array_values( $guards )[0]['function'] ?? null;
					$seen[] = count( $guards );
					$seen[] = $guards ? array_values( $guards )[0]['accepted_args'] : null;
					if ( $guard ) {
						$before = $intercept->resets;
						$seen[] = $guard( 'v', 1, array( 'parent' => 'group_zz_writer' ) );
						$seen[] = $intercept->resets - $before;
						$seen[] = $guard( 'w', 1, array( 'parent' => 'field_zzw_rows' ) );
						$seen[] = $guard( 'u', 1, 'not a field' );
						$seen[] = $guard( 't' );
						$seen[] = $intercept->resets - $before;
					}
				},
			)
		);

		$this->assertIsArray( $out );
		$this->assertSame( array( 1, 3, 'v', 1, 'w', 'u', 't', 1 ), $seen, 'one guard; it resets only before a top-level field and passes values on' );
		$this->assertGreaterThan( 0, $intercept->resets, 'the write itself read top-level fields' );
		$this->assertArrayNotHasKey( 9, $GLOBALS['wp_filter']['acf/pre_load_value']->callbacks, 'the guard is removed after the write' );
	}

	public function test_without_custom_tables_no_guard_is_added(): void {
		add_filter( 'acf/pre_load_value', static fn ( $v ) => $v );
		$guards = null;

		self::write(
			array( 'plain' => 'x' ),
			array(
				'dry_run'    => false,
				'after_save' => static function () use ( &$guards ) {
					$guards = $GLOBALS['wp_filter']['acf/pre_load_value']->callbacks[9] ?? array();
				},
			)
		);

		$this->assertSame( array(), $guards );
	}
}

/** Stands in for ACF Custom Database Tables' read intercept: its class name and public reset(). */
final class Fake_ACFCustomDatabaseTables_Intercept {

	/** @var int */
	public $resets = 0;

	public function reset(): void {
		++$this->resets;
	}

	public function pre_load( $value ) {
		return $value;
	}
}

/** Another plugin's filter object that happens to have a reset() method. */
final class Fake_Other_Filter {

	public function reset( $value = null ) {
		return $value;
	}
}
