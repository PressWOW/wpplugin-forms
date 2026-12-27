<?php
/**
 * Spam protection (W4) integration tests.
 *
 * Covers the rate-limit gate, the Akismet gate (spam + ham), the logged-in
 * exemption, and the happy-path regression. The Akismet plugin is faked with a
 * controllable global stub class so no real network call happens.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Akismet_Service;
use PressWOW\Forms\Services\Silent_Submission_Result;
use PressWOW\Forms\Services\Submission_Rate_Limiter;
use PressWOW\Forms\Admin\Settings_Page;

require_once __DIR__ . '/fixtures/AkismetTestStub.php';

final class SpamProtectionIntegrationTest extends WP_UnitTestCase {

	private const TEST_IP = '203.0.113.10';

	private bool $remote_addr_was_set = false;

	private string $previous_remote_addr = '';

	public function set_up(): void {
		parent::set_up();

		$this->remote_addr_was_set  = isset( $_SERVER['REMOTE_ADDR'] );
		$this->previous_remote_addr = $this->remote_addr_was_set ? (string) $_SERVER['REMOTE_ADDR'] : '';
		$_SERVER['REMOTE_ADDR']     = self::TEST_IP;
		\Akismet::$api_key          = '';
		\Akismet::$response         = array( '', 'false' );
		delete_option( Settings_Page::OPTION_NAME );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'pwforms_spam_detected' );
		remove_all_actions( 'pwforms_submission_stored' );
		\Akismet::$api_key  = '';
		\Akismet::$response = array( '', 'false' );
		if ( $this->remote_addr_was_set ) {
			$_SERVER['REMOTE_ADDR'] = $this->previous_remote_addr;
		} else {
			unset( $_SERVER['REMOTE_ADDR'] );
		}

		parent::tear_down();
	}

	private function service(): Submission_Service {
		return new Submission_Service(
			new Form_Schema_Parser(),
			new Email_Service(),
			new Client_IP(),
			new Akismet_Service( new Client_IP() ),
			new Settings_Page()
		);
	}

	private function create_form(): int {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Spam Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://example.org/thanks/' );

		return $form_id;
	}

	private function count_submissions(): int {
		return count(
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);
	}

	private function exhaust_rate_limit(): void {
		$identity = (string) ( new Submission_Rate_Limiter() )->current_client_id();
		for ( $slot = 0; $slot < 10; ++$slot ) {
			$submission_id = self::factory()->post->create(
				array(
					'post_type'   => Submission_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID, $identity );
		}
	}

	public function test_over_rate_limit_returns_silent_success_without_a_new_post_or_email(): void {
		$form_id = $this->create_form();
		$this->exhaust_rate_limit();

		$mail_sent = false;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$mail_sent ) {
				$mail_sent = true;
				return true;
			}
		);

		$result = $this->service()->submit(
			$form_id,
			array(
				'name'  => 'Ada',
				'email' => 'ada@example.org',
			),
			'https://example.org/source/'
		);

		$this->assertInstanceOf( Silent_Submission_Result::class, $result );
		$this->assertSame(
			array(
				'success'      => true,
				'redirect_url' => 'https://example.org/thanks/',
				'confirmation' => array( 'redirect_url' => 'https://example.org/thanks/' ),
			),
			$result->public_response()
		);
		$this->assertSame( 10, $this->count_submissions(), 'No new submission post should be created when rate limited.' );
		$this->assertFalse( $mail_sent, 'No email should be sent when rate limited.' );
	}

	public function test_logged_in_user_is_exempt_from_rate_limit(): void {
		$form_id = $this->create_form();
		$this->exhaust_rate_limit();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = $this->service()->submit(
			$form_id,
			array(
				'name'  => 'Ada',
				'email' => 'ada@example.org',
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertArrayNotHasKey( 'spam_detected', $result );
		$this->assertSame( 11, $this->count_submissions(), 'Logged-in user under exemption should store a real submission.' );

		wp_set_current_user( 0 );
	}

	public function test_akismet_spam_fires_hook_and_returns_silent_success(): void {
		$form_id            = $this->create_form();
		\Akismet::$api_key  = 'test-key';
		\Akismet::$response = array( '', 'true' ); // Spam.
		update_option( Settings_Page::OPTION_NAME, array( 'akismet_enabled' => true ) );

		$hook_args    = array();
		$stored_fired = 0;
		add_action(
			'pwforms_spam_detected',
			static function ( $hook_form_id, $values, $context ) use ( &$hook_args ): void {
				$hook_args[] = array( $hook_form_id, $values, $context );
			},
			10,
			3
		);
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored_fired ): void {
				++$stored_fired;
			}
		);

		$mail_sent = false;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$mail_sent ) {
				$mail_sent = true;
				return true;
			}
		);

		$result = $this->service()->submit(
			$form_id,
			array(
				'name'  => 'Spammy',
				'email' => 'spam@example.org',
			),
			'https://example.org/source/'
		);

		$this->assertInstanceOf( Silent_Submission_Result::class, $result );
		$this->assertSame(
			array(
				'success'      => true,
				'redirect_url' => 'https://example.org/thanks/',
				'confirmation' => array( 'redirect_url' => 'https://example.org/thanks/' ),
			),
			$result->public_response()
		);
		$this->assertSame( 0, $this->count_submissions(), 'Spam submission should be hard-deleted.' );
		$this->assertFalse( $mail_sent, 'No email should be sent for spam.' );
		$this->assertCount( 1, $hook_args, 'pwforms_spam_detected should fire exactly once.' );
		$this->assertSame( 0, $stored_fired, 'Spam must not fire the accepted-submission hook.' );
		$this->assertSame( $form_id, $hook_args[0][0] );
		$this->assertSame( 'spam@example.org', $hook_args[0][1]['email'] );
		$this->assertSame( self::TEST_IP, $hook_args[0][2]['ip_address'] );

		\Akismet::$response = array( '', 'false' );
		add_filter( 'pre_wp_mail', '__return_true' );
		for ( $attempt = 0; $attempt < 10; ++$attempt ) {
			$accepted = $this->service()->submit(
				$form_id,
				array(
					'name'  => 'Accepted ' . $attempt,
					'email' => 'accepted-' . $attempt . '@example.org',
				),
				'https://example.org/source/'
			);
			$this->assertTrue( $accepted['success'] );
			$this->assertArrayNotHasKey( 'spam_detected', $accepted );
		}
		$limited = $this->service()->submit(
			$form_id,
			array(
				'name'  => 'Eleventh',
				'email' => 'eleventh@example.org',
			),
			'https://example.org/source/'
		);
		$this->assertInstanceOf( Silent_Submission_Result::class, $limited );
		$this->assertArrayNotHasKey( 'spam_detected', $limited->public_response() );
		$this->assertSame( 10, $this->count_submissions() );
	}

	public function test_akismet_ham_keeps_submission_and_returns_normal_success(): void {
		$form_id            = $this->create_form();
		\Akismet::$api_key  = 'test-key';
		\Akismet::$response = array( '', 'false' ); // Ham.
		update_option( Settings_Page::OPTION_NAME, array( 'akismet_enabled' => true ) );
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = $this->service()->submit(
			$form_id,
			array(
				'name'  => 'Ada',
				'email' => 'ada@example.org',
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertArrayNotHasKey( 'spam_detected', $result );
		$this->assertSame( 'https://example.org/thanks/', $result['redirect_url'] );
		$this->assertSame( 1, $this->count_submissions() );
	}

	public function test_akismet_disabled_skips_check_and_happy_path_is_unaffected(): void {
		$form_id            = $this->create_form();
		\Akismet::$api_key  = 'test-key';
		\Akismet::$response = array( '', 'true' ); // Would be spam if checked.
		// Setting NOT enabled (default false).
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = $this->service()->submit(
			$form_id,
			array(
				'name'  => 'Ada',
				'email' => 'ada@example.org',
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertArrayNotHasKey( 'spam_detected', $result );
		$this->assertSame( 1, $this->count_submissions() );
	}

	public function test_happy_path_under_limit_returns_existing_shape_without_spam_key(): void {
		$form_id = $this->create_form();
		add_filter( 'pre_wp_mail', '__return_true' );

		$result = $this->service()->submit(
			$form_id,
			array(
				'name'  => 'Ada',
				'email' => 'ada@example.org',
			),
			'https://example.org/source/'
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertArrayNotHasKey( 'spam_detected', $result );
		$this->assertArrayHasKey( 'confirmation', $result );
		$this->assertSame( 1, $this->count_submissions() );
	}

	public function test_akismet_service_uses_strict_server_allowlist_and_guards_non_string_superglobals(): void {
		\Akismet::$api_key  = 'test-key';
		\Akismet::$response = array( '', 'false' );

		$original_server = $_SERVER;
		$captured        = null;
		add_filter(
			'pwforms_akismet_data',
			static function ( array $data ) use ( &$captured ): array {
				$captured = $data;
				return $data;
			}
		);

		try {
			$_SERVER['HTTP_AUTHORIZATION']   = 'Bearer secret-token';
			$_SERVER['HTTP_X_WP_NONCE']      = 'nonce-123';
			$_SERVER['HTTP_X_PWFORMS_TOKEN'] = 'response-secret-token';
			$_SERVER['HTTP_COOKIE']          = 'session=secret-cookie';
			$_SERVER['HTTP_X_CUSTOM_SECRET'] = 'should-not-forward';
			$_SERVER['PHP_AUTH_PW']          = 'secret-password';
			$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en-US,en;q=0.9';
			$_SERVER['HTTP_ORIGIN']          = 'https://example.org';
			$_SERVER['HTTP_USER_AGENT']      = 'PressWOW-Test/1.0';
			$_SERVER['HTTP_REFERER']         = array( 'unexpected-non-string' );

			$service = new Akismet_Service( new Client_IP() );
			$this->assertFalse(
				$service->is_spam(
					array(
						'name'    => 'Ada',
						'email'   => 'ada@example.org',
						'message' => 'Hello',
					)
				)
			);

			$this->assertIsArray( $captured );
			$this->assertArrayNotHasKey( 'HTTP_AUTHORIZATION', $captured );
			$this->assertArrayNotHasKey( 'HTTP_X_WP_NONCE', $captured );
			$this->assertArrayNotHasKey( 'HTTP_X_PWFORMS_TOKEN', $captured );
			$this->assertArrayNotHasKey( 'HTTP_COOKIE', $captured );
			$this->assertArrayNotHasKey( 'HTTP_X_CUSTOM_SECRET', $captured );
			$this->assertArrayNotHasKey( 'PHP_AUTH_PW', $captured );
			$this->assertArrayNotHasKey( 'HTTP_REFERER', $captured );
			$this->assertSame( '', $captured['referrer'] );
			$this->assertSame( 'PressWOW-Test/1.0', $captured['HTTP_USER_AGENT'] );
			$this->assertSame( 'en-US,en;q=0.9', $captured['HTTP_ACCEPT_LANGUAGE'] );
			$this->assertSame( 'https://example.org', $captured['HTTP_ORIGIN'] );
			$this->assertSame( self::TEST_IP, $captured['REMOTE_ADDR'] );
		} finally {
			$_SERVER = $original_server;
			remove_all_filters( 'pwforms_akismet_data' );
		}
	}
}
