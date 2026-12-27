<?php
/**
 * Draft effective-settings persistence regressions.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Resolved_Embed_Placement;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Verified_Render_Generation;

/** @covers \PressWOW\Forms\Services\Response_Service */
final class ResponseEffectiveSettingsPersistenceIntegrationTest extends WP_UnitTestCase {
	private const EMBED_ID = '95000000-0000-4000-8000-000000000001';

	private Form_Renderer $renderer;
	private Render_Generation_Token $tokens;
	private ?Closure $blocked_settings_write = null;
	private ?Closure $throwing_delete_hook   = null;

	public function set_up(): void {
		parent::set_up();
		$this->renderer = Plugin::instance()->get_service( 'form_renderer' );
		$this->tokens   = Plugin::instance()->get_service( 'render_generation' );
	}

	public function tear_down(): void {
		if ( null !== $this->blocked_settings_write ) {
			remove_filter( 'update_post_metadata', $this->blocked_settings_write, 10 );
		}
		if ( null !== $this->throwing_delete_hook ) {
			remove_action( 'before_delete_post', $this->throwing_delete_hook, 10 );
		}
		remove_all_actions( 'pwforms_submission_stored' );
		remove_all_actions( 'pwforms_action_run' );
		parent::tear_down();
	}

	/** @dataProvider failed_settings_write_provider */
	public function test_rendered_generation_creation_fails_closed_when_effective_settings_are_missing_or_malformed( ?string $replacement ): void {
		$placement                    = $this->create_rendered_placement();
		$this->blocked_settings_write = static function ( mixed $check, int $object_id, string $meta_key ) use ( $replacement ): mixed {
			if ( Meta_Keys::EFFECTIVE_SETTINGS !== $meta_key ) {
				return $check;
			}
			if ( null !== $replacement ) {
				global $wpdb;
				$wpdb->insert(
					$wpdb->postmeta,
					array(
						'post_id'    => $object_id,
						'meta_key'   => $meta_key,
						'meta_value' => $replacement,
					),
					array( '%d', '%s', '%s' )
				);
				wp_cache_delete( $object_id, 'post_meta' );
				return true;
			}
			return false;
		};
		$this->throwing_delete_hook   = static function (): void {
			throw new RuntimeException( 'Synthetic draft deletion failure.' );
		};
		add_filter( 'update_post_metadata', $this->blocked_settings_write, 10, 3 );
		add_action( 'before_delete_post', $this->throwing_delete_hook, 10, 0 );

		$response = rest_do_request( $this->create_request( $placement ) );
		remove_filter( 'update_post_metadata', $this->blocked_settings_write, 10 );
		remove_action( 'before_delete_post', $this->throwing_delete_hook, 10 );
		$this->blocked_settings_write = null;
		$this->throwing_delete_hook   = null;

		$this->assertSame( 500, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'token', (array) $response->get_data() );
		$draft_ids = $this->draft_ids();
		$this->assertCount( 1, $draft_ids, 'A deletion failure must leave one inert creation-failure quarantine.' );
		$quarantined = get_post( $draft_ids[0] );
		$this->assertInstanceOf( WP_Post::class, $quarantined );
		$this->assertSame( '', $quarantined->post_title );
		$this->assertSame( '', $quarantined->post_content );
		$this->assertFalse( metadata_exists( 'post', $draft_ids[0], Meta_Keys::TOKEN ) );
		$this->assertFalse( metadata_exists( 'post', $draft_ids[0], Meta_Keys::SUBMISSION_PAYLOAD ) );
		$this->assertLessThan( time(), (int) get_post_meta( $draft_ids[0], Meta_Keys::EXPIRES_AT, true ) );
	}

	/** @return array<string, array{string|null}> */
	public function failed_settings_write_provider(): array {
		return array(
			'missing row'      => array( null ),
			'malformed scalar' => array( 'malformed' ),
		);
	}

	public function test_rendered_generation_creation_returns_only_after_exact_effective_settings_round_trip(): void {
		$placement = $this->create_rendered_placement();

		$response = rest_do_request( $this->create_request( $placement ) );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$data = (array) $response->get_data();
		$this->assertArrayHasKey( 'token', $data );
		$this->assertSame(
			$placement['generation']->placement->effective_settings,
			get_post_meta( (int) $data['response_id'], Meta_Keys::EFFECTIVE_SETTINGS, true )
		);
		$this->assertSame( '1', get_post_meta( (int) $data['response_id'], Meta_Keys::EFFECTIVE_SETTINGS_VERSION, true ) );
		$this->assertSame(
			'{"quoted":"\\"frozen\\"","windows":"C:\\drafts\\response.json"}',
			$placement['generation']->placement->effective_settings['actions'][0]['settings']['body']
		);
	}

	/**
	 * @dataProvider normalized_edge_settings_provider
	 * @param array<string, mixed> $settings Edge-case action settings.
	 */
	public function test_rendered_generation_edge_settings_create_a_current_draft_that_accepts_patch( array $settings ): void {
		$placement = $this->create_rendered_placement( $settings );
		$created   = rest_do_request( $this->create_request( $placement ) );

		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$data        = (array) $created->get_data();
		$response_id = (int) $data['response_id'];
		$frozen      = get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$this->assertTrue( Action_Resolver::is_exact_settings( $frozen['actions'][0]['settings'] ) );
		$this->assertSame( '1', get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION, true ) );
		$this->assertSame(
			200,
			rest_do_request( $this->patch_request( $response_id, (string) $data['token'], 0, array( 'name' => 'Ada' ) ) )->get_status()
		);
	}

	/** @return array<string, array{array<string, mixed>}> */
	public function normalized_edge_settings_provider(): array {
		return array(
			'overlong raw body' => array(
				array(
					'bodyMode' => 'raw',
					'body'     => str_repeat( 'x', Action_Resolver::MAX_STRING_LENGTH + 1 ),
				),
			),
			'key value depth'          => array(
				array(
					'headers' => array(
						array(
							'key'   => 'X-Test',
							'value' => 'value',
							'extra' => array( 'level-1' => array( 'level-2' => array( 'level-3' => array( 'discarded' => 'value' ) ) ) ),
						),
					),
				),
			),
		);
	}

	public function test_creation_rejects_a_verified_generation_outside_the_current_settings_contract(): void {
		$placement                           = $this->create_rendered_placement();
		$generation                          = $placement['generation'];
		$effective                           = $generation->placement->effective_settings;
		$effective['actions'][0]['settings'] = array_fill( 0, Action_Resolver::MAX_SETTING_ENTRIES + 1, true );
		$forged                              = new Verified_Render_Generation(
			$generation->snapshot,
			new Resolved_Embed_Placement( $generation->placement->provenance, $effective )
		);
		$service                             = Plugin::instance()->get_service( 'response' );
		$this->assertInstanceOf( Response_Service::class, $service );

		try {
			$service->create_draft(
				$placement['form_id'],
				'',
				'',
				'',
				$placement['source_id'],
				$placement['embed_id'],
				null,
				$forged
			);
			$this->fail( 'Creation must reject effective settings outside the current contract.' );
		} catch ( RuntimeException ) {
			$this->assertSame( array(), $this->draft_ids() );
		}
	}

	public function test_creation_fails_closed_when_effective_settings_version_does_not_persist(): void {
		$placement                    = $this->create_rendered_placement();
		$this->blocked_settings_write = static function ( mixed $check, int $object_id, string $meta_key ): mixed {
			unset( $object_id );
			return Meta_Keys::EFFECTIVE_SETTINGS_VERSION === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $this->blocked_settings_write, 10, 3 );

		$response = rest_do_request( $this->create_request( $placement ) );
		remove_filter( 'update_post_metadata', $this->blocked_settings_write, 10 );
		$this->blocked_settings_write = null;

		$this->assertSame( 500, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'token', (array) $response->get_data() );
		$this->assertSame( array(), $this->draft_ids() );
	}

	/** @dataProvider corrupted_current_authority_provider */
	public function test_current_draft_settings_corruption_blocks_patch_before_mutation( string $corruption ): void {
		$placement = $this->create_rendered_placement();
		$created   = rest_do_request( $this->create_request( $placement ) );
		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$data        = (array) $created->get_data();
		$response_id = (int) $data['response_id'];
		$before      = array(
			'payload' => get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ),
			'history' => get_post_meta( $response_id, Meta_Keys::PAGE_HISTORY, true ),
			'content' => (string) get_post_field( 'post_content', $response_id ),
		);
		$this->corrupt_settings( $response_id, $corruption );

		$response = rest_do_request( $this->patch_request( $response_id, (string) $data['token'], 0, array( 'name' => 'Ada' ) ) );

		$this->assertSame( 409, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'pwforms_response_settings_unavailable', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $response_id ) );
		$this->assertSame( $before['payload'], get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $before['history'], get_post_meta( $response_id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame( $before['content'], (string) get_post_field( 'post_content', $response_id ) );
	}

	/** @dataProvider corrupted_current_authority_provider */
	public function test_current_draft_settings_corruption_blocks_completion_before_publication_or_hooks( string $corruption ): void {
		$placement = $this->create_rendered_placement();
		$created   = rest_do_request( $this->create_request( $placement ) );
		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$data        = (array) $created->get_data();
		$response_id = (int) $data['response_id'];
		$token       = (string) $data['token'];
		$this->assertSame( 200, rest_do_request( $this->patch_request( $response_id, $token, 0, array( 'name' => 'Ada' ) ) )->get_status() );
		$this->assertSame( 200, rest_do_request( $this->patch_request( $response_id, $token, 1, array( 'message' => 'Hello' ) ) )->get_status() );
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
		$this->corrupt_settings( $response_id, $corruption );

		$response = rest_do_request( $this->complete_request( $response_id, $token ) );

		$this->assertSame( 409, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'pwforms_response_settings_unavailable', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $response_id ) );
		$this->assertSame( 0, $stored );
		$this->assertSame( 0, $actions );
		remove_all_actions( 'pwforms_submission_stored' );
		remove_all_actions( 'pwforms_action_run' );
	}

	/** @return array<string, array{string}> */
	public function corrupted_current_authority_provider(): array {
		return array(
			'deleted settings row'       => array( 'deleted' ),
			'scalar settings row'        => array( 'scalar' ),
			'partial settings'           => array( 'partial' ),
			'malformed version'          => array( 'version' ),
			'scalar action'              => array( 'scalar_action' ),
			'malformed envelope'         => array( 'malformed_envelope' ),
			'over-cap action list'       => array( 'over_cap_actions' ),
			'over-cap settings entries'  => array( 'over_cap_settings' ),
			'over-depth settings'        => array( 'over_depth_settings' ),
			'over-length settings key'   => array( 'long_settings_key' ),
			'over-length settings value' => array( 'long_settings_value' ),
			'non-finite settings value'  => array( 'non_finite_settings' ),
			'unsupported settings value' => array( 'object_settings' ),
		);
	}

	public function test_current_draft_settings_allow_php_callable_name_strings(): void {
		$placement = $this->create_rendered_placement(
			array(
				'method'   => 'POST',
				'url'      => '',
				'bodyMode' => 'raw',
				'body'     => 'strlen',
				'headers'  => array(
					array(
						'key'   => 'strlen',
						'value' => 'trim',
					),
				),
			)
		);
		$created   = rest_do_request( $this->create_request( $placement ) );
		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$data        = (array) $created->get_data();
		$response_id = (int) $data['response_id'];
		$token       = (string) $data['token'];

		$current                                      = get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$current['actions'][0]['settings']['value'] = 'strlen';
		$current['actions'][0]['settings']['pair']  = array( 'DateTime', 'createFromFormat' );
		$this->assertTrue( Action_Resolver::is_exact_settings( $current['actions'][0]['settings'] ) );

		global $wpdb;
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => maybe_serialize( $current ) ),
			array(
				'post_id'  => $response_id,
				'meta_key' => Meta_Keys::EFFECTIVE_SETTINGS,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		wp_cache_delete( $response_id, 'post_meta' );

		$this->assertSame( 200, rest_do_request( $this->patch_request( $response_id, $token, 0, array( 'name' => 'Ada' ) ) )->get_status() );
		$this->assertSame( 200, rest_do_request( $this->patch_request( $response_id, $token, 1, array( 'message' => 'Hello' ) ) )->get_status() );

		$completed = rest_do_request( $this->complete_request( $response_id, $token ) );

		$this->assertSame( 200, $completed->get_status(), wp_json_encode( $completed->get_data() ) );
		$this->assertSame( 'publish', get_post_status( $response_id ) );
	}

	public function test_unmarked_legacy_flat_actions_and_duplicate_ids_remain_compatible(): void {
		$placement = $this->create_rendered_placement();
		$created   = rest_do_request( $this->create_request( $placement ) );
		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$data              = (array) $created->get_data();
		$response_id       = (int) $data['response_id'];
		$token             = (string) $data['token'];
		$duplicate         = '95000000-0000-4000-8000-000000000099';
		$legacy            = get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$legacy['actions'] = array(
			array(
				'id'       => $duplicate,
				'type'     => 'legacy-provider',
				'endpoint' => 'first',
			),
			array(
				'id'       => strtoupper( $duplicate ),
				'type'     => 'legacy-provider',
				'endpoint' => 'second',
			),
		);
		global $wpdb;
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => maybe_serialize( $legacy ) ),
			array(
				'post_id'  => $response_id,
				'meta_key' => Meta_Keys::EFFECTIVE_SETTINGS,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		wp_cache_delete( $response_id, 'post_meta' );
		delete_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION );
		$this->assertSame( $legacy, get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true ) );

		$this->assertSame( 200, rest_do_request( $this->patch_request( $response_id, $token, 0, array( 'name' => 'Ada' ) ) )->get_status() );
		$this->assertSame( 200, rest_do_request( $this->patch_request( $response_id, $token, 1, array( 'message' => 'Hello' ) ) )->get_status() );

		$completed = rest_do_request( $this->complete_request( $response_id, $token ) );

		$this->assertSame( 200, $completed->get_status(), wp_json_encode( $completed->get_data() ) );
		$this->assertSame( 'publish', get_post_status( $response_id ) );
		$this->assertFalse( metadata_exists( 'post', $response_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION ) );
		$this->assertSame( $legacy, get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true ) );
		$results = get_post_meta( $response_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertCount( 2, $results );
		$this->assertSame( $duplicate, $results[0]['id'] );
		$this->assertNotSame( strtolower( $results[0]['id'] ), strtolower( $results[1]['id'] ) );
	}

	public function test_genuine_pre_contract_draft_uses_form_defaults(): void {
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://example.org/legacy-default' );
		$response_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Submission_Post_Type::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		update_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, $form_id );
		$service = Plugin::instance()->get_service( 'response' );
		$this->assertInstanceOf( Response_Service::class, $service );

		$effective = $service->get_effective_settings( $response_id, $form_id );

		$this->assertNotWPError( $effective );
		$this->assertSame( 'https://example.org/legacy-default', $effective['redirect_url'] );
	}

	/**
	 * @param array<string, mixed>|null $action_settings Optional Webhook settings.
	 * @return array{form_id:int,source_id:int,embed_id:string,token:string,generation:Verified_Render_Generation}
	 */
	private function create_rendered_placement( ?array $action_settings = null ): array {
		$form_id     = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Effective settings persistence form',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0,"pageKey":"one"} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->'
					. '<!-- wp:pwforms/page {"pageIndex":1,"pageKey":"two"} --><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /--><!-- /wp:pwforms/page -->',
			)
		);
		$settings    = $action_settings ?? array(
			'method'   => 'POST',
			'url'      => 'https://hooks.example.org/frozen',
			'bodyMode' => 'raw',
			'body'     => '{"quoted":"\\"frozen\\"","windows":"C:\\drafts\\response.json"}',
		);
		$embed_attrs = array(
			'formId'                => $form_id,
			'embedId'               => self::EMBED_ID,
			'overrideActions'       => true,
			'actions'               => array(
				array(
					'id'          => '95000000-0000-4000-8000-000000000002',
					'type'        => 'webhook',
					'requirement' => '',
					'settings'    => $settings,
				),
			),
			'overrideRedirect'      => true,
			'redirectUrl'           => 'https://example.org/frozen',
			'overrideLabelPosition' => true,
			'labelPosition'         => 'top',
		);
		$source_id   = (int) self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Effective settings host',
				'post_content' => wp_slash( '<!-- wp:pwforms/form ' . wp_json_encode( $embed_attrs ) . ' /-->' ),
			)
		);
		$html        = $this->renderer->render( $form_id, false, false, $source_id, self::EMBED_ID );
		$this->assertStringContainsString( '<form', $html );
		$token       = $this->token_from( $html );
		$this->assertNotSame( '', $token );
		$generation  = $this->tokens->verify( $token, $form_id, $source_id, self::EMBED_ID );
		$this->assertInstanceOf( Verified_Render_Generation::class, $generation );

		return array(
			'form_id'    => $form_id,
			'source_id'  => $source_id,
			'embed_id'   => self::EMBED_ID,
			'token'      => $token,
			'generation' => $generation,
		);
	}

	/** @param array{form_id:int,source_id:int,embed_id:string,token:string,generation:Verified_Render_Generation} $placement */
	private function create_request( array $placement ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $placement['form_id'],
				'source_id'        => $placement['source_id'],
				'embed_id'         => $placement['embed_id'],
				'generation_token' => $placement['token'],
			)
		);

		return $request;
	}

	/** @param array<string, string> $values */
	private function patch_request( int $response_id, string $token, int $page_index, array $values ): WP_REST_Request {
		$request = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $response_id );
		$request->set_header( 'X-PWForms-Token', $token );
		$request->set_body_params(
			array(
				'page_index' => $page_index,
				'values'     => $values,
			)
		);

		return $request;
	}

	private function complete_request( int $response_id, string $token ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $response_id . '/complete' );
		$request->set_header( 'X-PWForms-Token', $token );

		return $request;
	}

	private function corrupt_settings( int $response_id, string $corruption ): void {
		if ( 'deleted' === $corruption ) {
			delete_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS );
			return;
		}
		global $wpdb;
		$meta_key = 'version' === $corruption ? Meta_Keys::EFFECTIVE_SETTINGS_VERSION : Meta_Keys::EFFECTIVE_SETTINGS;
		$current  = get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$value    = match ( $corruption ) {
			'scalar'             => 'malformed',
			'partial'            => array( 'actions' => array() ),
			'scalar_action'      => array_replace( $current, array( 'actions' => array( 'malformed' ) ) ),
			'malformed_envelope' => array_replace(
				$current,
				array(
					'actions' => array(
						array(
							'id'          => '95000000-0000-4000-8000-000000000002',
							'type'        => 'webhook',
							'requirement' => '',
							'settings'    => 'malformed',
						),
					),
				)
			),
			'over_cap_actions'   => array_replace(
				$current,
				array(
					'actions' => array_map(
						static fn( int $index ): array => array(
							'id'          => sprintf( '95000000-0000-4000-8000-%012d', $index ),
							'type'        => 'webhook',
							'requirement' => '',
							'settings'    => array(),
						),
						range( 0, Action_Resolver::MAX_ACTIONS )
					),
				)
			),
			'over_cap_settings'  => $this->with_action_settings( $current, array_fill( 0, Action_Resolver::MAX_SETTING_ENTRIES + 1, true ) ),
			'over_depth_settings' => $this->with_action_settings(
				$current,
				array( 'level-1' => array( 'level-2' => array( 'level-3' => array( 'level-4' => array( 'level-5' => array( 'level-6' => array( 'level-7' => 'value' ) ) ) ) ) ) )
			),
			'long_settings_key'   => $this->with_action_settings( $current, array( str_repeat( 'k', Action_Resolver::MAX_STRING_LENGTH + 1 ) => true ) ),
			'long_settings_value' => $this->with_action_settings( $current, array( 'value' => str_repeat( 'v', Action_Resolver::MAX_STRING_LENGTH + 1 ) ) ),
			'non_finite_settings' => $this->with_action_settings( $current, array( 'value' => INF ) ),
			'object_settings'     => $this->with_action_settings( $current, array( 'value' => new stdClass() ) ),
			default               => 'unsupported',
		};
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => maybe_serialize( $value ) ),
			array(
				'post_id'  => $response_id,
				'meta_key' => $meta_key,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		wp_cache_delete( $response_id, 'post_meta' );
	}

	/**
	 * Replace the first current action's settings without disturbing its envelope.
	 *
	 * @param array<string, mixed> $current Current effective settings.
	 * @param array<mixed>         $settings Corrupted action settings.
	 * @return array<string, mixed>
	 */
	private function with_action_settings( array $current, array $settings ): array {
		$current['actions'][0]['settings'] = $settings;
		return $current;
	}

	private function token_from( string $html ): string {
		return 1 === preg_match( '/data-pwforms-generation-token="([^"]+)"/', $html, $matches )
			? html_entity_decode( $matches[1], ENT_QUOTES )
			: '';
	}

	/** @return array<int, int> */
	private function draft_ids(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => 'draft',
					'fields'         => 'ids',
					'posts_per_page' => -1,
				)
			)
		);
	}
}
