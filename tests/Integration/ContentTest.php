<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Abilities\Content;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Abilities\Content: the page and post tools (create, update, set status,
 * trash, media from a URL), called directly so each rule is tested on its own.
 * Holding live edits for review is ReviewQueueTest's; permissions and the
 * allowlist are AbilitiesRegisterTest's.
 *
 * Hand mutations, each applied alone and reverted: 57 of 59 fail at least one
 * test here, in AbilitiesRegisterTest or in ReviewQueueTest (October 12, 2026,
 * PHP 8.4, WordPress 7.1.3). They cover every refusal (wrong type, missing
 * post, Modules page and template, unknown template, parent, image, category,
 * compile and writer errors), each post field, the client token, append mode,
 * dry runs, post categories, tags and external links, and set_status(),
 * trash-content and media-from-url.
 *
 * Two survive as equivalent, because WordPress applies the same cleanup again:
 * dropping sanitize_title() on the slug (wp_insert_post() runs it on
 * post_name) and dropping sanitize_text_field() on tags (WordPress runs it on
 * every term name through pre_term_name).
 *
 * @see includes/abilities/class-content.php
 */
final class ContentTest extends IntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** Section content is compiled to blocks, which runs the UAMS 2020 theme's old allowed_block_types hook; see BlockCompilerTest. */
	private function expect_theme_notice(): void {
		if ( has_filter( 'allowed_block_types' ) ) {
			$this->setExpectedDeprecated( 'allowed_block_types' );
		}
	}

	/** The theme's page templates these tests name, listed as a theme lists them, so they run without UAMS 2020. */
	private function offer_page_templates(): void {
		add_filter(
			'theme_page_templates',
			static fn ( array $templates ): array => $templates + array(
				'templates/marketing.php'    => 'Marketing',
				'templates/page_landing.php' => 'Landing',
			)
		);
	}

	private static function tool( string $name ): callable {
		return Content::definitions()[ $name ]['execute'];
	}

	private function page( array $args = array() ): int {
		return self::factory()->post->create( array_merge( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'A page' ), $args ) );
	}

	/* write(): post fields ------------------------------------------------- */

	public function test_a_new_page_takes_each_post_field_and_starts_as_a_draft(): void {
		$this->offer_page_templates();
		$parent = $this->page( array( 'post_title' => 'Clinics' ) );

		$out = Content::write(
			'page',
			0,
			array(
				'title'      => '<b>Heart</b> clinic',
				'slug'       => 'Heart Clinic Page',
				'excerpt'    => "Line one\n<script>x</script>Line two",
				'menu_order' => '4',
				'parent'     => 'Clinics',
				'template'   => 'templates/page_landing.php',
			)
		);
		$post = get_post( $out['post_id'] );

		$this->assertSame( 'Heart clinic', $post->post_title );
		$this->assertSame( 'heart-clinic-page', $post->post_name );
		$this->assertSame( "Line one\nLine two", $post->post_excerpt );
		$this->assertSame( 4, (int) $post->menu_order );
		$this->assertSame( $parent, (int) $post->post_parent );
		$this->assertSame( 'templates/page_landing.php', get_page_template_slug( $post ) );
		$this->assertSame( 'draft', $post->post_status );
	}

	public function test_an_update_changes_only_the_fields_given(): void {
		$id = $this->page( array( 'post_title' => 'Old', 'post_name' => 'old-slug', 'post_status' => 'publish', 'menu_order' => 2 ) );

		Content::write( 'page', $id, array( 'title' => 'New' ) );
		$post = get_post( $id );

		$this->assertSame( 'New', $post->post_title );
		$this->assertSame( 'old-slug', $post->post_name );
		$this->assertSame( 2, (int) $post->menu_order );
		$this->assertSame( 'publish', $post->post_status, 'an update does not set draft' );
	}

	public function test_the_default_template_and_a_blank_parent_are_accepted(): void {
		$id = Content::write( 'page', 0, array( 'title' => 'T', 'template' => 'default', 'parent' => '' ) )['post_id'];

		$this->assertSame( 0, (int) get_post( $id )->post_parent );
		$this->assertContains( get_page_template_slug( $id ), array( '', 'default' ) );
	}

	public function test_a_template_is_ignored_for_posts(): void {
		$id = Content::write( 'post', 0, array( 'title' => 'T', 'template' => 'templates/modules.php' ) )['post_id'];

		$this->assertSame( '', get_page_template_slug( $id ) );
	}

	/* write(): refusals ----------------------------------------------------- */

	public function test_a_post_of_another_type_or_none_is_refused(): void {
		$post = self::factory()->post->create();

		$this->assertSame( "No page with ID {$post}.", Content::write( 'page', $post, array( 'title' => 'x' ) )->get_error_message() );
		$this->assertSame( 'uamswp_no_post', Content::write( 'page', 999999, array( 'title' => 'x' ) )->get_error_code() );
	}

	public function test_a_modules_page_is_read_only_and_cannot_be_created(): void {
		$id = $this->page( array( 'post_title' => 'Legacy' ) );
		update_post_meta( $id, '_wp_page_template', Content::MODULES_TEMPLATE );

		$update = Content::write( 'page', $id, array( 'title' => 'Changed' ) );
		$this->assertSame( 'uamswp_modules_page', $update->get_error_code() );
		$this->assertStringStartsWith( 'This page uses the legacy Modules template and is read-only', $update->get_error_message() );
		$this->assertSame( 'Legacy', get_the_title( $id ) );

		$create = Content::write( 'page', 0, array( 'title' => 'New', 'template' => Content::MODULES_TEMPLATE ) );
		$this->assertSame( 'The Modules template is not supported for new content.', $create->get_error_message() );
	}

	public function test_an_unknown_template_is_refused_with_the_list(): void {
		$this->offer_page_templates();
		$out = Content::write( 'page', 0, array( 'title' => 'T', 'template' => 'templates/nope.php' ) );

		$this->assertSame( 'uamswp_bad_template', $out->get_error_code() );
		$this->assertStringStartsWith( 'Unknown template. Available: default, ', $out->get_error_message() );
		$this->assertStringContainsString( 'templates/marketing.php', $out->get_error_message() );
	}

	public function test_a_parent_is_looked_up_among_pages_only(): void {
		$page = $this->page( array( 'post_title' => 'Cardiology' ) );
		self::factory()->post->create( array( 'post_title' => 'Cardiology' ) );

		$this->assertSame( $page, (int) get_post( Content::write( 'page', 0, array( 'title' => 'T', 'parent' => 'Cardiology' ) )['post_id'] )->post_parent );
	}

	public function test_a_parent_or_featured_image_that_is_not_there_is_refused(): void {
		$this->assertSame( 'No post matches "zz no such page".', Content::write( 'page', 0, array( 'title' => 'T', 'parent' => 'zz no such page' ) )->get_error_message() );
		$this->assertSame( 'uamswp_remote_image', Content::write( 'page', 0, array( 'title' => 'T', 'featured_image' => 'https://elsewhere.example/a.jpg' ) )->get_error_code() );
		$this->assertSame( 0, (int) ( new \WP_Query( array( 'post_type' => 'page', 'title' => 'T', 'post_status' => 'any' ) ) )->found_posts, 'nothing was created' );
	}

	public function test_a_writer_refusal_is_passed_on(): void {
		$this->expect_theme_notice();
		// Without ACF the writer refuses any field; with it, only one it does not know.
		$code = function_exists( 'acf_save_post' ) ? 'uamswp_validation' : 'uamswp_no_acf';
		$this->assertSame( $code, Content::write( 'page', 0, array( 'title' => 'T', 'fields' => array( 'zz_unknown' => 1 ) ) )->get_error_code() );
		$this->assertSame( $code, Content::write( 'page', 0, array( 'title' => 'T', 'fields' => array( 'zz_unknown' => 1 ), 'sections' => array( array( 'type' => 'prose', 'markdown' => 'x' ) ) ) )->get_error_code(), 'also with content to compile' );
	}

	/* write(): featured image, content, idempotency ------------------------- */

	public function test_a_featured_image_is_set_and_a_blank_one_is_ignored(): void {
		$img = self::factory()->attachment->create_object( array( 'file' => 'a.jpg', 'post_mime_type' => 'image/jpeg' ) );

		$this->assertSame( $img, (int) get_post_thumbnail_id( Content::write( 'page', 0, array( 'title' => 'T', 'featured_image' => $img ) )['post_id'] ) );
		$this->assertSame( 0, (int) get_post_thumbnail_id( Content::write( 'page', 0, array( 'title' => 'T2', 'featured_image' => '' ) )['post_id'] ) );
	}

	public function test_sections_replace_the_content_or_are_appended(): void {
		$this->expect_theme_notice();
		$id = $this->page( array( 'post_content' => '<!-- wp:paragraph --><p>Old</p><!-- /wp:paragraph -->' ) );

		$append = Content::write( 'page', $id, array( 'sections' => array( array( 'type' => 'prose', 'markdown' => 'Added' ) ), 'content_mode' => 'append' ) );
		$content = get_post( $id )->post_content;
		$this->assertStringStartsWith( "<!-- wp:paragraph --><p>Old</p><!-- /wp:paragraph -->\n\n", $content );
		$this->assertStringContainsString( 'Added', $content );
		$this->assertArrayHasKey( 'content', $append, 'a summary of the new content comes back' );

		Content::write( 'page', $id, array( 'sections' => array( array( 'type' => 'prose', 'markdown' => 'Only this' ) ) ) );
		$this->assertStringNotContainsString( 'Old', get_post( $id )->post_content );
		$this->assertStringContainsString( 'Only this', get_post( $id )->post_content );
	}

	public function test_a_dry_run_shows_the_compiled_blocks_and_saves_nothing(): void {
		$this->expect_theme_notice();

		$out = Content::write( 'page', 0, array( 'title' => 'Dry', 'sections' => array( array( 'type' => 'prose', 'markdown' => 'Hello' ) ), 'dry_run' => true ) );

		$this->assertTrue( $out['dry_run'] );
		$this->assertStringContainsString( 'Hello', $out['compiled_blocks'] );
		$this->assertArrayNotHasKey( 'content', $out );
		$this->assertSame( 0, (int) ( new \WP_Query( array( 'post_type' => 'page', 'title' => 'Dry', 'post_status' => 'any' ) ) )->found_posts );
	}

	public function test_sections_that_do_not_compile_are_refused(): void {
		$this->expect_theme_notice();
		$this->assertWPError( Content::write( 'page', 0, array( 'title' => 'T', 'sections' => array( array( 'type' => 'zz-not-a-block' ) ) ) ) );
	}

	public function test_a_repeated_create_with_the_same_token_returns_the_first_post(): void {
		$first = Content::write( 'page', 0, array( 'title' => 'Once', 'client_token' => 'tok-1' ) );
		$this->assertSame( 'tok-1', get_post_meta( $first['post_id'], '_uamswp_mcp_client_token', true ) );

		$again = Content::write( 'page', 0, array( 'title' => 'Once', 'client_token' => 'tok-1' ) );
		$this->assertTrue( $again['idempotent_replay'] );
		$this->assertSame( $first['post_id'], $again['post_id'] );
		$this->assertSame( 1, (int) ( new \WP_Query( array( 'post_type' => 'page', 'title' => 'Once', 'post_status' => 'any' ) ) )->found_posts );

		$this->assertNotSame( $first['post_id'], Content::write( 'page', 0, array( 'title' => 'Once', 'client_token' => 'tok-2' ) )['post_id'], 'another token makes another' );
		$this->assertNotSame( $first['post_id'], Content::write( 'post', 0, array( 'title' => 'Once', 'client_token' => 'tok-1' ) )['post_id'], 'a token is per post type' );
	}

	/* write(): posts --------------------------------------------------------- */

	public function test_a_post_takes_categories_tags_and_an_external_link(): void {
		$news = self::factory()->category->create( array( 'name' => 'News' ) );

		$id = Content::write(
			'post',
			0,
			array(
				'title'         => 'Story',
				'categories'    => array( 'News' ),
				'tags'          => array( '<b>heart</b>', 'care' ),
				'external_link' => 'https://example.org/story?a=1&b=2',
			)
		)['post_id'];

		$this->assertSame( array( $news ), wp_get_post_categories( $id ) );
		$this->assertSame( array( 'care', 'heart' ), wp_get_post_tags( $id, array( 'fields' => 'names', 'orderby' => 'name' ) ) );
		$this->assertSame( 'link', get_post_format( $id ) );
		$this->assertSame( 'https://example.org/story?a=1&b=2', get_post_meta( $id, 'post_custom_link', true ) );

		$unsafe = Content::write( 'post', 0, array( 'title' => 'Unsafe', 'external_link' => 'javascript:alert(1)' ) )['post_id'];
		$this->assertSame( '', get_post_meta( $unsafe, 'post_custom_link', true ), 'not a web address: stored empty' );
	}

	public function test_a_post_without_a_link_keeps_the_standard_format_and_an_unknown_category_is_refused(): void {
		$id = Content::write( 'post', 0, array( 'title' => 'Plain' ) )['post_id'];
		$this->assertFalse( get_post_format( $id ) );
		$this->assertSame( '', get_post_meta( $id, 'post_custom_link', true ) );

		$this->assertSame( 'No category term matches "zz none".', Content::write( 'post', 0, array( 'title' => 'T', 'categories' => array( 'zz none' ) ) )->get_error_message() );
	}

	public function test_categories_tags_and_links_are_ignored_for_pages(): void {
		$id = Content::write( 'page', 0, array( 'title' => 'P', 'categories' => array( 'zz none' ), 'tags' => array( 'x' ), 'external_link' => 'https://example.org' ) )['post_id'];

		$this->assertSame( '', get_post_meta( $id, 'post_custom_link', true ) );
		$this->assertSame( array(), wp_get_post_tags( $id ) );
	}

	/* set_status() ----------------------------------------------------------- */

	public function test_status_changes_and_publishing_needs_confirm(): void {
		$id = $this->page();

		$this->assertSame( 'uamswp_confirm', Content::set_status( array( 'post_id' => $id, 'status' => 'private' ) )->get_error_code() );
		$this->assertSame( array( 'dry_run' => true, 'post_id' => $id, 'from' => 'draft', 'to' => 'publish' ), Content::set_status( array( 'post_id' => $id, 'status' => 'publish', 'confirm' => true, 'dry_run' => true ) ) );
		$this->assertSame( 'draft', get_post_status( $id ) );

		$out = Content::set_status( array( 'post_id' => $id, 'status' => 'publish', 'confirm' => true ) );
		$this->assertSame( array( 'post_id' => $id, 'status' => 'publish', 'permalink' => get_permalink( $id ) ), $out );
		$this->assertSame( 'pending', Content::set_status( array( 'post_id' => $id, 'status' => 'pending' ) )['status'] );

		$when  = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );
		$later = $this->page( array( 'post_date' => $when, 'post_date_gmt' => $when ) ); // A draft keeps a date only with both set.
		$this->assertSame( 'future', Content::set_status( array( 'post_id' => $later, 'status' => 'publish', 'confirm' => true ) )['status'], 'the status WordPress gave it, not the one asked for' );
	}

	public function test_someone_who_cannot_publish_is_told_to_ask_for_review(): void {
		$author = self::factory()->user->create( array( 'role' => 'contributor' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $author ) );

		$out = Content::set_status( array( 'post_id' => $id, 'status' => 'publish', 'confirm' => true ) );
		$this->assertSame( 'uamswp_forbidden', $out->get_error_code() );
		$this->assertSame( 'You cannot publish Posts. Set status to pending for review instead.', $out->get_error_message() );
		$this->assertSame( array( 'status' => 403 ), $out->get_error_data() );
	}

	public function test_a_missing_post_or_a_refused_save_is_reported(): void {
		$this->assertSame( 'No post 999999.', Content::set_status( array( 'post_id' => 999999, 'status' => 'draft' ) )->get_error_message() );

		$id = $this->page();
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertSame( 'empty_content', Content::set_status( array( 'post_id' => $id, 'status' => 'pending' ) )->get_error_code() );
	}

	/* trash-content and media-from-url ---------------------------------------- */

	public function test_trash_needs_confirm_can_dry_run_and_reports_a_refusal(): void {
		$trash = self::tool( 'trash-content' );
		$id    = $this->page();

		$this->assertSame( 'confirm: true is required to trash content.', $trash( array( 'post_id' => $id ) )->get_error_message() );
		$this->assertSame( array( 'dry_run' => true, 'would_trash' => $id ), $trash( array( 'post_id' => (string) $id, 'confirm' => true, 'dry_run' => true ) ) );
		$this->assertSame( 'draft', get_post_status( $id ) );

		$this->assertSame( array( 'post_id' => $id, 'status' => 'trash' ), $trash( array( 'post_id' => $id, 'confirm' => true ) ) );
		$this->assertSame( 'trash', get_post_status( $id ) );

		$other = $this->page();
		add_filter( 'pre_trash_post', '__return_false' );
		$this->assertSame( 'uamswp_trash_failed', $trash( array( 'post_id' => $other, 'confirm' => true ) )->get_error_code() );
	}

	public function test_media_from_url_can_dry_run_and_otherwise_goes_to_the_media_service(): void {
		$media = self::tool( 'media-from-url' );

		$this->assertSame( array( 'dry_run' => true, 'would_download' => 'https://example.org/a.jpg' ), $media( array( 'url' => 'https://example.org/a.jpg', 'dry_run' => true ) ) );
		$this->assertSame( 'uamswp_alt_required', $media( array( 'url' => 'https://example.org/a.jpg' ) )->get_error_code(), 'the real call reached Media::from_url' );
	}
}
