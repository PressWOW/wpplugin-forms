<?php
/**
 * Closed formula-variable resolver.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

/** Resolves ordered field keys before unique labels, without object access. */
final class Formula_Variables {

	public const UNICODE_WHITESPACE = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

	private const INDEX_LIMIT = 64;
	private const ASCII_WS    = " \t\n\r\x0B\x0C";
	private const MISSING     = array(
		'found' => false,
		'key'   => null,
		'value' => null,
		'error' => 'formula_unknown_variable',
	);

	/** @var array<string, array{0: string, 1: int}> */
	private array $keys;

	/** @var array<string, array<int, array{0: string, 1: int}>> */
	private array $all_labels;

	/** @var array<string, array{0: array<string, array{0: string, 1: int}>, 1: array<string, array<int, array{0: string, 1: int}>>}> */
	private static array $descriptor_indexes = array();

	/** @var array<string, array<string, array{0: string, 1: int}>> */
	private static array $value_key_indexes = array();

	/** @var array<string, mixed> */
	private array $values;

	/**
	 * @param array<int, array{key?: mixed, label?: mixed}> $descriptors  Ordered field descriptors.
	 * @param array<string, mixed>                          $values       Values keyed by canonical key.
	 * @param int                                           $before_index Exclusive document-order boundary.
	 */
	public function __construct( array $descriptors, array $values, private int $before_index = PHP_INT_MAX ) {
		$this->values                          = $values;
		list( $this->keys, $this->all_labels ) = self::descriptor_index( $descriptors );
	}

	/** @param array<string, mixed> $values Values. */
	public static function from_values( array $values ): self {
		$instance = new self( array(), $values );
		if ( array() === $values ) {
			return $instance;
		}
		$raw_keys = array_keys( $values );
		$sig      = implode( "\0", $raw_keys );
		if ( ! isset( self::$value_key_indexes[ $sig ] ) ) {
			$keys = array();
			foreach ( $raw_keys as $index => $raw ) {
				$key    = self::trim_identifier( (string) $raw );
				$folded = '' !== $key ? self::fold_identifier( $key ) : '';
				if ( '' !== $folded && ! isset( $keys[ $folded ] ) ) {
					$keys[ $folded ] = array( $key, $index );
				}
			}
			if ( count( self::$value_key_indexes ) >= self::INDEX_LIMIT ) {
				unset( self::$value_key_indexes[ array_key_first( self::$value_key_indexes ) ] );
			}
			self::$value_key_indexes[ $sig ] = $keys;
		}
		$instance->keys = self::$value_key_indexes[ $sig ];
		return $instance;
	}

	/** @return array{found: bool, key: string|null, value: mixed, error: string|null} */
	public function resolve( string $identifier ): array {
		$folded = isset( $this->keys[ $identifier ] ) ? $identifier : self::fold_identifier( $identifier );
		if ( '' === $folded ) {
			return self::MISSING;
		}
		if ( isset( $this->keys[ $folded ] ) ) {
			return $this->entry_result( $this->keys[ $folded ] );
		}
		$all = $this->all_labels[ $folded ] ?? array();
		if ( array() === $all ) {
			return self::MISSING;
		}
		$matched = null;
		foreach ( $all as $entry ) {
			if ( $entry[1] >= $this->before_index ) {
				continue;
			}
			if ( null !== $matched ) {
				return self::MISSING;
			}
			$matched = $entry;
		}
		return null !== $matched ? $this->entry_result( $matched ) : ( 1 === count( $all ) ? $this->entry_result( $all[0] ) : self::MISSING );
	}

	/**
	 * @param array<int, string> $identifiers Identifiers.
	 * @return array{keys: array<int, string>, errors: array<int, array{identifier: string, error: string|null}>}
	 */
	public function canonicalize_dependencies( array $identifiers ): array {
		$keys   = array();
		$errors = array();
		foreach ( $identifiers as $identifier ) {
			$resolved = $this->resolve( $identifier );
			if ( ! $resolved['found'] ) {
				$errors[] = array(
					'identifier' => $identifier,
					'error'      => $resolved['error'],
				);
			} elseif ( ! in_array( $resolved['key'], $keys, true ) ) {
				$keys[] = $resolved['key'];
			}
		}
		return array(
			'keys'   => $keys,
			'errors' => $errors,
		);
	}

	/** Locale-neutral full case fold. */
	public static function fold_identifier( mixed $value ): string {
		$trimmed = is_string( $value ) ? self::trim_identifier( $value ) : '';
		if ( '' === $trimmed ) {
			return '';
		}
		return ctype_print( $trimmed ) ? strtolower( $trimmed ) : mb_convert_case( $trimmed, MB_CASE_FOLD, 'UTF-8' );
	}

	/** Match ECMAScript String.trim's Unicode whitespace set. */
	public static function trim_identifier( string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		$trimmed = trim( $value, self::ASCII_WS );
		if ( '' === $trimmed || ( ord( $trimmed[0] ) < 0x80 && ord( $trimmed[ strlen( $trimmed ) - 1 ] ) < 0x80 ) ) {
			return $trimmed;
		}
		$unicode = preg_replace( '/^[' . self::UNICODE_WHITESPACE . ']+|[' . self::UNICODE_WHITESPACE . ']+$/u', '', $value );
		return is_string( $unicode ) ? $unicode : $value;
	}

	/**
	 * @param array{0: string, 1: int} $entry Key and document index.
	 * @return array{found: bool, key: string|null, value: mixed, error: string|null}
	 */
	private function entry_result( array $entry ): array {
		$in_scope = $entry[1] < $this->before_index;
		return array(
			'found' => $in_scope,
			'key'   => $entry[0],
			'value' => $in_scope ? ( $this->values[ $entry[0] ] ?? '' ) : null,
			'error' => $in_scope ? null : ( $entry[1] === $this->before_index ? 'formula_self_reference' : 'formula_forward_reference' ),
		);
	}

	/**
	 * @param array<int, array{key?: mixed, label?: mixed}> $descriptors Ordered field descriptors.
	 * @return array{0: array<string, array{0: string, 1: int}>, 1: array<string, array<int, array{0: string, 1: int}>>}
	 */
	private static function descriptor_index( array $descriptors ): array {
		if ( array() === $descriptors ) {
			return array( array(), array() );
		}
		$fingerprint = '';
		foreach ( $descriptors as $d ) {
			$k            = is_string( $d['key'] ?? null ) ? $d['key'] : null;
			$l            = is_string( $d['label'] ?? null ) ? $d['label'] : null;
			$fingerprint .= ( null !== $k ? 's' . strlen( $k ) . ':' . $k : 'n' ) . ( null !== $l ? 's' . strlen( $l ) . ':' . $l : 'n' );
		}
		if ( isset( self::$descriptor_indexes[ $fingerprint ] ) ) {
			return self::$descriptor_indexes[ $fingerprint ];
		}

		$keys   = array();
		$labels = array();
		$index  = 0;
		foreach ( $descriptors as $d ) {
			$key = is_string( $d['key'] ?? null ) ? self::trim_identifier( $d['key'] ) : '';
			if ( '' !== $key ) {
				$entry = array( $key, $index );
				$fk    = self::fold_identifier( $key );
				if ( '' !== $fk && ! isset( $keys[ $fk ] ) ) {
					$keys[ $fk ] = $entry;
				}
				$fl = self::fold_identifier( is_string( $d['label'] ?? null ) ? $d['label'] : '' );
				if ( '' !== $fl ) {
					$labels[ $fl ][] = $entry;
				}
			}
			++$index;
		}
		if ( count( self::$descriptor_indexes ) >= self::INDEX_LIMIT ) {
			unset( self::$descriptor_indexes[ array_key_first( self::$descriptor_indexes ) ] );
		}
		self::$descriptor_indexes[ $fingerprint ] = array( $keys, $labels );
		return self::$descriptor_indexes[ $fingerprint ];
	}
}
