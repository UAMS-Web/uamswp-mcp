<?php

namespace UamswpMcp\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Content_Reader;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Content_Reader: what an AI client sees when it reads a post. Free text is
 * tag-stripped and long text is cut with a flag, so stored content comes back
 * as data rather than markup or instructions; ACF values come back compact.
 *
 * The ACF tests register a post type and a local field group of their own,
 * removed again after each test.
 *
 * Hand mutations, each applied alone and reverted, every one failing at least
 * one test here (October 8, 2026, PHP 8.4, WordPress 7.0.6, ACF PRO 6.8.10):
 * - read() allowing attachments, or drafts to someone who cannot edit them;
 * - read() leaving out content for an editor post type, or adding it for
 *   one without the editor;
 * - text() not stripping tags, not collapsing space, cutting at the limit
 *   or one past it, or ignoring $full;
 * - format_value() returning a single taxonomy term as a list or a
 *   multi-select as one, a single post object as a list or a relationship as
 *   one, a raw true_false, untruncated textarea text, flexible content's
 *   rows, or an empty repeater read as one empty row;
 * - content_summary() keeping _-prefixed block data, dropping link URLs,
 *   ignoring the 24-field cap or keeping it for $full, or not nesting depth.
 *
 * @see includes/services/class-content-reader.php
 */
final class ContentReaderTest extends IntegrationTestCase {

	const TYPE = 'zz_reader';

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		if ( function_exists( 'acf_remove_local_field_group' ) ) {
			acf_remove_local_field_group( 'group_zz_reader' );
		}
		unregister_post_type( self::TYPE );
		parent::tear_down();
	}

	/** A post type with the ACF fields of every kind the reader formats. */
	private function register_acf_type(): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Needs ACF PRO.' );
		}
		register_post_type( self::TYPE, array( 'public' => true, 'supports' => array( 'title' ) ) );
		$sub = static fn ( string $name, string $type ): array => array( 'key' => "field_zzr_{$name}", 'name' => $name, 'label' => $name, 'type' => $type );
		acf_add_local_field_group(
			array(
				'key'      => 'group_zz_reader',
				'title'    => 'ZZ reader',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => self::TYPE ) ) ),
				'fields'   => array(
					$sub( 'plain', 'text' ),
					$sub( 'number', 'number' ),
					$sub( 'long', 'textarea' ),
					$sub( 'rich', 'wysiwyg' ),
					$sub( 'flag', 'true_false' ),
					$sub( 'photo', 'image' ),
					$sub( 'doc', 'file' ),
					$sub( 'pics', 'gallery' ),
					array( 'key' => 'field_zzr_one_cat', 'name' => 'one_cat', 'label' => 'one_cat', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'select' ),
					array( 'key' => 'field_zzr_cats', 'name' => 'cats', 'label' => 'cats', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'multi_select' ),
					array( 'key' => 'field_zzr_ticks', 'name' => 'ticks', 'label' => 'ticks', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'checkbox' ),
					$sub( 'one_post', 'post_object' ),
					array( 'key' => 'field_zzr_many_posts', 'name' => 'many_posts', 'label' => 'many_posts', 'type' => 'post_object', 'multiple' => 1 ),
					$sub( 'links', 'relationship' ),
					array(
						'key'        => 'field_zzr_rows',
						'name'       => 'rows',
						'label'      => 'rows',
						'type'       => 'repeater',
						'sub_fields' => array( $sub( 'row_text', 'text' ), $sub( 'row_flag', 'true_false' ) ),
					),
					array(
						'key'        => 'field_zzr_box',
						'name'       => 'box',
						'label'      => 'box',
						'type'       => 'group',
						'sub_fields' => array( $sub( 'box_text', 'textarea' ), $sub( 'box_pic', 'image' ) ),
					),
					array(
						'key'     => 'field_zzr_flex',
						'name'    => 'flex',
						'label'   => 'flex',
						'type'    => 'flexible_content',
						'layouts' => array( array( 'key' => 'layout_zzr', 'name' => 'one', 'label' => 'One', 'sub_fields' => array( $sub( 'flex_text', 'text' ) ) ) ),
					),
				),
			)
		);
	}

	private function image( string $alt = '' ): int {
		$id = (int) self::factory()->attachment->create_object( 'pic.png', 0, array( 'post_mime_type' => 'image/png' ) );
		if ( '' !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}

		return $id;
	}

	public function test_a_missing_post_or_an_attachment_is_not_found(): void {
		$attachment = $this->image();

		foreach ( array( 999999, $attachment ) as $id ) {
			$r = Content_Reader::read( $id );
			$this->assertWPError( $r );
			$this->assertSame( 'uamswp_no_post', $r->get_error_code() );
			$this->assertSame( "No post {$id}.", $r->get_error_message() );
		}
	}

	#[DataProvider('visibility')]
	public function test_unpublished_posts_are_shown_only_to_people_who_can_edit_them( string $role, string $status, bool $shown ): void {
		$author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id     = self::factory()->post->create( array( 'post_status' => $status, 'post_author' => $author ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$r = Content_Reader::read( $id );

		if ( $shown ) {
			$this->assertIsArray( $r );
		} else {
			$this->assertWPError( $r );
			$this->assertSame( 'uamswp_forbidden', $r->get_error_code() );
			$this->assertSame( array( 'status' => 403 ), $r->get_error_data() );
		}
	}

	public static function visibility(): array {
		return array(
			'subscriber, published' => array( 'subscriber', 'publish', true ),
			'subscriber, draft'     => array( 'subscriber', 'draft', false ),
			'subscriber, private'   => array( 'subscriber', 'private', false ),
			'editor, draft'         => array( 'editor', 'draft', true ),
		);
	}

	public function test_a_post_record(): void {
		$author = self::factory()->user->create( array( 'role' => 'author', 'display_name' => 'Ann Author' ) );
		$parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		// A multisite administrator has no unfiltered_html, so WordPress would drop the excerpt's
		// script tags on save and leave read() nothing to strip. The base class restores the hooks.
		kses_remove_filters();
		$id     = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Clinic hours',
				'post_name'    => 'clinic-hours',
				'post_parent'  => $parent,
				'post_author'  => $author,
				'post_status'  => 'draft',
				'post_excerpt' => "Open <script>alert(1)</script>\n\n  daily.",
				'post_content' => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
			)
		);
		update_post_meta( $id, '_wp_page_template', 'templates/full-width.php' );
		$pic = $this->image( 'Front door' );
		set_post_thumbnail( $id, $pic );
		update_post_meta( $id, Audit_Log::META, '{"ability":"uamswp/update-page"}' );

		$r = Content_Reader::read( $id );

		$this->assertSame( $id, $r['post_id'] );
		$this->assertSame( 'page', $r['post_type'] );
		$this->assertSame( 'draft', $r['status'] );
		$this->assertSame( 'Clinic hours', $r['title'] );
		$this->assertSame( 'clinic-hours', $r['slug'] );
		$this->assertSame( $parent, $r['parent'] );
		$this->assertSame( 'Ann Author', $r['author'] );
		$this->assertSame( get_post( $id )->post_modified_gmt, $r['modified'] );
		$this->assertSame( get_permalink( $id ), $r['permalink'] );
		$this->assertSame( get_edit_post_link( $id, 'raw' ), $r['edit_url'] );
		$this->assertStringNotContainsString( '&amp;', $r['edit_url'] );
		$this->assertSame( 'Open daily.', $r['excerpt'] );
		$this->assertSame( 'templates/full-width.php', $r['template'] );
		$this->assertSame( array( 'id' => $pic, 'url' => wp_get_attachment_url( $pic ), 'alt' => 'Front door' ), $r['featured_image'] );
		$this->assertSame( '{"ability":"uamswp/update-page"}', $r['origin'] );
		$this->assertSame( 'Hello', $r['content']['text'] );
		$keys = array( 'post_id', 'post_type', 'status', 'title', 'slug', 'parent', 'author', 'modified', 'permalink', 'edit_url', 'excerpt', 'template', 'featured_image', 'terms', 'origin', 'content' );
		// The reader adds ACF values only where ACF is active.
		if ( function_exists( 'acf_get_field_groups' ) ) {
			$keys[] = 'fields';
		}
		$this->assertSame( $keys, array_keys( $r ) );
	}

	public function test_defaults_for_a_plain_post(): void {
		$id = self::factory()->post->create( array( 'post_excerpt' => '' ) );

		$r = Content_Reader::read( $id );

		$this->assertSame( 'default', $r['template'] );
		$this->assertNull( $r['featured_image'] );
		$this->assertNull( $r['origin'] );
		$this->assertSame( '', $r['excerpt'] );
		$this->assertSame( 0, $r['parent'] );
	}

	public function test_terms_by_taxonomy_leaving_out_empty_ones(): void {
		$cat = (int) self::factory()->term->create( array( 'taxonomy' => 'category', 'name' => 'News', 'slug' => 'news' ) );
		$id  = self::factory()->post->create();
		wp_set_object_terms( $id, array( $cat ), 'category' );
		wp_set_object_terms( $id, array(), 'post_tag' );

		$r = Content_Reader::read( $id );

		$this->assertSame( array( 'category' => array( array( 'id' => $cat, 'name' => 'News', 'slug' => 'news' ) ) ), $r['terms'] );
	}

	public function test_content_only_for_types_with_the_editor(): void {
		$this->register_acf_type();
		$id = self::factory()->post->create( array( 'post_type' => self::TYPE, 'post_content' => 'Body' ) );

		$r = Content_Reader::read( $id );

		$this->assertArrayNotHasKey( 'content', $r );
		$this->assertArrayHasKey( 'fields', $r );
	}

	public function test_acf_values_in_compact_form(): void {
		$this->register_acf_type();
		$id    = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$photo = $this->image( 'A photo' );
		$doc   = $this->image();
		$cat_a = (int) self::factory()->term->create( array( 'taxonomy' => 'category', 'name' => 'Alpha', 'slug' => 'alpha' ) );
		$cat_b = (int) self::factory()->term->create( array( 'taxonomy' => 'category', 'name' => 'Beta', 'slug' => 'beta' ) );
		$p1    = self::factory()->post->create( array( 'post_title' => 'One', 'post_status' => 'draft' ) );
		$p2    = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Two' ) );
		$set   = array(
			'plain'      => 'Plain <b>text</b>',
			'number'     => '42',
			'long'       => str_repeat( 'w ', 800 ),
			'rich'       => '<p>Rich <em>text</em></p>',
			'flag'       => '1',
			'photo'      => $photo,
			'doc'        => $doc,
			'pics'       => array( $photo, $doc ),
			'one_cat'    => $cat_b,
			'cats'       => array( $cat_a, $cat_b ),
			'ticks'      => array( $cat_a ),
			'one_post'   => $p1,
			'many_posts' => array( $p1, $p2 ),
			'links'      => array( $p2 ),
			'rows'       => array(
				array( 'field_zzr_row_text' => '<i>first</i>', 'field_zzr_row_flag' => '' ),
				array( 'field_zzr_row_text' => 'second' ),
			),
			'box'        => array( 'field_zzr_box_text' => "Box\n\n text", 'field_zzr_box_pic' => $photo ),
			'flex'       => array( array( 'acf_fc_layout' => 'one', 'field_zzr_flex_text' => 'x' ), array( 'acf_fc_layout' => 'one', 'field_zzr_flex_text' => 'y' ) ),
		);
		foreach ( $set as $name => $value ) {
			update_field( "field_zzr_{$name}", $value, $id );
		}
		$pic = static fn ( int $att, string $alt = '' ): array => array( 'id' => $att, 'url' => wp_get_attachment_url( $att ), 'alt' => $alt );
		$post = static fn ( int $p ): array => array( 'id' => $p, 'title' => get_the_title( $p ), 'type' => get_post_type( $p ), 'status' => get_post_status( $p ) );

		$f = Content_Reader::read( $id )['fields'];

		$this->assertSame( 'Plain <b>text</b>', $f['plain'], 'plain text fields come back as stored' );
		$this->assertSame( '42', $f['number'] );
		$this->assertTrue( $f['long']['truncated'] );
		$this->assertSame( 1599, $f['long']['length'] );
		$this->assertSame( 'Rich text', $f['rich'] );
		$this->assertTrue( $f['flag'] );
		$this->assertSame( $pic( $photo, 'A photo' ), $f['photo'] );
		$this->assertSame( $pic( $doc ), $f['doc'] );
		$this->assertSame( array( $pic( $photo, 'A photo' ), $pic( $doc ) ), $f['pics'] );
		$this->assertSame( array( 'id' => $cat_b, 'name' => 'Beta', 'slug' => 'beta' ), $f['one_cat'] );
		$this->assertSame( array( array( 'id' => $cat_a, 'name' => 'Alpha', 'slug' => 'alpha' ), array( 'id' => $cat_b, 'name' => 'Beta', 'slug' => 'beta' ) ), $f['cats'] );
		$this->assertSame( array( array( 'id' => $cat_a, 'name' => 'Alpha', 'slug' => 'alpha' ) ), $f['ticks'] );
		$this->assertSame( $post( $p1 ), $f['one_post'] );
		$this->assertSame( array( $post( $p1 ), $post( $p2 ) ), $f['many_posts'] );
		$this->assertSame( array( $post( $p2 ) ), $f['links'] );
		$this->assertSame( array( array( 'row_text' => '<i>first</i>', 'row_flag' => false ), array( 'row_text' => 'second', 'row_flag' => false ) ), $f['rows'], 'ACF saves every sub-field of a row' );
		$this->assertSame( array( 'box_text' => 'Box text', 'box_pic' => $pic( $photo, 'A photo' ) ), $f['box'] );
		$this->assertSame( array( 'layouts' => 2, 'note' => 'Flexible content is read-only through MCP.' ), $f['flex'] );
	}

	public function test_empty_acf_values(): void {
		$this->register_acf_type();
		$id = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		update_field( 'field_zzr_cats', array( 999999 ), $id );

		$f = Content_Reader::read( $id )['fields'];

		$this->assertSame( '', $f['plain'] );
		$this->assertFalse( $f['flag'] );
		$this->assertNull( $f['photo'] );
		$this->assertSame( array(), $f['pics'] );
		$this->assertNull( $f['one_cat'] );
		$this->assertSame( array(), $f['cats'], 'a term that no longer exists is left out' );
		$this->assertNull( $f['one_post'] );
		$this->assertSame( array(), $f['links'] );
		// An empty repeater's raw value is '', which must read as no rows, not one empty row.
		$this->assertSame( array(), $f['rows'] );
		$this->assertSame( array( 'box_text' => '' ), $f['box'] );
		$this->assertNull( $f['flex'] );
		$this->assertSame( '', $f['long'] );
	}

	public function test_full_reads_long_fields_whole(): void {
		$this->register_acf_type();
		$id = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		update_field( 'field_zzr_long', str_repeat( 'w ', 800 ), $id );

		$this->assertSame( trim( str_repeat( 'w ', 800 ) ), Content_Reader::read( $id, true )['fields']['long'] );
	}

	#[DataProvider('texts')]
	public function test_text_is_stripped_collapsed_and_cut( string $html, bool $full, $expected ): void {
		$this->assertSame( $expected, Content_Reader::text( $html, $full ) );
	}

	public static function texts(): array {
		$at  = str_repeat( 'é', 1500 );
		$one = str_repeat( 'é', 1501 );

		return array(
			'tags and space'      => array( "  <p>Hi</p>\n\n<style>p{}</style><script>x()</script>  there\t ", false, 'Hi there' ),
			'empty'               => array( '', false, '' ),
			'at the limit'        => array( $at, false, $at ),
			'one past the limit'  => array( $one, false, array( 'text' => $at . '…', 'truncated' => true, 'length' => 1501 ) ),
			'one past, full'      => array( $one, true, $one ),
		);
	}

	public function test_image_is_null_for_none(): void {
		$this->assertNull( Content_Reader::image( 0 ) );
		$id = $this->image( 'Alt' );
		$this->assertSame( array( 'id' => $id, 'url' => wp_get_attachment_url( $id ), 'alt' => 'Alt' ), Content_Reader::image( $id ) );
		$this->assertSame( '', Content_Reader::image( $this->image() )['alt'] );
	}

	public function test_content_summary_outlines_blocks_without_their_html(): void {
		$content = "Loose text\n"
			. '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Inside <b>bold</b></p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:acf/hero {"name":"acf/hero","data":{"title":"Big <b>title</b>","_title":"field_x","empty":"","link":{"url":"https://example.test/a","title":"A"},"no_url":{"title":"B"},"list":["a","b"],"num":5}} /-->'
			. '<!-- wp:acf/bare /-->';

		$s = Content_Reader::content_summary( $content, false );

		$this->assertTrue( $s['has_blocks'] );
		$this->assertSame(
			array(
				array( 'block' => 'core/group', 'depth' => 0, 'text' => '' ),
				array( 'block' => 'core/paragraph', 'depth' => 1, 'text' => 'Inside bold' ),
				array( 'block' => 'acf/hero', 'depth' => 0, 'fields' => array( 'title' => 'Big title', 'link' => 'https://example.test/a' ) ),
				array( 'block' => 'acf/bare', 'depth' => 0 ),
			),
			$s['outline']
		);
		$this->assertSame( 'Loose text Inside bold', $s['text'] );
	}

	public function test_content_summary_caps_block_fields_unless_full(): void {
		$data = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$data[ "f{$i}" ] = "v{$i}";
		}
		$content = '<!-- wp:acf/many ' . wp_json_encode( array( 'name' => 'acf/many', 'data' => $data ) ) . ' /-->';

		$this->assertCount( 24, Content_Reader::content_summary( $content, false )['outline'][0]['fields'] );
		$this->assertSame( 'v24', end( Content_Reader::content_summary( $content, false )['outline'][0]['fields'] ) );
		$this->assertCount( 25, Content_Reader::content_summary( $content, true )['outline'][0]['fields'] );
	}

	public function test_content_summary_of_classic_content(): void {
		$s = Content_Reader::content_summary( '<p>Classic</p>', false );

		$this->assertFalse( $s['has_blocks'] );
		$this->assertSame( array(), $s['outline'] );
		$this->assertSame( 'Classic', $s['text'] );
	}

	public function test_content_summary_cuts_long_text_unless_full(): void {
		$long = '<!-- wp:paragraph --><p>' . str_repeat( 'a', 1600 ) . '</p><!-- /wp:paragraph -->';

		$this->assertTrue( Content_Reader::content_summary( $long, false )['text']['truncated'] );
		$this->assertTrue( Content_Reader::content_summary( $long, true )['outline'][0]['text']['truncated'], 'block text is always cut' );
		$this->assertSame( str_repeat( 'a', 1600 ), Content_Reader::content_summary( $long, true )['text'] );
		$this->assertSame( 1500, Content_Reader::TRUNCATE );
	}
}
