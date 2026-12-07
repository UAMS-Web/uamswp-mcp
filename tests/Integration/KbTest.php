<?php

namespace UamswpMcp\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use UAMSWP\MCP\Abilities\Kb;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use WP_Error;

/**
 * Abilities\Kb: the MinervaKB tools (articles, topics, FAQs, feedback).
 *
 * Needs MinervaKB in the test site (bin/setup-local-tests.sh links the real
 * site's copy); without it every test here skips. The fallback type and
 * taxonomy names for a site without MinervaKB cannot be reached while it is
 * loaded.
 *
 * Hand mutations, each applied alone and reverted, every one failing at least
 * one test here (October 8, 2026, PHP 8.4, WordPress 7.0.6, MinervaKB 1.6.6.1):
 * - definitions() ignoring a missing article type;
 * - write() skipping the dry-run return, ignoring an unknown topic or
 *   related article, or resolving them after the post write (#54);
 * - search() dropping the topic filter, the draft and pending statuses, or the
 *   text query;
 * - create_topic() ignoring the parent, skipping the dry-run return, or
 *   writing an empty settings option;
 * - create_faq() ignoring a disabled FAQ type or the category;
 * - feedback_summary() reversing the order or including drafts.
 *
 * One more survives as equivalent: passing topics, tags, related articles and
 * restrict_role through to Content::write() instead of stripping them. The
 * writer reads none of them for this post type (it reads tags only for posts),
 * so the article comes out the same.
 *
 * @see includes/abilities/class-kb.php
 */
final class KbTest extends IntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'MKB_Options' ) || ! post_type_exists( 'kb' ) ) {
			$this->markTestSkipped( 'Needs MinervaKB (bin/setup-local-tests.sh links it).' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( 'test_an_unknown_topic_or_related_article_creates_nothing' === $this->getName( false ) ) {
			$this->topic( 'Known topic' );
		}
	}

	/** FAQ answers are compiled, which runs an older UAMS 2020 theme's allowed_block_types hook; see BlockCompilerTest. */
	private function expect_theme_notice(): void {
		if ( has_filter( 'allowed_block_types' ) ) {
			$this->setExpectedDeprecated( 'allowed_block_types' );
		}
	}

	private function article( string $title, string $status = 'publish', array $meta = array() ): int {
		$id = self::factory()->post->create( array( 'post_type' => 'kb', 'post_title' => $title, 'post_status' => $status ) );
		foreach ( $meta as $k => $v ) {
			update_post_meta( $id, $k, $v );
		}

		return $id;
	}

	private function topic( string $name, int $parent = 0 ): int {
		return (int) self::factory()->term->create( array( 'taxonomy' => 'kbtopic', 'name' => $name, 'parent' => $parent ) );
	}

	/** Run $test with $type unregistered, then put it back as it was. */
	private function without_post_type( string $type, callable $test ): void {
		$saved = $GLOBALS['wp_post_types'][ $type ];
		unset( $GLOBALS['wp_post_types'][ $type ] );
		try {
			$test();
		} finally {
			$GLOBALS['wp_post_types'][ $type ] = $saved;
		}
	}

	public function test_names_come_from_minervakb_settings(): void {
		$this->assertSame( array( 'kb', 'kbtopic', 'kbtag' ), array( Kb::article_type(), Kb::topic_tax(), Kb::tag_tax() ) );
	}

	public function test_seven_tools_when_articles_exist_and_none_otherwise(): void {
		$this->assertSame(
			array( 'create-kb-article', 'update-kb-article', 'search-kb', 'list-kb-topics', 'create-kb-topic', 'create-faq', 'kb-feedback-summary' ),
			array_keys( Kb::definitions() )
		);
		$this->without_post_type(
			'kb',
			function (): void {
				$this->assertSame( array(), Kb::definitions() );
			}
		);
	}

	#[DataProvider('permissions')]
	public function test_who_may_use_each_tool( string $tool, string $role, bool $own, bool $allowed ): void {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		$post = $this->article( 'Someone else', 'draft' );
		if ( $own ) {
			wp_update_post( array( 'ID' => $post, 'post_author' => $user ) );
		}
		wp_set_current_user( $user );

		$this->assertSame( $allowed, (bool) Kb::definitions()[ $tool ]['permission']( array( 'post_id' => $post ) ) );
	}

	public static function permissions(): array {
		return array(
			'create: contributor'        => array( 'create-kb-article', 'contributor', false, true ),
			'create: subscriber'         => array( 'create-kb-article', 'subscriber', false, false ),
			'update: own draft'          => array( 'update-kb-article', 'contributor', true, true ),
			"update: someone else's"     => array( 'update-kb-article', 'contributor', false, false ),
			'update: editor, any'        => array( 'update-kb-article', 'editor', false, true ),
			'topic: editor'              => array( 'create-kb-topic', 'editor', false, true ),
			'topic: author'              => array( 'create-kb-topic', 'author', false, false ),
			'faq: contributor'           => array( 'create-faq', 'contributor', false, true ),
			'faq: subscriber'            => array( 'create-faq', 'subscriber', false, false ),
		);
	}

	public function test_update_needs_a_post_id(): void {
		$this->assertFalse( Kb::definitions()['update-kb-article']['permission']( array() ) );
	}

	public function test_faq_tool_is_refused_without_the_faq_type(): void {
		$this->without_post_type(
			'mkb_faq',
			function (): void {
				$this->assertFalse( Kb::definitions()['create-faq']['permission']() );
				$r = Kb::create_faq( array( 'question' => 'Q?', 'answer' => 'A.' ) );
				$this->assertWPError( $r );
				$this->assertSame( 'MinervaKB FAQ is disabled on this site.', $r->get_error_message() );
			}
		);
	}

	public function test_write_creates_an_article_with_topics_tags_related_and_role(): void {
		$parent  = $this->topic( 'Billing' );
		$child   = $this->topic( 'Refunds', $parent );
		$related = $this->article( 'Pay a bill' );

		$out = Kb::write(
			0,
			array(
				'title'            => 'Get a refund',
				'topics'           => array( 'Billing', (string) $child ),
				'tags'             => array( 'money', '<b>refund</b>' ),
				'related_articles' => array( $related ),
				'restrict_role'    => 'Staff Member!',
			)
		);

		$this->assertIsArray( $out );
		$id = $out['post_id'];
		$this->assertSame( 'kb', get_post_type( $id ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 'Get a refund', get_post( $id )->post_title );
		$this->assertEqualsCanonicalizing( array( $parent, $child ), wp_get_object_terms( $id, 'kbtopic', array( 'fields' => 'ids' ) ) );
		$this->assertEqualsCanonicalizing( array( 'money', 'refund' ), wp_get_object_terms( $id, 'kbtag', array( 'fields' => 'names' ) ) );
		$this->assertSame( array( $related ), get_post_meta( $id, '_mkb_related_articles', true ) );
		$this->assertSame( 'staffmember', get_post_meta( $id, '_mkb_restrict_role', true ) );
	}

	public function test_write_changes_only_what_it_is_given(): void {
		$topic = $this->topic( 'Parking' );
		$id    = $this->article( 'Parking', 'draft' );
		wp_set_object_terms( $id, array( $topic ), 'kbtopic' );
		wp_set_object_terms( $id, array( 'old' ), 'kbtag' );
		update_post_meta( $id, '_mkb_related_articles', array( 5 ) );
		update_post_meta( $id, '_mkb_restrict_role', 'editor' );

		Kb::write( $id, array( 'post_id' => $id, 'title' => 'Parking and shuttles' ) );

		$this->assertSame( 'Parking and shuttles', get_post( $id )->post_title );
		$this->assertSame( array( $topic ), wp_get_object_terms( $id, 'kbtopic', array( 'fields' => 'ids' ) ) );
		$this->assertSame( array( 'old' ), wp_get_object_terms( $id, 'kbtag', array( 'fields' => 'names' ) ) );
		$this->assertSame( array( 5 ), get_post_meta( $id, '_mkb_related_articles', true ) );
		$this->assertSame( 'editor', get_post_meta( $id, '_mkb_restrict_role', true ) );
	}

	public function test_write_dry_run_sets_no_terms_or_meta(): void {
		$this->topic( 'Billing' );

		$out = Kb::write( 0, array( 'title' => 'Dry', 'topics' => array( 'Billing' ), 'restrict_role' => 'editor', 'dry_run' => true ) );

		$this->assertTrue( $out['dry_run'] );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'kb', 'title' => 'Dry', 'post_status' => 'any' ) ) );
	}

	/**
	 * An unknown topic or related article is refused before anything is saved (#54).
	 *
	 */
	#[DataProvider('unknown_references')]
	public function test_an_unknown_topic_or_related_article_creates_nothing( array $in, string $code ): void {
		$this->article( 'Known' );
		$before = wp_count_posts( 'kb' );

		$r = Kb::write( 0, array( 'title' => 'New article' ) + $in );

		$this->assertWPError( $r );
		$this->assertSame( $code, $r->get_error_code() );
		$this->assertEquals( $before, wp_count_posts( 'kb' ) );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'kb', 'title' => 'New article', 'post_status' => 'any' ) ) );
	}

	public static function unknown_references(): array {
		return array(
			'topic'                   => array( array( 'topics' => array( 'No such topic' ) ), 'uamswp_ambiguous_term' ),
			'related article'         => array( array( 'related_articles' => array( 999999 ) ), 'uamswp_no_post' ),
			'second of two topics'    => array( array( 'topics' => array( 'Known topic', 'No such topic' ) ), 'uamswp_ambiguous_term' ),
			'related, topics fine'    => array( array( 'topics' => array( 'Known topic' ), 'related_articles' => array( 'Known', 999999 ) ), 'uamswp_no_post' ),
			'in a dry run'            => array( array( 'topics' => array( 'No such topic' ), 'dry_run' => true ), 'uamswp_ambiguous_term' ),
		);
	}

	public function test_an_unknown_topic_leaves_an_update_unapplied(): void {
		$topic = $this->topic( 'Parking' );
		$id    = $this->article( 'Parking', 'draft' );
		wp_set_object_terms( $id, array( $topic ), 'kbtopic' );
		update_post_meta( $id, '_mkb_restrict_role', 'editor' );

		$r = Kb::write( $id, array( 'post_id' => $id, 'title' => 'Parking and shuttles', 'topics' => array( 'No such topic' ), 'restrict_role' => 'author' ) );

		$this->assertWPError( $r );
		$this->assertSame( 'Parking', get_post( $id )->post_title );
		$this->assertSame( array( $topic ), wp_get_object_terms( $id, 'kbtopic', array( 'fields' => 'ids' ) ) );
		$this->assertSame( 'editor', get_post_meta( $id, '_mkb_restrict_role', true ) );
	}

	/*
	 * Through the tool, an update to a published article is held for review
	 * with a dry-run preview. With the topic checked first, the preview fails
	 * and nothing is held, rather than a change that would half apply on
	 * approval.
	 */
	public function test_a_live_update_with_an_unknown_topic_is_refused_not_held(): void {
		wp_get_abilities();
		\UAMSWP\MCP\Services\Review_Queue::install();
		$id   = $this->article( 'Parking' );
		$held = \UAMSWP\MCP\Services\Review_Queue::count( 'held' );

		$r = wp_get_ability( 'uamswp/update-kb-article' )->execute( array( 'post_id' => $id, 'title' => 'Parking and shuttles', 'topics' => array( 'No such topic' ) ) );

		$this->assertWPError( $r );
		$this->assertSame( 'uamswp_ambiguous_term', $r->get_error_code() );
		$this->assertSame( $held, \UAMSWP\MCP\Services\Review_Queue::count( 'held' ) );
		$this->assertSame( 'Parking', get_post( $id )->post_title );
	}

	public function test_write_passes_on_a_writer_error(): void {
		$r = Kb::write( 999999, array( 'title' => 'X' ) );

		$this->assertWPError( $r );
		$this->assertSame( 'No kb with ID 999999.', $r->get_error_message() );
	}

	public function test_search_within_a_topic_covers_published_draft_and_pending(): void {
		$topic   = $this->topic( 'Visitors' );
		$other   = $this->topic( 'Staff' );
		$ids     = array();
		foreach ( array( 'publish', 'draft', 'pending', 'private' ) as $status ) {
			$ids[ $status ] = $this->article( "Visitor parking {$status}", $status );
			wp_set_object_terms( $ids[ $status ], array( $topic ), 'kbtopic' );
		}
		$elsewhere = $this->article( 'Visitor badges' );
		wp_set_object_terms( $elsewhere, array( $other ), 'kbtopic' );

		$out = Kb::search( array( 'topic' => 'Visitors' ) );

		$this->assertEqualsCanonicalizing( array( $ids['publish'], $ids['draft'], $ids['pending'] ), wp_list_pluck( $out['results'], 'post_id' ) );
		$row = wp_list_filter( $out['results'], array( 'post_id' => $ids['publish'] ) );
		$this->assertSame(
			array( 'post_id', 'title', 'status', 'url', 'edit_url' ),
			array_keys( reset( $row ) )
		);
		$this->assertSame( 'publish', reset( $row )['status'] );
	}

	public function test_search_within_a_topic_filters_by_text_and_limit(): void {
		$topic = $this->topic( 'Visitors' );
		foreach ( array( 'Visitor parking', 'Visitor wifi', 'Visitor meals' ) as $title ) {
			wp_set_object_terms( $this->article( $title ), array( $topic ), 'kbtopic' );
		}

		$this->assertSame( array( 'Visitor wifi' ), wp_list_pluck( Kb::search( array( 'topic' => $topic, 'query' => 'wifi' ) )['results'], 'title' ) );
		$this->assertCount( 3, Kb::search( array( 'topic' => $topic, 'query' => '   ' ) )['results'] );
		$this->assertCount( 2, Kb::search( array( 'topic' => $topic, 'limit' => 2 ) )['results'] );
	}

	public function test_search_with_an_unknown_topic_is_an_error(): void {
		$this->assertWPError( Kb::search( array( 'topic' => 'No such topic' ) ) );
	}

	public function test_search_without_a_topic_searches_articles_only(): void {
		$kb   = $this->article( 'Zanzibar clinic hours' );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Zanzibar clinic page', 'post_status' => 'publish' ) );

		$ids = wp_list_pluck( Kb::search( array( 'query' => 'Zanzibar' ) )['results'], 'post_id' );

		$this->assertContains( $kb, $ids );
		$this->assertNotContains( $page, $ids );
	}

	public function test_create_topic_with_settings(): void {
		$parent = $this->topic( 'Patients' );
		$image  = self::factory()->attachment->create_object( 'icon.png', 0, array( 'post_mime_type' => 'image/png' ) );

		$out = Kb::create_topic(
			array(
				'name'        => 'Bills <b>and</b> payments',
				'slug'        => 'Bills & Payments',
				'description' => "Line one\nLine <i>two</i>",
				'parent'      => 'Patients',
				'icon'        => 'fa-credit-card',
				'color'       => '#9D2235',
				'image'       => $image,
			)
		);

		$term = get_term( $out['term_id'], 'kbtopic' );
		$this->assertSame( array( 'term_id', 'name', 'slug', 'url' ), array_keys( $out ) );
		$this->assertSame( 'Bills and payments', $out['name'] );
		$this->assertSame( 'bills-payments', $out['slug'] );
		$this->assertSame( get_term_link( $term ), $out['url'] );
		$this->assertSame( $parent, $term->parent );
		$this->assertSame( "Line one\nLine two", $term->description );
		$this->assertSame(
			array( 'topic_icon' => 'fa-credit-card', 'topic_color' => '#9D2235', 'topic_image' => wp_get_attachment_url( $image ) ),
			get_option( 'taxonomy_kbtopic_' . $out['term_id'] )
		);
	}

	public function test_create_topic_without_settings_stores_no_option_and_skips_bad_ones(): void {
		$plain = Kb::create_topic( array( 'name' => 'Plain' ) );
		$bad   = Kb::create_topic( array( 'name' => 'Bad', 'color' => 'red', 'image' => 999999 ) );

		$this->assertFalse( get_option( 'taxonomy_kbtopic_' . $plain['term_id'] ) );
		$this->assertSame( 0, get_term( $plain['term_id'], 'kbtopic' )->parent );
		$this->assertSame( array( 'topic_color' => '' ), get_option( 'taxonomy_kbtopic_' . $bad['term_id'] ) );
	}

	public function test_create_topic_dry_run_and_refusals(): void {
		$parent = $this->topic( 'Patients' );
		$this->topic( 'Taken' );

		$this->assertSame(
			array( 'dry_run' => true, 'would_create' => array( 'name' => 'New', 'taxonomy' => 'kbtopic', 'description' => '', 'slug' => 'new-one', 'parent' => $parent ) ),
			Kb::create_topic( array( 'name' => 'New', 'slug' => 'New One', 'parent' => $parent, 'dry_run' => true ) )
		);
		$this->assertFalse( get_term_by( 'name', 'New', 'kbtopic' ) );
		$this->assertWPError( Kb::create_topic( array( 'name' => 'Orphan', 'parent' => 'No such parent' ) ) );
		$this->assertFalse( get_term_by( 'name', 'Orphan', 'kbtopic' ) );
		$this->assertWPError( Kb::create_topic( array( 'name' => 'Taken' ) ) );
	}

	public function test_create_faq_as_a_draft_in_its_category(): void {
		$this->expect_theme_notice();
		$cat = (int) self::factory()->term->create( array( 'taxonomy' => 'mkb_faq_category', 'name' => 'Visiting' ) );

		$out = Kb::create_faq( array( 'question' => 'Can I <b>park</b>?', 'answer' => 'Yes, in **Lot 3**.', 'category' => 'Visiting' ) );

		$this->assertSame( 'mkb_faq', get_post_type( $out['post_id'] ) );
		$this->assertSame( 'draft', get_post_status( $out['post_id'] ) );
		$this->assertSame( 'Can I park?', get_post( $out['post_id'] )->post_title );
		$this->assertStringContainsString( '<strong>Lot 3</strong>', get_post( $out['post_id'] )->post_content );
		$this->assertSame( array( $cat ), wp_get_object_terms( $out['post_id'], 'mkb_faq_category', array( 'fields' => 'ids' ) ) );
	}

	public function test_create_faq_skips_an_unknown_category_and_can_dry_run(): void {
		$this->expect_theme_notice();
		$out = Kb::create_faq( array( 'question' => 'Q?', 'answer' => 'A.', 'category' => 'No such category' ) );
		$dry = Kb::create_faq( array( 'question' => 'Dry?', 'answer' => 'A.', 'dry_run' => true ) );

		$this->assertSame( array(), wp_get_object_terms( $out['post_id'], 'mkb_faq_category', array( 'fields' => 'ids' ) ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( 'Dry?', $dry['would_create']['title'] );
		$this->assertStringContainsString( 'A.', $dry['would_create']['content'] );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'mkb_faq', 'title' => 'Dry?', 'post_status' => 'any' ) ) );
	}

	public function test_create_faq_returns_a_save_error(): void {
		$this->expect_theme_notice();
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		try {
			$r = Kb::create_faq( array( 'question' => 'Q?', 'answer' => 'A.', 'category' => 'Anything' ) );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		}

		$this->assertWPError( $r );
		$this->assertSame( 'empty_content', $r->get_error_code() );
	}

	public function test_create_faq_returns_a_compile_error_and_saves_nothing(): void {
		$this->expect_theme_notice();
		$only_headings = static fn () => array( 'core/heading' );
		$old_hook = has_filter( 'allowed_block_types' ); // Read before this test adds its own filter.
		add_filter( 'allowed_block_types_all', $only_headings, 999 ); // After the UAMS 2020 theme's list at 100 and 110.
		if ( $old_hook ) {
			add_filter( 'allowed_block_types', $only_headings, 99 ); // An older theme answers on the old hook, after the new one.
		}

		$r = Kb::create_faq( array( 'question' => 'Blocked?', 'answer' => 'A paragraph.', 'category' => 'Anything' ) );

		$this->assertWPError( $r );
		$this->assertSame( 'uamswp_compile', $r->get_error_code() );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'mkb_faq', 'title' => 'Blocked?', 'post_status' => 'any' ) ) );
	}

	public function test_feedback_summary_puts_the_least_liked_first(): void {
		$loved = $this->article( 'Loved', 'publish', array( '_mkb_views' => '90', '_mkb_likes' => '9', '_mkb_dislikes' => '1' ) );
		$hated = $this->article( 'Hated', 'publish', array( '_mkb_views' => '40', '_mkb_likes' => '1', '_mkb_dislikes' => '7' ) );
		$plain = $this->article( 'Plain' );
		$this->article( 'Draft', 'draft', array( '_mkb_dislikes' => '50' ) );

		$out = Kb::feedback_summary( array() );

		$this->assertSame( array( $hated, $plain, $loved ), wp_list_pluck( $out['articles'], 'post_id' ) );
		$first = $out['articles'][0];
		$this->assertSame( array( 'post_id', 'title', 'views', 'likes', 'dislikes', 'modified', 'url' ), array_keys( $first ) );
		$this->assertSame( array( 40, 1, 7 ), array( $first['views'], $first['likes'], $first['dislikes'] ) );
		$this->assertSame( array( 0, 0, 0 ), array( $out['articles'][1]['views'], $out['articles'][1]['likes'], $out['articles'][1]['dislikes'] ) );
		$this->assertCount( 2, Kb::feedback_summary( array( 'limit' => 2 ) )['articles'] );
	}

	public function test_topics_are_listed_through_discovery(): void {
		$parent = $this->topic( 'Patients' );
		$child  = $this->topic( 'Bills', $parent );

		$out = Kb::definitions()['list-kb-topics']['execute']();

		$this->assertSame( 'kbtopic', $out['taxonomy'] );
		$this->assertContains( $parent, wp_list_pluck( $out['terms'], 'id' ) );
		$this->assertSame( array( 'id' => $child, 'name' => 'Bills', 'slug' => 'bills', 'parent' => $parent, 'count' => 0 ), wp_list_filter( $out['terms'], array( 'id' => $child ) ) ? array_values( wp_list_filter( $out['terms'], array( 'id' => $child ) ) )[0] : null );
	}
}
