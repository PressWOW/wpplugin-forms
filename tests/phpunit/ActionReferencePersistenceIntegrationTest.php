<?php
/**
 * REST persistence coverage for authoritative action references.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ActionReferencePersistenceIntegrationTest extends WP_UnitTestCase {

	private int $admin_id;
	private Meta_Registrar $registrar;

	public function set_up(): void {
		parent::set_up();
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		$this->registrar = new Meta_Registrar();
		add_filter( 'rest_pre_insert_' . Form_Post_Type::POST_TYPE, array( $this->registrar, 'authorize_rest_persistence' ), 99, 2 );
		add_filter( 'rest_pre_insert_page', array( $this->registrar, 'authorize_rest_persistence' ), 99, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'rest_pre_insert_' . Form_Post_Type::POST_TYPE, array( $this->registrar, 'authorize_rest_persistence' ), 99 );
		remove_filter( 'rest_pre_insert_page', array( $this->registrar, 'authorize_rest_persistence' ), 99 );
		parent::tear_down();
	}

	public function test_content_only_deletion_heals_an_explicitly_optional_direct_mapping(): void {
		$form_id = $this->create_form( $this->email_field() . $this->name_field() );
		update_post_meta( $form_id, Meta_Keys::ACTIONS, array( $this->email_action( 'name' ) ) );

		$response = $this->update_post( Form_Post_Type::POST_TYPE, $form_id, array( 'content' => $this->email_field() ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$stored = get_post_meta( $form_id, Meta_Keys::ACTIONS, true );
		$this->assertSame( '', $stored[0]['settings']['replyToField'] );
	}

	public function test_required_mapping_and_template_staleness_reject_raw_rest_without_mutation(): void {
		$form_id = $this->create_form( $this->email_field() . $this->password_field() );
		$before  = (string) get_post_field( 'post_content', $form_id, 'raw' );
		$actions = array( $this->register_action() );
		update_post_meta( $form_id, Meta_Keys::ACTIONS, $actions );

		$deleted = $this->update_post( Form_Post_Type::POST_TYPE, $form_id, array( 'content' => $this->password_field() ) );
		$this->assertSame( 400, $deleted->get_status(), wp_json_encode( $deleted->get_data() ) );
		$this->assertSame( 'pwforms_action_references_invalid', $deleted->get_data()['code'] );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $form_id, 'raw' ) );
		$this->assertSame( $actions, get_post_meta( $form_id, Meta_Keys::ACTIONS, true ) );

		$template                        = $this->email_action();
		$template['settings']['subject'] = 'Hello %Deleted field%';
		$stale                           = $this->update_post(
			Form_Post_Type::POST_TYPE,
			$form_id,
			array( 'meta' => array( Meta_Keys::ACTIONS => array( $template ) ) )
		);
		$this->assertSame( 400, $stale->get_status(), wp_json_encode( $stale->get_data() ) );
		$this->assertSame( $actions, get_post_meta( $form_id, Meta_Keys::ACTIONS, true ) );
	}

	public function test_embed_override_uses_referenced_form_descriptors_and_preserves_previous_host_on_rejection(): void {
		$form_id = $this->create_form( $this->email_field() . $this->password_field() );
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_author' => $this->admin_id,
			)
		);
		$valid   = serialize_block( $this->embed_block( $form_id, array( $this->register_action() ) ) );
		$created = $this->update_post( 'pages', $page_id, array( 'content' => $valid ) );
		$this->assertSame( 200, $created->get_status(), wp_json_encode( $created->get_data() ) );

		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => $this->password_field(),
			)
		);
		$before   = (string) get_post_field( 'post_content', $page_id, 'raw' );
		$rejected = $this->update_post( 'pages', $page_id, array( 'content' => $valid ) );

		$this->assertSame( 400, $rejected->get_status(), wp_json_encode( $rejected->get_data() ) );
		$this->assertSame( 'pwforms_action_references_invalid', $rejected->get_data()['code'] );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $page_id, 'raw' ) );
	}

	private function create_form( string $content ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_author'  => $this->admin_id,
				'post_content' => $content,
			)
		);
	}

	private function email_field(): string {
		return '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->';
	}

	private function name_field(): string {
		return '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","inputType":"email"} /-->';
	}

	private function password_field(): string {
		return '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->';
	}

	private function email_action( string $reply_to = '' ): array {
		return array(
			'id'          => '11111111-1111-4111-8111-111111111111',
			'type'        => 'email',
			'requirement' => '',
			'settings'    => array(
				'to'                => 'admin@example.org',
				'subject'           => 'Submission',
				'fromName'          => '',
				'replyToField'      => $reply_to,
				'additionalContent' => '',
			),
		);
	}

	private function register_action(): array {
		return array(
			'id'          => '22222222-2222-4222-8222-222222222222',
			'type'        => 'register_user',
			'requirement' => '',
			'settings'    => array(
				'emailField'       => 'email',
				'usernameField'    => '',
				'passwordField'    => 'password',
				'firstNameField'   => '',
				'lastNameField'    => '',
				'displayNameField' => '',
				'websiteField'     => '',
				'role'             => 'subscriber',
				'notifyUser'       => false,
				'notifyAdmin'      => false,
				'userIdOutput'     => 'User ID',
			),
		);
	}

	private function embed_block( int $form_id, array $actions ): array {
		return array(
			'blockName'    => 'pwforms/form',
			'attrs'        => array(
				'formId'          => $form_id,
				'embedId'         => '33333333-3333-4333-8333-333333333333',
				'overrideActions' => true,
				'actions'         => $actions,
			),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	/** @param array<string, mixed> $body */
	private function update_post( string $rest_base, int $post_id, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . $rest_base . '/' . $post_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}
}
