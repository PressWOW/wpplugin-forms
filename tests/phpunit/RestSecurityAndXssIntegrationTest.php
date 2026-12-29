<?php
/**
 * REST capability matrix, cookie-auth CSRF/nonce, and stored/reflected XSS integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Submission_Details;
use PressWOW\Forms\Services\Submission_Service;

final class RestSecurityAndXssIntegrationTest extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->capture_wp_mail();
		$this->as_user( 0 );
	}

	/** @dataProvider capability_matrix_provider */
	public function test_rest_capability_matrix_enforces_least_privilege(
		string $role,
		bool $can_list_forms,
		bool $can_read_other_form,
		bool $can_read_own_form,
		bool $can_inspect_or_delete_submissions
	): void {
		$admin_id   = $this->create_user_with_role( 'administrator' );
		$other_form = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			array(),
			array( 'post_author' => $admin_id, 'post_title' => 'Admin Form' )
		);

		$user_id  = 'anonymous' === $role ? 0 : $this->create_user_with_role( $role );
		$own_form = $user_id > 0
			? $this->create_form(
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
				array(),
				array( 'post_author' => $user_id, 'post_title' => 'Own Form' )
			)
			: $other_form;

		// Seed one real submission anonymously so it exists before switching roles.
		$this->as_user( 0 );
		$this->assertSame(
			200,
			$this->dispatch_rest(
				'POST',
				'/pwforms/v1/submissions',
				array( 'form_id' => $other_form, 'generation_token' => $this->rendered_generation_token( $other_form, 0, '' ), 'values' => array( 'name' => 'Visitor' ) )
			)->get_status()
		);
		$sub_id = (int) get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'posts_per_page' => 1, 'fields' => 'ids' ) )[0];

		$this->as_user( $user_id );
		$denied = array( 401, 403 );

		// GET /pwforms/v1/forms (requires edit_posts).
		$forms_res = $this->dispatch_rest( 'GET', '/pwforms/v1/forms' );
		$can_list_forms
			? $this->assertSame( 200, $forms_res->get_status(), "{$role}: GET /forms" )
			: $this->assertContains( $forms_res->get_status(), $denied, "{$role}: GET /forms" );

		// POST /pwforms/v1/forms/field-descriptors (requires edit_posts).
		$desc_res = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/forms/field-descriptors',
			array( 'fields' => array( array( 'name' => 'pwforms/textfield', 'label' => 'Name', 'inputType' => 'text', 'fieldKey' => 'name' ) ) )
		);
		$can_list_forms
			? $this->assertSame( 200, $desc_res->get_status(), "{$role}: POST /forms/field-descriptors" )
			: $this->assertContains( $desc_res->get_status(), $denied, "{$role}: POST /forms/field-descriptors" );

		// GET /pwforms/v1/forms/{id} (requires edit_post on that specific form).
		$other_form_res = $this->dispatch_rest( 'GET', '/pwforms/v1/forms/' . $other_form );
		$can_read_other_form
			? $this->assertSame( 200, $other_form_res->get_status(), "{$role}: GET other form" )
			: $this->assertContains( $other_form_res->get_status(), $denied, "{$role}: GET other form" );

		if ( $user_id > 0 ) {
			$own_form_res = $this->dispatch_rest( 'GET', '/pwforms/v1/forms/' . $own_form );
			$can_read_own_form
				? $this->assertSame( 200, $own_form_res->get_status(), "{$role}: GET own form" )
				: $this->assertContains( $own_form_res->get_status(), $denied, "{$role}: GET own form" );
		}

		// GET & DELETE /wp/v2/pwforms_submission (requires manage_options).
		$list_sub = $this->dispatch_rest( 'GET', '/wp/v2/pwforms_submission' );
		$can_inspect_or_delete_submissions
			? $this->assertSame( 200, $list_sub->get_status(), "{$role}: GET submissions" )
			: $this->assertContains( $list_sub->get_status(), $denied, "{$role}: GET submissions" );

		// POST / PUT / PATCH /wp/v2/pwforms_submission are ALWAYS 403 rest_submission_immutable (even for admin).
		$create_sub = $this->dispatch_rest( 'POST', '/wp/v2/pwforms_submission', array( 'status' => 'publish', 'title' => 'Forged' ) );
		$this->assertSame( 403, $create_sub->get_status(), "{$role}: POST submission" );
		$this->assertSame( 'rest_submission_immutable', $create_sub->get_data()['code'] );

		foreach ( array( 'PUT', 'PATCH' ) as $verb ) {
			$mutate = $this->dispatch_rest( $verb, '/wp/v2/pwforms_submission/' . $sub_id, array( 'title' => 'Tampered' ) );
			$this->assertSame( 403, $mutate->get_status(), "{$role}: {$verb} submission" );
			$this->assertSame( 'rest_submission_immutable', $mutate->get_data()['code'] );
		}

		$del_sub = $this->dispatch_rest( 'DELETE', '/wp/v2/pwforms_submission/' . $sub_id, array(), array(), array( 'force' => true ) );
		$can_inspect_or_delete_submissions
			? $this->assertSame( 200, $del_sub->get_status(), "{$role}: DELETE submission" )
			: $this->assertContains( $del_sub->get_status(), $denied, "{$role}: DELETE submission" );
	}

	/** @return array<string, array{string, bool, bool, bool, bool}> */
	public static function capability_matrix_provider(): array {
		return array(
			'anonymous'     => array( 'anonymous', false, false, false, false ),
			'subscriber'    => array( 'subscriber', false, false, false, false ),
			'contributor'   => array( 'contributor', true, false, false, false ),
			'author'        => array( 'author', true, false, true, false ),
			'editor'        => array( 'editor', true, true, true, false ),
			'administrator' => array( 'administrator', true, true, true, true ),
		);
	}

	public function test_public_endpoints_accept_valid_token_anonymously_and_reject_missing_or_forged_token(): void {
		$single = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' );
		$multi  = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textarea {"fieldKey":"msg","label":"Message"} /--><!-- /wp:pwforms/page -->'
		);

		$this->as_user( 0 );
		$this->assertSame( 409, $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $single, 'values' => array( 'name' => 'Anon' ) ) )->get_status() );
		$this->assertSame( 409, $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $single, 'generation_token' => 'forged.token', 'values' => array( 'name' => 'Anon' ) ) )->get_status() );
		$this->assertSame( 200, $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $single, 'generation_token' => $this->rendered_generation_token( $single, 0, '' ), 'values' => array( 'name' => 'Anon' ) ) )->get_status() );

		$this->assertSame( 409, $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi ) )->get_status() );
		$this->assertSame( 409, $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi, 'generation_token' => 'forged.token' ) )->get_status() );
		$this->assertSame( 201, $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi, 'generation_token' => $this->rendered_generation_token( $multi, 0, '' ) ) )->get_status() );
	}

	public function test_cookie_authenticated_rest_requests_enforce_csrf_nonce(): void {
		$admin_id           = $this->create_user_with_role( 'administrator' );
		$prev_cookie_flag   = $GLOBALS['wp_rest_auth_cookie'] ?? null;
		$prev_server_nonce  = $_SERVER['HTTP_X_WP_NONCE'] ?? null;
		$prev_request_nonce = $_REQUEST['_wpnonce'] ?? null;

		try {
			$GLOBALS['wp_rest_auth_cookie'] = true;

			// Missing nonce strips cookie-authenticated user so protected route returns 401/403.
			$this->as_user( $admin_id );
			unset( $_SERVER['HTTP_X_WP_NONCE'], $_REQUEST['_wpnonce'] );
			$auth_missing = rest_cookie_check_errors( null );
			$this->assertNotWPError( $auth_missing );
			$this->assertSame( 0, get_current_user_id() );
			$this->assertContains( $this->dispatch_rest( 'GET', '/pwforms/v1/forms' )->get_status(), array( 401, 403 ) );

			// Invalid nonce returns 403 rest_cookie_invalid_nonce.
			$this->as_user( $admin_id );
			$_SERVER['HTTP_X_WP_NONCE'] = 'invalid-nonce-value';
			$auth_invalid               = rest_cookie_check_errors( null );
			$this->assertWPError( $auth_invalid );
			$this->assertSame( 'rest_cookie_invalid_nonce', $auth_invalid->get_error_code() );
			$this->assertSame( 403, $auth_invalid->get_error_data()['status'] );

			// Valid wp_rest nonce preserves authentication and succeeds with 200.
			$this->as_user( $admin_id );
			$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
			$this->assertTrue( rest_cookie_check_errors( null ) );
			$this->assertSame( 200, $this->dispatch_rest( 'GET', '/pwforms/v1/forms' )->get_status() );
		} finally {
			if ( null === $prev_cookie_flag ) {
				unset( $GLOBALS['wp_rest_auth_cookie'] );
			} else {
				$GLOBALS['wp_rest_auth_cookie'] = $prev_cookie_flag;
			}
			if ( null === $prev_server_nonce ) {
				unset( $_SERVER['HTTP_X_WP_NONCE'] );
			} else {
				$_SERVER['HTTP_X_WP_NONCE'] = $prev_server_nonce;
			}
			if ( null === $prev_request_nonce ) {
				unset( $_REQUEST['_wpnonce'] );
			} else {
				$_REQUEST['_wpnonce'] = $prev_request_nonce;
			}
		}
	}

	public function test_stored_xss_in_form_definition_is_escaped_on_render(): void {
		$script_xss = '<script>alert(1)</script>';
		$attr_xss   = '" onfocus="alert(1)';
		$js_uri     = 'javascript:alert(1)';

		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">' . esc_html( $script_xss ) . '</h2><!-- /wp:heading -->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode(
				array(
					'fieldKey'    => 'xss_text',
					'label'       => 'Label ' . $script_xss . $attr_xss,
					'placeholder' => 'Hint ' . $attr_xss,
					'description' => 'Desc ' . $script_xss,
				)
			) . ' /-->'
			. '<!-- wp:pwforms/radio-buttons ' . wp_json_encode(
				array(
					'fieldKey' => 'xss_choice',
					'label'    => 'Choice ' . $attr_xss,
					'options'  => array(
						array( 'value' => $js_uri . $attr_xss, 'label' => 'Opt ' . $script_xss ),
					),
				)
			) . ' /-->'
			. '<!-- /wp:pwforms/page -->';

		$form_id  = $this->create_form( wp_slash( $content ) );
		$renderer = Plugin::instance()->get_service( 'form_renderer' );
		$this->assertInstanceOf( Form_Renderer::class, $renderer );
		$html = $renderer->render( $form_id );

		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringNotContainsString( '" onfocus="alert(1)', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringContainsString( '&quot; onfocus=&quot;alert(1)', $html );
	}

	public function test_submitted_xss_payloads_are_sanitized_in_summary_and_email_body(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"notes","label":"Notes"} /-->',
			array(
				Meta_Keys::ACTIONS => array(
					array(
						'id'          => '88000000-0000-4000-8000-000000000001',
						'type'        => 'email',
						'requirement' => '',
						'settings'    => array( 'to' => 'editor@example.org', 'subject' => 'XSS Check' ),
					),
				),
			)
		);

		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
		$result  = $service->submit(
			$form_id,
			array(
				'name'  => '<script>alert(1)</script>" onmouseover="alert(1)',
				'notes' => '<img src=x onerror=alert(1)> Hello',
			),
			'https://example.org/contact/'
		);
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );

		$sub_id  = (int) get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'posts_per_page' => 1, 'fields' => 'ids' ) )[0];
		$summary = (string) get_post_field( 'post_content', $sub_id );

		$this->assertCount( 1, $this->captured_mails() );
		$email_body = (string) $this->captured_mails()[0]['message'];

		foreach ( array( 'summary' => $summary, 'email' => $email_body ) as $surface => $output ) {
			$this->assertStringNotContainsString( '<script', $output, $surface );
			$this->assertStringNotContainsString( '<img', $output, $surface );
			$this->assertStringNotContainsString( 'onerror=', $output, $surface );
			$this->assertStringNotContainsString( '" onmouseover="', $output, $surface );
		}

		// Also verify Email_Service escapes raw angle brackets/quotes directly when called with unstripped strings.
		$this->capture_wp_mail();
		$raw_email = ( new Email_Service() )->send_action(
			array( 'to' => 'editor@example.org', 'subject' => 'Raw XSS' ),
			'editor@example.org',
			'Raw XSS',
			$form_id,
			$sub_id,
			array( 'name' => '<script>alert(1)</script><img src=x onerror=alert(1)>" onmouseover="alert(1)' ),
			array( 'name' => '<b>Name</b>' ),
			new Submission_Details( 'https://example.org/contact/', '2026-08-13 12:00:00' )
		);
		$this->assertIsArray( $raw_email );
		$direct_html = (string) $this->captured_mails()[0]['message'];
		$this->assertStringNotContainsString( '<script>', $direct_html );
		$this->assertStringNotContainsString( '<img ', $direct_html );
		$this->assertStringNotContainsString( '" onmouseover="', $direct_html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $direct_html );
	}

	/** @dataProvider unsafe_redirect_url_provider */
	public function test_unsafe_redirect_urls_are_stripped_at_form_meta_and_embed_boundaries( string $unsafe_url ): void {
		$admin = $this->create_user_with_role( 'administrator' );
		$this->as_user( $admin );
		$form_id = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' );

		$res = $this->dispatch_rest(
			'POST',
			'/wp/v2/pwforms_form/' . $form_id,
			array( 'meta' => array( Meta_Keys::REDIRECT_URL => $unsafe_url ) )
		);
		$this->assertSame( 200, $res->get_status() );
		$stored = (string) get_post_meta( $form_id, Meta_Keys::REDIRECT_URL, true );
		$this->assertStringNotContainsString( 'javascript:', strtolower( $stored ) );
		$this->assertStringNotContainsString( 'data:', strtolower( $stored ) );

		$embed_id = '99000000-0000-4000-8000-000000000001';
		$host_id  = $this->create_landing_page(
			$form_id,
			array(
				'embedId'          => $embed_id,
				'overrideRedirect' => true,
				'redirectUrl'      => $unsafe_url,
			)
		);
		$resolved = ( new \PressWOW\Forms\Services\Embed_Settings_Resolver() )->resolve( $form_id, $host_id, $embed_id );
		$this->assertStringNotContainsString( 'javascript:', strtolower( (string) $resolved['redirect_url'] ) );
		$this->assertStringNotContainsString( 'data:', strtolower( (string) $resolved['redirect_url'] ) );
	}

	/** @return array<string, array{0: string}> */
	public static function unsafe_redirect_url_provider(): array {
		return array(
			'javascript scheme'        => array( 'javascript:alert(1)' ),
			'mixed-case javascript'    => array( 'JaVaScRiPt:alert(1)' ),
			'data html scheme'         => array( 'data:text/html,<script>alert(1)</script>' ),
		);
	}
}
