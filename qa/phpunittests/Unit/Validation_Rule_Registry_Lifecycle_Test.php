<?php
/**
 * Validation rule registry lifecycle tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Tests\Unit;

use LogicException;
use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;

final class Validation_Rule_Registry_Lifecycle_Test extends TestCase {

	protected function tearDown(): void {
		remove_all_filters( 'pwforms_validation_rule_definitions' );
		unset( $GLOBALS['pwforms_unit_translation_calls'] );
		parent::tearDown();
	}

	public function test_builtin_rule_translations_are_deferred_until_freeze(): void {
		$translation_calls = array();
		$uses_wp_hooks     = defined( 'ABSPATH' );
		$observer          = static function ( string $translation, string $text, string $domain ) use ( &$translation_calls ): string {
			if ( 'presswow-forms' === $domain ) {
				$translation_calls[] = array( $text, $domain );
			}
			return $translation;
		};

		if ( $uses_wp_hooks ) {
			add_filter( 'gettext', $observer, 10, 3 );
		} else {
			$GLOBALS['pwforms_unit_translation_calls'] =& $translation_calls;
		}

		try {
			$registry = new Validation_Rule_Registry();

			self::assertSame( array(), $translation_calls );
			$registry->freeze();
			self::assertNotSame( array(), $translation_calls );
			self::assertArrayHasKey( 'required', $registry->all() );
		} finally {
			if ( $uses_wp_hooks ) {
				remove_filter( 'gettext', $observer, 10 );
			}
		}
	}

	public function test_freeze_is_idempotent_and_rejects_reads_before_freeze(): void {
		$filter_calls = 0;
		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ) use ( &$filter_calls ): array {
				++$filter_calls;
				return $definitions;
			}
		);

		$registry = new Validation_Rule_Registry();
		try {
			$registry->all();
			self::fail( 'Reading an unfrozen registry should throw.' );
		} catch ( LogicException ) {
			self::assertSame( 0, $filter_calls );
		}

		$registry->freeze();
		$registry->freeze();

		self::assertSame( 1, $filter_calls );
	}

	public function test_editor_definitions_compute_lazily_and_expose_mandatory_ids(): void {
		$default_message_calls = 0;
		$mandatory_calls       = 0;

		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ) use ( &$default_message_calls, &$mandatory_calls ): array {
				$definitions['lazy_mandatory'] = array(
					'type'            => 'lazy_mandatory',
					'label'           => 'Lazy Mandatory',
					'description'     => 'Checks deferred editor definition compilation.',
					'supportedFields' => array( 'text', 'email' ),
					'singleton'       => true,
					'mandatory'       => static function ( array $field ) use ( &$mandatory_calls ): bool {
						++$mandatory_calls;
						return 'email' === ( $field['inputType'] ?? '' );
					},
					'parameterSchema' => array(
						'properties'           => array(),
						'required'             => array(),
						'additionalProperties' => false,
					),
					'compiler'        => 'lazy_mandatory',
					'defaultMessage'  => static function () use ( &$default_message_calls ): string {
						++$default_message_calls;
						return 'Lazy default message.';
					},
					'editor'          => array(
						'group'      => 'mandatory',
						'parameters' => array(),
					),
				);
				return $definitions;
			}
		);

		$registry = new Validation_Rule_Registry();
		$registry->freeze();

		self::assertSame( 0, $default_message_calls );
		self::assertSame( 0, $mandatory_calls );
		self::assertArrayHasKey( 'lazy_mandatory', $registry->all() );

		$defs = $registry->editor_definitions();
		self::assertSame( 1, $default_message_calls );
		self::assertSame( 2, $mandatory_calls );
		self::assertSame( Validation_Rule_Schema::mandatory_id( 'email_format' ), $defs['email_format']['mandatoryId'] );
		self::assertSame( Validation_Rule_Schema::mandatory_id( 'lazy_mandatory' ), $defs['lazy_mandatory']['mandatoryId'] );
		self::assertArrayNotHasKey( 'mandatoryId', $defs['required'] );

		// Cached on subsequent reads.
		self::assertSame( $defs, $registry->editor_definitions() );
		self::assertSame( 1, $default_message_calls );
	}
}
