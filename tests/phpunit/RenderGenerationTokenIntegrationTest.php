<?php
/**
 * Public render-generation binding regressions.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Plugin;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\REST\Submission_Controller;
use PressWOW\Forms\Services\Submission_Service;

/** @covers \PressWOW\Forms\Services\Render_Generation_Token */
final class RenderGenerationTokenIntegrationTest extends WP_UnitTestCase {
	private Render_Generation_Token $tokens;
	private Form_Renderer $renderer;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->tokens   = Plugin::instance()->get_service( 'render_generation' );
		$this->renderer = Plugin::instance()->get_service( 'form_renderer' );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'pwforms_submission_stored' );
		remove_all_actions( 'pwforms_action_run' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_renderer_emits_a_valid_tamper_evident_token_but_preview_does_not(): void {
		$form_id = $this->create_form( false );
		$html    = $this->renderer->render( $form_id );
		$token   = $this->token_from( $html );

		$this->assertNotSame( '', $token );
		$this->assertNotWPError( $this->tokens->verify( $token, $form_id ) );
		$this->assertStringNotContainsString( 'data-pwforms-generation-token', $this->renderer->render( $form_id, true ) );
		$this->assertWPError( $this->tokens->verify( substr_replace( $token, 'x', -1 ), $form_id ) );
	}

	public function test_public_markup_and_signature_share_one_provider_content_read(): void {
		$form_id   = $this->create_form( false );
		$content_a = '<!-- wp:pwforms/textfield {"fieldKey":"alpha","label":"Alpha"} /-->';
		$content_b = '<!-- wp:pwforms/textfield {"fieldKey":"beta","label":"Beta"} /-->';
		$provider  = new class( array( $content_a, $content_b ) ) implements Multilingual_Provider {
			public int $reads = 0;
			/** @param list<string> $contents */
			public function __construct( private array $contents ) {}
			public function register_hooks(): void {}
			public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int {
				unset( $context_post_id );
				return $form_id;
			}
			public function get_form_translation_ids( int $form_id ): array {
				unset( $form_id );
				return array();
			}
			public function get_form_content( int $form_id ): string {
				unset( $form_id );
				$content = $this->contents[ $this->reads ] ?? end( $this->contents );
				++$this->reads;
				return (string) $content;
			}
			public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array {
				unset( $context_post_id );
				return $query_args;
			}
		};
		$parser    = new Form_Schema_Parser( multilingual: $provider );
		$tokens    = new Render_Generation_Token( new Response_Schema_Snapshot( $parser ), new Embed_Settings_Resolver() );
		$renderer  = new Form_Renderer( $parser, render_generation: $tokens );

		$html = $renderer->render( $form_id );
		$this->assertSame( 1, $provider->reads );
		$this->assertStringContainsString( 'Alpha', $html );
		$this->assertStringNotContainsString( 'Beta', $html );
		$this->assertNotSame( '', $this->token_from( $html ) );
	}

	public function test_unprovable_public_generations_render_only_an_accessible_unavailable_status(): void {
		$too_large = '';
		for ( $index = 0; $index <= Response_Schema_Snapshot::MAX_FIELDS; ++$index ) {
			$too_large .= '<!-- wp:pwforms/textfield {"fieldKey":"field-' . $index . '","label":"Field ' . $index . '"} /-->';
		}
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $too_large,
			)
		);
		$this->assert_unavailable_markup( $this->renderer->render( $form_id ) );

		$form_id  = $this->create_form( false );
		$embed_id = '93000000-0000-4000-8000-000000000001';
		$embed    = '<!-- wp:pwforms/form {"formId":' . $form_id . ',"embedId":"' . $embed_id . '"} /-->';
		$host_id  = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $embed . $embed,
			)
		);
		$this->assert_unavailable_markup( $this->renderer->render( $form_id, false, false, $host_id, $embed_id ) );
	}

	public function test_verified_request_uses_one_placement_snapshot_and_frozen_sensitive_visibility(): void {
		$form_id         = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","visibilityCondition":"=true"} /-->',
			)
		);
		$placement_reads = 0;
		$embeds          = new Embed_Settings_Resolver(
			snapshot_observer: static function () use ( &$placement_reads ): void {
				++$placement_reads;
			}
		);
		$parser          = new Form_Schema_Parser();
		$tokens          = new Render_Generation_Token(
			new Response_Schema_Snapshot( $parser ),
			$embeds,
			verified_observer: static function () use ( $form_id ): void {
				wp_update_post(
					array(
						'ID'           => $form_id,
						'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","visibilityCondition":"=false"} /-->',
					)
				);
			}
		);
		$token           = $tokens->issue( $form_id );
		$placement_reads = 0;
		$submission      = Plugin::instance()->get_service( 'submission' );
		$this->assertInstanceOf( Submission_Service::class, $submission );
		$controller = new Submission_Controller(
			$submission,
			$tokens
		);
		$request    = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $token,
				'values'           => array(),
				'sensitive_values' => array( 'password' => 'exact-secret' ),
			)
		);

		$response = $controller->create_submission( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 1, $placement_reads );
	}

	public function test_embed_override_action_redirect_and_label_changes_invalidate_token(): void {
		$form_id  = $this->create_form( false );
		$embed_id = '94000000-0000-4000-8000-000000000001';
		$host_id  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$variants = array(
			'redirect' => array(
				'overrideRedirect' => true,
				'redirectUrl'      => 'https://example.org/one',
			),
			'label'    => array(
				'overrideLabelPosition' => true,
				'labelPosition'         => 'top',
			),
			'actions'  => array(
				'overrideActions' => true,
				'actions'         => array(
					array(
						'id'       => '94000000-0000-4000-8000-000000000010',
						'type'     => 'email',
						'settings' => array( 'recipient' => 'one@example.org' ),
					),
				),
			),
		);
		foreach ( $variants as $name => $attrs ) {
			$before = array_merge(
				array(
					'formId'  => $form_id,
					'embedId' => $embed_id,
				),
				$attrs
			);
			$this->set_embed_content( $host_id, $before );
			$token = $this->tokens->issue( $form_id, $host_id, $embed_id );
			$this->assertNotSame( '', $token, $name );

			$after = $before;
			if ( 'redirect' === $name ) {
				$after['redirectUrl'] = 'https://example.org/two';
			} elseif ( 'label' === $name ) {
				$after['labelPosition'] = 'inside';
			} else {
				$after['actions'][0]['settings']['recipient'] = 'two@example.org';
			}
			$this->set_embed_content( $host_id, $after );
			$this->assertWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ), $name );
		}
	}

	/** @dataProvider stale_generation_provider */
	public function test_same_identity_label_rule_and_type_changes_reject_the_rendered_generation( string $replacement ): void {
		$form_id = $this->create_form( false );
		$token   = $this->token_from( $this->renderer->render( $form_id ) );

		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => $replacement,
			)
		);

		$error = $this->tokens->verify( $token, $form_id );
		$this->assertWPError( $error );
		$this->assertSame( 'pwforms_render_generation_conflict', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
	}

	/** @return array<string, array{string}> */
	public function stale_generation_provider(): array {
		return array(
			'label' => array( '<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Current Contact"} /-->' ),
			'rule'  => array( '<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Contact","validationRules":[{"id":"10000000-0000-4000-8000-000000000001","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->' ),
			'type'  => array( '<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Contact","inputType":"email"} /-->' ),
		);
	}

	public function test_direct_submission_requires_current_token_before_storage_hooks_or_actions(): void {
		$form_id = $this->create_form( false );
		$token   = $this->token_from( $this->renderer->render( $form_id ) );
		$stored  = 0;
		$actions = 0;
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);
		add_action(
			'pwforms_action_run',
			static function () use ( &$actions ): void {
				++$actions;
			}
		);

		foreach ( array( '', $token . 'x' ) as $invalid ) {
			$response = $this->direct_request( $form_id, $invalid, 'Ada' );
			$this->assertSame( 409, $response->get_status() );
			$this->assertSame( 'pwforms_render_generation_conflict', $response->get_data()['code'] );
		}

		$this->assertSame( 0, $this->submission_count() );
		$this->assertSame( 0, $stored );
		$this->assertSame( 0, $actions );
		$this->assertSame( 200, $this->direct_request( $form_id, $token, 'Ada' )->get_status() );
		$this->assertSame( 1, $this->submission_count() );
		$this->assertSame( 1, $stored );
	}

	public function test_rejected_generation_tokens_consume_no_anonymous_rate_slots(): void {
		$form_id = $this->create_form( false );
		$token   = $this->token_from( $this->renderer->render( $form_id ) );
		$before  = $this->client_id_state();
		wp_set_current_user( 0 );

		$this->assertSame( 409, $this->direct_request( $form_id, '', 'missing' )->get_status() );
		$this->assertSame( 409, $this->direct_request( $form_id, $token . 'x', 'tampered' )->get_status() );
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Changed"} /-->',
			)
		);
		$this->assertSame( 409, $this->response_request( $form_id, $token )->get_status() );
		$this->assertSame( $before, $this->client_id_state() );
	}

	public function test_response_creation_rejects_stale_token_without_a_draft_then_reload_succeeds(): void {
		$form_id = $this->create_form( true );
		$stale   = $this->token_from( $this->renderer->render( $form_id ) );
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => $this->multi_page_content( 'email' ),
			)
		);

		$this->assertSame( 409, $this->response_request( $form_id, $stale )->get_status() );
		$this->assertSame( 0, $this->draft_count() );

		$fresh    = $this->token_from( $this->renderer->render( $form_id ) );
		$accepted = $this->response_request( $form_id, $fresh );
		$this->assertSame( 201, $accepted->get_status(), wp_json_encode( $accepted->get_data() ) );
		$this->assertSame( 1, $this->draft_count() );
	}

	public function test_token_is_bound_to_exact_form_host_and_embed_and_replays_while_current(): void {
		$form_id  = $this->create_form( false );
		$embed_id = '90000000-0000-4000-8000-000000000001';
		$host_id  = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/form {"formId":' . $form_id . ',"embedId":"' . $embed_id . '"} /-->',
			)
		);
		$token    = $this->tokens->issue( $form_id, $host_id, $embed_id );

		$this->assertNotSame( '', $token );
		$this->assertNotWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ) );
		$this->assertNotWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ) );
		$this->assertWPError( $this->tokens->verify( $token, $form_id, $host_id, '90000000-0000-4000-8000-000000000002' ) );
		$this->assertWPError( $this->tokens->verify( $token, $form_id, 0, '' ) );
	}

	public function test_public_fragments_require_explicit_opt_in_and_keep_exact_generation_binding(): void {
		register_post_type( 'forms_test_fragment', array( 'public' => false ) );
		$form_id  = $this->create_form( false );
		$embed_id = '95000000-0000-4000-8000-000000000001';
		$host_id  = self::factory()->post->create(
			array(
				'post_type'   => 'forms_test_fragment',
				'post_status' => 'publish',
				'post_title'  => 'Public fragment',
			)
		);
		$this->set_embed_content(
			$host_id,
			array(
				'formId'                => $form_id,
				'embedId'               => $embed_id,
				'overrideLabelPosition' => true,
				'labelPosition'         => 'inside',
			)
		);
		$allow_fragment = static function ( bool $is_public, WP_Post $host ): bool {
			return $is_public || 'forms_test_fragment' === $host->post_type;
		};
		try {
			$this->assert_unavailable_markup( $this->renderer->render( $form_id, false, false, $host_id, $embed_id ) );
			add_filter( 'pwforms_embed_source_is_public', $allow_fragment, 10, 2 );
			wp_set_current_user( 0 );
			$token = $this->token_from( $this->renderer->render( $form_id, false, false, $host_id, $embed_id ) );
			$this->assertNotSame( '', $token );
			$verified = $this->tokens->verify( $token, $form_id, $host_id, $embed_id, 'https://example.org/landing/' );
			$this->assertNotWPError( $verified );
			$this->assertSame( $host_id, $verified->placement->provenance->source_id );
			$this->assertSame( '', $verified->placement->provenance->page_url );
			$this->assertSame( 'Public fragment', $verified->placement->provenance->page_title );
			$this->assertSame( 'inside', $verified->placement->effective_settings['label_position'] );
			$this->assertWPError( $this->tokens->capture( $form_id, $host_id, '95000000-0000-4000-8000-000000000002' ) );
			$this->assertWPError( $this->tokens->capture( $this->create_form( false ), $host_id, $embed_id ) );

			foreach ( array( 'draft', 'private', 'trash' ) as $status ) {
				wp_update_post( array( 'ID' => $host_id, 'post_status' => $status ) );
				$this->assertWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ), $status );
			}
			wp_update_post( array( 'ID' => $host_id, 'post_status' => 'publish', 'post_password' => 'protected' ) );
			$this->assertWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ) );
			wp_update_post( array( 'ID' => $host_id, 'post_password' => '' ) );
			$this->assertNotWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ) );
			remove_filter( 'pwforms_embed_source_is_public', $allow_fragment, 10 );
			$this->assertWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ) );
		} finally {
			remove_filter( 'pwforms_embed_source_is_public', $allow_fragment, 10 );
			unregister_post_type( 'forms_test_fragment' );
		}
	}

	public function test_rendered_host_and_locale_claims_in_token_are_tamper_evident(): void {
		$form_id = $this->create_form( false );
		$host_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Rendered Locale Host',
				'post_content' => '<p>No saved form block.</p>',
			)
		);
		$secret  = static fn(): string => 'unit-test-secret';
		$tokens  = new Render_Generation_Token(
			new Response_Schema_Snapshot( new Form_Schema_Parser() ),
			new Embed_Settings_Resolver(),
			$secret
		);

		$render_locale = static fn(): string => 'de_DE';
		add_filter( 'locale', $render_locale );
		try {
			$token = $tokens->issue( $form_id, $host_id, '', true );
		} finally {
			remove_filter( 'locale', $render_locale );
		}

		$this->assertNotSame( '', $token );
		$verified = $tokens->verify( $token, $form_id, $host_id, '' );
		$this->assertNotWPError( $verified );
		$this->assertTrue( $verified->placement->rendered_host );
		$this->assertSame( 'de_DE', $verified->locale );

		// Valid tokens are rejected if an invalid locale or invalid rendered_host type is signed directly.
		$forged_locale_payload = wp_json_encode(
			array(
				'v'             => 1,
				'form_id'       => $form_id,
				'source_id'     => $host_id,
				'embed_id'      => '',
				'schema'        => $verified->snapshot['digest'],
				'placement'     => hash( 'sha256', serialize( $verified->placement->effective_settings ) ),
				'rendered_host' => true,
				'locale'        => 'not/valid',
			),
			JSON_UNESCAPED_SLASHES
		);
		$encoded_payload       = rtrim( strtr( base64_encode( (string) $forged_locale_payload ), '+/', '-_' ), '=' );
		$bad_locale_token      = $encoded_payload . '.' . rtrim( strtr( base64_encode( hash_hmac( 'sha256', $encoded_payload, 'unit-test-secret', true ) ), '+/', '-_' ), '=' );

		$this->assertWPError( $tokens->verify( $bad_locale_token, $form_id, $host_id, '' ) );
	}

	private function create_form( bool $multiple_pages ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Render generation form',
				'post_content' => $multiple_pages
					? $this->multi_page_content( 'text' )
					: '<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Contact"} /-->',
			)
		);
	}

	private function multi_page_content( string $input_type ): string {
		return '<!-- wp:pwforms/page {"pageKey":"one"} --><!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Contact","inputType":"' . $input_type . '"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageKey":"two"} --><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /--><!-- /wp:pwforms/page -->';
	}

	private function token_from( string $html ): string {
		return 1 === preg_match( '/data-pwforms-generation-token="([^"]+)"/', $html, $matches )
			? html_entity_decode( $matches[1], ENT_QUOTES )
			: '';
	}

	private function assert_unavailable_markup( string $html ): void {
		$this->assertStringContainsString( 'data-pwforms-form-unavailable', $html );
		$this->assertStringContainsString( 'role="alert"', $html );
		$this->assertStringContainsString( 'Reload the page', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( '<input', $html );
		$this->assertStringNotContainsString( '<button', $html );
		$this->assertStringNotContainsString( 'data-pwforms-generation-token', $html );
	}

	/** @param array<string, mixed> $attrs */
	private function set_embed_content( int $host_id, array $attrs ): void {
		wp_update_post(
			array(
				'ID'           => $host_id,
				'post_content' => '<!-- wp:pwforms/form ' . wp_json_encode( $attrs ) . ' /-->',
			)
		);
	}

	/** @return array<int, string> */
	private function client_id_state(): array {
		global $wpdb;
		$state = array();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id ASC",
				Meta_Keys::SUBMISSION_CLIENT_ID
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$state[ (int) $row['post_id'] ] = (string) $row['meta_value'];
		}
		return $state;
	}

	private function direct_request( int $form_id, string $token, string $value ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $token,
				'values'           => array( 'contact' => $value ),
			)
		);
		return rest_do_request( $request );
	}

	private function response_request( int $form_id, string $token ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $token,
			)
		);
		return rest_do_request( $request );
	}

	private function submission_count(): int {
		return (int) wp_count_posts( Submission_Post_Type::POST_TYPE )->publish;
	}

	private function draft_count(): int {
		return (int) wp_count_posts( Submission_Post_Type::POST_TYPE )->draft;
	}
}
