<?php
/**
 * Submission capability and immutable-storage integration coverage.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

final class SubmissionImmutabilityIntegrationTest extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		( new Meta_Registrar() )->register_meta();
		$this->capture_wp_mail();
		$this->as_user( 0 );
	}

	public function test_submission_type_caps_and_no_revisions_surface(): void {
		$type = get_post_type_object( Submission_Post_Type::POST_TYPE );
		$this->assertInstanceOf( WP_Post_Type::class, $type );
		$this->assertTrue( $type->show_ui );
		$this->assertTrue( $type->show_in_rest );
		$this->assertSame( 'do_not_allow', $type->cap->create_posts );
		$this->assertSame( 'do_not_allow', $type->cap->edit_post );
		$this->assertSame( 'manage_options', $type->cap->edit_posts );
		$this->assertSame( 'manage_options', $type->cap->delete_post );
		$this->assertFalse( post_type_supports( Submission_Post_Type::POST_TYPE, 'revisions' ) );
	}

	/** @dataProvider human_roles */
	public function test_no_human_role_can_create_a_submission_through_core_rest( string $role ): void {
		$this->set_role( $role );
		$res = $this->dispatch_rest(
			'POST',
			'/wp/v2/pwforms_submission',
			array(
				'status'  => 'publish',
				'title'   => 'Forged submission',
				'content' => '<p>Forged PII</p>',
				'meta'    => array( Meta_Keys::SUBMISSION_PAYLOAD => array( 'name' => 'Forged' ) ),
			)
		);
		$this->assertContains( $res->get_status(), array( 401, 403 ), $role );
		$this->assertSame( array(), $this->submission_ids() );
	}

	/** @dataProvider non_privileged_roles */
	public function test_non_privileged_roles_cannot_read_mutate_or_delete_submissions( string $role ): void {
		$sub_id = $this->create_genuine_submission( 'Private lifecycle value' );
		$this->set_role( $role );

		$this->assertContains( $this->dispatch_rest( 'GET', '/wp/v2/pwforms_submission' )->get_status(), array( 401, 403 ), $role );
		$this->assertContains( $this->dispatch_rest( 'GET', '/wp/v2/pwforms_submission/' . $sub_id, array(), array(), array( 'context' => 'edit' ) )->get_status(), array( 401, 403 ), $role );
		$this->assertContains( $this->dispatch_rest( 'POST', '/wp/v2/pwforms_submission/' . $sub_id, array( 'title' => 'Forgery' ) )->get_status(), array( 401, 403 ), $role );
		$this->assertContains( $this->dispatch_rest( 'DELETE', '/wp/v2/pwforms_submission/' . $sub_id, array(), array(), array( 'force' => true ) )->get_status(), array( 401, 403 ), $role );
	}

	public function test_administrator_can_inspect_and_delete_but_cannot_mutate_record_or_meta(): void {
		$sub_id   = $this->create_genuine_submission( 'Immutable lifecycle value' );
		$original = get_post( $sub_id );
		$payload  = get_post_meta( $sub_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->set_role( 'administrator' );

		$this->assertSame( 200, $this->dispatch_rest( 'GET', '/wp/v2/pwforms_submission' )->get_status() );
		$item = $this->dispatch_rest( 'GET', '/wp/v2/pwforms_submission/' . $sub_id );
		$this->assertSame( 200, $item->get_status() );
		$this->assertSame( 'Immutable lifecycle value', $item->get_data()['meta'][ Meta_Keys::SUBMISSION_PAYLOAD ]['name'] );

		$edit_list = $this->dispatch_rest( 'GET', '/wp/v2/pwforms_submission', array(), array(), array( 'context' => 'edit' ) );
		$this->assertSame( 200, $edit_list->get_status() );
		$this->assertSame( 'Immutable lifecycle value', $edit_list->get_data()[0]['meta'][ Meta_Keys::SUBMISSION_PAYLOAD ]['name'] );

		foreach ( array( Meta_Keys::SUBMISSION_FORM_ID, Meta_Keys::SUBMISSION_SOURCE_URL, Meta_Keys::SUBMISSION_PAYLOAD, Meta_Keys::SUBMISSION_LABELS, Meta_Keys::SUBMISSION_SUBMITTED_AT, Meta_Keys::SUBMISSION_ACTION_RESULTS ) as $meta_key ) {
			$this->assertFalse( current_user_can( 'edit_post_meta', $sub_id, $meta_key ), $meta_key );
		}

		$update = $this->dispatch_rest(
			'POST',
			'/wp/v2/pwforms_submission/' . $sub_id,
			array( 'title' => 'Rewritten', 'content' => '<p>Replaced</p>', 'meta' => array( Meta_Keys::SUBMISSION_PAYLOAD => array( 'name' => 'Replaced' ) ) )
		);
		$this->assertSame( 403, $update->get_status() );
		$this->assertSame( $original->post_title, get_post_field( 'post_title', $sub_id ) );
		$this->assertSame( $original->post_content, get_post_field( 'post_content', $sub_id ) );
		$this->assertSame( $payload, get_post_meta( $sub_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array(), wp_get_post_revisions( $sub_id ) );

		$deleted = $this->dispatch_rest( 'DELETE', '/wp/v2/pwforms_submission/' . $sub_id, array(), array(), array( 'force' => true ) );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertNull( get_post( $sub_id ) );
	}

	public function test_administrator_projection_uses_registered_types_and_defaults_without_foreign_meta(): void {
		$foreign_key = '_foreign_submission_secret';
		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			$foreign_key,
			array( 'type' => 'string', 'single' => true, 'show_in_rest' => true, 'auth_callback' => '__return_false' )
		);

		$sub_id = $this->create_genuine_submission( 'Visible Forms payload' );
		update_post_meta( $sub_id, Meta_Keys::SUBMISSION_SOURCE_ID, 321 );
		update_post_meta( $sub_id, Meta_Keys::CURRENT_PAGE, 2 );
		update_post_meta( $sub_id, $foreign_key, 'must remain private' );
		$this->set_role( 'administrator' );

		$res  = $this->dispatch_rest( 'GET', '/wp/v2/pwforms_submission/' . $sub_id, array(), array(), array( 'context' => 'edit' ) );
		$meta = $res->get_data()['meta'];
		$this->assertSame( 200, $res->get_status() );
		$this->assertArrayNotHasKey( $foreign_key, $meta );
		$this->assertIsInt( $meta[ Meta_Keys::SUBMISSION_FORM_ID ] );
		$this->assertIsInt( $meta[ Meta_Keys::SUBMISSION_SOURCE_ID ] );
		$this->assertIsInt( $meta[ Meta_Keys::CURRENT_PAGE ] );
		$this->assertIsArray( $meta[ Meta_Keys::SUBMISSION_PAYLOAD ] );
		$this->assertIsArray( $meta[ Meta_Keys::SUBMISSION_ACTION_RESULTS ] );

		// Corrupt integer meta returns null rather than crashing.
		global $wpdb;
		delete_post_meta( $sub_id, Meta_Keys::CURRENT_PAGE );
		$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $sub_id, 'meta_key' => Meta_Keys::CURRENT_PAGE, 'meta_value' => 'invalid' ), array( '%d', '%s', '%s' ) );
		wp_cache_delete( $sub_id, 'post_meta' );
		$this->assertNull( $this->dispatch_rest( 'GET', '/wp/v2/pwforms_submission/' . $sub_id, array(), array(), array( 'context' => 'edit' ) )->get_data()['meta'][ Meta_Keys::CURRENT_PAGE ] );

		$defaults = array(
			Meta_Keys::SUBMISSION_FORM_ID        => 0,
			Meta_Keys::SUBMISSION_SOURCE_ID      => 0,
			Meta_Keys::SUBMISSION_EMBED_ID       => '',
			Meta_Keys::SUBMISSION_PAGE_URL       => '',
			Meta_Keys::SUBMISSION_SOURCE_URL     => '',
			Meta_Keys::SUBMISSION_PAGE_TITLE     => '',
			Meta_Keys::SUBMISSION_PAYLOAD        => array(),
			Meta_Keys::SUBMISSION_LABELS         => array(),
			Meta_Keys::SUBMISSION_SUBMITTED_AT   => '',
			Meta_Keys::SUBMISSION_ACTION_RESULTS => array(),
			Meta_Keys::STARTED_AT                => '',
			Meta_Keys::CURRENT_PAGE              => 0,
		);
		foreach ( array_keys( $defaults ) as $key ) {
			delete_post_meta( $sub_id, $key );
		}
		$this->assertSame( $defaults, $this->dispatch_rest( 'GET', '/wp/v2/pwforms_submission/' . $sub_id, array(), array(), array( 'context' => 'edit' ) )->get_data()['meta'] );
	}

	/** @return array<string, array{string}> */
	public static function human_roles(): array {
		return array(
			'anonymous'     => array( 'anonymous' ),
			'subscriber'    => array( 'subscriber' ),
			'author'        => array( 'author' ),
			'editor'        => array( 'editor' ),
			'administrator' => array( 'administrator' ),
		);
	}

	/** @return array<string, array{string}> */
	public static function non_privileged_roles(): array {
		return array(
			'anonymous'  => array( 'anonymous' ),
			'subscriber' => array( 'subscriber' ),
			'author'     => array( 'author' ),
			'editor'     => array( 'editor' ),
		);
	}

	private function set_role( string $role ): void {
		$this->as_user( 'anonymous' === $role ? 0 : $this->create_user_with_role( $role ) );
	}

	private function create_genuine_submission( string $name ): int {
		$this->as_user( 0 );
		$form_id = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' );
		$res     = $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $form_id, 'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ), 'values' => array( 'name' => $name ) ) );
		$this->assertSame( 200, $res->get_status() );
		$ids = $this->submission_ids();
		$this->assertCount( 1, $ids );
		return $ids[0];
	}

	/** @return array<int, int> */
	private function submission_ids(): array {
		return array_map( 'intval', get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
	}
}
