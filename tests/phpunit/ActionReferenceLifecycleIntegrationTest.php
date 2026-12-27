<?php
/**
 * Submission lifecycle coverage for action field-reference preflight.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Context;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Type;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Field_Page_Validator;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Verified_Render_Generation;

final class ActionReferenceLifecycleIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_actions( 'pwforms_submission_stored' );
		remove_all_actions( 'pwforms_action_run' );
		remove_all_actions( 'pwforms_actions_completed' );
		remove_all_filters( 'update_post_metadata' );

		parent::tear_down();
	}

	public function test_direct_critical_preflight_uses_verified_generation_before_inserting_or_firing_hooks(): void {
		$runs                              = 0;
		$stored                            = 0;
		$actions                           = 0;
		$critical                          = $this->critical_action(
			static function () use ( &$runs ): void {
				++$runs;
			}
		);
		[ $submission, , $parser, $embed ] = $this->services( array( $critical ) );
		$form_id                           = $this->create_form( 'name', 'Name' );
		$this->store_actions( $form_id, array( $this->action( 'critical-reference', 'email' ) ) );

		$generation = new Verified_Render_Generation(
			( new Response_Schema_Snapshot( $parser ) )->capture( $form_id ),
			$embed->resolve_placement( $form_id )
		);
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => $this->field_content( 'email', 'Email', 'email' ),
			)
		);

		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);
		add_action(
			'pwforms_actions_completed',
			static function () use ( &$actions ): void {
				++$actions;
			}
		);
		$before = $this->submission_ids();

		$result = $submission->submit(
			$form_id,
			array( 'name' => 'Ada' ),
			'https://example.org/form/',
			render_generation: $generation
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( $before, $this->submission_ids() );
		$this->assertSame( 0, $stored );
		$this->assertSame( 0, $actions );
		$this->assertSame( 0, $runs );
	}

	public function test_response_critical_preflight_uses_pinned_schema_before_any_completion_mutation(): void {
		$runs            = 0;
		$stored          = 0;
		$actions         = 0;
		$writes          = array();
		$critical        = $this->critical_action(
			static function () use ( &$runs ): void {
				++$runs;
			}
		);
		[ , $responses ] = $this->services( array( $critical ) );
		$form_id         = $this->create_form( 'name', 'Name' );
		$draft       = $responses->create_draft( $form_id, 'https://example.org/form/' );
		$response_id = (int) $draft['response_id'];
		$effective   = get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$effective['actions'] = array( $this->action( 'critical-reference', 'email' ) );
		update_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, $effective );
		$saved       = $responses->save_page(
			$response_id,
			0,
			array( 'name' => 'Ada' ),
			array( 'name' => 'Name' )
		);
		$this->assertIsArray( $saved );

		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => $this->field_content( 'email', 'Email', 'email' ),
			)
		);
		$before       = array(
			'payload' => get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ),
			'labels'  => get_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, true ),
			'touched' => get_post_meta( $response_id, Meta_Keys::TOUCHED_FIELDS, true ),
			'history' => get_post_meta( $response_id, Meta_Keys::PAGE_HISTORY, true ),
			'token'   => get_post_meta( $response_id, Meta_Keys::TOKEN, true ),
			'content' => get_post_field( 'post_content', $response_id ),
		);
		$guarded_meta = array(
			Meta_Keys::SUBMISSION_PAYLOAD,
			Meta_Keys::SUBMISSION_LABELS,
			Meta_Keys::TOUCHED_FIELDS,
			Meta_Keys::PAGE_HISTORY,
			Meta_Keys::SUBMISSION_SUBMITTED_AT,
			Meta_Keys::TOKEN,
		);
		add_filter(
			'update_post_metadata',
			static function ( mixed $check, int $object_id, string $meta_key ) use ( $response_id, $guarded_meta, &$writes ): mixed {
				if ( $response_id === $object_id && in_array( $meta_key, $guarded_meta, true ) ) {
					$writes[] = $meta_key;
				}
				return $check;
			},
			10,
			3
		);
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);
		add_action(
			'pwforms_actions_completed',
			static function () use ( &$actions ): void {
				++$actions;
			}
		);

		$result = $responses->complete( $response_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 'draft', get_post_status( $response_id ) );
		$this->assertSame( $before['payload'], get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $before['labels'], get_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, true ) );
		$this->assertSame( $before['touched'], get_post_meta( $response_id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertSame( $before['history'], get_post_meta( $response_id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame( $before['token'], get_post_meta( $response_id, Meta_Keys::TOKEN, true ) );
		$this->assertSame( $before['content'], get_post_field( 'post_content', $response_id ) );
		$this->assertSame( array(), $writes );
		$this->assertSame( 0, $stored );
		$this->assertSame( 0, $actions );
		$this->assertSame( 0, $runs );
	}

	public function test_direct_ordinary_invalid_reference_is_skipped_after_storage_and_later_action_runs(): void {
		$events         = array();
		$stored         = 0;
		$ordinary       = $this->ordinary_action(
			'ordinary-reference',
			static function () use ( &$events ): void {
				$events[] = 'stale';
			}
		);
		$later          = $this->ordinary_action(
			'ordinary-later',
			static function () use ( &$events ): void {
				$events[] = 'later';
			}
		);
		[ $submission ] = $this->services( array( $ordinary, $later ) );
		$form_id        = $this->create_form( 'name', 'Name' );
		$this->store_actions(
			$form_id,
			array(
				$this->action( 'ordinary-reference', 'deleted' ),
				$this->action( 'ordinary-later', 'name' ),
			)
		);
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);

		$result = $submission->submit( $form_id, array( 'name' => 'Ada' ), 'https://example.org/form/' );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 1, $stored );
		$this->assertSame( array( 'later' ), $events );
		$submission_id = max( $this->submission_ids() );
		$results       = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertSame( 'action_field_reference_invalid', $results[0]['code'] );
		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertTrue( $results[1]['success'] );
	}

	public function test_direct_invalid_ordinary_producer_for_critical_consumer_fails_before_storage(): void {
		$events                                = array();
		$stored                                = 0;
		$completed                             = 0;
		[ $producer, $consumer ]               = $this->transitive_actions( $events );
		[ $submission ]                        = $this->services( array( $producer, $consumer ) );
		$form_id                               = $this->create_form( 'name', 'Name' );
		[ $producer_config, $consumer_config ] = $this->transitive_configs();
		$this->store_actions( $form_id, array( $producer_config, $consumer_config ) );
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);
		add_action(
			'pwforms_actions_completed',
			static function () use ( &$completed ): void {
				++$completed;
			}
		);
		$before = $this->submission_ids();

		$result = $submission->submit( $form_id, array( 'name' => 'Ada' ), 'https://example.org/form/' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertSame( $before, $this->submission_ids() );
		$this->assertSame( array(), $events );
		$this->assertSame( 0, $stored );
		$this->assertSame( 0, $completed );
	}

	public function test_response_invalid_ordinary_producer_for_critical_consumer_fails_before_mutation(): void {
		$events                                = array();
		$stored                                = 0;
		$completed                             = 0;
		$writes                                = array();
		[ $producer, $consumer ]               = $this->transitive_actions( $events );
		[ , $responses ]                       = $this->services( array( $producer, $consumer ) );
		$form_id                               = $this->create_form( 'name', 'Name' );
		[ $producer_config, $consumer_config ] = $this->transitive_configs();
		$draft       = $responses->create_draft( $form_id, 'https://example.org/form/' );
		$response_id = (int) $draft['response_id'];
		$effective   = get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$effective['actions'] = array( $producer_config, $consumer_config );
		update_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, $effective );
		$this->assertIsArray(
			$responses->save_page(
				$response_id,
				0,
				array( 'name' => 'Ada' ),
				array( 'name' => 'Name' )
			)
		);
		$before       = array(
			'payload' => get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ),
			'labels'  => get_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, true ),
			'touched' => get_post_meta( $response_id, Meta_Keys::TOUCHED_FIELDS, true ),
			'history' => get_post_meta( $response_id, Meta_Keys::PAGE_HISTORY, true ),
			'token'   => get_post_meta( $response_id, Meta_Keys::TOKEN, true ),
			'content' => get_post_field( 'post_content', $response_id ),
		);
		$guarded_meta = array(
			Meta_Keys::SUBMISSION_PAYLOAD,
			Meta_Keys::SUBMISSION_LABELS,
			Meta_Keys::TOUCHED_FIELDS,
			Meta_Keys::PAGE_HISTORY,
			Meta_Keys::SUBMISSION_SUBMITTED_AT,
			Meta_Keys::TOKEN,
		);
		add_filter(
			'update_post_metadata',
			static function ( mixed $check, int $object_id, string $meta_key ) use ( $response_id, $guarded_meta, &$writes ): mixed {
				if ( $response_id === $object_id && in_array( $meta_key, $guarded_meta, true ) ) {
					$writes[] = $meta_key;
				}
				return $check;
			},
			10,
			3
		);
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);
		add_action(
			'pwforms_actions_completed',
			static function () use ( &$completed ): void {
				++$completed;
			}
		);

		$result = $responses->complete( $response_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $response_id ) );
		$this->assertSame( $before['payload'], get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $before['labels'], get_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, true ) );
		$this->assertSame( $before['touched'], get_post_meta( $response_id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertSame( $before['history'], get_post_meta( $response_id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame( $before['token'], get_post_meta( $response_id, Meta_Keys::TOKEN, true ) );
		$this->assertSame( $before['content'], get_post_field( 'post_content', $response_id ) );
		$this->assertSame( array(), $writes );
		$this->assertSame( array(), $events );
		$this->assertSame( 0, $stored );
		$this->assertSame( 0, $completed );
	}

	public function test_direct_submitted_field_wins_over_a_colliding_invalid_ordinary_output(): void {
		$events                  = array();
		[ $producer, $consumer ] = $this->transitive_actions( $events );
		[ $submission ]          = $this->services( array( $producer, $consumer ) );
		$form_id                 = $this->create_form( 'status', 'Status' );
		$this->store_actions( $form_id, $this->submitted_field_collision_configs() );

		$result = $submission->submit(
			$form_id,
			array( 'status' => 'submitted' ),
			'https://example.org/form/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( array( 'consumer:submitted' ), $events );
		$results = get_post_meta( max( $this->submission_ids() ), Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertTrue( $results[0]['success'] );
		$this->assertSame( 'action_field_reference_invalid', $results[1]['code'] );
		$this->assertSame( 'skipped', $results[1]['status'] );
	}

	public function test_response_submitted_field_wins_over_a_colliding_invalid_ordinary_output(): void {
		$events                  = array();
		[ $producer, $consumer ] = $this->transitive_actions( $events );
		[ , $responses ]         = $this->services( array( $producer, $consumer ) );
		$form_id                 = $this->create_form( 'status', 'Status' );
		$this->store_actions( $form_id, $this->submitted_field_collision_configs() );
		$draft = $responses->create_draft( $form_id, 'https://example.org/form/' );
		$this->assertIsArray(
			$responses->save_page(
				(int) $draft['response_id'],
				0,
				array( 'status' => 'submitted' ),
				array( 'status' => 'Status' )
			)
		);

		$result = $responses->complete( (int) $draft['response_id'] );

		$this->assertIsArray( $result );
		$this->assertSame( array( 'consumer:submitted' ), $events );
		$this->assertSame( 'publish', get_post_status( (int) $draft['response_id'] ) );
		$results = get_post_meta( (int) $draft['response_id'], Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertTrue( $results[0]['success'] );
		$this->assertSame( 'action_field_reference_invalid', $results[1]['code'] );
		$this->assertSame( 'skipped', $results[1]['status'] );
	}

	/** @return array{Submission_Service, Response_Service, Form_Schema_Parser, Embed_Settings_Resolver} */
	private function services( array $types ): array {
		$email    = new Email_Service();
		$registry = new Action_Type_Registry( $types );
		$registry->freeze();
		$resolver   = new Action_Resolver( $registry );
		$embed      = new Embed_Settings_Resolver( $resolver );
		$parser     = new Form_Schema_Parser();
		$submission = new Submission_Service(
			$parser,
			$email,
			action_runner: new Action_Runner( $registry ),
			action_resolver: $resolver,
			embed_resolver: $embed
		);
		$responses  = new Response_Service(
			$email,
			$submission,
			$parser,
			new Field_Page_Validator( $submission ),
			$embed
		);

		return array( $submission, $responses, $parser, $embed );
	}

	private function critical_action( Closure $callback ): Action_Type {
		return new class( $callback ) extends Action_Type implements Sensitive_Action_Type {
			public function is_blocking(): bool {
				return true;
			}
			public function __construct( private Closure $callback ) {}

			public function type(): string {
				return 'critical-reference';
			}

			public function definition(): array {
				return ActionReferenceLifecycleIntegrationTest::definition();
			}

			public function sanitize( array $config ): array {
				return array(
					'type'        => $this->type(),
					'mappedField' => sanitize_key( (string) ( $config['mappedField'] ?? '' ) ),
				);
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				unset( $config, $context );
				( $this->callback )();
				return Action_Result::ok();
			}

			public function sensitive_field_references( array $config ): array {
				return array( (string) ( $config['mappedField'] ?? '' ) );
			}

			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
				unset( $config, $safe_context, $scoped_context );
				( $this->callback )();
				return Action_Result::ok();
			}

			public function blocking_error( Action_Result $result ): WP_Error {
				unset( $result );
				return new WP_Error( 'pwforms_validation_failed', 'Unsafe action.', array( 'status' => 400 ) );
			}
		};
	}

	private function ordinary_action( string $type, Closure $callback ): Action_Type {
		return new class( $type, $callback ) extends Action_Type {
			public function __construct( private string $type, private Closure $callback ) {}

			public function type(): string {
				return $this->type;
			}

			public function definition(): array {
				return ActionReferenceLifecycleIntegrationTest::definition();
			}

			public function sanitize( array $config ): array {
				return array(
					'type'        => $this->type(),
					'mappedField' => sanitize_key( (string) ( $config['mappedField'] ?? '' ) ),
				);
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				unset( $config, $context );
				( $this->callback )();
				return Action_Result::ok();
			}
		};
	}

	/** @param array<int, string> $events
	 * @return array{Action_Type, Action_Type}
	 */
	private function transitive_actions( array &$events ): array {
		$producer = new class( $events ) extends Action_Type {
			/** @param array<int, string> $events */
			public function __construct( private array &$events ) {}

			public function type(): string {
				return 'ordinary-producer';
			}

			public function definition(): array {
				return array(
					'label'    => 'Ordinary producer',
					'defaults' => array(
						'mappedField' => '',
						'outputName'  => 'Generated',
					),
					'controls' => array(
						array(
							'key'        => 'mappedField',
							'type'       => 'field',
							'label'      => 'Mapped field',
							'inputTypes' => array( 'text' ),
							'required'   => true,
						),
						array(
							'key'   => 'outputName',
							'type'  => 'output_name',
							'label' => 'Output',
						),
					),
					'outputs'  => array(
						'value' => array(
							'nameSetting' => 'outputName',
							'type'        => 'string',
						),
					),
				);
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				unset( $config, $context );
				$this->events[] = 'producer';
				return Action_Result::ok( array(), array( 'value' => 'ready' ) );
			}
		};
		$consumer = new class( $events ) extends Action_Type implements Sensitive_Action_Type {
			public function is_blocking(): bool {
				return true;
			}
			/** @param array<int, string> $events */
			public function __construct( private array &$events ) {}

			public function type(): string {
				return 'critical-consumer';
			}

			public function definition(): array {
				return array(
					'label'    => 'Critical consumer',
					'defaults' => array( 'mappedField' => '' ),
					'controls' => array(
						array(
							'key'        => 'mappedField',
							'type'       => 'field',
							'label'      => 'Generated field',
							'inputTypes' => array( 'string', 'text' ),
							'required'   => true,
						),
					),
					'outputs'  => array(),
				);
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				$field          = (string) ( $config['mappedField'] ?? '' );
				$this->events[] = 'consumer:' . (string) ( $context->payload[ $field ] ?? 'missing' );
				return Action_Result::ok();
			}

			public function sensitive_field_references( array $config ): array {
				unset( $config );
				return array();
			}

			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
				unset( $scoped_context );
				$field          = (string) ( $config['mappedField'] ?? '' );
				$this->events[] = 'consumer:' . (string) ( $safe_context->payload[ $field ] ?? 'missing' );
				return Action_Result::ok();
			}

			public function blocking_error( Action_Result $result ): WP_Error {
				unset( $result );
				return new WP_Error( 'pwforms_validation_failed', 'Unsafe action.', array( 'status' => 400 ) );
			}
		};

		return array( $producer, $consumer );
	}

	/** @return array{array<string, mixed>, array<string, mixed>} */
	private function transitive_configs(): array {
		return array(
			array(
				'id'          => wp_generate_uuid4(),
				'type'        => 'ordinary-producer',
				'requirement' => '',
				'settings'    => array(
					'mappedField' => 'deleted',
					'outputName'  => 'Generated',
				),
			),
			array(
				'id'          => wp_generate_uuid4(),
				'type'        => 'critical-consumer',
				'requirement' => '',
				'settings'    => array( 'mappedField' => 'generated' ),
			),
		);
	}

	/** @return array{array<string, mixed>, array<string, mixed>} */
	private function submitted_field_collision_configs(): array {
		return array(
			array(
				'id'          => wp_generate_uuid4(),
				'type'        => 'ordinary-producer',
				'requirement' => '',
				'settings'    => array(
					'mappedField' => 'deleted',
					'outputName'  => 'Status',
				),
			),
			array(
				'id'          => wp_generate_uuid4(),
				'type'        => 'critical-consumer',
				'requirement' => '',
				'settings'    => array( 'mappedField' => 'status' ),
			),
		);
	}

	/** @return array<string, mixed> */
	public static function definition(): array {
		return array(
			'label'    => 'Reference fixture',
			'defaults' => array( 'mappedField' => '' ),
			'controls' => array(
				array(
					'key'        => 'mappedField',
					'type'       => 'field',
					'label'      => 'Mapped field',
					'inputTypes' => array( 'text', 'email' ),
					'required'   => true,
				),
			),
		);
	}

	/** @return array<string, mixed> */
	private function action( string $type, string $field ): array {
		return array(
			'id'          => wp_generate_uuid4(),
			'type'        => $type,
			'requirement' => '',
			'settings'    => array( 'mappedField' => $field ),
		);
	}

	/** @param array<int, array<string, mixed>> $actions */
	private function store_actions( int $form_id, array $actions ): void {
		update_post_meta( $form_id, Meta_Keys::ACTIONS, $actions );
	}

	private function create_form( string $key, string $label ): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Action reference lifecycle',
				'post_content' => $this->field_content( $key, $label ),
			)
		);
	}

	private function field_content( string $key, string $label, string $input_type = 'text' ): string {
		return sprintf(
			'<!-- wp:pwforms/textfield {"fieldKey":"%1$s","label":"%2$s","inputType":"%3$s"} /-->',
			esc_attr( $key ),
			esc_attr( $label ),
			esc_attr( $input_type )
		);
	}

	/** @return array<int, int> */
	private function submission_ids(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => -1,
				)
			)
		);
	}
}
