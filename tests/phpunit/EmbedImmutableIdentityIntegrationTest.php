<?php
/**
 * Immutable reusable-form embed identity integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\Services\Embed_Settings_Resolver;

/** @covers \PressWOW\Forms\Services\Embed_Settings_Resolver */
final class EmbedImmutableIdentityIntegrationTest extends Integration_Test_Case {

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

	private function make_form(): int {
		return $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			array(
				Meta_Keys::ACTIONS => array(
					array(
						'id'          => '10000000-0000-4000-8000-000000000099',
						'type'        => 'email',
						'requirement' => '',
						'settings'    => array( 'to' => 'default@example.org', 'subject' => 'Default' ),
					),
				),
			),
			array( 'post_title' => 'Immutable embed form' )
		);
	}

	private function override_embed( int $form_id, string $embed_id, string $recipient ): string {
		$attrs = array(
			'formId'          => $form_id,
			'embedId'         => $embed_id,
			'overrideActions' => true,
			'actions'         => array(
				array(
					'id'          => $embed_id,
					'type'        => 'email',
					'requirement' => '',
					'settings'    => array(
						'to'           => $recipient,
						'subject'      => $embed_id,
						'fromName'     => '',
						'replyToField' => '',
					),
				),
			),
		);
		return '<!-- wp:pwforms/form ' . wp_json_encode( $attrs ) . ' /-->';
	}

	private function create_host( string $content ): int {
		return (int) self::factory()->post->create(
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

	public function test_reorder_and_nesting_preserve_exact_embed_settings(): void {
		$form_id = $this->make_form();
		$host_id = $this->create_host(
			'<!-- wp:group --><div class="wp-block-group">'
			. $this->override_embed( $form_id, self::EMBED_A, 'a@example.org' )
			. '</div><!-- /wp:group -->'
			. $this->override_embed( $form_id, self::EMBED_B, 'b@example.org' )
		);

		$this->assertSame( 'a@example.org', $this->recipient( $form_id, $host_id, self::EMBED_A ) );
		$this->assertSame( 'b@example.org', $this->recipient( $form_id, $host_id, self::EMBED_B ) );

		wp_update_post(
			array(
				'ID'           => $host_id,
				'post_content' => $this->override_embed( $form_id, self::EMBED_C, 'c@example.org' )
					. $this->override_embed( $form_id, self::EMBED_B, 'b@example.org' )
					. $this->override_embed( $form_id, self::EMBED_A, 'a@example.org' ),
			)
		);

		$this->assertSame( 'a@example.org', $this->recipient( $form_id, $host_id, self::EMBED_A ) );
		$this->assertSame( 'b@example.org', $this->recipient( $form_id, $host_id, self::EMBED_B ) );
		$this->assertSame( 'c@example.org', $this->recipient( $form_id, $host_id, self::EMBED_C ) );
	}

	public function test_duplicate_missing_stale_and_wrong_form_identities_fail_closed(): void {
		$form_id  = $this->make_form();
		$other_id = $this->make_form();
		$dup_host = $this->create_host(
			$this->override_embed( $form_id, self::EMBED_A, 'first@example.org' )
			. $this->override_embed( $form_id, self::EMBED_A, 'copied@example.org' )
		);

		$this->assertSame( 'default@example.org', $this->recipient( $form_id, $dup_host, self::EMBED_A ) );
		$this->assertNull( $this->resolver->source_post( $form_id, $dup_host, self::EMBED_A ) );

		$host_id = $this->create_host( $this->override_embed( $form_id, self::EMBED_A, 'a@example.org' ) );
		$this->assertSame( 'default@example.org', $this->recipient( $form_id, $host_id, '' ) );
		$this->assertSame( 'default@example.org', $this->recipient( $form_id, $host_id, self::EMBED_B ) );
		$this->assertSame( 'default@example.org', $this->recipient( $other_id, $host_id, self::EMBED_A ) );
	}

	public function test_embed_inside_synced_pattern_resolves_by_persisted_identity(): void {
		$form_id    = $this->make_form();
		$pattern_id = (int) self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => $this->override_embed( $form_id, self::EMBED_A, 'pattern@example.org' ),
			)
		);
		$host_id    = $this->create_host( '<!-- wp:block {"ref":' . $pattern_id . '} /-->' );

		$this->assertSame( 'pattern@example.org', $this->recipient( $form_id, $host_id, self::EMBED_A ) );
	}
}
