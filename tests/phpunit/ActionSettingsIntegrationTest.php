<?php
/**
 * Global action settings integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Settings_Page;
use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\MailerLite_Action;

final class ActionSettingsIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings_Page::OPTION_NAME );
	}

	public function tear_down(): void {
		delete_option( Settings_Page::OPTION_NAME );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_validator_accepts_secret_and_repeater_controls(): void {
		$definition = Action_Definition_Validator::normalize_settings(
			array(
				'label'       => 'Provider',
				'description' => 'Credentials.',
				'controls'    => array(
					array(
						'key'   => 'token',
						'type'  => 'secret',
						'label' => 'Token',
					),
					array(
						'key'     => 'rows',
						'type'    => 'repeater',
						'label'   => 'Rows',
						'columns' => array(
							array(
								'key'   => 'name',
								'label' => 'Name',
								'type'  => 'text',
							),
						),
					),
				),
			)
		);

		$this->assertNotNull( $definition );
		$this->assertSame( array( 'token', 'rows' ), array_column( $definition['controls'], 'key' ) );
		$this->assertNull(
			Action_Definition_Validator::normalize_settings(
				array(
					'label'    => 'Bad',
					'controls' => array(),
					'unknown'  => true,
				)
			)
		);
		$this->assertNull(
			Action_Definition_Validator::normalize_settings(
				array(
					'label'    => 'Bad',
					'controls' => array(
						array(
							'key'   => 'x',
							'type'  => 'textarea',
							'label' => 'X',
						),
					),
				)
			)
		);
	}

	public function test_settings_page_sanitizes_registered_and_preserves_unavailable_namespaces(): void {
		update_option(
			Settings_Page::OPTION_NAME,
			array(
				'akismet_enabled' => false,
				'actions'         => array(
					'fixture'     => array( 'token' => 'existing' ),
					'unavailable' => array( 'secret' => 'preserved' ),
				),
			)
		);

		$handler  = $this->handler();
		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();
		$page  = new Settings_Page( $registry );
		$clean = $page->sanitize(
			array(
				'akismet_enabled' => '1',
				'actions'         => array(
					'fixture' => array(
						'_present' => '1',
						'token'    => '',
						'rows'     => array( array( 'name' => '<b>Row</b>' ) ),
					),
				),
			)
		);

		$this->assertTrue( $clean['akismet_enabled'] );
		$this->assertSame( 'existing', $clean['actions']['fixture']['token'] );
		$this->assertSame( 'Row', $clean['actions']['fixture']['rows'][0]['name'] );
		$this->assertSame( array( 'secret' => 'preserved' ), $clean['actions']['unavailable'] );
	}

	public function test_store_reads_only_array_namespaces(): void {
		update_option(
			Settings_Page::OPTION_NAME,
			array(
				'actions' => array(
					'fixture' => array( 'token' => 'value' ),
					'bad'     => 'not-an-array',
				),
			)
		);

		$store = new Settings_Repository();
		$this->assertSame( array( 'token' => 'value' ), $store->action( 'fixture' ) );
		$this->assertSame( 'value', $store->action_value( 'fixture', 'token' ) );
		$this->assertArrayNotHasKey( 'bad', $store->action_settings() );
	}

	public function test_settings_page_renders_mailerlite_section_without_printing_secret(): void {
		update_option(
			Settings_Page::OPTION_NAME,
			array(
				'actions' => array(
					'mailerlite' => array(
						'apiKey' => 'never-print-this-secret',
						'groups' => array(
							array(
								'name' => 'Readers',
								'id'   => 'group-1',
							),
						),
						'fields' => array(),
					),
				),
			)
		);

		$store    = new Settings_Repository();
		$registry = new Action_Type_Registry( array( new MailerLite_Action( $store ) ) );
		$registry->freeze();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		( new Settings_Page( $registry, $store ) )->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'pwforms-action-settings-mailerlite', $html );
		$this->assertStringContainsString( 'group-1', $html );
		$this->assertStringContainsString( 'A value is configured', $html );
		$this->assertStringNotContainsString( 'never-print-this-secret', $html );
	}

	private function handler(): Action_Type {
		return new class() extends Action_Type {
			public function type(): string {
				return 'fixture';
			}

			public function settings_definition(): array {
				return array(
					'label'    => 'Fixture',
					'controls' => array(
						array(
							'key'   => 'token',
							'type'  => 'secret',
							'label' => 'Token',
						),
						array(
							'key'     => 'rows',
							'type'    => 'repeater',
							'label'   => 'Rows',
							'columns' => array(
								array(
									'key'   => 'name',
									'label' => 'Name',
									'type'  => 'text',
								),
							),
						),
					),
				);
			}

			public function sanitize_settings( array $settings, array $existing ): array {
				$token = sanitize_text_field( (string) ( $settings['token'] ?? '' ) );
				if ( '' === $token ) {
					$token = (string) ( $existing['token'] ?? '' );
				}

				$rows = array();
				foreach ( (array) ( $settings['rows'] ?? array() ) as $row ) {
					if ( is_array( $row ) ) {
						$rows[] = array( 'name' => sanitize_text_field( (string) ( $row['name'] ?? '' ) ) );
					}
				}

				return array(
					'token' => $token,
					'rows'  => $rows,
				);
			}

			public function settings_configured(): bool {
				return true;
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};
	}
}
