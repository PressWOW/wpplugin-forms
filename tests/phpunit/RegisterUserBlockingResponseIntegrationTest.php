<?php
/**
 * Register User blocking projection integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Submission_Service;

final class RegisterUserBlockingResponseIntegrationTest extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->as_user( $this->create_user_with_role( 'administrator' ) );
		$this->capture_wp_mail();
	}

	public function test_direct_and_multipage_blocking_errors_publish_audit_and_return_field_errors(): void {
		self::factory()->user->create( array( 'user_login' => 'existing-direct', 'user_email' => 'existing-direct@example.org' ) );
		self::factory()->user->create( array( 'user_login' => 'existing-multi', 'user_email' => 'existing-multi@example.org' ) );

		$parser     = new Form_Schema_Parser();
		$email      = new Email_Service();
		$resolver   = new Action_Resolver();
		$embed      = new Embed_Settings_Resolver( $resolver );
		$submission = new Submission_Service( $parser, $email, action_runner: new Action_Runner(), action_resolver: $resolver, embed_resolver: $embed );

		// Direct submission.
		$direct_form   = $this->create_registration_form( false );
		$submission_id = 0;
		$this->track_filter( 'pwforms_submission_stored', static function ( int $id ) use ( &$submission_id ): void { $submission_id = $id; } );

		$direct_sensitive = $submission->sensitive_values_for_form( $direct_form, array( 'email' => 'existing-direct@example.org' ), array( 'password' => 'Exact internal password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $direct_sensitive );

		$direct_err = $submission->submit( $direct_form, array( 'email' => 'existing-direct@example.org' ), 'https://example.org/register/', 0, '', array(), $direct_sensitive );
		$this->assertWPError( $direct_err );
		$this->assertSame( 'pwforms_validation_failed', $direct_err->get_error_code() );
		$this->assertSame( array( 'email' ), array_keys( $direct_err->get_error_data()['field_errors'] ) );
		$this->assertSame( 'publish', get_post_status( $submission_id ) );
		$this->assertSame( 'register_user_email_exists', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true )[0]['code'] );

		// Multi-page response completion.
		$multi_form  = $this->create_registration_form( true );
		$draft       = $submission->create_draft( $multi_form, 'https://example.org/register/' );
		$response_id = (int) $draft['response_id'];
		$pages       = $parser->parse_pages( $multi_form );
		$submission->save_page( $response_id, 0, array( 'email' => 'existing-multi@example.org' ), array( 'email' => 'Email' ), $pages );
		$submission->save_page( $response_id, 1, array(), array(), $pages );

		$multi_sensitive = $submission->sensitive_values_for_form( $multi_form, array( 'email' => 'existing-multi@example.org' ), array( 'password' => 'Exact internal password' ), array( 'email', 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $multi_sensitive );

		$multi_err = $submission->complete_response( $response_id, array(), null, $multi_sensitive );
		$this->assertWPError( $multi_err );
		$this->assertSame( 'pwforms_validation_failed', $multi_err->get_error_code() );
		$this->assertSame( array( 'email' ), array_keys( $multi_err->get_error_data()['field_errors'] ) );
		$this->assertSame( 'publish', get_post_status( $response_id ) );
		$this->assertSame( 'register_user_email_exists', get_post_meta( $response_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true )[0]['code'] );
	}

	private function create_registration_form( bool $multi_page ): int {
		$email = '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->';
		$pw    = '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->';
		$body  = $multi_page
			? '<!-- wp:pwforms/page {"pageIndex":0} -->' . $email . '<!-- /wp:pwforms/page --><!-- wp:pwforms/page {"pageIndex":1} -->' . $pw . '<!-- /wp:pwforms/page -->'
			: $email . $pw;

		return $this->create_form(
			$body,
			array(
				Meta_Keys::ACTIONS => array(
					array(
						'id'       => '55555555-5555-4555-8555-555555555555',
						'type'     => 'register_user',
						'settings' => array(
							'emailField'    => 'email',
							'passwordField' => 'password',
							'role'          => 'subscriber',
							'notifyUser'    => false,
							'notifyAdmin'   => false,
							'userIdOutput'  => 'User ID',
						),
					),
				),
			)
		);
	}
}
