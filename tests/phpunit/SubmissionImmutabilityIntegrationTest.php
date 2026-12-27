<?php
/**
 * Submission capability and immutable-storage integration coverage.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

final class SubmissionImmutabilityIntegrationTest extends WP_UnitTestCase {
	use Rendered_Generation;

	public function set_up(): void {
		parent::set_up();

		( new Meta_Registrar() )->register_meta();
		add_filter( 'pre_wp_mail', '__return_true' );
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', '__return_true' );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_submission_type_is_inspectable_but_has_no_authoring_or_revision_surface(): void {
		$type = get_post_type_object( Submission_Post_Type::POST_TYPE );

		$this->assertInstanceOf( WP_Post_Type::class, $type );
		$this->assertTrue( $type->show_ui );
		$this->assertTrue( $type->show_in_rest );
		$this->assertSame( 'do_not_allow', $type->cap->create_posts );
		$this->assertSame( 'do_not_allow', $type->cap->edit_post );
		$this->assertSame( 'manage_options', $type->cap->edit_posts );
		$this->assertSame( 'manage_options', $type->cap->delete_post );
		$this->assertFalse( post_type_supports( Submission_Post_Type::POST_TYPE, 'revisions' ) );
	}

	/**
	 * @dataProvider human_roles
	 */
	public function test_no_human_role_can_create_a_submission_through_core_rest( string $role ): void {
		$this->set_role( $role );
		$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_submission' );
		$request->set_body_params(
			array(
				'status'  => 'publish',
				'title'   => 'Forged accepted submission',
				'content' => '<!-- wp:paragraph --><p>Forged PII</p><!-- /wp:paragraph -->',
				'meta'    => array(
					Meta_Keys::SUBMISSION_PAYLOAD      => array( 'name' => 'Forged PII' ),
					Meta_Keys::SUBMISSION_SUBMITTED_AT => '2026-08-12 12:00:00',
				),
			)
		);

		$response = rest_do_request( $request );

		$this->assertContains( $response->get_status(), array( 401, 403 ), $role );
		$this->assertSame( array(), $this->submission_ids() );
	}

	/**
	 * @dataProvider non_privileged_roles
	 */
	public function test_non_privileged_roles_cannot_list_or_read_submissions( string $role ): void {
		$submission_id = $this->create_genuine_submission( 'Private lifecycle value' );
		$this->set_role( $role );

		$list         = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pwforms_submission' ) );
		$item_request = new WP_REST_Request( 'GET', '/wp/v2/pwforms_submission/' . $submission_id );
		$item_request->set_param( 'context', 'edit' );
		$item = rest_do_request( $item_request );

		$this->assertContains( $list->get_status(), array( 401, 403 ), $role );
		$this->assertContains( $item->get_status(), array( 401, 403 ), $role );
	}

	public function test_administrator_can_inspect_and_delete_but_cannot_mutate_canonical_record(): void {
		$submission_id = $this->create_genuine_submission( 'Immutable lifecycle value' );
		$original      = get_post( $submission_id );
		$payload       = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, '97000000-0000-4000-8000-000000000003' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PUBLIC_RESPONSE, array( 'response' => array( 'success' => true ) ) );
		$this->set_role( 'administrator' );

		$list = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pwforms_submission' ) );
		$item = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pwforms_submission/' . $submission_id ) );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( 200, $item->get_status() );
		$this->assertSame(
			'Immutable lifecycle value',
			$item->get_data()['meta'][ Meta_Keys::SUBMISSION_PAYLOAD ]['name']
		);

		$edit_list = new WP_REST_Request( 'GET', '/wp/v2/pwforms_submission' );
		$edit_list->set_param( 'context', 'edit' );
		$edit_response = rest_do_request( $edit_list );
		$this->assertSame( 200, $edit_response->get_status() );
		$this->assertSame(
			'Immutable lifecycle value',
			$edit_response->get_data()[0]['meta'][ Meta_Keys::SUBMISSION_PAYLOAD ]['name']
		);

		$update = new WP_REST_Request( 'POST', '/wp/v2/pwforms_submission/' . $submission_id );
		$update->set_body_params(
			array(
				'title'   => 'Rewritten by administrator',
				'content' => '<!-- wp:paragraph --><p>Replacement content</p><!-- /wp:paragraph -->',
				'meta'    => array(
					Meta_Keys::SUBMISSION_PAYLOAD      => array( 'name' => 'Replacement payload' ),
					Meta_Keys::SUBMISSION_SUBMITTED_AT => '1999-01-01 00:00:00',
					Meta_Keys::SUBMISSION_EMAIL_SENT   => false,
				),
			)
		);
		$response = rest_do_request( $update );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( $original->post_title, get_post_field( 'post_title', $submission_id ) );
		$this->assertSame( $original->post_content, get_post_field( 'post_content', $submission_id ) );
		$this->assertSame( $payload, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array(), wp_get_post_revisions( $submission_id ) );

		$delete = new WP_REST_Request( 'DELETE', '/wp/v2/pwforms_submission/' . $submission_id );
		$delete->set_param( 'force', true );
		$deleted = rest_do_request( $delete );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertNull( get_post( $submission_id ) );
		$this->assertSame( '', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true ) );
		$this->assertSame( '', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PUBLIC_RESPONSE, true ) );
	}

	public function test_editor_cannot_mutate_or_delete_a_genuine_submission(): void {
		$submission_id = $this->create_genuine_submission( 'Editor must not rewrite this' );
		$original      = get_post( $submission_id );
		$payload       = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->set_role( 'editor' );

		$update = new WP_REST_Request( 'POST', '/wp/v2/pwforms_submission/' . $submission_id );
		$update->set_body_params(
			array(
				'title'   => 'Editor forgery',
				'content' => '<p>Editor replacement</p>',
				'meta'    => array( Meta_Keys::SUBMISSION_PAYLOAD => array( 'name' => 'Editor forgery' ) ),
			)
		);
		$delete = new WP_REST_Request( 'DELETE', '/wp/v2/pwforms_submission/' . $submission_id );
		$delete->set_param( 'force', true );

		$this->assertSame( 403, rest_do_request( $update )->get_status() );
		$this->assertSame( 403, rest_do_request( $delete )->get_status() );
		$this->assertSame( $original->post_title, get_post_field( 'post_title', $submission_id ) );
		$this->assertSame( $original->post_content, get_post_field( 'post_content', $submission_id ) );
		$this->assertSame( $payload, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array(), wp_get_post_revisions( $submission_id ) );
	}

	public function test_internal_public_lifecycle_still_creates_a_canonical_submission_without_revisions(): void {
		$submission_id = $this->create_genuine_submission( 'Created only by Forms lifecycle' );

		$this->assertSame( 'publish', get_post_status( $submission_id ) );
		$this->assertSame(
			'Created only by Forms lifecycle',
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true )['name']
		);
		$this->assertSame( array(), wp_get_post_revisions( $submission_id ) );
	}

	public function test_submission_meta_read_model_is_administrator_only(): void {
		$submission_id = $this->create_genuine_submission( 'Server owned meta' );
		$this->set_role( 'editor' );

		$this->assertFalse(
			current_user_can( 'edit_post_meta', $submission_id, Meta_Keys::SUBMISSION_PAYLOAD )
		);

		$this->set_role( 'administrator' );

		foreach (
			array(
				Meta_Keys::SUBMISSION_FORM_ID,
				Meta_Keys::SUBMISSION_SOURCE_URL,
				Meta_Keys::SUBMISSION_PAYLOAD,
				Meta_Keys::SUBMISSION_LABELS,
				Meta_Keys::SUBMISSION_EMAIL_SENT,
				Meta_Keys::SUBMISSION_SUBMITTED_AT,
				Meta_Keys::SUBMISSION_ACTION_RESULTS,
			) as $meta_key
		) {
			$this->assertFalse(
				current_user_can( 'edit_post_meta', $submission_id, $meta_key ),
				$meta_key
			);
		}
	}

	public function test_administrator_projection_uses_registered_types_and_defaults_without_foreign_meta(): void {
		$foreign_key = '_foreign_submission_secret';
		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			$foreign_key,
			array(
				'type'          => 'string',
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => '__return_false',
			)
		);

		$submission_id = $this->create_genuine_submission( 'Visible Forms payload' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, 321 );
		update_post_meta( $submission_id, Meta_Keys::CURRENT_PAGE, 2 );
		update_post_meta( $submission_id, $foreign_key, 'must remain private' );
		$this->set_role( 'administrator' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/pwforms_submission/' . $submission_id );
		$request->set_param( 'context', 'edit' );
		$response = rest_do_request( $request );
		$meta     = $response->get_data()['meta'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( $foreign_key, $meta );
		$this->assertIsInt( $meta[ Meta_Keys::SUBMISSION_FORM_ID ] );
		$this->assertIsInt( $meta[ Meta_Keys::SUBMISSION_SOURCE_ID ] );
		$this->assertIsInt( $meta[ Meta_Keys::CURRENT_PAGE ] );
		$this->assertIsBool( $meta[ Meta_Keys::SUBMISSION_EMAIL_SENT ] );
		$this->assertIsArray( $meta[ Meta_Keys::SUBMISSION_PAYLOAD ] );
		$this->assertIsArray( $meta[ Meta_Keys::SUBMISSION_LABELS ] );
		$this->assertIsArray( $meta[ Meta_Keys::SUBMISSION_ACTION_RESULTS ] );
		foreach (
			array(
				Meta_Keys::SUBMISSION_EMBED_KEY,
				Meta_Keys::SUBMISSION_PAGE_URL,
				Meta_Keys::SUBMISSION_SOURCE_URL,
				Meta_Keys::SUBMISSION_PAGE_TITLE,
				Meta_Keys::SUBMISSION_EMAIL_ERROR,
				Meta_Keys::SUBMISSION_SUBMITTED_AT,
				Meta_Keys::STARTED_AT,
			) as $string_key
		) {
			$this->assertIsString( $meta[ $string_key ], $string_key );
		}
		$this->assertSame( 'Visible Forms payload', $meta[ Meta_Keys::SUBMISSION_PAYLOAD ]['name'] );

		global $wpdb;
		delete_post_meta( $submission_id, Meta_Keys::CURRENT_PAGE );
		$this->assertSame(
			1,
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $submission_id,
					'meta_key'   => Meta_Keys::CURRENT_PAGE,
					'meta_value' => 'invalid-current-page',
				),
				array( '%d', '%s', '%s' )
			)
		);
		wp_cache_delete( $submission_id, 'post_meta' );

		$invalid_response = rest_do_request( $request );
		$invalid_meta     = $invalid_response->get_data()['meta'];
		$expected_invalid = $meta;
		$expected_invalid[ Meta_Keys::CURRENT_PAGE ] = null;

		$this->assertSame( 200, $invalid_response->get_status() );
		$this->assertArrayNotHasKey( $foreign_key, $invalid_meta );
		$this->assertNull( $invalid_meta[ Meta_Keys::CURRENT_PAGE ] );
		$this->assertSame( $expected_invalid, $invalid_meta );

		$defaults = array(
			Meta_Keys::SUBMISSION_FORM_ID        => 0,
			Meta_Keys::SUBMISSION_SOURCE_ID      => 0,
			Meta_Keys::SUBMISSION_EMBED_KEY      => '',
			Meta_Keys::SUBMISSION_PAGE_URL       => '',
			Meta_Keys::SUBMISSION_SOURCE_URL     => '',
			Meta_Keys::SUBMISSION_PAGE_TITLE     => '',
			Meta_Keys::SUBMISSION_PAYLOAD        => array(),
			Meta_Keys::SUBMISSION_LABELS         => array(),
			Meta_Keys::SUBMISSION_EMAIL_SENT     => false,
			Meta_Keys::SUBMISSION_EMAIL_ERROR    => '',
			Meta_Keys::SUBMISSION_SUBMITTED_AT   => '',
			Meta_Keys::SUBMISSION_ACTION_RESULTS => array(),
			Meta_Keys::STARTED_AT                => '',
			Meta_Keys::CURRENT_PAGE              => 0,
		);
		foreach ( array_keys( $defaults ) as $meta_key ) {
			delete_post_meta( $submission_id, $meta_key );
		}

		$absent_response = rest_do_request( $request );

		$this->assertSame( 200, $absent_response->get_status() );
		$this->assertSame( $defaults, $absent_response->get_data()['meta'] );
	}

	/** @return array<string, array{string}> */
	public function human_roles(): array {
		return array(
			'anonymous'     => array( 'anonymous' ),
			'subscriber'    => array( 'subscriber' ),
			'author'        => array( 'author' ),
			'editor'        => array( 'editor' ),
			'administrator' => array( 'administrator' ),
		);
	}

	/** @return array<string, array{string}> */
	public function non_privileged_roles(): array {
		return array(
			'anonymous'  => array( 'anonymous' ),
			'subscriber' => array( 'subscriber' ),
			'author'     => array( 'author' ),
			'editor'     => array( 'editor' ),
		);
	}

	private function set_role( string $role ): void {
		if ( 'anonymous' === $role ) {
			wp_set_current_user( 0 );
			return;
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function create_genuine_submission( string $name ): int {
		wp_set_current_user( 0 );
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Immutable submission fixture',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'values'           => array( 'name' => $name ),
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$ids = $this->submission_ids();
		$this->assertCount( 1, $ids );

		return $ids[0];
	}

	/** @return array<int, int> */
	private function submission_ids(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);
	}
}
