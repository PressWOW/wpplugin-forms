<?php
/**
 * Least-privilege action resolver for selected Password fields.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use PressWOW\Forms\Services\Formulas\Template_Result;
use PressWOW\Forms\Services\Placeholder_Resolver;

/**
 * Exposes only explicitly granted Password values to opted-in sensitive actions.
 */
final class Sensitive_Action_Context {

	/** A Closure makes accidental native serialization fail closed. */
	private \Closure $serialization_guard;

	/** @var array<string, string>|null */
	private ?array $folded_values = null;

	/**
	 * @param array<string, string> $values Scoped exact values.
	 * @param array<string, string> $labels Scoped safe labels.
	 */
	public function __construct(
		private readonly array $values,
		private readonly array $labels
	) {
		$this->serialization_guard = static fn(): null => null;
	}

	public function get( string $key ): ?string {
		( $this->serialization_guard )();
		return $this->values[ $key ] ?? null;
	}

	/**
	 * Resolve only explicitly granted Password placeholders.
	 *
	 * @param array<string, mixed>  $safe_payload          Ordinary action values.
	 * @param array<string, string> $safe_labels           Ordinary action labels.
	 * @param array<string, mixed>  $safe_resolver_payload Server-owned resolver-only values.
	 * @param array<string, string> $safe_resolver_labels  Server-owned resolver-only labels.
	 */
	public function resolve_placeholders(
		string $template,
		array $safe_payload = array(),
		array $safe_labels = array(),
		array $safe_resolver_payload = array(),
		array $safe_resolver_labels = array()
	): string {
		( $this->serialization_guard )();
		return Placeholder_Resolver::resolve(
			$template,
			$safe_payload,
			$safe_labels,
			false,
			array_replace( $safe_resolver_payload, $this->values ),
			array_replace( $safe_resolver_labels, $this->labels )
		);
	}

	/**
	 * Resolve an authored safe template before inserting granted Password bytes.
	 *
	 * @param callable(string): Template_Result $safe_resolver One-pass ordinary/formula resolver.
	 */
	public function resolve_opaque_template( string $template, callable $safe_resolver ): Template_Result {
		( $this->serialization_guard )();
		if ( array() === $this->values || ! str_contains( $template, '%' ) ) {
			return $safe_resolver( $template );
		}

		$replacements = array();
		$marker_base  = 'PWFORMSSENSITIVEOPAQUE' . bin2hex( random_bytes( 16 ) );
		while ( str_contains( $template, $marker_base ) ) {
			$marker_base .= 'X';
		}

		$protected = (string) preg_replace_callback(
			'/%([^%]+)%/u',
			function ( array $capture ) use ( &$replacements, $marker_base ): string {
				$value = $this->placeholder_value( $capture[1] );
				if ( null === $value ) {
					return $capture[0];
				}
				$marker                  = $marker_base . count( $replacements ) . 'END';
				$replacements[ $marker ] = $value;
				return $marker;
			},
			$template
		);

		$result = $safe_resolver( $protected );
		return $result->success
			? Template_Result::success( strtr( (string) $result->value, $replacements ), $result->dependencies )
			: $result;
	}

	/** Redact provider-controlled result state before hooks or persistence. */
	public function redact_result( Action_Result $result ): Action_Result {
		return $result->without_sensitive_data( $this->values );
	}

	private function placeholder_value( string $identifier ): ?string {
		if ( null === $this->folded_values ) {
			$lookup = array();
			foreach ( $this->labels as $key => $label ) {
				if ( isset( $this->values[ $key ] ) ) {
					$lookup[ mb_convert_case( trim( $label ), MB_CASE_FOLD, 'UTF-8' ) ] ??= $this->values[ $key ];
				}
			}
			foreach ( $this->values as $key => $value ) {
				$lookup[ mb_convert_case( trim( $key ), MB_CASE_FOLD, 'UTF-8' ) ] = $value;
			}
			$this->folded_values = $lookup;
		}
		return $this->folded_values[ mb_convert_case( trim( $identifier ), MB_CASE_FOLD, 'UTF-8' ) ] ?? null;
	}
}
