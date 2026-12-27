<?php
/**
 * Action_Resolver back-compat seed and envelope unit tests.
 *
 * Runs in BOTH suites: under the pure-unit bootstrap it drives the stateful
 * get_post_meta/get_option stubs; under the WordPress integration suite it
 * creates a real form post. The seed/sanitize behavior is identical either way.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Email_Service;

final class ActionResolverSeedUnitTest extends TestCase {

	/**
	 * Whether the real WordPress runtime is loaded (integration suite) vs the
	 * pure-unit bootstrap stubs. The seed logic needs get_post_meta/get_option;
	 * this test exercises it identically in both contexts.
	 *
	 * @var bool
	 */
	private bool $wp_loaded = false;

	private int $form_id = 101;

	private Action_Resolver $resolver;

	protected function setUp(): void {
		parent::setUp();

		$this->wp_loaded = function_exists( 'update_post_meta' ) && defined( 'ABSPATH' );

		if ( $this->wp_loaded ) {
			$this->form_id = (int) wp_insert_post(
				array(
					'post_type'   => 'pwforms_form',
					'post_status' => 'publish',
					'post_title'  => 'Resolver Seed Form',
				)
			);
			update_option( 'admin_email', 'admin@example.org' );
		} else {
			$this->form_id                     = 101;
			$GLOBALS['pwforms_unit_post_meta'] = array();
			$GLOBALS['pwforms_unit_options']   = array( 'admin_email' => 'admin@example.org' );
		}

		$this->resolver = new Action_Resolver(
			array( new Email_Action( new Email_Service() ), new Webhook_Action() )
		);
	}

	protected function tearDown(): void {
		if ( $this->wp_loaded ) {
			wp_delete_post( $this->form_id, true );
		} else {
			$GLOBALS['pwforms_unit_post_meta'] = array();
			$GLOBALS['pwforms_unit_options']   = array();
		}

		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private function set_form_meta( array $meta ): void {
		if ( $this->wp_loaded ) {
			foreach ( $meta as $key => $value ) {
				update_post_meta( $this->form_id, $key, $value );
			}
			return;
		}

		if ( array_key_exists( '_pwforms_actions', $meta ) ) {
			$meta['_pwforms_actions'] = $this->resolver->sanitize_for_persistence( $meta['_pwforms_actions'] );
		}

		$GLOBALS['pwforms_unit_post_meta'][ $this->form_id ] = $meta;
	}

	/**
	 * @return mixed
	 */
	private function get_form_meta( string $key ): mixed {
		if ( $this->wp_loaded ) {
			return get_post_meta( $this->form_id, $key, true );
		}

		return $GLOBALS['pwforms_unit_post_meta'][ $this->form_id ][ $key ] ?? null;
	}

	public function test_empty_actions_and_empty_recipient_seeds_admin_email(): void {
		$this->set_form_meta( array( '_pwforms_actions' => array() ) );

		$actions = $this->resolver->resolve_form_actions( $this->form_id );

		$this->assertCount( 1, $actions );
		$this->assertSame( 'default-email:' . $this->form_id, $actions[0]['id'] );
		$this->assertSame( 'email', $actions[0]['type'] );
		$this->assertSame( 'admin@example.org', $actions[0]['settings']['to'] );
		$this->assertSame( '', $actions[0]['settings']['subject'] );
	}

	public function test_empty_actions_seeds_from_legacy_recipient_meta(): void {
		$this->set_form_meta(
			array(
				'_pwforms_recipient_email' => 'editor@example.org',
				'_pwforms_email_subject'   => 'Custom Subject',
				'_pwforms_from_name'       => 'Acme Team',
				'_pwforms_reply_to_field'  => 'email',
			)
		);
		$actions = $this->resolver->resolve_form_actions( $this->form_id );

		$this->assertSame(
			array(
				array(
					'id'          => 'default-email:' . $this->form_id,
					'type'        => 'email',
					'requirement' => '',
					'settings'    => array(
						'to'           => 'editor@example.org',
						'subject'      => 'Custom Subject',
						'fromName'     => 'Acme Team',
						'replyToField' => 'email',
					),
				),
			),
			$actions
		);
	}

	public function test_non_empty_actions_win_and_legacy_meta_ignored(): void {
		$stored_actions = array(
			array(
				'type'    => 'email',
				'to'      => '%Email%',
				'subject' => 'Thanks',
			),
			array(
				'type' => 'webhook',
				'url'  => 'https://hook.example.org/?n=%Name%',
			),
		);
		$this->set_form_meta(
			array(
				// Legacy recipient should be IGNORED when actions are set.
				'_pwforms_recipient_email' => 'legacy@example.org',
				'_pwforms_actions'         => $stored_actions,
			)
		);
		$persisted_actions = $this->get_form_meta( '_pwforms_actions' );

		$actions = $this->resolver->resolve_form_actions( $this->form_id );

		$this->assertCount( 2, $actions );
		$this->assertStringStartsWith( 'legacy-', $actions[0]['id'] );
		$this->assertSame( 'email', $actions[0]['type'] );
		$this->assertSame( '%Email%', $actions[0]['settings']['to'] );
		$this->assertSame( 'Thanks', $actions[0]['settings']['subject'] );
		$this->assertSame( '', $actions[0]['settings']['fromName'] );
		$this->assertSame( '', $actions[0]['settings']['replyToField'] );
		$this->assertStringStartsWith( 'legacy-', $actions[1]['id'] );
		$this->assertSame( 'webhook', $actions[1]['type'] );
		$this->assertSame( 'https://hook.example.org/?n=%Name%', $actions[1]['settings']['url'] );
		$this->assertSame(
			$persisted_actions,
			$this->get_form_meta( '_pwforms_actions' ),
			'Reopening actions resolves the saved configuration without rewriting its stored meta.'
		);
	}

	public function test_sanitize_preserves_unavailable_types(): void {
		$clean = $this->resolver->sanitize(
			array(
				array(
					'type' => 'email',
					'to'   => 'a@b.com',
				),
				array(
					'type' => 'sms',
					'to'   => '+411',
				),
				array(
					'type' => 'webhook',
					'url'  => 'https://x',
				),
				'not-an-array',
			)
		);

		$this->assertCount( 3, $clean );
		$this->assertSame( 'email', $clean[0]['type'] );
		$this->assertSame( 'sms', $clean[1]['type'] );
		$this->assertSame( array( 'to' => '+411' ), $clean[1]['settings'] );
		$this->assertSame( 'webhook', $clean[2]['type'] );
	}

	public function test_sanitize_strips_unknown_email_config_keys(): void {
		$clean = $this->resolver->sanitize(
			array(
				array(
					'type'     => 'email',
					'to'       => 'a@b.com',
					'subject'  => 'Hi',
					'evil'     => '<script>',
					'fromName' => 'Bob',
				),
			)
		);

		$this->assertSame(
			array( 'id', 'type', 'requirement', 'settings' ),
			array_keys( $clean[0] )
		);
		$this->assertSame(
			array( 'to', 'subject', 'fromName', 'replyToField', 'additionalContent' ),
			array_keys( $clean[0]['settings'] )
		);
		$this->assertArrayNotHasKey( 'evil', $clean[0]['settings'] );
	}

	public function test_sanitize_caps_actions_at_max(): void {
		$many = array();
		for ( $i = 0; $i < Action_Resolver::MAX_ACTIONS + 5; $i++ ) {
			$many[] = array(
				'type' => 'email',
				'to'   => "a$i@b.com",
			);
		}

		$clean = $this->resolver->sanitize( $many );

		$this->assertCount( Action_Resolver::MAX_ACTIONS, $clean );
	}

	public function test_sanitize_non_array_returns_empty(): void {
		$this->assertSame( array(), $this->resolver->sanitize( 'nope' ) );
		$this->assertSame( array(), $this->resolver->sanitize( 42 ) );
	}

	public function test_runtime_bounds_invalid_overlong_formula_source_to_the_shared_contract(): void {
		$actions = $this->resolver->normalize_structure(
			array(
				array(
					'id'          => '95000000-0000-4000-8000-000000000002',
					'type'        => 'webhook',
					'requirement' => '',
					'settings'    => array(
						'bodyMode' => 'raw',
						'body'     => '(=' . str_repeat( 'x', Action_Resolver::MAX_STRING_LENGTH ),
					),
				),
			)
		);

		$this->assertTrue( Action_Resolver::is_exact_settings( $actions[0]['settings'] ) );
		$this->assertSame( Action_Resolver::MAX_STRING_LENGTH, mb_strlen( $actions[0]['settings']['body'], 'UTF-8' ) );
	}

	public function test_runtime_key_value_rows_use_shared_root_relative_depth(): void {
		$actions = $this->resolver->normalize_structure(
			array(
				array(
					'id'          => '95000000-0000-4000-8000-000000000002',
					'type'        => 'webhook',
					'requirement' => '',
					'settings'    => array(
						'headers' => array(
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

		$this->assertTrue( Action_Resolver::is_exact_settings( $actions[0]['settings'] ) );
		$this->assertArrayNotHasKey( 'level-3', $actions[0]['settings']['headers'][0]['extra']['level-1']['level-2'] );
	}

	public function test_persistence_and_runtime_keep_first_registered_singleton_only(): void {
		$singleton = new class() extends Action_Type {
			public function type(): string {
				return 'singleton'; }
			public function is_singleton(): bool {
				return true; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
		};
		$resolver  = new Action_Resolver( array( $singleton ) );
		$source    = array(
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

		$this->assertSame( 'first', $resolver->sanitize_for_persistence( $source )[0]['settings']['keep'] );
		$this->assertCount( 1, $resolver->sanitize_for_persistence( $source ) );
		$this->assertCount( 1, $resolver->normalize_structure( $source ) );
	}

	public function test_singleton_healing_happens_before_the_canonical_action_cap(): void {
		$singleton = new class() extends Action_Type {
			public function type(): string {
				return 'singleton'; }
			public function is_singleton(): bool {
				return true; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
		};
		$resolver  = new Action_Resolver( array( $singleton, new Email_Action( new Email_Service() ) ) );
		$source    = array_fill( 0, Action_Resolver::MAX_ACTIONS, array( 'type' => 'singleton' ) );
		$source[]  = array(
			'type' => 'email',
			'to'   => 'kept@example.org',
		);

		$this->assertSame(
			array( 'singleton', 'email' ),
			array_column( $resolver->normalize_structure( $source ), 'type' )
		);
	}
}
