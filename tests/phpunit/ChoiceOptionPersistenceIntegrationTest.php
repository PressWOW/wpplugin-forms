<?php
/**
 * Choice option persistence boundary integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Choice_Option_Persistence_Validator;

final class ChoiceOptionPersistenceIntegrationTest extends Integration_Test_Case {

	public function test_distinct_option_values_keep_submissions_and_visibility_unambiguous(): void {
		$this->capture_wp_mail();
		$form_id = $this->create_form(
			wp_slash(
				'<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultValue":"professional","options":[{"label":"Basic","value":"option-1"},{"label":"Professional","value":"professional"}]} /-->'
				. '<!-- wp:pwforms/textfield {"fieldKey":"professional_note","label":"Professional note","defaultValue":"professional branch","visibilityCondition":"=%plan% == \"professional\""} /-->'
				. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			)
		);

		foreach ( array( 'professional', 'option-1' ) as $value ) {
			$res = $this->dispatch_rest(
				'POST',
				'/pwforms/v1/submissions',
				array(
					'form_id'          => $form_id,
					'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
					'values'           => array(
						'plan'              => $value,
						'professional_note' => 'branch value',
					),
				)
			);
			$this->assertSame( 200, $res->get_status() );
		}

		$ids = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 2,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);
		$this->assertCount( 2, $ids );

		$pro_payload   = get_post_meta( (int) $ids[0], Meta_Keys::SUBMISSION_PAYLOAD, true );
		$basic_payload = get_post_meta( (int) $ids[1], Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( 'professional', $pro_payload['plan'] );
		$this->assertSame( 'branch value', $pro_payload['professional_note'] );
		$this->assertSame( 'option-1', $basic_payload['plan'] );
		$this->assertArrayNotHasKey( 'professional_note', $basic_payload );
	}

	/** @dataProvider invalid_choice_provider */
	public function test_rest_and_autosave_reject_invalid_choices_without_mutating_form_or_revisions( string $invalid, string $expected_code ): void {
		$admin_id   = $this->create_user_with_role( 'administrator' );
		$other_user = $this->create_user_with_role( 'administrator' );
		$this->as_user( $admin_id );

		$original = '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultMode":"option","defaultValue":"pro","options":[{"label":"Basic","value":"basic"},{"label":"Pro","value":"pro"}]} /-->';
		$form_id  = $this->create_form( $original, array(), array( 'post_status' => 'publish', 'post_author' => $admin_id ) );
		update_post_meta( $form_id, '_edit_lock', time() . ':' . $other_user );

		$save = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id,
			array( 'status' => 'draft', 'content' => array( 'raw' => $invalid ) )
		);
		$this->assertSame( 400, $save->get_status() );
		$this->assertSame( $expected_code, $save->get_data()['code'] );
		$this->assertSame( 'publish', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );

		// Valid autosave establishes revision baseline, then invalid autosave leaves parent & revisions untouched.
		$valid_autosave = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id . '/autosaves',
			array( 'content' => array( 'raw' => str_replace( 'Plan', 'Updated Plan', $original ) ) )
		);
		$this->assertSame( 200, $valid_autosave->get_status() );
		$revs_before = array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) );

		$bad_autosave = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id . '/autosaves',
			array( 'content' => array( 'raw' => $invalid ) )
		);
		$this->assertSame( 400, $bad_autosave->get_status() );
		$this->assertSame( $expected_code, $bad_autosave->get_data()['code'] );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertSame( $revs_before, array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function invalid_choice_provider(): array {
		return array(
			'blank label'                 => array(
				'<!-- wp:pwforms/radio-buttons {"label":"Plan","options":[{"label":"Basic","value":"basic"},{"label":"","value":"pro"}]} /-->',
				'pwforms_incomplete_choice_option',
			),
			'blank value'                 => array(
				'<!-- wp:pwforms/dropdown {"label":"Country","options":[{"label":"Switzerland","value":"ch"},{"label":"Germany","value":""}]} /-->',
				'pwforms_incomplete_choice_option',
			),
			'unicode whitespace label'    => array(
				'<!-- wp:pwforms/radio-buttons {"label":"Plan","options":[{"label":"\u00a0\u2003","value":"hidden"}]} /-->',
				'pwforms_incomplete_choice_option',
			),
			'duplicate value'             => array(
				'<!-- wp:pwforms/multiple-checkboxes {"label":"Topics","options":[{"label":"One","value":"same"},{"label":"Two","value":"same"}]} /-->',
				'pwforms_duplicate_choice_value',
			),
			'unicode whitespace dup'      => array(
				'<!-- wp:pwforms/dropdown {"label":"Country","options":[{"label":"One","value":"same\u00a0value"},{"label":"Two","value":"same value"}]} /-->',
				'pwforms_duplicate_choice_value',
			),
			'nested page trimmed dup'     => array(
				'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/radio-buttons {"label":"Plan","options":[{"label":"Basic","value":" option-1 "},{"label":"Pro","value":"option-1"}]} /--><!-- /wp:pwforms/page -->',
				'pwforms_duplicate_choice_value',
			),
		);
	}

	public function test_validator_reports_400_status_without_rewriting_content(): void {
		$raw     = '<!-- wp:pwforms/multiple-checkboxes {"label":"Topics","options":[{"label":"One","value":"one"},{"label":"Blank","value":""}]} /-->';
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE );
		$request->set_param( 'content', array( 'raw' => $raw ) );

		$result = ( new Choice_Option_Persistence_Validator() )->validate_request( (object) array(), $request );
		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_incomplete_choice_option', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}
}
