<?php
/**
 * Public render-generation binding regressions.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\REST\Submission_Controller;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Submission_Service;

/** @covers \PressWOW\Forms\Services\Render_Generation_Token */
final class RenderGenerationTokenIntegrationTest extends Integration_Test_Case {

	private Render_Generation_Token $tokens;
	private Form_Renderer $renderer;

	public function set_up(): void {
		parent::set_up();
		$this->as_user( $this->create_user_with_role( 'administrator' ) );
		$this->tokens   = Plugin::instance()->get_service( 'render_generation' );
		$this->renderer = Plugin::instance()->get_service( 'form_renderer' );
		$this->capture_wp_mail();
	}

	public function test_renderer_emits_valid_tamper_evident_token_and_omits_it_in_preview(): void {
		$form_id = $this->make_form( false );
		$token   = $this->token_from( $this->renderer->render( $form_id ) );

		$this->assertNotSame( '', $token );
		$this->assertNotWPError( $this->tokens->verify( $token, $form_id ) );
		$this->assertStringNotContainsString( 'data-pwforms-generation-token', $this->renderer->render( $form_id, true ) );
		$this->assertWPError( $this->tokens->verify( substr_replace( $token, 'x', -1 ), $form_id ) );
	}

	public function test_public_markup_and_signature_share_one_provider_content_read(): void {
		$form_id  = $this->make_form( false );
		$provider = new class(
			array(
				'<!-- wp:pwforms/textfield {"fieldKey":"alpha","label":"Alpha"} /-->',
				'<!-- wp:pwforms/textfield {"fieldKey":"beta","label":"Beta"} /-->',
			)
		) implements Multilingual_Provider {
			public int $reads = 0;
			/** @param list<string> $contents */
			public function __construct( private array $contents ) {}
			public function register_hooks(): void {}
			public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int {
				return $form_id;
			}
			public function get_form_translation_ids( int $form_id ): array {
				return array();
			}
			public function get_form_content( int $form_id ): string {
				return (string) ( $this->contents[ $this->reads++ ] ?? end( $this->contents ) );
			}
			public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array {
				return $query_args;
			}
		};
		$parser   = new Form_Schema_Parser( multilingual: $provider );
		$tokens   = new Render_Generation_Token( new Response_Schema_Snapshot( $parser ), new Embed_Settings_Resolver() );
		$html     = ( new Form_Renderer( $parser, render_generation: $tokens ) )->render( $form_id );

		$this->assertSame( 1, $provider->reads );
		$this->assertStringContainsString( 'Alpha', $html );
		$this->assertStringNotContainsString( 'Beta', $html );
		$this->assertNotSame( '', $this->token_from( $html ) );
	}

	public function test_unprovable_public_generations_render_accessible_unavailable_status(): void {
		$too_large = '';
		for ( $i = 0; $i <= Response_Schema_Snapshot::MAX_FIELDS; ++$i ) {
			$too_large .= '<!-- wp:pwforms/textfield {"fieldKey":"field-' . $i . '","label":"Field ' . $i . '"} /-->';
		}
		$this->assert_unavailable_markup( $this->renderer->render( $this->create_form( $too_large ) ) );

		$form_id  = $this->make_form( false );
		$embed_id = '93000000-0000-4000-8000-000000000001';
		$embed    = '<!-- wp:pwforms/form {"formId":' . $form_id . ',"embedId":"' . $embed_id . '"} /-->';
		$host_id  = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => $embed . $embed ) );
		$this->assert_unavailable_markup( $this->renderer->render( $form_id, false, false, $host_id, $embed_id ) );
	}

	public function test_verified_request_uses_one_placement_snapshot_and_frozen_sensitive_visibility(): void {
		$form_id         = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","visibilityCondition":"=true"} /-->' );
		$placement_reads = 0;
		$embeds          = new Embed_Settings_Resolver( snapshot_observer: static function () use ( &$placement_reads ): void { ++$placement_reads; } );
		$tokens          = new Render_Generation_Token(
			new Response_Schema_Snapshot( new Form_Schema_Parser() ),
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
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $token,
				'values'           => array(),
				'sensitive_values' => array( 'password' => 'exact-secret' ),
			)
		);

		$response = ( new Submission_Controller( $submission, $tokens ) )->create_submission( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $placement_reads );
	}

	/** @dataProvider embed_override_mutation_provider */
	public function test_embed_override_changes_invalidate_token( array $before_attrs, array $after_attrs ): void {
		$form_id  = $this->make_form( false );
		$embed_id = '94000000-0000-4000-8000-000000000001';
		$base     = array( 'formId' => $form_id, 'embedId' => $embed_id );
		$host_id  = $this->create_landing_page( $form_id, array_merge( $base, $before_attrs ) );

		$token = $this->tokens->issue( $form_id, $host_id, $embed_id );
		$this->assertNotSame( '', $token );

		wp_update_post( array( 'ID' => $host_id, 'post_content' => '<!-- wp:pwforms/form ' . wp_json_encode( array_merge( $base, $after_attrs ) ) . ' /-->' ) );
		$this->assertWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ) );
	}

	/** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
	public static function embed_override_mutation_provider(): array {
		return array(
			'redirect' => array(
				array( 'overrideRedirect' => true, 'redirectUrl' => 'https://example.org/one' ),
				array( 'overrideRedirect' => true, 'redirectUrl' => 'https://example.org/two' ),
			),
			'label'    => array(
				array( 'overrideLabelPosition' => true, 'labelPosition' => 'top' ),
				array( 'overrideLabelPosition' => true, 'labelPosition' => 'inside' ),
			),
			'actions'  => array(
				array( 'overrideActions' => true, 'actions' => array( array( 'id' => '94000000-0000-4000-8000-000000000010', 'type' => 'email', 'settings' => array( 'to' => 'one@example.org' ) ) ) ),
				array( 'overrideActions' => true, 'actions' => array( array( 'id' => '94000000-0000-4000-8000-000000000010', 'type' => 'email', 'settings' => array( 'to' => 'two@example.org' ) ) ) ),
			),
		);
	}

	/** @dataProvider stale_generation_provider */
	public function test_same_identity_schema_changes_reject_rendered_generation( string $replacement ): void {
		$form_id = $this->make_form( false );
		$token   = $this->token_from( $this->renderer->render( $form_id ) );
		wp_update_post( array( 'ID' => $form_id, 'post_content' => $replacement ) );

		$error = $this->tokens->verify( $token, $form_id );
		$this->assertWPError( $error );
		$this->assertSame( 'pwforms_render_generation_conflict', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
	}

	/** @return array<string, array{string}> */
	public static function stale_generation_provider(): array {
		return array(
			'label' => array( '<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Current Contact"} /-->' ),
			'rule'  => array( '<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Contact","validationRules":[{"id":"10000000-0000-4000-8000-000000000001","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->' ),
			'type'  => array( '<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Contact","inputType":"email"} /-->' ),
		);
	}

	public function test_direct_and_response_endpoints_gate_on_current_token_without_side_effects_or_rate_slots(): void {
		$form_id = $this->make_form( false );
		$token   = $this->token_from( $this->renderer->render( $form_id ) );
		$stored  = 0;
		$actions = 0;
		$this->track_filter( 'pwforms_submission_stored', static function () use ( &$stored ): void { ++$stored; } );
		$this->track_filter( 'pwforms_action_run', static function () use ( &$actions ): void { ++$actions; } );
		$this->as_user( 0 );

		foreach ( array( '', $token . 'x' ) as $invalid ) {
			$res = $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $form_id, 'generation_token' => $invalid, 'values' => array( 'contact' => 'Ada' ) ) );
			$this->assertSame( 409, $res->get_status() );
			$this->assertSame( 'pwforms_render_generation_conflict', $res->get_data()['code'] );
		}
		$this->assertSame( 0, (int) wp_count_posts( Submission_Post_Type::POST_TYPE )->publish );
		$this->assertSame( 0, $stored );
		$this->assertSame( 0, $actions );
		$this->assertSame( array(), $this->client_id_state() );

		$this->assertSame( 200, $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $form_id, 'generation_token' => $token, 'values' => array( 'contact' => 'Ada' ) ) )->get_status() );
		$this->assertSame( 1, $stored );

		$multi = $this->make_form( true );
		$stale = $this->token_from( $this->renderer->render( $multi ) );
		wp_update_post( array( 'ID' => $multi, 'post_content' => $this->multi_page_content( 'email' ) ) );
		$this->assertSame( 409, $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi, 'generation_token' => $stale ) )->get_status() );
		$this->assertSame( 0, (int) wp_count_posts( Submission_Post_Type::POST_TYPE )->draft );

		$fresh = $this->token_from( $this->renderer->render( $multi ) );
		$this->assertSame( 201, $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi, 'generation_token' => $fresh ) )->get_status() );
	}

	public function test_token_binding_public_fragment_opt_in_and_locale_claims_are_tamper_evident(): void {
		$form_id  = $this->make_form( false );
		$embed_id = '90000000-0000-4000-8000-000000000001';
		$host_id  = $this->create_landing_page( $form_id, array( 'embedId' => $embed_id ) );
		$token    = $this->tokens->issue( $form_id, $host_id, $embed_id );

		$this->assertNotWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ) );
		$this->assertNotWPError( $this->tokens->verify( $token, $form_id, $host_id, $embed_id ) );
		$this->assertWPError( $this->tokens->verify( $token, $form_id, $host_id, '90000000-0000-4000-8000-000000000002' ) );
		$this->assertWPError( $this->tokens->verify( $token, $form_id, 0, '' ) );

		// Public fragment post type requires explicit opt-in and public passwordless status.
		register_post_type( 'forms_test_fragment', array( 'public' => false ) );
		$frag_embed = '95000000-0000-4000-8000-000000000001';
		$frag_id    = (int) self::factory()->post->create(
			array(
				'post_type'    => 'forms_test_fragment',
				'post_status'  => 'publish',
				'post_title'   => 'Public fragment',
				'post_content' => '<!-- wp:pwforms/form ' . wp_json_encode( array( 'formId' => $form_id, 'embedId' => $frag_embed, 'overrideLabelPosition' => true, 'labelPosition' => 'inside' ) ) . ' /-->',
			)
		);
		$allow      = static fn( bool $is_public, WP_Post $host ): bool => $is_public || 'forms_test_fragment' === $host->post_type;
		try {
			$this->assert_unavailable_markup( $this->renderer->render( $form_id, false, false, $frag_id, $frag_embed ) );
			add_filter( 'pwforms_embed_source_is_public', $allow, 10, 2 );
			$this->as_user( 0 );
			$frag_token = $this->token_from( $this->renderer->render( $form_id, false, false, $frag_id, $frag_embed ) );
			$verified   = $this->tokens->verify( $frag_token, $form_id, $frag_id, $frag_embed, 'https://example.org/landing/' );
			$this->assertNotWPError( $verified );
			$this->assertSame( 'inside', $verified->placement->effective_settings['label_position'] );

			wp_update_post( array( 'ID' => $frag_id, 'post_status' => 'publish', 'post_password' => 'protected' ) );
			$this->assertWPError( $this->tokens->verify( $frag_token, $form_id, $frag_id, $frag_embed ) );
		} finally {
			remove_filter( 'pwforms_embed_source_is_public', $allow, 10 );
			unregister_post_type( 'forms_test_fragment' );
		}

		// Rendered host + locale claim tamper evidence.
		$rendered_host = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => '<p>No form block.</p>' ) );
		$custom_tokens = new Render_Generation_Token( new Response_Schema_Snapshot( new Form_Schema_Parser() ), new Embed_Settings_Resolver(), static fn(): string => 'unit-test-secret' );
		$locale_filter = static fn(): string => 'de_DE';
		add_filter( 'locale', $locale_filter );
		try {
			$locale_token = $custom_tokens->issue( $form_id, $rendered_host, '', true );
		} finally {
			remove_filter( 'locale', $locale_filter );
		}
		$verified = $custom_tokens->verify( $locale_token, $form_id, $rendered_host, '' );
		$this->assertNotWPError( $verified );
		$this->assertTrue( $verified->placement->rendered_host );
		$this->assertSame( 'de_DE', $verified->locale );

		$forged_payload = wp_json_encode(
			array(
				'v'             => 1,
				'form_id'       => $form_id,
				'source_id'     => $rendered_host,
				'embed_id'      => '',
				'schema'        => $verified->snapshot['digest'],
				'placement'     => hash( 'sha256', serialize( $verified->placement->effective_settings ) ),
				'rendered_host' => true,
				'locale'        => 'not/valid',
			),
			JSON_UNESCAPED_SLASHES
		);
		$encoded        = rtrim( strtr( base64_encode( (string) $forged_payload ), '+/', '-_' ), '=' );
		$bad_token      = $encoded . '.' . rtrim( strtr( base64_encode( hash_hmac( 'sha256', $encoded, 'unit-test-secret', true ) ), '+/', '-_' ), '=' );
		$this->assertWPError( $custom_tokens->verify( $bad_token, $form_id, $rendered_host, '' ) );
	}

	private function make_form( bool $multiple_pages ): int {
		return $this->create_form(
			$multiple_pages ? $this->multi_page_content( 'text' ) : '<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Contact"} /-->',
			array(),
			array( 'post_title' => 'Render generation form' )
		);
	}

	private function multi_page_content( string $input_type ): string {
		return '<!-- wp:pwforms/page {"pageKey":"one"} --><!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Contact","inputType":"' . $input_type . '"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageKey":"two"} --><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /--><!-- /wp:pwforms/page -->';
	}

	private function token_from( string $html ): string {
		return 1 === preg_match( '/data-pwforms-generation-token="([^"]+)"/', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : '';
	}

	private function assert_unavailable_markup( string $html ): void {
		$this->assertStringContainsString( 'data-pwforms-form-unavailable', $html );
		$this->assertStringContainsString( 'role="alert"', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'data-pwforms-generation-token', $html );
	}

	/** @return array<int, string> */
	private function client_id_state(): array {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id ASC", Meta_Keys::SUBMISSION_CLIENT_ID ), ARRAY_A );
		$state = array();
		foreach ( $rows as $row ) {
			$state[ (int) $row['post_id'] ] = (string) $row['meta_value'];
		}
		return $state;
	}
}
