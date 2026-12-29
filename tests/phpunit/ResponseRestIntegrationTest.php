<?php
/**
 * Draft/response (multi-page) REST integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Submission_Details;
use PressWOW\Forms\Services\Submission_Service;

/**
 * @covers \PressWOW\Forms\REST\Response_Controller
 * @covers \PressWOW\Forms\Services\Submission_Service
 */
final class ResponseRestIntegrationTest extends Integration_Test_Case {

	private const OVERRIDE_EMBED_ID = '40000000-0000-4000-8000-000000000001';
	private const TEST_IP           = '203.0.113.55';

	/** @var array<string, mixed> */
	private array $original_server = array();

	public function set_up(): void {
		parent::set_up();
		$this->original_server  = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = self::TEST_IP;
		if ( class_exists( 'Akismet' ) ) {
			\Akismet::$api_key  = '';
			\Akismet::$response = array( '', 'false' );
		}
		delete_option( Settings_Repository::OPTION );
		$this->capture_wp_mail();
	}

	public function tear_down(): void {
		if ( class_exists( 'Akismet' ) ) {
			\Akismet::$api_key  = '';
			\Akismet::$response = array( '', 'false' );
		}
		$_SERVER = $this->original_server;
		parent::tear_down();
	}

	// --- Create, patch, token auth, and two-page lifecycle ---------------

	public function test_create_returns_draft_token_snapshot_and_sends_no_email(): void {
		$form_id             = $this->create_two_page_form();
		[ $response, $data ] = $this->create_draft( $form_id );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 2, $data['page_count'] );
		$this->assertSame( 32, strlen( $data['token'] ) );

		$id         = (int) $data['response_id'];
		$generation = get_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );
		$this->assertIsArray( $generation );
		$this->assertSame( Response_Schema_Snapshot::VERSION, $generation['version'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $generation['digest'] );
		$this->assertLessThanOrEqual( 524288, $generation['size'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertCount( 0, $this->captured_mails() );
		$this->assertEmpty( get_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ) );
	}

	/** @dataProvider missing_or_invalid_token_provider */
	public function test_token_enforcement_rejects_missing_and_invalid_tokens( string $method, string $suffix, string $token, int $expected_status, string $expected_code ): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$response = $this->dispatch_rest(
			$method,
			'/pwforms/v1/responses/' . $id . $suffix,
			'PATCH' === $method ? array( 'page_index' => 0, 'values' => array( 'name' => 'Ada' ) ) : array(),
			'' !== $token ? array( 'X-PWForms-Token' => $token ) : array()
		);

		$this->assertSame( $expected_status, $response->get_status() );
		$this->assertSame( $expected_code, $response->get_data()['code'] );
	}

	/** @return array<string, array{string, string, string, int, string}> */
	public static function missing_or_invalid_token_provider(): array {
		return array(
			'patch without token'    => array( 'PATCH', '', '', 401, 'pwforms_missing_token' ),
			'patch wrong token'      => array( 'PATCH', '', 'wrong-token', 403, 'pwforms_invalid_token' ),
			'complete without token' => array( 'POST', '/complete', '', 401, 'pwforms_missing_token' ),
			'complete wrong token'   => array( 'POST', '/complete', 'wrong-token', 403, 'pwforms_invalid_token' ),
		);
	}

	public function test_two_page_flow_mirrors_summary_merges_payload_and_emails_only_on_complete(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];
		$started_at    = '2020-01-02 03:04:05';
		update_post_meta( $id, Meta_Keys::STARTED_AT, $started_at );

		// Per-page validation failure blocks advance without persisting.
		$invalid = $this->patch_page( $id, $token, 0, array( 'name' => '' ) );
		$this->assertSame( 400, $invalid->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $invalid->get_data()['code'] );
		$this->assertArrayNotHasKey( 'name', (array) get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );

		// Page 0 valid.
		$p0 = $this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->assertSame( 200, $p0->get_status() );
		$this->assertSame( 1, $p0->get_data()['next_page_index'] );
		$this->assertFalse( $p0->get_data()['is_last_page'] );
		$this->assertStringContainsString( 'pwforms-page', $p0->get_data()['next_page_html'] );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Ada', (string) get_post_field( 'post_content', $id ) );
		$this->assertStringNotContainsString( 'Message:', (string) get_post_field( 'post_content', $id ) );
		$this->assertCount( 0, $this->captured_mails() );
		$this->assertEmpty( get_post_meta( $id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true ) );

		// Page 1 valid.
		$p1 = $this->patch_page( $id, $token, 1, array( 'message' => 'Hello pages' ) );
		$this->assertSame( 200, $p1->get_status() );
		$this->assertTrue( $p1->get_data()['is_last_page'] );
		$this->assertCount( 0, $this->captured_mails() );

		$stored_fired   = 0;
		$action_runs    = 0;
		$action_details = null;
		$completed_hook = array();
		$this->track_filter( 'pwforms_submission_stored', static function () use ( &$stored_fired ): void { ++$stored_fired; } );
		$this->track_filter(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $ctx ) use ( &$action_runs, &$action_details ): void {
				++$action_runs;
				$action_details = $ctx->details;
			},
			10,
			4
		);
		$this->track_filter(
			'pwforms_actions_completed',
			static function ( int $sid, int $fid, array $sub, array $final, $results ) use ( &$completed_hook ): void {
				$completed_hook = compact( 'sid', 'fid', 'sub', 'final', 'results' );
			},
			10,
			5
		);

		$done = $this->complete( $id, $token );
		$data = $done->get_data();

		$this->assertSame( 200, $done->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertArrayNotHasKey( 'submission_id', $data );
		$this->assertSame( array( 'redirect_url' => 'https://example.org/thanks/' ), $data['confirmation'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertCount( 1, $this->captured_mails() );
		$this->assertSame( 1, $stored_fired );
		$this->assertSame( 1, $action_runs );
		$this->assertInstanceOf( Submission_Details::class, $action_details );
		$this->assertSame( (string) get_post_meta( $id, Meta_Keys::SUBMISSION_SUBMITTED_AT, true ), $action_details->submitted_at );
		$this->assertSame( array( 'name' => 'Ada', 'message' => 'Hello pages' ), $completed_hook['final'] );
		$this->assertSame( array( 'name' => 'Name', 'message' => 'Message' ), get_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_LABELS, true ) );
		$this->assertTrue( get_post_meta( $id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true )[0]['success'] );
		$this->assertStringContainsString( '<strong>Message:</strong><br>Hello pages', (string) get_post_field( 'post_content', $id ) );
	}

	public function test_structured_values_are_canonical_in_page_drafts_and_final_payload(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"qty","label":"Qty","inputType":"number"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"date","label":"Date","inputType":"date","formatPattern":"DD.MM.YYYY"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"time","label":"Time","inputType":"time","formatPattern":"HH:MM AM/PM"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"amount","label":"Amount","inputType":"currency","decimalPlaces":2,"decimalSeparator":",","groupingSeparator":" ","currencySymbol":"CHF"} /-->'
			. '<!-- /wp:pwforms/page -->'
		);
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];

		$this->assertSame( 200, $this->patch_page( $id, $token, 0, array( 'qty' => '-0007', 'date' => '29.02.2024' ) )->get_status() );
		$this->assertSame( 200, $this->patch_page( $id, $token, 1, array( 'time' => '12:05 AM', 'amount' => 'CHF 1 234,50' ) )->get_status() );
		$this->assertSame( 200, $this->complete( $id, $token )->get_status() );

		$expected = array( 'qty' => '-7', 'date' => '2024-02-29', 'time' => '00:05', 'amount' => '1234.5' );
		$this->assertSame( $expected, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $expected, get_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ) );
	}

	// --- Routing, visibility, back-navigation, and formulas --------------

	public function test_visible_route_skips_hidden_pages_rejects_out_of_order_and_prunes_on_visibility_change(): void {
		$form_id       = $this->create_visible_route_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];

		// Hidden page 0 rejected with 409.
		$skipped = $this->patch_page( $id, $token, 0, array( 'hidden_first' => 'tampered' ) );
		$this->assertSame( 409, $skipped->get_status() );
		$this->assertSame( 'pwforms_invalid_page_route', $skipped->get_data()['code'] );

		// Forward jump to unvisited page rejected.
		$formula_form = $this->create_formula_page_form();
		[ , $f_draft ] = $this->create_draft( $formula_form );
		$this->assertSame( 409, $this->patch_page( (int) $f_draft['response_id'], (string) $f_draft['token'], 2, array( 'summary' => 'jump' ) )->get_status() );

		// Valid route: 1 -> 2, then back to 1 hiding 2 prunes 2's values/history.
		$first = $this->patch_page( $id, $token, 1, array( 'gate' => 'yes' ) );
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 2, $first->get_data()['next_page_index'] );
		$this->assertSame( array( 1, 2 ), $first->get_data()['visible_page_indexes'] );

		$this->assertSame( 200, $this->patch_page( $id, $token, 2, array( 'details' => 'Visible' ) )->get_status() );

		$pruned = $this->patch_page( $id, $token, 1, array( 'gate' => '' ) );
		$this->assertSame( 200, $pruned->get_status() );
		$this->assertTrue( $pruned->get_data()['is_last_page'] );
		$this->assertNull( $pruned->get_data()['next_page_index'] );
		$this->assertSame( array( 1 ), get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame( array( 'gate' => '' ), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( 200, $this->complete( $id, $token )->get_status() );
	}

	public function test_back_then_edit_rewinds_history_preserves_still_visible_values_and_requires_resave(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];

		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->patch_page( $id, $token, 1, array( 'message' => 'Hello pages' ) );
		$this->patch_page( $id, $token, 0, array( 'name' => 'Grace' ) );

		$this->assertSame( array( 0 ), get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame( 'Hello pages', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )['message'] );
		$this->assertStringContainsString( '<strong>Message:</strong><br>Hello pages', (string) get_post_field( 'post_content', $id ) );
		$this->assertSame( 409, $this->complete( $id, $token )->get_status() );

		$this->patch_page( $id, $token, 1, array( 'message' => 'Updated' ) );
		$this->assertSame( 200, $this->complete( $id, $token )->get_status() );
		$this->assertCount( 1, $this->captured_mails() );
	}

	public function test_page_formulas_touched_authority_recalculation_back_prune_and_encoded_keys(): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];

		// Untouched calculated field ignores client tampering & out-of-page touched claim.
		$p0 = $this->patch_page( $id, $token, 0, array( 'source' => '4' ), array( 'double' ) );
		$this->assertMatchesRegularExpression( '/name="double"[\s\S]*?value="8"/', $p0->get_data()['next_page_html'] );
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );

		$this->assertSame( 200, $this->patch_page( $id, $token, 1, array( 'double' => 'tampered' ) )->get_status() );
		$this->assertSame( '8', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )['double'] );

		// Touched override persists; clearing touched list restores formula.
		$this->assertSame( 200, $this->patch_page( $id, $token, 1, array( 'double' => '9' ), array( 'source', 'double', 'unknown' ) )->get_status() );
		$this->assertSame( array( 'double' => true ), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertSame( '9', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )['double'] );
		$this->assertSame( 200, $this->patch_page( $id, $token, 2, array( 'summary' => 'manual' ), array( 'summary' ) )->get_status() );

		// Revisiting page 0 prunes forward touched flags and recalculates retained values.
		$revisit = $this->patch_page( $id, $token, 0, array( 'source' => '5' ) );
		$this->assertSame( array( 'source' => '5', 'double' => '10', 'summary' => 'Result: 10' ), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertMatchesRegularExpression( '/name="double"[\s\S]*?value="10"/', $revisit->get_data()['next_page_html'] );

		// Completion preserves explicitly edited value and recomputes untouched descendants.
		$this->patch_page( $id, $token, 1, array( 'double' => '9' ), array( 'double' ) );
		$this->patch_page( $id, $token, 2, array( 'summary' => 'tampered' ) );
		update_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, array( 'source' => '6', 'double' => '9', 'summary' => 'stale' ) );
		$this->assertSame( 200, $this->complete( $id, $token )->get_status() );
		$this->assertSame( array( 'source' => '6', 'double' => '9', 'summary' => 'Result: 9' ), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertFalse( $this->meta_is_rest_visible( Meta_Keys::TOUCHED_FIELDS ) );

		// Hidden calculated field touched claim has no authority, and invalid required formula blocks page save.
		$hidden_form = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"source","label":"Source"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"hidden-total","label":"Hidden","defaultValue":"=%source%","visibilityCondition":"=false"} /--><!-- /wp:pwforms/page -->'
		);
		[ , $hd ] = $this->create_draft( $hidden_form );
		$this->patch_page( (int) $hd['response_id'], (string) $hd['token'], 0, array( 'source' => '4' ) );
		$this->patch_page( (int) $hd['response_id'], (string) $hd['token'], 1, array( 'hidden-total' => 'override' ), array( 'hidden-total' ) );
		$this->assertSame( array( 'source' => '4' ), get_post_meta( (int) $hd['response_id'], Meta_Keys::SUBMISSION_PAYLOAD, true ) );

		$broken_form = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"broken","label":"Broken","defaultValue":"=max(","validationRules":[{"id":"3e6deb9e-abce-4d03-8280-c23e8cdf8fc9","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->'
		);
		[ , $bd ] = $this->create_draft( $broken_form );
		$this->assertSame( 400, $this->patch_page( (int) $bd['response_id'], (string) $bd['token'], 0, array( 'broken' => 'tampered' ) )->get_status() );

		// Percent-encoded UTF-8 keys survive formulas, touched state, and meta sanitizers.
		$enc_form    = $this->create_encoded_formula_page_form();
		[ , $ed ]    = $this->create_draft( $enc_form );
		$eid         = (int) $ed['response_id'];
		$etok        = (string) $ed['token'];
		$source_key  = Field_Key::base_from_label( '数量' );
		$total_key   = Field_Key::base_from_label( '合計' );
		$summary_key = Field_Key::base_from_label( '概要' );
		$this->patch_page( $eid, $etok, 0, array( $source_key => '4' ) );
		$this->patch_page( $eid, $etok, 1, array( $total_key => '9' ), array( $total_key ) );
		$this->patch_page( $eid, $etok, 2, array( $summary_key => 'ignored' ) );
		$this->assertSame( 200, $this->complete( $eid, $etok )->get_status() );
		$this->assertSame( array( $source_key => '4', $total_key => '9', $summary_key => 'Result: 9' ), get_post_meta( $eid, Meta_Keys::SUBMISSION_PAYLOAD, true ) );

		$registrar = new Meta_Registrar();
		$upper_enc = strtoupper( $source_key );
		$this->assertSame( array( strtolower( $upper_enc ) => 'safe' ), $registrar->sanitize_field_payload_meta( array( $upper_enc => '<b>safe</b>', '%zz' => 'bad', '' => 'empty' ) ) );
		$this->assertSame( array( strtolower( $upper_enc ) => true ), $registrar->sanitize_touched_fields_meta( array( $upper_enc => true, '%zz' => true ) ) );
	}

	// --- Incomplete, revalidation, username availability, and clock ------

	public function test_completion_rejects_incomplete_or_invalid_drafts_without_mutating_state(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];

		// 0 pages saved -> 409.
		$empty = $this->complete( $id, $token );
		$this->assertSame( 409, $empty->get_status() );
		$this->assertSame( 'pwforms_incomplete_response', $empty->get_data()['code'] );

		// Only first page saved -> 409.
		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->assertSame( 409, $this->complete( $id, $token )->get_status() );

		// Corrupted required field on complete -> 400 without publishing or emailing.
		$this->patch_page( $id, $token, 1, array( 'message' => 'Hello' ) );
		update_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, array( 'message' => 'Hello' ) );
		$reval = $this->complete( $id, $token );
		$this->assertSame( 400, $reval->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $reval->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertCount( 0, $this->captured_mails() );

		// Username availability checked on both page save and completion.
		$user_form = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"username","label":"Username","validationRules":[{"id":"00000000-0000-4000-8000-000000000051","type":"wordpress_username_available","parameters":[],"messageMode":"custom","message":"Username taken"}]} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"message","label":"Message"} /--><!-- /wp:pwforms/page -->'
		);
		$taken     = 'taken-' . wp_generate_password( 8, false );
		self::factory()->user->create( array( 'user_login' => $taken ) );
		[ , $ud ]  = $this->create_draft( $user_form );
		$this->assertSame( 400, $this->patch_page( (int) $ud['response_id'], (string) $ud['token'], 0, array( 'username' => $taken ) )->get_status() );

		$later_taken = 'later-' . wp_generate_password( 8, false );
		$this->assertSame( 200, $this->patch_page( (int) $ud['response_id'], (string) $ud['token'], 0, array( 'username' => $later_taken ) )->get_status() );
		$this->assertSame( 200, $this->patch_page( (int) $ud['response_id'], (string) $ud['token'], 1, array( 'message' => 'Hi' ) )->get_status() );
		self::factory()->user->create( array( 'user_login' => $later_taken ) );
		$comp_taken = $this->complete( (int) $ud['response_id'], (string) $ud['token'] );
		$this->assertSame( 400, $comp_taken->get_status() );
		$this->assertSame( array( 'Username taken' ), $comp_taken->get_data()['data']['field_errors']['username'] );
	}

	public function test_completion_uses_single_validation_clock(): void {
		$form_id     = $this->create_two_page_form();
		$parser      = new Form_Schema_Parser();
		$email       = new Email_Service();
		$clock_calls = 0;
		$service = new Submission_Service(
			$parser,
			$email,
			validation_clock_factory: static function () use ( &$clock_calls ): array {
				++$clock_calls;
				return array( 'timezone' => 'Europe/Zurich', 'serverTimestamp' => '2026-08-02T12:00:00+02:00' );
			}
		);
		$pages = $parser->parse_pages( $form_id );
		$draft = $service->create_draft( $form_id, 'https://example.org/' );
		$id    = (int) $draft['response_id'];
		$service->save_page( $id, 0, array( 'name' => 'Ada' ), array( 'name' => 'Name' ), $pages );
		$service->save_page( $id, 1, array( 'message' => 'Hello' ), array( 'message' => 'Message' ), $pages );

		$this->assertIsArray( $service->complete_response( $id ) );
		$this->assertSame( 1, $clock_calls );
	}

	// --- Single-page combined fast path ----------------------------------

	public function test_single_page_combined_fast_path_all_hidden_multipage_reject_and_exception_cleanup(): void {
		$single = $this->create_single_page_form();

		// Invalid combined creates no post.
		$invalid = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $single, 'generation_token' => $this->rendered_generation_token( $single, 0, '' ), 'complete' => true, 'page_index' => 0, 'values' => array( 'name' => '' ) ) );
		$this->assertSame( 400, $invalid->get_status() );
		$this->assertSame( 0, $this->count_submissions() );

		// Valid combined creates one published submission and zero lingering drafts.
		$ok = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $single, 'generation_token' => $this->rendered_generation_token( $single, 0, '' ), 'complete' => true, 'page_index' => 0, 'values' => array( 'name' => 'Grace', 'email' => 'grace@example.org' ) ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertTrue( $ok->get_data()['success'] );
		$this->assertSame( array( 'redirect_url' => 'https://example.org/thanks/' ), $ok->get_data()['confirmation'] );
		$this->assertSame( 1, $this->count_submissions( 'publish' ) );
		$this->assertSame( 0, $this->count_submissions( 'draft' ) );
		$this->assertCount( 1, $this->captured_mails() );

		// Multi-page form rejected on combined path.
		$multi = $this->create_two_page_form();
		$bad   = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi, 'generation_token' => $this->rendered_generation_token( $multi, 0, '' ), 'complete' => true, 'page_index' => 0, 'values' => array( 'name' => 'Ada' ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'pwforms_invalid_completion', $bad->get_data()['code'] );

		// All-hidden form accepts empty route and drops hidden required data.
		$all_hidden = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0,"visibilityCondition":"=false"} --><!-- wp:pwforms/textfield {"fieldKey":"secret","label":"Secret","validationRules":[{"id":"b1186cbd-0dc7-4a3d-8628-227bbbe425c6","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->'
		);
		$hidden_ok  = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $all_hidden, 'generation_token' => $this->rendered_generation_token( $all_hidden, 0, '' ), 'complete' => true, 'page_index' => 0, 'values' => array( 'secret' => 'drop' ) ) );
		$this->assertSame( 200, $hidden_ok->get_status() );
		$latest_id = (int) get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 1, 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids' ) )[0];
		$this->assertSame( array(), get_post_meta( $latest_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );

		// Exception during combined publish deletes transient draft.
		$transient_id = 0;
		$cap          = static function ( int $pid, WP_Post $p ) use ( &$transient_id ): void {
			if ( Submission_Post_Type::POST_TYPE === $p->post_type && 'draft' === $p->post_status ) {
				$transient_id = $pid;
			}
		};
		$throw        = static function ( array $data, array $postarr ) use ( &$transient_id ): array {
			if ( $transient_id > 0 && (int) ( $postarr['ID'] ?? 0 ) === $transient_id && 'publish' === ( $data['post_status'] ?? '' ) ) {
				throw new RuntimeException( 'Combined publish failed.' );
			}
			return $data;
		};
		add_action( 'wp_insert_post', $cap, 10, 2 );
		add_filter( 'wp_insert_post_data', $throw, 10, 2 );
		try {
			$err = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $single, 'generation_token' => $this->rendered_generation_token( $single, 0, '' ), 'complete' => true, 'page_index' => 0, 'values' => array( 'name' => 'Fail' ) ) );
		} finally {
			remove_action( 'wp_insert_post', $cap, 10 );
			remove_filter( 'wp_insert_post_data', $throw, 10 );
		}
		$this->assertSame( 500, $err->get_status() );
		$this->assertNull( get_post( $transient_id ) );
	}

	// --- Action outputs, persistence failures, hooks, spam, frozen embed -

	public function test_configurable_output_persists_and_failure_paths_retry_or_finalize_safely(): void {
		[ $service, $sub_id ] = $this->prepared_output_response();
		$result               = $service->complete_response( $sub_id );

		$this->assertIsArray( $result );
		$this->assertSame( array( 'name' => 'Ada', 'message' => 'Useful' ), get_post_meta( $sub_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array( 'name' => 'Ada', 'message' => 'Useful', 'sentiment' => 'positive' ), get_post_meta( $sub_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ) );
		$this->assertSame( array( 'name' => 'Name', 'message' => 'Message', 'sentiment' => 'Sentiment' ), get_post_meta( $sub_id, Meta_Keys::SUBMISSION_FINAL_LABELS, true ) );
		$this->assertStringContainsString( 'Sentiment: positive', (string) get_post_field( 'post_content', $sub_id ) );

		// Page save failure converges on retry.
		$form_id   = $this->create_two_page_form();
		[ , $cd ]  = $this->create_draft( $form_id );
		$cid       = (int) $cd['response_id'];
		$ctok      = (string) $cd['token'];
		$blocked   = false;
		$block_one = static function ( mixed $check, int $oid, string $key ) use ( $cid, &$blocked ): mixed {
			if ( ! $blocked && $cid === $oid && Meta_Keys::SUBMISSION_LABELS === $key ) {
				$blocked = true;
				return false;
			}
			return $check;
		};
		add_filter( 'update_post_metadata', $block_one, 10, 3 );
		try {
			$this->assertSame( 500, $this->patch_page( $cid, $ctok, 0, array( 'name' => 'Ada' ) )->get_status() );
		} finally {
			remove_filter( 'update_post_metadata', $block_one, 10 );
		}
		$this->assertSame( 200, $this->patch_page( $cid, $ctok, 0, array( 'name' => 'Ada' ) )->get_status() );

		// Pre-publication hook throw keeps draft private and succeeds on retry.
		[ $service2, $sub2 ] = $this->prepared_output_response();
		$throw_once          = true;
		$throw_pub           = static function ( array $data, array $postarr ) use ( $sub2, &$throw_once ): array {
			if ( $throw_once && (int) ( $postarr['ID'] ?? 0 ) === $sub2 && 'publish' === ( $data['post_status'] ?? '' ) ) {
				$throw_once = false;
				throw new RuntimeException( 'Publish hook failed.' );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $throw_pub, 10, 2 );
		try {
			$failed_pub = $service2->complete_response( $sub2 );
			$this->assertWPError( $failed_pub );
			$this->assertSame( 'draft', get_post_status( $sub2 ) );
		} finally {
			remove_filter( 'wp_insert_post_data', $throw_pub, 10 );
		}
		$this->assertIsArray( $service2->complete_response( $sub2 ) );
		$this->assertSame( 'publish', get_post_status( $sub2 ) );

		// Post-publication hook throw still finalizes once and blocks repeat completion.
		[ $service3, $sub3 ] = $this->prepared_output_response();
		$post_throw          = true;
		$save_hook           = static function ( int $pid ) use ( $sub3, &$post_throw ): void {
			if ( $post_throw && $sub3 === $pid && 'publish' === get_post_status( $pid ) ) {
				$post_throw = false;
				throw new RuntimeException( 'Post-pub throw.' );
			}
		};
		add_action( 'save_post_' . Submission_Post_Type::POST_TYPE, $save_hook );
		try {
			$this->assertIsArray( $service3->complete_response( $sub3 ) );
		} finally {
			remove_action( 'save_post_' . Submission_Post_Type::POST_TYPE, $save_hook );
		}
		$this->assertSame( 'publish', get_post_status( $sub3 ) );
		$repeat = $service3->complete_response( $sub3 );
		$this->assertWPError( $repeat );
		$this->assertSame( 'pwforms_response_not_editable', $repeat->get_error_code() );
	}

	public function test_akismet_spam_on_complete_hard_deletes_draft_and_sends_no_email(): void {
		require_once __DIR__ . '/fixtures/AkismetTestStub.php';
		$form_id       = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /--><!-- /wp:pwforms/page -->'
		);
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];
		$this->patch_page( $id, $token, 0, array( 'name' => 'Spammy', 'email' => 'spam@example.org' ) );

		\Akismet::$api_key  = 'test-key';
		\Akismet::$response = array( '', 'true' );
		update_option( Settings_Repository::OPTION, array( 'akismet_enabled' => true ) );

		$spam_fired   = 0;
		$stored_fired = 0;
		$this->track_filter( 'pwforms_spam_detected', static function () use ( &$spam_fired ): void { ++$spam_fired; } );
		$this->track_filter( 'pwforms_submission_stored', static function () use ( &$stored_fired ): void { ++$stored_fired; } );

		$response = $this->complete( $id, $token );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'success' => true, 'confirmation' => array( 'redirect_url' => '' ) ), $response->get_data() );
		$this->assertSame( 1, $spam_fired );
		$this->assertSame( 0, $stored_fired );
		$this->assertNull( get_post( $id ) );
		$this->assertCount( 0, $this->captured_mails() );
	}

	public function test_abandoned_draft_completed_immutability_and_frozen_embed_overrides(): void {
		$form_id = $this->create_two_page_form();

		// Abandoned draft stays draft and never emails.
		[ , $abandoned ] = $this->create_draft( $form_id );
		$this->patch_page( (int) $abandoned['response_id'], (string) $abandoned['token'], 0, array( 'name' => 'Ada' ) );
		$this->assertSame( 'draft', get_post_status( (int) $abandoned['response_id'] ) );
		$this->assertCount( 0, $this->captured_mails() );

		// Existing completed submission cannot be re-completed via token.
		$existing = (int) self::factory()->post->create( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_content' => 'Name: Ada' ) );
		update_post_meta( $existing, Meta_Keys::SUBMISSION_FORM_ID, $form_id );
		update_post_meta( $existing, Meta_Keys::TOKEN, wp_hash( 'existing-token' ) );
		$re_complete = $this->complete( $existing, 'existing-token' );
		$this->assertSame( 400, $re_complete->get_status() );
		$this->assertSame( 'pwforms_response_not_editable', $re_complete->get_data()['code'] );

		// Frozen embed override wins even when completion body injects hostile actions.
		$host_id = $this->create_landing_page(
			$form_id,
			array(
				'embedId'         => self::OVERRIDE_EMBED_ID,
				'overrideActions' => true,
				'actions'         => array(
					array(
						'id'          => '40000000-0000-4000-8000-000000000088',
						'type'        => 'email',
						'requirement' => '',
						'settings'    => array(
							'to'           => 'frozen-override@example.org',
							'subject'      => 'Overridden',
							'fromName'     => '',
							'replyToField' => '',
						),
					),
				),
			),
			array( 'post_title' => 'Embedded Form Page' )
		);
		[ , $created ] = $this->create_draft( $form_id, $host_id, self::OVERRIDE_EMBED_ID );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];
		$this->assertFalse( $this->meta_is_rest_visible( Meta_Keys::EFFECTIVE_SETTINGS ) );

		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->patch_page( $id, $token, 1, array( 'message' => 'Done' ) );
		$completed = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/responses/' . $id . '/complete',
			array(
				'actions'   => array(
					array(
						'id'          => '40000000-0000-4000-8000-000000000077',
						'type'        => 'email',
						'requirement' => '',
						'settings'    => array( 'to' => 'attacker@evil.example' ),
					),
				),
				'to'        => 'attacker@evil.example',
				'source_id' => 0,
			),
			array( 'X-PWForms-Token' => $token )
		);
		$this->assertSame( 200, $completed->get_status() );
		$recipients = array_merge( ...array_map( static fn( array $m ): array => (array) $m['to'], $this->captured_mails() ) );
		$this->assertContains( 'frozen-override@example.org', $recipients );
		$this->assertNotContains( 'attacker@evil.example', $recipients );
		$this->assertNotContains( 'editor@example.org', $recipients );
	}

	// --- Helpers ---------------------------------------------------------

	private function create_two_page_form(): int {
		return $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"6f657049-8620-4217-841e-a9c6e73863f7","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /--><!-- /wp:pwforms/page -->',
			array(
				Meta_Keys::ACTIONS      => array( array( 'id' => '40000000-0000-4000-8000-000000000099', 'type' => 'email', 'requirement' => '', 'settings' => array( 'to' => 'editor@example.org', 'subject' => 'Two Page' ) ) ),
				Meta_Keys::REDIRECT_URL => 'https://example.org/thanks/',
			),
			array( 'post_title' => 'Two Page Form' )
		);
	}

	private function create_single_page_form(): int {
		return $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"da592b1f-3c90-4936-826e-4531ccc4c578","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /--><!-- /wp:pwforms/page -->',
			array(
				Meta_Keys::ACTIONS      => array( array( 'id' => '40000000-0000-4000-8000-000000000098', 'type' => 'email', 'requirement' => '', 'settings' => array( 'to' => 'editor@example.org', 'subject' => 'Single' ) ) ),
				Meta_Keys::REDIRECT_URL => 'https://example.org/thanks/',
			),
			array( 'post_title' => 'Single Page Form' )
		);
	}

	private function create_visible_route_form(): int {
		return $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0,"visibilityCondition":"=false"} --><!-- wp:pwforms/textfield {"fieldKey":"hidden_first","label":"Hidden","validationRules":[{"id":"c736a91c-191c-44c1-87a3-0d975b854d65","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"gate","label":"Gate"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page ' . wp_json_encode( array( 'pageIndex' => 2, 'visibilityCondition' => '=isNotEmpty(%gate%)' ), JSON_HEX_QUOT ) . ' --><!-- wp:pwforms/textfield {"fieldKey":"details","label":"Details","validationRules":[{"id":"52978982-ffb4-4de3-879c-748b6f5f316a","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":3,"visibilityCondition":"=false"} --><!-- wp:pwforms/textfield {"fieldKey":"hidden_last","label":"Hidden last","validationRules":[{"id":"f7b35012-8626-4708-8249-fdfcb2fc5bd8","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->'
		);
	}

	private function create_formula_page_form(): int {
		return $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"source","label":"Source","validationRules":[{"id":"de10a8cd-5fcf-48dc-8432-df800b22891d","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"double","label":"Double","defaultValue":"=%source% + %source%","validationRules":[{"id":"4816daf5-5ee9-41b3-8b6c-28e098c68e60","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":2} --><!-- wp:pwforms/textfield {"fieldKey":"summary","label":"Summary","defaultValue":"Result: (=%double%)","validationRules":[{"id":"97de8eb1-4dfd-4cab-8b62-34c5c6eda5ae","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->'
		);
	}

	private function create_encoded_formula_page_form(): int {
		$req = static fn( string $id ): array => array( array( 'id' => $id, 'type' => 'required', 'parameters' => array(), 'messageMode' => 'default', 'message' => '' ) );
		return $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield ' . wp_json_encode( array( 'label' => '数量', 'validationRules' => $req( '00000000-0000-4000-8000-000000000201' ) ), JSON_UNESCAPED_UNICODE ) . ' /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield ' . wp_json_encode( array( 'label' => '合計', 'defaultValue' => '=%数量% + %数量%', 'validationRules' => $req( '00000000-0000-4000-8000-000000000202' ) ), JSON_UNESCAPED_UNICODE ) . ' /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":2} --><!-- wp:pwforms/textfield ' . wp_json_encode( array( 'label' => '概要', 'defaultValue' => 'Result: (=%合計%)', 'validationRules' => $req( '00000000-0000-4000-8000-000000000203' ) ), JSON_UNESCAPED_UNICODE ) . ' /--><!-- /wp:pwforms/page -->'
		);
	}

	/** @return array{WP_REST_Response, array<string, mixed>} */
	private function create_draft( int $form_id, int $source_id = 0, string $embed_id = '' ): array {
		$body = array( 'form_id' => $form_id, 'generation_token' => $this->rendered_generation_token( $form_id, $source_id, $embed_id ) );
		if ( $source_id > 0 ) {
			$body['source_id'] = $source_id;
			$body['embed_id']  = $embed_id;
		}
		$res = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', $body );
		return array( $res, (array) $res->get_data() );
	}

	/** @param array<string, mixed> $values @param array<int, string> $touched */
	private function patch_page( int $id, string $token, int $page, array $values, array $touched = array() ): WP_REST_Response {
		return $this->dispatch_rest(
			'PATCH',
			'/pwforms/v1/responses/' . $id,
			array( 'page_index' => $page, 'values' => $values, 'touched_fields' => $touched ),
			'' !== $token ? array( 'X-PWForms-Token' => $token ) : array()
		);
	}

	private function complete( int $id, string $token ): WP_REST_Response {
		return $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $id . '/complete', array(), '' !== $token ? array( 'X-PWForms-Token' => $token ) : array() );
	}

	/** @return array{Submission_Service, int} */
	private function prepared_output_response(): array {
		$form_id = $this->create_two_page_form();
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array( 'id' => '33333333-3333-4333-8333-333333333333', 'type' => 'fixture-multi-output', 'settings' => array( 'outputName' => 'Sentiment' ) ),
				array( 'id' => '44444444-4444-4444-8444-444444444444', 'type' => 'email', 'settings' => array( 'to' => 'editor@example.org', 'subject' => 'Output', 'fromName' => '', 'replyToField' => '' ) ),
			)
		);
		$email    = new Email_Service();
		$registry = new Action_Type_Registry(
			array(
				new class() extends Action_Type {
					public function type(): string { return 'fixture-multi-output'; }
					public function definition(): array {
						return array(
							'label' => 'Fixture output', 'description' => 'Deterministic output.', 'icon' => 'admin-generic',
							'defaults' => array( 'outputName' => 'Sentiment' ),
							'controls' => array( array( 'key' => 'outputName', 'type' => 'output_name', 'label' => 'Output field' ) ),
							'outputs'  => array( 'result' => array( 'nameSetting' => 'outputName', 'type' => 'string' ) ),
						);
					}
					public function sanitize( array $config ): array { return array( 'type' => $this->type(), 'outputName' => sanitize_text_field( (string) ( $config['outputName'] ?? '' ) ) ); }
					public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok( array(), array( 'result' => 'positive' ) ); }
				},
				new Email_Action( $email ),
				new Webhook_Action(),
			)
		);
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$embed    = new Embed_Settings_Resolver( $resolver );
		$parser   = new Form_Schema_Parser();
		$service  = new Submission_Service( $parser, $email, action_runner: new Action_Runner( $registry ), action_resolver: $resolver, embed_resolver: $embed );

		$draft = $service->create_draft( $form_id, 'https://example.org/contact/' );
		$sid   = (int) $draft['response_id'];
		$pages = $parser->parse_pages( $form_id );
		$service->save_page( $sid, 0, array( 'name' => 'Ada' ), array( 'name' => 'Name' ), $pages );
		$service->save_page( $sid, 1, array( 'message' => 'Useful' ), array( 'message' => 'Message' ), $pages );
		return array( $service, $sid );
	}

	private function count_submissions( string $status = 'any' ): int {
		return count( get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => $status, 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
	}

	private function meta_is_rest_visible( string $meta_key ): bool {
		$registered = get_registered_meta_keys( 'post', Submission_Post_Type::POST_TYPE );
		return ! empty( $registered[ $meta_key ]['show_in_rest'] );
	}
}
