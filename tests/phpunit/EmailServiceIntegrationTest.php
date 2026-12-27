<?php
/**
 * Email service integration tests.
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
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Submission_Details;

final class EmailServiceIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_filters( 'wp_mail' );
		remove_all_filters( 'pwforms_email_notification' );
		remove_all_actions( 'pwforms_email_sent' );
		remove_all_filters( 'locale' );
		remove_all_filters( 'determine_locale' );
		remove_all_filters( 'gettext' );
		wp_reset_postdata();

		parent::tear_down();
	}

	/**
	 * Capture the wp_mail() arguments.
	 *
	 * @param array<string, mixed> $captured Reference to the capture store.
	 * @return void
	 */
	private function capture_mail( array &$captured ): void {
		add_filter(
			'wp_mail',
			static function ( array $email ) use ( &$captured ): array {
				$captured = $email;
				return $email;
			}
		);
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function test_send_notification_builds_html_email_and_uses_configured_recipient(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$captured = array();
		$this->capture_mail( $captured );

		$result = ( new Email_Service() )->send_notification(
			$form_id,
			123,
			array(
				'name'   => 'Ada',
				'topics' => array( 'alpha', 'beta' ),
			),
			array(
				'name'   => 'Name',
				'topics' => 'Topics',
			),
			'https://example.org/contact/'
		);

		$this->assertTrue( $result );
		$this->assertSame( array( 'editor@example.org' ), $captured['to'] );
		$this->assertSame( 'New submission: Lead Form', $captured['subject'] );
		$this->assertStringContainsString( '<!DOCTYPE html>', $captured['message'] );
		$this->assertStringContainsString( '<h2>Details</h2>', $captured['message'] );
		$this->assertStringContainsString( 'Name', $captured['message'] );
		$this->assertStringContainsString( 'Ada', $captured['message'] );
		$this->assertStringContainsString( 'alpha, beta', $captured['message'] );
	}

	public function test_send_notification_sets_html_content_type_and_from(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$captured = array();
		$this->capture_mail( $captured );

		$result = ( new Email_Service() )->send_notification( $form_id, 1, array(), array(), '' );

		$this->assertTrue( $result );
		$this->assertContains( 'Content-Type: text/html; charset=UTF-8', $captured['headers'] );

		$admin_email = (string) get_option( 'admin_email' );
		$from_lines  = array_filter(
			$captured['headers'],
			static fn( string $header ): bool => str_starts_with( $header, 'From: ' )
		);
		$this->assertCount( 1, $from_lines );
		$this->assertStringContainsString( '<' . $admin_email . '>', (string) array_values( $from_lines )[0] );
	}

	public function test_send_notification_html_body_contains_escaped_values(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$captured = array();
		$this->capture_mail( $captured );

		$result = ( new Email_Service() )->send_notification(
			$form_id,
			7,
			array( 'message' => '<script>x</script> & more' ),
			array( 'message' => 'Message' ),
			''
		);

		$this->assertTrue( $result );
		$this->assertStringContainsString( '&lt;script&gt;', $captured['message'] );
		$this->assertStringNotContainsString( '<script>x</script>', $captured['message'] );
		$this->assertStringContainsString( 'Message', $captured['message'] );
	}

	public function test_send_notification_sets_reply_to_from_configured_field(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::REPLY_TO_FIELD, 'email' );

		$captured = array();
		$this->capture_mail( $captured );

		( new Email_Service() )->send_notification(
			$form_id,
			1,
			array( 'email' => 'lead@example.net' ),
			array( 'email' => 'Email' ),
			''
		);

		$this->assertContains( 'Reply-To: lead@example.net', $captured['headers'] );
	}

	public function test_send_notification_skips_reply_to_when_field_value_is_invalid(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::REPLY_TO_FIELD, 'email' );

		$captured = array();
		$this->capture_mail( $captured );

		( new Email_Service() )->send_notification(
			$form_id,
			1,
			array( 'email' => 'not-an-email' ),
			array( 'email' => 'Email' ),
			''
		);

		$reply_lines = array_filter(
			$captured['headers'],
			static fn( string $header ): bool => str_starts_with( $header, 'Reply-To: ' )
		);
		$this->assertCount( 0, $reply_lines );
	}

	public function test_send_notification_supports_multiple_recipients(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'a@example.org, bad, b@example.org' );

		$captured = array();
		$this->capture_mail( $captured );

		( new Email_Service() )->send_notification( $form_id, 1, array(), array(), '' );

		$this->assertSame( array( 'a@example.org', 'b@example.org' ), $captured['to'] );
	}

	public function test_send_notification_strips_crlf_from_headers(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		// Store a raw CR/LF From name directly (bypassing the registered meta
		// sanitizer) to exercise the Email_Service header-injection guard.
		update_post_meta( $form_id, Meta_Keys::FROM_NAME, "Evil\r\nBcc: victim@example.com" );

		$captured = array();
		$this->capture_mail( $captured );

		( new Email_Service() )->send_notification( $form_id, 1, array(), array(), '' );

		// Every header must remain a single line (no injected CRLF) and no
		// standalone Bcc header line may be produced from the crafted From name.
		foreach ( $captured['headers'] as $header ) {
			$this->assertStringNotContainsString( "\n", $header );
			$this->assertStringNotContainsString( "\r", $header );
			$this->assertStringStartsNotWith( 'Bcc:', $header );
		}

		$from_lines = array_values(
			array_filter(
				$captured['headers'],
				static fn( string $header ): bool => str_starts_with( $header, 'From: ' )
			)
		);
		$this->assertCount( 1, $from_lines );
	}

	public function test_send_notification_fires_pwforms_email_sent_after_success(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		add_filter( 'pre_wp_mail', '__return_true' );

		$fired = array();
		add_action(
			'pwforms_email_sent',
			static function ( int $fired_form_id, int $submission_id, array $email ) use ( &$fired ): void {
				$fired[] = array(
					'form_id'       => $fired_form_id,
					'submission_id' => $submission_id,
					'to'            => $email['to'],
				);
			},
			10,
			3
		);

		( new Email_Service() )->send_notification( $form_id, 99, array(), array(), '' );

		$this->assertCount( 1, $fired );
		$this->assertSame( $form_id, $fired[0]['form_id'] );
		$this->assertSame( 99, $fired[0]['submission_id'] );
		$this->assertSame( array( 'editor@example.org' ), $fired[0]['to'] );
	}

	public function test_send_notification_does_not_fire_email_sent_on_failure(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		add_filter( 'pre_wp_mail', '__return_false' );

		$fired = false;
		add_action(
			'pwforms_email_sent',
			static function () use ( &$fired ): void {
				$fired = true;
			}
		);

		$result = ( new Email_Service() )->send_notification( $form_id, 1, array(), array(), '' );

		$this->assertWPError( $result );
		$this->assertFalse( $fired );
	}

	public function test_send_notification_returns_error_without_valid_recipient(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);

		$result = ( new Email_Service() )->send_notification( $form_id, 123, array(), array(), '' );

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_missing_recipient', $result->get_error_code() );
	}

	public function test_send_notification_allows_subject_override_and_reports_mail_failure(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::EMAIL_SUBJECT, 'Custom Subject' );
		add_filter( 'pre_wp_mail', '__return_false' );

		$result = ( new Email_Service() )->send_notification( $form_id, 123, array(), array(), '' );

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_email_failed', $result->get_error_code() );
	}

	public function test_send_notification_applies_public_email_filter_before_mail(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		add_filter(
			'pwforms_email_notification',
			static function ( array $email, int $filtered_form_id, int $submission_id, array $payload ): array {
				$email['to']        = array( 'automation@example.org' );
				$email['subject']   = 'Filtered #' . (string) $submission_id;
				$email['body']     .= "\nAutomation: " . (string) $payload['name'];
				$email['headers'][] = 'X-PressWOW-Form: ' . (string) $filtered_form_id;

				return $email;
			},
			10,
			4
		);

		$captured = array();
		$this->capture_mail( $captured );

		$result = ( new Email_Service() )->send_notification(
			$form_id,
			321,
			array( 'name' => 'Ada' ),
			array( 'name' => 'Name' ),
			'https://example.org/contact/'
		);

		$this->assertTrue( $result );
		$this->assertSame( array( 'automation@example.org' ), $captured['to'] );
		$this->assertSame( 'Filtered #321', $captured['subject'] );
		$this->assertStringContainsString( 'Automation: Ada', $captured['message'] );
		$this->assertContains( 'X-PressWOW-Form: ' . (string) $form_id, $captured['headers'] );
	}

	public function test_send_resolved_strips_subject_line_breaks_before_mail(): void {
		$form_id  = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead Form',
			)
		);
		$captured = array();
		$this->capture_mail( $captured );

		$result = ( new Email_Service() )->send_resolved(
			array(),
			'editor@example.org',
			"Formula subject\r\nBcc: attacker@example.org",
			$form_id,
			1,
			array(),
			array(),
			''
		);

		$this->assertTrue( $result );
		$this->assertStringNotContainsString( "\r", $captured['subject'] );
		$this->assertStringNotContainsString( "\n", $captured['subject'] );
	}

	public function test_send_action_returns_only_final_validated_recipient_and_subject_audit(): void {
		$form_id  = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Audit Form',
			)
		);
		$captured = array();
		$this->capture_mail( $captured );

		$result = ( new Email_Service() )->send_action(
			array(),
			'EDITOR@example.org, invalid, editor@example.org',
			"Final subject\r\nBcc: hidden@example.org",
			$form_id,
			1,
			array(),
			array(),
			new Submission_Details( 'https://example.org/form/', '2026-07-18 12:34:56' )
		);

		$this->assertSame(
			array(
				'recipients' => array( 'editor@example.org' ),
				'subject'    => 'Final subjectBcc: hidden@example.org',
			),
			$result
		);
		$this->assertArrayNotHasKey( 'headers', $result );
		$this->assertArrayNotHasKey( 'body', $result );
	}

	public function test_formula_recipient_and_subject_are_revalidated_at_the_mail_boundary(): void {
		$form_id  = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Formula Mail',
			)
		);
		$captured = array();
		$this->capture_mail( $captured );
		$action  = new Email_Action( new Email_Service() );
		$context = new Action_Context(
			$form_id,
			1,
			array(
				'recipient' => 'editor@example.org',
				'subject'   => "</script><img src=x onerror=alert(1)>\r\nBcc: attacker@example.org",
			),
			array(
				'recipient' => 'Recipient',
				'subject'   => 'Subject',
			),
			''
		);

		$result = $action->run(
			array(
				'to'      => '(=%Recipient%)',
				'subject' => 'Alert: (=%Subject%)',
			),
			$context
		);

		$this->assertTrue( $result->success );
		$this->assertSame( array( 'editor@example.org' ), $captured['to'] );
		$this->assertStringNotContainsString( "\r", $captured['subject'] );
		$this->assertStringNotContainsString( "\n", $captured['subject'] );
		$this->assertStringNotContainsString( '<script', $captured['subject'] );
		$this->assertStringNotContainsString( '<img', $captured['subject'] );
		$this->assertStringContainsString( 'Bcc: attacker@example.org', $captured['subject'] );
	}

	/**
	 * @dataProvider unsafe_formula_recipient_provider
	 */
	public function test_formula_recipient_cannot_inject_an_additional_mail_header( string $recipient ): void {
		$form_id     = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$mail_called = false;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$mail_called ): bool {
				$mail_called = true;
				return true;
			}
		);
		$result = ( new Email_Action( new Email_Service() ) )->run(
			array(
				'to'      => '(=%Recipient%)',
				'subject' => 'Subject',
			),
			new Action_Context(
				$form_id,
				1,
				array( 'recipient' => $recipient ),
				array( 'recipient' => 'Recipient' ),
				''
			)
		);

		$this->assertFalse( $result->success );
		$this->assertSame( 'email_missing_recipient', $result->code );
		$this->assertFalse( $mail_called );
	}

	/** @return iterable<string, array{string}> */
	public function unsafe_formula_recipient_provider(): iterable {
		yield 'literal CRLF' => array( "editor@example.org\r\nBcc: attacker@example.org" );
	}

	public function test_formula_recipient_preserves_valid_percent_text_in_local_part(): void {
		$form_id  = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$captured = array();
		$this->capture_mail( $captured );
		$result = ( new Email_Action( new Email_Service() ) )->run(
			array(
				'to'      => '(=%Recipient%)',
				'subject' => 'Subject',
			),
			new Action_Context(
				$form_id,
				1,
				array( 'recipient' => 'team%0abc@example.org' ),
				array( 'recipient' => 'Recipient' ),
				''
			)
		);

		$this->assertTrue( $result->success );
		$this->assertSame( array( 'team%0abc@example.org' ), $captured['to'] );
	}

	public function test_action_email_resolves_from_name_and_uses_plain_html_with_captured_details(): void {
		update_option( 'date_format', 'j F Y' );
		update_option( 'time_format', 'H:i' );
		$form_id  = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Lead <Form>',
			)
		);
		$captured = array();
		$this->capture_mail( $captured );
		$filtered = array();
		add_filter(
			'pwforms_email_notification',
			static function ( array $email ) use ( &$filtered ): array {
				$filtered = $email;
				return $email;
			}
		);
		$details = new Submission_Details( 'https://example.org/contact/?x=1&y=2', '2026-07-18 14:35:00', 'Contact Page' );
		$action  = new Email_Action( new Email_Service() );
		$result  = $action->run(
			array(
				'to'           => 'editor@example.org',
				'subject'      => 'Received %Submission Date% at (=%Submission Time%)',
				'fromName'     => "Contact %Submission Date%\r\nBcc: attacker@example.org",
				'replyToField' => '',
			),
			new Action_Context(
				$form_id,
				123,
				array( 'message' => '<script>alert(1)</script> & hello' ),
				array( 'message' => 'Message <unsafe>' ),
				$details->source_url,
				$details
			)
		);

		$this->assertTrue( $result->success );
		$this->assertSame( 'Received 18 July 2026 at 14:35', $captured['subject'] );
		$this->assertStringContainsString( 'From: "Contact 18 July 2026Bcc: attacker@example.org"', implode( "\n", $captured['headers'] ) );
		$this->assertStringContainsString( '<h2>Details</h2>', $captured['message'] );
		$this->assertStringContainsString( '<h2>Fields</h2>', $captured['message'] );
		$this->assertStringContainsString( 'A new submission was received for <strong>Lead</strong>.', $captured['message'] );
		$this->assertStringContainsString( '<strong>Page Title:</strong><br>Contact Page', $captured['message'] );
		$this->assertStringContainsString( '<strong>Page URL:</strong><br><a href="https://example.org/contact/?x=1&#038;y=2">', $captured['message'] );
		$this->assertStringContainsString( '<strong>Submission Date:</strong><br>18 July 2026 14:35', $captured['message'] );
		$this->assertStringContainsString( '<strong>Message &lt;unsafe&gt;:</strong><br>', $captured['message'] );
		$this->assertStringContainsString( 'https://example.org/contact/?x=1&amp;y=2', $captured['message'] );
		$this->assertStringContainsString( '18 July 2026', $captured['message'] );
		$this->assertStringContainsString( '14:35', $captured['message'] );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt; &amp; hello', $captured['message'] );
		$this->assertStringContainsString( '18 July 2026', $filtered['text'] );
		$this->assertStringContainsString( '14:35', $filtered['text'] );
		$this->assertStringContainsString( "Page Title:\nContact Page", $filtered['text'] );
		$this->assertStringContainsString( "Page URL:\nhttps://example.org/contact/?x=1&y=2", $filtered['text'] );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $captured['message'] );
		$this->assertStringNotContainsString( '<table', $captured['message'] );
		$this->assertStringNotContainsString( 'border-radius', $captured['message'] );
		$this->assertStringNotContainsString( '#f4f4f4', $captured['message'] );
		$this->assertStringNotContainsString( 'footer', strtolower( $captured['message'] ) );
	}

	public function test_email_definition_marks_from_name_placeholders_without_formulas(): void {
		$controls = array_column( ( new Email_Action( new Email_Service() ) )->definition()['controls'], null, 'key' );
		$this->assertTrue( $controls['fromName']['placeholders'] );
		$this->assertArrayNotHasKey( 'formulas', $controls['fromName'] );
	}

	public function test_render_time_locale_propagates_to_email_across_rest_direct_and_multipage_submissions(): void {
		$direct_form = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Kontaktformular',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		update_post_meta( $direct_form, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$multi_form = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Projektanfrage',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->'
					. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /--><!-- /wp:pwforms/page -->',
			)
		);
		update_post_meta( $multi_form, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$host_id   = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Kontaktseite',
				'post_content' => sprintf(
					'<!-- wp:pwforms/form {"formId":%1$d} /--><!-- wp:pwforms/form {"formId":%2$d} /-->',
					$direct_form,
					$multi_form
				),
			)
		);
		$canonical = esc_url_raw( (string) get_permalink( $host_id ) );

		$german_translations = array(
			'New submission: %s'                     => 'Neue Einsendung: %s',
			'A new submission was received for %s.'  => 'Eine neue Einsendung fuer %s ist eingegangen.',
			'Details'                                => 'Einzelheiten',
			'Page Title'                             => 'Seitentitel',
			'Page URL'                               => 'Seiten-URL',
			'Submission Date'                        => 'Einsendedatum',
			'Fields'                                 => 'Felder',
		);
		add_filter(
			'gettext',
			static function ( string $translation, string $text, string $domain ) use ( $german_translations ): string {
				if ( 'presswow-forms' === $domain && 'de_DE' === determine_locale() && isset( $german_translations[ $text ] ) ) {
					return $german_translations[ $text ];
				}
				return $translation;
			},
			10,
			3
		);

		$mails = array();
		$this->capture_mail( $mails );

		$form_block = Plugin::instance()->get_service( 'form_block' );
		$this->assertInstanceOf( Form_Block::class, $form_block );

		// Simulate any multilingual provider setting the frontend locale ONLY during render.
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

		// Ambient REST locale is now back to en_US while both tokens carry de_DE.
		$this->assertSame( 'en_US', get_locale() );
		$direct_token = 1 === preg_match( '/data-pwforms-generation-token="([^"]+)"/', $direct_html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : '';
		$multi_token  = 1 === preg_match( '/data-pwforms-generation-token="([^"]+)"/', $multi_html, $m2 ) ? html_entity_decode( $m2[1], ENT_QUOTES ) : '';
		$this->assertNotSame( '', $direct_token );
		$this->assertNotSame( '', $multi_token );

		$direct_req = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$direct_req->set_body_params(
			array(
				'form_id'          => $direct_form,
				'generation_token' => $direct_token,
				'source_id'        => $host_id,
				'values'           => array( 'name' => 'Erika' ),
			)
		);
		$direct_resp = rest_do_request( $direct_req );
		$this->assertSame( 200, $direct_resp->get_status() );

		$this->assertSame( 'en_US', get_locale() );
		$this->assertSame( 'en_US', determine_locale() );
		$this->assertSame( 'Neue Einsendung: Kontaktformular', $mails['subject'] );
		$this->assertStringContainsString( '<html lang="de_DE">', $mails['message'] );
		$this->assertStringContainsString( 'Eine neue Einsendung fuer <strong>Kontaktformular</strong> ist eingegangen.', $mails['message'] );
		$this->assertStringContainsString( '<h2>Einzelheiten</h2>', $mails['message'] );
		$this->assertStringContainsString( '<strong>Seitentitel:</strong><br>Kontaktseite', $mails['message'] );
		$this->assertStringContainsString( '<strong>Seiten-URL:</strong><br><a href="' . esc_url( $canonical ) . '">', $mails['message'] );
		$this->assertStringContainsString( '<h2>Felder</h2>', $mails['message'] );

		// Admin post summary stays decoupled from frontend locale; _pwforms_locale stores de_DE.
		$direct_posts = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$this->assertCount( 1, $direct_posts );
		$this->assertSame( 'de_DE', get_post_meta( (int) $direct_posts[0], Meta_Keys::SUBMISSION_LOCALE, true ) );
		$this->assertStringContainsString( '<strong>Page Title:</strong>', (string) get_post_field( 'post_content', (int) $direct_posts[0] ) );

		// Multi-page response flow preserves captured render locale across REST draft create and complete.
		$mails = array();
		$create = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$create->set_body_params(
			array(
				'form_id'          => $multi_form,
				'generation_token' => $multi_token,
				'source_id'        => $host_id,
			)
		);
		$created     = rest_do_request( $create );
		$response_id = (int) $created->get_data()['response_id'];
		$resp_token  = (string) $created->get_data()['token'];

		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( 'de_DE', get_post_meta( $response_id, Meta_Keys::SUBMISSION_LOCALE, true ) );

		foreach ( array( 0 => array( 'name' => 'Lukas' ), 1 => array( 'email' => 'lukas@example.org' ) ) as $idx => $page_values ) {
			$patch = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $response_id );
			$patch->set_header( 'X-PWForms-Token', $resp_token );
			$patch->set_body_params( array( 'page_index' => $idx, 'values' => $page_values ) );
			$this->assertSame( 200, rest_do_request( $patch )->get_status() );
		}

		$complete = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $response_id . '/complete' );
		$complete->set_header( 'X-PWForms-Token', $resp_token );
		$completed = rest_do_request( $complete );

		$this->assertSame( 200, $completed->get_status() );
		$this->assertSame( 'Neue Einsendung: Projektanfrage', $mails['subject'] );
		$this->assertStringContainsString( '<html lang="de_DE">', $mails['message'] );
		$this->assertStringContainsString( '<strong>Seitentitel:</strong><br>Kontaktseite', $mails['message'] );
		$this->assertSame( 'en_US', get_locale() );
		$this->assertSame( 'en_US', determine_locale() );

		// Mail failure still restores the ambient locale.
		add_filter( 'pre_wp_mail', '__return_false', 99 );
		$failed = ( new Email_Service() )->send_action(
			array(
				'to'      => 'editor@example.org',
				'subject' => '',
			),
			'editor@example.org',
			'',
			$direct_form,
			(int) $direct_posts[0],
			array( 'name' => 'Max' ),
			array( 'name' => 'Name' ),
			new Submission_Details( $canonical, current_time( 'mysql' ), 'Kontaktseite', '', 'de_DE' )
		);
		$this->assertWPError( $failed );
		$this->assertSame( 'en_US', get_locale() );
		$this->assertSame( 'en_US', determine_locale() );
	}
}
