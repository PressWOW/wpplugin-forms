<?php
/**
 * Integration regression tests proving wp_slash() preserves backslashes, quotes,
 * and escaped Unicode sequences across programmatic WP post/meta/user writes.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Register_User_Action;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Submission_Attempt_Meta;
use PressWOW\Forms\Services\Submission_Privacy;
use PressWOW\Forms\Services\Submission_Service;

final class SlashingRoundTripIntegrationTest extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->capture_wp_mail();
	}

	public function test_submission_service_preserves_backslashes_quotes_and_unicode_escapes(): void {
		$tricky_value = 'C:\\Users\\Ada "quoted" \\"escaped\\" \\\\double \\u00fc';
		$tricky_label = 'Path \\ Label "L" \\u00fc';
		$tricky_title = 'Host \\ Title "H" \\u00fc';
		$form_title   = 'Form \\ Title "F" \\u00fc';
		$tricky_url   = 'https://example.org/form/?q=a\\b';

		$form_id = $this->create_form(
			wp_slash( '<!-- wp:pwforms/textfield {"fieldKey":"note","label":' . wp_json_encode( $tricky_label ) . '} /-->' ),
			array(),
			array( 'post_title' => wp_slash( $form_title ) )
		);
		$host_id = $this->create_landing_page( $form_id, array(), array( 'post_title' => wp_slash( $tricky_title ) ) );

		$actions_completed = 0;
		$this->track_filter( 'pwforms_actions_completed', static function () use ( &$actions_completed ): void { ++$actions_completed; } );

		$submission_service = Plugin::instance()->get_service( 'submission' );
		$tokens             = Plugin::instance()->get_service( 'render_generation' );
		$this->assertInstanceOf( Submission_Service::class, $submission_service );
		$this->assertInstanceOf( Render_Generation_Token::class, $tokens );

		$generation = $tokens->verify( $tokens->issue( $form_id, $host_id, '', false ), $form_id, $host_id, '', $tricky_url );
		$this->assertNotWPError( $generation );

		$attempt_id = '9a000000-0000-4000-8000-000000000001';
		$result     = $submission_service->submit( $form_id, array( 'note' => $tricky_value ), $tricky_url, $host_id, '', array(), null, null, $generation, $attempt_id );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 1, $actions_completed );

		$winner = ( new Submission_Attempt_Meta() )->find( $attempt_id );
		$this->assertInstanceOf( WP_Post::class, $winner );
		$this->assertSame( $tricky_value, get_post_meta( $winner->ID, Meta_Keys::SUBMISSION_PAYLOAD, true )['note'] );
		$this->assertSame( $tricky_value, get_post_meta( $winner->ID, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true )['note'] );
		$this->assertSame( $tricky_label, get_post_meta( $winner->ID, Meta_Keys::SUBMISSION_LABELS, true )['note'] );
		$this->assertSame( get_the_title( $host_id ), (string) get_post_meta( $winner->ID, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertStringContainsString( '\\u00fc', $winner->post_title );
		$this->assertStringContainsString( 'C:\\Users\\Ada', $winner->post_content );
	}

	public function test_response_service_preserves_backslashes_quotes_and_unicode_escapes(): void {
		$tricky_value = 'Draft \\ "quote" \\"escaped\\" \\\\double \\u00fc';
		$tricky_label = 'Note \\ "L" \\u00fc';
		$tricky_title = 'Multi Host \\ "Q" \\u00fc';
		$form_title   = 'Multi Form \\ "F" \\u00fc';

		$form_id = $this->create_form(
			wp_slash(
				'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"note","label":' . wp_json_encode( $tricky_label ) . '} /--><!-- /wp:pwforms/page -->'
				. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /--><!-- /wp:pwforms/page -->'
			),
			array(),
			array( 'post_title' => wp_slash( $form_title ) )
		);
		$host_id = $this->create_landing_page( $form_id, array(), array( 'post_title' => wp_slash( $tricky_title ) ) );

		$submission_service = Plugin::instance()->get_service( 'submission' );
		$tokens             = Plugin::instance()->get_service( 'render_generation' );
		$this->assertInstanceOf( Submission_Service::class, $submission_service );
		$this->assertInstanceOf( Render_Generation_Token::class, $tokens );

		$generation = $tokens->verify( $tokens->issue( $form_id, $host_id, '', false ), $form_id, $host_id, '', 'https://example.org/' );
		$this->assertNotWPError( $generation );

		$draft = $submission_service->create_draft( $form_id, 'https://example.org/', 'Agent\\1.0 \\u00fc', '198.51.100.10', $host_id, '', $generation->placement->provenance, $generation );
		$this->assertIsArray( $draft );
		$response_id = (int) $draft['response_id'];
		$this->assertSame( get_the_title( $host_id ), (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertSame( 'Agent\\1.0 \\u00fc', get_post_meta( $response_id, Meta_Keys::USER_AGENT, true ) );

		$pages = $generation->snapshot['pages'];
		$this->assertIsArray( $submission_service->save_page( $response_id, 0, array( 'note' => $tricky_value ), array( 'note' => $tricky_label ), $pages ) );
		$this->assertSame( $tricky_value, $submission_service->get_payload( $response_id )['note'] );
		$this->assertIsArray( $submission_service->save_page( $response_id, 1, array( 'email' => 'ada@example.org' ), array( 'email' => 'Email' ), $pages ) );
		$this->assertIsArray( $submission_service->complete_response( $response_id ) );

		$this->assertSame( $tricky_value, get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true )['note'] );
		$this->assertSame( $tricky_label, get_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, true )['note'] );
		$this->assertStringContainsString( '\\u00fc', (string) get_post_field( 'post_title', $response_id ) );
		$this->assertStringContainsString( '\\u00fc', (string) get_post_field( 'post_content', $response_id ) );
	}

	public function test_privacy_attempt_meta_and_register_user_preserve_backslashes_and_unicode(): void {
		$sibling = 'Keep \\\\ C:\\Dir\\File "q" \\u00fc';
		$post_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Privacy Slashing Test',
				'post_content' => wp_slash( 'Email: erase@example.org; Sibling: ' . $sibling ),
			)
		);
		$payload = array( 'email' => 'erase@example.org', 'sibling' => $sibling );
		update_post_meta( $post_id, Meta_Keys::SUBMISSION_PAYLOAD, wp_slash( $payload ) );
		update_post_meta( $post_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, wp_slash( $payload ) );

		$erased = ( new Submission_Privacy() )->erase_personal_data( 'erase@example.org', 1 );
		$this->assertTrue( $erased['items_removed'] );
		$this->assertFalse( $erased['items_retained'] );
		$this->assertSame( 'xxxxx@deleted', get_post_meta( $post_id, Meta_Keys::SUBMISSION_PAYLOAD, true )['email'] );
		$this->assertSame( $sibling, get_post_meta( $post_id, Meta_Keys::SUBMISSION_PAYLOAD, true )['sibling'] );
		$this->assertSame( $sibling, get_post_meta( $post_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true )['sibling'] );
		$this->assertSame( 'Email: xxxxx@deleted; Sibling: ' . $sibling, (string) get_post_field( 'post_content', $post_id ) );

		// Attempt meta round-trip.
		$meta     = new Submission_Attempt_Meta();
		$response = array( 'success' => true, 'confirmation' => array( 'redirect_url' => '', 'message' => 'Done \\\\ "hi" \\u00fc' ) );
		$this->assertTrue( $meta->attach( $post_id, '8b000000-0000-4000-8000-000000000002', str_repeat( 'a', 64 ), 'completed' ) );
		$this->assertTrue( $meta->store_public_result( $post_id, $response ) );
		$this->assertSame( $response, $meta->public_result( $post_id ) );

		// Register User action profile & password round-trip.
		$first    = 'Ada\\One "q" \\u00fc';
		$last     = 'Lovelace\\\\Two \\u00fc';
		$display  = 'Ada\\Disp "D" \\\\ \\u00fc';
		$password = 'Pass\\1\\\\2\\"3\\u00fc!';
		$action   = new Register_User_Action();
		$config   = $action->sanitize(
			array(
				'emailField' => 'email', 'usernameField' => 'username', 'passwordField' => 'password',
				'firstNameField' => 'first', 'lastNameField' => 'last', 'displayNameField' => 'display',
				'websiteField' => 'website', 'role' => 'subscriber', 'notifyUser' => false, 'notifyAdmin' => false,
			)
		);
		$context  = new Action_Context(
			1,
			2,
			array( 'email' => 'slash.user@example.org', 'username' => 'slashuser', 'first' => $first, 'last' => $last, 'display' => $display, 'website' => 'https://example.org/profile' ),
			array(),
			'https://example.org/register/'
		);
		$stored   = ( new Action_Runner( $this->action_registry( array( $action ) ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Sensitive_Values( array( 'password' => $password ), array( 'password' => 'Password' ) )
		)->to_storage()[0];

		$this->assertTrue( $stored['success'] );
		$user_id = (int) $stored['meta']['userId'];
		$user    = get_userdata( $user_id );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $first, $user->first_name );
		$this->assertSame( $last, $user->last_name );
		$this->assertSame( $display, $user->display_name );
		$this->assertTrue( wp_check_password( $password, $user->user_pass, $user_id ) );
	}
}
