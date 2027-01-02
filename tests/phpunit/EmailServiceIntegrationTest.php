<?php
/**
 * Email service and Email_Action integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Submission_Details;

final class EmailServiceIntegrationTest extends Integration_Test_Case {

	public function tear_down(): void {
		wp_reset_postdata();
		parent::tear_down();
	}

	public function test_send_action_builds_escaped_html_headers_audit_and_hooks(): void {
		$this->capture_wp_mail();
		$form_id = $this->create_form( '', array(), array( 'post_title' => 'Lead <Form>' ) );
		$fired   = array();
		$this->track_filter(
			'pwforms_email_sent',
			static function ( int $f_id, int $s_id, array $email ) use ( &$fired ): void {
				$fired[] = array( 'form_id' => $f_id, 'submission_id' => $s_id, 'to' => $email['to'] );
			},
			10,
			3
		);

		$details = new Submission_Details( 'https://example.org/contact/?x=1&y=2', '2026-07-18 14:35:00', 'Contact Page' );
		$audit   = ( new Email_Service() )->send_action(
			array(
				'fromName'          => "Evil\r\nBcc: victim@example.com",
				'replyToField'      => 'email',
				'additionalContent' => "Line 1\n<b>Line 2</b>",
			),
			'A@example.org, invalid, a@example.org, b@example.org',
			"Final subject\r\nBcc: hidden@example.org",
			$form_id,
			99,
			array(
				'email'   => 'lead@example.net',
				'message' => '<script>x</script> & more',
				'topics'  => array( 'alpha', 'beta' ),
			),
			array( 'email' => 'Email', 'message' => 'Message', 'topics' => 'Topics' ),
			$details
		);

		$this->assertSame(
			array(
				'recipients' => array( 'a@example.org', 'b@example.org' ),
				'subject'    => 'Final subjectBcc: hidden@example.org',
			),
			$audit
		);
		$this->assertArrayNotHasKey( 'headers', $audit );
		$this->assertArrayNotHasKey( 'body', $audit );

		$mail = $this->captured_mails()[0];
		$this->assertSame( array( 'a@example.org', 'b@example.org' ), $mail['to'] );
		$this->assertStringNotContainsString( "\r", $mail['subject'] );
		$this->assertStringNotContainsString( "\n", $mail['subject'] );
		$this->assertContains( 'Content-Type: text/html; charset=UTF-8', $mail['headers'] );
		$this->assertContains( 'Reply-To: lead@example.net', $mail['headers'] );
		foreach ( $mail['headers'] as $header ) {
			$this->assertStringNotContainsString( "\n", $header );
			$this->assertStringNotContainsString( "\r", $header );
			$this->assertStringStartsNotWith( 'Bcc:', $header );
		}

		$this->assertStringContainsString( '<!DOCTYPE html>', $mail['message'] );
		$this->assertStringContainsString( '&lt;script&gt;x&lt;/script&gt; &amp; more', $mail['message'] );
		$this->assertStringNotContainsString( '<script>x</script>', $mail['message'] );
		$this->assertStringContainsString( 'alpha, beta', $mail['message'] );
		$this->assertStringContainsString( "Line 1<br>\n&lt;b&gt;Line 2&lt;/b&gt;", $mail['message'] );
		$this->assertLessThan(
			strpos( $mail['message'], '</body>' ),
			strpos( $mail['message'], 'Line 1<br>' ),
			'Additional content must be rendered inside <body>, not after </body></html>.'
		);
		$this->assertCount( 1, $fired );
		$this->assertSame( 99, $fired[0]['submission_id'] );

		// Invalid Reply-To field value is silently omitted.
		( new Email_Service() )->send_action(
			array( 'replyToField' => 'email' ),
			'editor@example.org',
			'No Reply-To',
			$form_id,
			100,
			array( 'email' => 'not-an-email' ),
			array( 'email' => 'Email' ),
			$details
		);
		$second_headers = $this->captured_mails()[1]['headers'];
		$this->assertSame( array(), array_filter( $second_headers, static fn( string $h ): bool => str_starts_with( $h, 'Reply-To: ' ) ) );

		// Percent-encoded non-ASCII field keys emit the Reply-To header.
		$unicode_key = 'uber-e-mail-%e5%90%8d%e5%89%8d';
		( new Email_Service() )->send_action(
			array( 'replyToField' => $unicode_key ),
			'editor@example.org',
			'Unicode Reply-To',
			$form_id,
			101,
			array( $unicode_key => 'visitor@example.net' ),
			array( $unicode_key => 'Über E-Mail 名前' ),
			$details
		);
		$this->assertContains( 'Reply-To: visitor@example.net', $this->captured_mails()[2]['headers'] );
	}

	public function test_send_action_applies_filter_and_handles_missing_recipient_or_mail_failure(): void {
		$form_id = $this->create_form( '', array(), array( 'post_title' => 'Lead Form' ) );
		$details = new Submission_Details( 'https://example.org/', '2026-07-18 14:35:00' );
		$service = new Email_Service();

		// Missing recipient returns WP_Error without calling wp_mail.
		$missing = $service->send_action( array(), 'invalid-only', '', $form_id, 1, array(), array(), $details );
		$this->assertWPError( $missing );
		$this->assertSame( 'pwforms_missing_recipient', $missing->get_error_code() );

		// Public email filter rewrites destination, subject, body, and headers.
		$this->capture_wp_mail();
		$this->track_filter(
			'pwforms_email_notification',
			static function ( array $email, int $f_id, int $s_id, array $payload ): array {
				$email['to']        = array( 'automation@example.org' );
				$email['subject']   = 'Filtered #' . $s_id;
				$email['body']     .= "\nAutomation: " . (string) $payload['name'];
				$email['headers'][] = 'X-PressWOW-Form: ' . $f_id;
				return $email;
			},
			10,
			4
		);
		$ok = $service->send_action( array(), 'editor@example.org', '', $form_id, 321, array( 'name' => 'Ada' ), array( 'name' => 'Name' ), $details );
		$this->assertIsArray( $ok );
		$mail = $this->captured_mails()[0];
		$this->assertSame( array( 'automation@example.org' ), $mail['to'] );
		$this->assertSame( 'Filtered #321', $mail['subject'] );
		$this->assertStringContainsString( 'Automation: Ada', $mail['message'] );
		$this->assertContains( 'X-PressWOW-Form: ' . $form_id, $mail['headers'] );

		// wp_mail failure returns pwforms_email_failed and does not fire pwforms_email_sent.
		$sent_fired = false;
		$this->track_filter( 'pwforms_email_sent', static function () use ( &$sent_fired ): void { $sent_fired = true; } );
		$this->track_filter( 'pre_wp_mail', '__return_false', 99 );
		$failed = $service->send_action( array(), 'editor@example.org', 'Sub', $form_id, 2, array( 'name' => 'Ada' ), array(), $details );
		$this->assertWPError( $failed );
		$this->assertSame( 'pwforms_email_failed', $failed->get_error_code() );
		$this->assertFalse( $sent_fired );
	}

	public function test_email_action_formula_revalidation_header_injection_guard_and_details_placeholders(): void {
		update_option( 'date_format', 'j F Y' );
		update_option( 'time_format', 'H:i' );
		$this->capture_wp_mail();

		$form_id = $this->create_form( '', array(), array( 'post_title' => 'Formula Mail' ) );
		$action  = new Email_Action( new Email_Service() );
		$controls = array_column( $action->definition()['controls'], null, 'key' );
		$this->assertTrue( $controls['fromName']['placeholders'] );
		$this->assertArrayNotHasKey( 'formulas', $controls['fromName'] );

		// Formula recipient with CRLF injection is rejected before mail.
		$injected = $action->run(
			array( 'to' => '(=%Recipient%)', 'subject' => 'Sub' ),
			new Action_Context( $form_id, 1, array( 'recipient' => "editor@example.org\r\nBcc: evil@example.org" ), array( 'recipient' => 'Recipient' ), '' )
		);
		$this->assertFalse( $injected->success );
		$this->assertSame( 'email_missing_recipient', $injected->code );
		$this->assertCount( 0, $this->captured_mails() );

		// Valid %0a in local-part and formula subject sanitization + Submission_Details placeholders work.
		$details = new Submission_Details( 'https://example.org/contact/?x=1&y=2', '2026-07-18 14:35:00', 'Contact Page' );
		$ok      = $action->run(
			array(
				'to'       => '(=%Recipient%)',
				'subject'  => 'Received %Submission Date% at (=%Submission Time%): (=%Subject%)',
				'fromName' => "Contact %Submission Date%\r\nBcc: evil@example.org",
			),
			new Action_Context(
				$form_id,
				123,
				array(
					'recipient' => 'team%0abc@example.org',
					'subject'   => "<script>x</script>\r\nLine",
				),
				array( 'recipient' => 'Recipient', 'subject' => 'Subject' ),
				$details->source_url,
				$details
			)
		);
		$this->assertTrue( $ok->success );
		$mail = $this->captured_mails()[0];
		$this->assertSame( array( 'team%0abc@example.org' ), $mail['to'] );
		$this->assertStringStartsWith( 'Received 18 July 2026 at 14:35:', $mail['subject'] );
		$this->assertStringNotContainsString( '<script', $mail['subject'] );
		$this->assertStringNotContainsString( "\r", $mail['subject'] );
		$this->assertStringContainsString( 'Contact Page', $mail['message'] );
		$this->assertStringContainsString( '18 July 2026 14:35', $mail['message'] );
	}

	public function test_render_time_locale_propagates_to_email_across_direct_and_multipage_rest_and_restores_on_failure(): void {
		$email_action = array(
			array(
				'id'          => '11111111-1111-4111-8111-111111111111',
				'type'        => 'email',
				'requirement' => '',
				'settings'    => array( 'to' => 'editor@example.org', 'subject' => '', 'fromName' => '', 'replyToField' => '', 'additionalContent' => '' ),
			),
		);
		$direct_form = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			array( Meta_Keys::ACTIONS => $email_action ),
			array( 'post_title' => 'Kontaktformular' )
		);
		$multi_form = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /--><!-- /wp:pwforms/page -->',
			array( Meta_Keys::ACTIONS => $email_action ),
			array( 'post_title' => 'Projektanfrage' )
		);
		$host_id = (int) self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Kontaktseite',
				'post_content' => sprintf( '<!-- wp:pwforms/form {"formId":%1$d} /--><!-- wp:pwforms/form {"formId":%2$d} /-->', $direct_form, $multi_form ),
			)
		);

		$de_strings = array(
			'New submission: %s'                    => 'Neue Einsendung: %s',
			'A new submission was received for %s.' => 'Eine neue Einsendung fuer %s ist eingegangen.',
			'Details'                               => 'Einzelheiten',
			'Page Title'                            => 'Seitentitel',
			'Fields'                                => 'Felder',
		);
		$this->track_filter(
			'gettext',
			static fn( string $tr, string $text, string $domain ): string => 'presswow-forms' === $domain && 'de_DE' === determine_locale() && isset( $de_strings[ $text ] )
				? $de_strings[ $text ]
				: $tr,
			10,
			3
		);
		$this->capture_wp_mail();

		$form_block    = Plugin::instance()->get_service( 'form_block' );
		$render_locale = static fn(): string => 'de_DE';
		add_filter( 'locale', $render_locale );
		add_filter( 'determine_locale', $render_locale );
		$GLOBALS['post'] = get_post( $host_id );
		setup_postdata( $GLOBALS['post'] );
		try {
			$direct_html = $form_block->render_callback( array( 'formId' => $direct_form ) );
			$multi_html  = $form_block->render_callback( array( 'formId' => $multi_form ) );
		} finally {
			wp_reset_postdata();
			remove_filter( 'locale', $render_locale );
			remove_filter( 'determine_locale', $render_locale );
		}

		preg_match( '/data-pwforms-generation-token="([^"]+)"/', $direct_html, $m1 );
		preg_match( '/data-pwforms-generation-token="([^"]+)"/', $multi_html, $m2 );
		$direct_token = html_entity_decode( $m1[1], ENT_QUOTES );
		$multi_token  = html_entity_decode( $m2[1], ENT_QUOTES );

		// Direct REST submission emails in de_DE while restoring en_US and keeping admin post summary in ambient locale.
		$direct_resp = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/submissions',
			array( 'form_id' => $direct_form, 'generation_token' => $direct_token, 'source_id' => $host_id, 'values' => array( 'name' => 'Erika' ) )
		);
		$this->assertSame( 200, $direct_resp->get_status() );
		$this->assertSame( 'en_US', get_locale() );
		$this->assertSame( 'Neue Einsendung: Kontaktformular', $this->captured_mails()[0]['subject'] );
		$this->assertStringContainsString( '<html lang="de_DE">', $this->captured_mails()[0]['message'] );
		$this->assertStringContainsString( '<strong>Seitentitel:</strong><br>Kontaktseite', $this->captured_mails()[0]['message'] );

		$sub_ids = get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids' ) );
		$this->assertSame( 'de_DE', get_post_meta( (int) $sub_ids[0], Meta_Keys::SUBMISSION_LOCALE, true ) );
		$this->assertStringContainsString( '<strong>Page Title:</strong>', (string) get_post_field( 'post_content', (int) $sub_ids[0] ) );

		// Multi-page response preserves captured de_DE locale through create -> patch -> complete.
		$created     = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi_form, 'generation_token' => $multi_token, 'source_id' => $host_id ) );
		$response_id = (int) $created->get_data()['response_id'];
		$resp_token  = (string) $created->get_data()['token'];
		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( 'de_DE', get_post_meta( $response_id, Meta_Keys::SUBMISSION_LOCALE, true ) );

		foreach ( array( 0 => array( 'name' => 'Lukas' ), 1 => array( 'email' => 'lukas@example.org' ) ) as $idx => $vals ) {
			$this->assertSame( 200, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $response_id, array( 'page_index' => $idx, 'values' => $vals ), array( 'X-PWForms-Token' => $resp_token ) )->get_status() );
		}
		$this->assertSame( 200, $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $response_id . '/complete', array(), array( 'X-PWForms-Token' => $resp_token ) )->get_status() );
		$this->assertSame( 'Neue Einsendung: Projektanfrage', $this->captured_mails()[1]['subject'] );
		$this->assertStringContainsString( '<html lang="de_DE">', $this->captured_mails()[1]['message'] );
		$this->assertSame( 'en_US', get_locale() );

		// Mail failure still restores ambient locale.
		$this->track_filter( 'pre_wp_mail', '__return_false', 99 );
		$failed = ( new Email_Service() )->send_action(
			array(),
			'editor@example.org',
			'',
			$direct_form,
			(int) $sub_ids[0],
			array( 'name' => 'Max' ),
			array( 'name' => 'Name' ),
			new Submission_Details( 'https://example.org/', current_time( 'mysql' ), 'Kontaktseite', '', 'de_DE' )
		);
		$this->assertWPError( $failed );
		$this->assertSame( 'en_US', get_locale() );
		$this->assertSame( 'en_US', determine_locale() );
	}
}
