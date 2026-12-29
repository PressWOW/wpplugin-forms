<?php
/**
 * Server visibility evaluator integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Visibility\Visibility_Evaluator;

final class VisibilityEvaluatorIntegrationTest extends Integration_Test_Case {

	public function test_conditions_are_ordered_ancestor_aware_and_fail_closed(): void {
		$blocks = array(
			$this->field( 'gate', 'Gate' ),
			array(
				'blockName'   => 'core/group',
				'attrs'       => array( 'visibilityCondition' => '=(%gate% == "yes" && toLower("OK") == "ok")' ),
				'innerBlocks' => array( $this->field( 'child', 'Child', '=true' ) ),
			),
			$this->field( 'invalid', 'Invalid', '=%invalid% == "x"' ),
			$this->field( 'later', 'Later', '=isEmpty(%child%)' ),
		);
		$schema    = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$evaluator = new Visibility_Evaluator();

		$hidden = $evaluator->evaluate_blocks(
			$blocks,
			$schema,
			array( 'gate' => 'no', 'child' => 'forged', 'invalid' => 'forged' ),
			array(),
			$this->normalizer()
		);
		$this->assertTrue( $hidden->is_field_visible( 'gate' ) );
		$this->assertFalse( $hidden->is_field_visible( 'child' ) );
		$this->assertFalse( $hidden->is_field_visible( 'invalid' ) );
		$this->assertTrue( $hidden->is_field_visible( 'later' ) );
		$this->assertSame( '', $hidden->expression_values()['child'] );
		$this->assertContains( 'formula_self_reference', array_filter( $hidden->errors() ) );

		$shown = $evaluator->evaluate_blocks( $blocks, $schema, array( 'gate' => 'yes', 'child' => 'kept' ), array(), $this->normalizer() );
		$this->assertTrue( $shown->is_field_visible( 'child' ) );
		$this->assertFalse( $shown->is_field_visible( 'later' ) );
		$this->assertSame( 'kept', $shown->expression_values()['child'] );
	}

	public function test_pages_lists_and_legacy_forms_evaluate_deterministically(): void {
		$blocks = array(
			array(
				'blockName'   => 'pwforms/page',
				'attrs'       => array( 'pageKey' => 'first' ),
				'innerBlocks' => array(
					array(
						'blockName' => 'pwforms/multiple-checkboxes',
						'attrs'     => array(
							'fieldKey' => 'topics',
							'label'    => 'Topics',
							'options'  => array(
								array( 'label' => 'Events', 'value' => 'events' ),
								array( 'label' => 'News', 'value' => 'news' ),
							),
						),
					),
				),
			),
			array(
				'blockName' => 'pwforms/page',
				'attrs'     => array( 'pageKey' => 'empty', 'visibilityCondition' => '=contains(%topics%, "events")' ),
			),
		);
		$schema    = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$evaluator = new Visibility_Evaluator();

		$shown = $evaluator->evaluate_blocks( $blocks, $schema, array( 'topics' => array( 'events' ) ), array(), $this->normalizer() );
		$this->assertSame( array( 0 => true, 1 => true ), $shown->pages() );
		$this->assertFalse( $evaluator->evaluate_blocks( $blocks, $schema, array( 'topics' => array( 'news' ) ), array(), $this->normalizer() )->is_page_visible( 1 ) );

		$single = array( $this->field( 'name', 'Name' ) );
		$this->assertSame( array( 0 => true ), $evaluator->evaluate_blocks( $single, ( new Form_Schema_Parser() )->parse_blocks( $single ) )->pages() );
	}

	public function test_unknown_forward_non_boolean_clock_and_label_conditions_fail_closed(): void {
		$blocks = array(
			array(
				'blockName' => 'pwforms/radio-buttons',
				'attrs'     => array( 'fieldKey' => 'country', 'label' => 'Country', 'options' => array( array( 'label' => 'Switzerland', 'value' => 'ch' ) ) ),
			),
			$this->field( 'stored-value', 'Stored value', '=%country% == "ch"' ),
			$this->field( 'display-label', 'Display label', '=%country% == "Switzerland"' ),
			$this->field( 'unknown', 'Unknown', '=%missing% == "x"' ),
			$this->field( 'forward', 'Forward', '=%later% == "x"' ),
			$this->field( 'non-boolean', 'Non boolean', '=1' ),
			$this->field( 'clock', 'Clock', '=today() == "2026-01-01"' ),
			$this->field( 'later', 'Later' ),
		);
		$result = ( new Visibility_Evaluator() )->evaluate_blocks(
			$blocks,
			( new Form_Schema_Parser() )->parse_blocks( $blocks ),
			array( 'country' => 'ch' ),
			array(),
			$this->normalizer()
		);

		$this->assertTrue( $result->is_field_visible( 'stored-value' ) );
		foreach ( array( 'display-label', 'unknown', 'forward', 'non-boolean', 'clock' ) as $hidden ) {
			$this->assertFalse( $result->is_field_visible( $hidden ), $hidden );
		}
		$errors = array_filter( $result->errors() );
		$this->assertContains( 'formula_unknown_variable', $errors );
		$this->assertContains( 'formula_forward_reference', $errors );
		$this->assertContains( 'formula_invalid_result_type', $errors );
		$this->assertContains( 'formula_unknown_function', $errors );
	}

	public function test_submission_mode_does_not_resurrect_unchecked_authored_checkbox_defaults(): void {
		$blocks = array(
			array( 'blockName' => 'pwforms/single-checkbox', 'attrs' => array( 'fieldKey' => 'consent', 'label' => 'Consent', 'value' => 'yes', 'defaultChecked' => true ) ),
			$this->field( 'single-dep', 'Single dep', '=%consent% == "yes"' ),
			array( 'blockName' => 'pwforms/multiple-checkboxes', 'attrs' => array( 'fieldKey' => 'topics', 'label' => 'Topics', 'options' => array( array( 'label' => 'Events', 'value' => 'events', 'defaultChecked' => true ) ) ) ),
			$this->field( 'multi-dep', 'Multi dep', '=contains(%topics%, "events")' ),
		);
		$schema    = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$evaluator = new Visibility_Evaluator();

		$initial   = $evaluator->evaluate_blocks( $blocks, $schema, array(), array(), $this->normalizer() );
		$submitted = $evaluator->evaluate_blocks( $blocks, $schema, array(), array(), $this->normalizer(), false );

		$this->assertTrue( $initial->is_field_visible( 'single-dep' ) );
		$this->assertTrue( $initial->is_field_visible( 'multi-dep' ) );
		$this->assertFalse( $submitted->is_field_visible( 'single-dep' ) );
		$this->assertFalse( $submitted->is_field_visible( 'multi-dep' ) );
		$this->assertSame( '', $submitted->expression_values()['consent'] );
		$this->assertSame( array(), $submitted->expression_values()['topics'] );
	}

	public function test_evaluate_form_resolves_synced_pattern_visibility_conditions(): void {
		$pattern_id = (int) self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => wp_slash(
					'<!-- wp:pwforms/textfield {"fieldKey":"toggle","label":"Toggle"} /-->'
					. '<!-- wp:group {"visibilityCondition":"=%toggle% == \"show\""} -->'
					. '<div class="wp-block-group"><!-- wp:pwforms/textfield {"fieldKey":"secret","label":"Secret"} /--></div>'
					. '<!-- /wp:group -->'
				),
			)
		);
		$form_id   = $this->create_form( sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ) );
		$evaluator = new Visibility_Evaluator();

		$hidden = $evaluator->evaluate_form( $form_id, array( 'toggle' => 'hide', 'secret' => 'dropped' ), array(), $this->normalizer(), false );
		$shown  = $evaluator->evaluate_form( $form_id, array( 'toggle' => 'show', 'secret' => 'visible' ), array(), $this->normalizer(), false );

		$this->assertFalse( $hidden->is_field_visible( 'secret' ) );
		$this->assertSame( '', $hidden->expression_values()['secret'] );
		$this->assertTrue( $shown->is_field_visible( 'secret' ) );
		$this->assertSame( 'visible', $shown->expression_values()['secret'] );
	}

	private function normalizer(): callable {
		return array( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ), 'normalize_field_value' );
	}

	/** @return array<string, mixed> */
	private function field( string $key, string $label, string $condition = '' ): array {
		$attrs = array( 'fieldKey' => $key, 'label' => $label );
		if ( '' !== $condition ) {
			$attrs['visibilityCondition'] = $condition;
		}
		return array( 'blockName' => 'pwforms/textfield', 'attrs' => $attrs );
	}
}
