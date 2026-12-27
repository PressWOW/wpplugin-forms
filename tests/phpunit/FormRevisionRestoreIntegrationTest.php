<?php
/** Form revision restore structural-boundary tests. */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Revision_Restore_Guard;

final class FormRevisionRestoreIntegrationTest extends WP_UnitTestCase {
	private int $administrator;

	public function set_up(): void {
		parent::set_up();
		$this->administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->administrator );
	}

	/** @dataProvider invalid_revision_provider */
	public function test_core_restore_rejects_invalid_form_revision_before_mutating_parent_or_history( string $invalid_content ): void {
		$original = $this->valid_content( 'Current valid form' );
		$form_id  = $this->create_post( Form_Post_Type::POST_TYPE, $original, 'publish' );
		$revision = $this->create_revision( $form_id, $invalid_content );

		$revision_ids_before     = array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) );
		$revision_content_before = $this->revision_content( $revision_ids_before );
		$rejection               = null;
		$after_restore_calls     = 0;
		$rejection_callback      = static function ( WP_Error $error, int $post_id ) use ( &$rejection, $form_id ): void {
			if ( $form_id === $post_id ) {
				$rejection = $error;
			}
		};
		$restore_callback        = static function ( int $post_id ) use ( &$after_restore_calls, $form_id ): void {
			if ( $form_id === $post_id ) {
				++$after_restore_calls;
			}
		};
		add_action( 'pwforms_form_revision_restore_rejected', $rejection_callback, 10, 2 );
		add_action( 'wp_restore_post_revision', $restore_callback, 999, 1 );

		$result = ( new Form_Revision_Restore_Guard() )->restore_revision( $revision );

		remove_action( 'pwforms_form_revision_restore_rejected', $rejection_callback, 10 );
		remove_action( 'wp_restore_post_revision', $restore_callback, 999 );
		$this->assertSame( 0, $result );
		$this->assertInstanceOf( WP_Error::class, $rejection );
		$this->assertSame( 'pwforms_invalid_form_structure', $rejection->get_error_code() );
		$this->assertSame( 0, $after_restore_calls );
		$this->assertSame( 'publish', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertSame( $revision_ids_before, array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) ) );
		$this->assertSame( $revision_content_before, $this->revision_content( $revision_ids_before ) );
	}

	public function test_admin_preflight_returns_the_canonical_actionable_error(): void {
		$form_id  = $this->create_post( Form_Post_Type::POST_TYPE, $this->valid_content( 'Current' ), 'publish' );
		$revision = $this->create_revision( $form_id, $this->nested_page_content() );

		$error = ( new Form_Revision_Restore_Guard() )->validate_revision( $revision, true );

		$this->assertWPError( $error );
		$this->assertSame( 'pwforms_invalid_form_structure', $error->get_error_code() );
		$this->assertStringContainsString( 'top-level', $error->get_error_message() );
	}

	public function test_revision_diagnostic_respects_capability_without_mutating_core_state(): void {
		$form_id  = $this->create_post( Form_Post_Type::POST_TYPE, $this->valid_content( 'Current' ), 'publish' );
		$revision = $this->create_revision( $form_id, $this->nested_page_content() );
		$guard    = new Form_Revision_Restore_Guard();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertNull( $guard->validate_revision( $revision, true ) );

		wp_set_current_user( $this->administrator );
		$this->assertWPError( $guard->validate_revision( $revision, true ) );
		$this->assertSame( $this->valid_content( 'Current' ), get_post_field( 'post_content', $form_id ) );
	}

	public function test_valid_form_revision_restores_normally(): void {
		$original = $this->valid_content( 'Current' );
		$restored = $this->valid_content( 'Restored valid' );
		$form_id  = $this->create_post( Form_Post_Type::POST_TYPE, $original, 'publish' );
		$revision = $this->create_revision( $form_id, $restored );

		$result = ( new Form_Revision_Restore_Guard() )->restore_revision( $revision );

		$this->assertSame( $form_id, $result );
		$this->assertSame( 'publish', get_post_status( $form_id ) );
		$this->assertSame( $restored, get_post_field( 'post_content', $form_id ) );
	}

	public function test_title_only_form_restore_does_not_validate_or_overwrite_unselected_content(): void {
		$original = $this->valid_content( 'Current' );
		$form_id  = $this->create_post( Form_Post_Type::POST_TYPE, $original, 'publish' );
		$revision = $this->create_revision( $form_id, $this->nested_page_content() );

		$result = ( new Form_Revision_Restore_Guard() )->restore_revision( $revision, array( 'post_title' ) );

		$this->assertSame( $form_id, $result );
		$this->assertSame( 'Historical revision', get_the_title( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
	}

	public function test_non_form_revision_is_not_subject_to_form_structure_validation(): void {
		$original = '<!-- wp:paragraph --><p>Current post</p><!-- /wp:paragraph -->';
		$invalid  = $this->nested_page_content();
		$post_id  = $this->create_post( 'post', $original, 'publish' );
		$revision = $this->create_revision( $post_id, $invalid );

		$result = ( new Form_Revision_Restore_Guard() )->restore_revision( $revision );

		$this->assertSame( $post_id, $result );
		$this->assertSame( $invalid, get_post_field( 'post_content', $post_id ) );
	}

	public function test_title_only_non_form_restore_accepts_revision_object_and_preserves_content(): void {
		$original = '<!-- wp:paragraph --><p>Current post</p><!-- /wp:paragraph -->';
		$post_id  = $this->create_post( 'post', $original, 'publish' );
		$revision = $this->create_revision( $post_id, '<!-- wp:paragraph --><p>Historical post</p><!-- /wp:paragraph -->' );

		$result = ( new Form_Revision_Restore_Guard() )->restore_revision( get_post( $revision ), array( 'post_title' ) );

		$this->assertSame( $post_id, $result );
		$this->assertSame( 'Historical revision', get_the_title( $post_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $post_id ) );
	}

	public function test_unrelated_recovery_update_on_a_legacy_invalid_form_is_not_blocked(): void {
		$form_id = $this->create_post( Form_Post_Type::POST_TYPE, $this->valid_content( 'Initially valid' ), 'draft' );
		$invalid = $this->nested_page_content();
		$this->create_revision( $form_id, $invalid );
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture models pre-validator legacy content.
			$wpdb->posts,
			array( 'post_content' => $invalid ),
			array( 'ID' => $form_id ),
			array( '%s' ),
			array( '%d' )
		);
		clean_post_cache( $form_id );
		$guard          = new Form_Revision_Restore_Guard();
		$revision_reads = 0;
		$query_counter  = static function ( mixed $posts, WP_Query $query ) use ( &$revision_reads ): mixed {
			if ( 'revision' === $query->get( 'post_type' ) ) {
				++$revision_reads;
			}
			return $posts;
		};
		add_filter( 'posts_pre_query', $query_counter, 10, 2 );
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
		remove_filter( 'posts_pre_query', $query_counter, 10 );
		$this->assertSame( 0, $revision_reads, 'Inactive restore validation must not enumerate revision history.' );

		$result = wp_update_post(
			array(
				'ID'           => $form_id,
				'post_title'   => 'Recovered title',
				'post_status'  => 'draft',
				'post_content' => $invalid,
			),
			true
		);

		$this->assertSame( $form_id, $result );
		$this->assertSame( 'Recovered title', get_the_title( $form_id ) );
		$this->assertSame( $invalid, get_post_field( 'post_content', $form_id ) );
	}

	/** @return array<string, array{0: string}> */
	public static function invalid_revision_provider(): array {
		return array(
			'nested page'                 => array( self::nested_page_content_static() ),
			'orphan current control'      => array(
				'<!-- wp:pwforms/textfield {"label":"Orphan"} /-->'
				. '<!-- wp:pwforms/page {"pageIndex":0} /-->',
			),
			'orphan legacy submit button' => array(
				'<!-- wp:pwforms/submit-button {"label":"Legacy orphan"} /-->'
				. '<!-- wp:pwforms/page {"pageIndex":0} /-->',
			),
		);
	}

	private function create_post( string $post_type, string $content, string $status ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => $post_type,
				'post_status'  => $status,
				'post_author'  => $this->administrator,
				'post_title'   => 'Revision restore fixture',
				'post_content' => $content,
			)
		);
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

	/** @param array<int, int|string> $revision_ids */
	private function revision_content( array $revision_ids ): array {
		return array_map(
			static fn( int|string $revision_id ): string => (string) get_post_field( 'post_content', (int) $revision_id ),
			$revision_ids
		);
	}

	private function valid_content( string $label ): string {
		return '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"'
			. esc_attr( $label )
			. '"} /--><!-- /wp:pwforms/page -->';
	}

	private function nested_page_content(): string {
		return self::nested_page_content_static();
	}

	private static function nested_page_content_static(): string {
		return '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"label":"Hidden"} /--><!-- /wp:pwforms/page -->'
			. '<!-- /wp:pwforms/page -->';
	}
}
