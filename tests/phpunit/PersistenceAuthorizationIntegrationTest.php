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

final class PersistenceAuthorizationIntegrationTest extends Integration_Test_Case {

	private const EMBED_ID  = '80000000-0000-4000-8000-000000000001';
	private const ACTION_ID = 'be7dc5f0-a715-4ec8-a4a8-6e81f52d1b04';

	private int $editor_id;
	private int $form_id;

	public function set_up(): void {
		parent::set_up();
		Form_Post_Type::register_post_type();
		$this->editor_id = $this->create_user_with_role( 'editor' );
		$this->form_id   = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->'
		);
		$this->as_user( $this->editor_id );
	}

	public function tear_down(): void {
		remove_role( 'fixture_high' );
		parent::tear_down();
	}

	public function test_role_authorization_checks_capability_subsets_including_individual_caps(): void {
		add_role( 'fixture_high', 'Fixture high', array( 'read' => true, 'manage_options' => true ) );
		$action = new Register_User_Action();

		$this->assertTrue( $action->is_role_authorized( 'subscriber' ) );
		$this->assertTrue( $action->is_role_authorized( 'editor' ) );
		$this->assertFalse( $action->is_role_authorized( 'administrator' ) );
		$this->assertFalse( $action->is_role_authorized( 'fixture_high' ) );

		$user = get_user_by( 'id', $this->editor_id );
		$this->assertInstanceOf( WP_User::class, $user );
		$user->add_cap( 'manage_options' );
		$this->as_user( 0 );
		$this->as_user( $this->editor_id );

		$this->assertTrue( $action->is_role_authorized( 'fixture_high' ) );
		$choices = array_column( $action->role_choices(), null, 'value' );
		$this->assertFalse( $choices['fixture_high']['disabled'] );

		// Generic disabled select option survives Action_Definition_Validator.
		$def = Action_Definition_Validator::normalize(
			array(
				'label'    => 'Fixture',
				'defaults' => array( 'role' => 'subscriber' ),
				'controls' => array(
					array(
						'key'     => 'role',
						'type'    => 'select',
						'label'   => 'Role',
						'options' => array(
							array( 'value' => 'subscriber', 'label' => 'Subscriber' ),
							array( 'value' => 'administrator', 'label' => 'Admin', 'disabled' => true ),
						),
					),
				),
			)
		);
		$this->assertTrue( $def['controls'][0]['options'][1]['disabled'] );
		$this->assertArrayNotHasKey( 'disabled', $def['controls'][0]['options'][0] );
	}

	public function test_resolver_rejects_forged_roles_and_duplicate_identities_while_preserving_unchanged_protected_actions(): void {
		$resolver = $this->resolver();
		$prior    = array( $this->action( 'administrator', self::ACTION_ID, false ) );
		$ordinary = $this->action( 'subscriber', self::ACTION_ID, false );

		// Forged new ID or upgraded role rejected; unchanged protected ID with other setting changed allowed.
		$this->assertFalse( $resolver->is_persistence_authorized( array( $this->action( 'administrator', '2a53db2c-4b87-4328-b1f4-edf2f8759411', false ) ), $prior ) );
		$this->assertFalse( $resolver->is_persistence_authorized( array( $this->action( 'administrator', self::ACTION_ID, false ) ), array( $ordinary ) ) );
		$this->assertTrue( $resolver->is_persistence_authorized( array( $this->action( 'administrator', self::ACTION_ID, true ) ), $prior ) );
		$this->assertTrue(
			$resolver->is_persistence_authorized(
				array(
					$this->action( 'administrator', self::ACTION_ID, true ),
					$this->action( 'subscriber', '59e6e5ce-bfe6-44ae-a28d-7a8141f86ff8', false ),
					array( 'id' => '34c1e52a-b04f-435a-921e-c9ca43c96593', 'type' => 'provider-unavailable', 'settings' => array( 'keep' => true ) ),
				),
				$prior
			)
		);

		// Duplicate UUIDs (exact, altered, uppercase, cross-provider, or hidden behind malformed prefix) are rejected.
		$upper       = $ordinary;
		$upper['id'] = strtoupper( self::ACTION_ID );
		$prefixed    = array_merge(
			array_fill( 0, Action_Resolver::MAX_ACTIONS, 'not-an-action' ),
			array( $ordinary, array( 'id' => strtoupper( self::ACTION_ID ), 'type' => 'provider-unavailable', 'settings' => array() ) )
		);
		$this->assertFalse( $resolver->is_persistence_authorized( array( $prior[0], $prior[0] ), $prior ) );
		$this->assertFalse( $resolver->is_persistence_authorized( array( $ordinary, $upper ) ) );
		$this->assertFalse( $resolver->is_persistence_authorized( array( $ordinary, array( 'id' => self::ACTION_ID, 'type' => 'provider-unavailable', 'settings' => array() ) ) ) );
		$this->assertFalse( $resolver->is_persistence_authorized( $prefixed ) );

		// Non-canonical raw identities do not falsely collide; unavailable register_user is structurally preserved.
		$this->assertTrue(
			$resolver->is_persistence_authorized(
				array( 'not-an-action', array( 'id' => '', 'type' => 'p' ), array( 'id' => 'not-uuid', 'type' => 'p' ), array( 'id' => 'not-uuid', 'type' => 'p' ) )
			)
		);
		$this->assertSame(
			array( $prior[0] ),
			( new Action_Resolver( $this->action_registry( array() ) ) )->sanitize_for_persistence( $prior )
		);
	}

	public function test_rest_and_direct_meta_guards_enforce_form_and_embed_ownership(): void {
		$registrar = new Meta_Registrar( action_resolver: $this->resolver() );
		$prior     = array( $this->action( 'administrator', self::ACTION_ID, false ) );
		update_post_meta( $this->form_id, Meta_Keys::ACTIONS, $prior );

		// Forged role & duplicate IDs blocked on REST and direct meta backstop.
		$forged = array( $this->action( 'administrator', 'a42515e6-928c-42a6-9b15-7a4419f7cba4', false ) );
		$req    = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $this->form_id );
		$req->set_param( 'id', $this->form_id );
		$req->set_param( 'meta', array( Meta_Keys::ACTIONS => $forged ) );
		$err = $registrar->authorize_rest_persistence( (object) array( 'post_type' => Form_Post_Type::POST_TYPE ), $req );
		$this->assertWPError( $err );
		$this->assertSame( 'pwforms_action_settings_forbidden', $err->get_error_code() );
		$this->assertSame( 403, $err->get_error_data()['status'] );
		$this->assertFalse( $registrar->guard_direct_action_meta_update( null, $this->form_id, Meta_Keys::ACTIONS, $forged, '' ) );

		// Embed override requires matching prior UUID v4 placement and rejects copies/missing embedId/duplicate action IDs.
		$embed   = $this->embed( $prior );
		$page_id = (int) self::factory()->post->create(
			array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => serialize_block( $embed ) )
		);

		$same_placement = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
		$same_placement->set_param( 'id', $page_id );
		$same_placement->set_param( 'content', serialize_block( $this->embed( array( $this->action( 'administrator', self::ACTION_ID, true ) ) ) ) );
		$this->assertNotWPError( $registrar->authorize_rest_persistence( (object) array( 'post_type' => 'page' ), $same_placement ) );

		$invalid_embeds = array(
			serialize_blocks( array( $embed, $this->embed( $prior ) ) ),
			serialize_block( $this->embed( $prior, '' ) ),
			serialize_block( $this->embed( array( $prior[0], $this->action( 'administrator', self::ACTION_ID, true ) ) ) ),
			serialize_blocks( array( $embed, $this->embed( $prior, '80000000-0000-4000-8000-000000000002' ) ) ),
		);
		foreach ( $invalid_embeds as $content ) {
			$bad_req = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
			$bad_req->set_param( 'id', $page_id );
			$bad_req->set_param( 'content', $content );
			$this->assertWPError( $registrar->authorize_rest_persistence( (object) array( 'post_type' => 'page' ), $bad_req ) );
		}
	}

	public function test_non_form_posts_without_embeds_short_circuit_with_zero_db_queries(): void {
		$page_id = (int) self::factory()->post->create(
			array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => '<!-- wp:paragraph --><p>Plain</p><!-- /wp:paragraph -->' )
		);
		clean_post_cache( $page_id );

		$registrar = new Meta_Registrar( action_resolver: $this->resolver() );
		$prepared  = (object) array( 'ID' => $page_id, 'post_type' => 'page', 'post_content' => '<!-- wp:paragraph --><p>Updated</p><!-- /wp:paragraph -->' );
		$request   = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
		$request->set_param( 'id', $page_id );
		$request->set_param( 'content', '<!-- wp:paragraph --><p>Updated</p><!-- /wp:paragraph -->' );

		$measured = $this->count_db_queries( static fn() => $registrar->authorize_rest_persistence( $prepared, $request ) );
		$this->assertSame( $prepared, $measured['result'] );
		$this->assertSame( 0, $measured['count'] );

		// Malformed hook arguments fail safely.
		$this->assertSame( $prepared, $registrar->authorize_rest_persistence( $prepared, 'not-a-request' ) );
		$this->assertNull( $registrar->guard_direct_action_meta_update( null, 'invalid-id', 99, 'val', null ) );
		$this->assertNull( $registrar->guard_direct_action_meta_add( null, 'invalid-id', 99, 'val', 'not-bool' ) );
		$this->assertFalse( $registrar->can_edit_post_meta( false, 'key', 'invalid-id' ) );
	}

	private function resolver(): Action_Resolver {
		return new Action_Resolver( $this->action_registry( array( new Register_User_Action() ) ) );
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
