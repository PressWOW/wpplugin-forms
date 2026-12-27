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
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

final class AbilitiesIntegrationTest extends WP_UnitTestCase {

	private int $admin_id;
	private int $editor_id;
	private int $subscriber_id;

	public function set_up(): void {
		parent::set_up();

		$this->admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor_id     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	public function test_abilities_category_and_read_only_abilities_are_registered(): void {
		$registrar = Plugin::instance()->get_service( 'abilities_registrar' );
		self::assertInstanceOf( Abilities_Registrar::class, $registrar );

		$category = wp_get_ability_category( Abilities_Registrar::CATEGORY_SLUG );
		self::assertNotNull( $category );

		$expected_caps = array(
			'presswow-forms/list-forms'       => array( 'edit_posts' ),
			'presswow-forms/get-form-schema'  => array( 'edit_posts' ),
			'presswow-forms/list-submissions' => array( 'manage_options' ),
		);

		wp_set_current_user( $this->admin_id );
		$admin_filtered = wp_get_abilities( array( 'has_required_capabilities' => true ) );

		wp_set_current_user( $this->editor_id );
		$editor_filtered = wp_get_abilities( array( 'has_required_capabilities' => true ) );
		self::assertArrayHasKey( 'presswow-forms/list-forms', $editor_filtered );
		self::assertArrayHasKey( 'presswow-forms/get-form-schema', $editor_filtered );
		self::assertArrayNotHasKey( 'presswow-forms/list-submissions', $editor_filtered );

		foreach ( $expected_caps as $name => $caps ) {
			self::assertArrayHasKey( $name, $admin_filtered );

			$ability = wp_get_ability( $name );
			self::assertNotNull( $ability );
			self::assertSame( Abilities_Registrar::CATEGORY_SLUG, $ability->get_category() );
			self::assertSame( $caps, $ability->get_required_capabilities() );
			self::assertTrue( (bool) $ability->get_meta_item( 'public', false ) );
			self::assertTrue( (bool) $ability->get_meta_item( 'show_in_rest', false ) );
		}
	}

	public function test_list_forms_and_get_schema_enforce_capabilities_and_return_expected_data(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Contact Us',
				'post_author'  => $this->admin_id,
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Work Email","inputType":"email","validationRules":[{"id":"11111111-1111-4111-8111-111111111111","type":"required"}]} /--><!-- wp:pwforms/textfield {"label":"Password","inputType":"password","defaultValue":"top-secret"} /-->',
			)
		);
		$context = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'private',
				'post_author' => $this->admin_id,
				'post_title'  => 'Admin Private Context',
			)
		);

		$list_ability   = wp_get_ability( 'presswow-forms/list-forms' );
		$schema_ability = wp_get_ability( 'presswow-forms/get-form-schema' );
		self::assertNotNull( $list_ability );
		self::assertNotNull( $schema_ability );

		wp_set_current_user( $this->subscriber_id );
		self::assertWPError( $list_ability->execute() );
		self::assertWPError( $schema_ability->execute( array( 'form_id' => $form_id ) ) );

		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author_id );
		self::assertWPError( $list_ability->execute( array( 'context_post_id' => $context ) ) );
		self::assertWPError( $schema_ability->execute( array( 'form_id' => $form_id ) ) );

		wp_set_current_user( $this->editor_id );
		$listed = $list_ability->execute();
		self::assertIsArray( $listed );
		self::assertContains( $form_id, wp_list_pluck( $listed['forms'], 'id' ) );

		$missing_context = $list_ability->execute( array( 'context_post_id' => 99999999 ) );
		self::assertWPError( $missing_context );
		self::assertSame( 'presswow_forms_context_not_found', $missing_context->get_error_code() );

		$missing_form = $schema_ability->execute( array( 'form_id' => 99999999 ) );
		self::assertWPError( $missing_form );
		self::assertSame( 'presswow_forms_form_not_found', $missing_form->get_error_code() );

		$schema = $schema_ability->execute( array( 'form_id' => $form_id ) );
		self::assertIsArray( $schema );
		self::assertSame( $form_id, $schema['form_id'] );
		self::assertSame( 'Contact Us', $schema['title'] );
		self::assertCount( 2, $schema['fields'] );
		self::assertSame( 'email', $schema['fields'][0]['input_type'] );
		self::assertTrue( $schema['fields'][0]['required'] );
		self::assertSame( 'password', $schema['fields'][1]['input_type'] );
		self::assertArrayNotHasKey( 'defaultValue', $schema['fields'][1] );
	}

	public function test_list_submissions_requires_manage_options_and_excludes_sensitive_meta(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Quote Form',
			)
		);

		$submission_id = self::factory()->post->create(
			array(
				'post_type'   => Submission_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Submission #1',
			)
		);
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, $form_id );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, '2026-10-01 12:00:00' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, 'Request Quote' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, 'https://example.org/quote/' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMAIL_SENT, '1' );
		update_post_meta( $submission_id, Meta_Keys::TOKEN, 'secret-bearer-token' );
		update_post_meta( $submission_id, Meta_Keys::IP_HASH, 'secret-ip-hash' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID, 'secret-client-id' );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, array( 'secret' => 'value' ) );

		$ability = wp_get_ability( 'presswow-forms/list-submissions' );
		self::assertNotNull( $ability );

		wp_set_current_user( $this->editor_id );
		self::assertWPError( $ability->execute() );

		wp_set_current_user( $this->admin_id );
		$missing_form = $ability->execute( array( 'form_id' => 99999999 ) );
		self::assertWPError( $missing_form );
		self::assertSame( 'presswow_forms_form_not_found', $missing_form->get_error_code() );

		$result = $ability->execute( array( 'form_id' => $form_id ) );
		self::assertIsArray( $result );
		self::assertCount( 1, $result['submissions'] );

		$entry = $result['submissions'][0];
		self::assertSame( $submission_id, $entry['id'] );
		self::assertSame( $form_id, $entry['form_id'] );
		self::assertSame( 'Request Quote', $entry['page_title'] );
		self::assertSame( 'https://example.org/quote/', $entry['page_url'] );
		self::assertTrue( $entry['email_sent'] );
		self::assertArrayNotHasKey( 'token', $entry );
		self::assertArrayNotHasKey( 'ip_hash', $entry );
		self::assertArrayNotHasKey( 'client_id', $entry );
		self::assertArrayNotHasKey( 'payload', $entry );
	}
}
