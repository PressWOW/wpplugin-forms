<?php
/**
 * Register User action integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Register_User_Action;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Type;
use PressWOW\Forms\Services\Sensitive_Values;

final class RegisterUserActionIntegrationTest extends Integration_Test_Case {

	public function test_definition_contract_and_user_creation_with_exact_password_and_safe_audit(): void {
		$this->capture_wp_mail();
		$action     = new Register_User_Action();
		$definition = $action->definition();
		$controls   = array_column( $definition['controls'], null, 'key' );

		$this->assertNotNull( Action_Definition_Validator::normalize( $definition ) );
		$this->assertInstanceOf( Sensitive_Action_Type::class, $action );
		$this->assertTrue( $action->is_blocking() );
		$this->assertTrue( $action->is_singleton() );
		$this->assertSame( array( 'email' ), $controls['emailField']['inputTypes'] );
		$this->assertSame( array( 'text', 'email' ), $controls['usernameField']['inputTypes'] );
		$this->assertSame( array( 'password' ), $controls['passwordField']['inputTypes'] );
		$this->assertSame( 'number', $definition['outputs']['userId']['type'] );

		$password = "Exact \\<&\" password 🚀";
		$config   = $action->sanitize(
			array(
				'emailField'       => 'email',
				'usernameField'    => '',
				'passwordField'    => 'password',
				'firstNameField'   => 'first',
				'lastNameField'    => 'last',
				'displayNameField' => 'display',
				'websiteField'     => 'website',
				'role'             => 'subscriber',
				'notifyUser'       => false,
				'notifyAdmin'      => false,
				'userIdOutput'     => 'Created User ID',
			)
		);
		$context = new Action_Context(
			1,
			2,
			array(
				'email'   => 'new.person@example.org',
				'first'   => 'Ada',
				'last'    => 'Lovelace',
				'display' => 'Ada L.',
				'website' => 'https://example.org/ada',
			),
			array(),
			'https://example.org/register/'
		);
		$results = ( new Action_Runner( $this->action_registry( array( $action ) ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Sensitive_Values( array( 'password' => $password ) )
		);
		$stored  = $results->to_storage()[0];
		$user_id = (int) $stored['meta']['userId'];
		$user    = get_userdata( $user_id );

		$this->assertTrue( $stored['success'] );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( 'new.person@example.org', $user->user_login );
		$this->assertSame( 'Ada', $user->first_name );
		$this->assertSame( 'Lovelace', $user->last_name );
		$this->assertSame( 'Ada L.', $user->display_name );
		$this->assertSame( 'https://example.org/ada', $user->user_url );
		$this->assertTrue( wp_check_password( $password, $user->user_pass, $user_id ) );
		$this->assertSame( $user_id, $stored['outputs'][0]['value'] );
		$this->assertStringNotContainsString( $password, (string) wp_json_encode( $stored ) );
	}

	/**
	 * @dataProvider failure_case_provider
	 *
	 * @param array<string, string> $payload
	 * @param array<string, string> $sensitive
	 */
	public function test_blocking_validation_failures_and_field_attribution(
		array $payload,
		array $sensitive,
		string $role,
		string $expected_code,
		?string $expected_field
	): void {
		self::factory()->user->create( array( 'user_login' => 'existing-person', 'user_email' => 'existing@example.org' ) );
		$action  = new Register_User_Action();
		$config  = array( 'emailField' => 'email', 'usernameField' => 'username', 'passwordField' => 'password', 'role' => $role, 'notifyUser' => false, 'notifyAdmin' => false );
		$context = new Action_Context( 1, 2, $payload, array(), '' );

		$results = ( new Action_Runner( $this->action_registry( array( $action ) ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Sensitive_Values( $sensitive )
		);

		$this->assertSame( $expected_code, $results->all()[0]['result']->code );
		$error = $results->blocking_error();
		$this->assertInstanceOf( WP_Error::class, $error );
		if ( null !== $expected_field ) {
			$this->assertSame( array( $expected_field ), array_keys( $error->get_error_data()['field_errors'] ) );
		}
	}

	/** @return array<string, array{0: array<string, string>, 1: array<string, string>, 2: string, 3: string, 4: ?string}> */
	public static function failure_case_provider(): array {
		return array(
			'duplicate email'       => array( array( 'email' => 'existing@example.org', 'username' => 'new-person' ), array( 'password' => 'Exact password' ), 'subscriber', 'register_user_email_exists', 'email' ),
			'duplicate username'    => array( array( 'email' => 'new@example.org', 'username' => 'existing-person' ), array( 'password' => 'Exact password' ), 'subscriber', 'register_user_username_exists', 'username' ),
			'username too long'     => array( array( 'email' => 'long@example.org', 'username' => str_repeat( 'u', 61 ) ), array( 'password' => 'Exact password' ), 'subscriber', 'register_user_user_login_too_long', 'username' ),
			'removed role'          => array( array( 'email' => 'removed@example.org', 'username' => 'removed-user' ), array( 'password' => 'Exact password' ), 'removed-role', 'register_user_role_unavailable', null ),
			'missing password'      => array( array( 'email' => 'nopw@example.org', 'username' => 'nopw-user' ), array(), 'subscriber', 'register_user_password_required', 'password' ),
			'edge whitespace pw'    => array( array( 'email' => 'edge@example.org', 'username' => 'edge-user' ), array( 'password' => '  Exact password  ' ), 'subscriber', 'register_user_password_edge_whitespace', 'password' ),
		);
	}

	public function test_all_notification_combinations_dispatch_expected_recipients(): void {
		$orig_admin = get_option( 'admin_email' );
		update_option( 'admin_email', 'site-admin@example.org' );

		try {
			$cases = array(
				'neither' => array( false, false, array() ),
				'user'    => array( true, false, array( 'notify-user@example.org' ) ),
				'admin'   => array( false, true, array( 'site-admin@example.org' ) ),
				'both'    => array( true, true, array( 'notify-both@example.org', 'site-admin@example.org' ) ),
			);
			foreach ( $cases as $suffix => [ $notify_user, $notify_admin, $expected ] ) {
				$this->capture_wp_mail();
				$email   = 'notify-' . $suffix . '@example.org';
				$results = ( new Action_Runner( $this->action_registry( array( new Register_User_Action() ) ) ) )->run_all(
					array(
						array(
							'type'     => 'register_user',
							'settings' => array( 'emailField' => 'email', 'passwordField' => 'password', 'role' => 'subscriber', 'notifyUser' => $notify_user, 'notifyAdmin' => $notify_admin ),
						),
					),
					new Action_Context( 1, 2, array( 'email' => $email ), array(), '' ),
					new Sensitive_Values( array( 'password' => 'Exact internal password' ) )
				);

				$this->assertTrue( $results->all()[0]['result']->success, $suffix );
				$recipients = array_map( static fn( array $m ): string => (string) $m['to'], $this->captured_mails() );
				sort( $recipients );
				$this->assertSame( $expected, $recipients, $suffix );
			}
		} finally {
			update_option( 'admin_email', $orig_admin );
		}
	}
}
