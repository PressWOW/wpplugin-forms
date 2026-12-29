<?php
/**
 * Spam protection integration tests (rate-limit gate, Akismet gate, logged-in exemption).
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Akismet_Service;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Silent_Submission_Result;
use PressWOW\Forms\Services\Submission_Rate_Limiter;
use PressWOW\Forms\Services\Submission_Service;

require_once __DIR__ . '/fixtures/AkismetTestStub.php';

final class SpamProtectionIntegrationTest extends Integration_Test_Case {

	private const TEST_IP = '203.0.113.10';

	/** @var array<string, mixed> */
	private array $original_server = array();

	public function set_up(): void {
		parent::set_up();
		$this->original_server  = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = self::TEST_IP;
		\Akismet::$api_key      = '';
		\Akismet::$response     = array( '', 'false' );
		delete_option( Settings_Repository::OPTION );
		$this->capture_wp_mail();
	}

	public function tear_down(): void {
		\Akismet::$api_key  = '';
		\Akismet::$response = array( '', 'false' );
		$_SERVER            = $this->original_server;
		parent::tear_down();
	}

	private function service(): Submission_Service {
		$ip = new Client_IP();
		return new Submission_Service( new Form_Schema_Parser(), new Email_Service(), $ip, new Akismet_Service( $ip ), new Settings_Repository() );
	}

	private function make_form(): int {
		return $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
			array( Meta_Keys::REDIRECT_URL => 'https://example.org/thanks/' ),
			array( 'post_title' => 'Spam Form' )
		);
	}

	private function count_submissions(): int {
		return count( get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
	}

	private function exhaust_rate_limit(): void {
		$identity = (string) ( new Submission_Rate_Limiter() )->current_client_id();
		for ( $i = 0; $i < 10; ++$i ) {
			$id = (int) self::factory()->post->create( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
			update_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, $identity );
		}
	}

	public function test_over_rate_limit_is_silent_and_logged_in_users_are_exempt(): void {
		$form_id = $this->make_form();
		$this->exhaust_rate_limit();

		$limited = $this->service()->submit( $form_id, array( 'name' => 'Ada', 'email' => 'ada@example.org' ), 'https://example.org/source/' );
		$this->assertInstanceOf( Silent_Submission_Result::class, $limited );
		$this->assertSame(
			array( 'success' => true, 'confirmation' => array( 'redirect_url' => 'https://example.org/thanks/' ) ),
			$limited->public_response()
		);
		$this->assertSame( 10, $this->count_submissions() );
		$this->assertCount( 0, $this->captured_mails() );

		$this->as_user( $this->create_user_with_role( 'editor' ) );
		$allowed = $this->service()->submit( $form_id, array( 'name' => 'Ada', 'email' => 'ada@example.org' ), 'https://example.org/source/' );
		$this->assertIsArray( $allowed );
		$this->assertTrue( $allowed['success'] );
		$this->assertArrayNotHasKey( 'spam_detected', $allowed );
		$this->assertSame( 11, $this->count_submissions() );
	}

	public function test_akismet_spam_fires_hook_returns_silent_success_and_consumes_no_rate_slots(): void {
		$form_id            = $this->make_form();
		\Akismet::$api_key  = 'test-key';
		\Akismet::$response = array( '', 'true' );
		update_option( Settings_Repository::OPTION, array( 'akismet_enabled' => true ) );

		$hook_args    = array();
		$stored_fired = 0;
		$this->track_filter( 'pwforms_spam_detected', static function ( $fid, $values, $ctx ) use ( &$hook_args ): void { $hook_args[] = array( $fid, $values, $ctx ); }, 10, 3 );
		$this->track_filter( 'pwforms_submission_stored', static function () use ( &$stored_fired ): void { ++$stored_fired; } );

		$spam = $this->service()->submit( $form_id, array( 'name' => 'Spammy', 'email' => 'spam@example.org' ), 'https://example.org/source/' );
		$this->assertInstanceOf( Silent_Submission_Result::class, $spam );
		$this->assertSame( array( 'success' => true, 'confirmation' => array( 'redirect_url' => 'https://example.org/thanks/' ) ), $spam->public_response() );
		$this->assertSame( 0, $this->count_submissions() );
		$this->assertCount( 0, $this->captured_mails() );
		$this->assertCount( 1, $hook_args );
		$this->assertSame( 0, $stored_fired );
		$this->assertSame( self::TEST_IP, $hook_args[0][2]['ip_address'] );

		// Spam did not consume rate slots: 10 ham submissions succeed and 11th is silently limited.
		\Akismet::$response = array( '', 'false' );
		for ( $i = 0; $i < 10; ++$i ) {
			$accepted = $this->service()->submit( $form_id, array( 'name' => 'Ham ' . $i, 'email' => "ham{$i}@example.org" ), 'https://example.org/source/' );
			$this->assertIsArray( $accepted );
			$this->assertTrue( $accepted['success'] );
		}
		$this->assertInstanceOf( Silent_Submission_Result::class, $this->service()->submit( $form_id, array( 'name' => 'Eleventh', 'email' => '11@example.org' ), 'https://example.org/source/' ) );
		$this->assertSame( 10, $this->count_submissions() );
	}

	/** @dataProvider akismet_pass_provider */
	public function test_akismet_ham_or_disabled_stores_normal_submission( bool $enabled, string $response ): void {
		$form_id            = $this->make_form();
		\Akismet::$api_key  = 'test-key';
		\Akismet::$response = array( '', $response );
		if ( $enabled ) {
			update_option( Settings_Repository::OPTION, array( 'akismet_enabled' => true ) );
		}

		$result = $this->service()->submit( $form_id, array( 'name' => 'Ada', 'email' => 'ada@example.org' ), 'https://example.org/source/' );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'https://example.org/thanks/', $result['confirmation']['redirect_url'] );
		$this->assertArrayNotHasKey( 'spam_detected', $result );
		$this->assertSame( 1, $this->count_submissions() );
	}

	/** @return array<string, array{bool, string}> */
	public static function akismet_pass_provider(): array {
		return array(
			'enabled + ham'            => array( true, 'false' ),
			'disabled + spam response' => array( false, 'true' ),
		);
	}

	public function test_akismet_service_uses_strict_server_allowlist_and_guards_non_string_superglobals(): void {
		\Akismet::$api_key  = 'test-key';
		\Akismet::$response = array( '', 'false' );
		$captured           = null;
		$this->track_filter( 'pwforms_akismet_data', static function ( array $data ) use ( &$captured ): array { $captured = $data; return $data; } );

		$_SERVER['HTTP_AUTHORIZATION']   = 'Bearer secret';
		$_SERVER['HTTP_X_WP_NONCE']      = 'nonce-123';
		$_SERVER['HTTP_X_PWFORMS_TOKEN'] = 'response-secret';
		$_SERVER['HTTP_COOKIE']          = 'session=secret';
		$_SERVER['PHP_AUTH_PW']          = 'secret-pw';
		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en-US';
		$_SERVER['HTTP_ORIGIN']          = 'https://example.org';
		$_SERVER['HTTP_USER_AGENT']      = 'PressWOW-Test/1.0';
		$_SERVER['HTTP_REFERER']         = array( 'non-string' );

		$this->assertFalse( ( new Akismet_Service( new Client_IP() ) )->is_spam( array( 'name' => 'Ada', 'email' => 'ada@example.org', 'message' => 'Hello' ) ) );
		$this->assertIsArray( $captured );
		foreach ( array( 'HTTP_AUTHORIZATION', 'HTTP_X_WP_NONCE', 'HTTP_X_PWFORMS_TOKEN', 'HTTP_COOKIE', 'PHP_AUTH_PW', 'HTTP_REFERER' ) as $forbidden ) {
			$this->assertArrayNotHasKey( $forbidden, $captured );
		}
		$this->assertSame( '', $captured['referrer'] );
		$this->assertSame( 'PressWOW-Test/1.0', $captured['HTTP_USER_AGENT'] );
		$this->assertSame( self::TEST_IP, $captured['REMOTE_ADDR'] );
	}
}
