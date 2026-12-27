<?php
/**
 * Typed action-field pipeline integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Output_Validator;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Results;
use PressWOW\Forms\Services\Actions\Field_Bag;
use PressWOW\Forms\Services\Email_Template;
use PressWOW\Forms\Services\Field_Value_Formatter;
use PressWOW\Forms\Services\Placeholder_Resolver;
use PressWOW\Forms\Services\Submission_Details;
use PressWOW\Forms\Services\Submission_Summary;

final class ActionFieldPipelineIntegrationTest extends WP_UnitTestCase {

	public function test_field_bag_starts_with_ordered_typed_submitted_entries(): void {
		$bag = Field_Bag::from_maps(
			array(
				'message' => 'Hello',
				'count'   => 2,
				'active'  => false,
				'tags'    => array( 'one', 2, true ),
			),
			array(
				'message' => 'Message',
				'count'   => 'Count',
				'active'  => 'Active',
				'tags'    => 'Tags',
			)
		);

		$this->assertSame(
			array( 'message', 'count', 'active', 'tags' ),
			array_keys( $bag->payload() )
		);
		$this->assertSame( false, $bag->payload()['active'] );
		$this->assertSame( array( 'one', 2, true ), $bag->payload()['tags'] );
		$this->assertSame( 'Message', $bag->labels()['message'] );
		$this->assertSame( array( 'kind' => 'submitted' ), $bag->entries()[0]['source'] );
	}

	public function test_action_output_cannot_replace_a_submitted_field_with_the_same_key(): void {
		$bag = Field_Bag::from_maps(
			array(
				'sentiment' => 'key value',
				'other'     => 'label value',
			),
			array(
				'sentiment' => 'Original key field',
				'other'     => 'Sentiment',
			)
		);

		$record = $bag->put_output(
			'Sentiment',
			'positive',
			'string',
			'action-1',
			'fixture-ai',
			'result'
		);

		$this->assertSame( array( 'sentiment' => 'key value', 'other' => 'label value' ), $bag->payload() );
		$this->assertSame( array( 'sentiment', 'other' ), array_keys( $bag->payload() ) );
		$this->assertSame( 'Original key field', $bag->labels()['sentiment'] );
		$this->assertNull( $record );
	}

	public function test_action_output_cannot_replace_a_submitted_field_by_label(): void {
		$bag = Field_Bag::from_maps(
			array(
				'sentiment-code' => 'old',
				'message'        => 'Hello',
			),
			array(
				'sentiment-code' => ' sentiment ',
				'message'        => 'Message',
			)
		);

		$bag->put_output( 'SENTIMENT', true, 'boolean', 'action-1', 'fixture-ai', 'result' );

		$this->assertSame(
			array(
				'sentiment-code' => 'old',
				'message'        => 'Hello',
			),
			$bag->payload()
		);
		$this->assertSame( ' sentiment ', $bag->labels()['sentiment-code'] );
		$this->assertSame( array( 'kind' => 'submitted' ), $bag->entries()[0]['source'] );
	}

	public function test_field_bag_uses_unicode_case_folding_for_label_replacement(): void {
		$bag = Field_Bag::from_maps(
			array( 'street-code' => 'old' ),
			array( 'street-code' => 'Straße' )
		);

		$bag->put_output( 'STRASSE', 'new', 'string', 'action-1', 'fixture-ai', 'result' );

		$this->assertSame( array( 'street-code' => 'old' ), $bag->payload() );
		$this->assertSame( 'Straße', $bag->labels()['street-code'] );
	}

	public function test_field_bag_appends_and_later_output_overwrites_in_place(): void {
		$bag = Field_Bag::from_maps(
			array( 'message' => 'Hello' ),
			array( 'message' => 'Message' )
		);

		$bag->put_output( 'Sentiment', array( 'positive', 2, false ), 'string_list', 'action-1', 'fixture-ai', 'result' );
		$bag->put_output( 'sentiment', 0.75, 'number', 'action-2', 'scorer', 'score' );

		$this->assertSame( array( 'message', 'sentiment' ), array_keys( $bag->payload() ) );
		$this->assertSame( 0.75, $bag->payload()['sentiment'] );
		$this->assertSame( 'sentiment', $bag->labels()['sentiment'] );
		$this->assertSame( 'action-2', $bag->entries()[1]['source']['actionId'] );
		$this->assertSame( 'score', $bag->entries()[1]['source']['slot'] );
	}

	public function test_field_bag_rejects_empty_output_name_without_mutation(): void {
		$bag    = Field_Bag::from_maps( array( 'message' => 'Hello' ), array( 'message' => 'Message' ) );
		$before = $bag->entries();

		$this->assertNull( $bag->put_output( " \t\n", 'ignored', 'string', 'action-1', 'fixture-ai', 'result' ) );
		$this->assertSame( $before, $bag->entries() );
	}

	public function test_output_validator_enforces_hard_caps_and_rejects_unsupported_values(): void {
		$this->assertSame(
			'ordinary text',
			Action_Output_Validator::validate( array( 'type' => 'string' ), 'Value', 'ordinary text' )['value']
		);
		$this->assertSame(
			array( 'alpha', 'beta' ),
			Action_Output_Validator::validate( array( 'type' => 'list<string>' ), 'Values', array( 'alpha', 'beta' ) )['value']
		);
		$this->assertSame(
			'strlen',
			Action_Output_Validator::validate( array( 'type' => 'string' ), 'Value', 'strlen' )['value']
		);
		$this->assertSame(
			'mail',
			Action_Output_Validator::validate( array( 'type' => 'string' ), 'Value', 'mail' )['value']
		);
		$this->assertSame(
			'date',
			Action_Output_Validator::validate( array( 'type' => 'string' ), 'Value', 'date' )['value']
		);
		$this->assertSame(
			array( 'alpha', 'strlen' ),
			Action_Output_Validator::validate( array( 'type' => 'list<string>' ), 'Values', array( 'alpha', 'strlen' ) )['value']
		);
		$this->assertSame(
			array( 'DateTime', 'createFromFormat' ),
			Action_Output_Validator::validate( array( 'type' => 'list<string>' ), 'Values', array( 'DateTime', 'createFromFormat' ) )['value']
		);
		$this->assertNull(
			Action_Output_Validator::validate(
				array( 'nameSetting' => 'name', 'type' => 'string' ),
				'Text',
				str_repeat( 'x', 100_001 )
			)
		);
		$this->assertNull(
			Action_Output_Validator::validate(
				array( 'nameSetting' => 'name', 'type' => 'list<boolean>' ),
				'Flags',
				array_fill( 0, 101, true )
			)
		);

		$resource = fopen( 'php://memory', 'r' );
		$this->assertIsResource( $resource );
		$this->assertNull( Action_Output_Validator::validate( array( 'type' => 'string' ), 'Value', $resource ) );
		$this->assertNull( Action_Output_Validator::validate( array( 'type' => 'string' ), 'Value', static fn(): string => 'value' ) );
		$this->assertNull( Action_Output_Validator::validate( array( 'type' => 'string' ), 'Value', new stdClass() ) );
		fclose( $resource );
	}

	public function test_formatter_serializes_supported_values_deterministically(): void {
		$this->assertSame( 'unchanged', Field_Value_Formatter::format( 'unchanged' ) );
		$this->assertSame( '42', Field_Value_Formatter::format( 42 ) );
		$this->assertSame( '12.5', Field_Value_Formatter::format( 12.5 ) );
		$this->assertSame( 'true', Field_Value_Formatter::format( true ) );
		$this->assertSame( 'false', Field_Value_Formatter::format( false ) );
		$this->assertSame( 'one, 2, false, 1.25', Field_Value_Formatter::format( array( 'one', 2, false, 1.25 ) ) );
	}

	public function test_formatter_omits_unsupported_nonfinite_and_nested_values(): void {
		$this->assertSame( '', Field_Value_Formatter::format( null ) );
		$this->assertSame( '', Field_Value_Formatter::format( INF ) );
		$this->assertSame( '', Field_Value_Formatter::format( NAN ) );
		$this->assertSame( '', Field_Value_Formatter::format( array( 'named' => 'value' ) ) );
		$this->assertSame( '', Field_Value_Formatter::format( new stdClass() ) );
		$this->assertSame( 'one, two', Field_Value_Formatter::format( array( 'one', array( 'nested' ), INF, 'two' ) ) );
	}

	public function test_placeholders_use_key_precedence_typed_formatting_and_url_encoding(): void {
		$payload = array(
			'email'  => 'key@example.org',
			'other'  => 'label@example.org',
			'flags'  => array( true, 2.5, 'yes' ),
			'enabled' => false,
		);
		$labels  = array(
			'email'   => 'Email address',
			'other'   => ' email ',
			'flags'   => 'Flags',
			'enabled' => 'Enabled',
		);

		$this->assertSame(
			'key@example.org|key@example.org|true, 2.5, yes|false|',
			Placeholder_Resolver::resolve(
				'% email %|%EMAIL ADDRESS%|%Flags%|%enabled%|%missing%',
				$payload,
				$labels,
				false
			)
		);
		$this->assertSame(
			'https://example.org/?flags=true%2C%202.5%2C%20yes&missing=',
			Placeholder_Resolver::resolve(
				'https://example.org/?flags=%Flags%&missing=%Missing%',
				$payload,
				$labels,
				true
			)
		);
	}

	public function test_placeholders_use_unicode_case_folding_for_labels(): void {
		$this->assertSame(
			'matched',
			Placeholder_Resolver::resolve(
				'%STRASSE%',
				array( 'street-code' => 'matched' ),
				array( 'street-code' => 'Straße' ),
				false
			)
		);
	}

	public function test_action_result_factories_status_output_rules_and_storage_are_compatible(): void {
		$legacy_success = new Action_Result( true, '', '', array( 'legacy' => true ) );
		$legacy_failure = new Action_Result( false, 'legacy_failure' );
		$raw_success    = Action_Result::ok( array( 'provider' => 'fixture' ), array( 'result' => true ) );
		$failed         = Action_Result::fail( 'failed', 'No.', array( 'attempt' => 1 ) );
		$skipped        = Action_Result::skip( 'expired', 'Too late.', array( 'attempt' => 0 ) );

		$this->assertSame( 'success', $legacy_success->status );
		$this->assertSame( 'failed', $legacy_failure->status );
		$this->assertSame( array( 'result' => true ), $raw_success->outputs );
		$this->assertSame( array(), $raw_success->to_storage()['outputs'] );
		$this->assertSame( 'failed', $failed->status );
		$this->assertSame( array(), $failed->outputs );
		$this->assertFalse( $skipped->success );
		$this->assertSame( 'skipped', $skipped->status );
		$this->assertSame( array(), $skipped->outputs );

		$accepted = array(
			array(
				'slot'   => 'result',
				'key'    => 'sentiment',
				'label'  => 'Sentiment',
				'type'   => 'string',
				'value'  => 'positive',
				'source' => array( 'actionId' => 'action-1', 'actionType' => 'fixture-ai' ),
			),
		);
		$with_outputs = $legacy_success->with_outputs( $accepted );

		$this->assertSame( $accepted, $with_outputs->outputs );
		$this->assertSame( array(), $failed->with_outputs( $accepted )->outputs );
		$this->assertSame(
			array(
				'success' => true,
				'code'    => '',
				'message' => '',
				'meta'    => array( 'legacy' => true ),
				'status'  => 'success',
				'outputs' => $accepted,
			),
			$with_outputs->to_storage()
		);
	}

	public function test_action_result_constructor_normalizes_status_from_legacy_success_boolean(): void {
		$outputs = array( array( 'slot' => 'result' ) );
		$cases   = array(
			'true with skipped'  => array( new Action_Result( true, '', '', array(), $outputs, 'skipped' ), 'success', $outputs, array() ),
			'true with failed'   => array( new Action_Result( true, '', '', array(), $outputs, 'failed' ), 'success', $outputs, array() ),
			'false with success' => array( new Action_Result( false, '', '', array(), $outputs, 'success' ), 'failed', array(), array() ),
			'false with skipped' => array( new Action_Result( false, '', '', array(), $outputs, 'skipped' ), 'skipped', array(), array() ),
			'true with unknown'  => array( new Action_Result( true, '', '', array(), $outputs, 'unknown' ), 'success', $outputs, array() ),
			'false with unknown' => array( new Action_Result( false, '', '', array(), $outputs, 'unknown' ), 'failed', array(), array() ),
		);

		foreach ( $cases as $case => $values ) {
			list( $result, $expected_status, $expected_outputs, $expected_stored_outputs ) = $values;
			$this->assertSame( $expected_status, $result->status, $case );
			$this->assertSame( $expected_outputs, $result->outputs, $case );

			$stored = $result->to_storage();
			$this->assertSame( $result->success, $stored['success'], $case );
			$this->assertSame( $expected_status, $stored['status'], $case );
			$this->assertSame( $expected_stored_outputs, $stored['outputs'], $case );
			$this->assertSame( $stored['success'], 'success' === $stored['status'], $case );
		}
	}

	public function test_action_result_storage_re_normalizes_mutable_state_and_keeps_accepted_snapshot(): void {
		$raw = Action_Result::ok( array(), array( 'result' => 'raw' ) );
		$raw->status  = 'skipped';
		$raw->outputs = array( 'result' => 'mutated raw' );

		$this->assertSame( 'success', $raw->to_storage()['status'] );
		$this->assertSame( array(), $raw->to_storage()['outputs'] );
		$this->assertSame( 'success', $raw->status );

		$accepted_records = array( array( 'slot' => 'result', 'value' => 'accepted' ) );
		$accepted         = Action_Result::ok()->with_outputs( $accepted_records );
		$accepted->status  = 'failed';
		$accepted->outputs = array( 'result' => 'hook mutation' );

		$this->assertSame( 'success', $accepted->to_storage()['status'] );
		$this->assertSame( $accepted_records, $accepted->to_storage()['outputs'] );

		$accepted->success = false;
		$accepted->status  = 'success';
		$this->assertSame( 'failed', $accepted->to_storage()['status'] );
		$this->assertSame( array(), $accepted->to_storage()['outputs'] );
		$this->assertSame( 'failed', $accepted->status );

		$skipped          = Action_Result::skip( 'expired' );
		$skipped->outputs = array( 'result' => 'raw' );
		$this->assertSame( 'skipped', $skipped->to_storage()['status'] );
		$this->assertSame( array(), $skipped->to_storage()['outputs'] );

		$skipped->status = 'unknown';
		$this->assertSame( 'failed', $skipped->to_storage()['status'] );
	}

	public function test_action_results_keep_legacy_calls_ids_storage_and_final_fields(): void {
		$legacy_results = new Action_Results();
		$legacy_results->add( 'email', Action_Result::ok() );

		$this->assertSame( '', $legacy_results->all()[0]['id'] );
		$this->assertTrue( $legacy_results->first_of( 'email' )->success );
		$this->assertSame( array(), $legacy_results->final_fields()->payload() );

		$bag     = Field_Bag::from_maps( array( 'message' => 'Hello' ), array( 'message' => 'Message' ) );
		$results = new Action_Results( $bag );
		$results->add( 'fixture-ai', Action_Result::skip( 'expired' ), 'action-1' );
		$stored = $results->to_storage()[0];

		$this->assertSame( $bag, $results->final_fields() );
		$this->assertSame( 'fixture-ai', $stored['type'] );
		$this->assertSame( 'action-1', $stored['id'] );
		$this->assertFalse( $stored['success'] );
		$this->assertSame( 'skipped', $stored['status'] );
		$this->assertSame( array(), $stored['outputs'] );
	}

	public function test_action_context_snapshots_fields_resolves_placeholders_and_tracks_deadline(): void {
		$base = new Action_Context(
			12,
			34,
			array( 'message' => 'Original' ),
			array( 'message' => 'Message' ),
			'https://example.org/contact/'
		);
		$bag  = Field_Bag::from_maps(
			array( 'score' => 2.5, 'active' => true ),
			array( 'score' => 'Score', 'active' => 'Active' )
		);
		$with_fields = $base->with_fields( $bag );

		$this->assertNotSame( $base, $with_fields );
		$this->assertSame( array( 'message' => 'Original' ), $base->payload );
		$this->assertSame( array( 'score' => 2.5, 'active' => true ), $with_fields->payload );
		$this->assertSame( '2.5/true', $with_fields->resolve_placeholders( '%Score%/%active%' ) );
		$this->assertSame( '2.5/true', $with_fields->resolve_placeholders( '%Score%/%active%', true ) );
		$this->assertSame( 12, $with_fields->form_id );
		$this->assertSame( 34, $with_fields->submission_id );
		$this->assertSame( 'https://example.org/contact/', $with_fields->source_url );
		$this->assertInstanceOf( Submission_Details::class, $base->details );
		$this->assertSame( $base->details, $with_fields->details );
		$this->assertSame( PHP_FLOAT_MAX, $base->remaining_time() );

		$now = 10.0;
		$with_deadline = $with_fields->with_deadline(
			15.5,
			static function () use ( &$now ): float {
				return $now;
			}
		);

		$this->assertSame( 5.5, $with_deadline->remaining_time() );
		$this->assertSame( $base->details, $with_deadline->details );
		$now = 20.0;
		$this->assertSame( 0.0, $with_deadline->remaining_time() );
		$this->assertSame( PHP_FLOAT_MAX, $with_fields->remaining_time() );
	}

	public function test_email_and_summary_share_typed_value_serialization(): void {
		$payload = array(
			'enabled' => true,
			'score'   => 12.5,
			'items'   => array( 'one', 2, false ),
			'nested'  => array( array( 'unsupported' ) ),
		);
		$labels  = array(
			'enabled' => 'Enabled',
			'score'   => 'Score',
			'items'   => 'Items',
			'nested'  => 'Nested',
		);
		$template = new Email_Template();
		$details  = new Submission_Details( 'https://example.org/', current_time( 'mysql' ) );
		$html     = $template->field_rows( $payload, $labels );
		$text     = $template->plain_text_with_details( 'Form', 7, $details, $payload, $labels );
		$summary  = Submission_Summary::build( $payload, $labels );

		foreach ( array( $html, $text, $summary ) as $rendered ) {
			$this->assertStringContainsString( 'true', $rendered );
			$this->assertStringContainsString( '12.5', $rendered );
			$this->assertStringContainsString( 'one, 2, false', $rendered );
		}
		$this->assertStringNotContainsString( 'Array', $html );
		$this->assertStringNotContainsString( 'Array', $text );
		$this->assertStringContainsString( '<strong>Nested:</strong><br>Empty', $summary );
	}

	public function test_email_template_legacy_scalar_helpers_match_dto_helpers(): void {
		update_option( 'date_format', 'j F Y' );
		update_option( 'time_format', 'H:i' );
		$template = new Email_Template();
		$details  = new Submission_Details( 'https://example.org/contact/', '2026-07-18 14:35:00' );
		$payload  = array( 'name' => 'Ada' );
		$labels   = array( 'name' => 'Name' );

		$this->assertSame(
			$template->details_rows( 'Lead Form', 17, $details ),
			$template->meta_rows( 'Lead Form', 17, $details->source_url, $details->submitted_at )
		);
		$this->assertSame(
			$template->plain_text_with_details( 'Lead Form', 17, $details, $payload, $labels ),
			$template->plain_text( 'Lead Form', 17, $details->source_url, $details->submitted_at, $payload, $labels )
		);
	}
}
