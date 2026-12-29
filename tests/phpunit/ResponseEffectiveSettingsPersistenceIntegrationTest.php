<?php
/**
 * Draft effective-settings persistence regressions.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Resolved_Embed_Placement;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Verified_Render_Generation;

/** @covers \PressWOW\Forms\Services\Submission_Service */
final class ResponseEffectiveSettingsPersistenceIntegrationTest extends Integration_Test_Case {

	private const EMBED_ID = '95000000-0000-4000-8000-000000000001';

	private Form_Renderer $renderer;
	private Render_Generation_Token $tokens;

	public function set_up(): void {
		parent::set_up();
		$this->renderer = Plugin::instance()->get_service( 'form_renderer' );
		$this->tokens   = Plugin::instance()->get_service( 'render_generation' );
	}

	/** @dataProvider failed_settings_write_provider */
	public function test_creation_fails_closed_when_effective_settings_are_missing_or_malformed( ?string $replacement ): void {
		$placement = $this->create_rendered_placement();
		$block     = static function ( mixed $check, int $object_id, string $meta_key ) use ( $replacement ): mixed {
			if ( Meta_Keys::EFFECTIVE_SETTINGS !== $meta_key ) {
				return $check;
			}
			if ( null !== $replacement ) {
				global $wpdb;
				$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $object_id, 'meta_key' => $meta_key, 'meta_value' => $replacement ), array( '%d', '%s', '%s' ) );
				wp_cache_delete( $object_id, 'post_meta' );
				return true;
			}
			return false;
		};
		$throw_del = static function (): void { throw new RuntimeException( 'Synthetic delete failure.' ); };
		add_filter( 'update_post_metadata', $block, 10, 3 );
		add_action( 'before_delete_post', $throw_del, 10, 0 );
		try {
			$response = $this->create_draft_request( $placement );
		} finally {
			remove_filter( 'update_post_metadata', $block, 10 );
			remove_action( 'before_delete_post', $throw_del, 10 );
		}

		$this->assertSame( 500, $response->get_status() );
		$this->assertArrayNotHasKey( 'token', (array) $response->get_data() );
		$draft_ids = $this->draft_ids();
		$this->assertCount( 1, $draft_ids );
		$inert = get_post( $draft_ids[0] );
		$this->assertInstanceOf( WP_Post::class, $inert );
		$this->assertSame( '', $inert->post_title );
		$this->assertSame( '', $inert->post_content );
		$this->assertFalse( metadata_exists( 'post', $draft_ids[0], Meta_Keys::TOKEN ) );
		$this->assertFalse( metadata_exists( 'post', $draft_ids[0], Meta_Keys::SUBMISSION_PAYLOAD ) );
		$this->assertLessThan( time(), (int) get_post_meta( $draft_ids[0], Meta_Keys::EXPIRES_AT, true ) );
	}

	/** @return array<string, array{string|null}> */
	public static function failed_settings_write_provider(): array {
		return array(
			'missing row'      => array( null ),
			'malformed scalar' => array( 'malformed' ),
		);
	}

	public function test_creation_round_trips_exact_settings_rejects_out_of_contract_and_missing_version(): void {
		$placement = $this->create_rendered_placement();
		$response  = $this->create_draft_request( $placement );
		$this->assertSame( 201, $response->get_status() );
		$data = (array) $response->get_data();
		$this->assertSame( $placement['generation']->placement->effective_settings, get_post_meta( (int) $data['response_id'], Meta_Keys::EFFECTIVE_SETTINGS, true ) );
		$this->assertSame( '1', get_post_meta( (int) $data['response_id'], Meta_Keys::EFFECTIVE_SETTINGS_VERSION, true ) );
		$this->assertSame( '{"quoted":"\\"frozen\\"","windows":"C:\\drafts\\response.json"}', $placement['generation']->placement->effective_settings['actions'][0]['settings']['body'] );

		// Forged generation outside settings contract is rejected without leaving a draft.
		$effective                           = $placement['generation']->placement->effective_settings;
		$effective['actions'][0]['settings'] = array_fill( 0, Action_Resolver::MAX_SETTING_ENTRIES + 1, true );
		$forged                              = new Verified_Render_Generation(
			$placement['generation']->snapshot,
			new Resolved_Embed_Placement( $placement['generation']->placement->provenance, $effective )
		);
		$service = Plugin::instance()->get_service( 'submission' );
		$this->assertInstanceOf( Submission_Service::class, $service );
		$before_count = count( $this->draft_ids() );
		$rejected     = $service->create_draft( $placement['form_id'], '', '', '', $placement['source_id'], $placement['embed_id'], null, $forged );
		$this->assertWPError( $rejected );
		$this->assertSame( 'pwforms_submission_persistence_failed', $rejected->get_error_code() );
		$this->assertCount( $before_count, $this->draft_ids() );

		// Failing to persist EFFECTIVE_SETTINGS_VERSION fails closed.
		$block_ver = static fn( mixed $check, int $id, string $key ): mixed => Meta_Keys::EFFECTIVE_SETTINGS_VERSION === $key ? false : $check;
		add_filter( 'update_post_metadata', $block_ver, 10, 3 );
		try {
			$failed = $this->create_draft_request( $placement );
		} finally {
			remove_filter( 'update_post_metadata', $block_ver, 10 );
		}
		$this->assertSame( 500, $failed->get_status() );
		$this->assertArrayNotHasKey( 'token', (array) $failed->get_data() );
		$this->assertCount( $before_count, $this->draft_ids() );
	}

	/** @dataProvider normalized_edge_settings_provider */
	public function test_edge_settings_normalize_and_accept_patch( array $settings ): void {
		$created = $this->create_draft_request( $this->create_rendered_placement( $settings ) );
		$this->assertSame( 201, $created->get_status() );
		$data   = (array) $created->get_data();
		$frozen = get_post_meta( (int) $data['response_id'], Meta_Keys::EFFECTIVE_SETTINGS, true );

		$this->assertTrue( Action_Resolver::is_exact_settings( $frozen['actions'][0]['settings'] ) );
		$this->assertSame( 200, $this->patch( (int) $data['response_id'], (string) $data['token'], 0, array( 'name' => 'Ada' ) )->get_status() );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function normalized_edge_settings_provider(): array {
		return array(
			'overlong raw body' => array( array( 'bodyMode' => 'raw', 'body' => str_repeat( 'x', Action_Resolver::MAX_STRING_LENGTH + 1 ) ) ),
			'key value depth'   => array( array( 'headers' => array( array( 'key' => 'X-Test', 'value' => 'v', 'extra' => array( 'l1' => array( 'l2' => array( 'l3' => array( 'd' => 'v' ) ) ) ) ) ) ) ),
		);
	}

	/** @dataProvider corrupted_current_authority_provider */
	public function test_corrupted_settings_block_patch_and_completion_before_mutation_or_hooks( string $corruption ): void {
		$placement = $this->create_rendered_placement();
		$created   = $this->create_draft_request( $placement )->get_data();
		$id        = (int) $created['response_id'];
		$token     = (string) $created['token'];

		// Block patch before mutation.
		$before_payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->corrupt_settings( $id, $corruption );
		$patch = $this->patch( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->assertSame( 409, $patch->get_status() );
		$this->assertSame( 'pwforms_response_settings_unavailable', $patch->get_data()['code'] );
		$this->assertSame( $before_payload, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );

		// Fresh draft: fill pages, corrupt, then block completion before publish/hooks.
		$created2 = $this->create_draft_request( $placement )->get_data();
		$id2      = (int) $created2['response_id'];
		$token2   = (string) $created2['token'];
		$this->assertSame( 200, $this->patch( $id2, $token2, 0, array( 'name' => 'Ada' ) )->get_status() );
		$this->assertSame( 200, $this->patch( $id2, $token2, 1, array( 'message' => 'Hello' ) )->get_status() );
		$stored  = 0;
		$actions = 0;
		$this->track_filter( 'pwforms_submission_stored', static function () use ( &$stored ): void { ++$stored; } );
		$this->track_filter( 'pwforms_action_run', static function () use ( &$actions ): void { ++$actions; } );
		$this->corrupt_settings( $id2, $corruption );

		$completed = $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $id2 . '/complete', array(), array( 'X-PWForms-Token' => $token2 ) );
		$this->assertSame( 409, $completed->get_status() );
		$this->assertSame( 'pwforms_response_settings_unavailable', $completed->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $id2 ) );
		$this->assertSame( 0, $stored );
		$this->assertSame( 0, $actions );
	}

	/** @return array<string, array{string}> */
	public static function corrupted_current_authority_provider(): array {
		return array(
			'deleted row'       => array( 'deleted' ),
			'scalar row'        => array( 'scalar' ),
			'partial settings'  => array( 'partial' ),
			'malformed version' => array( 'version' ),
			'malformed action'  => array( 'malformed_envelope' ),
			'over-cap actions'  => array( 'over_cap_actions' ),
			'over-cap entries'  => array( 'over_cap_settings' ),
			'over-depth'        => array( 'over_depth_settings' ),
			'over-length value' => array( 'long_settings_value' ),
			'non-finite float'  => array( 'non_finite_settings' ),
			'object value'      => array( 'object_settings' ),
		);
	}

	public function test_callable_strings_are_allowed_while_unversioned_or_missing_settings_fail_closed(): void {
		// PHP callable-like strings pass exact settings validation.
		$created = $this->create_draft_request(
			$this->create_rendered_placement( array( 'method' => 'POST', 'url' => '', 'bodyMode' => 'raw', 'body' => 'strlen', 'headers' => array( array( 'key' => 'strlen', 'value' => 'trim' ) ) ) )
		)->get_data();
		$id      = (int) $created['response_id'];
		$token   = (string) $created['token'];
		$current = get_post_meta( $id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$current['actions'][0]['settings']['pair'] = array( 'DateTime', 'createFromFormat' );
		$this->assertTrue( Action_Resolver::is_exact_settings( $current['actions'][0]['settings'] ) );
		$this->write_raw_meta( $id, Meta_Keys::EFFECTIVE_SETTINGS, $current );
		$this->assertSame( 200, $this->patch( $id, $token, 0, array( 'name' => 'Ada' ) )->get_status() );
		$this->assertSame( 200, $this->patch( $id, $token, 1, array( 'message' => 'Hello' ) )->get_status() );
		$this->assertSame( 200, $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $id . '/complete', array(), array( 'X-PWForms-Token' => $token ) )->get_status() );

		// Draft without EFFECTIVE_SETTINGS or without version fails closed with 409.
		$form_id     = $this->create_form( '', array( Meta_Keys::REDIRECT_URL => 'https://example.org/default' ) );
		$response_id = (int) self::factory()->post->create( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'draft' ) );
		update_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, $form_id );
		$service   = Plugin::instance()->get_service( 'submission' );
		$this->assertInstanceOf( Submission_Service::class, $service );
		$effective = $service->get_effective_settings( $response_id );
		$this->assertWPError( $effective );
		$this->assertSame( 'pwforms_response_settings_unavailable', $effective->get_error_code() );
	}

	/**
	 * @param array<string, mixed>|null $action_settings
	 * @return array{form_id:int,source_id:int,embed_id:string,token:string,generation:Verified_Render_Generation}
	 */
	private function create_rendered_placement( ?array $action_settings = null ): array {
		$form_id   = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0,"pageKey":"one"} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1,"pageKey":"two"} --><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /--><!-- /wp:pwforms/page -->'
		);
		$settings  = $action_settings ?? array(
			'method'   => 'POST',
			'url'      => 'https://hooks.example.org/frozen',
			'bodyMode' => 'raw',
			'body'     => '{"quoted":"\\"frozen\\"","windows":"C:\\drafts\\response.json"}',
		);
		$source_id = (int) self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => wp_slash(
					'<!-- wp:pwforms/form ' . wp_json_encode(
						array(
							'formId'                => $form_id,
							'embedId'               => self::EMBED_ID,
							'overrideActions'       => true,
							'actions'               => array( array( 'id' => '95000000-0000-4000-8000-000000000002', 'type' => 'webhook', 'requirement' => '', 'settings' => $settings ) ),
							'overrideRedirect'      => true,
							'redirectUrl'           => 'https://example.org/frozen',
							'overrideLabelPosition' => true,
							'labelPosition'         => 'top',
						)
					) . ' /-->'
				),
			)
		);
		$html       = $this->renderer->render( $form_id, false, false, $source_id, self::EMBED_ID );
		$token      = 1 === preg_match( '/data-pwforms-generation-token="([^"]+)"/', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : '';
		$generation = $this->tokens->verify( $token, $form_id, $source_id, self::EMBED_ID );
		$this->assertInstanceOf( Verified_Render_Generation::class, $generation );

		return array( 'form_id' => $form_id, 'source_id' => $source_id, 'embed_id' => self::EMBED_ID, 'token' => $token, 'generation' => $generation );
	}

	/** @param array{form_id:int,source_id:int,embed_id:string,token:string,generation:Verified_Render_Generation} $placement */
	private function create_draft_request( array $placement ): WP_REST_Response {
		return $this->dispatch_rest(
			'POST',
			'/pwforms/v1/responses',
			array(
				'form_id'          => $placement['form_id'],
				'source_id'        => $placement['source_id'],
				'embed_id'         => $placement['embed_id'],
				'generation_token' => $placement['token'],
			)
		);
	}

	/** @param array<string, string> $values */
	private function patch( int $id, string $token, int $page, array $values ): WP_REST_Response {
		return $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $id, array( 'page_index' => $page, 'values' => $values ), array( 'X-PWForms-Token' => $token ) );
	}

	private function corrupt_settings( int $id, string $corruption ): void {
		if ( 'deleted' === $corruption ) {
			delete_post_meta( $id, Meta_Keys::EFFECTIVE_SETTINGS );
			return;
		}
		$meta_key = 'version' === $corruption ? Meta_Keys::EFFECTIVE_SETTINGS_VERSION : Meta_Keys::EFFECTIVE_SETTINGS;
		$current  = get_post_meta( $id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$with_set = static function ( array $c, array $s ): array {
			$c['actions'][0]['settings'] = $s;
			return $c;
		};
		$value    = match ( $corruption ) {
			'scalar'              => 'malformed',
			'partial'             => array( 'actions' => array() ),
			'malformed_envelope'  => array_replace( $current, array( 'actions' => array( array( 'id' => '95000000-0000-4000-8000-000000000002', 'type' => 'webhook', 'requirement' => '', 'settings' => 'bad' ) ) ) ),
			'over_cap_actions'    => array_replace( $current, array( 'actions' => array_map( static fn( int $i ): array => array( 'id' => sprintf( '95000000-0000-4000-8000-%012d', $i ), 'type' => 'webhook', 'requirement' => '', 'settings' => array() ), range( 0, Action_Resolver::MAX_ACTIONS ) ) ) ),
			'over_cap_settings'   => $with_set( $current, array_fill( 0, Action_Resolver::MAX_SETTING_ENTRIES + 1, true ) ),
			'over_depth_settings' => $with_set( $current, array( 'l1' => array( 'l2' => array( 'l3' => array( 'l4' => array( 'l5' => array( 'l6' => array( 'l7' => 'v' ) ) ) ) ) ) ) ),
			'long_settings_value' => $with_set( $current, array( 'value' => str_repeat( 'v', Action_Resolver::MAX_STRING_LENGTH + 1 ) ) ),
			'non_finite_settings' => $with_set( $current, array( 'value' => INF ) ),
			'object_settings'     => $with_set( $current, array( 'value' => new stdClass() ) ),
			default               => 'unsupported',
		};
		$this->write_raw_meta( $id, $meta_key, $value );
	}

	private function write_raw_meta( int $post_id, string $meta_key, mixed $value ): void {
		global $wpdb;
		$wpdb->update( $wpdb->postmeta, array( 'meta_value' => maybe_serialize( $value ) ), array( 'post_id' => $post_id, 'meta_key' => $meta_key ), array( '%s' ), array( '%d', '%s' ) );
		wp_cache_delete( $post_id, 'post_meta' );
	}

	/** @return array<int, int> */
	private function draft_ids(): array {
		return array_map( 'intval', get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'draft', 'fields' => 'ids', 'posts_per_page' => -1 ) ) );
	}
}
