<?php
/**
 * Field key derivation unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Field_Key;

final class FieldKeyUnitTest extends TestCase {

	public function test_base_from_label_slugifies_and_falls_back(): void {
		$this->assertSame( 'full-name', Field_Key::base_from_label( 'Full Name' ) );
		$this->assertSame( 'e-mail-address', Field_Key::base_from_label( 'E-mail Address!' ) );
		$this->assertSame( Field_Key::EMPTY_LABEL_KEY, Field_Key::base_from_label( '' ) );
		$this->assertSame( Field_Key::EMPTY_LABEL_KEY, Field_Key::base_from_label( '   ' ) );
		$this->assertSame( Field_Key::EMPTY_LABEL_KEY, Field_Key::base_from_label( '***' ) );
	}

	public function test_assign_keeps_distinct_labels_distinct(): void {
		$keys = Field_Key::assign(
			array(
				array( 'label' => 'Name' ),
				array( 'label' => 'Email' ),
				array( 'label' => 'Message' ),
			)
		);

		$this->assertSame( array( 'name', 'email', 'message' ), $keys );
	}

	public function test_assign_deduplicates_duplicate_labels_in_document_order(): void {
		$keys = Field_Key::assign(
			array(
				array( 'label' => 'Email' ),
				array( 'label' => 'Email' ),
				array( 'label' => 'Email' ),
			)
		);

		$this->assertSame( array( 'email', 'email-2', 'email-3' ), $keys );
	}

	public function test_assign_handles_empty_labels(): void {
		$keys = Field_Key::assign(
			array(
				array( 'label' => '' ),
				array( 'label' => '' ),
			)
		);

		$this->assertSame( array( 'field', 'field-2' ), $keys );
	}

	public function test_assign_honours_stored_legacy_key(): void {
		$keys = Field_Key::assign(
			array(
				array(
					'label'    => 'Anything',
					'fieldKey' => 'legacy_key',
				),
			)
		);

		$this->assertSame( array( 'legacy_key' ), $keys );
	}

	public function test_assign_reserves_legacy_keys_before_deriving(): void {
		// The derived key for "Email" would naturally be `email`, but a later
		// field stores the legacy key `email`. Legacy keys are reserved first,
		// so the derived field gets `email-2` and the legacy field keeps `email`.
		$keys = Field_Key::assign(
			array(
				array( 'label' => 'Email' ),
				array(
					'label'    => 'Work address',
					'fieldKey' => 'email',
				),
			)
		);

		$this->assertSame( array( 'email-2', 'email' ), $keys );
	}

	public function test_assign_is_deterministic_for_the_same_input(): void {
		$input = array(
			array( 'label' => 'Email' ),
			array( 'label' => 'Email' ),
			array( 'label' => '' ),
		);

		$this->assertSame( Field_Key::assign( $input ), Field_Key::assign( $input ) );
	}

	public function test_sanitize_reference_preserves_encoded_unicode_and_legacy_keys(): void {
		$unicode_key = 'uber-e-mail-%e5%90%8d%e5%89%8d';

		$this->assertSame( $unicode_key, Field_Key::sanitize_reference( $unicode_key ) );
		$this->assertSame( 'legacy_key', Field_Key::sanitize_reference( 'Legacy_Key!' ) );
		$this->assertSame( 'unsafezz', Field_Key::sanitize_reference( 'unsafe%zz' ) );
	}

	public function test_assign_preserves_stored_percent_encoded_unicode_field_key(): void {
		$unicode_key = 'uber-e-mail-%e5%90%8d%e5%89%8d';

		$keys = Field_Key::assign(
			array(
				array(
					'label'    => 'Über E-Mail 名前',
					'fieldKey' => $unicode_key,
				),
			)
		);

		$this->assertSame( array( $unicode_key ), $keys );
	}
}
