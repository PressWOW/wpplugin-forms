<?php
/**
 * Validation rule registry lifecycle tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;

final class Validation_Rule_Registry_Lifecycle_Test extends TestCase {

	public function test_builtin_rule_translations_are_deferred_until_freeze(): void {
		$translation_calls = array();
		$uses_wp_hooks     = function_exists( 'add_filter' ) && function_exists( 'remove_filter' );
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
			} else {
				unset( $GLOBALS['pwforms_unit_translation_calls'] );
			}
		}
	}

	public function test_editor_definitions_and_default_messages_are_computed_lazily(): void {
		$registry = new Validation_Rule_Registry();
		$registry->freeze();

		$prop = new \ReflectionProperty( Validation_Rule_Registry::class, 'editor_definitions' );
		self::assertNull( $prop->getValue( $registry ) );

		$editor_definitions = $registry->editor_definitions();
		self::assertArrayHasKey( 'required', $editor_definitions );
		self::assertSame( $editor_definitions, $prop->getValue( $registry ) );
	}
}
