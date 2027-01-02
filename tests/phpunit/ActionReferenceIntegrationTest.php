<?php
/**
 * Action field-reference persistence, runtime, and submission lifecycle integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Context;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Type;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Verified_Render_Generation;

final class ActionReferenceIntegrationTest extends Integration_Test_Case {

	public function test_rest_persistence_heals_optional_mapping_and_rejects_stale_required_or_embed_references(): void {
		$admin_id = $this->create_user_with_role( 'administrator' );
		$this->as_user( $admin_id );
		$registrar = new Meta_Registrar();
		$this->track_filter( 'rest_pre_insert_' . Form_Post_Type::POST_TYPE, array( $registrar, 'authorize_rest_persistence' ), 99, 2 );
		$this->track_filter( 'rest_pre_insert_page', array( $registrar, 'authorize_rest_persistence' ), 99, 2 );

		$email_field = '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->';
		$name_field  = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","inputType":"email"} /-->';
		$pw_field    = '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->';

		// Content-only deletion heals optional replyToField.
		$email_action = array(
			'id'          => '11111111-1111-4111-8111-111111111111',
			'type'        => 'email',
			'requirement' => '',
			'settings'    => array( 'to' => 'admin@example.org', 'subject' => 'Sub', 'fromName' => '', 'replyToField' => 'name', 'additionalContent' => '' ),
		);
		$form_id = $this->create_form( $email_field . $name_field, array( Meta_Keys::ACTIONS => array( $email_action ) ), array( 'post_author' => $admin_id ) );
		$healed  = $this->dispatch_rest( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id, array( 'content' => $email_field ) );
		$this->assertSame( 200, $healed->get_status() );
		$this->assertSame( '', get_post_meta( $form_id, Meta_Keys::ACTIONS, true )[0]['settings']['replyToField'] );

		// Required mapping deletion and stale template placeholder reject without mutating form or actions.
		$register_action = array(
			'id'          => '22222222-2222-4222-8222-222222222222',
			'type'        => 'register_user',
			'requirement' => '',
			'settings'    => array( 'emailField' => 'email', 'usernameField' => '', 'passwordField' => 'password', 'firstNameField' => '', 'lastNameField' => '', 'displayNameField' => '', 'websiteField' => '', 'role' => 'subscriber', 'notifyUser' => false, 'notifyAdmin' => false, 'userIdOutput' => 'User ID' ),
		);
		$reg_form = $this->create_form( $email_field . $pw_field, array( Meta_Keys::ACTIONS => array( $register_action ) ), array( 'post_author' => $admin_id ) );
		$before   = (string) get_post_field( 'post_content', $reg_form, 'raw' );

		$deleted_field = $this->dispatch_rest( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $reg_form, array( 'content' => $pw_field ) );
		$this->assertSame( 400, $deleted_field->get_status() );
		$this->assertSame( 'pwforms_action_references_invalid', $deleted_field->get_data()['code'] );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $reg_form, 'raw' ) );

		$stale_tpl                        = $email_action;
		$stale_tpl['settings']['subject'] = 'Hello %Deleted field%';
		$stale_res                        = $this->dispatch_rest( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $reg_form, array( 'meta' => array( Meta_Keys::ACTIONS => array( $stale_tpl ) ) ) );
		$this->assertSame( 400, $stale_res->get_status() );
		$this->assertSame( array( $register_action ), get_post_meta( $reg_form, Meta_Keys::ACTIONS, true ) );

		// Requirement rejects reserved submission details at REST save; action templates allow bare leading `=`.
		$reserved_req                = $email_action;
		$reserved_req['requirement'] = '=%Page Title% != ""';
		$reserved_res                = $this->dispatch_rest( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id, array( 'meta' => array( Meta_Keys::ACTIONS => array( $reserved_req ) ) ) );
		$this->assertSame( 400, $reserved_res->get_status() );
		$this->assertSame( 'pwforms_action_references_invalid', $reserved_res->get_data()['code'] );

		$leading_eq                        = $email_action;
		$leading_eq['settings']['subject'] = '=Summary: %email%';
		$leading_eq['settings']['replyToField'] = '';
		$leading_res                       = $this->dispatch_rest( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id, array( 'meta' => array( Meta_Keys::ACTIONS => array( $leading_eq ) ) ) );
		$this->assertSame( 200, $leading_res->get_status() );
		$this->assertSame( '=Summary: %email%', get_post_meta( $form_id, Meta_Keys::ACTIONS, true )[0]['settings']['subject'] );

		// Embed override validates against referenced form and preserves host on rejection.
		$page_id = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => $admin_id ) );
		$embed   = serialize_block(
			array(
				'blockName'    => 'pwforms/form',
				'attrs'        => array( 'formId' => $reg_form, 'embedId' => '33333333-3333-4333-8333-333333333333', 'overrideActions' => true, 'actions' => array( $register_action ) ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
		$this->assertSame( 200, $this->dispatch_rest( 'POST', '/wp/v2/pages/' . $page_id, array( 'content' => $embed ) )->get_status() );

		wp_update_post( array( 'ID' => $reg_form, 'post_content' => $pw_field ) );
		$host_before = (string) get_post_field( 'post_content', $page_id, 'raw' );
		$rejected    = $this->dispatch_rest( 'POST', '/wp/v2/pages/' . $page_id, array( 'content' => $embed ) );
		$this->assertSame( 400, $rejected->get_status() );
		$this->assertSame( 'pwforms_action_references_invalid', $rejected->get_data()['code'] );
		$this->assertSame( $host_before, (string) get_post_field( 'post_content', $page_id, 'raw' ) );
	}

	public function test_runtime_runner_skips_stale_ordinary_blocks_stale_sensitive_and_heals_optional(): void {
		$events      = array();
		$received    = null;
		$context     = new Action_Context( 0, 0, array( 'email' => 'a@example.org' ), array( 'email' => 'Email' ), 'https://example.org/' );
		$descriptors = array( array( 'key' => 'email', 'label' => 'Email', 'inputType' => 'email' ) );

		$stale_ord = $this->ordinary_fixture( 'ord-stale', static function () use ( &$events ): void { $events[] = 'stale'; } );
		$later_ord = $this->ordinary_fixture( 'ord-later', static function () use ( &$events ): void { $events[] = 'later'; } );
		$optional  = $this->ordinary_fixture( 'ord-opt', static function ( array $c ) use ( &$received ): void { $received = $c; }, false );
		$sensitive = $this->critical_fixture( static function () use ( &$events ): void { $events[] = 'sensitive'; } );

		$runner = new Action_Runner( $this->action_registry( array( $stale_ord, $later_ord, $optional, $sensitive ) ) );

		// Stale ordinary template is audited & skipped while later valid action runs; optional clears in-memory.
		$res = $runner->run_all(
			array(
				array( 'type' => 'ord-stale', 'settings' => array( 'mappedField' => 'email', 'template' => 'Hi %Deleted%' ) ),
				array( 'type' => 'ord-opt', 'settings' => array( 'mappedField' => 'deleted' ) ),
				array( 'type' => 'ord-later', 'settings' => array( 'mappedField' => 'email', 'template' => 'Hi %Email%' ) ),
			),
			$context,
			null,
			$descriptors
		);
		$this->assertSame( array( 'later' ), $events );
		$this->assertSame( 'action_field_reference_invalid', $res->all()[0]['result']->code );
		$this->assertSame( 'skipped', $res->all()[0]['result']->status );
		$this->assertSame( '', $received['mappedField'] );
		$this->assertTrue( $res->all()[2]['result']->success );

		// Sensitive stale direct mapping blocks before any side effect.
		$events  = array();
		$blocked = $runner->run_all(
			array(
				array( 'type' => 'ord-later', 'settings' => array( 'mappedField' => 'email', 'template' => '' ) ),
				array( 'type' => 'critical-ref', 'settings' => array( 'mappedField' => 'deleted', 'template' => '' ) ),
			),
			$context,
			null,
			$descriptors
		);
		$this->assertSame( array(), $events );
		$this->assertSame( array(), $blocked->all() );
		$this->assertSame( 'pwforms_validation_failed', $blocked->blocking_error()?->get_error_code() );

		// Legacy direct call without descriptors preserves compatibility.
		$runner->run_all( array( array( 'type' => 'ord-later', 'settings' => array( 'mappedField' => 'deleted', 'template' => '' ) ) ), $context );
		$this->assertSame( array( 'later' ), $events );
	}

	public function test_direct_and_response_lifecycles_preflight_critical_and_transitive_failures_before_mutation(): void {
		$events                                = array();
		$stored                                = 0;
		$completed                             = 0;
		[ $producer, $consumer ]               = $this->transitive_actions( $events );
		$critical                              = $this->critical_fixture( static function () use ( &$events ): void { $events[] = 'critical'; } );
		[ $submission, $responses, $parser, $embed ] = $this->services( array( $critical, $producer, $consumer ) );

		$this->track_filter( 'pwforms_submission_stored', static function () use ( &$stored ): void { ++$stored; } );
		$this->track_filter( 'pwforms_actions_completed', static function () use ( &$completed ): void { ++$completed; } );

		$name_field  = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","inputType":"text"} /-->';
		$email_field = '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->';

		// Direct submission uses verified render generation even if live form changed later.
		$form_id    = $this->create_form( $name_field, array( Meta_Keys::ACTIONS => array( array( 'id' => wp_generate_uuid4(), 'type' => 'critical-ref', 'requirement' => '', 'settings' => array( 'mappedField' => 'email' ) ) ) ) );
		$generation = new Verified_Render_Generation( ( new Response_Schema_Snapshot( $parser ) )->capture( $form_id ), $embed->resolve_placement( $form_id ) );
		wp_update_post( array( 'ID' => $form_id, 'post_content' => $email_field ) );

		$before_ids = $this->submission_ids();
		$direct_err = $submission->submit( $form_id, array( 'name' => 'Ada' ), 'https://example.org/form/', render_generation: $generation );
		$this->assertWPError( $direct_err );
		$this->assertSame( 'pwforms_validation_failed', $direct_err->get_error_code() );
		$this->assertSame( $before_ids, $this->submission_ids() );

		// Transitive invalid ordinary producer feeding critical consumer fails before storage (direct) and before draft creation or completion (response).
		$transitive = array(
			array( 'id' => wp_generate_uuid4(), 'type' => 'ordinary-producer', 'requirement' => '', 'settings' => array( 'mappedField' => 'deleted', 'outputName' => 'Generated' ) ),
			array( 'id' => wp_generate_uuid4(), 'type' => 'critical-consumer', 'requirement' => '', 'settings' => array( 'mappedField' => 'generated' ) ),
		);
		$t_form     = $this->create_form( $name_field, array( Meta_Keys::ACTIONS => $transitive ) );
		$this->assertWPError( $submission->submit( $t_form, array( 'name' => 'Ada' ), 'https://example.org/form/' ) );

		$before_draft_ids = $this->submission_ids();
		$draft_err        = $responses->create_draft( $t_form, 'https://example.org/form/' );
		$this->assertWPError( $draft_err );
		$this->assertSame( 'pwforms_validation_failed', $draft_err->get_error_code() );
		$this->assertSame( $before_draft_ids, $this->submission_ids() );

		// Even if an existing draft carries frozen transitive-invalid actions, complete_response() fails before mutating status or token.
		$valid_form  = $this->create_form( $name_field, array( Meta_Keys::ACTIONS => array() ) );
		$draft       = $responses->create_draft( $valid_form, 'https://example.org/form/' );
		$this->assertIsArray( $draft );
		$response_id = (int) $draft['response_id'];
		$this->assertIsArray( $responses->save_page( $response_id, 0, array( 'name' => 'Ada' ), array( 'name' => 'Name' ) ) );
		$effective            = get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$effective['actions'] = $transitive;
		update_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, $effective );
		$token_before = get_post_meta( $response_id, Meta_Keys::TOKEN, true );
		$this->assertWPError( $responses->complete_response( $response_id ) );
		$this->assertSame( 'draft', get_post_status( $response_id ) );
		$this->assertSame( $token_before, get_post_meta( $response_id, Meta_Keys::TOKEN, true ) );
		$this->assertSame( array(), $events );
		$this->assertSame( 0, $stored );
		$this->assertSame( 0, $completed );
	}

	public function test_submitted_field_collision_wins_over_invalid_producer_on_direct_and_response_lifecycles(): void {
		$events                  = array();
		[ $producer, $consumer ] = $this->transitive_actions( $events );
		[ $submission, $responses ] = $this->services( array( $producer, $consumer ) );

		$configs = array(
			array( 'id' => wp_generate_uuid4(), 'type' => 'ordinary-producer', 'requirement' => '', 'settings' => array( 'mappedField' => 'deleted', 'outputName' => 'Status' ) ),
			array( 'id' => wp_generate_uuid4(), 'type' => 'critical-consumer', 'requirement' => '', 'settings' => array( 'mappedField' => 'status' ) ),
		);
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"status","label":"Status","inputType":"text"} /-->',
			array( Meta_Keys::ACTIONS => $configs )
		);

		$direct = $submission->submit( $form_id, array( 'status' => 'submitted' ), 'https://example.org/form/' );
		$this->assertIsArray( $direct );
		$this->assertTrue( $direct['success'] );
		$this->assertSame( array( 'consumer:submitted' ), $events );
		$results = get_post_meta( max( $this->submission_ids() ), Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertSame( 'action_field_reference_invalid', $results[1]['code'] );

		$events = array();
		$draft  = $responses->create_draft( $form_id, 'https://example.org/form/' );
		$responses->save_page( (int) $draft['response_id'], 0, array( 'status' => 'submitted' ), array( 'status' => 'Status' ) );
		$completed = $responses->complete_response( (int) $draft['response_id'] );
		$this->assertIsArray( $completed );
		$this->assertSame( array( 'consumer:submitted' ), $events );
		$this->assertSame( 'publish', get_post_status( (int) $draft['response_id'] ) );
	}

	/** @return array{Submission_Service, Submission_Service, Form_Schema_Parser, Embed_Settings_Resolver} */
	private function services( array $types ): array {
		$email      = new Email_Service();
		$registry   = $this->action_registry( $types );
		$resolver   = new Action_Resolver( $registry );
		$embed      = new Embed_Settings_Resolver( $resolver );
		$parser     = new Form_Schema_Parser();
		$submission = new Submission_Service( $parser, $email, action_runner: new Action_Runner( $registry ), action_resolver: $resolver, embed_resolver: $embed );

		return array( $submission, $submission, $parser, $embed );
	}

	private function ordinary_fixture( string $slug, Closure $cb, bool $required = true ): Action_Type {
		return new class( $slug, $cb, $required ) extends Action_Type {
			public function __construct( private string $slug, private Closure $cb, private bool $required ) {}
			public function type(): string { return $this->slug; }
			public function definition(): array { return ActionReferenceIntegrationTest::fixture_def( $this->required ); }
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { ( $this->cb )( $config ); return Action_Result::ok(); }
		};
	}

	private function critical_fixture( Closure $cb ): Action_Type {
		return new class( $cb ) extends Action_Type implements Sensitive_Action_Type {
			public function __construct( private Closure $cb ) {}
			public function is_blocking(): bool { return true; }
			public function type(): string { return 'critical-ref'; }
			public function definition(): array { return ActionReferenceIntegrationTest::fixture_def( true ); }
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { ( $this->cb )(); return Action_Result::ok(); }
			public function sensitive_field_references( array $config ): array { return array( (string) ( $config['mappedField'] ?? '' ) ); }
			public function run_sensitive( array $config, Action_Context $safe, Sensitive_Action_Context $scoped ): Action_Result { ( $this->cb )(); return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error { return new WP_Error( 'pwforms_validation_failed', 'Unsafe', array( 'status' => 400 ) ); }
		};
	}

	/** @return array{Action_Type, Action_Type} */
	private function transitive_actions( array &$events ): array {
		$producer = new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function type(): string { return 'ordinary-producer'; }
			public function definition(): array {
				return array(
					'label'    => 'Producer',
					'defaults' => array( 'mappedField' => '', 'outputName' => 'Generated' ),
					'controls' => array(
						array( 'key' => 'mappedField', 'type' => 'field', 'label' => 'Field', 'inputTypes' => array( 'text' ), 'required' => true ),
						array( 'key' => 'outputName', 'type' => 'output_name', 'label' => 'Output' ),
					),
					'outputs'  => array( 'value' => array( 'nameSetting' => 'outputName', 'type' => 'string' ) ),
				);
			}
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { $this->events[] = 'producer'; return Action_Result::ok( array(), array( 'value' => 'ready' ) ); }
		};
		$consumer = new class( $events ) extends Action_Type implements Sensitive_Action_Type {
			public function __construct( private array &$events ) {}
			public function is_blocking(): bool { return true; }
			public function type(): string { return 'critical-consumer'; }
			public function definition(): array {
				return array(
					'label'    => 'Consumer',
					'defaults' => array( 'mappedField' => '' ),
					'controls' => array( array( 'key' => 'mappedField', 'type' => 'field', 'label' => 'Field', 'inputTypes' => array( 'string', 'text' ), 'required' => true ) ),
					'outputs'  => array(),
				);
			}
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				$this->events[] = 'consumer:' . (string) ( $context->payload[ (string) ( $config['mappedField'] ?? '' ) ] ?? 'missing' );
				return Action_Result::ok();
			}
			public function sensitive_field_references( array $config ): array { return array(); }
			public function run_sensitive( array $config, Action_Context $safe, Sensitive_Action_Context $scoped ): Action_Result { return $this->run( $config, $safe ); }
			public function blocking_error( Action_Result $result ): WP_Error { return new WP_Error( 'pwforms_validation_failed', 'Unsafe', array( 'status' => 400 ) ); }
		};

		return array( $producer, $consumer );
	}

	/** @return array<string, mixed> */
	public static function fixture_def( bool $required ): array {
		return array(
			'label'    => 'Ref Fixture',
			'defaults' => array( 'mappedField' => '', 'template' => '' ),
			'controls' => array(
				array( 'key' => 'mappedField', 'type' => 'field', 'label' => 'Mapped', 'inputTypes' => array( 'text', 'email' ), 'required' => $required ),
				array( 'key' => 'template', 'type' => 'text', 'label' => 'Template', 'placeholders' => true, 'formulas' => true ),
			),
		);
	}

	/** @return array<int, int> */
	private function submission_ids(): array {
		return array_map( 'intval', get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 ) ) );
	}
}
