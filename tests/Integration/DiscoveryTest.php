<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Clinical_Types;
use UAMSWP\MCP\Abilities\Discovery;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Abilities\Discovery: the read-only tools an AI client uses to learn the
 * site before it writes (content types, schemas, terms, search, references,
 * modules pages).
 *
 * The schema tests register a post type, a taxonomy and a local ACF field
 * group of their own, removed again after each test.
 *
 * Hand mutations, each applied alone and reverted: 97 of 98 fail at least one
 * test here (October 9, 2026, PHP 8.4, WordPress 7.1.3, ACF PRO). They cover:
 * - list_content_types() listing types without a UI or any one of the nine
 *   internal types, or getting a label, flag, support list, taxonomy list,
 *   capability or tool list wrong;
 * - abilities_for_type() dropping any type's tools, or the knowledge-base
 *   or FAQ branch;
 * - get_schema() accepting an unknown taxonomy or type, defaulting to posts,
 *   showing derived or deprecated fields, or dropping any part of the answer;
 * - describe_conditions() giving field keys instead of names, dropping an
 *   unknown key, changing the default operator, or the AND / OR joins;
 * - post_fields_schema() adding or dropping each optional field;
 * - list_terms() hiding empty terms, ignoring the search, the default of 200
 *   or the cap of 1000, swallowing a query error, or a wrong term part;
 * - search_content() showing drafts to someone who cannot edit the type,
 *   ignoring or not narrowing the asked status, searching when no allowed
 *   status is left, ignoring the parent, or a wrong result part;
 * - resolve_reference() showing every candidate, only published ones or only
 *   editable ones, a hidden resolved post, ignoring the post type, leaving
 *   gaps in the candidate list, or dropping the title or term candidates;
 * - list_modules_pages() skipping drafts, the template, a status or the count.
 *
 * One survives as equivalent: not casting a result's parent to a number.
 * WordPress already casts post_parent when it loads a post.
 *
 * Line 181 (no ACF) is the one line not run, since ACF PRO is loaded here.
 * ACF fills a condition rule's missing field with "", so the "?" fallback in
 * describe_conditions() is never reached through ACF.
 *
 * @see includes/abilities/class-discovery.php
 */
final class DiscoveryTest extends IntegrationTestCase {

	const TYPE = 'zz_disc';
	const TAX  = 'zz_disc_tax';

	/** @var int */
	private $admin;

	public function set_up(): void {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		if ( function_exists( 'acf_remove_local_field_group' ) ) {
			acf_remove_local_field_group( 'group_zz_disc' );
		}
		unregister_taxonomy( self::TAX );
		unregister_post_type( self::TYPE );
		parent::tear_down();
	}

	/** A hierarchical type of its own, with its own capabilities and a taxonomy. */
	private function register_type( array $supports = array( 'title', 'excerpt', 'page-attributes', 'thumbnail' ), bool $hierarchical = true ): void {
		register_post_type(
			self::TYPE,
			array(
				'public'          => true,
				'show_ui'         => true,
				'label'           => 'ZZ things',
				'hierarchical'    => $hierarchical,
				'supports'        => $supports,
				'capability_type' => 'zz_thing',
				'map_meta_cap'    => true,
			)
		);
		register_taxonomy( self::TAX, array( self::TYPE ), array( 'label' => 'ZZ groups', 'hierarchical' => true ) );
	}

	/** ACF fields for the type: a choice, a field shown only for some choices, and one under a deprecated tab. */
	private function register_fields(): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Needs ACF PRO.' );
		}
		acf_add_local_field_group(
			array(
				'key'      => 'group_zz_disc',
				'title'    => 'ZZ discovery',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => self::TYPE ) ) ),
				'fields'   => array(
					array( 'key' => 'field_zzd_kind', 'name' => 'kind', 'label' => 'Kind', 'type' => 'select', 'choices' => array( 'a' => 'A', 'other' => 'Other' ) ),
					array( 'key' => 'field_zzd_flag', 'name' => 'flag', 'label' => 'Flag', 'type' => 'true_false' ),
					array(
						'key'               => 'field_zzd_detail',
						'name'              => 'detail',
						'label'             => 'Detail',
						'type'              => 'text',
						'conditional_logic' => array(
							array(
								array( 'field' => 'field_zzd_kind', 'operator' => '==', 'value' => 'other' ),
								array( 'field' => 'field_zzd_flag', 'operator' => '!=', 'value' => '1' ),
							),
							array(
								array( 'field' => 'field_zzd_gone', 'value' => 'x' ),
								array( 'operator' => '!=empty' ),
							),
						),
					),
					array( 'key' => 'field_zzd_tab', 'name' => '', 'label' => 'Deprecated', 'type' => 'tab' ),
					array( 'key' => 'field_zzd_old', 'name' => 'old_thing', 'label' => 'Old thing', 'type' => 'text' ),
				),
			)
		);
	}

	private function page( string $title, string $status = 'publish', array $extra = array() ): int {
		return self::factory()->post->create( array_merge( array( 'post_type' => 'page', 'post_title' => $title, 'post_status' => $status ), $extra ) );
	}

	/** A user who may edit and publish nothing. */
	private function subscriber(): int {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $id );
		return $id;
	}

	/* list_content_types() ------------------------------------------------- */

	public function test_content_types_describe_each_editable_type_and_skip_internal_ones(): void {
		$this->register_type( array( 'title', 'excerpt' ) );
		$GLOBALS['_wp_post_type_features'][ self::TYPE ]['comments'] = false; // A feature switched off is not listed.
		$editor = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $editor )->add_cap( 'edit_zz_things' );
		wp_set_current_user( $editor );

		$types = Discovery::list_content_types()['post_types'];

		$this->assertSame(
			array(
				'label'        => 'ZZ things',
				'hierarchical' => true,
				'supports'     => array( 'title', 'excerpt' ),
				'taxonomies'   => array( self::TAX ),
				'can_edit'     => true,
				'can_publish'  => false,
				'cap_family'   => 'edit_zz_things',
				'abilities'    => array(),
			),
			$types[ self::TYPE ]
		);
		$this->assertSame( array( 'create-page', 'update-page' ), $types['page']['abilities'] );
		$this->assertSame( array( 'create-post', 'update-post' ), $types['post']['abilities'] );
		foreach ( array( 'attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'wp_global_styles', 'mkb_feedback' ) as $internal ) {
			$this->assertArrayNotHasKey( $internal, $types );
		}
	}

	public function test_internal_types_stay_hidden_even_when_they_have_a_ui(): void {
		global $wp_post_types;
		$internal = array( 'attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'wp_global_styles', 'mkb_feedback' );
		$shown    = array();
		$added    = array();
		foreach ( $internal as $name ) {
			if ( ! post_type_exists( $name ) ) {
				register_post_type( $name, array( 'show_ui' => true ) );
				$added[] = $name;
				continue;
			}
			$shown[ $name ]                   = $wp_post_types[ $name ]->show_ui;
			$wp_post_types[ $name ]->show_ui = true;
		}

		try {
			$types = Discovery::list_content_types()['post_types'];
		} finally {
			foreach ( $shown as $name => $was ) {
				$wp_post_types[ $name ]->show_ui = $was;
			}
			array_map( 'unregister_post_type', $added );
		}

		$this->assertSame( array(), array_values( array_intersect( $internal, array_keys( $types ) ) ) );
		$this->assertArrayHasKey( 'page', $types );
	}

	public function test_a_type_without_a_ui_is_not_listed_and_a_flat_one_says_so(): void {
		register_post_type( 'zz_hidden', array( 'show_ui' => false ) );
		$this->register_type( array( 'title' ), false );
		$author = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$author->add_cap( 'edit_zz_things' );
		$author->add_cap( 'publish_zz_things' );
		wp_set_current_user( $author->ID );

		$types = Discovery::list_content_types()['post_types'];
		unregister_post_type( 'zz_hidden' );

		$this->assertArrayNotHasKey( 'zz_hidden', $types );
		$this->assertFalse( $types[ self::TYPE ]['hierarchical'] );
		$this->assertTrue( $types[ self::TYPE ]['can_edit'] );
		$this->assertTrue( $types[ self::TYPE ]['can_publish'] );
	}

	public function test_each_tool_family_is_named_for_its_type(): void {
		$for = static function ( string $type ): array {
			$m = new \ReflectionMethod( Discovery::class, 'abilities_for_type' );
			$m->setAccessible( true );
			return $m->invoke( null, $type );
		};

		$this->assertSame( array( 'create-provider', 'update-provider' ), $for( 'provider' ) );
		$this->assertSame( array( 'create-location', 'update-location' ), $for( 'location' ) );
		$this->assertSame( array( 'create-expertise', 'update-expertise' ), $for( 'expertise' ) );
		$this->assertSame( array( 'create-condition', 'update-condition' ), $for( 'condition' ) );
		$this->assertSame( array( 'create-treatment', 'update-treatment' ), $for( 'treatment' ) );
		$this->assertSame( array( 'create-clinical-resource', 'update-clinical-resource' ), $for( 'clinical-resource' ) );
		$this->assertSame( array( 'create-person', 'update-person' ), $for( 'uamspeople' ) );
		$this->assertSame( array( 'create-faq' ), $for( 'mkb_faq' ) );
		$this->assertSame( array(), $for( 'zz_nothing' ) );
		if ( class_exists( 'MKB_Options' ) ) {
			$this->assertSame( array( 'create-kb-article', 'update-kb-article' ), $for( (string) \MKB_Options::option( 'article_cpt' ) ) );
		}
	}

	/* get_schema(): taxonomies ---------------------------------------------- */

	public function test_a_taxonomy_schema_names_its_types_and_an_unknown_one_is_refused(): void {
		$this->register_type();

		$out = Discovery::get_schema( array( 'taxonomy' => self::TAX ) );

		$this->assertSame( self::TAX, $out['taxonomy'] );
		$this->assertSame( 'ZZ groups', $out['label'] );
		$this->assertTrue( $out['hierarchical'] );
		$this->assertSame( array( self::TYPE ), $out['post_types'] );
		$this->assertSame( 'object', $out['term_fields']['type'] );

		$missing = Discovery::get_schema( array( 'taxonomy' => 'zz_no_such_tax' ) );
		$this->assertSame( 'uamswp_no_taxonomy', $missing->get_error_code() );
		$this->assertSame( 'Taxonomy zz_no_such_tax is not registered.', $missing->get_error_message() );
	}

	public function test_a_flat_taxonomy_says_so(): void {
		register_taxonomy( self::TAX, array( 'post' ), array( 'label' => 'Flat' ) );

		$this->assertFalse( Discovery::get_schema( array( 'taxonomy' => self::TAX ) )['hierarchical'] );
	}

	/* get_schema(): post types ---------------------------------------------- */

	public function test_a_post_type_schema_lists_fields_conditions_and_hidden_deprecated_ones(): void {
		$this->register_type();
		$this->register_fields();

		$out = Discovery::get_schema( array( 'post_type' => self::TYPE ) );

		$this->assertSame( self::TYPE, $out['post_type'] );
		$this->assertSame( array( 'title', 'slug', 'status', 'excerpt', 'parent', 'menu_order', 'featured_image' ), array_keys( $out['post_fields'] ) );
		$this->assertSame( array( 'kind', 'flag', 'detail' ), array_keys( $out['fields']['properties'] ), 'the deprecated field is hidden' );
		$this->assertSame( array(), $out['derived_readonly'] );
		$this->assertSame( array( 'old_thing' ), $out['deprecated_hidden'] );
		$this->assertSame(
			array( 'detail' => array( 'required_when' => 'kind == other AND flag != 1 OR field_zzd_gone == x AND  !=empty ' ) ),
			$out['conditional_logic'],
			'field names, not keys; an unknown key as is; a missing operator "=="; ACF fills a missing field with ""'
		);
		$this->assertSame( array(), $out['load_bearing_slugs'] );
	}

	public function test_the_schema_defaults_to_pages_and_refuses_an_unknown_type(): void {
		$this->assertSame( 'page', Discovery::get_schema( array() )['post_type'] );

		$missing = Discovery::get_schema( array( 'post_type' => 'zz_no_such_type' ) );
		$this->assertSame( 'uamswp_no_type', $missing->get_error_code() );
		$this->assertSame( 'Post type zz_no_such_type is not registered.', $missing->get_error_message() );
	}

	public function test_a_provider_schema_marks_derived_fields_read_only_and_names_load_bearing_slugs(): void {
		if ( ! post_type_exists( 'provider' ) ) {
			$this->markTestSkipped( 'Needs Find-a-Doc.' );
		}

		$out = Discovery::get_schema( array( 'post_type' => 'provider' ) );

		$this->assertSame( Clinical_Types::rejected_fields( 'provider' ), $out['derived_readonly'] );
		$this->assertContains( 'physician_full_name', $out['derived_readonly'] );
		$this->assertArrayNotHasKey( 'physician_full_name', $out['fields']['properties'] );
		$this->assertArrayHasKey( 'physician_first_name', $out['fields']['properties'] );
		$this->assertSame( Clinical_Types::load_bearing_slugs( 'provider' ), $out['load_bearing_slugs'] );
		$this->assertNotSame( array(), $out['load_bearing_slugs'] );
	}

	/* post_fields_schema() --------------------------------------------------- */

	public function test_post_fields_follow_what_the_type_supports(): void {
		$this->register_type( array( 'title' ), false );

		$this->assertSame(
			array(
				'title'  => array( 'type' => 'string' ),
				'slug'   => array( 'type' => 'string', 'description' => 'Optional; derived from title when omitted.' ),
				'status' => array( 'type' => 'string', 'enum' => array( 'draft', 'pending' ), 'default' => 'draft', 'description' => 'Publishing happens through set-status.' ),
			),
			Discovery::post_fields_schema( self::TYPE )
		);
	}

	public function test_post_fields_add_each_supported_part_on_its_own(): void {
		$this->register_type( array( 'title', 'thumbnail' ), false );
		$this->assertSame(
			array( 'type' => array( 'integer', 'string' ), 'description' => 'Attachment ID or media-library URL.' ),
			Discovery::post_fields_schema( self::TYPE )['featured_image']
		);
		$this->assertSame( array( 'title', 'slug', 'status', 'featured_image' ), array_keys( Discovery::post_fields_schema( self::TYPE ) ) );
		unregister_post_type( self::TYPE );

		$this->register_type( array( 'title', 'page-attributes' ), false );
		$this->assertSame( array( 'title', 'slug', 'status', 'menu_order' ), array_keys( Discovery::post_fields_schema( self::TYPE ) ) );
		$this->assertSame( array( 'type' => 'integer' ), Discovery::post_fields_schema( self::TYPE )['menu_order'] );
		unregister_post_type( self::TYPE );

		$this->register_type( array( 'title', 'excerpt' ), false );
		$this->assertSame( array( 'title', 'slug', 'status', 'excerpt' ), array_keys( Discovery::post_fields_schema( self::TYPE ) ) );
		$this->assertSame( array( 'type' => 'string' ), Discovery::post_fields_schema( self::TYPE )['excerpt'] );
		unregister_post_type( self::TYPE );

		$this->register_type( array( 'title' ), true );
		$this->assertSame( array( 'title', 'slug', 'status', 'parent' ), array_keys( Discovery::post_fields_schema( self::TYPE ) ) );
		$this->assertSame( array( 'type' => array( 'integer', 'string' ), 'description' => 'Parent ID, slug, or title.' ), Discovery::post_fields_schema( self::TYPE )['parent'] );

		$this->assertSame( array( 'title', 'slug', 'status' ), array_keys( Discovery::post_fields_schema( 'zz_no_such_type' ) ), 'an unknown type gets the basics' );
	}

	/* list_terms() ------------------------------------------------------------ */

	public function test_terms_are_listed_with_their_parts_and_searched(): void {
		$this->register_type();
		$parent = self::factory()->term->create( array( 'taxonomy' => self::TAX, 'name' => 'Cardiology', 'slug' => 'cardio' ) );
		$child  = self::factory()->term->create( array( 'taxonomy' => self::TAX, 'name' => 'Heart Rhythm', 'parent' => $parent ) );
		self::factory()->term->create( array( 'taxonomy' => self::TAX, 'name' => 'Dermatology' ) );
		wp_set_object_terms( $this->page_of_type(), array( $child ), self::TAX );

		$all = Discovery::list_terms( array( 'taxonomy' => self::TAX ) );
		$this->assertSame( self::TAX, $all['taxonomy'] );
		$this->assertCount( 3, $all['terms'], 'empty terms too' );
		$this->assertContains( array( 'id' => $child, 'name' => 'Heart Rhythm', 'slug' => 'heart-rhythm', 'parent' => $parent, 'count' => 1 ), $all['terms'] );

		$found = Discovery::list_terms( array( 'taxonomy' => self::TAX, 'search' => 'Derma' ) );
		$this->assertSame( array( 'Dermatology' ), array_column( $found['terms'], 'name' ) );

		$this->assertCount( 2, Discovery::list_terms( array( 'taxonomy' => self::TAX, 'limit' => 2 ) )['terms'] );
	}

	private function page_of_type(): int {
		return self::factory()->post->create( array( 'post_type' => self::TYPE, 'post_status' => 'publish' ) );
	}

	public function test_the_term_limit_defaults_to_200_and_stops_at_1000(): void {
		$this->register_type();
		$asked = array();
		add_action(
			'pre_get_terms',
			static function ( $q ) use ( &$asked ) {
				$asked[] = $q->query_vars['number'];
			}
		);

		Discovery::list_terms( array( 'taxonomy' => self::TAX ) );
		Discovery::list_terms( array( 'taxonomy' => self::TAX, 'limit' => 1000 ) );
		Discovery::list_terms( array( 'taxonomy' => self::TAX, 'limit' => 1001 ) );

		$this->assertSame( array( 200, 1000, 1000 ), $asked );
	}

	public function test_terms_of_an_unknown_taxonomy_are_refused_and_a_query_error_is_passed_on(): void {
		$missing = Discovery::list_terms( array( 'taxonomy' => 'zz_no_such_tax' ) );
		$this->assertSame( 'uamswp_no_taxonomy', $missing->get_error_code() );
		$this->assertSame( 'Taxonomy zz_no_such_tax is not registered on this site.', $missing->get_error_message() );

		$this->register_type();
		add_filter( 'terms_pre_query', static fn () => new \WP_Error( 'zz_broken', 'Broken' ) );
		$this->assertSame( 'zz_broken', Discovery::list_terms( array( 'taxonomy' => self::TAX ) )->get_error_code() );
	}

	/* search_content() -------------------------------------------------------- */

	public function test_search_returns_each_result_in_full(): void {
		update_option( 'timezone_string', 'America/Chicago' ); // So local and UTC times differ.
		$parent = $this->page( 'Clinics' );
		$id     = $this->page( 'Heart clinic', 'publish', array( 'post_parent' => $parent, 'post_name' => 'heart-clinic' ) );
		update_post_meta( $id, '_wp_page_template', 'templates/full.php' );

		$out = Discovery::search_content( array( 'query' => 'Heart clinic' ) )['results'];

		$this->assertCount( 1, $out );
		$this->assertSame(
			array(
				'post_id'  => $id,
				'title'    => 'Heart clinic',
				'slug'     => 'heart-clinic',
				'status'   => 'publish',
				'parent'   => $parent,
				'template' => 'templates/full.php',
				'modified' => get_post( $id )->post_modified_gmt,
				'url'      => get_permalink( $id ),
				'edit_url' => get_edit_post_link( $id, 'raw' ),
			),
			$out[0]
		);
		$this->assertSame( 'default', Discovery::search_content( array( 'query' => 'Clinics' ) )['results'][0]['template'] );
	}

	public function test_search_by_parent_returns_only_its_children(): void {
		$parent = $this->page( 'Parent page' );
		$child  = $this->page( 'Child page', 'publish', array( 'post_parent' => $parent ) );
		$this->page( 'Other page' );

		$this->assertSame( array( $child ), array_column( Discovery::search_content( array( 'parent' => (string) $parent ) )['results'], 'post_id' ) );
	}

	public function test_an_editor_may_ask_for_drafts_only(): void {
		$draft = $this->page( 'Draft page', 'draft' );
		$this->page( 'Live page' );

		$this->assertSame( array( $draft ), array_column( Discovery::search_content( array( 'status' => array( 'draft' ) ) )['results'], 'post_id' ) );
		$this->assertCount( 2, Discovery::search_content( array( 'status' => 'any' ) )['results'] );
	}

	public function test_someone_who_cannot_edit_the_type_sees_only_published_items(): void {
		$this->page( 'Draft page', 'draft' );
		$live = $this->page( 'Live page' );
		$this->subscriber();

		$this->assertSame( array( $live ), array_column( Discovery::search_content( array() )['results'], 'post_id' ) );
		$this->assertSame( array( 'results' => array() ), Discovery::search_content( array( 'status' => array( 'draft' ) ) ), 'asking only for drafts finds nothing, not the published pages' );
	}

	public function test_search_of_an_unknown_type_is_refused(): void {
		$missing = Discovery::search_content( array( 'post_type' => 'zz_no_such_type' ) );

		$this->assertSame( 'uamswp_no_type', $missing->get_error_code() );
		$this->assertSame( 'Post type zz_no_such_type is not registered.', $missing->get_error_message() );
	}

	/* resolve_reference() ---------------------------------------------------- */

	public function test_a_term_reference_resolves_or_lists_its_candidates(): void {
		$this->register_type();
		$one = self::factory()->term->create( array( 'taxonomy' => self::TAX, 'name' => 'Heart care' ) );
		$two = self::factory()->term->create( array( 'taxonomy' => self::TAX, 'name' => 'Heart surgery' ) );

		$this->assertSame( array( 'resolved' => $one ), Discovery::resolve_reference( array( 'taxonomy' => self::TAX, 'reference' => 'Heart care' ) ) );

		$this->assertSame(
			array(
				'resolved'   => null,
				'message'    => '"Heart" matches several ' . self::TAX . ' terms; use the id or slug.',
				'candidates' => array(
					array( 'id' => $one, 'name' => 'Heart care', 'slug' => 'heart-care' ),
					array( 'id' => $two, 'name' => 'Heart surgery', 'slug' => 'heart-surgery' ),
				),
			),
			Discovery::resolve_reference( array( 'taxonomy' => self::TAX, 'reference' => 'Heart' ) )
		);
	}

	public function test_a_post_reference_resolves_with_its_title(): void {
		$id = $this->page( 'Cancer Institute', 'publish', array( 'post_name' => 'cancer-institute' ) );

		$this->assertSame( array( 'resolved' => $id, 'title' => 'Cancer Institute' ), Discovery::resolve_reference( array( 'reference' => 'cancer-institute' ) ) );
		$this->assertSame( $id, Discovery::resolve_reference( array( 'post_type' => 'page', 'reference' => (string) $id ) )['resolved'] );
		$this->assertNull( Discovery::resolve_reference( array( 'post_type' => 'post', 'reference' => 'cancer-institute' ) )['resolved'], 'only the type asked for' );
	}

	public function test_a_post_reference_never_reveals_a_draft_to_someone_who_cannot_edit_it(): void {
		$draft = $this->page( 'Unannounced clinic', 'draft' );
		$live  = $this->page( 'Clinic hours' );
		$this->page( 'Clinic map' );
		$this->subscriber();

		$this->assertSame(
			array( 'resolved' => null, 'message' => 'No post matches that reference.', 'candidates' => array() ),
			Discovery::resolve_reference( array( 'reference' => (string) $draft ) )
		);

		$out = Discovery::resolve_reference( array( 'reference' => 'Clinic' ) );
		$this->assertNull( $out['resolved'] );
		$this->assertSame( '"Clinic" matches several posts; use the id.', $out['message'] );
		$this->assertNotContains( $draft, array_column( $out['candidates'], 'id' ) );
		$this->assertContains( $live, array_column( $out['candidates'], 'id' ) );
		$this->assertSame( range( 0, count( $out['candidates'] ) - 1 ), array_keys( $out['candidates'] ), 'a list, not a map with gaps' );
	}

	public function test_an_editor_sees_draft_candidates(): void {
		$draft = $this->page( 'Unannounced clinic', 'draft' );
		$this->page( 'Clinic hours' );

		$out = Discovery::resolve_reference( array( 'reference' => 'Clinic' ) );

		$this->assertContains( $draft, array_column( $out['candidates'], 'id' ) );
		$this->assertSame( array( 'resolved' => $draft, 'title' => 'Unannounced clinic' ), Discovery::resolve_reference( array( 'reference' => (string) $draft ) ) );
	}

	public function test_no_match_gives_no_candidates(): void {
		$this->assertSame(
			array( 'resolved' => null, 'message' => 'No post matches "zz nothing like it".', 'candidates' => array() ),
			Discovery::resolve_reference( array( 'reference' => 'zz nothing like it' ) )
		);
	}

	/* list_modules_pages() ---------------------------------------------------- */

	public function test_modules_pages_are_listed_in_any_status(): void {
		$live  = $this->page( 'Modules live' );
		$draft = $this->page( 'Modules draft', 'draft' );
		$this->page( 'Plain page' );
		update_post_meta( $live, '_wp_page_template', 'templates/modules.php' );
		update_post_meta( $draft, '_wp_page_template', 'templates/modules.php' );

		$out = Discovery::list_modules_pages();

		$this->assertSame( 2, $out['count'] );
		$by_id = array_column( $out['pages'], null, 'post_id' );
		ksort( $by_id );
		$this->assertSame( array( $live, $draft ), array_keys( $by_id ) );
		$this->assertSame(
			array(
				'post_id'  => $draft,
				'title'    => 'Modules draft',
				'status'   => 'draft',
				'url'      => get_permalink( $draft ),
				'edit_url' => get_edit_post_link( $draft, 'raw' ),
			),
			$by_id[ $draft ]
		);
	}
}
