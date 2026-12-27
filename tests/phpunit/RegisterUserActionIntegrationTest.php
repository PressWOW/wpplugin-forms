<?php
/**
 * Register User action integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
use PressWOW\Forms\Services\Actions\Register_User_Action;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Type;
use PressWOW\Forms\Services\Actions\Transient_Field_Bag;

final class RegisterUserActionIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		parent::tear_down();
	}

	public function test_definition_has_stable_defaults_mappings_and_numeric_output(): void {
		$action     = new Register_User_Action();
		$definition = $action->definition();
		$controls   = array_column( $definition['controls'], null, 'key' );

		$this->assertNotNull( Action_Definition_Validator::normalize( $definition ) );
		$this->assertSame( 'register_user', $action->type() );
		$this->assertInstanceOf( Sensitive_Action_Type::class, $action );
		$this->assertTrue( $action->is_blocking() );
		$this->assertTrue( $action->is_singleton() );
		$this->assertSame( true, $definition['defaults']['notifyUser'] );
		$this->assertSame( false, $definition['defaults']['notifyAdmin'] );
		$this->assertSame( 'User ID', $definition['defaults']['userIdOutput'] );
		$this->assertSame( array( 'email' ), $controls['emailField']['inputTypes'] );
		$this->assertSame( array( 'text', 'email' ), $controls['usernameField']['inputTypes'] );
		$this->assertSame( array( 'password' ), $controls['passwordField']['inputTypes'] );
		$this->assertSame( 'number', $definition['outputs']['userId']['type'] );
		$this->assertSame( 'userIdOutput', $definition['outputs']['userId']['nameSetting'] );
	}

	public function test_creates_user_with_exact_password_fallback_username_profile_and_safe_output(): void {
		add_filter( 'pre_wp_mail', '__return_true' );
		$action   = new Register_User_Action();
		$password = "Exact <& password 🚀";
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
		$context  = new Action_Context(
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
		$results  = ( new Action_Runner( array( $action ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Transient_Field_Bag( array( 'password' => $password ) )
		);
		$stored   = $results->to_storage()[0];
		$user_id  = (int) $stored['meta']['userId'];
		$user     = get_userdata( $user_id );

		$this->assertTrue( $stored['success'] );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( 'new.person@example.org', $user->user_login );
		$this->assertSame( 'Ada', $user->first_name );
		$this->assertSame( 'Lovelace', $user->last_name );
		$this->assertSame( 'Ada L.', $user->display_name );
		$this->assertSame( 'https://example.org/ada', $user->user_url );
		$this->assertTrue( wp_check_password( $password, $user->user_pass, $user_id ) );
		$this->assertSame( array( 'userId', 'username', 'role', 'notifyUser', 'notifyAdmin' ), array_keys( $stored['meta'] ) );
		$this->assertSame( $user_id, $stored['outputs'][0]['value'] );
		$this->assertSame( 'Created User ID', $stored['outputs'][0]['label'] );
		$this->assertStringNotContainsString( $password, wp_json_encode( $stored ) );
	}

	public function test_duplicate_email_and_username_failures_are_blocking_and_field_attributed(): void {
		$existing = self::factory()->user->create(
			array(
				'user_login' => 'existing-person',
				'user_email' => 'existing@example.org',
			)
		);
		$this->assertGreaterThan( 0, $existing );
		$action  = new Register_User_Action();
		$config  = array(
			'emailField'    => 'email',
			'usernameField' => 'username',
			'passwordField' => 'password',
			'role'          => 'subscriber',
		);
		$context = new Action_Context(
			1,
			2,
			array( 'email' => 'existing@example.org', 'username' => 'new-person' ),
			array(),
			''
		);
		$results = ( new Action_Runner( array( $action ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Transient_Field_Bag( array( 'password' => 'Exact password' ) )
		);

		$this->assertSame( 'register_user_email_exists', $results->all()[0]['result']->code );
		$this->assertSame( array( 'email' ), array_keys( $results->blocking_error()->get_error_data()['field_errors'] ) );

		$context->payload = array( 'email' => 'new@example.org', 'username' => 'existing-person' );
		$results = ( new Action_Runner( array( $action ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Transient_Field_Bag( array( 'password' => 'Exact password' ) )
		);
		$this->assertSame( 'register_user_username_exists', $results->all()[0]['result']->code );
		$this->assertSame( array( 'username' ), array_keys( $results->blocking_error()->get_error_data()['field_errors'] ) );
	}

	public function test_removed_role_and_missing_password_fail_without_creating_a_user(): void {
		$action  = new Register_User_Action();
		$config  = array(
			'emailField'    => 'email',
			'passwordField' => 'password',
			'role'          => 'removed-role',
		);
		$context = new Action_Context( 1, 2, array( 'email' => 'removed@example.org' ), array(), '' );
		$results = ( new Action_Runner( array( $action ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Transient_Field_Bag( array( 'password' => 'Exact password' ) )
		);

		$this->assertSame( 'register_user_role_unavailable', $results->all()[0]['result']->code );
		$this->assertFalse( username_exists( 'removed@example.org' ) );

		$config['role'] = 'subscriber';
		$results = ( new Action_Runner( array( $action ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Transient_Field_Bag( array() )
		);
		$this->assertSame( 'register_user_password_required', $results->all()[0]['result']->code );
		$this->assertSame( array( 'password' ), array_keys( $results->blocking_error()->get_error_data()['field_errors'] ) );
	}

	public function test_password_edge_whitespace_is_rejected_before_user_creation(): void {
		$action  = new Register_User_Action();
		$config  = array(
			'emailField'    => 'email',
			'passwordField' => 'password',
			'role'          => 'subscriber',
		);
		$context = new Action_Context( 1, 2, array( 'email' => 'edge-space@example.org' ), array(), '' );
		$results = ( new Action_Runner( array( $action ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Transient_Field_Bag( array( 'password' => '  Exact internal password  ' ) )
		);

		$this->assertSame( 'register_user_password_edge_whitespace', $results->all()[0]['result']->code );
		$this->assertSame( array( 'password' ), array_keys( $results->blocking_error()->get_error_data()['field_errors'] ) );
		$this->assertFalse( email_exists( 'edge-space@example.org' ) );
	}

	public function test_username_length_failure_is_attributed_to_the_mapped_username_field(): void {
		$action   = new Register_User_Action();
		$username = str_repeat( 'u', 61 );
		$config   = array(
			'emailField'    => 'email',
			'usernameField' => 'username',
			'passwordField' => 'password',
			'role'          => 'subscriber',
			'notifyUser'    => false,
			'notifyAdmin'   => false,
		);
		$context  = new Action_Context(
			1,
			2,
			array(
				'email'    => 'long-login@example.org',
				'username' => $username,
			),
			array(),
			''
		);
		$results  = ( new Action_Runner( array( $action ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Transient_Field_Bag( array( 'password' => 'Exact password' ) )
		);

		$this->assertSame( 'register_user_user_login_too_long', $results->all()[0]['result']->code );
		$this->assertSame( array( 'username' ), array_keys( $results->blocking_error()->get_error_data()['field_errors'] ) );
		$this->assertFalse( username_exists( $username ) );
	}

	public function test_all_notification_combinations_are_best_effort_after_creation(): void {
		$original_admin_email = get_option( 'admin_email' );
		update_option( 'admin_email', 'site-admin@example.org' );

		try {
			foreach (
				array(
					'neither' => array( false, false, array() ),
					'user'    => array( true, false, array( 'notify-user@example.org' ) ),
					'admin'   => array( false, true, array( 'site-admin@example.org' ) ),
					'both'    => array( true, true, array( 'site-admin@example.org', 'notify-both@example.org' ) ),
				) as $suffix => [ $notify_user, $notify_admin, $expected_recipients ]
			) {
				$recipients = array();
				add_filter(
					'pre_wp_mail',
					static function ( $short_circuit, array $attributes ) use ( &$recipients ) {
						$recipients[] = (string) $attributes['to'];
						return true;
					},
					10,
					2
				);
				$email   = 'notify-' . $suffix . '@example.org';
				$action  = new Register_User_Action();
				$context = new Action_Context( 1, 2, array( 'email' => $email ), array(), '' );
				$results = ( new Action_Runner( array( $action ) ) )->run_all(
					array(
						array(
							'type'     => 'register_user',
							'settings' => array(
								'emailField'    => 'email',
								'passwordField' => 'password',
								'role'          => 'subscriber',
								'notifyUser'    => $notify_user,
								'notifyAdmin'   => $notify_admin,
							),
						),
					),
					$context,
					new Transient_Field_Bag( array( 'password' => 'Exact internal password' ) )
				);
				remove_all_filters( 'pre_wp_mail' );

				$this->assertTrue( $results->all()[0]['result']->success, $suffix );
				sort( $recipients );
				sort( $expected_recipients );
				$this->assertSame( $expected_recipients, $recipients, $suffix );
			}
		} finally {
			update_option( 'admin_email', $original_admin_email );
		}
	}
}
