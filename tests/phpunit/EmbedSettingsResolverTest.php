<?php
/**
 * Embed_Settings_Resolver security integration tests (WX-3).
 *
 * The core tamper-safe suite. Proves the EFFECTIVE settings (actions, recipients,
 * redirect, label position) are sourced ONLY from trusted host-post content and
 * that every ambiguous/hostile input FAILS SAFE to the form's own settings:
 *
 *   - an embed overriding the actions changes the effective actions for THAT
 *     placement, and a sibling non-overriding embed of the same form inherits;
 *   - redirect + label-position overrides apply independently;
 *   - out-of-range / forged embed_key, non-matching formId, missing or non-public
 *     source_id all fall back to the form defaults.
 *
 * The end-to-end recipient TAMPER proof (request body cannot change the recipient)
 * lives in SubmissionRestTest; here we assert the resolver itself.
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
final class EmbedSettingsResolverTest extends WP_UnitTestCase {
	private const EMBED_A = '50000000-0000-4000-8000-000000000001';
	private const EMBED_B = '50000000-0000-4000-8000-000000000002';

	private Embed_Settings_Resolver $resolver;

	public function set_up(): void {
		parent::set_up();

		$resolver = Plugin::instance()->get_service( 'embed_resolver' );
		$this->assertInstanceOf( Embed_Settings_Resolver::class, $resolver );
		$this->resolver = $resolver;
	}

	/**
	 * Create a published form with a known default recipient + redirect.
	 *
	 * @return int Form ID.
	 */
	private function create_form(): int {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Resolver Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
			)
		);

		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'admin-default@example.org' );
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://example.org/form-default/' );
		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'top' );

		return $form_id;
	}

	/**
	 * Create a public host post embedding the given form blocks.
	 *
	 * @param string $content Block content (one or more pwforms/form blocks).
	 * @return int Host post ID.
	 */
	private function create_host( string $content ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
	}

	/**
	 * Build a pwforms/form block comment with the given attributes.
	 *
	 * @param array<string, mixed> $attrs Block attributes.
	 * @return string
	 */
	private function embed_block( array $attrs ): string {
		if ( ! array_key_exists( 'embedId', $attrs ) ) {
			$attrs['embedId'] = self::EMBED_A;
		}
		return '<!-- wp:pwforms/form ' . wp_json_encode( $attrs ) . ' /-->';
	}

	public function test_no_embed_context_returns_form_defaults(): void {
		$form_id = $this->create_form();

		$effective = $this->resolver->resolve( $form_id, 0, '' );

		$this->assertSame( 'https://example.org/form-default/', $effective['redirect_url'] );
		$this->assertSame( 'top', $effective['label_position'] );
		$this->assertSame( 'default-email:' . $form_id, $effective['actions'][0]['id'] );
		$this->assertSame( 'admin-default@example.org', $effective['actions'][0]['settings']['to'] );
		$this->assertNull( $this->resolver->source_post( $form_id, 0, '' ) );
	}

	public function test_source_post_returns_only_a_public_host_with_the_matching_embed(): void {
		$form_id = $this->create_form();
		$other   = $this->create_form();
		$host    = $this->create_host( $this->embed_block( array( 'formId' => $form_id ) ) );

		$this->assertSame( $host, $this->resolver->source_post( $form_id, $host, self::EMBED_A )?->ID );
		$this->assertNull( $this->resolver->source_post( $other, $host, self::EMBED_A ) );
		$this->assertNull( $this->resolver->source_post( $form_id, $host, self::EMBED_B ) );
		$this->assertNull( $this->resolver->source_post( $form_id, $host, 'invalid' ) );

		wp_update_post(
			array(
				'ID'          => $host,
				'post_status' => 'private',
			)
		);
		$this->assertNull( $this->resolver->source_post( $form_id, $host, self::EMBED_A ) );
	}

	public function test_overriding_embed_replaces_actions_and_redirect_for_that_placement(): void {
		$form_id = $this->create_form();

		$host = $this->create_host(
			$this->embed_block(
				array(
					'formId'                => $form_id,
					'overrideActions'       => true,
					'actions'               => array(
						array(
							'type'         => 'email',
							'to'           => 'override-only@example.org',
							'subject'      => 'Overridden',
							'fromName'     => '',
							'replyToField' => '',
						),
					),
					'overrideRedirect'      => true,
					'redirectUrl'           => 'https://example.org/override-thanks/',
					'overrideLabelPosition' => true,
					'labelPosition'         => 'inside',
				)
			)
		);

		$effective = $this->resolver->resolve( $form_id, $host, self::EMBED_A );

		$this->assertCount( 1, $effective['actions'] );
		$this->assertSame( 'override-only@example.org', $effective['actions'][0]['settings']['to'] );
		$this->assertSame( 'Overridden', $effective['actions'][0]['settings']['subject'] );
		$this->assertSame( 'https://example.org/override-thanks/', $effective['redirect_url'] );
		$this->assertSame( 'inside', $effective['label_position'] );
	}

	public function test_sibling_non_overriding_embed_inherits_form_defaults(): void {
		$form_id = $this->create_form();

		// Two embeds of the SAME form on one post: #0 overrides, #1 inherits.
		$host = $this->create_host(
			$this->embed_block(
				array(
					'formId'          => $form_id,
					'overrideActions' => true,
					'actions'         => array(
						array(
							'type'         => 'email',
							'to'           => 'override-only@example.org',
							'subject'      => '',
							'fromName'     => '',
							'replyToField' => '',
						),
					),
				)
			)
			. $this->embed_block(
				array(
					'formId'  => $form_id,
					'embedId' => self::EMBED_B,
				)
			)
		);

		$first  = $this->resolver->resolve( $form_id, $host, self::EMBED_A );
		$second = $this->resolver->resolve( $form_id, $host, self::EMBED_B );

		// #0 overrides.
		$this->assertSame( 'override-only@example.org', $first['actions'][0]['settings']['to'] );
		// #1 inherits the form's admin default recipient + redirect.
		$this->assertSame( 'admin-default@example.org', $second['actions'][0]['settings']['to'] );
		$this->assertSame( 'https://example.org/form-default/', $second['redirect_url'] );
	}

	public function test_independent_overrides_keep_untoggled_settings_at_form_default(): void {
		$form_id = $this->create_form();

		// Only the redirect is overridden; actions + label position inherit.
		$host = $this->create_host(
			$this->embed_block(
				array(
					'formId'           => $form_id,
					'overrideRedirect' => true,
					'redirectUrl'      => 'https://example.org/just-redirect/',
				)
			)
		);

		$effective = $this->resolver->resolve( $form_id, $host, self::EMBED_A );

		$this->assertSame( 'https://example.org/just-redirect/', $effective['redirect_url'] );
		$this->assertSame( 'top', $effective['label_position'] ); // form default
		$this->assertSame( 'admin-default@example.org', $effective['actions'][0]['settings']['to'] ); // form default
	}

	public function test_out_of_range_embed_key_falls_back_to_defaults(): void {
		$form_id = $this->create_form();
		$host    = $this->create_host(
			$this->embed_block(
				array(
					'formId'           => $form_id,
					'overrideRedirect' => true,
					'redirectUrl'      => 'https://evil.example/',
				)
			)
		);

		$effective = $this->resolver->resolve( $form_id, $host, self::EMBED_B );

		$this->assertSame( 'https://example.org/form-default/', $effective['redirect_url'] );
	}

	public function test_non_matching_form_id_falls_back_to_defaults(): void {
		$form_id  = $this->create_form();
		$other_id = $this->create_form();

		// Host embeds OTHER form with an override; submitting $form_id must not pick it.
		$host = $this->create_host(
			$this->embed_block(
				array(
					'formId'           => $other_id,
					'overrideRedirect' => true,
					'redirectUrl'      => 'https://evil.example/other-form/',
				)
			)
		);

		$effective = $this->resolver->resolve( $form_id, $host, self::EMBED_A );

		$this->assertSame( 'https://example.org/form-default/', $effective['redirect_url'] );
	}

	public function test_non_public_host_post_falls_back_to_defaults(): void {
		$form_id = $this->create_form();

		$draft_host = self::factory()->post->create(
			array(
				'post_type'    => 'post',
				'post_status'  => 'draft',
				'post_content' => $this->embed_block(
					array(
						'formId'           => $form_id,
						'overrideRedirect' => true,
						'redirectUrl'      => 'https://secret.example/leaked/',
					)
				),
			)
		);

		$effective = $this->resolver->resolve( $form_id, $draft_host, self::EMBED_A );

		// A visitor guessing a draft post ID must not read its override config.
		$this->assertSame( 'https://example.org/form-default/', $effective['redirect_url'] );
	}

	public function test_missing_host_post_falls_back_to_defaults(): void {
		$form_id = $this->create_form();

		$effective = $this->resolver->resolve( $form_id, 999999, self::EMBED_A );

		$this->assertSame( 'https://example.org/form-default/', $effective['redirect_url'] );
	}

	public function test_non_numeric_embed_key_falls_back_to_defaults(): void {
		$form_id = $this->create_form();
		$host    = $this->create_host(
			$this->embed_block(
				array(
					'formId'           => $form_id,
					'overrideRedirect' => true,
					'redirectUrl'      => 'https://evil.example/',
				)
			)
		);

		$effective = $this->resolver->resolve( $form_id, $host, '0; DROP' );

		$this->assertSame( 'https://example.org/form-default/', $effective['redirect_url'] );
	}

	public function test_override_actions_preserve_exact_envelopes_order_and_unavailable_settings(): void {
		$form_id = $this->create_form();
		$actions = array(
			array(
				'id'          => '11111111-1111-4111-8111-111111111111',
				'type'        => 'missing-provider',
				'requirement' => '=true',
				'settings'    => array(
					'headers' => array(
						array(
							'key'   => 'X-Source',
							'value' => '%Message%',
						),
					),
					'nested'  => array( 'keep' => true ),
				),
			),
			array(
				'id'          => '22222222-2222-4222-8222-222222222222',
				'type'        => 'webhook',
				'requirement' => '',
				'settings'    => array(
					'method'   => 'PATCH',
					'url'      => 'https://example.org/hook',
					'headers'  => array(),
					'bodyMode' => 'raw',
					'body'     => '%Message%',
				),
			),
			array(
				'id'          => '33333333-3333-4333-8333-333333333333',
				'type'        => 'email',
				'requirement' => '=isNotEmpty(%Message%)',
				'settings'    => array(
					'to'           => 'kept@example.org',
					'subject'      => 'After webhook',
					'fromName'     => '',
					'replyToField' => '',
				),
			),
		);

		$host = $this->create_host(
			$this->embed_block(
				array(
					'formId'          => $form_id,
					'overrideActions' => true,
					'actions'         => $actions,
				)
			)
		);

		$effective = $this->resolver->resolve( $form_id, $host, self::EMBED_A );

		$this->assertSame( $actions, $effective['actions'] );
	}

	public function test_enabled_empty_action_override_resolves_to_no_actions(): void {
		$form_id = $this->create_form();
		$host    = $this->create_host(
			$this->embed_block(
				array(
					'formId'          => $form_id,
					'overrideActions' => true,
					'actions'         => array(),
				)
			)
		);

		$effective = $this->resolver->resolve( $form_id, $host, self::EMBED_A );

		$this->assertSame( array(), $effective['actions'] );
	}

	public function test_duplicate_identity_fails_closed_instead_of_selecting_by_order(): void {
		$form_id = $this->create_form();
		$host    = $this->create_host(
			$this->embed_block( array( 'formId' => $form_id ) )
			. $this->embed_block( array( 'formId' => $form_id ) )
		);

		$effective = $this->resolver->resolve( $form_id, $host, self::EMBED_A );
		$this->assertSame( 'admin-default@example.org', $effective['actions'][0]['settings']['to'] );
		$this->assertNull( $this->resolver->source_post( $form_id, $host, self::EMBED_A ) );
	}

	public function test_host_without_embed_id_resolves_provenance_at_form_defaults_without_overrides(): void {
		$form_id  = $this->create_form();
		$other_id = $this->create_form();
		$host     = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Legacy No-UUID Host',
				'post_content' => $this->embed_block(
					array(
						'formId'                => $form_id,
						'embedId'               => '',
						'overrideRedirect'      => true,
						'redirectUrl'           => 'https://override.example/blocked/',
						'overrideLabelPosition' => true,
						'labelPosition'         => 'inside',
						'overrideActions'       => true,
						'actions'               => array(
							array(
								'type'         => 'email',
								'to'           => 'override@example.org',
								'subject'      => 'Blocked',
								'fromName'     => '',
								'replyToField' => '',
							),
						),
					)
				),
			)
		);

		$placement = $this->resolver->resolve_placement( $form_id, $host, '' );
		$canonical = esc_url_raw( (string) get_permalink( $host ) );

		$this->assertSame( $host, $placement->provenance->source_id );
		$this->assertSame( '', $placement->provenance->embed_id );
		$this->assertSame( 'Legacy No-UUID Host', $placement->provenance->page_title );
		$this->assertSame( $canonical, $placement->provenance->page_url );
		$this->assertFalse( $placement->rendered_host );
		$this->assertSame( 'https://example.org/form-default/', $placement->effective_settings['redirect_url'] );
		$this->assertSame( 'top', $placement->effective_settings['label_position'] );
		$this->assertSame( 'admin-default@example.org', $placement->effective_settings['actions'][0]['settings']['to'] );
		$this->assertSame( $host, $this->resolver->source_post( $form_id, $host, '' )?->ID );
		$this->assertNull( $this->resolver->source_post( $other_id, $host, '' ) );

		wp_update_post(
			array(
				'ID'          => $host,
				'post_status' => 'private',
			)
		);
		$this->assertNull( $this->resolver->source_post( $form_id, $host, '' ) );
	}

	public function test_rendered_host_fallback_resolves_provenance_only_for_public_passwordless_host(): void {
		$form_id = $this->create_form();
		$host    = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Injected Host Page',
				'post_content' => '<p>Rendered by template part outside post_content.</p>',
			)
		);

		$disallowed = $this->resolver->resolve_placement( $form_id, $host, '', 'https://browser.example/' );
		$this->assertSame( 0, $disallowed->provenance->source_id );
		$this->assertSame( '', $disallowed->provenance->page_url );
		$this->assertSame( '', $disallowed->provenance->page_title );
		$this->assertFalse( $disallowed->rendered_host );

		$allowed   = $this->resolver->resolve_placement( $form_id, $host, '', 'https://browser.example/', true );
		$canonical = esc_url_raw( (string) get_permalink( $host ) );
		$this->assertSame( $host, $allowed->provenance->source_id );
		$this->assertSame( '', $allowed->provenance->embed_id );
		$this->assertSame( 'Injected Host Page', $allowed->provenance->page_title );
		$this->assertSame( $canonical, $allowed->provenance->page_url );
		$this->assertTrue( $allowed->rendered_host );
		$this->assertSame( 'https://example.org/form-default/', $allowed->effective_settings['redirect_url'] );

		wp_update_post(
			array(
				'ID'            => $host,
				'post_password' => 'secret',
			)
		);
		$password_gated = $this->resolver->resolve_placement( $form_id, $host, '', '', true );
		$this->assertSame( 0, $password_gated->provenance->source_id );
		$this->assertFalse( $password_gated->rendered_host );
	}
}
