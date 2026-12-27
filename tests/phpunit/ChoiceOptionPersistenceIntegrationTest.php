<?php
/** Choice option persistence boundary tests. */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Choice_Option_Persistence_Validator;

final class ChoiceOptionPersistenceIntegrationTest extends WP_UnitTestCase {
	use Rendered_Generation;

	public function test_distinct_recovered_values_keep_summaries_and_visibility_unambiguous(): void {
		add_filter( 'pre_wp_mail', '__return_true' );
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => wp_slash(
					'<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultValue":"professional","options":[{"label":"Basic","value":"option-1"},{"label":"Professional","value":"professional"}]} /-->'
						. '<!-- wp:pwforms/textfield {"fieldKey":"professional_note","label":"Professional note","defaultValue":"professional branch","visibilityCondition":"=%plan% == \"professional\""} /-->'
						. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
				),
			)
		);

		foreach ( array( 'professional', 'option-1' ) as $value ) {
			$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
			$request->set_body_params(
				array(
					'form_id'          => $form_id,
					'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
					'values'           => array(
						'plan'              => $value,
						'professional_note' => 'forged branch value',
					),
				)
			);
			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		}
		remove_filter( 'pre_wp_mail', '__return_true' );

		$submission_ids = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 2,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);
		$this->assertCount( 2, $submission_ids );

		$professional_payload = get_post_meta( (int) $submission_ids[0], Meta_Keys::SUBMISSION_PAYLOAD, true );
		$basic_payload        = get_post_meta( (int) $submission_ids[1], Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( 'professional', $professional_payload['plan'] );
		$this->assertSame( 'forged branch value', $professional_payload['professional_note'] );
		$this->assertSame( 'option-1', $basic_payload['plan'] );
		$this->assertArrayNotHasKey( 'professional_note', $basic_payload );
		$this->assertStringContainsString( '<strong>Plan:</strong><br>professional', (string) get_post_field( 'post_content', (int) $submission_ids[0] ) );
		$this->assertStringContainsString( '<strong>Plan:</strong><br>option-1', (string) get_post_field( 'post_content', (int) $submission_ids[1] ) );
	}

	public function test_registered_rest_boundary_rejects_duplicate_content_and_preserves_the_form(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$original = '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"label":"Basic","value":"basic"},{"label":"Pro","value":"pro"}]} /-->';
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => 'pwforms_form',
				'post_status'  => 'draft',
				'post_content' => $original,
			)
		);
		$request  = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id );
		$request->set_param( 'id', $form_id );
		$request->set_param( 'status', 'publish' );
		$request->set_param(
			'content',
			array(
				'raw' => '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"label":"Basic","value":"same"},{"label":"Pro","value":"same"}]} /-->',
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_duplicate_choice_value', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
	}

	public function test_rejects_nested_duplicate_values_without_rewriting_authored_content(): void {
		$content = serialize_block(
			array(
				'blockName'    => 'pwforms/page',
				'attrs'        => array( 'pageIndex' => 0 ),
				'innerBlocks'  => array(
					array(
						'blockName'    => 'pwforms/radio-buttons',
						'attrs'        => array(
							'label'   => 'Plan',
							'options' => array(
								array(
									'label' => 'Basic',
									'value' => ' option-1 ',
								),
								array(
									'label' => 'Pro',
									'value' => 'option-1',
								),
							),
						),
						'innerBlocks'  => array(),
						'innerHTML'    => '',
						'innerContent' => array(),
					),
				),
				'innerHTML'    => '',
				'innerContent' => array( null ),
			)
		);
		$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
		$request->set_param( 'content', array( 'raw' => $content ) );

		$result = ( new Choice_Option_Persistence_Validator() )->validate_request( (object) array(), $request );

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_duplicate_choice_value', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'Plan', $result->get_error_message() );
		$this->assertStringContainsString( 'options 1, 2', $result->get_error_message() );
		$this->assertStringContainsString( ' option-1 ', $content );
	}

	public function test_rejects_incomplete_rows_instead_of_persisting_invisible_choices(): void {
		$content = '<!-- wp:pwforms/multiple-checkboxes {"label":"Topics","options":[{"label":"One","value":"one"},{"label":"Blank","value":""},{"label":"","value":"hidden"},{"label":"Two","value":"two"}]} /-->';
		$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
		$request->set_param( 'content', array( 'raw' => $content ) );
		$prepared = (object) array();

		$result = ( new Choice_Option_Persistence_Validator() )->validate_request( $prepared, $request );

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_incomplete_choice_option', $result->get_error_code() );
		$this->assertStringContainsString( 'option 2', $result->get_error_message() );
		$this->assertStringContainsString( 'submitted value', $result->get_error_message() );
	}

	public function test_registered_rest_boundary_rejects_blank_label_and_preserves_existing_content_status_and_defaults(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$original = '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultMode":"option","defaultValue":"pro","options":[{"label":"Basic","value":"basic"},{"label":"Pro","value":"pro"}]} /-->';
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => 'pwforms_form',
				'post_status'  => 'publish',
				'post_content' => $original,
			)
		);
		$request  = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id );
		$request->set_param( 'id', $form_id );
		$request->set_param( 'status', 'draft' );
		$request->set_param(
			'content',
			array(
				'raw' => '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultMode":"option","defaultValue":"pro","options":[{"label":"Basic","value":"basic"},{"label":"","value":"pro"}]} /-->',
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_incomplete_choice_option', $response->get_data()['code'] );
		$this->assertSame( 'publish', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
	}

	/**
	 * @dataProvider invalid_autosave_choice_provider
	 */
	public function test_autosave_route_rejects_invalid_choices_without_mutating_parent_or_revisions( string $invalid, string $code ): void {
		$administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other_user    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $administrator );
		$original = '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultMode":"option","defaultValue":"pro","options":[{"label":"Basic","value":"basic"},{"label":"Pro","value":"pro"}]} /-->';
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_author'  => $administrator,
				'post_content' => $original,
			)
		);
		update_post_meta( $form_id, '_edit_lock', time() . ':' . $other_user );

		$valid = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id . '/autosaves' );
		$valid->set_param( 'id', $form_id );
		$valid->set_param(
			'content',
			array(
				'raw' => '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Valid autosave","defaultMode":"option","defaultValue":"pro","options":[{"label":"Basic","value":"basic"},{"label":"Pro","value":"pro"}]} /-->',
			)
		);
		$this->assertSame( 200, rest_do_request( $valid )->get_status() );

		$revision_ids = array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) );
		$this->assertNotEmpty( $revision_ids );
		$revision_content = array_map(
			static fn( int $revision_id ): string => (string) get_post_field( 'post_content', $revision_id ),
			$revision_ids
		);
		$request          = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id . '/autosaves' );
		$request->set_param( 'id', $form_id );
		$request->set_param( 'content', array( 'raw' => $invalid ) );
		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( 'publish', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertSame( $revision_ids, array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) ) );
		$this->assertSame(
			$revision_content,
			array_map(
				static fn( int $revision_id ): string => (string) get_post_field( 'post_content', $revision_id ),
				$revision_ids
			)
		);
	}

	/** @return array<string, array{string, string}> */
	public static function invalid_autosave_choice_provider(): array {
		return array(
			'blank label'     => array(
				'<!-- wp:pwforms/radio-buttons {"label":"Plan","defaultValue":"pro","options":[{"label":"Basic","value":"basic"},{"label":"","value":"pro"}]} /-->',
				'pwforms_incomplete_choice_option',
			),
			'blank value'     => array(
				'<!-- wp:pwforms/dropdown {"label":"Country","defaultValue":"ch","options":[{"label":"Switzerland","value":"ch"},{"label":"Germany","value":""}]} /-->',
				'pwforms_incomplete_choice_option',
			),
			'duplicate value' => array(
				'<!-- wp:pwforms/multiple-checkboxes {"label":"Topics","options":[{"label":"One","value":"same"},{"label":"Two","value":"same"}]} /-->',
				'pwforms_duplicate_choice_value',
			),
		);
	}

	public function test_rest_boundary_uses_unicode_whitespace_parity_for_completeness_and_duplicates(): void {
		$validator = new Choice_Option_Persistence_Validator();
		$blank     = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
		$blank->set_param(
			'content',
			array( 'raw' => '<!-- wp:pwforms/radio-buttons {"label":"Plan","options":[{"label":"\u00a0\u2003","value":"hidden"}]} /-->' )
		);
		$duplicate = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
		$duplicate->set_param(
			'content',
			array( 'raw' => '<!-- wp:pwforms/dropdown {"label":"Country","options":[{"label":"One","value":"same\u00a0value"},{"label":"Two","value":"same value"}]} /-->' )
		);

		$blank_result     = $validator->validate_request( (object) array(), $blank );
		$duplicate_result = $validator->validate_request( (object) array(), $duplicate );

		$this->assertWPError( $blank_result );
		$this->assertSame( 'pwforms_incomplete_choice_option', $blank_result->get_error_code() );
		$this->assertWPError( $duplicate_result );
		$this->assertSame( 'pwforms_duplicate_choice_value', $duplicate_result->get_error_code() );
	}
}
