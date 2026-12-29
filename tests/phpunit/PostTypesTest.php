<?php
/**
 * Post type and default form seeding integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class PostTypesTest extends Integration_Test_Case {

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

	public function test_post_types_and_supports_match_contract(): void {
		$this->assertTrue( post_type_exists( Form_Post_Type::POST_TYPE ) );
		$this->assertTrue( post_type_exists( Submission_Post_Type::POST_TYPE ) );

		$form_type = get_post_type_object( Form_Post_Type::POST_TYPE );
		$this->assertInstanceOf( WP_Post_Type::class, $form_type );
		$this->assertFalse( $form_type->public );
		$this->assertFalse( $form_type->publicly_queryable );
		$this->assertTrue( $form_type->show_ui );
		$this->assertTrue( $form_type->show_in_rest );

		$this->assertTrue( post_type_supports( Form_Post_Type::POST_TYPE, 'custom-fields' ) );
		$this->assertTrue( post_type_supports( Submission_Post_Type::POST_TYPE, 'editor' ) );
		$this->assertTrue( post_type_supports( Submission_Post_Type::POST_TYPE, 'title' ) );
		$this->assertTrue( post_type_supports( Submission_Post_Type::POST_TYPE, 'custom-fields' ) );
		$this->assertFalse( post_type_supports( Submission_Post_Type::POST_TYPE, 'revisions' ) );
	}

	public function test_new_form_seeds_canonical_email_action_and_does_not_reseed_when_cleared(): void {
		update_option( 'admin_email', 'owner@example.org' );

		$form_id = $this->create_form( '' );
		$seeded  = get_post_meta( $form_id, Meta_Keys::ACTIONS, true );

		$this->assertIsArray( $seeded );
		$this->assertCount( 1, $seeded );
		$this->assertTrue( wp_is_uuid( (string) ( $seeded[0]['id'] ?? '' ), 4 ) );
		$this->assertSame( 'email', $seeded[0]['type'] ?? null );
		$this->assertSame( '', $seeded[0]['requirement'] ?? null );
		$this->assertSame( 'owner@example.org', $seeded[0]['settings']['to'] ?? null );

		// Explicitly clearing actions and updating the form must never re-seed.
		update_post_meta( $form_id, Meta_Keys::ACTIONS, array() );
		wp_update_post(
			array(
				'ID'         => $form_id,
				'post_title' => 'Updated Form Without Actions',
			)
		);
		$this->assertSame( array(), get_post_meta( $form_id, Meta_Keys::ACTIONS, true ) );

		// Explicit empty actions passed on initial insert via meta_input are respected.
		$explicit_empty_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Explicit Empty Actions',
				'meta_input'  => array( Meta_Keys::ACTIONS => array() ),
			)
		);
		$this->assertSame( array(), get_post_meta( $explicit_empty_id, Meta_Keys::ACTIONS, true ) );

		// Creating a form via WP REST without meta._pwforms_actions must also preserve the seeded Email action,
		// and updating an unrelated meta key via REST must not wipe _pwforms_actions.
		$this->as_user( $this->create_user_with_role( 'administrator' ) );
		$rest_create = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE,
			array(
				'status'  => 'publish',
				'title'   => 'REST Seeded Form',
				'content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		$this->assertSame( 201, $rest_create->get_status() );
		$rest_id      = (int) $rest_create->get_data()['id'];
		$rest_actions = get_post_meta( $rest_id, Meta_Keys::ACTIONS, true );
		$this->assertIsArray( $rest_actions );
		$this->assertCount( 1, $rest_actions, 'REST-created pwforms_form must retain seeded default Email action.' );
		$this->assertSame( 'email', $rest_actions[0]['type'] ?? null );

		$rest_update = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $rest_id,
			array( 'meta' => array( Meta_Keys::LABEL_POSITION => 'inside' ) )
		);
		$this->assertSame( 200, $rest_update->get_status() );
		$after_meta_update = get_post_meta( $rest_id, Meta_Keys::ACTIONS, true );
		$this->assertCount( 1, is_array( $after_meta_update ) ? $after_meta_update : array(), 'Updating unrelated meta via REST must not wipe _pwforms_actions.' );
	}

	public function test_submission_admin_results_column_and_bulk_actions(): void {
		$submission_id = (int) self::factory()->post->create(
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

	public function test_default_template_wraps_starter_fields_in_one_page_and_renders(): void {
		$template = Form_Post_Type::get_default_template();

		$this->assertCount( 1, $template );
		$this->assertSame( 'pwforms/page', $template[0][0] );
		$this->assertSame( 0, $template[0][1]['pageIndex'] );

		$inner       = $template[0][2];
		$block_names = array_map( static fn( array $block ): string => $block[0], $inner );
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
		$this->assertSame( 2, $inner[0][1]['level'] );
		$buttons = end( $inner );
		$this->assertSame( 'pwforms/button', $buttons[2][0][0] );
		$this->assertSame( 'submit', $buttons[2][0][1]['action'] );
		$this->assertStringNotContainsString( 'fieldKey', (string) wp_json_encode( $template ) );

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

		$form_id = $this->create_form( $content, array(), array( 'post_title' => 'Default Template Form' ) );
		$parser  = new Form_Schema_Parser();
		$pages   = $parser->parse_pages( $form_id );

		$this->assertCount( 1, $pages );
		$this->assertSame( array( 'name', 'company', 'email', 'phone', 'message' ), $pages[0]['field_keys'] );

		$html = ( new Form_Renderer( $parser ) )->render( $form_id );
		$this->assertStringContainsString( 'name="email"', $html );
		$this->assertStringContainsString( 'inputmode="email"', $html );
		$this->assertStringContainsString( 'autocomplete="email"', $html );
		$this->assertStringContainsString( 'name="phone"', $html );
		$this->assertStringContainsString( 'type="tel"', $html );
	}

	public function test_field_payload_meta_sanitizer_cleans_nested_values(): void {
		$registrar = new Meta_Registrar();

		$this->assertSame(
			array(
				'name'   => 'Ada',
				'nested' => array(
					'flag' => true,
					'note' => "Hello\nWorld",
				),
			),
			$registrar->sanitize_field_payload_meta(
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
		$this->assertSame( array(), $registrar->sanitize_field_payload_meta( 'not-an-array' ) );
	}

	public function test_form_meta_updates_via_core_rest_and_excludes_legacy_meta(): void {
		$this->as_user( $this->create_user_with_role( 'administrator' ) );

		$registered_meta = get_registered_meta_keys( 'post', Form_Post_Type::POST_TYPE );
		foreach ( array( Meta_Keys::REDIRECT_URL, Meta_Keys::LABEL_POSITION, Meta_Keys::ACTIONS ) as $key ) {
			$this->assertArrayHasKey( $key, $registered_meta );
		}
		foreach ( array( '_pwforms_recipient_email', '_pwforms_email_subject', '_pwforms_from_name', '_pwforms_reply_to_field' ) as $legacy ) {
			$this->assertArrayNotHasKey( $legacy, $registered_meta );
		}

		$form_id  = $this->create_form( '' );
		$options  = $this->dispatch_rest( 'OPTIONS', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id );
		$schema   = $options->get_data()['schema']['properties'] ?? array();
		$this->assertArrayHasKey( Meta_Keys::REDIRECT_URL, $schema['meta']['properties'] ?? array() );
		$this->assertArrayHasKey( Meta_Keys::ACTIONS, $schema['meta']['properties'] ?? array() );

		$response = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id,
			array(
				'meta' => array(
					Meta_Keys::REDIRECT_URL   => 'https://example.org/thanks',
					Meta_Keys::LABEL_POSITION => 'top',
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'https://example.org/thanks', get_post_meta( $form_id, Meta_Keys::REDIRECT_URL, true ) );
		$this->assertSame( 'top', get_post_meta( $form_id, Meta_Keys::LABEL_POSITION, true ) );
	}
}
