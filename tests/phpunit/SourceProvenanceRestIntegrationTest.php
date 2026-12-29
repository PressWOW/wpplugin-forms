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
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Source_Provenance;
use PressWOW\Forms\Services\Submission_Service;

/**
 * @covers \PressWOW\Forms\REST\Submission_Controller
 * @covers \PressWOW\Forms\REST\Response_Controller
 * @covers \PressWOW\Forms\Services\Submission_Service
 */
final class SourceProvenanceRestIntegrationTest extends Integration_Test_Case {

	private const EMBED_ID = '60000000-0000-4000-8000-000000000001';

	public function set_up(): void {
		parent::set_up();
		$this->capture_wp_mail();
	}

	public function tear_down(): void {
		wp_reset_postdata();
		parent::tear_down();
	}

	public function test_forged_browser_url_cannot_replace_validated_embed_provenance_and_mismatch_fails_closed(): void {
		$form_id = $this->make_form();
		$host_id = $this->create_landing_page( $form_id, array( 'embedId' => self::EMBED_ID ), array( 'post_title' => 'Trusted host' ) );
		$forged  = 'https://attacker.example/official?campaign=trusted#frag';
		$context = null;
		$this->track_filter( 'pwforms_action_run', static function ( string $t, array $c, object $r, Action_Context $ctx ) use ( &$context ): void { $context = $ctx; }, 10, 4 );

		$res = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/submissions',
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, $host_id, self::EMBED_ID ),
				'values'           => array( 'name' => 'forged-valid-embed' ),
				'source_url'       => $forged,
				'source_id'        => $host_id,
				'embed_id'         => self::EMBED_ID,
			)
		);
		$sub_id    = $this->submission_id_for( 'forged-valid-embed' );
		$canonical = esc_url_raw( (string) get_permalink( $host_id ) );

		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( $host_id, (int) get_post_meta( $sub_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( self::EMBED_ID, get_post_meta( $sub_id, Meta_Keys::SUBMISSION_EMBED_ID, true ) );
		$this->assertSame( $canonical, get_post_meta( $sub_id, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		$this->assertSame( $forged, get_post_meta( $sub_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
		$this->assertSame( 'Trusted host', get_post_meta( $sub_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertInstanceOf( Action_Context::class, $context );
		$this->assertSame( $canonical, $context->source_url );
		$this->assertSame( $forged, $context->details->reported_url );

		$content = (string) get_post_field( 'post_content', $sub_id );
		$this->assertStringContainsString( '<a href="' . esc_url( $canonical ) . '">', $content );
		$this->assertStringNotContainsString( '<a href="' . esc_url( $forged ) . '"', $content );

		// Host/form mismatch fails closed with 409 even when a valid token for $host_id is supplied.
		$other_host = $this->create_landing_page( $this->make_form( 'Other' ), array( 'embedId' => self::EMBED_ID ) );
		$mismatch   = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/submissions',
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, $host_id, self::EMBED_ID ),
				'values'           => array( 'name' => 'mismatch' ),
				'source_id'        => $other_host,
				'embed_id'         => self::EMBED_ID,
			)
		);
		$this->assertSame( 409, $mismatch->get_status() );
		$this->assertSame( 'pwforms_render_generation_conflict', $mismatch->get_data()['code'] );
	}

	public function test_legitimate_embed_persists_canonical_identity_through_response_completion(): void {
		$form_id  = $this->make_form( 'Multi-page provenance', true );
		$host_id  = $this->create_landing_page( $form_id, array( 'embedId' => self::EMBED_ID ), array( 'post_title' => 'Multi-page host' ) );
		$reported = esc_url_raw( (string) get_permalink( $host_id ) ) . '?utm_source=test#form';
		$context  = null;
		$this->track_filter( 'pwforms_action_run', static function ( string $t, array $c, object $r, Action_Context $ctx ) use ( &$context ): void { $context = $ctx; }, 10, 4 );

		$created = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/responses',
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, $host_id, self::EMBED_ID ),
				'source_url'       => $reported,
				'source_id'        => $host_id,
				'embed_id'         => self::EMBED_ID,
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$rid     = (int) $created->get_data()['response_id'];
		$headers = array( 'X-PWForms-Token' => (string) $created->get_data()['token'] );

		$this->assertSame( 200, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $rid, array( 'page_index' => 0, 'values' => array( 'name' => 'Ada' ) ), $headers )->get_status() );
		$this->assertSame( 200, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $rid, array( 'page_index' => 1, 'values' => array( 'email' => 'ada@example.org' ) ), $headers )->get_status() );

		$completed = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/responses/' . $rid . '/complete',
			array( 'source_id' => 999999, 'embed_id' => '60000000-0000-4000-8000-000000000099', 'source_url' => 'https://attacker.example/completion/' ),
			$headers
		);
		$canonical = esc_url_raw( (string) get_permalink( $host_id ) );

		$this->assertSame( 200, $completed->get_status() );
		$this->assertSame( $host_id, (int) get_post_meta( $rid, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( $canonical, get_post_meta( $rid, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		$this->assertSame( $reported, get_post_meta( $rid, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
		$this->assertInstanceOf( Action_Context::class, $context );
		$this->assertSame( $canonical, $context->source_url );
	}

	public function test_services_reject_unavailable_forms_and_re_resolve_forged_provenance_dtos(): void {
		$service = Plugin::instance()->get_service( 'submission' );
		$this->assertInstanceOf( Submission_Service::class, $service );

		$draft_form = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->', array(), array( 'post_status' => 'draft' ) );
		$wrong_type = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		foreach ( array( $draft_form, $wrong_type, 999999 ) as $invalid_id ) {
			$err = $service->create_draft( $invalid_id, 'https://browser.example/' );
			$this->assertWPError( $err );
			$this->assertSame( 'pwforms_invalid_form', $err->get_error_code() );
		}

		$form_id = $this->make_form();
		$forged  = new Source_Provenance( $form_id, 999999, self::EMBED_ID, 'https://attacker.example/canonical/', 'Forged title', 'https://attacker.example/reported/' );

		$draft = $service->create_draft( $form_id, 'https://browser.example/reported/', '', '', 0, '', $forged );
		$rid   = (int) $draft['response_id'];
		$this->assertSame( 0, (int) get_post_meta( $rid, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( '', get_post_meta( $rid, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
		$this->assertSame( 'https://browser.example/reported/', get_post_meta( $rid, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );

		$sub_service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
		$this->assertIsArray( $sub_service->submit( $form_id, array( 'name' => 'forged-dto' ), 'https://browser.example/reported/', 0, '', array(), null, $forged ) );
		$sid = $this->submission_id_for( 'forged-dto' );
		$this->assertSame( 0, (int) get_post_meta( $sid, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( '', get_post_meta( $sid, Meta_Keys::SUBMISSION_PAGE_URL, true ) );
	}

	public function test_legacy_no_uuid_embed_and_template_part_singular_and_archive_provenance(): void {
		$form_id   = $this->make_form( 'Legacy provenance form' );
		$host_id   = $this->create_landing_page( $form_id, array(), array( 'post_title' => 'Legacy Contact Page' ) );
		$canonical = esc_url_raw( (string) get_permalink( $host_id ) );
		$reported  = $canonical . '?utm_source=legacy#top';

		$form_block = Plugin::instance()->get_service( 'form_block' );
		$this->assertInstanceOf( Form_Block::class, $form_block );

		// Legacy embed without embedId.
		$GLOBALS['post'] = get_post( $host_id );
		setup_postdata( $GLOBALS['post'] );
		try {
			$html = $form_block->render_callback( array( 'formId' => $form_id ) );
		} finally {
			wp_reset_postdata();
		}
		$this->assertSame( (string) $host_id, $this->attr_from( $html, 'data-pwforms-source-id' ) );
		$this->assertSame( '', $this->attr_from( $html, 'data-pwforms-embed-id' ) );
		$token = $this->attr_from( $html, 'data-pwforms-generation-token' );

		$res = $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $form_id, 'generation_token' => $token, 'values' => array( 'name' => 'legacy-direct' ), 'source_url' => $reported, 'source_id' => $host_id, 'embed_id' => '' ) );
		$this->assertSame( 200, $res->get_status() );
		$sid = $this->submission_id_for( 'legacy-direct' );
		$this->assertSame( 'Legacy Contact Page', get_post_meta( $sid, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertStringContainsString( '<strong>Page Title:</strong><br>Legacy Contact Page', (string) $this->captured_mails()[0]['message'] );

		// Template-part injected embed on singular page vs archive/search loop.
		$injected_host = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Injected Host', 'post_content' => '<p>Body</p>' ) );
		$other_host    = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Other', 'post_content' => '<p>Other</p>' ) );
		$inj_canonical = esc_url_raw( (string) get_permalink( $injected_host ) );

		try {
			$this->go_to( get_permalink( $injected_host ) );
			unset( $GLOBALS['post'] );
			$inj_html  = $form_block->render_callback( array( 'formId' => $form_id, 'embedId' => '61000000-0000-4000-8000-000000000001' ) );
			$inj_token = $this->attr_from( $inj_html, 'data-pwforms-generation-token' );
			$this->assertSame( (string) $injected_host, $this->attr_from( $inj_html, 'data-pwforms-source-id' ) );

			$ok = $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $form_id, 'generation_token' => $inj_token, 'values' => array( 'name' => 'tpl-submit' ), 'source_id' => $injected_host, 'embed_id' => '' ) );
			$this->assertSame( 200, $ok->get_status() );
			$this->assertSame( $inj_canonical, get_post_meta( $this->submission_id_for( 'tpl-submit' ), Meta_Keys::SUBMISSION_PAGE_URL, true ) );

			// Swapping source_id or making host draft/password-gated fails with 409.
			$this->assertSame( 409, $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $form_id, 'generation_token' => $inj_token, 'values' => array( 'name' => 'swap' ), 'source_id' => $other_host, 'embed_id' => '' ) )->get_status() );
			wp_update_post( array( 'ID' => $injected_host, 'post_password' => 'protected' ) );
			$this->assertSame( 409, $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $form_id, 'generation_token' => $inj_token, 'values' => array( 'name' => 'pw' ), 'source_id' => $injected_host, 'embed_id' => '' ) )->get_status() );

			// Overriding template-part embed not matching host post_content fails closed.
			wp_update_post( array( 'ID' => $injected_host, 'post_password' => '' ) );
			$this->assertStringContainsString( 'data-pwforms-form-unavailable', $form_block->render_callback( array( 'formId' => $form_id, 'embedId' => '61000000-0000-4000-8000-000000000002', 'overrideRedirect' => true, 'redirectUrl' => 'https://example.org/x/' ) ) );

			// Search/archive loop post must not be attributed as host.
			$loop_post = (int) self::factory()->post->create( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Loop News Item', 'post_content' => '<p>Item</p>' ) );
			$this->go_to( home_url( '/?s=Loop+News+Item' ) );
			$GLOBALS['post'] = get_post( $loop_post );
			setup_postdata( $GLOBALS['post'] );
			$arch_html = $form_block->render_callback( array( 'formId' => $form_id ) );
			$this->assertSame( '', $this->attr_from( $arch_html, 'data-pwforms-source-id' ) );
		} finally {
			wp_reset_postdata();
			$this->go_to( '/' );
		}
	}

	private function attr_from( string $html, string $attr ): string {
		return 1 === preg_match( '/' . preg_quote( $attr, '/' ) . '="([^"]+)"/', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : '';
	}

	private function make_form( string $title = 'Provenance form', bool $multi_page = false ): int {
		$content = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->';
		if ( $multi_page ) {
			$content = '<!-- wp:pwforms/page {"pageIndex":0} -->' . $content . '<!-- /wp:pwforms/page -->'
				. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /--><!-- /wp:pwforms/page -->';
		}
		return $this->create_form( $content, array(), array( 'post_title' => $title ) );
	}

	private function submission_id_for( string $marker ): int {
		foreach ( get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids' ) ) as $id ) {
			$payload = get_post_meta( (int) $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
			if ( is_array( $payload ) && ( $payload['name'] ?? null ) === $marker ) {
				return (int) $id;
			}
		}
		$this->fail( 'Expected provenance submission was not stored: ' . $marker );
	}
}
