<?php
/**
 * Persisted semantic input-purpose policy.
 *
 * @package PressWOW\Forms\Domain
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Domain;

/**
 * Normalizes field purpose independently from authored labels.
 */
final class Field_Semantic_Purpose {

	public const INHERIT      = 'inherit';
	public const NONE         = 'none';
	public const NAME         = 'name';
	public const EMAIL        = 'email';
	public const ORGANIZATION = 'organization';
	public const TEL          = 'tel';
	public const URL          = 'url';
	public const MESSAGE      = 'message';

	/** @return list<string> */
	public static function values(): array {
		return array( self::INHERIT, self::NONE, self::NAME, self::EMAIL, self::ORGANIZATION, self::TEL, self::URL, self::MESSAGE );
	}

	public static function default_for( string $block_type, string $input_type ): string {
		if ( 'textarea' === $block_type ) {
			return self::MESSAGE;
		}

		return match ( $input_type ) {
			'email' => self::EMAIL,
			'tel' => self::TEL,
			'url' => self::URL,
			default => self::NONE,
		};
	}

	public static function effective( string $purpose, string $block_type, string $input_type ): string {
		if ( '' === $purpose || self::INHERIT === $purpose ) {
			return self::default_for( $block_type, $input_type );
		}

		return self::is_valid_for( $purpose, $block_type, $input_type ) ? $purpose : self::NONE;
	}

	public static function is_valid_for( string $purpose, string $block_type, string $input_type ): bool {
		if ( ! in_array( $purpose, self::values(), true ) ) {
			return false;
		}
		if ( self::INHERIT === $purpose || self::NONE === $purpose ) {
			return true;
		}
		if ( 'password' === $input_type ) {
			return false;
		}
		if ( 'textarea' === $block_type ) {
			return self::MESSAGE === $purpose;
		}
		if ( ! in_array( $input_type, array( 'text', 'email', 'tel', 'url' ), true ) ) {
			return false;
		}

		return in_array( $purpose, array( self::NAME, self::EMAIL, self::ORGANIZATION, self::TEL, self::URL, self::MESSAGE ), true );
	}

	public static function autocomplete( string $effective_purpose ): string {
		return in_array( $effective_purpose, array( self::NAME, self::EMAIL, self::ORGANIZATION, self::TEL, self::URL ), true )
			? $effective_purpose
			: '';
	}

	/**
	 * Return the compiled data policy for one effective purpose.
	 *
	 * @return array{purpose: string, sensitivity: string, exportEligible: bool, integrationEligible: bool, autocomplete: string}
	 */
	public static function policy( string $effective_purpose ): array {
		$purpose  = in_array( $effective_purpose, self::values(), true ) ? $effective_purpose : self::NONE;
		$personal = self::NONE !== $purpose;

		return array(
			'purpose'             => $purpose,
			'sensitivity'         => $personal ? 'personal' : 'neutral',
			'exportEligible'      => true,
			'integrationEligible' => $personal,
			'autocomplete'        => self::autocomplete( $purpose ),
		);
	}
}
