<?php
/**
 * Closed formula-variable resolver.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

/**
 * Resolves ordered field keys before unique labels, without object access.
 */
final class Formula_Variables {

	/** @var array<string, array{key: string, label: string, index: int}> */
	private array $keys = array();

	/** @var array<string, array<int, array{key: string, label: string, index: int}>> */
	private array $all_labels = array();

	/**
	 * Prepared descriptor indexes reused across boundaries during one request.
	 *
	 * @var array<string, array{keys: array<string, array{key: string, label: string, index: int}>, labels: array<string, array<int, array{key: string, label: string, index: int}>>}>
	 */
	private static array $descriptor_indexes = array();

	private const DESCRIPTOR_INDEX_LIMIT = 64;

	/** @var array<string, mixed> */
	private array $values;

	/**
	 * @param array<int, array{key?: mixed, label?: mixed}> $descriptors  Ordered field descriptors.
	 * @param array<string, mixed>                          $values       Values keyed by canonical key.
	 * @param int                                           $before_index Exclusive document-order boundary.
	 */
	public function __construct( array $descriptors, array $values, private int $before_index = PHP_INT_MAX ) {
		$this->values     = $values;
		$index            = self::descriptor_index( $descriptors );
		$this->keys       = $index['keys'];
		$this->all_labels = $index['labels'];
	}

	/**
	 * Prepare the immutable key and label maps for one descriptor sequence.
	 *
	 * @param array<int, array{key?: mixed, label?: mixed}> $descriptors Ordered field descriptors.
	 * @return array{keys: array<string, array{key: string, label: string, index: int}>, labels: array<string, array<int, array{key: string, label: string, index: int}>>}
	 */
	private static function descriptor_index( array $descriptors ): array {
		$identity = array();
		foreach ( $descriptors as $descriptor ) {
			$identity[] = array(
				'key'   => is_string( $descriptor['key'] ?? null ) ? $descriptor['key'] : null,
				'label' => is_string( $descriptor['label'] ?? null ) ? $descriptor['label'] : null,
			);
		}
		$fingerprint = '';
		foreach ( $identity as $descriptor ) {
			foreach ( array( 'key', 'label' ) as $property ) {
				$value        = $descriptor[ $property ];
				$fingerprint .= is_string( $value ) ? 's' . strlen( $value ) . ':' . $value : 'n';
			}
		}
		if ( array_key_exists( $fingerprint, self::$descriptor_indexes ) ) {
			return self::$descriptor_indexes[ $fingerprint ];
		}

		$keys   = array();
		$labels = array();
		foreach ( $identity as $index => $descriptor ) {
			$key = is_string( $descriptor['key'] ) ? self::trim_identifier( $descriptor['key'] ) : '';
			if ( '' === $key ) {
				continue;
			}

			$entry      = array(
				'key'   => $key,
				'label' => is_string( $descriptor['label'] ) ? $descriptor['label'] : '',
				'index' => $index,
			);
			$folded_key = self::fold_identifier( $key );
			if ( '' !== $folded_key && ! array_key_exists( $folded_key, $keys ) ) {
				$keys[ $folded_key ] = $entry;
			}

			$folded_label = self::fold_identifier( $entry['label'] );
			if ( '' === $folded_label ) {
				continue;
			}
			$labels[ $folded_label ] ??= array();
			$labels[ $folded_label ][] = $entry;
		}

		if ( count( self::$descriptor_indexes ) >= self::DESCRIPTOR_INDEX_LIMIT ) {
			array_shift( self::$descriptor_indexes );
		}
		self::$descriptor_indexes[ $fingerprint ] = array(
			'keys'   => $keys,
			'labels' => $labels,
		);

		return self::$descriptor_indexes[ $fingerprint ];
	}

	/**
	 * Build a resolver for an associative value map.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return self
	 */
	public static function from_values( array $values ): self {
		$descriptors = array();
		foreach ( $values as $key => $_value ) {
			$descriptors[] = array( 'key' => (string) $key );
		}
		return new self( $descriptors, $values );
	}

	/**
	 * Resolve one identifier.
	 *
	 * @param string $identifier Authored key or label.
	 * @return array{found: bool, key: string|null, value: mixed, error: string|null}
	 */
	public function resolve( string $identifier ): array {
		$folded = self::fold_identifier( $identifier );
		if ( '' === $folded ) {
			return $this->missing();
		}

		if ( array_key_exists( $folded, $this->keys ) ) {
			return $this->resolve_entry( $this->keys[ $folded ] );
		}

		$all    = $this->all_labels[ $folded ] ?? array();
		$scoped = array_values(
			array_filter(
				$all,
				fn( array $entry ): bool => $entry['index'] < $this->before_index
			)
		);
		if ( 1 === count( $scoped ) ) {
			return $this->found( $scoped[0] );
		}
		if ( count( $scoped ) > 1 ) {
			return $this->missing();
		}

		if ( 1 === count( $all ) ) {
			return $this->out_of_scope( $all[0] );
		}
		return $this->missing();
	}

	/**
	 * Canonicalize authored dependency identifiers.
	 *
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
				continue;
			}
			if ( ! in_array( $resolved['key'], $keys, true ) ) {
				$keys[] = $resolved['key'];
			}
		}
		return array(
			'keys'   => $keys,
			'errors' => $errors,
		);
	}

	/**
	 * Locale-neutral full case fold.
	 *
	 * @param mixed $value Candidate identifier.
	 * @return string
	 */
	public static function fold_identifier( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		return mb_convert_case( self::trim_identifier( $value ), MB_CASE_FOLD, 'UTF-8' );
	}

	/**
	 * Match ECMAScript String.trim's Unicode whitespace set.
	 *
	 * @param string $value Authored identifier or scalar text.
	 * @return string
	 */
	public static function trim_identifier( string $value ): string {
		$trimmed = preg_replace(
			'/^[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+|[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+$/u',
			'',
			$value
		);
		return is_string( $trimmed ) ? $trimmed : $value;
	}

	/**
	 * @param array{key: string, label: string, index: int} $entry Field descriptor.
	 * @return array{found: bool, key: string|null, value: mixed, error: string|null}
	 */
	private function resolve_entry( array $entry ): array {
		return $entry['index'] < $this->before_index ? $this->found( $entry ) : $this->out_of_scope( $entry );
	}

	/**
	 * @param array{key: string, label: string, index: int} $entry Field descriptor.
	 * @return array{found: bool, key: string|null, value: mixed, error: string|null}
	 */
	private function found( array $entry ): array {
		return array(
			'found' => true,
			'key'   => $entry['key'],
			'value' => array_key_exists( $entry['key'], $this->values ) ? $this->values[ $entry['key'] ] : '',
			'error' => null,
		);
	}

	/**
	 * @param array{key: string, label: string, index: int} $entry Field descriptor.
	 * @return array{found: bool, key: string|null, value: mixed, error: string|null}
	 */
	private function out_of_scope( array $entry ): array {
		return $this->missing(
			$entry['index'] === $this->before_index ? 'formula_self_reference' : 'formula_forward_reference',
			$entry['key']
		);
	}

	/**
	 * @return array{found: bool, key: string|null, value: mixed, error: string|null}
	 */
	private function missing( string $error = 'formula_unknown_variable', ?string $key = null ): array {
		return array(
			'found' => false,
			'key'   => $key,
			'value' => null,
			'error' => $error,
		);
	}
}
