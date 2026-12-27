<?php
/**
 * Immutable reusable-form embed identity integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Embed_Settings_Resolver;

/**
 * @covers \PressWOW\Forms\Services\Embed_Settings_Resolver
 */
final class EmbedImmutableIdentityIntegrationTest extends WP_UnitTestCase {

	private const EMBED_A = '10000000-0000-4000-8000-000000000001';
	private const EMBED_B = '10000000-0000-4000-8000-000000000002';
	private const EMBED_C = '10000000-0000-4000-8000-000000000003';

	private Embed_Settings_Resolver $resolver;

	public function set_up(): void {
		parent::set_up();
		$resolver = Plugin::instance()->get_service( 'embed_resolver' );
		$this->assertInstanceOf( Embed_Settings_Resolver::class, $resolver );
		$this->resolver = $resolver;
	}

	private function create_form(): int {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Immutable embed form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'default@example.org' );
		return $form_id;
	}

	/**
	 * @param array<string, mixed> $attributes Embed attributes.
	 */
	private function embed( array $attributes ): string {
		return '<!-- wp:pwforms/form ' . wp_json_encode( $attributes ) . ' /-->';
	}

	private function override( int $form_id, string $embed_id, string $recipient ): string {
		return $this->embed(
			array(
				'formId'          => $form_id,
				'embedId'         => $embed_id,
				'overrideActions' => true,
				'actions'         => array(
					array(
						'type'         => 'email',
						'to'           => $recipient,
						'subject'      => $embed_id,
						'fromName'     => '',
						'replyToField' => '',
					),
				),
			)
		);
	}

	private function create_host( string $content ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
	}

	private function recipient( int $form_id, int $host_id, string $embed_id ): string {
		$resolved = $this->resolver->resolve( $form_id, $host_id, $embed_id );
		return (string) ( $resolved['actions'][0]['settings']['to'] ?? '' );
	}

	public function test_reorder_preserves_exact_embed_settings(): void {
		$form_id = $this->create_form();
		$host_id = $this->create_host(
			$this->override( $form_id, self::EMBED_A, 'a@example.org' )
			. $this->override( $form_id, self::EMBED_B, 'b@example.org' )
		);

		$this->assertSame( 'a@example.org', $this->recipient( $form_id, $host_id, self::EMBED_A ) );
		$this->assertSame( 'b@example.org', $this->recipient( $form_id, $host_id, self::EMBED_B ) );

		wp_update_post(
			array(
				'ID'           => $host_id,
				'post_content' => $this->override( $form_id, self::EMBED_B, 'b@example.org' )
					. $this->override( $form_id, self::EMBED_A, 'a@example.org' ),
			)
		);

		$this->assertSame( 'a@example.org', $this->recipient( $form_id, $host_id, self::EMBED_A ) );
		$this->assertSame( 'b@example.org', $this->recipient( $form_id, $host_id, self::EMBED_B ) );
	}

	public function test_insertion_and_nesting_do_not_change_existing_identity(): void {
		$form_id = $this->create_form();
		$host_id = $this->create_host(
			'<!-- wp:group --><div class="wp-block-group">'
			. $this->override( $form_id, self::EMBED_A, 'a@example.org' )
			. '</div><!-- /wp:group -->'
			. $this->override( $form_id, self::EMBED_B, 'b@example.org' )
		);

		wp_update_post(
			array(
				'ID'           => $host_id,
				'post_content' => $this->override( $form_id, self::EMBED_C, 'c@example.org' )
					. get_post_field( 'post_content', $host_id ),
			)
		);

		$this->assertSame( 'a@example.org', $this->recipient( $form_id, $host_id, self::EMBED_A ) );
		$this->assertSame( 'b@example.org', $this->recipient( $form_id, $host_id, self::EMBED_B ) );
		$this->assertSame( 'c@example.org', $this->recipient( $form_id, $host_id, self::EMBED_C ) );
	}

	public function test_duplicate_identity_is_ambiguous_and_fails_closed(): void {
		$form_id = $this->create_form();
		$host_id = $this->create_host(
			$this->override( $form_id, self::EMBED_A, 'first@example.org' )
			. $this->override( $form_id, self::EMBED_A, 'copied@example.org' )
		);

		$this->assertSame( 'default@example.org', $this->recipient( $form_id, $host_id, self::EMBED_A ) );
		$this->assertNull( $this->resolver->source_post( $form_id, $host_id, self::EMBED_A ) );
	}

	public function test_missing_stale_and_wrong_form_identity_fail_closed(): void {
		$form_id  = $this->create_form();
		$other_id = $this->create_form();
		$host_id  = $this->create_host(
			$this->override( $form_id, self::EMBED_A, 'a@example.org' )
		);

		$this->assertSame( 'default@example.org', $this->recipient( $form_id, $host_id, '' ) );
		$this->assertSame( 'default@example.org', $this->recipient( $form_id, $host_id, self::EMBED_B ) );
		$this->assertSame( 'default@example.org', $this->recipient( $other_id, $host_id, self::EMBED_A ) );
	}

	public function test_embed_inside_synced_pattern_resolves_by_persisted_identity(): void {
		$form_id    = $this->create_form();
		$pattern_id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => $this->override( $form_id, self::EMBED_A, 'pattern@example.org' ),
			)
		);
		$host_id    = $this->create_host(
			'<!-- wp:block {"ref":' . $pattern_id . '} /-->'
		);

		$this->assertSame( 'pattern@example.org', $this->recipient( $form_id, $host_id, self::EMBED_A ) );
	}
}
