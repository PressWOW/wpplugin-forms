<?php
/**
 * Integration tests for PressWOW Forms WordPress Abilities API surface.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Abilities\Abilities_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

final class AbilitiesIntegrationTest extends Integration_Test_Case {

	private int $admin_id;
	private int $editor_id;
	private int $subscriber_id;

	public function set_up(): void {
		parent::set_up();

		$this->admin_id      = $this->create_user_with_role( 'administrator' );
		$this->editor_id     = $this->create_user_with_role( 'editor' );
		$this->subscriber_id = $this->create_user_with_role( 'subscriber' );
	}

	public function test_abilities_category_capabilities_and_status_enum_match_contract(): void {
		$registrar = Plugin::instance()->get_service( 'abilities_registrar' );
		$this->assertInstanceOf( Abilities_Registrar::class, $registrar );
		$this->assertNotNull( wp_get_ability_category( Abilities_Registrar::CATEGORY_SLUG ) );

		$expected_caps = array(
			'presswow-forms/list-forms'       => array( 'edit_posts' ),
			'presswow-forms/get-form-schema'  => array( 'edit_posts' ),
			'presswow-forms/list-submissions' => array( 'manage_options' ),
		);

		$this->as_user( $this->admin_id );
		$admin_filtered = wp_get_abilities( array( 'has_required_capabilities' => true ) );

		$this->as_user( $this->editor_id );
		$editor_filtered = wp_get_abilities( array( 'has_required_capabilities' => true ) );
		$this->assertArrayHasKey( 'presswow-forms/list-forms', $editor_filtered );
		$this->assertArrayHasKey( 'presswow-forms/get-form-schema', $editor_filtered );
		$this->assertArrayNotHasKey( 'presswow-forms/list-submissions', $editor_filtered );

		foreach ( $expected_caps as $name => $caps ) {
			$this->assertArrayHasKey( $name, $admin_filtered );
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability );
			$this->assertSame( Abilities_Registrar::CATEGORY_SLUG, $ability->get_category() );
			$this->assertSame( $caps, $ability->get_required_capabilities() );
			$this->assertTrue( (bool) $ability->get_meta_item( 'public', false ) );
			$this->assertTrue( (bool) $ability->get_meta_item( 'show_in_rest', false ) );
		}

		$list_submissions = wp_get_ability( 'presswow-forms/list-submissions' );
		$this->assertNotNull( $list_submissions );
		$status_enum = $list_submissions->get_input_schema()['properties']['status']['enum'] ?? array();
		$this->assertSame( array( 'any', 'publish', 'draft' ), $status_enum );
		$this->assertNotContains( 'pending', $status_enum );
	}

	public function test_list_forms_and_get_schema_enforce_capabilities_and_shape(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"label":"Work Email","inputType":"email","validationRules":[{"id":"11111111-1111-4111-8111-111111111111","type":"required"}]} /--><!-- wp:pwforms/textfield {"label":"Password","inputType":"password","defaultValue":"top-secret"} /-->',
			array(),
			array(
				'post_title'  => 'Contact Us',
				'post_author' => $this->admin_id,
			)
		);
		$private_context = (int) self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'private',
				'post_author' => $this->admin_id,
			)
		);

		$list_ability   = wp_get_ability( 'presswow-forms/list-forms' );
		$schema_ability = wp_get_ability( 'presswow-forms/get-form-schema' );

		$this->as_user( $this->subscriber_id );
		$this->assertWPError( $list_ability->execute() );
		$this->assertWPError( $schema_ability->execute( array( 'form_id' => $form_id ) ) );

		$this->as_user( $this->create_user_with_role( 'author' ) );
		$this->assertWPError( $list_ability->execute( array( 'context_post_id' => $private_context ) ) );
		$this->assertWPError( $schema_ability->execute( array( 'form_id' => $form_id ) ) );

		$this->as_user( $this->editor_id );
		$listed = $list_ability->execute();
		$this->assertIsArray( $listed );
		$this->assertContains( $form_id, wp_list_pluck( $listed['forms'], 'id' ) );

		$this->assertSame(
			'presswow_forms_context_not_found',
			$list_ability->execute( array( 'context_post_id' => 99999999 ) )->get_error_code()
		);
		$this->assertSame(
			'presswow_forms_form_not_found',
			$schema_ability->execute( array( 'form_id' => 99999999 ) )->get_error_code()
		);

		$schema = $schema_ability->execute( array( 'form_id' => $form_id ) );
		$this->assertSame( $form_id, $schema['form_id'] );
		$this->assertCount( 2, $schema['fields'] );
		$this->assertSame( 'email', $schema['fields'][0]['input_type'] );
		$this->assertTrue( $schema['fields'][0]['required'] );
		$this->assertSame( 'password', $schema['fields'][1]['input_type'] );
		$this->assertArrayNotHasKey( 'defaultValue', $schema['fields'][1] );
	}

	public function test_list_submissions_derives_email_sent_filters_status_and_redacts_secrets(): void {
		$form_id = $this->create_form( '', array(), array( 'post_title' => 'Quote Form' ) );

		$published_id = $this->create_submission(
			$form_id,
			'publish',
			array(
				array( 'type' => 'webhook', 'success' => false ),
				array( 'type' => 'email', 'success' => true ),
			)
		);
		$draft_id     = $this->create_submission(
			$form_id,
			'draft',
			array(
				array( 'type' => 'email', 'success' => false ),
			)
		);

		$ability = wp_get_ability( 'presswow-forms/list-submissions' );

		$this->as_user( $this->editor_id );
		$this->assertWPError( $ability->execute() );

		$this->as_user( $this->admin_id );
		$this->assertSame(
			'presswow_forms_form_not_found',
			$ability->execute( array( 'form_id' => 99999999 ) )->get_error_code()
		);
		$this->assertWPError( $ability->execute( array( 'status' => 'pending' ) ) );

		$published_only = $ability->execute( array( 'form_id' => $form_id ) );
		$this->assertCount( 1, $published_only['submissions'] );
		$entry = $published_only['submissions'][0];
		$this->assertSame( $published_id, $entry['id'] );
		$this->assertTrue( $entry['email_sent'] );
		$this->assertSame( 'Request Quote', $entry['page_title'] );
		$this->assertSame( 'https://example.org/quote/', $entry['page_url'] );
		foreach ( array( 'token', 'ip_hash', 'client_id', 'payload' ) as $secret_key ) {
			$this->assertArrayNotHasKey( $secret_key, $entry );
		}

		$draft_only = $ability->execute( array( 'form_id' => $form_id, 'status' => 'draft' ) );
		$this->assertCount( 1, $draft_only['submissions'] );
		$this->assertSame( $draft_id, $draft_only['submissions'][0]['id'] );
		$this->assertFalse( $draft_only['submissions'][0]['email_sent'] );

		$all = $ability->execute( array( 'form_id' => $form_id, 'status' => 'any' ) );
		$this->assertCount( 2, $all['submissions'] );
	}

	/** @param array<int, array<string, mixed>> $action_results */
	private function create_submission( int $form_id, string $status, array $action_results ): int {
		$submission_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Submission_Post_Type::POST_TYPE,
				'post_status' => $status,
				'post_title'  => 'Submission',
			)
		);
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, $form_id );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, '2026-10-01 12:00:00' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, 'Request Quote' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, 'https://example.org/quote/' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, $action_results );
		update_post_meta( $submission_id, Meta_Keys::TOKEN, 'secret-bearer-token' );
		update_post_meta( $submission_id, Meta_Keys::IP_HASH, 'secret-ip-hash' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID, 'secret-client-id' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, array( 'secret' => 'value' ) );

		return $submission_id;
	}
}
