<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Abilities\People;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * The People tools against the real People Showcase (2.2.6.4, as on the
 * sites): create-person and update-person through People::write(),
 * list-people-groups, reorder-people, and what each tool's schema and
 * permission check say.
 *
 * People Showcase saves through its own save_post_uamspeople hooks.
 * uamspeople_save_info() writes every field from $_POST when $_POST is not
 * empty, so write() empties $_POST and detaches that handler while it saves,
 * then writes the fields itself. uamspeople_lastname_custom_field() still
 * runs and derives the "Last, First" sort key from the title.
 *
 * PeopleSchemaTest (Unit) covers fields() and taxonomies() with a mutation
 * run.
 *
 * Hand mutations, each applied alone and reverted (October 8, 2026, PHP 8.4,
 * WordPress 7.0.6, People Showcase 2.2.6.4): 36, of which 35 fail at least one
 * test here, covering every check in definitions(), the five tools and
 * write(). One survives as equivalent: write() not detaching
 * uamspeople_save_info(). With $_POST emptied, that handler writes nothing
 * anyway; detaching it is a second guard in case a later People Showcase
 * reads the fields some other way.
 *
 * The page-template guard (October 9): People Showcase 2.2.6.4 blanks an
 * entry's page template on every save made without its edit form; its main
 * branch does not. Four hand mutations of the guard, each caught: no restore,
 * never read, a restore when the entry had no template (caught by the test
 * that removes the 2.2.6.4 handler, as main behaves), and a second row.
 *
 * @see includes/abilities/class-people.php
 */
final class PeopleTest extends IntegrationTestCase {

	/** @var int */
	private $admin;

	public function set_up(): void {
		parent::set_up();
		if ( ! post_type_exists( People::TYPE ) || ! function_exists( 'uamspeople_save_info' ) ) {
			$this->markTestSkipped( 'Needs UAMSWP People Showcase.' );
		}
		wp_get_abilities();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	private function person( array $args = array() ): int {
		return self::factory()->post->create( array_merge( array( 'post_type' => People::TYPE, 'post_status' => 'draft', 'post_title' => 'Ann Smith' ), $args ) );
	}

	private function term( string $name ): int {
		return (int) self::factory()->term->create( array( 'taxonomy' => 'uamspeople-categories', 'name' => $name ) );
	}

	/* The tools ---------------------------------------------------------- */

	public function test_the_tools_describe_this_sites_fields_and_groups(): void {
		$create = wp_get_ability( 'uamswp/create-person' );
		$this->assertNotNull( $create );
		$schema = $create->get_input_schema()['properties'];

		$fields = $schema['fields']['properties'];
		$this->assertSame( array_keys( People::fields() ), array_keys( $fields ) );
		$labels = People::fields();
		$this->assertSame( array( 'type' => 'string', 'description' => $labels['freehtml']['label'] . ' (wysiwyg)' ), $fields['freehtml'] );
		$this->assertSame( array( 'type' => 'string', 'description' => $labels['position']['label'] . ' (text)' ), $fields['position'] );
		$this->assertFalse( $schema['fields']['additionalProperties'] );

		$groups = $schema['groups']['properties'];
		$this->assertSame( array_keys( People::taxonomies() ), array_keys( $groups ) );
		$this->assertSame( array( 'type' => 'array', 'items' => array( 'type' => array( 'string', 'integer' ) ), 'description' => People::taxonomies()['uamspeople-categories']['label'] . ' terms (names, slugs, or IDs)' ), $groups['uamspeople-categories'] );
		$this->assertSame( array( 'name' ), $create->get_input_schema()['required'] );

		$update = wp_get_ability( 'uamswp/update-person' )->get_input_schema();
		$this->assertSame( array( 'type' => 'integer' ), $update['properties']['post_id'] );
		$this->assertSame( array( 'post_id' ), $update['required'] );
		foreach ( array( 'uamswp/search-people', 'uamswp/list-people-groups', 'uamswp/reorder-people' ) as $name ) {
			$this->assertNotNull( wp_get_ability( $name ), $name );
		}
	}

	public function test_without_people_showcase_there_are_no_people_tools(): void {
		global $wp_post_types;
		$saved = $wp_post_types[ People::TYPE ];
		unset( $wp_post_types[ People::TYPE ] );
		try {
			$this->assertSame( array(), People::definitions() );
		} finally {
			$wp_post_types[ People::TYPE ] = $saved;
		}
	}

	public function test_who_may_use_each_tool(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_option( \UAMSWP\MCP\Plugin::OPTION, array_merge( \UAMSWP\MCP\Plugin::default_settings(), array( 'allowed_users' => array( $author, $editor ) ) ) );
		$theirs = $this->person( array( 'post_author' => $editor ) );
		$defs   = People::definitions();

		wp_set_current_user( $author );
		$this->assertTrue( $defs['create-person']['permission']( array() ), 'an author may create' );
		$this->assertFalse( $defs['update-person']['permission']( array( 'post_id' => $theirs ) ), 'not someone else\'s entry' );
		$this->assertFalse( $defs['update-person']['permission']( array() ), 'no post_id' );
		$this->assertFalse( $defs['reorder-people']['permission']( array() ), 'reordering moves everyone\'s entries' );

		wp_set_current_user( $editor );
		$this->assertTrue( $defs['update-person']['permission']( array( 'post_id' => $theirs ) ) );
		$this->assertTrue( $defs['reorder-people']['permission']( array() ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $defs['create-person']['permission']( array() ) );
		delete_option( \UAMSWP\MCP\Plugin::OPTION );
	}

	public function test_list_people_groups_gives_each_taxonomy_its_terms_and_the_fields(): void {
		$a = $this->term( 'Cardiology' );
		$b = $this->term( 'Neurology' );

		$out = wp_get_ability( 'uamswp/list-people-groups' )->execute( array() ); // An MCP client sends an empty object.

		$this->assertIsArray( $out, is_wp_error( $out ) ? $out->get_error_code() . ': ' . $out->get_error_message() : '' );
		$this->assertSame( array( 'taxonomies', 'fields' ), array_keys( $out ) );
		$this->assertSame( People::fields(), $out['fields'] );
		$cats = $out['taxonomies']['uamspeople-categories'];
		$this->assertSame( People::taxonomies()['uamspeople-categories']['label'], $cats['label'] );
		$this->assertEqualsCanonicalizing( array( $a, $b ), array_map( 'intval', array_column( $cats['terms'], 'id' ) ) );
	}

	public function test_reorder_sets_display_order_for_people_only(): void {
		$first  = $this->person( array( 'menu_order' => 9 ) );
		$second = $this->person( array( 'menu_order' => 9 ) );
		$page   = self::factory()->post->create( array( 'post_type' => 'page', 'menu_order' => 9 ) );
		$reorder = People::definitions()['reorder-people']['execute'];

		$dry = $reorder( array( 'ordered_ids' => array( $second, $first ), 'dry_run' => true ) );
		$this->assertSame( array( 'dry_run' => true, 'order' => array( $second, $first ) ), $dry );
		$this->assertSame( 9, get_post( $second )->menu_order, 'a dry run changes nothing' );

		$out = $reorder( array( 'ordered_ids' => array( $second, $page, (string) $first ) ) );

		$this->assertSame( array( 'order' => array( $second, $page, (string) $first ) ), $out );
		$this->assertSame( 0, get_post( $second )->menu_order );
		$this->assertSame( 2, get_post( $first )->menu_order, 'its place in the list, counting the page' );
		$this->assertSame( 9, get_post( $page )->menu_order, 'not a person: left alone' );
	}

	/* write(): refusals -------------------------------------------------- */

	public function test_every_unknown_field_group_and_term_is_reported_together(): void {
		$out = People::write(
			0,
			array(
				'name'   => 'Ann Smith',
				'fields' => array( 'position' => 'Nurse', 'shoe_size' => '9' ),
				'groups' => array( 'not-a-group' => array( 'x' ), 'uamspeople-categories' => array( 'No Such Department' ) ),
			)
		);

		$this->assertWPError( $out );
		$this->assertSame( 'uamswp_validation', $out->get_error_code() );
		$errors = $out->get_error_data()['errors'];
		$this->assertSame( array( 'fields.shoe_size', 'groups.not-a-group', 'groups.uamspeople-categories' ), array_column( $errors, 'field' ) );
		$this->assertSame( 'Unknown field. Known: ' . implode( ', ', array_keys( People::fields() ) ), $errors[0]['message'] );
		$this->assertSame( 'Taxonomy not enabled on this site.', $errors[1]['message'] );
		$this->assertArrayHasKey( 'candidates', $errors[2] );
		$this->assertSame( 0, (int) wp_count_posts( People::TYPE )->draft, 'nothing saved' );
	}

	public function test_one_bad_term_stops_that_group_at_the_first_error(): void {
		$this->term( 'Cardiology' );

		$out = People::write( 0, array( 'name' => 'Ann Smith', 'groups' => array( 'uamspeople-categories' => array( 'Nope', 'Also Nope' ) ) ) );

		$this->assertCount( 1, $out->get_error_data()['errors'], 'one error per group' );
	}

	public function test_an_unknown_featured_image_is_refused(): void {
		$out = People::write( 0, array( 'name' => 'Ann Smith', 'featured_image' => 999999 ) );

		$this->assertWPError( $out );
		$this->assertSame( 'uamswp_no_attachment', $out->get_error_code() );
	}

	public function test_a_bio_the_site_does_not_allow_is_refused_and_nothing_saved(): void {
		// The UAMS 2020 theme answers on the older allowed_block_types hook, which WordPress applies
		// after allowed_block_types_all, so the rule goes there, after the theme's.
		$this->setExpectedDeprecated( 'allowed_block_types' );
		$only_images = static function () {
			return array( 'core/image' );
		};
		add_filter( 'allowed_block_types', $only_images, 99 );

		$out = People::write( 0, array( 'name' => 'Ann Smith', 'bio_markdown' => 'A paragraph.' ) );

		remove_filter( 'allowed_block_types', $only_images, 99 );
		$this->assertWPError( $out );
		$this->assertSame( 'uamswp_compile', $out->get_error_code() );
		$this->assertSame( 0, (int) wp_count_posts( People::TYPE )->draft );
	}

	public function test_an_update_to_a_missing_entry_is_refused(): void {
		$out = People::write( 999999, array( 'name' => 'Nobody' ) );

		$this->assertWPError( $out );
	}

	/* write(): saving ---------------------------------------------------- */

	public function test_a_dry_run_shows_what_would_be_saved_and_saves_nothing(): void {
		$cat = $this->term( 'Cardiology' );

		$out = People::write( 0, array( 'name' => 'Ann <b>Smith</b>', 'fields' => array( 'position' => 'Nurse' ), 'groups' => array( 'uamspeople-categories' => array( 'Cardiology' ) ), 'menu_order' => '3', 'dry_run' => true ) );

		$this->assertSame(
			array(
				'dry_run' => true,
				'post'    => array( 'post_type' => People::TYPE, 'post_title' => 'Ann Smith', 'menu_order' => 3 ),
				'meta'    => array( '_psposition' => 'Nurse' ),
				'terms'   => array( 'uamspeople-categories' => array( $cat ) ),
			),
			$out
		);
		$this->assertSame( 0, (int) wp_count_posts( People::TYPE )->draft );
	}

	public function test_create_saves_a_draft_with_its_fields_groups_bio_image_and_sort_keys(): void {
		if ( has_filter( 'allowed_block_types' ) ) {
			$this->setExpectedDeprecated( 'allowed_block_types' ); // UAMS 2020 theme, when the bio is compiled; see BlockCompilerTest.
		}
		$cat   = $this->term( 'Cardiology' );
		$image = self::factory()->attachment->create_object( 'ann.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );

		$out = People::write(
			0,
			array(
				'name'           => 'Ann Smith',
				'bio_markdown'   => 'Ann leads the **heart** team.',
				'fields'         => array( 'position' => '<i>Nurse</i> Manager', 'freehtml' => '<p>Hi <script>x()</script><strong>there</strong></p>' ),
				'groups'         => array( 'uamspeople-categories' => array( 'cardiology' ) ),
				'featured_image' => $image,
				'menu_order'     => 4,
				'client_token'   => 'tok-1',
			)
		);

		$this->assertIsArray( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		$id = $out['post_id'];
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 'Ann Smith', get_the_title( $id ) );
		$this->assertStringContainsString( '<strong>heart</strong>', get_post( $id )->post_content );
		$this->assertSame( 4, get_post( $id )->menu_order );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $id ) );
		$this->assertSame( 'Nurse Manager', get_post_meta( $id, '_psposition', true ), 'text fields lose tags' );
		$this->assertSame( '<p>Hi x()<strong>there</strong></p>', get_post_meta( $id, '_psfreehtml', true ), 'a wysiwyg field keeps safe HTML' );
		$this->assertSame( array( $cat ), wp_get_object_terms( $id, 'uamspeople-categories', array( 'fields' => 'ids' ) ) );
		$this->assertSame( 'Ann Smith', get_post_meta( $id, '_pssorttext', true ), 'the sort text defaults to the name' );
		$this->assertSame( 'tok-1', get_post_meta( $id, '_uamswp_mcp_client_token', true ) );
		$this->assertSame( 'Smith, Ann ', $out['sort_key'], 'People Showcase\'s own "Last, First" key' );
		$this->assertSame( 'Nurse Manager', $out['people']['position'] );
		$this->assertSame( array_keys( People::fields() ), array_keys( $out['people'] ) );
	}

	public function test_a_given_sort_text_is_kept_and_an_update_does_not_reset_it(): void {
		$out = People::write( 0, array( 'name' => 'Ann Smith', 'fields' => array( 'sorttext' => 'Aardvark' ) ) );
		$id  = $out['post_id'];
		$this->assertSame( 'Aardvark', get_post_meta( $id, '_pssorttext', true ) );

		People::write( $id, array( 'name' => 'Ann Jones' ) );

		$this->assertSame( 'Aardvark', get_post_meta( $id, '_pssorttext', true ) );
	}

	public function test_an_update_changes_only_what_it_names(): void {
		$id = People::write( 0, array( 'name' => 'Ann Smith', 'fields' => array( 'position' => 'Nurse', 'email' => 'ann@example.test' ), 'menu_order' => 2 ) )['post_id'];

		$out = People::write( $id, array( 'fields' => array( 'position' => 'Nurse Manager' ) ) );

		$this->assertSame( $id, $out['post_id'] );
		$this->assertSame( 'Ann Smith', get_the_title( $id ), 'no name given: unchanged' );
		$this->assertSame( 'Nurse Manager', get_post_meta( $id, '_psposition', true ) );
		$this->assertSame( 'ann@example.test', get_post_meta( $id, '_psemail', true ) );
		$this->assertSame( 2, get_post( $id )->menu_order );
		$this->assertSame( 'draft', get_post_status( $id ), 'an update does not publish' );
		$this->assertSame( '', get_post_meta( $id, '_uamswp_mcp_client_token', true ) );
	}

	public function test_an_update_keeps_the_entrys_page_template(): void {
		$id = People::write( 0, array( 'name' => 'Ann Smith' ) )['post_id'];
		update_post_meta( $id, People::TEMPLATE_META, 'single-template-b.php' );

		People::write( $id, array( 'fields' => array( 'position' => 'Nurse' ) ) );

		// People Showcase 2.2.6.4 blanks it on every save made without its edit form.
		$this->assertSame( 'single-template-b.php', get_post_meta( $id, People::TEMPLATE_META, true ) );
		$this->assertCount( 1, get_post_meta( $id, People::TEMPLATE_META ), 'one row, not a second one' );
	}

	public function test_an_entry_without_a_page_template_does_not_get_one(): void {
		// As People Showcase's main branch (on uamshealth.dev) does: its handler writes the template
		// only when the edit form sent one. Without its 2.2.6.4 handler, nothing else writes it.
		remove_action( 'save_post_uamspeople', 'uamspeople_metabox_save' );
		$id = People::write( 0, array( 'name' => 'Ann Smith' ) )['post_id'];

		People::write( $id, array( 'fields' => array( 'position' => 'Nurse' ) ) );

		$this->assertFalse( metadata_exists( 'post', $id, People::TEMPLATE_META ) );
	}

	public function test_a_dry_run_or_a_refused_update_leaves_the_page_template_alone(): void {
		$id = People::write( 0, array( 'name' => 'Ann Smith' ) )['post_id'];
		update_post_meta( $id, People::TEMPLATE_META, 'single-template-b.php' );

		People::write( $id, array( 'name' => 'Ann B Smith', 'dry_run' => true ) );
		People::write( $id, array( 'fields' => array( 'shoe_size' => '9' ) ) );

		$this->assertSame( 'single-template-b.php', get_post_meta( $id, People::TEMPLATE_META, true ) );
	}

	public function test_form_data_in_the_request_never_reaches_the_entry(): void {
		global $post;
		$id   = People::write( 0, array( 'name' => 'Ann Smith', 'fields' => array( 'position' => 'Nurse' ) ) )['post_id'];
		$post = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		// uamspeople_metabox_save() also reads the request: its nonce check never fails (it compares
		// the strings 'true' and 'false'), so it writes _uamspeople_page_template from $_POST on every save.
		$form = array( '_psposition' => 'From the form', '_psemail' => 'form@example.test', '_uamspeople_page_template' => 'from-the-form.php' );
		// No template stored yet, so the page-template guard has nothing to put back and cannot hide a leak.
		delete_post_meta( $id, People::TEMPLATE_META );
		$_POST = $form; // phpcs:ignore WordPress.Security.NonceVerification

		People::write( $id, array( 'name' => 'Ann B Smith' ) );

		$this->assertSame( 'Nurse', get_post_meta( $id, '_psposition', true ) );
		$this->assertSame( '', get_post_meta( $id, '_psemail', true ) );
		$this->assertNotSame( 'from-the-form.php', get_post_meta( $id, '_uamspeople_page_template', true ), 'the request was empty while People Showcase\'s handlers ran' );
		$this->assertSame( $form, $_POST, 'the request is put back' ); // phpcs:ignore WordPress.Security.NonceVerification
		$this->assertSame( 10, has_action( 'save_post_uamspeople', 'uamspeople_save_info' ), 'People Showcase\'s handler is put back' );
		$_POST = array();
	}

	public function test_the_handler_is_put_back_even_when_saving_fails(): void {
		$_POST = array( 'x' => 'y' ); // phpcs:ignore WordPress.Security.NonceVerification

		$this->assertWPError( People::write( 999999, array( 'name' => 'Nobody' ) ) );

		$this->assertSame( array( 'x' => 'y' ), $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
		$this->assertSame( 10, has_action( 'save_post_uamspeople', 'uamspeople_save_info' ) );
		$_POST = array();
	}
}
