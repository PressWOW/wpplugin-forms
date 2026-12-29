<?php
/**
 * Pure PHP formula-template, submission-detail precedence, and canonicalizer unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local test fixture.

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
use PressWOW\Forms\Services\Actions\Field_Bag;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Reference_Canonicalizer;
use PressWOW\Forms\Services\Formulas\Formula_Source_Catalog;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Template_Resolver;
use PressWOW\Forms\Services\Submission_Details;

final class FormulaTemplateUnitTest extends TestCase {

	protected function tearDown(): void {
		$GLOBALS['pwforms_unit_options'] = array();
		parent::tearDown();
	}

	/**
	 * @dataProvider shared_template_provider
	 *
	 * @param array<string, mixed> $fixture Shared fixture.
	 */
	public function test_shared_template_fixture( array $fixture ): void {
		$encode = true === ( $fixture['options']['encode'] ?? false );
		$strict = true === ( $fixture['options']['strictReferences'] ?? false );
		$result = ( new Template_Resolver() )->resolve(
			(string) ( $fixture['source'] ?? '' ),
			is_array( $fixture['variables'] ?? null ) ? $fixture['variables'] : array(),
			array(),
			$encode,
			$encode,
			true,
			$strict
		);

		$this->assertSame( $fixture['expected']['success'], $result->success, $fixture['name'] );
		$this->assertSame( $fixture['expected']['value'], $result->value, $fixture['name'] );
		$this->assertSame( $fixture['expected']['error'], $result->code, $fixture['name'] );
		$this->assertSame( $fixture['expected']['dependencies'], $result->dependencies, $fixture['name'] );
	}

	/**
	 * @dataProvider template_limit_provider
	 *
	 * @param array<string, mixed> $fixture Limit fixture.
	 */
	public function test_shared_template_limits( array $fixture ): void {
		$source = array_key_exists( 'source', $fixture )
			? (string) $fixture['source']
			: str_repeat( $fixture['sourceRepeat']['value'], $fixture['sourceRepeat']['count'] );
		$vars   = array();
		if ( array_key_exists( 'variablesRepeat', $fixture ) ) {
			$repeat                  = $fixture['variablesRepeat'];
			$vars[ $repeat['key'] ] = str_repeat( $repeat['value'], $repeat['count'] );
		}

		$result = ( new Template_Resolver() )->resolve( $source, $vars );
		$this->assertFalse( $result->success, $fixture['name'] );
		$this->assertSame( $fixture['error'], $result->code, $fixture['name'] );
	}

	public function test_template_resolution_edge_cases_and_action_context_snapshots(): void {
		$resolver = new Template_Resolver();

		$multi = $resolver->resolve(
			'Hello %Name%: (=toUpper(%Company%)) (=round(%Amount%, 1))',
			array( 'name' => 'Ada', 'company' => 'Acme', 'amount' => '2.25' ),
			array( 'name' => 'Name', 'company' => 'Company', 'amount' => 'Amount' )
		);
		$this->assertTrue( $multi->success );
		$this->assertSame( 'Hello Ada: ACME 2.3', $multi->value );
		$this->assertSame( array( 'name', 'company', 'amount' ), $multi->dependencies );

		$encoded = $resolver->resolve(
			'https://example.test/a%20b?q=(=%payload%)',
			array( 'payload' => '%name% (=1 + 2)', 'name' => 'Ada' ),
			array(),
			true,
			true
		);
		$this->assertSame( 'https://example.test/a%20b?q=%25name%25%20%28%3D1%20%2B%202%29', $encoded->value );

		$hex = $resolver->resolve( '%Ada%', array( 'ada' => 'Lovelace' ) );
		$this->assertSame( 'Lovelace', $hex->value );
		$this->assertSame( array( 'ada' ), $hex->dependencies );

		$dup = $resolver->resolve(
			'%Price%',
			array( 'first-price' => '10', 'second-price' => '20' ),
			array( 'first-price' => 'Price', 'second-price' => 'Price' )
		);
		$this->assertSame( '10', $dup->value );
		$this->assertSame( array( 'first-price' ), $dup->dependencies );

		$nbsp_id = "\u{00A0}Name\u{00A0}";
		$nbsp    = $resolver->resolve( '%' . $nbsp_id . '%', array( 'name' => 'Ada' ), array( 'name' => 'Name' ) );
		$this->assertTrue( $nbsp->success );
		$this->assertSame( '', $nbsp->value );
		$this->assertSame( array( $nbsp_id ), $nbsp->dependencies );

		$this->assertSame( 'formula_unknown_function', $resolver->resolve( 'Sent: (=today())', array() )->code );
		$this->assertSame( 'Value: 1e-7', $resolver->resolve( 'Value: (=1 / 10000000)', array() )->value );

		$injected = new Template_Resolver( new Formula_Engine(), new Formula_Source_Validator() );
		$context  = new Action_Context( 1, 2, array( 'quantity' => '3' ), array(), '', null, $injected );
		$this->assertSame( '=3 * 2', $context->resolve_template( '=%quantity% * 2' )->value );
		$this->assertSame( 'Double: 6', $context->resolve_template( 'Double: (=%quantity% * 2)' )->value );
		$this->assertSame(
			'Double: 8',
			$context->with_fields( Field_Bag::from_maps( array( 'quantity' => '4' ), array() ) )
				->resolve_template( 'Double: (=%quantity% * 2)' )->value
		);
		$this->assertSame( 'formula_unknown_function', $context->resolve_template( 'Value: (=unknown(1))' )->code );
	}

	public function test_action_context_resolves_submission_details_and_exact_key_precedence(): void {
		$GLOBALS['pwforms_unit_options']['date_format'] = 'j F Y';
		$GLOBALS['pwforms_unit_options']['time_format'] = 'H:i';

		$details = new Submission_Details( 'https://example.org/contact/', '2026-07-18 14:35:00', 'Contact' );
		$context = new Action_Context(
			1,
			2,
			array( 'source-url' => 'Submitted source field', 'name' => 'Ada' ),
			array( 'source-url' => 'Source URL', 'name' => 'Name' ),
			$details->source_url,
			$details
		);

		$plain = $context->resolve_template( '%source-url%|%Page Title%|%page URL%|%Source URL%|%Submission Date%|%Submission Time%' );
		$this->assertSame( 'Submitted source field|Contact|https://example.org/contact/|https://example.org/contact/|18 July 2026|14:35', $plain->value );
		$this->assertSame( array( 'source-url', 'Page Title', 'Page URL', 'Source URL', 'Submission Date', 'Submission Time' ), $plain->dependencies );
		$this->assertSame( '18 July 2026 14:35', $details->display_rows()[2]['value'] );

		$formula = $context->resolve_template( '(=%source-url%)|Companion: (=toUpper(%Source URL%))|Date: (=%Submission Date%)|Time: (=%Submission Time%)' );
		$this->assertSame( 'Submitted source field|Companion: HTTPS://EXAMPLE.ORG/CONTACT/|Date: 18 July 2026|Time: 14:35', $formula->value );

		$exact = new Action_Context(
			1,
			2,
			array( 'Source URL' => 'Exact submitted key' ),
			array( 'Source URL' => 'Anything' ),
			$details->source_url,
			$details
		);
		$this->assertSame( 'Exact submitted key|Exact submitted key', $exact->resolve_template( '%Source URL%|(=%Source URL%)' )->value );
	}

	public function test_definition_allows_formulas_only_on_supported_controls(): void {
		$this->assertIsArray(
			Action_Definition_Validator::normalize(
				array(
					'label'    => 'Fixture',
					'controls' => array(
						array( 'key' => 'text', 'type' => 'text', 'label' => 'Text', 'formulas' => true ),
						array( 'key' => 'rows', 'type' => 'key_value', 'label' => 'Rows', 'formulas' => true ),
					),
				)
			)
		);
		$this->assertNull(
			Action_Definition_Validator::normalize(
				array(
					'label'    => 'Fixture',
					'controls' => array(
						array( 'key' => 'toggle', 'type' => 'toggle', 'label' => 'Toggle', 'formulas' => true ),
					),
				)
			)
		);
	}

	public function test_reference_canonicalizer_rewrites_catalogued_labels_and_uses_previous_schema(): void {
		$catalog = new Formula_Source_Catalog(
			action_definitions: array(
				'fixture' => array(
					'controls' => array(
						array( 'key' => 'template', 'type' => 'text', 'formulas' => true ),
					),
				),
			)
		);
		$blocks  = array(
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'source-amount', 'label' => 'Source amount' ) ),
			self::parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey'            => 'total',
					'label'               => 'Total',
					'defaultValue'        => '=%Source amount% + %Unknown literal%',
					'visibilityCondition' => '=%Source amount% > 0',
					'validationRules'     => array(
						array( 'type' => 'custom_formula', 'parameters' => array( 'formula' => '=%Source amount% > 0' ) ),
					),
				)
			),
		);
		$actions = array(
			array(
				'type'        => 'fixture',
				'requirement' => '=%Source amount% > 0',
				'settings'    => array( 'template' => 'Amount: (=%Source amount%) / %Unknown literal%' ),
			),
		);

		$canonicalizer = new Formula_Reference_Canonicalizer( $catalog );
		$canonicalizer->canonicalize( $blocks, $actions );

		$this->assertSame( '=%source-amount% + %Unknown literal%', $blocks[1]['attrs']['defaultValue'] );
		$this->assertSame( '=%source-amount% > 0', $blocks[1]['attrs']['visibilityCondition'] );
		$this->assertSame( '=%source-amount% > 0', $blocks[1]['attrs']['validationRules'][0]['parameters']['formula'] );
		$this->assertSame( '=%source-amount% > 0', $actions[0]['requirement'] );
		$this->assertSame( 'Amount: (=%source-amount%) / %Unknown literal%', $actions[0]['settings']['template'] );

		$previous  = array(
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'original-amount', 'label' => 'Amount' ) ),
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'total', 'label' => 'Total', 'defaultValue' => '=%Amount% + 1' ) ),
		);
		$renamed   = array(
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'original-amount', 'label' => 'Renamed amount' ) ),
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'total', 'label' => 'Total', 'defaultValue' => '=%Amount% + 1' ) ),
		);
		$duplicate = array(
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'original-amount', 'label' => 'Amount' ) ),
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'duplicate-amount', 'label' => 'Amount' ) ),
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'total', 'label' => 'Total', 'defaultValue' => '=%Amount% + 1' ) ),
		);
		$empty     = array();
		$canonicalizer->canonicalize( $renamed, $empty, $previous );
		$canonicalizer->canonicalize( $duplicate, $empty, $previous );
		$this->assertSame( '=%original-amount% + 1', $renamed[1]['attrs']['defaultValue'] );
		$this->assertSame( '=%original-amount% + 1', $duplicate[2]['attrs']['defaultValue'] );

		// New field key takes precedence over a previous field whose label matched that key.
		$old_collision = array(
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'legacy-target', 'label' => 'new-key' ) ),
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'dependent', 'label' => 'Dependent', 'defaultValue' => '=%new-key%' ) ),
		);
		$with_new_key  = array(
			$old_collision[0],
			self::parsed_leaf( 'pwforms/textfield', array( 'fieldKey' => 'new-key', 'label' => 'New field' ) ),
			$old_collision[1],
		);
		$canonicalizer->canonicalize( $with_new_key, $empty, $old_collision );
		$this->assertSame( '=%new-key%', $with_new_key[2]['attrs']['defaultValue'] );
	}

	public function test_template_resolver_rejects_malformed_utf8_source_and_variable_values(): void {
		$resolver = new Template_Resolver();
		$bad_src  = $resolver->resolve( "Hello \xC3\x28", array() );
		$this->assertFalse( $bad_src->success );
		$this->assertSame( 'formula_invalid_source', $bad_src->code );

		$bad_val = $resolver->resolve( 'Hello (=%name%)', array( 'name' => "\xC3\x28" ) );
		$this->assertFalse( $bad_val->success );
		$this->assertSame( 'formula_invalid_source', $bad_val->code );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function shared_template_provider(): iterable {
		foreach ( self::fixture()['templates'] as $case ) {
			if ( str_contains( $case['name'], 'malformed Unicode' ) ) {
				continue;
			}
			yield $case['name'] => array( $case );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function template_limit_provider(): iterable {
		foreach ( self::fixture()['limitCases'] as $case ) {
			if ( 'template' === $case['kind'] ) {
				yield $case['name'] => array( $case );
			}
		}
	}

	/** @return array<string, mixed> */
	private static function fixture(): array {
		static $fixture;
		if ( is_array( $fixture ) ) {
			return $fixture;
		}
		$json    = (string) file_get_contents( dirname( __DIR__, 5 ) . '/tests/fixtures/formulas.json' );
		$json    = str_replace( '"\\ud800"', '"__PWFORMS_UNPAIRED_SURROGATE__"', $json );
		$fixture = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		return $fixture;
	}

	/**
	 * @param array<string, mixed> $attrs Block attributes.
	 * @return array<string, mixed>
	 */
	private static function parsed_leaf( string $name, array $attrs ): array {
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}
}
