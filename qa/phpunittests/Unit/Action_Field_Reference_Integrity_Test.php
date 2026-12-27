<?php
/**
 * Pure action field-reference integrity tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Actions\Action_Field_Reference_Integrity;

final class Action_Field_Reference_Integrity_Test extends TestCase {

	private const FIRST_ID  = '11111111-1111-4111-8111-111111111111';
	private const SECOND_ID = '22222222-2222-4222-8222-222222222222';

	public function test_optional_direct_reference_is_cleared_but_required_reference_is_preserved_and_diagnosed(): void {
		$result = ( new Action_Field_Reference_Integrity() )->reconcile(
			array(
				$this->action(
					'consumer',
					array(
						'optionalField' => 'deleted',
						'requiredField' => 'deleted',
					)
				),
			),
			$this->definitions(),
			$this->fields()
		);

		$this->assertSame( '', $result['actions'][0]['settings']['optionalField'] );
		$this->assertSame( 'deleted', $result['actions'][0]['settings']['requiredField'] );
		$this->assertSame( 'optionalField', $result['repairs'][0]['controlKey'] );
		$this->assertSame( 'action_field_reference_missing', $result['diagnostics'][0]['code'] );
		$this->assertSame( 'requiredField', $result['diagnostics'][0]['controlKey'] );
	}

	public function test_incompatible_required_reference_and_stale_templates_and_requirement_are_all_diagnosed_without_mutation(): void {
		$action                = $this->action(
			'consumer',
			array(
				'optionalField' => '',
				'requiredField' => 'name',
				'template'      => 'Hello %Deleted field%',
				'rows'          => array(
					array(
						'key'   => 'X-Test',
						'value' => '(=%Gone%)',
					),
				),
			)
		);
		$action['requirement'] = '=%Missing% == "yes"';

		$result = ( new Action_Field_Reference_Integrity() )->reconcile(
			array( $action ),
			$this->definitions(),
			$this->fields()
		);

		$this->assertSame( $action, $result['actions'][0] );
		$this->assertSame(
			array(
				'action_field_reference_missing',
				'action_field_reference_incompatible',
				'action_field_reference_missing',
				'action_field_reference_missing',
			),
			array_column( $result['diagnostics'], 'code' )
		);
		$this->assertSame(
			array( 'requirement', 'requiredField', 'template', 'rows' ),
			array_column( $result['diagnostics'], 'controlKey' )
		);
	}

	public function test_direct_output_reference_is_valid_only_after_its_unique_producer_and_reorder_exposes_it(): void {
		$producer = $this->action( 'producer', array( 'outputName' => 'Generated email' ) );
		$consumer = $this->action(
			'consumer',
			array(
				'optionalField' => '',
				'requiredField' => 'generated-email',
			),
			self::SECOND_ID
		);
		$service  = new Action_Field_Reference_Integrity();

		$valid = $service->reconcile( array( $producer, $consumer ), $this->definitions(), $this->fields() );
		$stale = $service->reconcile( array( $consumer, $producer ), $this->definitions(), $this->fields() );

		$this->assertSame( array(), $valid['diagnostics'] );
		$this->assertSame( 'action_field_reference_missing', $stale['diagnostics'][0]['code'] );
		$this->assertSame( 'generated-email', $stale['diagnostics'][0]['reference'] );
	}

	public function test_direct_output_reference_with_duplicate_prior_owners_remains_ambiguous(): void {
		$first    = $this->action( 'producer', array( 'outputName' => 'Generated email' ) );
		$second   = $this->action( 'producer', array( 'outputName' => 'Generated email' ), self::SECOND_ID );
		$consumer = $this->action(
			'consumer',
			array(
				'optionalField' => '',
				'requiredField' => 'generated-email',
			),
			'33333333-3333-4333-8333-333333333333'
		);

		$result = ( new Action_Field_Reference_Integrity() )->reconcile(
			array( $first, $second, $consumer ),
			$this->definitions(),
			$this->fields()
		);

		$this->assertSame( 'action_field_reference_ambiguous', $result['diagnostics'][0]['code'] );
		$this->assertSame( 'generated-email', $result['diagnostics'][0]['reference'] );
	}

	public function test_copy_does_not_steal_a_mapping_and_ambiguous_descriptors_fail_closed(): void {
		$action  = $this->action(
			'consumer',
			array(
				'optionalField' => '',
				'requiredField' => 'email',
			)
		);
		$service = new Action_Field_Reference_Integrity();

		$copy      = $service->reconcile(
			array( $action ),
			$this->definitions(),
			array_merge(
				$this->fields(),
				array(
					array(
						'key'       => 'email-2',
						'label'     => 'Email',
						'inputType' => 'email',
					),
				)
			)
		);
		$ambiguous = $service->reconcile(
			array( $action ),
			$this->definitions(),
			array_merge(
				$this->fields(),
				array(
					array(
						'key'       => 'email',
						'label'     => 'Copied email',
						'inputType' => 'email',
					),
				)
			)
		);

		$this->assertSame( array(), $copy['diagnostics'] );
		$this->assertSame( 'email', $copy['actions'][0]['settings']['requiredField'] );
		$this->assertSame( 'action_field_reference_ambiguous', $ambiguous['diagnostics'][0]['code'] );
	}

	public function test_unavailable_provider_settings_are_preserved_without_guessing_extension_semantics(): void {
		$actions = array( $this->action( 'unavailable', array( 'mappedField' => 'deleted' ) ) );

		$result = ( new Action_Field_Reference_Integrity() )->reconcile(
			$actions,
			$this->definitions(),
			array()
		);

		$this->assertSame( $actions, $result['actions'] );
		$this->assertSame( array(), $result['diagnostics'] );
		$this->assertSame( array(), $result['repairs'] );
	}

	public function test_missing_required_declaration_does_not_infer_optional_extension_semantics(): void {
		$definitions = $this->definitions();
		unset( $definitions['consumer']['controls'][0]['required'] );

		$result = ( new Action_Field_Reference_Integrity() )->reconcile(
			array(
				$this->action(
					'consumer',
					array(
						'optionalField' => 'deleted',
						'requiredField' => 'email',
					)
				),
			),
			$definitions,
			$this->fields()
		);

		$this->assertSame( 'deleted', $result['actions'][0]['settings']['optionalField'] );
		$this->assertSame( array(), $result['repairs'] );
		$this->assertSame( 'optionalField', $result['diagnostics'][0]['controlKey'] );
	}

	public function test_runtime_namespace_precedence_keeps_exact_keys_and_details_but_rejects_duplicate_output_owners(): void {
		$first                   = $this->action( 'producer', array( 'outputName' => 'Shared result' ) );
		$second                  = $this->action( 'producer', array( 'outputName' => 'Shared result' ), '33333333-3333-4333-8333-333333333333' );
		$consumer                = $this->action(
			'consumer',
			array(
				'optionalField' => '',
				'requiredField' => 'email',
				'template'      => '%Email% %Page Title% %Shared result%',
				'rows'          => array(),
			),
			'44444444-4444-4444-8444-444444444444'
		);
		$consumer['requirement'] = '=%Page URL% != ""';

		$result = ( new Action_Field_Reference_Integrity() )->reconcile(
			array( $first, $second, $consumer ),
			$this->definitions(),
			array_merge(
				$this->fields(),
				array(
					array(
						'key'       => 'email-2',
						'label'     => 'Email',
						'inputType' => 'email',
					),
				)
			)
		);

		$this->assertCount( 1, $result['diagnostics'] );
		$this->assertSame( 'template', $result['diagnostics'][0]['controlKey'] );
		$this->assertSame( 'Shared result', $result['diagnostics'][0]['reference'] );
		$this->assertSame( 'action_field_reference_ambiguous', $result['diagnostics'][0]['code'] );
	}

	public function test_authoritative_direct_field_key_wins_over_a_colliding_prior_output(): void {
		$producer = $this->action( 'producer', array( 'outputName' => 'Status' ) );
		$consumer = $this->action(
			'consumer',
			array(
				'optionalField' => '',
				'requiredField' => 'status',
				'template'      => '',
				'rows'          => array(),
			)
		);

		$result = ( new Action_Field_Reference_Integrity() )->reconcile(
			array( $producer, $consumer ),
			$this->definitions(),
			array(
				array(
					'key'       => 'status',
					'label'     => 'Status',
					'inputType' => 'email',
				),
			)
		);

		$this->assertSame( array(), $result['diagnostics'] );
		$this->assertSame( 'status', $result['actions'][1]['settings']['requiredField'] );
	}

	public function test_password_placeholders_are_valid_only_for_explicitly_sensitive_controls(): void {
		$definitions                           = $this->definitions();
		$definitions['consumer']['controls'][] = array(
			'key'                   => 'sensitiveTemplate',
			'type'                  => 'textarea',
			'label'                 => 'Sensitive template',
			'placeholders'          => true,
			'sensitivePlaceholders' => true,
		);
		$action                                = $this->action(
			'consumer',
			array(
				'optionalField'     => '',
				'requiredField'     => 'email',
				'template'          => '%Password%',
				'sensitiveTemplate' => '%Password%',
			)
		);
		$fields                                = array_merge(
			$this->fields(),
			array(
				array(
					'key'       => 'password',
					'label'     => 'Password',
					'inputType' => 'password',
				),
			)
		);

		$result = ( new Action_Field_Reference_Integrity() )->reconcile( array( $action ), $definitions, $fields );

		$this->assertCount( 1, $result['diagnostics'] );
		$this->assertSame( 'template', $result['diagnostics'][0]['controlKey'] );
		$this->assertSame( 'Password', $result['diagnostics'][0]['reference'] );
	}

	public function test_hidden_sensitive_control_does_not_require_a_stale_password_reference(): void {
		$definitions                           = $this->definitions();
		$definitions['consumer']['controls'][] = array(
			'key'                   => 'sensitiveTemplate',
			'type'                  => 'textarea',
			'label'                 => 'Sensitive template',
			'placeholders'          => true,
			'sensitivePlaceholders' => true,
			'visibleWhen'           => array(
				'key'      => 'mode',
				'operator' => '=',
				'value'    => 'raw',
			),
		);
		$fields                                = array_merge(
			$this->fields(),
			array(
				array(
					'key'       => 'password',
					'label'     => 'Password',
					'inputType' => 'password',
				),
			)
		);
		$service                               = new Action_Field_Reference_Integrity();

		$hidden  = $service->reconcile(
			array(
				$this->action(
					'consumer',
					array(
						'optionalField'     => '',
						'requiredField'     => 'email',
						'mode'              => 'json',
						'sensitiveTemplate' => '%Missing Password%',
					)
				),
			),
			$definitions,
			$fields
		);
		$visible = $service->reconcile(
			array(
				$this->action(
					'consumer',
					array(
						'optionalField'     => '',
						'requiredField'     => 'email',
						'mode'              => 'raw',
						'sensitiveTemplate' => '%Missing Password%',
					)
				),
			),
			$definitions,
			$fields
		);

		$this->assertSame( array(), $hidden['diagnostics'] );
		$this->assertSame( 'action_field_reference_missing', $visible['diagnostics'][0]['code'] );
	}

	/** @return array<string, array<string, mixed>> */
	private function definitions(): array {
		return array(
			'producer' => array(
				'controls' => array(
					array(
						'key'   => 'outputName',
						'type'  => 'output_name',
						'label' => 'Output',
					),
				),
				'outputs'  => array(
					'value' => array(
						'nameSetting' => 'outputName',
						'type'        => 'email',
					),
				),
			),
			'consumer' => array(
				'blocking' => true,
				'controls' => array(
					array(
						'key'        => 'optionalField',
						'type'       => 'field',
						'label'      => 'Optional',
						'inputTypes' => array( 'email' ),
						'required'   => false,
					),
					array(
						'key'        => 'requiredField',
						'type'       => 'field',
						'label'      => 'Required',
						'inputTypes' => array( 'email' ),
						'required'   => true,
					),
					array(
						'key'          => 'template',
						'type'         => 'text',
						'label'        => 'Template',
						'placeholders' => true,
						'formulas'     => true,
					),
					array(
						'key'               => 'rows',
						'type'              => 'key_value',
						'label'             => 'Rows',
						'valuePlaceholders' => true,
						'formulas'          => true,
					),
				),
				'outputs'  => array(),
			),
		);
	}

	/** @return array<int, array<string, string>> */
	private function fields(): array {
		return array(
			array(
				'key'       => 'email',
				'label'     => 'Email',
				'inputType' => 'email',
			),
			array(
				'key'       => 'name',
				'label'     => 'Name',
				'inputType' => 'text',
			),
		);
	}

	/** @param array<string, mixed> $settings */
	private function action( string $type, array $settings, string $id = self::FIRST_ID ): array {
		return array(
			'id'          => $id,
			'type'        => $type,
			'requirement' => '',
			'settings'    => $settings,
		);
	}
}
