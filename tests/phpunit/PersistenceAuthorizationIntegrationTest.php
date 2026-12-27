<?php
/**
 * Persistence-only action authorization integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Register_User_Action;
use PressWOW\Forms\Services\Actions\Role_Authorization;

final class PersistenceAuthorizationIntegrationTest extends WP_UnitTestCase {
	private const EMBED_ID = '80000000-0000-4000-8000-000000000001';

	private const ACTION_ID = 'be7dc5f0-a715-4ec8-a4a8-6e81f52d1b04';

	private int $editor_id;
	private int $form_id;

	public function set_up(): void {
		parent::set_up();

		Form_Post_Type::register_post_type();
		$this->editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->form_id   = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->',
			)
		);
		wp_set_current_user( $this->editor_id );
	}

	public function tear_down(): void {
		remove_role( 'fixture_high' );
		parent::tear_down();
	}

	public function test_role_choices_use_capability_subsets_and_include_individual_caps(): void {
		add_role(
			'fixture_high',
			'Fixture high',
			array(
				'read'           => true,
				'manage_options' => true,
			)
		);
		$authorization = new Role_Authorization();

		$this->assertTrue( $authorization->is_authorized( 'subscriber' ) );
		$this->assertTrue( $authorization->is_authorized( 'editor' ) );
		$this->assertFalse( $authorization->is_authorized( 'administrator' ) );
		$this->assertFalse( $authorization->is_authorized( 'fixture_high' ) );

		$user = get_user_by( 'id', $this->editor_id );
		$this->assertInstanceOf( WP_User::class, $user );
		$user->add_cap( 'manage_options' );
		wp_set_current_user( 0 );
		wp_set_current_user( $this->editor_id );
		$this->assertTrue( $authorization->is_authorized( 'fixture_high' ) );

		$choices = array_column( $authorization->choices(), null, 'value' );
		$this->assertFalse( $choices['fixture_high']['disabled'] );
		$this->assertSame( 'Fixture high', $choices['fixture_high']['label'] );
	}

	public function test_resolver_rejects_forged_role_and_preserves_only_unchanged_role_by_id(): void {
		$resolver = $this->resolver();
		$prior    = array( $this->action( 'administrator', self::ACTION_ID, false ) );

		$this->assertFalse(
			$resolver->is_persistence_authorized(
				array( $this->action( 'administrator', '2a53db2c-4b87-4328-b1f4-edf2f8759411', false ) ),
				$prior
			),
			'A copied or newly forged protected role must not inherit another action\'s authority.'
		);
		$this->assertFalse(
			$resolver->is_persistence_authorized(
				array( $this->action( 'administrator', self::ACTION_ID, false ) ),
				array( $this->action( 'subscriber', self::ACTION_ID, false ) )
			)
		);
		$this->assertTrue(
			$resolver->is_persistence_authorized(
				array( $this->action( 'administrator', self::ACTION_ID, true ) ),
				$prior
			),
			'An unrelated setting may change while the same protected role and stable ID remain.'
		);
		$this->assertTrue(
			$resolver->is_persistence_authorized(
				array( $this->action( 'subscriber', '53e19c40-0d82-4206-b4bb-d15c8ce13040', false ) ),
				array()
			)
		);
	}

	public function test_resolver_rejects_duplicate_proposed_action_identity_even_for_exact_copies(): void {
		$resolver = $this->resolver();
		$prior    = array( $this->action( 'administrator', self::ACTION_ID, false ) );
		$exact    = $this->action( 'administrator', self::ACTION_ID, false );
		$altered  = $this->action( 'administrator', self::ACTION_ID, true );
		$ordinary = $this->action( 'subscriber', self::ACTION_ID, false );

		$this->assertFalse(
			$resolver->is_persistence_authorized( array( $exact, $exact ), $prior ),
			'One prior protected identity must not authorize two exact proposed copies.'
		);
		$this->assertFalse(
			$resolver->is_persistence_authorized( array( $exact, $altered ), $prior ),
			'Changing another setting must not let a duplicate inherit preservation authorization.'
		);
		$this->assertFalse(
			$resolver->is_persistence_authorized( array( $ordinary, $ordinary ) ),
			'An otherwise authorized lowercase UUID must remain unique.'
		);
		$uppercase       = $ordinary;
		$uppercase['id'] = strtoupper( self::ACTION_ID );
		$this->assertFalse(
			$resolver->is_persistence_authorized( array( $ordinary, $uppercase ) ),
			'Action UUID uniqueness must be case-insensitive.'
		);
		$cross_provider = array(
			$ordinary,
			array(
				'id'       => self::ACTION_ID,
				'type'     => 'provider-unavailable',
				'settings' => array( 'keep' => true ),
			),
		);
		$normalized     = $resolver->sanitize_for_persistence( $cross_provider );
		$this->assertStringStartsWith( 'legacy-', $normalized[1]['id'] );
		$this->assertFalse(
			$resolver->is_persistence_authorized(
				$cross_provider
			),
			'Raw action identity must remain unique across provider types before normalization repairs it.'
		);
	}

	public function test_resolver_ignores_noncanonical_raw_identities_when_checking_duplicates(): void {
		$resolver = $this->resolver();

		$this->assertTrue(
			$resolver->is_persistence_authorized(
				array(
					'not-an-action',
					array( 'id' => self::ACTION_ID, 'type' => array() ),
					array( 'id' => '', 'type' => 'provider-unavailable' ),
					array( 'id' => 'not-a-uuid', 'type' => 'provider-unavailable' ),
					array( 'id' => 'not-a-uuid', 'type' => 'provider-unavailable' ),
				)
			)
		);
	}

	public function test_resolver_authorizes_an_ordinary_unique_action_list(): void {
		$resolver = $this->resolver();
		$prior    = array( $this->action( 'administrator', self::ACTION_ID, false ) );
		$proposed = array(
			$this->action( 'administrator', self::ACTION_ID, true ),
			$this->action( 'subscriber', '59e6e5ce-bfe6-44ae-a28d-7a8141f86ff8', false ),
			array(
				'id'       => '34c1e52a-b04f-435a-921e-c9ca43c96593',
				'type'     => 'provider-unavailable',
				'settings' => array( 'keep' => true ),
			),
		);

		$this->assertTrue( $resolver->is_persistence_authorized( $proposed, $prior ) );
	}

	public function test_rest_form_save_returns_forbidden_and_direct_write_backstop_fails_closed(): void {
		$resolver  = $this->resolver();
		$registrar = new Meta_Registrar( action_resolver: $resolver );
		$form_id   = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$prior     = array( $this->action( 'administrator', self::ACTION_ID, false ) );
		update_post_meta( $form_id, Meta_Keys::ACTIONS, $prior );

		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id );
		$request->set_param( 'id', $form_id );
		$request->set_param(
			'meta',
			array(
				Meta_Keys::ACTIONS => array(
					$this->action( 'administrator', 'a42515e6-928c-42a6-9b15-7a4419f7cba4', false ),
				),
			)
		);
		$prepared = (object) array( 'post_type' => Form_Post_Type::POST_TYPE );
		$result   = $registrar->authorize_rest_persistence( $prepared, $request );

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_action_settings_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertFalse(
			$registrar->guard_direct_action_meta_update(
				null,
				$form_id,
				Meta_Keys::ACTIONS,
				array( $this->action( 'administrator', 'a42515e6-928c-42a6-9b15-7a4419f7cba4', false ) ),
				''
			)
		);
	}

	public function test_raw_duplicate_identity_is_rejected_for_form_meta_persistence(): void {
		$resolver  = $this->resolver();
		$registrar = new Meta_Registrar( action_resolver: $resolver );
		$form_id   = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$prior     = array( $this->action( 'subscriber', self::ACTION_ID, false ) );
		$this->assertNotFalse( update_post_meta( $form_id, Meta_Keys::ACTIONS, $prior ) );
		$duplicates = array(
			$this->action( 'subscriber', self::ACTION_ID, false ),
			$this->action( 'subscriber', self::ACTION_ID, true ),
		);

		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id );
		$request->set_param( 'id', $form_id );
		$request->set_param( 'meta', array( Meta_Keys::ACTIONS => $duplicates ) );
		$result = $registrar->authorize_rest_persistence(
			(object) array( 'post_type' => Form_Post_Type::POST_TYPE ),
			$request
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_action_settings_forbidden', $result->get_error_code() );
		$this->assertFalse(
			$registrar->guard_direct_action_meta_update(
				null,
				$form_id,
				Meta_Keys::ACTIONS,
				$duplicates,
				''
			)
		);
	}

	public function test_malformed_prefix_cannot_hide_raw_duplicate_identity_from_persistence_guards(): void {
		$resolver   = $this->resolver();
		$registrar  = new Meta_Registrar( action_resolver: $resolver );
		$form_id    = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$duplicates = array_fill( 0, Action_Resolver::MAX_ACTIONS, 'not-an-action' );
		$duplicates[] = $this->action( 'subscriber', self::ACTION_ID, false );
		$duplicates[] = array(
			'id'       => strtoupper( self::ACTION_ID ),
			'type'     => 'provider-unavailable',
			'settings' => array( 'keep' => true ),
		);

		$this->assertFalse( $resolver->is_persistence_authorized( $duplicates ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id );
		$request->set_param( 'id', $form_id );
		$request->set_param( 'meta', array( Meta_Keys::ACTIONS => $duplicates ) );
		$result = $registrar->authorize_rest_persistence(
			(object) array( 'post_type' => Form_Post_Type::POST_TYPE ),
			$request
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_action_settings_forbidden', $result->get_error_code() );
		$this->assertFalse(
			$registrar->guard_direct_action_meta_update(
				null,
				$form_id,
				Meta_Keys::ACTIONS,
				$duplicates,
				''
			)
		);
	}

	public function test_embed_override_requires_same_prior_placement_and_stable_action_id(): void {
		$registrar = new Meta_Registrar( action_resolver: $this->resolver() );
		$prior     = $this->embed( array( $this->action( 'administrator', self::ACTION_ID, false ) ) );
		$page_id   = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => serialize_block( $prior ),
			)
		);

		$unchanged = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
		$unchanged->set_param( 'id', $page_id );
		$unchanged->set_param( 'content', serialize_block( $this->embed( array( $this->action( 'administrator', self::ACTION_ID, true ) ) ) ) );
		$this->assertNotWPError(
			$registrar->authorize_rest_persistence( (object) array( 'post_type' => 'page' ), $unchanged )
		);

		$copied = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
		$copied->set_param( 'id', $page_id );
		$copied->set_param(
			'content',
			serialize_blocks(
				array(
					$prior,
					$this->embed( array( $this->action( 'administrator', self::ACTION_ID, false ) ) ),
				)
			)
		);
		$this->assertWPError(
			$registrar->authorize_rest_persistence( (object) array( 'post_type' => 'page' ), $copied )
		);
	}

	public function test_legacy_embed_override_migrates_once_at_the_unchanged_tree_path(): void {
		$registrar = new Meta_Registrar( action_resolver: $this->resolver() );
		$prior     = $this->embed( array( $this->action( 'administrator', self::ACTION_ID, false ) ), '' );
		$page_id   = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => serialize_block( $prior ),
			)
		);

		$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
		$request->set_param( 'id', $page_id );
		$request->set_param(
			'content',
			serialize_block( $this->embed( array( $this->action( 'administrator', self::ACTION_ID, true ) ) ) )
		);

		$this->assertNotWPError(
			$registrar->authorize_rest_persistence( (object) array( 'post_type' => 'page' ), $request )
		);
	}

	public function test_duplicate_embed_identity_repair_preserves_only_the_first_prior_owner(): void {
		$registrar = new Meta_Registrar( action_resolver: $this->resolver() );
		$prior     = array(
			$this->embed( array( $this->action( 'administrator', self::ACTION_ID, false ) ) ),
			$this->embed( array( $this->action( 'administrator', self::ACTION_ID, false ) ) ),
		);
		$page_id   = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => serialize_blocks( $prior ),
			)
		);

		$repaired = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
		$repaired->set_param( 'id', $page_id );
		$repaired->set_param(
			'content',
			serialize_blocks(
				array(
					$prior[0],
					$this->embed(
						array( $this->action( 'administrator', self::ACTION_ID, false ) ),
						'80000000-0000-4000-8000-000000000002'
					),
				)
			)
		);

		$this->assertWPError(
			$registrar->authorize_rest_persistence( (object) array( 'post_type' => 'page' ), $repaired ),
			'A repaired copy must not inherit the first placement\'s protected action.'
		);

		$repaired->set_param(
			'content',
			serialize_blocks(
				array(
					$prior[0],
					$this->embed(
						array( $this->action( 'subscriber', '80000000-0000-4000-8000-000000000099', false ) ),
						'80000000-0000-4000-8000-000000000002'
					),
				)
			)
		);
		$this->assertNotWPError(
			$registrar->authorize_rest_persistence( (object) array( 'post_type' => 'page' ), $repaired )
		);
	}

	public function test_duplicate_protected_identity_is_rejected_inside_one_embed_placement(): void {
		$registrar  = new Meta_Registrar( action_resolver: $this->resolver() );
		$prior      = $this->embed( array( $this->action( 'administrator', self::ACTION_ID, false ) ) );
		$page_id    = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => serialize_block( $prior ),
			)
		);
		$duplicates = array(
			$this->action( 'administrator', self::ACTION_ID, false ),
			$this->action( 'administrator', self::ACTION_ID, true ),
		);
		$request    = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
		$request->set_param( 'id', $page_id );
		$request->set_param( 'content', serialize_block( $this->embed( $duplicates ) ) );

		$this->assertWPError(
			$registrar->authorize_rest_persistence( (object) array( 'post_type' => 'page' ), $request )
		);
	}

	public function test_definition_validator_preserves_generic_disabled_options(): void {
		$definition = Action_Definition_Validator::normalize(
			array(
				'label'    => 'Fixture',
				'defaults' => array( 'role' => 'subscriber' ),
				'controls' => array(
					array(
						'key'     => 'role',
						'type'    => 'select',
						'label'   => 'Role',
						'options' => array(
							array(
								'value' => 'subscriber',
								'label' => 'Subscriber',
							),
							array(
								'value'    => 'administrator',
								'label'    => 'Administrator',
								'disabled' => true,
							),
						),
					),
				),
			)
		);

		$this->assertIsArray( $definition );
		$this->assertTrue( $definition['controls'][0]['options'][1]['disabled'] );
		$this->assertArrayNotHasKey( 'disabled', $definition['controls'][0]['options'][0] );
	}

	public function test_unavailable_register_user_envelope_is_structurally_preserved(): void {
		$action = $this->action( 'administrator', self::ACTION_ID, false );
		$this->assertSame(
			array(
				array(
					'id'          => $action['id'],
					'type'        => $action['type'],
					'requirement' => '',
					'settings'    => $action['settings'],
				),
			),
			( new Action_Resolver( array() ) )->sanitize_for_persistence( array( $action ) )
		);
	}

	public function test_authorize_rest_persistence_short_circuits_non_form_posts_without_embeds_and_tolerates_invalid_args(): void {
		$page_id = (int) self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Prior content</p><!-- /wp:paragraph -->',
			)
		);
		clean_post_cache( $page_id );

		$registrar = new Meta_Registrar( action_resolver: $this->resolver() );
		$prepared  = (object) array(
			'ID'           => $page_id,
			'post_type'    => 'page',
			'post_content' => '<!-- wp:paragraph --><p>Updated ordinary page</p><!-- /wp:paragraph -->',
		);

		$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
		$request->set_param( 'id', $page_id );
		$request->set_param( 'content', '<!-- wp:paragraph --><p>Updated ordinary page</p><!-- /wp:paragraph -->' );

		$queries = 0;
		$counter = static function ( string $sql ) use ( &$queries ): string {
			++$queries;
			return $sql;
		};
		add_filter( 'query', $counter );
		try {
			$result = $registrar->authorize_rest_persistence( $prepared, $request );
		} finally {
			remove_filter( 'query', $counter );
		}

		$this->assertSame( $prepared, $result );
		$this->assertSame( 0, $queries, 'Non-form posts without pwforms/form must short-circuit without DB reads.' );

		// Widened callback boundaries ignore malformed hook inputs safely.
		$this->assertSame( $prepared, $registrar->authorize_rest_persistence( $prepared, 'not-a-request' ) );
		$this->assertNull( $registrar->guard_direct_action_meta_update( null, 'invalid-id', 99, 'val', null ) );
		$this->assertNull( $registrar->guard_direct_action_meta_add( null, 'invalid-id', 99, 'val', 'not-bool' ) );
		$this->assertFalse( $registrar->can_edit_post_meta( false, 'key', 'invalid-id' ) );
		$this->assertFalse( $registrar->can_inspect_submission_meta( true, 123, 'invalid-id' ) );
	}

	private function resolver(): Action_Resolver {
		$authorization = new Role_Authorization();

		return new Action_Resolver( array( new Register_User_Action( $authorization ) ) );
	}

	/** @return array<string, mixed> */
	private function action( string $role, string $id, bool $notify_user ): array {
		return array(
			'id'          => $id,
			'type'        => 'register_user',
			'requirement' => '',
			'settings'    => array(
				'emailField'    => 'email',
				'usernameField' => '',
				'passwordField' => 'password',
				'role'          => $role,
				'notifyUser'    => $notify_user,
			),
		);
	}

	/** @return array<string, mixed> */
	private function embed( array $actions, string $embed_id = self::EMBED_ID ): array {
		return array(
			'blockName'    => 'pwforms/form',
			'attrs'        => array(
				'formId'          => $this->form_id,
				'embedId'         => $embed_id,
				'overrideActions' => true,
				'actions'         => $actions,
			),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}
}
