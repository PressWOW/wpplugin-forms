<?php
/**
 * Stable formula-reference persistence.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

use PressWOW\Forms\Services\Field_Key;

/** Rewrites uniquely resolved label tokens to canonical field/output keys. */
final class Formula_Reference_Canonicalizer {
	/** @var array<string, array<string, mixed>>|callable */
	private mixed $action_definitions;

	/** @param array<string, array<string, mixed>>|callable(): array<string, array<string, mixed>> $action_definitions Frozen action definitions or lazy provider. */
	public function __construct(
		private Formula_Source_Catalog $catalog = new Formula_Source_Catalog(),
		array|callable $action_definitions = array()
	) {
		$this->action_definitions = $action_definitions;
	}

	/**
	 * Canonicalize proposed sources, using the prior schema before the proposed one.
	 *
	 * @param array<int, mixed> $blocks Proposed parsed blocks.
	 * @param array<int, mixed> $actions Proposed action envelopes.
	 * @param array<int, mixed> $previous_blocks Previously stored parsed blocks.
	 * @param array<int, mixed> $previous_actions Previously stored actions.
	 */
	public function canonicalize(
		array &$blocks,
		array &$actions,
		array $previous_blocks = array(),
		array $previous_actions = array()
	): void {
		$proposed_fields = $this->field_descriptors( $blocks );
		$previous_fields = $this->field_descriptors( $previous_blocks );
		$proposed_action = $this->action_scopes( $proposed_fields, $actions );
		$previous_action = $this->action_scopes( $previous_fields, $previous_actions );

		$this->catalog->transform(
			$blocks,
			$actions,
			function ( string $source, array $context ) use ( $proposed_fields, $previous_fields, $proposed_action, $previous_action ): string {
				$action_position = isset( $context['action_position'] ) ? (int) $context['action_position'] : null;
				if ( null !== $action_position ) {
					$proposed = $proposed_action[ $action_position ] ?? $proposed_fields;
					$previous = $previous_action[ $action_position ] ?? $previous_fields;
					return $this->rewrite( $source, $proposed, count( $proposed ), $previous, count( $previous ), $context );
				}

				$proposed_boundary = max( 0, (int) ( $context['before_index'] ?? count( $proposed_fields ) ) );
				$previous_boundary = $this->previous_boundary( $context, $previous_fields, $proposed_boundary );
				return $this->rewrite( $source, $proposed_fields, $proposed_boundary, $previous_fields, $previous_boundary, $context );
			}
		);
	}

	/**
	 * @param array<int, array{key: string, label: string, inputType: string}> $proposed Proposed descriptors.
	 * @param array<int, array{key: string, label: string, inputType: string}> $previous Previous descriptors.
	 * @param array<string, mixed> $context Source context.
	 */
	private function rewrite(
		string $source,
		array $proposed,
		int $proposed_boundary,
		array $previous,
		int $previous_boundary,
		array $context
	): string {
		if ( ! str_contains( $source, '%' ) ) {
			return $source;
		}

		$proposed_resolver = new Formula_Variables( $proposed, array(), $proposed_boundary );
		$previous_resolver = new Formula_Variables( $previous, array(), $previous_boundary );
		$result            = '';
		$position          = 0;
		$length            = strlen( $source );
		$formula_depth     = str_starts_with( $source, '=' ) ? 1 : 0;
		$quote             = '';
		$escaped           = false;

		while ( $position < $length ) {
			$character = $source[ $position ];
			if ( $formula_depth > 0 && '' !== $quote ) {
				$result .= $character;
				if ( $escaped ) {
					$escaped = false;
				} elseif ( '\\' === $character ) {
					$escaped = true;
				} elseif ( $quote === $character ) {
					$quote = '';
				}
				++$position;
				continue;
			}
			if ( 0 === $formula_depth && '(=' === substr( $source, $position, 2 ) ) {
				$formula_depth = 1;
				$result       .= '(=';
				$position     += 2;
				continue;
			}
			if ( $formula_depth > 0 && in_array( $character, array( "'", '"' ), true ) ) {
				$quote   = $character;
				$result .= $character;
				++$position;
				continue;
			}
			if ( $formula_depth > 0 && '(' === $character ) {
				++$formula_depth;
			} elseif ( $formula_depth > 0 && ')' === $character ) {
				--$formula_depth;
			}
			if ( '%' !== $character ) {
				$result .= $character;
				++$position;
				continue;
			}

			$end = strpos( $source, '%', $position + 1 );
			if ( false === $end ) {
				$result .= substr( $source, $position );
				break;
			}
			$identifier = Formula_Variables::trim_identifier( substr( $source, $position + 1, $end - $position - 1 ) );
			$key        = $this->canonical_key( $identifier, $previous_resolver, $proposed_resolver, $context );
			if ( null !== $key ) {
				$result  .= '%' . $key . '%';
				$position = $end + 1;
				continue;
			}
			if ( 1 === preg_match( '/\A%[0-9a-f]{2}/i', substr( $source, $position, 3 ) ) ) {
				$result   .= substr( $source, $position, 3 );
				$position += 3;
				continue;
			}
			$result  .= substr( $source, $position, $end - $position + 1 );
			$position = $end + 1;
		}

		return $result;
	}

	/** @param array<string, mixed> $context Source context. */
	private function canonical_key(
		string $identifier,
		Formula_Variables $previous,
		Formula_Variables $proposed,
		array $context
	): ?string {
		if ( 'validation' === ( $context['consumer'] ?? null ) && in_array( Formula_Variables::fold_identifier( $identifier ), array( 'value', 'empty', 'parsevalid' ), true ) ) {
			return $identifier;
		}
		$current = $proposed->resolve( $identifier );
		if (
			$current['found']
			&& Formula_Variables::fold_identifier( $identifier ) === Formula_Variables::fold_identifier( $current['key'] )
		) {
			return (string) $current['key'];
		}

		$legacy = $previous->resolve( $identifier );
		if ( $legacy['found'] ) {
			$verified = $proposed->resolve( (string) $legacy['key'] );
			return $verified['found'] ? (string) $verified['key'] : null;
		}

		return $current['found'] ? (string) $current['key'] : null;
	}

	/**
	 * @param array<string, mixed> $context Source context.
	 * @param array<int, array{key: string, label: string, inputType: string}> $previous Previous descriptors.
	 */
	private function previous_boundary( array $context, array $previous, int $fallback ): int {
		$field_key = is_string( $context['field_key'] ?? null ) ? $context['field_key'] : '';
		if ( '' !== $field_key ) {
			foreach ( $previous as $index => $descriptor ) {
				if ( $field_key === $descriptor['key'] ) {
					return $index;
				}
			}
		}
		return min( $fallback, count( $previous ) );
	}

	/**
	 * @param array<int, mixed> $blocks Parsed blocks.
	 * @return array<int, array{key: string, label: string, inputType: string}>
	 */
	private function field_descriptors( array $blocks ): array {
		$descriptors = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name  = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( $this->is_field( $name ) && 'password' !== (string) ( $attrs['inputType'] ?? '' ) ) {
				$key = is_string( $attrs['fieldKey'] ?? null ) ? trim( $attrs['fieldKey'] ) : '';
				if ( '' !== $key ) {
					$descriptors[] = array(
						'key'       => $key,
						'label'     => is_string( $attrs['label'] ?? null ) ? $attrs['label'] : '',
						'inputType' => is_string( $attrs['inputType'] ?? null ) ? $attrs['inputType'] : '',
					);
				}
			}
			$descriptors = array_merge( $descriptors, $this->field_descriptors( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() ) );
		}
		return $descriptors;
	}

	/**
	 * @param array<int, array{key: string, label: string, inputType: string}> $fields Form fields.
	 * @param array<int, mixed> $actions Action envelopes.
	 * @return array<int, array<int, array{key: string, label: string, inputType: string}>>
	 */
	private function action_scopes( array $fields, array $actions ): array {
		$scopes      = array();
		$descriptors = $fields;
		$definitions = is_callable( $this->action_definitions ) ? ( $this->action_definitions )() : $this->action_definitions;
		$definitions = is_array( $definitions ) ? $definitions : array();
		foreach ( $actions as $position => $action ) {
			$scopes[ $position ] = $descriptors;
			if ( ! is_array( $action ) ) {
				continue;
			}
			$type       = is_string( $action['type'] ?? null ) ? $action['type'] : '';
			$definition = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : array();
			$settings   = array_replace(
				is_array( $definition['defaults'] ?? null ) ? $definition['defaults'] : array(),
				is_array( $action['settings'] ?? null ) ? $action['settings'] : array()
			);
			foreach ( is_array( $definition['outputs'] ?? null ) ? $definition['outputs'] : array() as $output ) {
				if ( ! is_array( $output ) || ! is_string( $output['nameSetting'] ?? null ) ) {
					continue;
				}
				$label = is_string( $settings[ $output['nameSetting'] ] ?? null ) ? trim( $settings[ $output['nameSetting'] ] ) : '';
				$key   = Field_Key::base_from_label( $label );
				if ( '' !== $label && '' !== $key ) {
					$descriptors[] = array(
						'key'       => $key,
						'label'     => $label,
						'inputType' => '',
					);
				}
			}
		}
		return $scopes;
	}

	private function is_field( string $name ): bool {
		return in_array(
			$name,
			array( 'pwforms/textfield', 'pwforms/textarea', 'pwforms/single-checkbox', 'pwforms/multiple-checkboxes', 'pwforms/radio-buttons', 'pwforms/dropdown' ),
			true
		);
	}
}
