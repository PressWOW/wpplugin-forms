<?php
/**
 * Typed action-field pipeline integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Results;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Field_Bag;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Field_Value_Formatter;
use PressWOW\Forms\Services\Placeholder_Resolver;
use PressWOW\Forms\Services\Submission_Details;
use PressWOW\Forms\Services\Submission_Summary;

final class ActionFieldPipelineIntegrationTest extends Integration_Test_Case {

	public function test_field_bag_preserves_order_protects_submitted_fields_and_overwrites_action_outputs(): void {
		$bag = Field_Bag::from_maps(
			array( 'sentiment' => 'key-val', 'street-code' => 'old', 'message' => 'Hello', 'active' => false ),
			array( 'sentiment' => 'Original', 'street-code' => 'Straße', 'message' => 'Message', 'active' => 'Active' )
		);

		$this->assertSame( array( 'sentiment', 'street-code', 'message', 'active' ), array_keys( $bag->payload() ) );
		$this->assertSame( false, $bag->payload()['active'] );

		// Action outputs cannot overwrite submitted fields by key, label, or unicode case-folded label, nor accept blank names.
		$this->assertNull( $bag->put_output( 'Sentiment', 'new', 'string', 'a1', 'ai', 'r' ) );
		$this->assertNull( $bag->put_output( 'ORIGINAL', 'new', 'string', 'a1', 'ai', 'r' ) );
		$this->assertNull( $bag->put_output( 'STRASSE', 'new', 'string', 'a1', 'ai', 'r' ) );
		$this->assertNull( $bag->put_output( " \t\n", 'ignored', 'string', 'a1', 'ai', 'r' ) );
		$this->assertSame( 'key-val', $bag->payload()['sentiment'] );
		$this->assertSame( 'old', $bag->payload()['street-code'] );

		// New action output appends and subsequent action output overwrites it in place.
		$first  = $bag->put_output( 'Score', array( 'pos', 2 ), 'list<string>', 'a1', 'ai', 'r' );
		$second = $bag->put_output( 'score', 0.75, 'number', 'a2', 'scorer', 's' );
		$this->assertNotNull( $first );
		$this->assertNotNull( $second );
		$this->assertSame( array( 'sentiment', 'street-code', 'message', 'active', 'score' ), array_keys( $bag->payload() ) );
		$this->assertSame( 0.75, $bag->payload()['score'] );
		$this->assertSame( 'a2', $bag->entries()[4]['source']['actionId'] );
	}

	public function test_runner_validates_action_outputs_and_enforces_hard_caps(): void {
		$resource = fopen( 'php://memory', 'r' );
		$this->assertIsResource( $resource );

		$producer = new class() extends Action_Type {
			public function type(): string { return 'output-fixture'; }
			public function definition(): array {
				return array(
					'label'    => 'Output Fixture',
					'defaults' => array( 'out' => 'Result' ),
					'controls' => array( array( 'key' => 'out', 'type' => 'output_name', 'label' => 'Out' ) ),
					'outputs'  => array(
						'str'  => array( 'nameSetting' => 'out', 'type' => 'string' ),
						'list' => array( 'nameSetting' => 'out', 'type' => 'list<string>' ),
						'bool' => array( 'nameSetting' => 'out', 'type' => 'list<boolean>' ),
					),
				);
			}
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				$emit = match ( $config['case'] ?? '' ) {
					'too_long' => array( 'str' => str_repeat( 'x', 100_001 ) ),
					'too_many' => array( 'bool' => array_fill( 0, 101, true ) ),
					default    => $config['emit'] ?? array(),
				};
				return Action_Result::ok( array(), $emit );
			}
		};

		$runner  = new Action_Runner( $this->action_registry( array( $producer ) ) );
		$context = new Action_Context( 0, 0, array(), array(), 'https://example.org/' );

		// Valid strings (including PHP callable names) and lists are accepted.
		$ok = $runner->run_all(
			array(
				array( 'type' => 'output-fixture', 'settings' => array( 'out' => 'Fn', 'emit' => array( 'str' => 'strlen' ) ) ),
				array( 'type' => 'output-fixture', 'settings' => array( 'out' => 'Pair', 'emit' => array( 'list' => array( 'DateTime', 'createFromFormat' ) ) ) ),
			),
			$context
		);
		$this->assertSame( 'strlen', $ok->final_fields()->payload()['fn'] );
		$this->assertSame( array( 'DateTime', 'createFromFormat' ), $ok->final_fields()->payload()['pair'] );

		// Oversized or non-JSON outputs are silently rejected without polluting fields.
		$bad = $runner->run_all(
			array(
				array( 'type' => 'output-fixture', 'settings' => array( 'out' => 'TooLong', 'case' => 'too_long' ) ),
				array( 'type' => 'output-fixture', 'settings' => array( 'out' => 'TooMany', 'case' => 'too_many' ) ),
				array( 'type' => 'output-fixture', 'settings' => array( 'out' => 'Res', 'emit' => array( 'str' => $resource ) ) ),
				array( 'type' => 'output-fixture', 'settings' => array( 'out' => 'Closure', 'emit' => array( 'str' => static fn() => 'x' ) ) ),
				array( 'type' => 'output-fixture', 'settings' => array( 'out' => 'Obj', 'emit' => array( 'str' => new stdClass() ) ) ),
			),
			$context
		);
		fclose( $resource );
		$this->assertSame( array(), $bad->final_fields()->payload() );
	}

	public function test_formatter_and_placeholder_resolver_handle_types_precedence_and_unicode(): void {
		$this->assertSame( 'unchanged', Field_Value_Formatter::format( 'unchanged' ) );
		$this->assertSame( '42', Field_Value_Formatter::format( 42 ) );
		$this->assertSame( '12.5', Field_Value_Formatter::format( 12.5 ) );
		$this->assertSame( 'true', Field_Value_Formatter::format( true ) );
		$this->assertSame( 'false', Field_Value_Formatter::format( false ) );
		$this->assertSame( 'one, 2, false, 1.25', Field_Value_Formatter::format( array( 'one', 2, false, 1.25 ) ) );
		$this->assertSame( '', Field_Value_Formatter::format( null ) );
		$this->assertSame( '', Field_Value_Formatter::format( INF ) );
		$this->assertSame( '', Field_Value_Formatter::format( NAN ) );
		$this->assertSame( '', Field_Value_Formatter::format( array( 'named' => 'value' ) ) );
		$this->assertSame( 'one, two', Field_Value_Formatter::format( array( 'one', array( 'nested' ), INF, 'two' ) ) );

		$payload = array( 'email' => 'key@example.org', 'other' => 'label@example.org', 'flags' => array( true, 2.5, 'yes' ), 'street-code' => 'matched' );
		$labels  = array( 'email' => 'Email address', 'other' => ' email ', 'flags' => 'Flags', 'street-code' => 'Straße' );

		$this->assertSame(
			'key@example.org|key@example.org|true, 2.5, yes|matched|',
			Placeholder_Resolver::resolve( '% email %|%EMAIL ADDRESS%|%Flags%|%STRASSE%|%missing%', $payload, $labels, false )
		);
		$this->assertSame(
			'https://example.org/?flags=true%2C%202.5%2C%20yes',
			Placeholder_Resolver::resolve( 'https://example.org/?flags=%Flags%', $payload, $labels, true )
		);
	}

	public function test_action_result_results_and_context_contracts(): void {
		$accepted_records = array( array( 'slot' => 'result', 'key' => 's', 'label' => 'S', 'type' => 'string', 'value' => 'ok', 'source' => array( 'actionId' => 'a1', 'actionType' => 'ai' ) ) );
		$ok               = Action_Result::ok( array( 'k' => 1 ), array( 'result' => 'raw' ) );
		$this->assertSame( 'success', $ok->status );
		$this->assertSame( array(), $ok->to_storage()['outputs'] );

		$with_out          = $ok->with_outputs( $accepted_records );
		$with_out->status  = 'failed';
		$with_out->outputs = array( 'mutated' => true );
		$this->assertSame( 'success', $with_out->to_storage()['status'] );
		$this->assertSame( $accepted_records, $with_out->to_storage()['outputs'] );

		$failed  = Action_Result::fail( 'err', 'No.' );
		$skipped = Action_Result::skip( 'exp', 'Late.' );
		$this->assertSame( 'failed', $failed->status );
		$this->assertSame( array(), $failed->with_outputs( $accepted_records )->outputs );
		$this->assertSame( 'skipped', $skipped->status );
		$this->assertFalse( $skipped->success );

		$bag     = Field_Bag::from_maps( array( 'message' => 'Hello' ), array( 'message' => 'Message' ) );
		$results = new Action_Results( $bag );
		$results->add( 'ai', $skipped, 'a1' );
		$this->assertSame( 'skipped', $results->to_storage()[0]['status'] );
		$this->assertSame( $bag, $results->final_fields() );

		$now     = 10.0;
		$base    = new Action_Context( 12, 34, array( 'message' => 'Original' ), array( 'message' => 'Message' ), 'https://example.org/' );
		$updated = $base->with_fields( Field_Bag::from_maps( array( 'score' => 2.5 ), array( 'score' => 'Score' ) ) )
			->with_deadline( 15.5, static function () use ( &$now ): float { return $now; } );
		$this->assertSame( array( 'message' => 'Original' ), $base->payload );
		$this->assertSame( '2.5', $updated->resolve_placeholders( '%Score%' ) );
		$this->assertSame( 5.5, $updated->remaining_time() );
		$now = 20.0;
		$this->assertSame( 0.0, $updated->remaining_time() );
	}

	public function test_email_service_and_summary_share_typed_value_serialization(): void {
		$this->capture_wp_mail();
		$filtered = null;
		$this->track_filter(
			'pwforms_email_notification',
			static function ( array $email ) use ( &$filtered ): array {
				$filtered = $email;
				return $email;
			}
		);

		$form_id = $this->create_form( '', array(), array( 'post_title' => 'Typed Form' ) );
		$payload = array(
			'enabled' => true,
			'score'   => 12.5,
			'items'   => array( 'one', 2, false ),
			'nested'  => array( array( 'unsupported' ) ),
		);
		$labels  = array( 'enabled' => 'Enabled', 'score' => 'Score', 'items' => 'Items', 'nested' => 'Nested' );
		$details = new Submission_Details( 'https://example.org/', '2026-07-18 14:35:00' );

		$res = ( new Email_Service() )->send_action(
			array( 'to' => 'editor@example.org', 'subject' => 'Typed' ),
			'editor@example.org',
			'Typed',
			$form_id,
			7,
			$payload,
			$labels,
			$details
		);
		$this->assertIsArray( $res );
		$this->assertIsArray( $filtered );

		$summary = Submission_Summary::build( $payload, $labels );
		foreach ( array( $filtered['body'], $filtered['text'], $summary ) as $rendered ) {
			$this->assertStringContainsString( 'true', $rendered );
			$this->assertStringContainsString( '12.5', $rendered );
			$this->assertStringContainsString( 'one, 2, false', $rendered );
		}
		$this->assertStringNotContainsString( 'Array', $filtered['body'] );
		$this->assertStringNotContainsString( 'Array', $filtered['text'] );
		$this->assertStringContainsString( '<strong>Nested:</strong><br>Empty', $summary );
	}
}
