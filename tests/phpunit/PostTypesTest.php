<?php
/**
 * Post type registration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

final class PostTypesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		( new Meta_Registrar() )->register_meta();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;

		parent::tear_down();
	}

	public function test_forms_and_submissions_post_types_are_registered(): void {
		$this->assertTrue( post_type_exists( Form_Post_Type::POST_TYPE ) );
		$this->assertTrue( post_type_exists( Submission_Post_Type::POST_TYPE ) );
	}

	public function test_forms_are_private_but_rest_enabled(): void {
		$post_type = get_post_type_object( Form_Post_Type::POST_TYPE );

		$this->assertInstanceOf( WP_Post_Type::class, $post_type );
		$this->assertFalse( $post_type->public );
		$this->assertFalse( $post_type->publicly_queryable );
		$this->assertTrue( $post_type->show_ui );
		$this->assertTrue( $post_type->show_in_rest );
	}

	public function test_registered_meta_is_available_to_rest_post_type_controllers(): void {
		$this->assertTrue( post_type_supports( Form_Post_Type::POST_TYPE, 'custom-fields' ) );
		$this->assertTrue( post_type_supports( Submission_Post_Type::POST_TYPE, 'custom-fields' ) );
	}

	public function test_submission_read_model_supports_rest_fields_but_not_revisions(): void {
		// WordPress keys REST response fields from these supports. Human editing is
		// disabled by immutable capabilities and the dedicated REST controller.
		$this->assertTrue( post_type_supports( Submission_Post_Type::POST_TYPE, 'editor' ) );
		$this->assertTrue( post_type_supports( Submission_Post_Type::POST_TYPE, 'title' ) );
		$this->assertTrue( post_type_supports( Submission_Post_Type::POST_TYPE, 'custom-fields' ) );
		$this->assertFalse( post_type_supports( Submission_Post_Type::POST_TYPE, 'revisions' ) );
	}

	public function test_results_column_renders_plain_text_from_block_content(): void {
		$submission_id = self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">Submission</h2><!-- /wp:heading -->'
					. '<!-- wp:paragraph --><p><strong>Name:</strong> Ada &amp; Bob</p><!-- /wp:paragraph -->',
			)
		);

		ob_start();
		Submission_Post_Type::render_results_column( 'pwforms_results', $submission_id );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'class="pwforms-submission-results"', $output );
		$this->assertStringNotContainsString( 'style="', $output );
		$this->assertStringContainsString( "Submission\nName: Ada &amp; Bob", $output );
		$this->assertStringNotContainsString( '&lt;!-- wp:', $output );
		$this->assertStringNotContainsString( '&lt;strong&gt;', $output );
	}

	public function test_submission_list_removes_bulk_edit_but_keeps_erasure(): void {
		$this->assertSame(
			array( 'trash' => 'Move to Trash' ),
			Submission_Post_Type::remove_bulk_edit_action(
				array(
					'edit'  => 'Edit',
					'trash' => 'Move to Trash',
				)
			)
		);
	}

	public function test_default_template_wraps_starter_fields_in_a_single_page(): void {
		$template = Form_Post_Type::get_default_template();

		$this->assertCount( 1, $template );
		$this->assertSame( 'pwforms/page', $template[0][0] );
		$this->assertSame( 0, $template[0][1]['pageIndex'] );

		$inner       = $template[0][2];
		$block_names = array_map( static fn( array $block ): string => $block[0], $inner );

		// An H2 heading (the visible page title) first, then five starter fields,
		// then an empty paragraph (an "add a control here" insertion point) BETWEEN
		// the fields and the buttons group, then the buttons group — all nested in
		// the page.
		$this->assertSame(
			array(
				'core/heading',
				'pwforms/textfield',
				'pwforms/textfield',
				'pwforms/textfield',
				'pwforms/textfield',
				'pwforms/textarea',
				'core/paragraph',
				'pwforms/buttons',
			),
			$block_names
		);

		// The leading heading is a level-2 heading.
		$this->assertSame( 'core/heading', $inner[0][0] );
		$this->assertSame( 2, $inner[0][1]['level'] );

		// The buttons group still carries one submit button.
		$buttons = end( $inner );
		$this->assertSame( 'pwforms/button', $buttons[2][0][0] );
		$this->assertSame( 'submit', $buttons[2][0][1]['action'] );

		$starter_fields = array_slice( $inner, 1, 5 );
		foreach ( $starter_fields as $field ) {
			$this->assertArrayNotHasKey( 'fieldKey', $field[1] );
		}
		$this->assertSame( 'email', $starter_fields[2][1]['inputType'] );
		$this->assertSame( 'tel', $starter_fields[3][1]['inputType'] );
		$this->assertStringNotContainsString( 'fieldKey', wp_json_encode( $template ) );
	}

	public function test_default_template_parses_to_one_page(): void {
		// Build the form markup the way the editor serializes the default template
		// (an H2 heading, the five starter fields, an empty paragraph, then the
		// buttons inside one pwforms/page), then prove the schema parser sees
		// exactly one page and the heading/paragraph are ignored (not fields).
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:core/heading {"level":2} --><h2></h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textfield {"label":"Name"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Company"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Phone","inputType":"tel"} /-->'
			. '<!-- wp:pwforms/textarea {"label":"Message"} /-->'
			. '<!-- wp:core/paragraph --><p></p><!-- /wp:core/paragraph -->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Submit","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Default Template Form',
				'post_content' => $content,
			)
		);

		$pages = ( new \PressWOW\Forms\Services\Form_Schema_Parser() )->parse_pages( $form_id );

		$this->assertCount( 1, $pages );
		$this->assertSame( 0, $pages[0]['index'] );
		// Five starter fields; the H2 heading and paragraph are not fields.
		$this->assertSame(
			array( 'name', 'company', 'email', 'phone', 'message' ),
			$pages[0]['field_keys']
		);

		$schema = ( new \PressWOW\Forms\Services\Form_Schema_Parser() )->parse_form( $form_id );
		$this->assertSame( 'email', $schema['email']['inputType'] );
		$this->assertSame( 'tel', $schema['phone']['inputType'] );

		$html = ( new \PressWOW\Forms\Services\Form_Renderer(
			new \PressWOW\Forms\Services\Form_Schema_Parser()
		) )->render( $form_id );
		$this->assertStringContainsString( 'name="email"', $html );
		$this->assertStringContainsString( 'type="text"', $html );
		$this->assertStringContainsString( 'inputmode="email"', $html );
		$this->assertStringContainsString( 'autocomplete="email"', $html );
		$this->assertStringContainsString( 'name="phone"', $html );
		$this->assertStringContainsString( 'type="tel"', $html );
	}

	public function test_object_meta_sanitizer_recursively_cleans_payloads(): void {
		$registrar = new Meta_Registrar();

		$this->assertSame(
			array(
				'name'   => 'Ada',
				'nested' => array(
					'flag' => true,
					'note' => "Hello\nWorld",
				),
			),
			$registrar->sanitize_object_meta(
				array(
					'Name!'  => '<b>Ada</b>',
					''       => 'ignored',
					'nested' => array(
						'flag' => true,
						'note' => "<script>alert(1)</script>Hello\nWorld",
					),
				)
			)
		);

		$this->assertSame( array(), $registrar->sanitize_object_meta( 'not-an-array' ) );
	}

	public function test_form_meta_can_be_updated_through_core_rest_endpoint(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$registered_meta = get_registered_meta_keys( 'post', Form_Post_Type::POST_TYPE );
		$this->assertArrayHasKey( Meta_Keys::RECIPIENT_EMAIL, $registered_meta );

		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'REST Meta Form',
			)
		);

		$options = rest_do_request( new WP_REST_Request( 'OPTIONS', '/wp/v2/pwforms_form/' . $form_id ) );
		$schema  = $options->get_data()['schema']['properties'] ?? array();

		$this->assertArrayHasKey( 'meta', $schema );
		$this->assertArrayHasKey( Meta_Keys::RECIPIENT_EMAIL, $schema['meta']['properties'] );

		$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id );
		$request->set_body_params(
			array(
				'meta' => array(
					Meta_Keys::RECIPIENT_EMAIL => 'editor@example.org',
					Meta_Keys::EMAIL_SUBJECT   => 'REST Subject',
				),
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'editor@example.org', get_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, true ) );
		$this->assertSame( 'REST Subject', get_post_meta( $form_id, Meta_Keys::EMAIL_SUBJECT, true ) );
	}
}
