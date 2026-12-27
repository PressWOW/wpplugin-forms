<?php
/**
 * Source provenance REST integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Source_Provenance;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Submission_Service;

/**
 * @covers \PressWOW\Forms\REST\Submission_Controller
 * @covers \PressWOW\Forms\REST\Response_Controller
 * @covers \PressWOW\Forms\Services\Submission_Service
 * @covers \PressWOW\Forms\Services\Response_Service
 */
final class SourceProvenanceRestIntegrationTest extends WP_UnitTestCase {
	use Rendered_Generation;

	private const EMBED_ID = '60000000-0000-4000-8000-000000000001';

	public function set_up(): void {
		parent::set_up();

		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_filters( 'wp_mail' );
		remove_all_actions( 'pwforms_action_run' );
		wp_reset_postdata();

		parent::tear_down();
	}

	public function test_forged_browser_url_cannot_replace_validated_embed_provenance(): void {
		$form_id = $this->create_form();
		$host_id = $this->create_host( $form_id, 'Trusted host' );
		$forged  = 'https://attacker.example/official-looking?campaign=trusted#fragment';
		$context = null;

		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, object $result, Action_Context $action_context ) use ( &$context ): void {
				unset( $type, $config, $result );
				$context = $action_context;
			},
			10,
			4
		);

		$response      = $this->submit( $form_id, 'forged-valid-embed', $forged, $host_id, self::EMBED_ID );
		$submission_id = $this->submission_id_for( 'forged-valid-embed' );
		$canonical     = esc_url_raw( (string) get_permalink( $host_id ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $form_id, (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, true ) );
		$this->assertSame( $host_id, (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( self::EMBED_ID, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMBED_ID, true ) );
		$this->assertSame( $canonical, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		$this->assertSame( $forged, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
		$this->assertSame( 'Trusted host', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertInstanceOf( Action_Context::class, $context );
		$this->assertSame( $canonical, $context->source_url );
		$this->assertSame( $forged, $context->details->reported_url );

		$content = (string) get_post_field( 'post_content', $submission_id );
		$this->assertStringContainsString( '<strong>Page URL:</strong><br><a href="' . esc_url( $canonical ) . '">', $content );
		$this->assertStringContainsString( '<strong>Browser-reported URL (untrusted):</strong><br>' . esc_html( $forged ), $content );
		$this->assertStringNotContainsString( '<a href="' . esc_url( $forged ) . '"', $content );
	}

	public function test_host_form_or_embed_mismatch_fails_closed_without_promoting_reported_url(): void {
		$form_id       = $this->create_form();
		$other_form_id = $this->create_form( 'Other form' );
		$host_id       = $this->create_host( $other_form_id, 'Mismatched host' );
		$forged        = esc_url_raw( (string) get_permalink( $host_id ) ) . '?pretend=match#fake';

		$before   = $this->submission_count();
		$response = $this->submit( $form_id, 'mismatched-embed', $forged, $host_id, self::EMBED_ID, false );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pwforms_render_generation_conflict', $response->get_data()['code'] );
		$this->assertSame( $before, $this->submission_count() );
	}

	public function test_legitimate_embed_persists_canonical_identity_through_response_completion(): void {
		$form_id  = $this->create_form( 'Multi-page provenance', true );
		$host_id  = $this->create_host( $form_id, 'Legitimate multi-page host' );
		$reported = esc_url_raw( (string) get_permalink( $host_id ) ) . '?utm_source=test#form';
		$context  = null;

		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, object $result, Action_Context $action_context ) use ( &$context ): void {
				unset( $type, $config, $result );
				$context = $action_context;
			},
			10,
			4
		);

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, $host_id, self::EMBED_ID ),
				'source_url'       => $reported,
				'source_id'        => $host_id,
				'embed_id'         => self::EMBED_ID,
			)
		);

		$response    = rest_do_request( $request );
		$data        = $response->get_data();
		$response_id = (int) $data['response_id'];

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $form_id, (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_FORM_ID, true ) );
		$this->assertSame( $host_id, (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( self::EMBED_ID, get_post_meta( $response_id, Meta_Keys::SUBMISSION_EMBED_ID, true ) );
		$this->assertSame( esc_url_raw( (string) get_permalink( $host_id ) ), get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		$this->assertSame( $reported, get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
		$this->assertSame( 'Legitimate multi-page host', get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );

		$token = (string) $data['token'];
		$this->save_response_page( $response_id, $token, 0, array( 'name' => 'Multi-page Ada' ) );
		$this->save_response_page( $response_id, $token, 1, array( 'email' => 'ada@example.org' ) );

		$complete = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $response_id . '/complete' );
		$complete->set_header( 'X-PWForms-Token', $token );
		$complete->set_body_params(
			array(
				'source_id'  => 999999,
				'embed_id'   => '60000000-0000-4000-8000-000000000099',
				'source_url' => 'https://attacker.example/completion/',
			)
		);

		$completed = rest_do_request( $complete );
		$canonical = esc_url_raw( (string) get_permalink( $host_id ) );
		$content   = (string) get_post_field( 'post_content', $response_id );

		$this->assertSame( 200, $completed->get_status() );
		$this->assertSame( 'publish', get_post_status( $response_id ) );
		$this->assertSame( $host_id, (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( self::EMBED_ID, get_post_meta( $response_id, Meta_Keys::SUBMISSION_EMBED_ID, true ) );
		$this->assertSame( $canonical, get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		$this->assertSame( $reported, get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
		$this->assertInstanceOf( Action_Context::class, $context );
		$this->assertSame( $canonical, $context->source_url );
		$this->assertSame( $reported, $context->details->reported_url );
		$this->assertStringContainsString( '<a href="' . esc_url( $canonical ) . '">', $content );
		$this->assertStringContainsString( esc_html( $reported ), $content );
		$this->assertStringNotContainsString( '<a href="' . esc_url( $reported ) . '"', $content );
	}

	public function test_response_service_rejects_unavailable_forms_before_creating_a_draft(): void {
		$service = Plugin::instance()->get_service( 'response' );
		$this->assertInstanceOf( Response_Service::class, $service );

		$draft_form = $this->create_form( 'Draft form' );
		wp_update_post(
			array(
				'ID'          => $draft_form,
				'post_status' => 'draft',
			)
		);
		$wrong_type = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$before     = $this->draft_response_count();

		foreach ( array( $draft_form, $wrong_type, 999999 ) as $invalid_form_id ) {
			try {
				$service->create_draft( (int) $invalid_form_id, 'https://browser.example/' );
				$this->fail( 'Unavailable form created a response draft.' );
			} catch ( InvalidArgumentException $exception ) {
				$this->assertStringContainsString( 'not available', $exception->getMessage() );
			}
		}

		$this->assertSame( $before, $this->draft_response_count() );
	}

	public function test_response_service_re_resolves_forged_provenance_object(): void {
		$form_id = $this->create_form();
		$service = Plugin::instance()->get_service( 'response' );
		$this->assertInstanceOf( Response_Service::class, $service );
		$forged = new Source_Provenance(
			$form_id,
			999999,
			self::EMBED_ID,
			'https://attacker.example/canonical/',
			'Forged trusted title',
			'https://attacker.example/reported/'
		);

		$draft       = $service->create_draft(
			$form_id,
			'https://browser.example/reported/',
			'',
			'',
			0,
			'',
			$forged
		);
		$response_id = (int) $draft['response_id'];

		$this->assertSame( 0, (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( '', get_post_meta( $response_id, Meta_Keys::SUBMISSION_EMBED_ID, true ) );
		$this->assertSame( '', get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		$this->assertSame( '', get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertSame( 'https://browser.example/reported/', get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
	}

	public function test_submission_service_re_resolves_forged_provenance_object(): void {
		$form_id = $this->create_form();
		$forged  = new Source_Provenance(
			$form_id,
			999999,
			'7',
			'https://attacker.example/canonical/',
			'Forged trusted title',
			'https://attacker.example/reported/'
		);
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );

		$result        = $service->submit(
			$form_id,
			array( 'name' => 'forged-service-object' ),
			'https://browser.example/reported/',
			0,
			'',
			array(),
			null,
			$forged
		);
		$submission_id = $this->submission_id_for( 'forged-service-object' );

		$this->assertIsArray( $result );
		$this->assertSame( 0, (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( '', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		$this->assertSame( '', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertSame( 'https://browser.example/reported/', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
	}

	public function test_legacy_embed_without_embed_id_populates_page_title_and_url_in_submission_and_email(): void {
		$form_id = $this->create_form( 'Legacy provenance form' );
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		$host_id   = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Legacy Contact Page',
				'post_content' => sprintf( '<!-- wp:pwforms/form {"formId":%d} /-->', $form_id ),
			)
		);
		$canonical = esc_url_raw( (string) get_permalink( $host_id ) );
		$reported  = $canonical . '?utm_source=legacy#top';
		$mails     = array();
		add_filter(
			'wp_mail',
			static function ( array $email ) use ( &$mails ): array {
				$mails[] = $email;
				return $email;
			}
		);

		$html      = $this->render_host_block( $host_id, array( 'formId' => $form_id ) );
		$source_id = $this->attr_from( $html, 'data-pwforms-source-id' );
		$embed_id  = $this->attr_from( $html, 'data-pwforms-embed-id' );
		$token     = $this->attr_from( $html, 'data-pwforms-generation-token' );

		$this->assertSame( (string) $host_id, $source_id );
		$this->assertSame( '', $embed_id );
		$this->assertNotSame( '', $token );

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $token,
				'values'           => array( 'name' => 'legacy-direct-provenance' ),
				'source_url'       => $reported,
				'source_id'        => (int) $source_id,
				'embed_id'         => '',
			)
		);
		$response      = rest_do_request( $request );
		$submission_id = $this->submission_id_for( 'legacy-direct-provenance' );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $host_id, (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( '', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMBED_ID, true ) );
		$this->assertSame( 'Legacy Contact Page', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertSame( $canonical, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		$this->assertSame( $reported, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
		$this->assertCount( 1, $mails );
		$this->assertStringContainsString( '<strong>Page Title:</strong><br>Legacy Contact Page', $mails[0]['message'] );
		$this->assertStringContainsString( '<strong>Page URL:</strong><br><a href="' . esc_url( $canonical ) . '">', $mails[0]['message'] );
		$this->assertStringContainsString( '<strong>Browser-reported URL (untrusted):</strong><br>' . esc_html( $reported ), $mails[0]['message'] );

		$multi_form = $this->create_form( 'Legacy multi-page form', true );
		update_post_meta( $multi_form, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		$multi_host      = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Legacy Multi-Page Host',
				'post_content' => sprintf( '<!-- wp:pwforms/form {"formId":%d} /-->', $multi_form ),
			)
		);
		$multi_canonical = esc_url_raw( (string) get_permalink( $multi_host ) );
		$multi_reported  = $multi_canonical . '?step=start';
		$multi_html      = $this->render_host_block( $multi_host, array( 'formId' => $multi_form ) );
		$multi_token     = $this->attr_from( $multi_html, 'data-pwforms-generation-token' );

		$create = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$create->set_body_params(
			array(
				'form_id'          => $multi_form,
				'generation_token' => $multi_token,
				'source_url'       => $multi_reported,
				'source_id'        => $multi_host,
				'embed_id'         => '',
			)
		);
		$created     = rest_do_request( $create );
		$response_id = (int) $created->get_data()['response_id'];
		$resp_token  = (string) $created->get_data()['token'];

		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( $multi_host, (int) get_post_meta( $response_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( 'Legacy Multi-Page Host', get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertSame( $multi_canonical, get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );

		$this->save_response_page( $response_id, $resp_token, 0, array( 'name' => 'Legacy Multi Ada' ) );
		$this->save_response_page( $response_id, $resp_token, 1, array( 'email' => 'ada@example.org' ) );
		$complete = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $response_id . '/complete' );
		$complete->set_header( 'X-PWForms-Token', $resp_token );
		$completed = rest_do_request( $complete );

		$this->assertSame( 200, $completed->get_status() );
		$this->assertCount( 2, $mails );
		$this->assertStringContainsString( '<strong>Page Title:</strong><br>Legacy Multi-Page Host', $mails[1]['message'] );
		$this->assertStringContainsString( '<strong>Page URL:</strong><br><a href="' . esc_url( $multi_canonical ) . '">', $mails[1]['message'] );
	}

	public function test_template_part_or_injected_embed_on_singular_page_populates_provenance_and_fails_closed_when_tampered(): void {
		$form_id = $this->create_form( 'Template part form' );
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		$host_id    = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Injected Template Host',
				'post_content' => '<p>Body content without a saved form block.</p>',
			)
		);
		$other_host = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Other Page',
				'post_content' => '<p>Other page.</p>',
			)
		);
		$canonical  = esc_url_raw( (string) get_permalink( $host_id ) );
		$mails      = array();
		add_filter(
			'wp_mail',
			static function ( array $email ) use ( &$mails ): array {
				$mails[] = $email;
				return $email;
			}
		);

		$form_block = Plugin::instance()->get_service( 'form_block' );
		$this->assertInstanceOf( Form_Block::class, $form_block );

		try {
			$this->go_to( get_permalink( $host_id ) );
			unset( $GLOBALS['post'] );

			// Even when rendered outside The Loop with a template-part embedId, the
			// page ID and URL resolve via a signed rendered_host generation token.
			$html      = $form_block->render_callback(
				array(
					'formId'  => $form_id,
					'embedId' => '61000000-0000-4000-8000-000000000001',
				)
			);
			$source_id = $this->attr_from( $html, 'data-pwforms-source-id' );
			$embed_id  = $this->attr_from( $html, 'data-pwforms-embed-id' );
			$token     = $this->attr_from( $html, 'data-pwforms-generation-token' );

			$this->assertSame( (string) $host_id, $source_id );
			$this->assertSame( '', $embed_id );
			$this->assertNotSame( '', $token );

			$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
			$request->set_body_params(
				array(
					'form_id'          => $form_id,
					'generation_token' => $token,
					'values'           => array( 'name' => 'template-part-submit' ),
					'source_url'       => $canonical . '#footer-form',
					'source_id'        => $host_id,
					'embed_id'         => '',
				)
			);
			$response      = rest_do_request( $request );
			$submission_id = $this->submission_id_for( 'template-part-submit' );

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( 'Injected Template Host', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
			$this->assertSame( $canonical, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
			$this->assertCount( 1, $mails );
			$this->assertStringContainsString( '<strong>Page Title:</strong><br>Injected Template Host', $mails[0]['message'] );
			$this->assertStringContainsString( '<strong>Page URL:</strong><br><a href="' . esc_url( $canonical ) . '">', $mails[0]['message'] );

			// Swapping source_id to another public post fails verification with 409.
			$tampered = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
			$tampered->set_body_params(
				array(
					'form_id'          => $form_id,
					'generation_token' => $token,
					'values'           => array( 'name' => 'tampered-source-id' ),
					'source_id'        => $other_host,
					'embed_id'         => '',
				)
			);
			$this->assertSame( 409, rest_do_request( $tampered )->get_status() );

			// Making the host non-public or password-protected invalidates the rendered_host token.
			wp_update_post( array( 'ID' => $host_id, 'post_status' => 'draft' ) );
			$this->assertSame( 409, rest_do_request( $request )->get_status() );
			wp_update_post(
				array(
					'ID'            => $host_id,
					'post_status'   => 'publish',
					'post_password' => 'protected',
				)
			);
			$this->assertSame( 409, rest_do_request( $request )->get_status() );

			// An overriding embed not matching host post_content still fails closed.
			wp_update_post(
				array(
					'ID'            => $host_id,
					'post_status'   => 'publish',
					'post_password' => '',
				)
			);
			$overriding_html = $form_block->render_callback(
				array(
					'formId'           => $form_id,
					'embedId'          => '61000000-0000-4000-8000-000000000002',
					'overrideRedirect' => true,
					'redirectUrl'      => 'https://example.org/override/',
				)
			);
			$this->assertStringContainsString( 'data-pwforms-form-unavailable', $overriding_html );

			// Duplicate UUIDs inside host post_content still fail closed.
			$dup = '<!-- wp:pwforms/form {"formId":' . $form_id . ',"embedId":"61000000-0000-4000-8000-000000000003"} /-->';
			wp_update_post(
				array(
					'ID'           => $host_id,
					'post_content' => $dup . $dup,
				)
			);
			$dup_html = $form_block->render_callback(
				array(
					'formId'  => $form_id,
					'embedId' => '61000000-0000-4000-8000-000000000003',
				)
			);
			$this->assertStringContainsString( 'data-pwforms-form-unavailable', $dup_html );
		} finally {
			$this->go_to( '/' );
		}
	}

	public function test_archive_and_search_queries_do_not_attribute_template_part_form_to_loop_post(): void {
		$form_id    = $this->create_form( 'Archive footer form' );
		$post_id    = self::factory()->post->create(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Loop News Item',
				'post_content' => '<p>Search loop item without any embedded form.</p>',
			)
		);
		$form_block = Plugin::instance()->get_service( 'form_block' );
		$this->assertInstanceOf( Form_Block::class, $form_block );

		try {
			$this->go_to( home_url( '/?s=Loop+News+Item' ) );
			$this->assertTrue( is_search() );
			$GLOBALS['post'] = get_post( $post_id );
			setup_postdata( $GLOBALS['post'] );

			$html      = $form_block->render_callback( array( 'formId' => $form_id ) );
			$source_id = $this->attr_from( $html, 'data-pwforms-source-id' );
			$token     = $this->attr_from( $html, 'data-pwforms-generation-token' );

			$this->assertSame( '', $source_id );
			$this->assertNotSame( '', $token );

			$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
			$request->set_body_params(
				array(
					'form_id'          => $form_id,
					'generation_token' => $token,
					'values'           => array( 'name' => 'archive-loop-submit' ),
					'source_url'       => home_url( '/?s=Loop+News+Item' ),
				)
			);
			$response      = rest_do_request( $request );
			$submission_id = $this->submission_id_for( 'archive-loop-submit' );

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( 0, (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
			$this->assertSame( '', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
			$this->assertSame( '', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		} finally {
			wp_reset_postdata();
			$this->go_to( '/' );
		}
	}

	/** @param array<string, mixed> $attributes Block attributes. */
	private function render_host_block( int $host_id, array $attributes ): string {
		$form_block = Plugin::instance()->get_service( 'form_block' );
		$this->assertInstanceOf( Form_Block::class, $form_block );

		$GLOBALS['post'] = get_post( $host_id );
		setup_postdata( $GLOBALS['post'] );
		try {
			return $form_block->render_callback( $attributes );
		} finally {
			wp_reset_postdata();
		}
	}

	private function attr_from( string $html, string $attr ): string {
		$pattern = '/' . preg_quote( $attr, '/' ) . '="([^"]+)"/';
		return 1 === preg_match( $pattern, $html, $matches )
			? html_entity_decode( $matches[1], ENT_QUOTES )
			: '';
	}

	private function submit( int $form_id, string $marker, string $source_url, int $source_id, string $embed_id, bool $valid_placement = true ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$params  = array(
			'form_id'    => $form_id,
			'values'     => array( 'name' => $marker ),
			'source_url' => $source_url,
			'source_id'  => $source_id,
			'embed_id'   => $embed_id,
		);
		if ( $valid_placement ) {
			$params['generation_token'] = $this->rendered_generation_token( $form_id, $source_id, $embed_id );
		}
		$request->set_body_params( $params );

		return rest_do_request( $request );
	}

	private function create_form( string $title = 'Provenance form', bool $multi_page = false ): int {
		$content = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->';
		if ( $multi_page ) {
			$content = '<!-- wp:pwforms/page {"pageIndex":0} -->' . $content . '<!-- /wp:pwforms/page -->'
				. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /--><!-- /wp:pwforms/page -->';
		}

		return self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
	}

	private function create_host( int $form_id, string $title ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => sprintf( '<!-- wp:pwforms/form {"formId":%d,"embedId":"%s"} /-->', $form_id, self::EMBED_ID ),
			)
		);
	}

	private function save_response_page( int $response_id, string $token, int $page_index, array $values ): void {
		$request = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $response_id );
		$request->set_header( 'X-PWForms-Token', $token );
		$request->set_body_params(
			array(
				'page_index' => $page_index,
				'values'     => $values,
			)
		);

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	private function draft_response_count(): int {
		return count(
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => 'draft',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);
	}

	private function submission_count(): int {
		return count(
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);
	}

	private function submission_id_for( string $marker ): int {
		$ids = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			$payload = get_post_meta( (int) $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
			if ( is_array( $payload ) && ( $payload['name'] ?? null ) === $marker ) {
				return (int) $id;
			}
		}

		$this->fail( 'Expected provenance submission was not stored.' );
	}
}
