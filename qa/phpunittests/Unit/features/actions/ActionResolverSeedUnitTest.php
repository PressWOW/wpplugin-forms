<?php
/**
 * Action_Resolver envelope sanitization, normalization, and default-seed unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;

final class ActionResolverSeedUnitTest extends TestCase {

	private int $form_id = 101;
	private Action_Resolver $resolver;

	protected function setUp(): void {
		parent::setUp();

		$this->form_id                     = 101;
		$GLOBALS['pwforms_unit_post_meta'] = array();
		$GLOBALS['pwforms_unit_options']   = array( 'admin_email' => 'admin@example.org' );

		$registry = new Action_Type_Registry(
			array( new Email_Action( new Email_Service() ), new Webhook_Action() )
		);
		$registry->freeze();
		$this->resolver = new Action_Resolver( $registry );
	}

	protected function tearDown(): void {
		$GLOBALS['pwforms_unit_post_meta'] = array();
		$GLOBALS['pwforms_unit_options']   = array();
		parent::tearDown();
	}

	public function test_default_actions_factory_seeds_canonical_email_envelope_and_empty_meta_resolves_empty(): void {
		$defaults = Form_Post_Type::default_actions();

		$this->assertCount( 1, $defaults );
		$this->assertTrue( wp_is_uuid( $defaults[0]['id'], 4 ) );
		$this->assertSame( 'email', $defaults[0]['type'] );
		$this->assertSame( '', $defaults[0]['requirement'] );
		$this->assertSame( 'admin@example.org', $defaults[0]['settings']['to'] );
		$this->assertSame( array( 'to', 'subject', 'fromName', 'replyToField', 'additionalContent' ), array_keys( $defaults[0]['settings'] ) );

		$this->assertSame( array(), $this->resolver->resolve_form_actions( $this->form_id ) );
	}

	public function test_stored_actions_resolve_without_mutating_persisted_meta(): void {
		$stored_actions = $this->resolver->sanitize_for_persistence(
			array(
				array(
					'type'     => 'email',
					'settings' => array(
						'to'      => '%Email%',
						'subject' => 'Thanks',
					),
				),
				array(
					'type'     => 'webhook',
					'settings' => array(
						'url' => 'https://hook.example.org/?n=%Name%',
					),
				),
			)
		);
		$GLOBALS['pwforms_unit_post_meta'][ $this->form_id ] = array( '_pwforms_actions' => $stored_actions );

		$actions = $this->resolver->resolve_form_actions( $this->form_id );

		$this->assertCount( 2, $actions );
		$this->assertTrue( wp_is_uuid( $actions[0]['id'], 4 ) );
		$this->assertSame( 'email', $actions[0]['type'] );
		$this->assertSame( '%Email%', $actions[0]['settings']['to'] );
		$this->assertSame( 'Thanks', $actions[0]['settings']['subject'] );
		$this->assertSame( '', $actions[0]['settings']['fromName'] );
		$this->assertSame( '', $actions[0]['settings']['replyToField'] );
		$this->assertTrue( wp_is_uuid( $actions[1]['id'], 4 ) );
		$this->assertSame( 'webhook', $actions[1]['type'] );
		$this->assertSame( 'https://hook.example.org/?n=%Name%', $actions[1]['settings']['url'] );
		$this->assertSame( $stored_actions, $GLOBALS['pwforms_unit_post_meta'][ $this->form_id ]['_pwforms_actions'] );
	}

	public function test_sanitize_preserves_unavailable_types_strips_unknown_keys_and_enforces_cap(): void {
		$clean = $this->resolver->sanitize(
			array(
				array(
					'type'     => 'email',
					'settings' => array(
						'to'       => 'a@b.com',
						'subject'  => 'Hi',
						'evil'     => '<script>',
						'fromName' => 'Bob',
					),
				),
				array(
					'type'     => 'sms',
					'settings' => array( 'to' => '+411' ),
				),
				array(
					'type'     => 'webhook',
					'settings' => array( 'url' => 'https://x' ),
				),
				'not-an-array',
			)
		);

		$this->assertCount( 3, $clean );
		$this->assertSame( array( 'id', 'type', 'requirement', 'settings' ), array_keys( $clean[0] ) );
		$this->assertSame( array( 'to', 'subject', 'fromName', 'replyToField', 'additionalContent' ), array_keys( $clean[0]['settings'] ) );
		$this->assertArrayNotHasKey( 'evil', $clean[0]['settings'] );
		$this->assertSame( 'sms', $clean[1]['type'] );
		$this->assertSame( array( 'to' => '+411' ), $clean[1]['settings'] );
		$this->assertSame( 'webhook', $clean[2]['type'] );
		$this->assertSame( array(), $this->resolver->sanitize( 'nope' ) );
		$this->assertSame( array(), $this->resolver->sanitize( 42 ) );

		$many = array_fill( 0, Action_Resolver::MAX_ACTIONS + 5, array( 'type' => 'email', 'settings' => array( 'to' => 'a@b.com' ) ) );
		$this->assertCount( Action_Resolver::MAX_ACTIONS, $this->resolver->sanitize( $many ) );
	}

	public function test_runtime_bounds_overlong_formula_source_and_nested_key_value_depth(): void {
		$overlong = $this->resolver->normalize_structure(
			array(
				array(
					'id'          => '95000000-0000-4000-8000-000000000002',
					'type'        => 'webhook',
					'requirement' => '',
					'settings'    => array(
						'bodyMode' => 'raw',
						'body'     => '(=' . str_repeat( 'x', Action_Resolver::MAX_STRING_LENGTH ),
						'headers'  => array(
							array(
								'key'   => 'X-Test',
								'value' => 'value',
								'extra' => array( 'level-1' => array( 'level-2' => array( 'level-3' => array( 'discarded' => 'value' ) ) ) ),
							),
						),
					),
				),
			)
		);

		$this->assertTrue( Action_Resolver::is_exact_settings( $overlong[0]['settings'] ) );
		$this->assertSame( Action_Resolver::MAX_STRING_LENGTH, mb_strlen( $overlong[0]['settings']['body'], 'UTF-8' ) );
		$this->assertArrayNotHasKey( 'level-3', $overlong[0]['settings']['headers'][0]['extra']['level-1']['level-2'] );
	}

	public function test_singleton_pruning_keeps_first_instance_before_action_cap(): void {
		$singleton = new class() extends Action_Type {
			public function type(): string {
				return 'singleton';
			}
			public function is_singleton(): bool {
				return true;
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};
		$registry = new Action_Type_Registry( array( $singleton, new Email_Action( new Email_Service() ) ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );

		$pair = array(
			array(
				'id'       => '11111111-1111-4111-8111-111111111111',
				'type'     => 'singleton',
				'settings' => array( 'keep' => 'first' ),
			),
			array(
				'id'       => '22222222-2222-4222-8222-222222222222',
				'type'     => 'singleton',
				'settings' => array( 'keep' => 'second' ),
			),
		);
		$this->assertSame( 'first', $resolver->sanitize_for_persistence( $pair )[0]['settings']['keep'] );
		$this->assertCount( 1, $resolver->sanitize_for_persistence( $pair ) );
		$this->assertCount( 1, $resolver->normalize_structure( $pair ) );

		$overflow   = array_fill( 0, Action_Resolver::MAX_ACTIONS, array( 'type' => 'singleton', 'settings' => array() ) );
		$overflow[] = array( 'type' => 'email', 'settings' => array( 'to' => 'kept@example.org' ) );
		$this->assertSame(
			array( 'singleton', 'email' ),
			array_column( $resolver->normalize_structure( $overflow ), 'type' )
		);
	}
}
