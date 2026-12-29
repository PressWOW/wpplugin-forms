<?php
/**
 * Embed_Settings_Resolver security integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\Services\Embed_Settings_Resolver;

/** @covers \PressWOW\Forms\Services\Embed_Settings_Resolver */
final class EmbedSettingsResolverTest extends Integration_Test_Case {

	private const EMBED_A = '50000000-0000-4000-8000-000000000001';
	private const EMBED_B = '50000000-0000-4000-8000-000000000002';

	private Embed_Settings_Resolver $resolver;

	public function set_up(): void {
		parent::set_up();
		$resolver = Plugin::instance()->get_service( 'embed_resolver' );
		$this->assertInstanceOf( Embed_Settings_Resolver::class, $resolver );
		$this->resolver = $resolver;
	}

	private function make_form(): int {
		return $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
			array(
				Meta_Keys::ACTIONS        => array(
					array(
						'id'          => '50000000-0000-4000-8000-000000000099',
						'type'        => 'email',
						'requirement' => '',
						'settings'    => array(
							'to'           => 'admin-default@example.org',
							'subject'      => 'Default',
							'fromName'     => '',
							'replyToField' => '',
						),
					),
				),
				Meta_Keys::REDIRECT_URL   => 'https://example.org/form-default/',
				Meta_Keys::LABEL_POSITION => 'top',
			),
			array( 'post_title' => 'Resolver Form' )
		);
	}

	/** @param array<string, mixed> $attrs */
	private function embed_block( array $attrs ): string {
		$attrs += array( 'embedId' => self::EMBED_A );
		return '<!-- wp:pwforms/form ' . wp_json_encode( $attrs ) . ' /-->';
	}

	private function create_host( string $content, string $status = 'publish', string $title = 'Host' ): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => $status,
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
	}

	public function test_no_embed_context_returns_form_defaults(): void {
		$form_id   = $this->make_form();
		$effective = $this->resolver->resolve( $form_id, 0, '' );

		$this->assertSame( 'https://example.org/form-default/', $effective['redirect_url'] );
		$this->assertSame( 'top', $effective['label_position'] );
		$this->assertSame( 'admin-default@example.org', $effective['actions'][0]['settings']['to'] );
		$this->assertNull( $this->resolver->source_post( $form_id, 0, '' ) );
	}

	public function test_source_post_returns_only_a_public_host_with_the_matching_embed(): void {
		$form_id = $this->make_form();
		$other   = $this->make_form();
		$host    = $this->create_host( $this->embed_block( array( 'formId' => $form_id ) ) );

		$this->assertSame( $host, $this->resolver->source_post( $form_id, $host, self::EMBED_A )?->ID );
		$this->assertNull( $this->resolver->source_post( $other, $host, self::EMBED_A ) );
		$this->assertNull( $this->resolver->source_post( $form_id, $host, self::EMBED_B ) );
		$this->assertNull( $this->resolver->source_post( $form_id, $host, 'invalid' ) );

		wp_update_post( array( 'ID' => $host, 'post_status' => 'private' ) );
		$this->assertNull( $this->resolver->source_post( $form_id, $host, self::EMBED_A ) );
	}

	public function test_overrides_apply_per_placement_while_siblings_and_untoggled_settings_inherit(): void {
		$form_id = $this->make_form();
		$host    = $this->create_host(
			$this->embed_block(
				array(
					'formId'                => $form_id,
					'overrideActions'       => true,
					'actions'               => array(
						array(
							'id'          => '22222222-2222-4222-8222-222222222221',
							'type'        => 'email',
							'requirement' => '',
							'settings'    => array(
								'to'           => 'override-only@example.org',
								'subject'      => 'Overridden',
								'fromName'     => '',
								'replyToField' => '',
							),
						),
					),
					'overrideRedirect'      => true,
					'redirectUrl'           => 'https://example.org/override-thanks/',
					'overrideLabelPosition' => true,
					'labelPosition'         => 'inside',
				)
			)
			. $this->embed_block(
				array(
					'formId'           => $form_id,
					'embedId'          => self::EMBED_B,
					'overrideRedirect' => true,
					'redirectUrl'      => 'https://example.org/just-redirect/',
				)
			)
		);

		$first  = $this->resolver->resolve( $form_id, $host, self::EMBED_A );
		$second = $this->resolver->resolve( $form_id, $host, self::EMBED_B );

		$this->assertSame( 'override-only@example.org', $first['actions'][0]['settings']['to'] );
		$this->assertSame( 'Overridden', $first['actions'][0]['settings']['subject'] );
		$this->assertSame( 'https://example.org/override-thanks/', $first['redirect_url'] );
		$this->assertSame( 'inside', $first['label_position'] );

		$this->assertSame( 'https://example.org/just-redirect/', $second['redirect_url'] );
		$this->assertSame( 'top', $second['label_position'] );
		$this->assertSame( 'admin-default@example.org', $second['actions'][0]['settings']['to'] );
	}

	/** @dataProvider fail_safe_fallback_provider */
	public function test_ambiguous_or_hostile_embed_inputs_fall_back_to_form_defaults( string $scenario ): void {
		$form_id  = $this->make_form();
		$other_id = $this->make_form();

		switch ( $scenario ) {
			case 'out_of_range':
				$host     = $this->create_host( $this->embed_block( array( 'formId' => $form_id, 'overrideRedirect' => true, 'redirectUrl' => 'https://evil.example/' ) ) );
				$embed_id = self::EMBED_B;
				break;
			case 'wrong_form':
				$host     = $this->create_host( $this->embed_block( array( 'formId' => $other_id, 'overrideRedirect' => true, 'redirectUrl' => 'https://evil.example/' ) ) );
				$embed_id = self::EMBED_A;
				break;
			case 'draft_host':
				$host     = $this->create_host( $this->embed_block( array( 'formId' => $form_id, 'overrideRedirect' => true, 'redirectUrl' => 'https://secret.example/' ) ), 'draft' );
				$embed_id = self::EMBED_A;
				break;
			case 'missing_host':
				$host     = 999999;
				$embed_id = self::EMBED_A;
				break;
			case 'malformed_embed_id':
				$host     = $this->create_host( $this->embed_block( array( 'formId' => $form_id, 'overrideRedirect' => true, 'redirectUrl' => 'https://evil.example/' ) ) );
				$embed_id = '0; DROP';
				break;
			default:
				$block    = $this->embed_block( array( 'formId' => $form_id, 'overrideRedirect' => true, 'redirectUrl' => 'https://evil.example/' ) );
				$host     = $this->create_host( $block . $block );
				$embed_id = self::EMBED_A;
				break;
		}

		$effective = $this->resolver->resolve( $form_id, $host, $embed_id );
		$this->assertSame( 'https://example.org/form-default/', $effective['redirect_url'] );
		$this->assertSame( 'admin-default@example.org', $effective['actions'][0]['settings']['to'] );
	}

	/** @return array<string, array{string}> */
	public static function fail_safe_fallback_provider(): array {
		return array(
			'out-of-range embed ID' => array( 'out_of_range' ),
			'non-matching form ID'  => array( 'wrong_form' ),
			'non-public draft host' => array( 'draft_host' ),
			'missing host post'     => array( 'missing_host' ),
			'malformed embed ID'    => array( 'malformed_embed_id' ),
			'duplicate embed UUID'  => array( 'duplicate_uuid' ),
		);
	}

	public function test_override_actions_preserve_envelopes_order_unavailable_providers_and_empty_list(): void {
		$form_id = $this->make_form();
		$actions = array(
			array(
				'id'          => '11111111-1111-4111-8111-111111111111',
				'type'        => 'missing-provider',
				'requirement' => '=true',
				'settings'    => array(
					'headers' => array( array( 'key' => 'X-Source', 'value' => '%Message%' ) ),
					'nested'  => array( 'keep' => true ),
				),
			),
			array(
				'id'          => '22222222-2222-4222-8222-222222222222',
				'type'        => 'webhook',
				'requirement' => '',
				'settings'    => array( 'method' => 'PATCH', 'url' => 'https://example.org/hook', 'headers' => array(), 'bodyMode' => 'raw', 'body' => '%Message%' ),
			),
		);
		$host    = $this->create_host(
			$this->embed_block( array( 'formId' => $form_id, 'overrideActions' => true, 'actions' => $actions ) )
			. $this->embed_block( array( 'formId' => $form_id, 'embedId' => self::EMBED_B, 'overrideActions' => true, 'actions' => array() ) )
		);

		$this->assertSame( $actions, $this->resolver->resolve( $form_id, $host, self::EMBED_A )['actions'] );
		$this->assertSame( array(), $this->resolver->resolve( $form_id, $host, self::EMBED_B )['actions'] );
	}

	public function test_legacy_no_uuid_host_and_rendered_host_fallback_enforce_public_passwordless_provenance(): void {
		$form_id = $this->make_form();
		$legacy  = $this->create_host(
			$this->embed_block(
				array(
					'formId'           => $form_id,
					'embedId'          => '',
					'overrideRedirect' => true,
					'redirectUrl'      => 'https://override.example/blocked/',
				)
			),
			'publish',
			'Legacy No-UUID Host'
		);

		$placement = $this->resolver->resolve_placement( $form_id, $legacy, '' );
		$this->assertSame( $legacy, $placement->provenance->source_id );
		$this->assertSame( 'Legacy No-UUID Host', $placement->provenance->page_title );
		$this->assertSame( esc_url_raw( (string) get_permalink( $legacy ) ), $placement->provenance->page_url );
		$this->assertFalse( $placement->rendered_host );
		$this->assertSame( 'https://example.org/form-default/', $placement->effective_settings['redirect_url'] );

		$injected = $this->create_host( '<p>Rendered by template part.</p>', 'publish', 'Injected Host Page' );
		$this->assertSame( 0, $this->resolver->resolve_placement( $form_id, $injected, '', 'https://browser.example/' )->provenance->source_id );

		$allowed = $this->resolver->resolve_placement( $form_id, $injected, '', 'https://browser.example/', true );
		$this->assertSame( $injected, $allowed->provenance->source_id );
		$this->assertTrue( $allowed->rendered_host );

		wp_update_post( array( 'ID' => $injected, 'post_password' => 'secret' ) );
		$gated = $this->resolver->resolve_placement( $form_id, $injected, '', '', true );
		$this->assertSame( 0, $gated->provenance->source_id );
		$this->assertFalse( $gated->rendered_host );
	}
}
