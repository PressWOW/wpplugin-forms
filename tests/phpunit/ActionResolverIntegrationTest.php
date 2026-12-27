<?php
/**
 * Action envelope resolver integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;

final class ActionResolverIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'pwforms_action_types' );

		parent::tear_down();
	}

	public function test_envelope_retains_uuid_and_active_configurable_defaults_are_sanitized(): void {
		$uuid    = 'c24675d8-dc4d-41ab-a6ba-bb083f340f59';
		$handler = new class() extends Action_Type {
			public function type(): string {
				return 'fixture-ai';
			}

			public function definition(): array {
				return array(
					'label'    => 'Fixture AI',
					'defaults' => array(
						'prompt'      => 'Default prompt',
						'outputField' => 'Result',
						'mode'        => 'short',
					),
					'controls' => array(),
				);
			}

			public function sanitize( array $config ): array {
				return array(
					'type'        => $config['type'],
					'prompt'      => sanitize_text_field( (string) $config['prompt'] ),
					'outputField' => sanitize_text_field( (string) $config['outputField'] ),
					'mode'        => sanitize_key( (string) $config['mode'] ),
				);
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};

		$resolver = $this->resolver( array( $handler ) );
		$clean    = $resolver->sanitize(
			array(
				array(
					'id'       => $uuid,
					'type'     => 'fixture-ai',
					'settings' => array(
						'prompt'      => '  Classify <b>%Message%</b>  ',
						'outputField' => 'Sentiment',
					),
				),
			),
			'form:123'
		);

		$this->assertSame( $uuid, $clean[0]['id'] );
		$this->assertSame( 'fixture-ai', $clean[0]['type'] );
		$this->assertSame(
			array(
				'prompt'      => 'Classify %Message%',
				'outputField' => 'Sentiment',
				'mode'        => 'short',
			),
			$clean[0]['settings']
		);

		$uppercase_uuid        = strtoupper( $uuid );
		$clean[0]['id']        = $uppercase_uuid;
		$uppercase_uuid_action = $resolver->sanitize( $clean );
		$this->assertSame( $uppercase_uuid, $uppercase_uuid_action[0]['id'] );
	}

	public function test_structural_normalization_preserves_runtime_ids_without_defaults_or_handler_sanitize(): void {
		$handler = new class() extends Action_Type {
			public int $sanitize_calls = 0;

			public function type(): string {
				return 'fixture-ai';
			}

			public function definition(): array {
				return array(
					'label'    => 'Fixture AI',
					'defaults' => array( 'addedDefault' => 'must not appear' ),
					'controls' => array(),
				);
			}

			public function sanitize( array $config ): array {
				++$this->sanitize_calls;

				return array( 'type' => 'fixture-ai', 'value' => strtoupper( (string) ( $config['value'] ?? '' ) ) );
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};
		$resolver = $this->resolver( array( $handler ) );
		$uuid     = '81aa0be1-8a0c-4e56-b628-4bc9ecf47848';
		$legacy   = 'legacy-0123456789abcdef0123456789abcdef';

		$clean = $resolver->normalize_structure(
			array(
				array( 'id' => $uuid, 'type' => 'fixture-ai', 'settings' => array( 'value' => ' <b>uuid</b> ' ) ),
				array( 'id' => $legacy, 'type' => 'fixture-ai', 'settings' => array( 'value' => 'legacy' ) ),
				array( 'id' => 'default-email:42', 'type' => 'fixture-ai', 'settings' => array( 'value' => 'default' ) ),
				array( 'id' => 'invalid', 'type' => 'fixture-ai', 'settings' => array( 'value' => 'generated' ) ),
			)
		);

		$this->assertSame( 0, $handler->sanitize_calls );
		$this->assertSame( $uuid, $clean[0]['id'] );
		$this->assertSame( $legacy, $clean[1]['id'] );
		$this->assertSame( 'default-email:42', $clean[2]['id'] );
		$this->assertMatchesRegularExpression( '/^legacy-[a-f0-9]{32}$/', $clean[3]['id'] );
		$this->assertSame( array( 'value' => ' <b>uuid</b> ' ), $clean[0]['settings'] );
		$this->assertArrayNotHasKey( 'addedDefault', $clean[0]['settings'] );

		$save_clean = $resolver->sanitize_for_persistence( array( array( 'type' => 'fixture-ai', 'settings' => array( 'value' => 'save' ) ) ) );
		$this->assertSame( 1, $handler->sanitize_calls );
		$this->assertSame( array( 'value' => 'SAVE' ), $save_clean[0]['settings'] );
	}

	public function test_structural_normalization_skips_non_stringable_types_without_aborting_later_actions(): void {
		$resource = fopen( 'php://memory', 'r' );
		$this->assertIsResource( $resource );
		$stringable = new class() implements Stringable {
			public function __toString(): string {
				return 'stringable-type';
			}
		};

		$clean = $this->resolver( array() )->normalize_structure(
			array(
				array( 'type' => array( 'bad' ) ),
				array( 'type' => new stdClass() ),
				array( 'type' => $resource ),
				array( 'type' => $stringable ),
				array( 'type' => 'valid-type' ),
			)
		);

		$this->assertSame( array( 'stringable-type', 'valid-type' ), array_column( $clean, 'type' ) );
		fclose( $resource );
	}

	public function test_flat_email_and_webhook_actions_convert_to_deterministic_envelopes(): void {
		$resolver = $this->resolver(
			array(
				new Email_Action( new Email_Service() ),
				new Webhook_Action(),
			)
		);

		$raw = array(
			array(
				'type'         => 'email',
				'to'           => 'team@example.org',
				'subject'      => 'New lead',
				'fromName'     => 'PressWOW',
				'replyToField' => 'email',
			),
			array(
				'type' => 'webhook',
				'url'  => 'https://example.org/hook?message=%Message%',
			),
		);

		$first  = $resolver->sanitize( $raw, 'form:10' );
		$second = $resolver->sanitize( $raw, 'embed:999' );

		$this->assertSame( $first, $second, 'Compatibility IDs must not depend on a form, embed, or source ID.' );
		$this->assertMatchesRegularExpression( '/^legacy-[a-f0-9]{32}$/', $first[0]['id'] );
		$this->assertMatchesRegularExpression( '/^legacy-[a-f0-9]{32}$/', $first[1]['id'] );
		$this->assertSame( 'email', $first[0]['type'] );
		$this->assertSame( 'team@example.org', $first[0]['settings']['to'] );
		$this->assertSame( 'webhook', $first[1]['type'] );
		$this->assertSame( 'https://example.org/hook?message=%Message%', $first[1]['settings']['url'] );

		$reordered_settings    = $raw;
		$reordered_settings[0] = array(
			'replyToField' => 'email',
			'fromName'     => 'PressWOW',
			'subject'      => 'New lead',
			'to'           => 'team@example.org',
			'type'         => 'email',
		);
		$this->assertSame(
			$first[0]['id'],
			$resolver->sanitize( $reordered_settings )[0]['id'],
			'Canonical settings JSON must not depend on object key order.'
		);
	}

	public function test_default_email_uses_form_specific_compatibility_id(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'admin@example.org' );

		$resolved = ( new Action_Resolver() )->resolve_form_actions( $form_id );

		$this->assertSame( 'default-email:' . $form_id, $resolved[0]['id'] );
		$this->assertSame( 'email', $resolved[0]['type'] );
		$this->assertSame( 'admin@example.org', $resolved[0]['settings']['to'] );
	}

	public function test_unavailable_action_is_preserved_with_structurally_bounded_settings(): void {
		$object_entries = array();
		$list_entries   = array();
		$resource       = stream_context_create();
		$this->assertIsResource( $resource );
		for ( $index = 0; $index < 105; ++$index ) {
			$object_entries[ 'ProviderKey' . $index ] = 'value-' . $index;
			$list_entries[]                           = $index;
		}

		$clean = $this->resolver( array() )->sanitize(
			array(
				array(
					'id'       => 'invalid-id',
					'type'     => 'Provider Custom',
					'settings' => array(
						'<b>Provider.Custom Key</b>' => "<i>value</i>\nline",
						'nullable'                   => null,
						'enabled'                    => true,
						'count'                      => 7,
						'ratio'                      => 1.5,
						'long'                       => str_repeat( 'a', 20_100 ),
						'object'                     => $object_entries,
						'list'                       => $list_entries,
						'deep'                       => array(
							'l2' => array(
								'l3' => array(
									'l4' => array(
										'l5' => array(
											'l6' => array( 'discarded' => 'value' ),
										),
									),
								),
							),
						),
						'objectValue'                => new stdClass(),
						'callback'                   => static fn() => true,
						'callableString'             => 'strlen',
						'mailString'                 => 'mail',
						'dateString'                 => 'date',
						'timeString'                 => 'time',
						'callableArray'              => array( 'DateTime', 'createFromFormat' ),
						'ordinaryString'             => 'not-a-real-function',
						'ordinaryList'               => array( 'alpha', 'beta' ),
						'resource'                   => $resource,
						'infinite'                   => INF,
					),
				),
			)
		);

		$this->assertCount( 1, $clean );
		$this->assertSame( 'providercustom', $clean[0]['type'] );
		$this->assertMatchesRegularExpression( '/^legacy-[a-f0-9]{32}$/', $clean[0]['id'] );
		$this->assertSame( "<i>value</i>\nline", $clean[0]['settings']['<b>Provider.Custom Key</b>'] );
		$this->assertNull( $clean[0]['settings']['nullable'] );
		$this->assertTrue( $clean[0]['settings']['enabled'] );
		$this->assertSame( 7, $clean[0]['settings']['count'] );
		$this->assertSame( 1.5, $clean[0]['settings']['ratio'] );
		$this->assertSame( 20_000, strlen( $clean[0]['settings']['long'] ) );
		$this->assertCount( 100, $clean[0]['settings']['object'] );
		$this->assertCount( 100, $clean[0]['settings']['list'] );
		$this->assertArrayNotHasKey( 'l6', $clean[0]['settings']['deep']['l2']['l3']['l4']['l5'] );
		$this->assertArrayNotHasKey( 'objectValue', $clean[0]['settings'] );
		$this->assertArrayNotHasKey( 'callback', $clean[0]['settings'] );
		$this->assertSame( 'strlen', $clean[0]['settings']['callableString'] );
		$this->assertSame( 'mail', $clean[0]['settings']['mailString'] );
		$this->assertSame( 'date', $clean[0]['settings']['dateString'] );
		$this->assertSame( 'time', $clean[0]['settings']['timeString'] );
		$this->assertSame( array( 'DateTime', 'createFromFormat' ), $clean[0]['settings']['callableArray'] );
		$this->assertSame( 'not-a-real-function', $clean[0]['settings']['ordinaryString'] );
		$this->assertSame( array( 'alpha', 'beta' ), $clean[0]['settings']['ordinaryList'] );
		$this->assertArrayNotHasKey( 'resource', $clean[0]['settings'] );
		$this->assertArrayNotHasKey( 'infinite', $clean[0]['settings'] );
		unset( $resource );
	}

	public function test_unavailable_type_survives_stored_form_resolution(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$uuid    = '6eaccd1d-e3a1-4782-9531-d9c776657340';
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'id'       => $uuid,
					'type'     => 'provider-missing',
					'settings' => array( 'apiTokenName' => 'kept' ),
				),
			)
		);

		$resolved = $this->resolver( array() )->resolve_form_actions( $form_id );

		$this->assertSame(
			array(
				array(
					'id'       => $uuid,
					'type'     => 'provider-missing',
					'requirement' => '',
					'settings' => array( 'apiTokenName' => 'kept' ),
				),
			),
			$resolved
		);
	}

	public function test_throwing_sanitizer_preserves_structurally_normalized_settings(): void {
		$throwing = new class() extends Action_Type {
			public function type(): string {
				return 'throwing-sanitizer';
			}

			public function sanitize( array $config ): array {
				throw new RuntimeException( 'Provider sanitizer failed.' );
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};
		$uuid     = '9ffb21db-b8a2-4d82-86a3-e74e375daee7';

		$clean = $this->resolver( array( $throwing ) )->sanitize(
			array(
				array(
					'id'       => $uuid,
					'type'     => 'throwing-sanitizer',
					'settings' => array(
						'ProviderSetting' => '<b>preserved</b>',
						'bad'             => new stdClass(),
					),
				),
			)
		);

		$this->assertSame( $uuid, $clean[0]['id'] );
		$this->assertSame( array( 'ProviderSetting' => '<b>preserved</b>' ), $clean[0]['settings'] );
	}

	public function test_handler_with_invalid_definition_still_sanitizes_as_legacy(): void {
		$handler = new class() extends Action_Type {
			public function type(): string {
				return 'invalid-definition';
			}

			public function definition(): array {
				return array(
					'label'    => 'Invalid definition',
					'controls' => array(
						array(
							'key'   => 'value',
							'type'  => 'unsupported',
							'label' => 'Value',
						),
					),
				);
			}

			public function sanitize( array $config ): array {
				return array(
					'type'  => 'invalid-definition',
					'value' => strtoupper( sanitize_text_field( (string) ( $config['value'] ?? '' ) ) ),
				);
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};

		$clean = $this->resolver( array( $handler ) )->sanitize(
			array(
				array(
					'type'  => 'invalid-definition',
					'value' => 'legacy behavior',
				),
			)
		);

		$this->assertSame( array( 'value' => 'LEGACY BEHAVIOR' ), $clean[0]['settings'] );
	}

	public function test_invalid_entries_are_skipped_and_action_count_is_capped_at_twenty(): void {
		$actions = array(
			array(
				'id'       => 'missing-type',
				'settings' => array( 'kept' => false ),
			),
			'not-an-array',
		);

		for ( $index = 0; $index < 25; ++$index ) {
			$actions[] = array(
				'type'     => 'unavailable-' . $index,
				'settings' => array( 'index' => $index ),
			);
		}

		$clean = $this->resolver( array() )->sanitize( $actions );

		$this->assertCount( Action_Resolver::MAX_ACTIONS, $clean );
		$this->assertSame( 'unavailable-0', $clean[0]['type'] );
		$this->assertSame( 'unavailable-19', $clean[19]['type'] );
	}

	public function test_requirement_is_exact_envelope_source_and_never_reaches_provider_settings(): void {
		$seen = array();
		$handler = new class( $seen ) extends Action_Type {
			public function __construct( private array &$seen ) {}
			public function type(): string { return 'requirement-fixture'; }
			public function sanitize( array $config ): array {
				$this->seen[] = $config;
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};
		$resolver = $this->resolver( array( $handler ) );
		$source   = " =(%Consent% == \"yes\")\n";
		$clean    = $resolver->sanitize(
			array(
				array(
					'type'        => 'requirement-fixture',
					'requirement' => $source,
					'settings'    => array(
						'value' => 'canonical',
					),
				),
				array(
					'type'        => 'requirement-fixture',
					'requirement' => 'legacy-provider-value',
					'value'       => 'legacy-flat',
				),
			)
		);

		$this->assertSame( $source, $clean[0]['requirement'] );
		$this->assertArrayNotHasKey( 'requirement', $clean[0]['settings'] );
		$this->assertArrayNotHasKey( 'requirement', $seen[0] );
		$this->assertSame( 'canonical', $seen[0]['value'] );
		$this->assertSame( '', $clean[1]['requirement'] );
		$this->assertSame( 'legacy-provider-value', $clean[1]['settings']['requirement'] );
		$this->assertSame( 'legacy-provider-value', $seen[1]['requirement'] );
		$round_trip = $resolver->sanitize( array( $clean[1] ) );
		$this->assertSame( '', $round_trip[0]['requirement'] );
		$this->assertSame( 'legacy-provider-value', $round_trip[0]['settings']['requirement'] );
		$this->assertSame( 'legacy-provider-value', $seen[2]['requirement'] );

		$invalid = $resolver->sanitize(
			array(
				array( 'type' => 'missing', 'requirement' => '=' . str_repeat( 'x', 4096 ), 'settings' => array() ),
				array( 'type' => 'missing', 'requirement' => "=true\0", 'settings' => array() ),
				array( 'type' => 'missing', 'requirement' => "=\xC3", 'settings' => array() ),
				array( 'type' => 'missing', 'requirement' => array( '=true' ), 'settings' => array() ),
				array( 'type' => 'missing', 'requirement' => '=1 +', 'settings' => array() ),
			)
		);
		$this->assertSame( array( '=', '=', '=', '=', '=1 +' ), array_column( $invalid, 'requirement' ) );
	}

	public function test_reuses_an_injected_source_validator_and_keeps_the_legacy_constructor(): void {
		$legacy = new Action_Resolver( array() );
		$this->assertSame( '=true', $legacy->sanitize( array( array( 'type' => 'missing', 'requirement' => '=true', 'settings' => array() ) ) )[0]['requirement'] );

		$registry = new Action_Type_Registry( array() );
		$registry->freeze();
		$validator = new Formula_Source_Validator();
		$resolver  = new Action_Resolver( $registry, $validator );
		$this->assertSame( '=false', $resolver->sanitize( array( array( 'type' => 'missing', 'requirement' => '=false', 'settings' => array() ) ) )[0]['requirement'] );

		$property = new ReflectionProperty( $resolver, 'source_validator' );
		$this->assertSame( $validator, $property->getValue( $resolver ) );
	}

	public function test_requirement_participates_in_compatibility_identity_and_survives_structural_normalization(): void {
		$resolver = $this->resolver( array() );
		$first = $resolver->sanitize(
			array( array( 'type' => 'missing-provider', 'requirement' => '=true', 'settings' => array( 'same' => true ) ) )
		)[0];
		$second = $resolver->sanitize(
			array( array( 'type' => 'missing-provider', 'requirement' => '=false', 'settings' => array( 'same' => true ) ) )
		)[0];
		$historical = $resolver->sanitize(
			array( array( 'type' => 'missing-provider', 'settings' => array( 'same' => true ) ) )
		)[0];

		$this->assertNotSame( $first['id'], $second['id'] );
		$this->assertSame( 'legacy-85ca422331a4112452ff7dcbd6935ce2', $historical['id'] );
		$this->assertSame( $historical['id'], $resolver->sanitize( array( $historical ) )[0]['id'] );
		$this->assertSame( '=true', $resolver->normalize_structure( array( $first ) )[0]['requirement'] );
	}

	/**
	 * @param array<int, Action_Type> $handlers Action handlers.
	 */
	private function resolver( array $handlers ): Action_Resolver {
		$registry = new Action_Type_Registry( $handlers );
		$registry->freeze();

		return new Action_Resolver( $registry );
	}
}
