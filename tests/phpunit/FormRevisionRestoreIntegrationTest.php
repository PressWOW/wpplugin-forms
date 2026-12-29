<?php
/**
 * Form revision restore structural-boundary integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Revision_Restore_Guard;

final class FormRevisionRestoreIntegrationTest extends Integration_Test_Case {

	private int $administrator;

	public function set_up(): void {
		parent::set_up();
		$this->administrator = $this->create_user_with_role( 'administrator' );
		$this->as_user( $this->administrator );
	}

	/** @dataProvider invalid_revision_provider */
	public function test_core_restore_rejects_invalid_form_revision_without_mutating_parent_or_history( string $invalid_content ): void {
		$original = $this->valid_content( 'Current valid form' );
		$form_id  = $this->create_form( $original, array(), array( 'post_author' => $this->administrator ) );
		$revision = $this->create_revision( $form_id, $invalid_content );

		$revs_before         = array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) );
		$rejection           = null;
		$after_restore_calls = 0;

		$this->track_filter(
			'pwforms_form_revision_restore_rejected',
			static function ( WP_Error $error, int $post_id ) use ( &$rejection, $form_id ): void {
				if ( $form_id === $post_id ) {
					$rejection = $error;
				}
			},
			10,
			2
		);
		$this->track_filter(
			'wp_restore_post_revision',
			static function ( int $post_id ) use ( &$after_restore_calls, $form_id ): void {
				if ( $form_id === $post_id ) {
					++$after_restore_calls;
				}
			},
			999,
			1
		);

		$this->assertSame( 0, ( new Form_Revision_Restore_Guard() )->restore_revision( $revision ) );
		$this->assertInstanceOf( WP_Error::class, $rejection );
		$this->assertSame( 'pwforms_invalid_form_structure', $rejection->get_error_code() );
		$this->assertSame( 0, $after_restore_calls );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertSame( $revs_before, array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) ) );
	}

	/** @return array<string, array{0: string}> */
	public static function invalid_revision_provider(): array {
		return array(
			'nested page'    => array( self::nested_page_content() ),
			'orphan control' => array( '<!-- wp:pwforms/textfield {"label":"Orphan"} /--><!-- wp:pwforms/page {"pageIndex":0} /-->' ),
		);
	}

	public function test_preflight_validation_valid_restore_title_only_and_non_form_revisions(): void {
		$original = $this->valid_content( 'Current' );
		$restored = $this->valid_content( 'Restored valid' );
		$form_id  = $this->create_form( $original, array(), array( 'post_author' => $this->administrator ) );
		$bad_rev  = $this->create_revision( $form_id, self::nested_page_content() );
		$good_rev = $this->create_revision( $form_id, $restored );
		$guard    = new Form_Revision_Restore_Guard();

		// Capability gate on diagnostic preflight.
		$this->as_user( $this->create_user_with_role( 'subscriber' ) );
		$this->assertNull( $guard->validate_revision( $bad_rev, true ) );

		$this->as_user( $this->administrator );
		$error = $guard->validate_revision( $bad_rev, true );
		$this->assertWPError( $error );
		$this->assertSame( 'pwforms_invalid_form_structure', $error->get_error_code() );

		// Title-only restore bypasses content validation and preserves content.
		$this->assertSame( $form_id, $guard->restore_revision( $bad_rev, array( 'post_title' ) ) );
		$this->assertSame( 'Historical revision', get_the_title( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );

		// Valid full restore succeeds.
		$this->assertSame( $form_id, $guard->restore_revision( $good_rev ) );
		$this->assertSame( $restored, get_post_field( 'post_content', $form_id ) );

		// Non-form posts are never blocked by form structure rules.
		$post_id  = (int) self::factory()->post->create( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_content' => '<p>Current</p>' ) );
		$post_rev = $this->create_revision( $post_id, self::nested_page_content() );
		$this->assertSame( $post_id, $guard->restore_revision( get_post( $post_rev ) ) );
		$this->assertSame( self::nested_page_content(), get_post_field( 'post_content', $post_id ) );
	}

	public function test_unrelated_recovery_update_on_legacy_invalid_form_is_not_blocked_and_skips_revision_queries(): void {
		global $wpdb;

		$form_id = $this->create_form( $this->valid_content( 'Initial' ), array(), array( 'post_status' => 'draft', 'post_author' => $this->administrator ) );
		$invalid = self::nested_page_content();
		$this->create_revision( $form_id, $invalid );
		$wpdb->update( $wpdb->posts, array( 'post_content' => $invalid ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );

		$revision_reads = 0;
		$this->track_filter(
			'posts_pre_query',
			static function ( mixed $posts, WP_Query $query ) use ( &$revision_reads ): mixed {
				if ( 'revision' === $query->get( 'post_type' ) ) {
					++$revision_reads;
				}
				return $posts;
			},
			10,
			2
		);

		$guard = new Form_Revision_Restore_Guard();
		$this->assertFalse(
			$guard->prevent_invalid_restore(
				false,
				array(
					'ID'           => $form_id,
					'post_type'    => Form_Post_Type::POST_TYPE,
					'post_content' => $invalid,
				)
			)
		);
		$this->assertSame( 0, $revision_reads );

		$updated = wp_update_post(
			array(
				'ID'           => $form_id,
				'post_title'   => 'Recovered title',
				'post_status'  => 'draft',
				'post_content' => $invalid,
			),
			true
		);
		$this->assertSame( $form_id, $updated );
		$this->assertSame( 'Recovered title', get_the_title( $form_id ) );
	}

	private function create_revision( int $parent_id, string $content ): int {
		return (int) wp_insert_post(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $parent_id,
				'post_author'  => $this->administrator,
				'post_title'   => 'Historical revision',
				'post_name'    => $parent_id . '-revision-v1',
				'post_content' => $content,
			)
		);
	}

	private function valid_content( string $label ): string {
		return '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"' . esc_attr( $label ) . '"} /--><!-- /wp:pwforms/page -->';
	}

	private static function nested_page_content(): string {
		return '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"label":"Hidden"} /--><!-- /wp:pwforms/page --><!-- /wp:pwforms/page -->';
	}
}
