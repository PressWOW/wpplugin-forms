<?php
/**
 * Submission service integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Field_Page_Validator;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Submission_Details;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Submission_Summary;

final class SubmissionServiceIntegrationTest extends WP_UnitTestCase {
	private function webhook(): Webhook_Action {
		return new Webhook_Action(
			static function ( string $host ): array {
				unset( $host );
				return array( '93.184.216.34', '2606:4700:4700::1111' );
			}
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_filters( 'pre_http_request' );
		remove_all_actions( 'pwforms_submission_stored' );
		remove_all_actions( 'pwforms_email_sent' );
		remove_all_actions( 'pwforms_action_run' );
		remove_all_actions( 'pwforms_actions_completed' );
		remove_all_filters( 'pwforms_submission_success_response' );
		remove_all_filters( 'update_post_metadata' );

		parent::tear_down();
	}

	public function test_direct_submit_persists_final_fields_results_summary_and_completion_hook(): void {
		( new Meta_Registrar() )->register_meta();
		$registered_meta = get_registered_meta_keys( 'post', Submission_Post_Type::POST_TYPE );
		$this->assertArrayHasKey( Meta_Keys::SUBMISSION_FINAL_PAYLOAD, $registered_meta );
		$this->assertArrayHasKey( Meta_Keys::SUBMISSION_FINAL_LABELS, $registered_meta );
		$this->assertFalse( $registered_meta[ Meta_Keys::SUBMISSION_FINAL_PAYLOAD ]['show_in_rest'] );
		$this->assertFalse( $registered_meta[ Meta_Keys::SUBMISSION_FINAL_LABELS ]['show_in_rest'] );

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Output Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"message","label":"Message"} /-->',
			)
		);
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'id'       => '11111111-1111-4111-8111-111111111111',
					'type'     => 'fixture-final-output',
					'settings' => array( 'outputName' => 'Sentiment' ),
				),
				array(
					'id'       => '22222222-2222-4222-8222-222222222222',
					'type'     => 'email',
					'settings' => array(
						'to'           => 'editor@example.org',
						'subject'      => 'Output notification',
						'fromName'     => '',
						'replyToField' => '',
					),
				),
			)
		);

		add_filter( 'pre_wp_mail', '__return_true' );

		$email    = new Email_Service();
		$registry = new Action_Type_Registry(
			array(
				new class() extends Action_Type {
					public function type(): string {
						return 'fixture-final-output';
					}

					public function definition(): array {
						return array(
							'label'       => 'Fixture output',
							'description' => 'Publishes one deterministic field.',
							'icon'        => 'admin-generic',
							'defaults'    => array( 'outputName' => 'Sentiment' ),
							'controls'    => array(
								array(
									'key'   => 'outputName',
									'type'  => 'output_name',
									'label' => 'Output field',
								),
							),
							'outputs'     => array(
								'result' => array(
									'nameSetting' => 'outputName',
									'type'        => 'string',
								),
							),
						);
					}

					public function sanitize( array $config ): array {
						return array(
							'type'       => $this->type(),
							'outputName' => sanitize_text_field( (string) ( $config['outputName'] ?? '' ) ),
						);
					}

					public function run( array $config, Action_Context $context ): Action_Result {
						unset( $config, $context );

						return Action_Result::ok( array(), array( 'result' => 'positive' ) );
					}
				},
				new Email_Action( $email ),
				$this->webhook(),
			)
		);
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$service  = new Submission_Service(
			new Form_Schema_Parser(),
			$email,
			action_runner: new Action_Runner( $registry ),
			action_resolver: $resolver
		);

		$completed = array();
		add_action(
			'pwforms_actions_completed',
			static function ( int $submission_id, int $completed_form_id, array $submitted, array $final_payload, $results ) use ( &$completed ): void {
				$completed = array(
					'submission_id' => $submission_id,
					'form_id'       => $completed_form_id,
					'submitted'     => $submitted,
					'final'         => $final_payload,
					'results'       => $results,
					'persisted'     => array(
						'payload' => get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ),
						'labels'  => get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_LABELS, true ),
						'results' => get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true ),
						'content' => (string) get_post_field( 'post_content', $submission_id ),
					),
				);
			},
			10,
			5
		);

		$response = $service->submit(
			$form_id,
			array( 'message' => 'A useful product' ),
			'https://example.org/contact/'
		);

		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );
		$this->assertSame( $form_id, $completed['form_id'] );
		$this->assertSame( array( 'message' => 'A useful product' ), $completed['submitted'] );
		$output_result = current(
			array_values(
				array_filter(
					$completed['persisted']['results'],
					static fn( array $entry ): bool => '11111111-1111-4111-8111-111111111111' === ( $entry['id'] ?? '' )
				)
			)
		);
		$this->assertIsArray( $output_result );
		$this->assertSame(
			array(
				'message'   => 'A useful product',
				'sentiment' => 'positive',
			),
			$completed['final']
		);
		$this->assertSame( $completed['final'], $completed['persisted']['payload'] );
		$this->assertSame(
			array(
				'message'   => 'Message',
				'sentiment' => 'Sentiment',
			),
			$completed['persisted']['labels']
		);
		$this->assertCount( 2, $completed['persisted']['results'] );
		$this->assertTrue( $completed['persisted']['results'][0]['success'] );
		$this->assertTrue( $completed['persisted']['results'][1]['success'] );
		$this->assertSame(
			array(
				'slot'   => 'result',
				'key'    => 'sentiment',
				'label'  => 'Sentiment',
				'type'   => 'string',
				'value'  => 'positive',
				'source' => array(
					'actionId'   => '11111111-1111-4111-8111-111111111111',
					'actionType' => 'fixture-final-output',
				),
			),
			$output_result['outputs'][0]
		);
		$this->assertStringContainsString( 'Sentiment: positive', $completed['persisted']['content'] );
		$this->assertStringNotContainsString( '<strong>Sentiment:</strong>', $completed['persisted']['content'] );
		$this->assertSame(
			array( 'message' => 'A useful product' ),
			get_post_meta( $completed['submission_id'], Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$this->assertSame(
			array( 'message' => 'Message' ),
			get_post_meta( $completed['submission_id'], Meta_Keys::SUBMISSION_LABELS, true )
		);
		$this->assertTrue( (bool) get_post_meta( $completed['submission_id'], Meta_Keys::SUBMISSION_EMAIL_SENT, true ) );
		$this->assertSame( $completed['final'], $completed['results']->final_fields()->payload() );
	}

	/**
	 * @dataProvider required_meta_failure_modes
	 */
	public function test_direct_submit_isolates_required_meta_persistence_failures( bool $should_throw ): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Persistence Failure Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		add_filter( 'pre_wp_mail', '__return_true' );

		add_filter(
			'update_post_metadata',
			static function ( $check, int $object_id, string $meta_key ) use ( $should_throw ) {
				unset( $object_id );

				if ( Meta_Keys::SUBMISSION_FINAL_LABELS !== $meta_key ) {
					return $check;
				}

				if ( $should_throw ) {
					throw new RuntimeException( 'Injected final-label persistence failure.' );
				}

				return false;
			},
			10,
			3
		);

		$completed = 0;
		$ran       = 0;
		add_action(
			'pwforms_actions_completed',
			static function () use ( &$completed ): void {
				++$completed;
			}
		);
		add_action(
			'pwforms_action_run',
			static function () use ( &$ran ): void {
				++$ran;
			}
		);

		$response = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'name' => 'Ada' ),
			'https://example.org/contact/'
		);

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'pwforms_submission_persistence_failed', $response->get_error_code() );
		$this->assertSame( 1, $ran, 'Action execution remains observable despite persistence failure.' );
		$this->assertSame( 0, $completed, 'Completion hook requires every final-state write.' );

		$submissions   = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$submission_id = (int) $submissions[0];

		$this->assertSame( array( 'name' => 'Ada' ), get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array( 'name' => 'Ada' ), get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ) );
		$this->assertFalse( metadata_exists( 'post', $submission_id, Meta_Keys::SUBMISSION_FINAL_LABELS ) );
		$this->assertCount( 1, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true ) );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Ada', (string) get_post_field( 'post_content', $submission_id ) );
		$this->assertTrue( (bool) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMAIL_SENT, true ) );
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function required_meta_failure_modes(): array {
		return array(
			'false return' => array( false ),
			'throwable'    => array( true ),
		);
	}

	/**
	 * WX-1 behavior change: an email-action failure is RECORDED, not fatal. The
	 * submission still completes + redirects (no 500). The legacy email meta is
	 * mirrored from the action result, and the action audit log is stored.
	 *
	 * @return void
	 */
	public function test_email_failure_is_recorded_and_submission_still_completes(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Submission Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://example.org/thanks/' );

		// Force wp_mail to fail so the email action returns a failure.
		add_filter( 'pre_wp_mail', '__return_false' );
		add_action(
			'pwforms_actions_completed',
			static function (): void {
				throw new RuntimeException( 'A completion integration failed.' );
			}
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'name' => 'Ada' ),
			'https://example.org/contact/'
		);

		// No WP_Error, no 500: the submission completes and redirects.
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'https://example.org/thanks/', $result['redirect_url'] );

		$submissions = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$this->assertCount( 1, $submissions );
		$submission_id = (int) $submissions[0];

		$this->assertSame( array( 'name' => 'Ada' ), get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array( 'name' => 'Ada' ), get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ) );
		$this->assertSame( array( 'name' => 'Name' ), get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_LABELS, true ) );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Ada', (string) get_post_field( 'post_content', $submission_id ) );

		// Legacy email meta mirrored from the (failed) email action result.
		$this->assertFalse( (bool) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMAIL_SENT, true ) );
		$this->assertSame(
			'WordPress could not send the notification email.',
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMAIL_ERROR, true )
		);

		// Action audit log records the single failed email action.
		$results = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertIsArray( $results );
		$this->assertCount( 1, $results );
		$this->assertSame( 'email', $results[0]['type'] );
		$this->assertFalse( $results[0]['success'] );
	}

	/**
	 * A single-page submit writes a readable "Label: value" summary into the
	 * submission post_content (admin-visible RESULTS mirror), comma-joins
	 * multi-value fields, and never stores raw HTML from user input.
	 *
	 * @return void
	 */
	public function test_single_page_submit_writes_editable_detail_blocks_into_post_content(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Summary Form',
				'post_content' =>
					'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name &amp; Role"} /-->'
					. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"empty","label":"Empty field"} /-->'
					. '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"a","label":"A"},{"value":"b","label":"B"}]} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		$embed_id     = wp_generate_uuid4();
		$host_id      = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Summary host',
				'post_content' => sprintf( '<!-- wp:pwforms/form {"formId":%d,"embedId":"%s"} /-->', $form_id, $embed_id ),
			)
		);
		$canonical    = esc_url_raw( (string) get_permalink( $host_id ) );
		$reported_url = $canonical . '?browser=1#form';

		add_filter( 'pre_wp_mail', '__return_true' );
		$action_details = null;
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $action_result, Action_Context $context ) use ( &$action_details ): void {
				unset( $type, $config, $action_result );
				$action_details = $context->details;
			},
			10,
			4
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'name'    => 'Ada <script>alert(1)</script>',
				'message' => 'Hello there',
				'empty'   => '',
				'topics'  => array( 'a', 'b' ),
			),
			$reported_url,
			$host_id,
			$embed_id
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );

		$submissions = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$this->assertCount( 1, $submissions );
		$submission_id = (int) $submissions[0];
		$content       = (string) get_post_field( 'post_content', $submission_id );
		$blocks        = parse_blocks( $content );

		$this->assertSame(
			array(
				'core/heading',
				'core/paragraph',
				'core/paragraph',
				'core/paragraph',
				'core/paragraph',
				'core/heading',
				'core/paragraph',
				'core/paragraph',
				'core/paragraph',
				'core/paragraph',
				'core/heading',
				'core/paragraph',
			),
			array_column( $blocks, 'blockName' )
		);
		$this->assertSame( array( 2, 2, 2 ), array_column( array( $blocks[0]['attrs'], $blocks[5]['attrs'], $blocks[10]['attrs'] ), 'level' ) );
		$this->assertStringContainsString( '<strong>Page Title:</strong><br>Summary host', $blocks[1]['innerHTML'] );
		$this->assertStringContainsString( '<strong>Page URL:</strong><br><a href="' . esc_url( $canonical ) . '">' . esc_html( $canonical ) . '</a>', $blocks[2]['innerHTML'] );
		$this->assertStringContainsString( '<strong>Browser-reported URL (untrusted):</strong><br>' . esc_html( $reported_url ), $blocks[3]['innerHTML'] );
		$this->assertStringNotContainsString( '<a href=', $blocks[3]['innerHTML'] );
		$submitted_at = (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SUBMITTED_AT, true );
		$this->assertInstanceOf( Submission_Details::class, $action_details );
		$this->assertSame( $canonical, $action_details->source_url );
		$this->assertSame( $reported_url, $action_details->reported_url );
		$this->assertSame( $submitted_at, $action_details->submitted_at );
		$this->assertStringContainsString( mysql2date( (string) get_option( 'date_format' ), $submitted_at ), $blocks[4]['innerHTML'] );
		$this->assertStringContainsString( mysql2date( (string) get_option( 'time_format' ), $submitted_at ), $blocks[4]['innerHTML'] );
		$this->assertStringContainsString( $submitted_at, (string) get_post_field( 'post_title', $submission_id ) );
		$this->assertStringContainsString( '<strong>Name &amp; Role:</strong><br>Ada', $blocks[6]['innerHTML'] );
		$this->assertStringContainsString( '<strong>Message:</strong><br>Hello there', $blocks[7]['innerHTML'] );
		$this->assertStringContainsString( '<strong>Empty field:</strong><br>Empty', $blocks[8]['innerHTML'] );
		$this->assertStringContainsString( '<strong>Topics:</strong><br>a, b', $blocks[9]['innerHTML'] );
		$this->assertStringContainsString( '<strong>Email:</strong><br>Succeeded', $blocks[11]['innerHTML'] );
		$this->assertStringContainsString( 'Recipients:', $blocks[11]['innerHTML'] );
		$this->assertStringContainsString( 'Subject:', $blocks[11]['innerHTML'] );
		$this->assertStringNotContainsString( 'Headers:', $blocks[11]['innerHTML'] );
		$this->assertStringNotContainsString( 'Body:', $blocks[11]['innerHTML'] );
		$this->assertStringNotContainsString( '<script>', $content );
		$this->assertStringNotContainsString( '<!-- wp:pwforms/', $content );
		$this->assertSame( array( 'name', 'message', 'empty', 'topics' ), array_keys( get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) ) );
		$this->assertFalse( metadata_exists( 'post', $submission_id, '_pwforms_ip_address' ) );
	}

	public function test_submission_document_budget_preserves_blocks_and_immutable_meta_after_manual_edit(): void {
		$large   = str_repeat( 'a', 20000 );
		$payload = array(
			'first'  => $large,
			'second' => 'This value is omitted.',
			'empty'  => '',
		);
		$labels  = array(
			'first'  => 'First',
			'second' => 'Second',
			'empty'  => 'Empty',
		);
		$content = Submission_Summary::build(
			$payload,
			$labels,
			new Submission_Details( 'https://example.org/source/', '2026-07-18 12:34:56' ),
			array()
		);
		$blocks = parse_blocks( $content );

		$this->assertCount( 9, $blocks );
		$this->assertStringContainsString( 'Value omitted from details.', $blocks[6]['innerHTML'] );
		$this->assertStringContainsString( 'Value omitted from details.', $blocks[7]['innerHTML'] );

		$submission_id = self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, $payload );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_LABELS, $labels );
		wp_update_post( array( 'ID' => $submission_id, 'post_content' => '<!-- wp:paragraph --><p>Edited by an administrator.</p><!-- /wp:paragraph -->' ) );

		$this->assertSame( $payload, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $labels, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LABELS, true ) );
	}

	public function test_submission_action_paragraphs_render_all_statuses_audit_outputs_and_messages(): void {
		$content = Submission_Summary::build(
			array( 'name' => 'Ada' ),
			array( 'name' => 'Name' ),
			new Submission_Details( '', '2026-07-18 12:34:56' ),
			array(
				array(
					'type'    => 'fixture',
					'label'   => 'Safe <Fixture>',
					'status'  => 'success',
					'meta'    => array( 'url' => 'https://example.org/hook', 'headers' => array( 'Secret' => 'value' ), 'body' => 'secret' ),
					'outputs' => array( array( 'label' => 'Generated', 'value' => 'Accepted' ) ),
				),
				array( 'type' => 'broken', 'label' => 'Broken', 'status' => 'failed', 'message' => 'Delivery failed.' ),
				array( 'type' => 'missing', 'label' => 'missing', 'status' => 'skipped', 'message' => 'Unavailable.' ),
			)
		);
		$blocks  = parse_blocks( $content );
		$actions = array_slice( $blocks, -3 );

		$this->assertStringContainsString( '<strong>Safe:</strong><br>Succeeded; URL: https://example.org/hook; Generated: Accepted', $actions[0]['innerHTML'] );
		$this->assertStringNotContainsString( 'Secret', $actions[0]['innerHTML'] );
		$this->assertStringNotContainsString( 'secret', $actions[0]['innerHTML'] );
		$this->assertStringContainsString( '<strong>Broken:</strong><br>Failed; Delivery failed.', $actions[1]['innerHTML'] );
		$this->assertStringContainsString( '<strong>missing:</strong><br>Skipped; Unavailable.', $actions[2]['innerHTML'] );
		$this->assertSame( 1, substr_count( $content, '<strong>Name:</strong><br>Ada' ) );
	}

	/**
	 * Default resolution: a form with NO actions meta and NO recipient meta
	 * still emails the site admin (the back-compat default), and the action
	 * audit log records the single successful email action.
	 *
	 * @return void
	 */
	public function test_default_resolution_emails_site_admin_when_no_recipient_configured(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Default Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);

		$captured = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, array $atts ) use ( &$captured ) {
				$captured = $atts;
				return true;
			},
			10,
			2
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'name' => 'Ada' ),
			'https://example.org/contact/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );

		// Defaulted to the site admin_email.
		$this->assertSame( array( get_option( 'admin_email' ) ), $captured['to'] );

		$submissions   = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$submission_id = (int) $submissions[0];

		$this->assertTrue( (bool) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMAIL_SENT, true ) );
		$results = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertCount( 1, $results );
		$this->assertTrue( $results[0]['success'] );
	}

	/**
	 * Default resolution seeded from legacy recipient meta: an existing form
	 * still emails its configured recipient exactly as before.
	 *
	 * @return void
	 */
	public function test_default_resolution_seeds_from_legacy_recipient_meta(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Legacy Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::EMAIL_SUBJECT, 'Legacy subject' );

		$captured = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, array $atts ) use ( &$captured ) {
				$captured = $atts;
				return true;
			},
			10,
			2
		);

		( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'name' => 'Ada' ),
			'https://example.org/contact/'
		);

		$this->assertSame( array( 'editor@example.org' ), $captured['to'] );
		$this->assertSame( 'Legacy subject', (string) $captured['subject'] );
	}

	/**
	 * Two email actions (one literal admin, one `%Email%`-resolved submitter)
	 * both fire end-to-end through submit(); the audit log records both.
	 *
	 * @return void
	 */
	public function test_two_email_actions_both_fire_through_submit(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Two Action Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
			)
		);
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'type'    => 'email',
					'to'      => 'admin@example.org',
					'subject' => 'Admin copy',
				),
				array(
					'type'    => 'email',
					'to'      => '%Email%',
					'subject' => 'Your copy',
				),
			)
		);

		$mails = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, array $atts ) use ( &$mails ) {
				$mails[] = $atts['to'];
				return true;
			},
			10,
			2
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'email' => 'visitor@example.org' ),
			'https://example.org/contact/'
		);

		$this->assertIsArray( $result );
		$this->assertCount( 2, $mails );
		$this->assertContains( array( 'admin@example.org' ), $mails );
		$this->assertContains( array( 'visitor@example.org' ), $mails );

		$submissions = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$results     = get_post_meta( (int) $submissions[0], Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertCount( 2, $results );
		$this->assertTrue( $results[0]['success'] );
		$this->assertTrue( $results[1]['success'] );
	}

	/**
	 * A webhook action runs through submit(); the resolved (placeholder-
	 * substituted, URL-encoded) URL is asserted via pre_http_request, and the
	 * audit log + pwforms_action_run hook reflect it.
	 *
	 * @return void
	 */
	public function test_webhook_action_fires_through_submit_with_resolved_url(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Webhook Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
			)
		);
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'type' => 'webhook',
					'url'  => 'https://hooks.example.org/?email=%Email%',
				),
			)
		);

		$requests = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$requests ) {
				$requests[] = (string) $url;
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			3
		);

		$run_events = array();
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, $result ) use ( &$run_events ): void {
				$run_events[] = array(
					'type'    => $type,
					'success' => $result->success,
				);
			},
			10,
			3
		);

		$email    = new Email_Service();
		$registry = new Action_Type_Registry( array( new Email_Action( $email ), $this->webhook() ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$service  = new Submission_Service(
			new Form_Schema_Parser(),
			$email,
			action_runner: new Action_Runner( $registry ),
			action_resolver: $resolver
		);

		$result = $service->submit(
			$form_id,
			array( 'email' => 'a+b@example.org' ),
			'https://example.org/contact/'
		);

		$this->assertIsArray( $result );
		$this->assertCount( 1, $requests );
		$this->assertSame( 'https://hooks.example.org/?email=a%2Bb%40example.org', $requests[0] );
		$this->assertSame(
			array(
				array(
					'type'    => 'webhook',
					'success' => true,
				),
			),
			$run_events
		);

		remove_all_filters( 'pre_http_request' );
		remove_all_actions( 'pwforms_action_run' );
	}

	public function test_successful_submission_fires_hook_and_allows_response_filter(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Hooked Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"Consent","value":"yes"} /--><!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha"},{"value":"beta","label":"Beta"}]} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://example.org/default-thanks/' );

		add_filter( 'pre_wp_mail', '__return_true' );

		$stored_args = array();
		add_action(
			'pwforms_submission_stored',
			static function ( int $submission_id, int $stored_form_id, array $payload ) use ( &$stored_args ): void {
				$stored_args = array(
					'submission_id' => $submission_id,
					'form_id'       => $stored_form_id,
					'payload'       => $payload,
				);
			},
			10,
			3
		);

		$response_filter_args = array();
		add_filter(
			'pwforms_submission_success_response',
			static function ( array $response, int $submission_id, int $filtered_form_id ) use ( &$response_filter_args ): array {
				$response_filter_args     = array(
					'submission_id' => $submission_id,
					'form_id'       => $filtered_form_id,
				);
				$response['redirect_url'] = add_query_arg(
					array(
						'submission' => (string) $submission_id,
						'form'       => (string) $filtered_form_id,
					),
					'https://example.org/filtered-thanks/'
				);

				return $response;
			},
			10,
			3
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'name'    => '<b>Ada</b>',
				'consent' => 'yes',
				'topics'  => array( 'alpha', 'beta' ),
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertStringStartsWith( 'https://example.org/filtered-thanks/', $result['redirect_url'] );

		$this->assertSame( $form_id, $stored_args['form_id'] );
		$this->assertSame( $form_id, $response_filter_args['form_id'] );
		$this->assertSame( $stored_args['submission_id'], $response_filter_args['submission_id'] );
		$this->assertGreaterThan( 0, $stored_args['submission_id'] );
		$this->assertSame(
			array(
				'name'    => 'Ada',
				'consent' => 'yes',
				'topics'  => array( 'alpha', 'beta' ),
			),
			$stored_args['payload']
		);
		$this->assertSame( $stored_args['payload'], get_post_meta( $stored_args['submission_id'], Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertTrue( (bool) get_post_meta( $stored_args['submission_id'], Meta_Keys::SUBMISSION_EMAIL_SENT, true ) );
	}

	public function test_submit_returns_redirect_confirmation(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Redirect Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://example.org/thanks/' );

		add_filter( 'pre_wp_mail', '__return_true' );

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'name' => 'Ada' ),
			'https://example.org/source/'
		);

		// Confirmation is always a redirect (decision #3): the shape is just
		// `{ redirect_url }` — no mode, no message.
		$this->assertIsArray( $result );
		$this->assertSame( array( 'redirect_url' => 'https://example.org/thanks/' ), $result['confirmation'] );
		$this->assertArrayNotHasKey( 'mode', $result['confirmation'] );
		$this->assertArrayNotHasKey( 'message', $result['confirmation'] );
		$this->assertSame( 'https://example.org/thanks/', $result['redirect_url'] );
	}

	public function test_required_field_missing_returns_validation_error(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":[],"messageMode":"custom","message":"Required once"},{"id":"00000000-0000-4000-8000-000000000002","type":"custom_formula","parameters":{"formula":"=false"},"messageMode":"custom","message":"Required once"}]} /-->'
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'name' => '   ' ),
			'https://example.org/source/'
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$data = $result->get_error_data();
		$this->assertSame( 400, $data['status'] );
		$this->assertSame( array( 'Required once' ), $data['field_errors']['name'] );
	}

	public function test_direct_submit_enforces_wordpress_email_availability(): void {
		$email = 'taken-direct-' . wp_generate_password( 8, false ) . '@example.com';
		self::factory()->user->create( array( 'user_email' => $email ) );
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","validationRules":[{"id":"00000000-0000-4000-8000-000000000041","type":"wordpress_email_available","parameters":[],"messageMode":"custom","message":"Email taken"}]} /-->'
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'email' => $email ),
			'https://example.org/source/'
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertSame( array( 'Email taken' ), $result->get_error_data()['field_errors']['email'] );
	}

	public function test_unified_validation_preserves_ordered_duplicate_messages_and_rejects_forged_optional_choices(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"code","label":"Code","validationRules":[{"id":"00000000-0000-4000-8000-000000000011","type":"minimum_length","parameters":{"length":5},"messageMode":"custom","message":"Same"},{"id":"00000000-0000-4000-8000-000000000012","type":"custom_formula","parameters":{"formula":"=false"},"messageMode":"custom","message":"Same"}]} /-->'
			. '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->'
		);

		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
		$result  = $service->submit(
			$form_id,
			array( 'code' => 'x', 'country' => 'forged' ),
			'https://example.org/source/'
		);

		$this->assertWPError( $result );
		$this->assertSame( array( 'Same', 'Same' ), $result->get_error_data()['field_errors']['code'] );
		$this->assertSame( array( 'This field contains an invalid value.' ), $result->get_error_data()['field_errors']['country'] );
	}

	public function test_request_integrity_rejects_adversarial_field_shapes_without_leaking_values(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"Consent","value":"yes"} /-->'
			. '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha"},{"value":"beta","label":"Beta"}]} /-->'
			. '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /-->'
			. '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->'
		);
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
		$cases   = array(
			array( 'name', array( 'nested' ), 'nested' ),
			array( 'consent', 'forged-consent', 'forged-consent' ),
			array( 'plan', array( 'basic' ), 'basic' ),
			array( 'country', 'forged-country', 'forged-country' ),
			array( 'topics', 'alpha', 'alpha' ),
			array( 'topics', array( 'choice' => 'alpha' ), 'choice' ),
			array( 'topics', array( array( 'alpha' ) ), 'alpha' ),
			array( 'topics', array( 'alpha', 'alpha' ), 'alpha' ),
			array( 'topics', array( 'alpha', 'forged-topic' ), 'forged-topic' ),
		);

		foreach ( $cases as $case ) {
			list( $key, $raw, $secret ) = $case;
			$result = $service->submit(
				$form_id,
				array( $key => $raw ),
				'https://example.org/source/'
			);

			$this->assertWPError( $result );
			$this->assertSame( array( 'This field contains an invalid value.' ), $result->get_error_data()['field_errors'][ $key ] );
			$this->assertStringNotContainsString( $secret, wp_json_encode( $result->get_error_data() ) );
		}
	}

	public function test_submit_creates_one_formula_clock_for_all_field_rules(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"first","label":"First","validationRules":[{"id":"00000000-0000-4000-8000-000000000021","type":"custom_formula","parameters":{"formula":"=false"},"messageMode":"custom","message":"First failed"}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"second","label":"Second","validationRules":[{"id":"00000000-0000-4000-8000-000000000022","type":"custom_formula","parameters":{"formula":"=false"},"messageMode":"custom","message":"Second failed"}]} /-->'
		);
		$clock_calls = 0;
		$service     = new Submission_Service(
			new Form_Schema_Parser(),
			new Email_Service(),
			validation_clock_factory: static function () use ( &$clock_calls ): array {
				++$clock_calls;
				return array(
					'timezone'        => 'Europe/Zurich',
					'serverTimestamp' => '2026-08-02T12:00:00+02:00',
				);
			}
		);

		$result = $service->submit(
			$form_id,
			array( 'first' => 'a', 'second' => 'b' ),
			'https://example.org/source/'
		);

		$this->assertWPError( $result );
		$this->assertSame( 1, $clock_calls );
		$this->assertSame( array( 'First failed' ), $result->get_error_data()['field_errors']['first'] );
		$this->assertSame( array( 'Second failed' ), $result->get_error_data()['field_errors']['second'] );
	}

	public function test_invalid_email_returns_validation_error_and_valid_email_passes(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","validationRules":[{"id":"9cffe18a-50ca-4599-81e2-b39314b631e5","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );

		foreach ( array( 'not-an-email', 'name@example', 'name @example.com', 'name@.com', 'name@example.', 'name@@example.com' ) as $bad ) {
			$invalid = $service->submit(
				$form_id,
				array( 'email' => $bad ),
				'https://example.org/source/'
			);
			$this->assertWPError( $invalid, "Expected '$bad' to be rejected" );
			$this->assertSame( 'pwforms_validation_failed', $invalid->get_error_code() );
			$this->assertArrayHasKey( 'email', $invalid->get_error_data()['field_errors'] );
		}

		foreach ( array( 'name@example.com', 'name+tag@example.co.uk' ) as $good ) {
			$valid = $service->submit(
				$form_id,
				array( 'email' => $good ),
				'https://example.org/source/'
			);
			$this->assertIsArray( $valid, "Expected '$good' to pass" );
			$this->assertTrue( $valid['success'] );
		}
	}

	public function test_max_length_violation_returns_error_and_within_limit_passes(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"code","label":"Code","validationRules":[{"id":"3b067c9b-7a7e-4cbe-8149-d97a079fdecc","type":"maximum_length","parameters":{"length":5},"messageMode":"default","message":""}]} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$too_long = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'code' => '123456' ),
			'https://example.org/source/'
		);

		$this->assertWPError( $too_long );
		$this->assertArrayHasKey( 'code', $too_long->get_error_data()['field_errors'] );

		$ok = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'code' => '12345' ),
			'https://example.org/source/'
		);

		$this->assertIsArray( $ok );
	}

	public function test_phone_requires_at_least_five_digits(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"phone","label":"Phone","inputType":"tel"} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		// Four digits (separators stripped) fails.
		$fail = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'phone' => '12 34' ),
			'https://example.org/source/'
		);
		$this->assertWPError( $fail );
		$this->assertArrayHasKey( 'phone', $fail->get_error_data()['field_errors'] );
		$this->assertSame( array( 'Enter a valid phone number.' ), $fail->get_error_data()['field_errors']['phone'] );

		// Exactly five digits passes.
		$pass = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'phone' => '12345' ),
			'https://example.org/source/'
		);
		$this->assertIsArray( $pass );

		// Separators (+, spaces, dashes) are stripped; the digit count is what matters.
		$pass2 = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'phone' => '+41 79 123 45 67' ),
			'https://example.org/source/'
		);
		$this->assertIsArray( $pass2 );
	}

	public function test_url_accepts_protocol_free_paths_and_valid_ipv4_addresses(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"site","label":"Website","inputType":"url"} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );

		$fail = $service->submit(
			$form_id,
			array( 'site' => 'example' ),
			'https://example.org/source/'
		);
		$this->assertWPError( $fail );
		$this->assertSame( array( 'Enter a valid web address.' ), $fail->get_error_data()['field_errors']['site'] );

		$pass = $service->submit(
			$form_id,
			array( 'site' => 'example.com/path' ),
			'https://example.org/source/'
		);
		$this->assertIsArray( $pass );
	}

	public function test_integer_type_is_signed_and_canonical(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"qty","label":"Qty","inputType":"number"} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		// Non-ASCII-integer input fails the structural Integer parser.
		$fail = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'qty' => '12a' ),
			'https://example.org/source/'
		);
		$this->assertWPError( $fail );
		$this->assertArrayHasKey( 'qty', $fail->get_error_data()['field_errors'] );
		$this->assertSame( array( 'Enter a valid integer.' ), $fail->get_error_data()['field_errors']['qty'] );

		// A decimal also fails because Integer accepts whole numbers only.
		$fail_decimal = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'qty' => '4.2' ),
			'https://example.org/source/'
		);
		$this->assertWPError( $fail_decimal );

		$pass = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'qty' => '-00012345' ),
			'https://example.org/source/'
		);
		$this->assertIsArray( $pass );
		$this->assertSame( '-12345', $this->latest_submission_payload()['qty'] );

		$tagged = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'qty' => '<b>-0007</b>' ),
			'https://example.org/source/'
		);
		$this->assertIsArray( $tagged );
		$this->assertSame( '-7', $this->latest_submission_payload()['qty'] );
	}

	/** @dataProvider hostile_scalar_provider */
	public function test_scalar_fields_reject_non_scalar_values_without_storage_or_warnings( string $block, string $key ): void {
		$form_id = $this->create_validation_form( $block );
		add_filter( 'pre_wp_mail', '__return_true' );
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );

		foreach ( array( array(), array( 'hostile' ), (object) array( 'hostile' => true ) ) as $hostile ) {
			$result = $service->submit( $form_id, array( $key => $hostile ), 'https://example.org/source/' );
			$this->assertWPError( $result );
			$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		}
	}

	public static function hostile_scalar_provider(): array {
		return array(
			'text'     => array( '<!-- wp:pwforms/textfield {"fieldKey":"value","label":"Value"} /-->', 'value' ),
			'integer'  => array( '<!-- wp:pwforms/textfield {"fieldKey":"value","label":"Value","inputType":"number"} /-->', 'value' ),
			'textarea' => array( '<!-- wp:pwforms/textarea {"fieldKey":"value","label":"Value"} /-->', 'value' ),
			'dropdown' => array( '<!-- wp:pwforms/dropdown {"fieldKey":"value","label":"Value","options":[{"value":"yes","label":"Yes"}]} /-->', 'value' ),
		);
	}

	public function test_min_length_blocks_short_and_allows_long_enough(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"code","label":"Code","validationRules":[{"id":"8a5da1b6-50ea-4a7d-8bc0-7ad83a5d8705","type":"required","parameters":[],"messageMode":"default","message":""},{"id":"7604fd21-2b6f-4f26-863c-eafd145f9b8f","type":"minimum_length","parameters":{"length":3},"messageMode":"default","message":""}]} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		// Two characters fail the semantic Minimum length rule.
		$fail = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'code' => 'ab' ),
			'https://example.org/source/'
		);
		$this->assertWPError( $fail );
		$this->assertArrayHasKey( 'code', $fail->get_error_data()['field_errors'] );
		$this->assertSame( array( 'This value is too short.' ), $fail->get_error_data()['field_errors']['code'] );

		// Three characters passes.
		$pass = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'code' => 'abc' ),
			'https://example.org/source/'
		);
		$this->assertIsArray( $pass );
	}

	public function test_password_uses_exact_transient_validation_without_storage(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","validationRules":[{"id":"3f417894-4360-4c66-8df9-11d07955809e","type":"required","parameters":[],"messageMode":"default","message":""},{"id":"cef6de99-eb54-4ed3-8426-973b8f67ed1e","type":"minimum_length","parameters":{"length":3},"messageMode":"default","message":""},{"id":"b76a0bd0-b422-45f7-81e6-16f7e645a874","type":"maximum_length","parameters":{"length":12},"messageMode":"default","message":""}]} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );

		$schema    = ( new Form_Schema_Parser() )->parse_form( $form_id );
		$sensitive = Sensitive_Values::from_request( array( 'password' => ' secret ' ), $schema, array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );
		$success = $service->submit(
			$form_id,
			array(),
			'https://example.org/source/',
			0,
			'',
			array(),
			$sensitive
		);

		$this->assertIsArray( $success );
		$this->assertTrue( $success['success'] );
		$this->assertArrayNotHasKey( 'password', $this->latest_submission_payload() );

		foreach ( array( 'ab', '1234567890123' ) as $invalid_value ) {
			$invalid_sensitive = Sensitive_Values::from_request( array( 'password' => $invalid_value ), $schema, array( 'password' ) );
			$this->assertInstanceOf( Sensitive_Values::class, $invalid_sensitive );
			$invalid = $service->submit(
				$form_id,
				array(),
				'https://example.org/source/',
				0,
				'',
				array(),
				$invalid_sensitive
			);

			$this->assertWPError( $invalid );
			$this->assertSame( 'pwforms_validation_failed', $invalid->get_error_code() );
			$this->assertArrayHasKey( 'password', $invalid->get_error_data()['field_errors'] );
		}
	}

	public function test_structured_text_fields_normalize_and_store_authoritative_values(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"date","label":"Date","inputType":"date","formatPattern":"DD.MM.YYYY","validationRules":[{"id":"54107bda-86dc-4a47-87e1-92cce1bd15d4","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"time","label":"Time","inputType":"time","formatPattern":"HH:MM AM/PM","validationRules":[{"id":"acfb7cf1-0d58-405e-800d-f2f17ae1360f","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"ratio","label":"Ratio","inputType":"decimal","decimalPlaces":15,"decimalSeparator":".","validationRules":[{"id":"264e49fa-8cc8-460e-83cd-533d6ccc97dd","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"amount","label":"Amount","inputType":"currency","decimalPlaces":2,"decimalSeparator":",","groupingSeparator":" ","currencySymbol":"CHF","currencyPosition":"left","validationRules":[{"id":"9f062008-434f-41e7-81a0-95ef4229efe7","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );

		$success = $service->submit(
			$form_id,
			array(
				'date'   => '29.02.2024',
				'time'   => '9:30 PM',
				'ratio'  => '90071992547409.1',
				'amount' => 'CHF 1,000.50',
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $success );
		$this->assertSame(
			array(
				'date'   => '2024-02-29',
				'time'   => '21:30',
				'ratio'  => '90071992547409.1',
				'amount' => '1000.5',
			),
			$this->latest_submission_payload()
		);

		$invalid = $service->submit(
			$form_id,
			array(
				'date'   => '123',
				'time'   => '13:00 PM',
				'ratio'  => '0.0000000000000001',
				'amount' => 'EUR 10,00',
			),
			'https://example.org/source/'
		);
		$this->assertWPError( $invalid );
		$this->assertSame( array( 'Enter a valid date.' ), $invalid->get_error_data()['field_errors']['date'] );
		$this->assertSame( array( 'Enter a valid time.' ), $invalid->get_error_data()['field_errors']['time'] );
		$this->assertSame( array( 'Enter a valid decimal value.' ), $invalid->get_error_data()['field_errors']['ratio'] );
		$this->assertSame( array( 'Enter a valid currency amount.' ), $invalid->get_error_data()['field_errors']['amount'] );
	}

	public function test_empty_optional_field_skips_non_mandatory_rules(): void {
		// Empty optional fields skip non-mandatory semantic rules.
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"nick","label":"Nickname"} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$pass = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'nick' => '' ),
			'https://example.org/source/'
		);
		$this->assertIsArray( $pass );
		$this->assertTrue( $pass['success'] );
	}

	public function test_required_choice_fields(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"}],"validationRules":[{"id":"9cffe18a-50ca-4599-81e2-b39314b631e5","type":"required","parameters":[],"messageMode":"default","message":""}]} /--><!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"Consent","value":"yes","validationRules":[{"id":"5ab36c8c-dd46-4d4c-8bf7-a0ee9d81d8e4","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$fail = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'country' => '',
				'consent' => '',
			),
			'https://example.org/source/'
		);

		$this->assertWPError( $fail );
		$errors = $fail->get_error_data()['field_errors'];
		$this->assertArrayHasKey( 'country', $errors );
		$this->assertArrayHasKey( 'consent', $errors );

		$pass = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'country' => 'ch',
				'consent' => 'yes',
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $pass );
	}

	public function test_optional_empty_field_skips_type_checks(): void {
		$form_id = $this->create_validation_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->'
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'email' => '' ),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
	}

	public function test_per_page_validator_reuses_the_same_built_in_rules(): void {
		// The per-page validator shares Submission_Service's semantic and mandatory
		// format rule core.
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","validationRules":[{"id":"6b558012-4e09-4efd-8ff2-45ef94b8c54a","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"phone","label":"Phone","inputType":"tel"} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = $this->create_validation_form( $content );

		$parser = new Form_Schema_Parser();
		$schema = $parser->parse_form( $form_id );
		$pages  = $parser->parse_pages( $form_id );
		$page   = $pages[0];

		$validator = new Field_Page_Validator(
			new Submission_Service( $parser, new Email_Service() )
		);

		// Invalid email + short phone on the page → 400 field_errors.
		$invalid = $validator->validate_page(
			array(
				'email' => 'not-an-email',
				'phone' => '12',
			),
			$schema,
			$page
		);
		$this->assertWPError( $invalid );
		$this->assertSame( 'pwforms_validation_failed', $invalid->get_error_code() );
		$this->assertSame( 400, $invalid->get_error_data()['status'] );
		$errors = $invalid->get_error_data()['field_errors'];
		$this->assertArrayHasKey( 'email', $errors );
		$this->assertArrayHasKey( 'phone', $errors );

		// Valid values on the same page pass.
		$valid = $validator->validate_page(
			array(
				'email' => 'ada@example.org',
				'phone' => '0791234567',
			),
			$schema,
			$page
		);
		$this->assertTrue( $valid );
	}

	private function create_validation_form( string $content ): int {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Validation Form',
				// Slash so block-comment JSON survives wp_insert_post's wp_unslash().
				'post_content' => wp_slash( $content ),
			)
		);

		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		return $form_id;
	}

	public function test_submit_with_derived_keys_stores_payload_labels_and_emails_label_value(): void {
		// No fieldKey attributes: keys derive from labels. Duplicate "Email"
		// labels must yield distinct keys (email, email-2) end to end, and the
		// notification email must show `Label: value` for each.
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Derived Submit Form',
				'post_content' => wp_slash(
					'<!-- wp:pwforms/textfield {"label":"Full Name"} /-->'
					. '<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->'
					. '<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->'
				),
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$captured = array();
		add_filter(
			'pwforms_email_notification',
			static function ( array $email ) use ( &$captured ): array {
				$captured = $email;

				return $email;
			}
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'full-name' => 'Ada Lovelace',
				'email'     => 'ada@example.org',
				'email-2'   => 'work@example.org',
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );

		$submissions   = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$submission_id = (int) $submissions[0];

		$this->assertSame(
			array(
				'full-name' => 'Ada Lovelace',
				'email'     => 'ada@example.org',
				'email-2'   => 'work@example.org',
			),
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$this->assertSame(
			array(
				'full-name' => 'Full Name',
				'email'     => 'Email',
				'email-2'   => 'Email',
			),
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LABELS, true )
		);

		// Human-facing output uses labels: the HTML email lists each label and
		// value; the plain-text alternative renders `Label: value`.
		$this->assertStringContainsString( 'Full Name', (string) $captured['body'] );
		$this->assertStringContainsString( 'Ada Lovelace', (string) $captured['body'] );
		$this->assertStringContainsString( "Email:\nada@example.org", (string) $captured['text'] );
		$this->assertStringContainsString( "Email:\nwork@example.org", (string) $captured['text'] );

		remove_all_filters( 'pwforms_email_notification' );
	}

	/**
	 * With no redirect URL configured, the confirmation still returns the
	 * (empty) redirect_url shape — the empty-URL fallback (reload) is handled on
	 * the frontend. There is no message mode (decision #3).
	 *
	 * @return void
	 */
	public function test_submit_returns_empty_redirect_when_no_url_configured(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Defensive Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		add_filter( 'pre_wp_mail', '__return_true' );

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'name' => 'Ada' ),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertSame( array( 'redirect_url' => '' ), $result['confirmation'] );
		$this->assertSame( '', $result['redirect_url'] );
	}

	public function test_untouched_calculated_values_are_recomputed_from_submitted_sources_in_document_order(): void {
		$form_id = $this->create_calculated_submission_form();
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'source'  => '4',
				'double'  => 'tampered client value',
				'summary' => 'tampered chained value',
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			array(
				'source'  => '4',
				'double'  => '8',
				'summary' => 'Result: 8',
			),
			$this->latest_submission_payload()
		);
	}

	public function test_visitor_edited_calculated_value_is_normalized_stored_and_drives_descendants_and_hooks(): void {
		$form_id = $this->create_calculated_submission_form();
		add_filter( 'pre_wp_mail', '__return_true' );
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'id'          => '00000000-0000-4000-8000-000000000152',
					'type'        => 'email',
					'requirement' => '=contains(%double%, "autofocus")',
					'settings'    => array( 'to' => 'editor@example.org', 'subject' => 'Touched', 'fromName' => '', 'replyToField' => '' ),
				)
			)
		);
		$visitor_value = '" autofocus onfocus=alert(1)';
		$stored_payload = null;
		$action_payload = null;
		add_action(
			'pwforms_submission_stored',
			static function ( int $submission_id, int $stored_form_id, array $payload ) use ( &$stored_payload, $form_id ): void {
				unset( $submission_id );
				self::assertSame( $form_id, $stored_form_id );
				$stored_payload = $payload;
			},
			10,
			3
		);
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $context ) use ( &$action_payload ): void {
				unset( $type, $config, $result );
				$action_payload = $context->payload;
			},
			10,
			4
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'source'  => '4',
				'double'  => $visitor_value,
				'summary' => 'tampered chained value',
			),
			'https://example.org/source/',
			0,
			'',
			array( 'double' )
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			array(
				'source'  => '4',
				'double'  => '" autofocus onfocus=alert(1)',
				'summary' => 'Result: " autofocus onfocus=alert(1)',
			),
			$this->latest_submission_payload()
		);
		$this->assertSame( $this->latest_submission_payload(), $stored_payload );
		$this->assertSame( $this->latest_submission_payload(), $action_payload );
	}

	public function test_rounded_currency_is_canonical_for_validation_storage_descendants_and_actions(): void {
		$currency = static fn( string $key, string $label, string $default_value ): array => array(
			'textfield',
			array(
				'fieldKey'          => $key,
				'label'             => $label,
				'inputType'         => 'currency',
				'defaultValue'      => $default_value,
				'decimalPlaces'     => 2,
				'decimalSeparator'  => '.',
				'groupingSeparator' => "'",
				'currencySymbol'    => 'CHF',
			),
		);

		$final = $currency( 'final_total', 'Final Total', '=round(%subtotal% - %discount% + %tax%, 2)' );

		$final[1]['validationRules'] = array(
			array(
				'id'          => '00000000-0000-4000-8000-000000000153',
				'type'        => 'custom_formula',
				'parameters'  => array(
					'formula' => '=%value% == round(%subtotal% - %discount% + %tax%, 2)',
				),
				'messageMode' => 'custom',
				'message'     => 'Total mismatch',
			),
		);

		$form_id = $this->create_formula_form(
			array(
				$currency( 'subtotal', 'Subtotal', '=round(1450 * 2, 2)' ),
				$currency( 'discount', 'Discount', '=round(%subtotal% * 0.1, 2)' ),
				$currency( 'tax', 'Tax', '=round((%subtotal% - %discount%) * 0.081, 2)' ),
				$final,
				$currency( 'dependent', 'Dependent', '=%final_total%' ),
			)
		);
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'id'          => '00000000-0000-4000-8000-000000000154',
					'type'        => 'email',
					'requirement' => '=%final_total% == 2821.41',
					'settings'    => array(
						'to'           => 'editor@example.org',
						'subject'      => 'Currency',
						'fromName'     => '',
						'replyToField' => '',
					),
				),
			)
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$action_payloads = array();
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $context ) use ( &$action_payloads ): void {
				unset( $type, $config, $result );
				$action_payloads[] = $context->payload;
			},
			10,
			4
		);

		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );

		$values = array(
			'subtotal'    => '2900',
			'discount'    => '290',
			'tax'         => '211.41',
			'final_total' => 'tampered',
			'dependent'   => 'tampered',
		);

		$untouched = $service->submit( $form_id, $values, 'https://example.org/source/' );

		$this->assertIsArray( $untouched );
		$this->assertTrue( $untouched['success'] );
		$this->assertSame( '2821.41', $this->latest_submission_payload()['final_total'] );
		$this->assertSame( '2821.41', $this->latest_submission_payload()['dependent'] );

		$values['final_total'] = "CHF 2'821.41";

		$touched = $service->submit(
			$form_id,
			$values,
			'https://example.org/source/',
			0,
			'',
			array( 'final_total' )
		);

		$this->assertIsArray( $touched );
		$this->assertTrue( $touched['success'] );
		$this->assertSame( '2821.41', $this->latest_submission_payload()['final_total'] );
		$this->assertSame( '2821.41', $this->latest_submission_payload()['dependent'] );
		$this->assertCount( 2, $action_payloads );
		$this->assertSame( '2821.41', $action_payloads[0]['final_total'] );
		$this->assertSame( '2821.41', $action_payloads[0]['dependent'] );
		$this->assertSame( '2821.41', $action_payloads[1]['final_total'] );
		$this->assertSame( '2821.41', $action_payloads[1]['dependent'] );
	}

	public function test_unknown_and_non_calculated_touched_keys_are_ignored(): void {
		$form_id = $this->create_calculated_submission_form();
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'source'  => '5',
				'double'  => 'tampered client value',
				'summary' => 'tampered chained value',
			),
			'https://example.org/source/',
			0,
			'',
			array( 'source', 'does-not-exist' )
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( '10', $this->latest_submission_payload()['double'] );
	}

	public function test_visitor_edited_calculated_value_drives_visibility_and_required_validation(): void {
		$form_id = $this->create_formula_form(
			array(
				array( 'textfield', array( 'fieldKey' => 'source', 'label' => 'Source' ) ),
				array( 'textfield', array( 'fieldKey' => 'double', 'label' => 'Double', 'defaultValue' => '=%source% + %source%' ) ),
				array(
					'textfield',
					array(
						'fieldKey'           => 'visible-required',
						'label'              => 'Visible required',
						'visibilityCondition' => '=contains(%double%, "visitor")',
						'validationRules'     => array( array( 'id' => '00000000-0000-4000-8000-000000000151', 'type' => 'required', 'parameters' => array(), 'messageMode' => 'default', 'message' => '' ) ),
					)
				),
			)
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'source' => '4', 'double' => 'visitor override' ),
			'https://example.org/source/',
			0,
			'',
			array( 'double' )
		);

		$this->assertWPError( $result );
		$this->assertArrayHasKey( 'visible-required', $result->get_error_data()['field_errors'] );
	}

	public function test_required_validation_runs_after_calculated_value_resolution(): void {
		$form_id = $this->create_formula_form(
			array(
				array(
					'textfield',
					array(
						'fieldKey' => 'source',
						'label'    => 'Source',
					),
				),
				array(
					'textfield',
					array(
						'fieldKey'     => 'required-result',
						'label'        => 'Required Result',
						'defaultValue' => '=%source%',
						'validationRules' => array(
							array( 'id' => '00000000-0000-4000-8000-000000000101', 'type' => 'required', 'parameters' => array(), 'messageMode' => 'default', 'message' => '' ),
						),
					),
				),
			)
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'source'          => '',
				'required-result' => 'tampered non-empty value',
			),
			'https://example.org/source/'
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertArrayHasKey( 'required-result', $result->get_error_data()['field_errors'] );
	}

	public function test_transitive_calculated_values_drive_authoritative_validation_dependencies(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local committed test fixture.
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__ ) . '/fixtures/calculated-validation-dependencies.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$fields = array();
		foreach ( $fixture['fields'] as $field ) {
			$attributes = array(
				'fieldKey'     => $field['key'],
				'label'        => $field['label'],
				'defaultValue' => $field['authoredDefault'],
			);
			if ( is_array( $field['validation'] ) ) {
				$attributes['validationRules'] = array(
					array(
						'id'           => '00000000-0000-4000-8000-' . str_pad( (string) ( count( $fields ) + 1 ), 12, '0', STR_PAD_LEFT ),
						'type'         => 'equals_field',
						'parameters'   => array(
							'fieldKey'        => $field['validation']['fieldKey'],
							'caseInsensitive' => false,
						),
						'messageMode' => 'custom',
						'message'     => $field['validation']['message'],
					),
				);
			}
			$fields[] = array( 'textfield', $attributes );
		}

		$form_id = $this->create_formula_form( $fields );
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
		$failed  = $service->submit(
			$form_id,
			$fixture['initialValues'],
			'https://example.org/source/'
		);

		$this->assertWPError( $failed );
		$this->assertSame( 'pwforms_validation_failed', $failed->get_error_code() );
		$this->assertArrayHasKey( 'confirm-derived', $failed->get_error_data()['field_errors'] );
		$this->assertArrayHasKey( 'confirm-transitive', $failed->get_error_data()['field_errors'] );

		add_filter( 'pre_wp_mail', '__return_true' );
		$accepted_values = array_merge(
			$fixture['initialValues'],
			array(
				'source'     => $fixture['changedSource'],
				'derived'    => 'tampered',
				'transitive' => 'tampered',
				'dormant'    => $fixture['changedSource'],
			)
		);
		$accepted = $service->submit(
			$form_id,
			$accepted_values,
			'https://example.org/source/'
		);

		$this->assertIsArray( $accepted );
		$this->assertTrue( $accepted['success'] );
		$this->assertSame( $fixture['changedSource'], $this->latest_submission_payload()['derived'] );
		$this->assertSame( $fixture['changedSource'], $this->latest_submission_payload()['transitive'] );
	}

	public function test_formula_generated_injection_text_is_stored_only_as_inert_normalized_data(): void {
		$form_id = $this->create_formula_form(
			array(
				array(
					'textfield',
					array(
						'fieldKey'     => 'inert',
						'label'        => 'Inert',
						'defaultValue' => "='\" onfocus=\"alert(1)'",
					),
				),
			)
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'inert' => 'tampered client value' ),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( '" onfocus="alert(1)', $this->latest_submission_payload()['inert'] );
	}

	public function test_invalid_formula_source_remains_authoritative_when_untouched(): void {
		$form_id = $this->create_formula_form(
			array(
				array(
					'textfield',
					array(
						'fieldKey'     => 'invalid-calculation',
						'label'        => 'Invalid Calculation',
						'defaultValue' => '=' . str_repeat( '1', 20001 ),
							'validationRules' => array(
								array( 'id' => '00000000-0000-4000-8000-000000000102', 'type' => 'required', 'parameters' => array(), 'messageMode' => 'default', 'message' => '' ),
							),
					),
				),
			)
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'invalid-calculation' => 'tampered non-empty value' ),
			'https://example.org/source/'
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertArrayHasKey( 'invalid-calculation', $result->get_error_data()['field_errors'] );

		add_filter( 'pre_wp_mail', '__return_true' );
		$touched = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'invalid-calculation' => 'explicit visitor override' ),
			'https://example.org/source/',
			0,
			'',
			array( 'invalid-calculation' )
		);

		$this->assertIsArray( $touched );
		$this->assertTrue( $touched['success'] );
		$this->assertSame( 'explicit visitor override', $this->latest_submission_payload()['invalid-calculation'] );
	}

	public function test_invalid_non_formula_literal_does_not_become_calculated(): void {
		$form_id = $this->create_formula_form(
			array(
				array(
					'textfield',
					array(
						'fieldKey'     => 'literal',
						'label'        => 'Literal',
						'defaultValue' => str_repeat( 'x', 20001 ),
					),
				),
			)
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'literal' => 'ordinary visitor value' ),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'ordinary visitor value', $this->latest_submission_payload()['literal'] );
	}

	public function test_static_reference_failures_stay_empty_during_submission_even_in_lazy_branches(): void {
		$form_id = $this->create_formula_form(
			array(
				array(
					'textfield',
					array(
						'fieldKey'     => 'unknown-selected',
						'defaultValue' => '=if(true, %missing%, 7)',
					),
				),
				array(
					'textfield',
					array(
						'fieldKey'     => 'unknown-unselected',
						'defaultValue' => '=if(true, 7, %missing%)',
					),
				),
				array(
					'textfield',
					array(
						'fieldKey'     => 'self-unselected',
						'defaultValue' => '=if(true, 8, %self-unselected%)',
					),
				),
				array(
					'textfield',
					array(
						'fieldKey'     => 'forward-unselected',
						'defaultValue' => '=if(true, 9, %later%)',
					),
				),
				array(
					'textfield',
					array(
						'fieldKey'     => 'lazy-runtime',
						'defaultValue' => '=if(true, 7, 1 / 0)',
					),
				),
				array(
					'textfield',
					array(
						'fieldKey'     => 'later',
						'defaultValue' => '10',
					),
				),
			)
		);
		add_filter( 'pre_wp_mail', '__return_true' );
		$submitted = array_fill_keys(
			array( 'unknown-selected', 'unknown-unselected', 'self-unselected', 'forward-unselected', 'lazy-runtime', 'later' ),
			'tampered'
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			$submitted,
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$payload = $this->latest_submission_payload();
		foreach ( array( 'unknown-selected', 'unknown-unselected', 'self-unselected', 'forward-unselected' ) as $key ) {
			$this->assertSame( '', $payload[ $key ] );
		}
		$this->assertSame( '7', $payload['lazy-runtime'] );
	}

	public function test_hidden_values_are_discarded_hidden_required_is_ignored_and_formulas_see_empty(): void {
		$form_id = $this->create_formula_form(
			array(
				array( 'textfield', array( 'fieldKey' => 'gate', 'label' => 'Gate' ) ),
				array(
					'textfield',
					array(
						'fieldKey'           => 'secret',
						'label'              => 'Secret',
							'validationRules'    => array(
								array( 'id' => '00000000-0000-4000-8000-000000000103', 'type' => 'required', 'parameters' => array(), 'messageMode' => 'default', 'message' => '' ),
							),
						'visibilityCondition' => '=%gate% == "yes"',
					)
				),
				array(
					'textfield',
					array(
						'fieldKey'     => 'summary',
						'label'        => 'Summary',
						'defaultValue' => 'Value: (=%secret%)',
					)
				),
			)
		);
		add_filter( 'pre_wp_mail', '__return_true' );
		$stored = array();
		add_action(
			'pwforms_submission_stored',
			static function ( int $_submission_id, int $_form_id, array $payload ) use ( &$stored ): void {
				$stored = $payload;
			},
			10,
			3
		);

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array( 'gate' => 'no', 'secret' => 'tampered', 'summary' => 'tampered' ),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( array( 'gate' => 'no', 'summary' => 'Value:' ), $stored );
		$this->assertSame( $stored, $this->latest_submission_payload() );
	}

	public function test_page_validator_ignores_known_hidden_values_but_rejects_out_of_page_values(): void {
		$submission = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
		$validator  = new Field_Page_Validator( $submission );
		$schema     = array(
			'visible' => array( 'key' => 'visible', 'type' => 'textfield', 'compiledValidationRules' => array() ),
			'hidden'  => array( 'key' => 'hidden', 'type' => 'textfield', 'compiledValidationRules' => array() ),
			'other'   => array( 'key' => 'other', 'type' => 'textfield' ),
		);
		$page       = array( 'field_keys' => array( 'visible', 'hidden' ) );

		$this->assertTrue( $validator->validate_page( array( 'visible' => 'ok', 'hidden' => '' ), $schema, $page, array( 'visible' ) ) );
		$unknown = $validator->validate_page( array( 'visible' => 'ok', 'other' => 'forged' ), $schema, $page, array( 'visible' ) );
		$this->assertWPError( $unknown );
		$this->assertSame( 'pwforms_unknown_fields', $unknown->get_error_code() );
	}

	public function test_omitted_default_checked_boxes_remain_unchecked_for_visibility_and_payload(): void {
		$form_id = $this->create_formula_form(
			array(
				array(
					'single-checkbox',
					array(
						'fieldKey'      => 'consent',
						'label'         => 'Consent',
						'value'         => 'yes',
						'defaultChecked' => true,
					)
				),
				array(
					'textfield',
					array(
						'fieldKey'           => 'single-dependent',
						'label'              => 'Single dependent',
						'visibilityCondition' => '=%consent% == "yes"',
					)
				),
				array(
					'multiple-checkboxes',
					array(
						'fieldKey' => 'topics',
						'label'    => 'Topics',
						'options'  => array(
							array( 'label' => 'Events', 'value' => 'events', 'defaultChecked' => true ),
						),
					)
				),
				array(
					'textfield',
					array(
						'fieldKey'           => 'multiple-dependent',
						'label'              => 'Multiple dependent',
						'visibilityCondition' => '=contains(%topics%, "events")',
					)
				),
			)
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'single-dependent'   => 'tampered',
				'multiple-dependent' => 'tampered',
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			array(
				'consent' => '',
				'topics'  => array(),
			),
			$this->latest_submission_payload()
		);
	}

	public function test_anonymous_submission_with_quotes_and_query_url_matches_summary_contract(): void {
		wp_set_current_user( 0 );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );

		$form_id = $this->create_formula_form(
			array(
				array(
					'textarea',
					array(
						'fieldKey' => 'notes',
						'label'    => 'Notes',
					),
				),
			)
		);
		$host_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Quote & "Order" Page',
				'post_content' => '<!-- wp:pwforms/form {"formId":' . $form_id . ',"embedId":"11111111-1111-4111-8111-111111111111"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		add_filter( 'pre_wp_mail', '__return_true' );
		$query_url_filter = static fn( string $url, int $post_id ): string => $post_id === $host_id
			? 'https://example.org/order/?plan=pro&ref=home'
			: $url;
		add_filter( 'page_link', $query_url_filter, 10, 2 );

		try {
			$notes  = "O'Brien \"Pro\" & Team 100%\r\nLine 2";
			$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
				$form_id,
				array( 'notes' => $notes ),
				'https://example.org/ignored/',
				$host_id,
				'11111111-1111-4111-8111-111111111111'
			);

			$this->assertIsArray( $result );
			$this->assertTrue( $result['success'] );
			$this->assertSame(
				array( 'notes' => $notes ),
				$this->latest_submission_payload()
			);

			$summary = Submission_Summary::build(
				array( 'notes' => "O'Brien \"Pro\" & Team 100%\r\nLine 2" ),
				array( 'notes' => 'Notes' ),
				new Submission_Details( 'https://example.org/order/?plan=pro&ref=home', '2026-12-05 10:00:00', 'Quote & "Order" Page' )
			);
			$this->assertSame(
				$summary,
				wp_unslash( wp_filter_post_kses( wp_slash( $summary ) ) )
			);
		} finally {
			remove_filter( 'page_link', $query_url_filter, 10 );
		}
	}

	private function create_calculated_submission_form(): int {
		return $this->create_formula_form(
			array(
				array(
					'textfield',
					array(
						'fieldKey' => 'source',
						'label'    => 'Source',
					),
				),
				array(
					'textfield',
					array(
						'fieldKey'     => 'double',
						'label'        => 'Double',
						'defaultValue' => '=%source% + %source%',
					),
				),
				array(
					'textfield',
					array(
						'fieldKey'     => 'summary',
						'label'        => 'Summary',
						'defaultValue' => 'Result: (=%double%)',
					),
				),
			)
		);
	}

	/**
	 * @param array<int, array{0: string, 1: array<string, mixed>}> $fields Fields.
	 */
	private function create_formula_form( array $fields ): int {
		$content = '';
		foreach ( $fields as $field ) {
			$content .= '<!-- wp:pwforms/' . $field[0] . ' ' . wp_json_encode( $field[1] ) . ' /-->';
		}

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Calculated Submission Form',
				'post_content' => wp_slash( $content ),
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		return $form_id;
	}

	/** @return array<string, mixed> */
	private function latest_submission_payload(): array {
		$submissions = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'fields'         => 'ids',
			)
		);

		$this->assertNotEmpty( $submissions );
		$payload = get_post_meta( (int) $submissions[0], Meta_Keys::SUBMISSION_PAYLOAD, true );

		return is_array( $payload ) ? $payload : array();
	}
}
