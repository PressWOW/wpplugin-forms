<?php
/**
 * Register User blocking projection integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Field_Page_Validator;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Submission_Service;

final class RegisterUserBlockingResponseIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'pwforms_submission_stored' );
		parent::tear_down();
	}

	public function test_direct_submission_returns_validation_error_after_storing_blocking_audit(): void {
		self::factory()->user->create( array( 'user_login' => 'direct-existing', 'user_email' => 'direct-existing@example.org' ) );
		$form_id = $this->create_form( false );
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
		$sensitive = $service->sensitive_values_for_form(
			$form_id,
			array( 'email' => 'direct-existing@example.org' ),
			array( 'password' => 'Exact internal password' )
		);
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );
		$submission_id = 0;
		add_action(
			'pwforms_submission_stored',
			static function ( int $stored_id ) use ( &$submission_id ): void {
				$submission_id = $stored_id;
			}
		);

		$result = $service->submit(
			$form_id,
			array( 'email' => 'direct-existing@example.org' ),
			'https://example.org/register/',
			0,
			'',
			array(),
			$sensitive
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertSame( array( 'email' ), array_keys( $result->get_error_data()['field_errors'] ) );
		$this->assertGreaterThan( 0, $submission_id );
		$this->assertSame( 'publish', get_post_status( $submission_id ) );
		$this->assertSame( 'register_user_email_exists', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true )[0]['code'] );
	}

	public function test_multi_page_completion_returns_same_error_and_keeps_published_audit(): void {
		self::factory()->user->create( array( 'user_login' => 'multi-existing', 'user_email' => 'multi-existing@example.org' ) );
		$form_id    = $this->create_form( true );
		$parser     = new Form_Schema_Parser();
		$email      = new Email_Service();
		$resolver   = new Action_Resolver();
		$embed      = new Embed_Settings_Resolver( $resolver );
		$submission = new Submission_Service(
			$parser,
			$email,
			action_runner: new Action_Runner(),
			action_resolver: $resolver,
			embed_resolver: $embed
		);
		$response = new Response_Service(
			$email,
			$submission,
			$parser,
			new Field_Page_Validator( $submission ),
			$embed
		);
		$draft       = $response->create_draft( $form_id, 'https://example.org/register/' );
		$response_id = (int) $draft['response_id'];
		$pages       = $parser->parse_pages( $form_id );
		$response->save_page( $response_id, 0, array( 'email' => 'multi-existing@example.org' ), array( 'email' => 'Email' ), $pages );
		$response->save_page( $response_id, 1, array(), array(), $pages );
		$sensitive = $submission->sensitive_values_for_form(
			$form_id,
			array( 'email' => 'multi-existing@example.org' ),
			array( 'password' => 'Exact internal password' ),
			array( 'email', 'password' )
		);
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );
		$this->assertSame( array( 'email' => 'multi-existing@example.org' ), $response->get_payload( $response_id ) );
		$frozen = get_post_meta( $response_id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$this->assertSame( 'register_user', $frozen['actions'][0]['type'] ?? '', wp_json_encode( $frozen ) );
		$this->assertSame( 'email', $frozen['actions'][0]['settings']['emailField'] ?? '', wp_json_encode( $frozen ) );

		$result = $response->complete( $response_id, array(), null, $sensitive );
		$stored = get_post_meta( $response_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertSame( 'register_user_email_exists', $stored[0]['code'] );
		$this->assertSame( array( 'email' ), array_keys( $result->get_error_data()['field_errors'] ) );
		$this->assertSame( 'publish', get_post_status( $response_id ) );
	}

	private function create_form( bool $multi_page ): int {
		$fields = '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->';
		if ( $multi_page ) {
			$content = '<!-- wp:pwforms/page {"pageIndex":0} -->' . $fields . '<!-- /wp:pwforms/page -->'
				. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /--><!-- /wp:pwforms/page -->';
		} else {
			$content = $fields . '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->';
		}
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Register User blocking form',
				'post_content' => $content,
			)
		);
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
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
			)
		);
		return $form_id;
	}
}
