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
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Register_User_Action;
use PressWOW\Forms\Services\Actions\Transient_Field_Bag;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Submission_Attempt_Meta;
use PressWOW\Forms\Services\Submission_Privacy;
use PressWOW\Forms\Services\Submission_Service;

final class SlashingRoundTripIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'pwforms_actions_completed' );
		parent::tear_down();
	}

	public function test_submission_service_preserves_backslashes_quotes_and_unicode_escapes(): void {
		$tricky_value  = 'C:\\Users\\Ada "quoted" \\"escaped\\" \\\\double \\u00fc';
		$tricky_label  = 'Path \\ Label "L" \\u00fc';
		$tricky_title  = 'Host \\ Title "H" \\u00fc';
		$form_title    = 'Form \\ Title "F" \\u00fc';
		$tricky_url    = 'https://example.org/form/?q=a\\b';

		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => wp_slash( $form_title ),
				'post_content' => wp_slash( '<!-- wp:pwforms/textfield {"fieldKey":"note","label":' . wp_json_encode( $tricky_label ) . '} /-->' ),
			)
		);
		$host_id = (int) self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => wp_slash( $tricky_title ),
				'post_content' => sprintf( '<!-- wp:pwforms/form {"formId":%d} /-->', $form_id ),
			)
		);

		$actions_completed = 0;
		add_action(
			'pwforms_actions_completed',
			static function () use ( &$actions_completed ): void {
				++$actions_completed;
			}
		);

		$submission_service = Plugin::instance()->get_service( 'submission' );
		$tokens             = Plugin::instance()->get_service( 'render_generation' );
		$this->assertInstanceOf( Submission_Service::class, $submission_service );
		$this->assertInstanceOf( Render_Generation_Token::class, $tokens );

		$generation = $tokens->verify(
			$tokens->issue( $form_id, $host_id, '', false ),
			$form_id,
			$host_id,
			'',
			$tricky_url
		);
		$this->assertNotWPError( $generation );

		$attempt_id = '9a000000-0000-4000-8000-000000000001';
		$result     = $submission_service->submit(
			$form_id,
			array( 'note' => $tricky_value ),
			$tricky_url,
			$host_id,
			'',
			array(),
			null,
			null,
			$generation,
			$attempt_id
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 1, $actions_completed, 'Exact post_content verification in persist_summary() must succeed with backslashes.' );

		$winner = ( new Submission_Attempt_Meta() )->find( $attempt_id );
		$this->assertInstanceOf( WP_Post::class, $winner );
		$payload = get_post_meta( $winner->ID, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$final   = get_post_meta( $winner->ID, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true );
		$labels  = get_post_meta( $winner->ID, Meta_Keys::SUBMISSION_LABELS, true );

		$this->assertSame( $tricky_value, $payload['note'] );
		$this->assertSame( $tricky_value, $final['note'] );
		$this->assertSame( $tricky_label, $labels['note'] );
		$stored_page_title = (string) get_post_meta( $winner->ID, Meta_Keys::SUBMISSION_PAGE_TITLE, true );
		$this->assertSame( get_the_title( $host_id ), $stored_page_title );
		$this->assertStringContainsString( 'Host \\ Title', $stored_page_title );
		$this->assertStringContainsString( '\\u00fc', $stored_page_title );
		$this->assertStringContainsString( get_the_title( $form_id ), $winner->post_title );
		$this->assertStringContainsString( 'Form \\ Title', $winner->post_title );
		$this->assertStringContainsString( '\\u00fc', $winner->post_title );
		$this->assertStringContainsString( '\\u00fc', $winner->post_content );
		$this->assertStringContainsString( 'C:\\Users\\Ada', $winner->post_content );
	}

	public function test_response_service_preserves_backslashes_quotes_and_unicode_escapes(): void {
		$tricky_value = 'Draft \\ "quote" \\"escaped\\" \\\\double \\u00fc';
		$tricky_label = 'Note \\ "L" \\u00fc';
		$tricky_title = 'Multi Host \\ "Q" \\u00fc';
		$form_title   = 'Multi Form \\ "F" \\u00fc';

		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => wp_slash( $form_title ),
				'post_content' => wp_slash(
					'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"note","label":' . wp_json_encode( $tricky_label ) . '} /--><!-- /wp:pwforms/page -->'
					. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /--><!-- /wp:pwforms/page -->'
				),
			)
		);
		$host_id = (int) self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => wp_slash( $tricky_title ),
				'post_content' => sprintf( '<!-- wp:pwforms/form {"formId":%d} /-->', $form_id ),
			)
		);

		$response_service = Plugin::instance()->get_service( 'response' );
		$tokens           = Plugin::instance()->get_service( 'render_generation' );
		$this->assertInstanceOf( Response_Service::class, $response_service );
		$this->assertInstanceOf( Render_Generation_Token::class, $tokens );

		$generation = $tokens->verify(
			$tokens->issue( $form_id, $host_id, '', false ),
			$form_id,
			$host_id,
			'',
			'https://example.org/'
		);
		$this->assertNotWPError( $generation );

		$draft = $response_service->create_draft(
			$form_id,
			'https://example.org/',
			'Agent\\1.0 \\u00fc',
			'198.51.100.10',
			$host_id,
			'',
			$generation->placement->provenance,
			$generation
		);
		$this->assertIsArray( $draft );
		$response_id       = (int) $draft['response_id'];
		$stored_page_title = (string) get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true );
		$draft_post_title  = (string) get_post_field( 'post_title', $response_id );
		$this->assertSame( get_the_title( $host_id ), $stored_page_title );
		$this->assertStringContainsString( 'Multi Host \\', $stored_page_title );
		$this->assertStringContainsString( '\\u00fc', $stored_page_title );
		$this->assertStringContainsString( get_the_title( $form_id ), $draft_post_title );
		$this->assertStringContainsString( 'Multi Form \\', $draft_post_title );
		$this->assertStringContainsString( '\\u00fc', $draft_post_title );
		$this->assertSame( 'Agent\\1.0 \\u00fc', get_post_meta( $response_id, Meta_Keys::USER_AGENT, true ) );

		$pages  = $generation->snapshot['pages'];
		$saved0 = $response_service->save_page( $response_id, 0, array( 'note' => $tricky_value ), $pages );
		$this->assertIsArray( $saved0 );
		$this->assertSame( $tricky_value, $response_service->get_payload( $response_id )['note'] );
		$this->assertStringContainsString( '\\u00fc', (string) get_post_field( 'post_content', $response_id ) );

		$saved1 = $response_service->save_page( $response_id, 1, array( 'email' => 'ada@example.org' ), $pages );
		$this->assertIsArray( $saved1 );
		$completed = $response_service->complete( $response_id );
		$this->assertIsArray( $completed );

		$stored_payload       = get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$stored_labels        = get_post_meta( $response_id, Meta_Keys::SUBMISSION_LABELS, true );
		$completed_post_title = (string) get_post_field( 'post_title', $response_id );
		$this->assertSame( $tricky_value, $stored_payload['note'] );
		$this->assertSame( $tricky_label, $stored_labels['note'] );
		$this->assertStringContainsString( get_the_title( $form_id ), $completed_post_title );
		$this->assertStringContainsString( 'Multi Form \\', $completed_post_title );
		$this->assertStringContainsString( '\\u00fc', $completed_post_title );
		$this->assertStringContainsString( '\\u00fc', (string) get_post_field( 'post_content', $response_id ) );
	}

	public function test_submission_privacy_preserves_backslashes_quotes_and_unicode_escapes_during_erasure(): void {
		$sibling = 'Keep \\\\ C:\\Dir\\File "q" \\u00fc';
		$post_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Privacy Slashing Test',
				'post_content' => wp_slash( 'Email: erase@example.org; Sibling: ' . $sibling ),
			)
		);
		$payload = array(
			'email'   => 'erase@example.org',
			'sibling' => $sibling,
		);
		update_post_meta( $post_id, Meta_Keys::SUBMISSION_PAYLOAD, wp_slash( $payload ) );
		update_post_meta( $post_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, wp_slash( $payload ) );

		$result = ( new Submission_Privacy() )->erase_personal_data( 'erase@example.org', 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$updated_payload = get_post_meta( $post_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$updated_final   = get_post_meta( $post_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true );
		$this->assertSame( 'xxxxx@deleted', $updated_payload['email'] );
		$this->assertSame( $sibling, $updated_payload['sibling'] );
		$this->assertSame( $sibling, $updated_final['sibling'] );
		$this->assertSame( 'Email: xxxxx@deleted; Sibling: ' . $sibling, (string) get_post_field( 'post_content', $post_id ) );
	}

	public function test_submission_attempt_meta_preserves_backslashes_quotes_and_unicode_escapes(): void {
		$post_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Submission_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$meta     = new Submission_Attempt_Meta();
		$response = array(
			'success'      => true,
			'confirmation' => array(
				'redirect_url' => '',
				'message'      => 'Done \\\\ "hi" \\u00fc',
			),
		);

		$this->assertTrue( $meta->attach( $post_id, '8b000000-0000-4000-8000-000000000002', str_repeat( 'a', 64 ), 'completed' ) );
		$this->assertTrue( $meta->store_public_result( $post_id, $response ) );
		$this->assertSame( $response, $meta->public_result( $post_id ) );
	}

	public function test_register_user_action_preserves_backslashes_quotes_and_unicode_in_profile_and_password(): void {
		$first    = 'Ada\\One "q" \\u00fc';
		$last     = 'Lovelace\\\\Two \\u00fc';
		$display  = 'Ada\\Disp "D" \\\\ \\u00fc';
		$password = 'Pass\\1\\\\2\\"3\\u00fc!';

		$action  = new Register_User_Action();
		$config  = $action->sanitize(
			array(
				'emailField'       => 'email',
				'usernameField'    => 'username',
				'passwordField'    => 'password',
				'firstNameField'   => 'first',
				'lastNameField'    => 'last',
				'displayNameField' => 'display',
				'websiteField'     => 'website',
				'role'             => 'subscriber',
				'notifyUser'       => false,
				'notifyAdmin'      => false,
			)
		);
		$context = new Action_Context(
			1,
			2,
			array(
				'email'    => 'slash.user@example.org',
				'username' => 'slashuser',
				'first'    => $first,
				'last'     => $last,
				'display'  => $display,
				'website'  => 'https://example.org/profile',
			),
			array(),
			'https://example.org/register/'
		);

		$results = ( new Action_Runner( array( $action ) ) )->run_all(
			array( array( 'type' => 'register_user', 'settings' => $config ) ),
			$context,
			new Transient_Field_Bag( array( 'password' => $password ) )
		);

		$stored = $results->to_storage()[0];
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
