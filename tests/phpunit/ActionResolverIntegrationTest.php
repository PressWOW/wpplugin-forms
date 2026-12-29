<?php
/**
 * Action envelope resolver integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;

final class ActionResolverIntegrationTest extends Integration_Test_Case {

	public function test_new_form_resolves_seeded_canonical_email_and_clearing_meta_is_not_reseeded(): void {
		update_option( 'admin_email', 'owner@example.org' );

		$form_id  = $this->create_form( '' );
		$resolver = new Action_Resolver();
		$resolved = $resolver->resolve_form_actions( $form_id );

		$this->assertCount( 1, $resolved );
		$this->assertTrue( wp_is_uuid( (string) ( $resolved[0]['id'] ?? '' ), 4 ) );
		$this->assertSame( 'email', $resolved[0]['type'] );
		$this->assertSame( 'owner@example.org', $resolved[0]['settings']['to'] );

		update_post_meta( $form_id, Meta_Keys::ACTIONS, array() );
		wp_update_post( array( 'ID' => $form_id, 'post_title' => 'Cleared Actions Form' ) );
		$this->assertSame( array(), get_post_meta( $form_id, Meta_Keys::ACTIONS, true ) );
		$this->assertSame( array(), $resolver->resolve_form_actions( $form_id ) );
	}

	public function test_persistence_vs_structural_normalization_and_uuid_handling(): void {
		$uuid    = 'c24675d8-dc4d-41ab-a6ba-bb083f340f59';
		$handler = new class() extends Action_Type {
			public int $sanitize_calls = 0;
			public function type(): string { return 'fixture-ai'; }
			public function definition(): array {
				return array(
					'label'    => 'Fixture AI',
					'defaults' => array( 'prompt' => 'Default', 'mode' => 'short' ),
					'controls' => array(),
				);
			}
			public function sanitize( array $config ): array {
				++$this->sanitize_calls;
				return array(
					'type'   => 'fixture-ai',
					'prompt' => sanitize_text_field( (string) ( $config['prompt'] ?? '' ) ),
					'mode'   => sanitize_key( (string) ( $config['mode'] ?? '' ) ),
				);
			}
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};

		$resolver = $this->resolver( array( $handler ) );

		// Structural normalization preserves valid UUIDs and replaces non-UUIDs with deterministic UUIDv4s without invoking handler::sanitize().
		$struct = $resolver->normalize_structure(
			array(
				array( 'id' => $uuid, 'type' => 'fixture-ai', 'settings' => array( 'prompt' => ' <b>raw</b> ' ) ),
				array( 'id' => 'invalid', 'type' => 'fixture-ai', 'settings' => array() ),
			)
		);
		$this->assertSame( 0, $handler->sanitize_calls );
		$this->assertSame( $uuid, $struct[0]['id'] );
		$this->assertTrue( wp_is_uuid( $struct[1]['id'] ) );
		$this->assertSame( array( 'prompt' => ' <b>raw</b> ' ), $struct[0]['settings'] );
		$this->assertArrayNotHasKey( 'mode', $struct[0]['settings'] );

		// Persistence sanitization merges defaults, runs handler sanitizer, and keeps valid UUIDs (case-preserved).
		$saved = $resolver->sanitize_for_persistence(
			array(
				array(
					'id'       => strtoupper( $uuid ),
					'type'     => 'fixture-ai',
					'settings' => array( 'prompt' => '  Classify <b>%Message%</b>  ' ),
				),
			)
		);
		$this->assertSame( 1, $handler->sanitize_calls );
		$this->assertSame( strtoupper( $uuid ), $saved[0]['id'] );
		$this->assertSame( array( 'prompt' => 'Classify %Message%', 'mode' => 'short' ), $saved[0]['settings'] );
	}

	public function test_envelopes_produce_deterministic_order_and_source_independent_ids(): void {
		$resolver = $this->resolver( array( new Email_Action( new Email_Service() ), new Webhook_Action() ) );
		$raw      = array(
			array( 'type' => 'email', 'settings' => array( 'to' => 'team@example.org', 'subject' => 'Lead', 'fromName' => 'Acme', 'replyToField' => 'email' ) ),
			array( 'type' => 'webhook', 'settings' => array( 'url' => 'https://example.org/hook?m=%Message%' ) ),
		);

		$first     = $resolver->sanitize( $raw, 'form:10' );
		$second    = $resolver->sanitize( $raw, 'embed:999' );
		$reordered = $resolver->sanitize(
			array(
				array( 'type' => 'email', 'settings' => array( 'replyToField' => 'email', 'fromName' => 'Acme', 'subject' => 'Lead', 'to' => 'team@example.org' ) ),
			)
		);

		$this->assertSame( $first, $second );
		$this->assertSame( $first[0]['id'], $reordered[0]['id'] );
		$this->assertTrue( wp_is_uuid( $first[0]['id'] ) );
		$this->assertSame( 'https://example.org/hook?m=%Message%', $first[1]['settings']['url'] );
	}

	public function test_unavailable_actions_non_stringable_types_bounds_and_throwing_sanitizer(): void {
		$resource = fopen( 'php://memory', 'r' );
		$this->assertIsResource( $resource );
		$stringable = new class() implements Stringable {
			public function __toString(): string { return 'stringable-type'; }
		};

		// Non-stringable types are skipped without aborting valid entries.
		$types = $this->resolver( array() )->normalize_structure(
			array(
				array( 'type' => array( 'bad' ) ),
				array( 'type' => new stdClass() ),
				array( 'type' => $resource ),
				array( 'type' => $stringable ),
				array( 'type' => 'valid-type' ),
			)
		);
		$this->assertSame( array( 'stringable-type', 'valid-type' ), array_column( $types, 'type' ) );

		// Unavailable provider settings keep JSON primitives, callable-named strings, and enforce depth/entry/length caps.
		$many_obj = array();
		for ( $i = 0; $i < 105; ++$i ) {
			$many_obj[ 'k' . $i ] = 'v' . $i;
		}
		$clean = $this->resolver( array() )->sanitize(
			array(
				array(
					'type'     => 'Provider Custom',
					'settings' => array(
						'<b>Key</b>'     => "<i>val</i>\nline",
						'long'           => str_repeat( 'a', 20_100 ),
						'object'         => $many_obj,
						'list'           => range( 0, 104 ),
						'deep'           => array( 'l2' => array( 'l3' => array( 'l4' => array( 'l5' => array( 'l6' => array( 'drop' => 1 ) ) ) ) ) ),
						'callableString' => 'strlen',
						'callableArray'  => array( 'DateTime', 'createFromFormat' ),
						'objectValue'    => new stdClass(),
						'callback'       => static fn() => true,
						'resource'       => $resource,
						'infinite'       => INF,
					),
				),
			)
		);
		fclose( $resource );

		$s = $clean[0]['settings'];
		$this->assertSame( 'providercustom', $clean[0]['type'] );
		$this->assertSame( "<i>val</i>\nline", $s['<b>Key</b>'] );
		$this->assertSame( 20_000, strlen( $s['long'] ) );
		$this->assertCount( 100, $s['object'] );
		$this->assertCount( 100, $s['list'] );
		$this->assertArrayNotHasKey( 'l6', $s['deep']['l2']['l3']['l4']['l5'] );
		$this->assertSame( 'strlen', $s['callableString'] );
		$this->assertSame( array( 'DateTime', 'createFromFormat' ), $s['callableArray'] );
		foreach ( array( 'objectValue', 'callback', 'resource', 'infinite' ) as $dropped ) {
			$this->assertArrayNotHasKey( $dropped, $s );
		}

		// Unavailable type survives form resolution; throwing sanitizer retains structurally clean settings.
		$uuid    = '6eaccd1d-e3a1-4782-9531-d9c776657340';
		$form_id = $this->create_form(
			'',
			array(
				Meta_Keys::ACTIONS => array(
					array( 'id' => $uuid, 'type' => 'provider-missing', 'settings' => array( 'apiTokenName' => 'kept' ) ),
				),
			)
		);
		$this->assertSame(
			array( array( 'id' => $uuid, 'type' => 'provider-missing', 'requirement' => '', 'settings' => array( 'apiTokenName' => 'kept' ) ) ),
			$this->resolver( array() )->resolve_form_actions( $form_id )
		);

		$throwing = new class() extends Action_Type {
			public function type(): string { return 'throwing-sanitizer'; }
			public function sanitize( array $config ): array { throw new RuntimeException( 'boom' ); }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};
		$preserved = $this->resolver( array( $throwing ) )->sanitize(
			array( array( 'id' => $uuid, 'type' => 'throwing-sanitizer', 'settings' => array( 'keep' => 'yes', 'bad' => new stdClass() ) ) )
		);
		$this->assertSame( array( 'keep' => 'yes' ), $preserved[0]['settings'] );

		// Action count is capped at MAX_ACTIONS.
		$many = array( 'not-an-array', array( 'id' => 'missing-type' ) );
		for ( $i = 0; $i < 25; ++$i ) {
			$many[] = array( 'type' => 'u-' . $i, 'settings' => array( 'i' => $i ) );
		}
		$this->assertCount( Action_Resolver::MAX_ACTIONS, $this->resolver( array() )->sanitize( $many ) );
	}

	public function test_requirement_stays_outside_settings_validates_bounds_and_affects_compatibility_id(): void {
		$seen    = array();
		$handler = new class( $seen ) extends Action_Type {
			public function __construct( private array &$seen ) {}
			public function type(): string { return 'req-fixture'; }
			public function sanitize( array $config ): array { $this->seen[] = $config; return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};

		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry, new Formula_Source_Validator() );
		$source   = " =(%Consent% == \"yes\")\n";
		$clean    = $resolver->sanitize(
			array(
				array( 'type' => 'req-fixture', 'requirement' => $source, 'settings' => array( 'v' => 'canonical' ) ),
			)
		);

		$this->assertSame( $source, $clean[0]['requirement'] );
		$this->assertArrayNotHasKey( 'requirement', $clean[0]['settings'] );
		$this->assertArrayNotHasKey( 'requirement', $seen[0] );

		$invalid = $resolver->sanitize(
			array(
				array( 'type' => 'm', 'requirement' => '=' . str_repeat( 'x', 4096 ), 'settings' => array() ),
				array( 'type' => 'm', 'requirement' => "=true\0", 'settings' => array() ),
				array( 'type' => 'm', 'requirement' => "=\xC3", 'settings' => array() ),
				array( 'type' => 'm', 'requirement' => array( '=true' ), 'settings' => array() ),
				array( 'type' => 'm', 'requirement' => '=1 +', 'settings' => array() ),
			)
		);
		$this->assertSame( array( '=', '=', '=', '=', '=1 +' ), array_column( $invalid, 'requirement' ) );

		$a = $resolver->sanitize( array( array( 'type' => 'p', 'requirement' => '=true', 'settings' => array( 'same' => true ) ) ) )[0];
		$b = $resolver->sanitize( array( array( 'type' => 'p', 'requirement' => '=false', 'settings' => array( 'same' => true ) ) ) )[0];
		$this->assertNotSame( $a['id'], $b['id'] );
		$this->assertSame( '=true', $resolver->normalize_structure( array( $a ) )[0]['requirement'] );
	}

	/** @param array<int, Action_Type> $handlers */
	private function resolver( array $handlers ): Action_Resolver {
		$registry = new Action_Type_Registry( $handlers );
		$registry->freeze();
		return new Action_Resolver( $registry );
	}
}
