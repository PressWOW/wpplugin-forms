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
	 * @param array<int, mixed> $blocks           Proposed parsed blocks.
	 * @param array<int, mixed> $actions          Proposed action envelopes.
	 * @param array<int, mixed> $previous_blocks  Previously stored parsed blocks.
	 * @param array<int, mixed> $previous_actions Previously stored actions.
	 */
	public function canonicalize( array &$blocks, array &$actions, array $previous_blocks = array(), array $previous_actions = array() ): void {
		$proposed_fields = array();
		$previous_fields = array();
		$this->collect_field_descriptors( $blocks, $proposed_fields );
		$this->collect_field_descriptors( $previous_blocks, $previous_fields );
		$proposed_action = $this->action_scopes( $proposed_fields, $actions );
		$previous_action = $this->action_scopes( $previous_fields, $previous_actions );
		$prev_index      = array();
		foreach ( $previous_fields as $index => $descriptor ) {
			$prev_index[ $descriptor['key'] ] ??= $index;
		}
		$resolvers = array();

		$this->catalog->transform(
			$blocks,
			$actions,
			function ( string $source, array $context ) use ( $proposed_fields, $previous_fields, $proposed_action, $previous_action, $prev_index, &$resolvers ): string {
				if ( ! str_contains( $source, '%' ) ) {
					return $source;
				}
				if ( isset( $context['action_position'] ) ) {
					$pos  = (int) $context['action_position'];
					$prop = $proposed_action[ $pos ] ?? $proposed_fields;
					$prev = $previous_action[ $pos ] ?? $previous_fields;
					$rkey = 'a:' . $pos;
					if ( ! isset( $resolvers[ $rkey ] ) ) {
						$resolvers[ $rkey ] = array( new Formula_Variables( $prev, array(), count( $prev ) ), new Formula_Variables( $prop, array(), count( $prop ) ) );
					}
				} else {
					$prop_bound = max( 0, (int) ( $context['before_index'] ?? count( $proposed_fields ) ) );
					$fkey       = is_string( $context['field_key'] ?? null ) ? $context['field_key'] : '';
					$prev_bound = '' !== $fkey && isset( $prev_index[ $fkey ] ) ? $prev_index[ $fkey ] : min( $prop_bound, count( $previous_fields ) );
					$rkey       = 'f:' . $prop_bound . ':' . $prev_bound;
					if ( ! isset( $resolvers[ $rkey ] ) ) {
						$resolvers[ $rkey ] = array( new Formula_Variables( $previous_fields, array(), $prev_bound ), new Formula_Variables( $proposed_fields, array(), $prop_bound ) );
					}
				}
				list( $prev_res, $prop_res ) = $resolvers[ $rkey ];
				if ( 'action_setting' !== ( $context['consumer'] ?? null ) && str_starts_with( $source, '=' ) ) {
					return '=' . $this->rewrite_segment( substr( $source, 1 ), true, $prev_res, $prop_res, $context );
				}
				if ( ! str_contains( $source, '(=' ) ) {
					return $this->rewrite_segment( $source, false, $prev_res, $prop_res, $context );
				}
				$result = '';
				foreach ( Template_Resolver::scan_segments( $source )['segments'] as $seg ) {
					$result .= match ( $seg['type'] ) {
						'formula'  => '(=' . $this->rewrite_segment( $seg['value'], true, $prev_res, $prop_res, $context ) . ')',
						'unclosed' => '(=' . $this->rewrite_segment( $seg['value'], true, $prev_res, $prop_res, $context ),
						default    => $this->rewrite_segment( $seg['value'], false, $prev_res, $prop_res, $context ),
					};
				}
				return $result;
			}
		);
	}

	/** @param array<string, mixed> $context Source context. */
	private function rewrite_segment( string $text, bool $in_formula, Formula_Variables $previous, Formula_Variables $proposed, array $context ): string {
		if ( ! str_contains( $text, '%' ) ) {
			return $text;
		}
		$delims = $in_formula ? "'\"%" : '%';
		$result = '';
		$offset = 0;
		$length = strlen( $text );
		while ( $offset < $length ) {
			$span = strcspn( $text, $delims, $offset );
			if ( $span > 0 ) {
				$result .= substr( $text, $offset, $span );
				$offset += $span;
				if ( $offset >= $length ) {
					break;
				}
			}
			if ( '%' !== $text[ $offset ] ) {
				$end     = Template_Resolver::skip_quoted( $text, $offset, $length );
				$result .= substr( $text, $offset, $end - $offset );
				$offset  = $end;
				continue;
			}
			$end = strpos( $text, '%', $offset + 1 );
			if ( false === $end ) {
				return $result . substr( $text, $offset );
			}
			$id  = Formula_Variables::trim_identifier( substr( $text, $offset + 1, $end - $offset - 1 ) );
			$key = $this->canonical_key( $id, $previous, $proposed, $context );
			if ( null !== $key ) {
				$result .= '%' . $key . '%';
				$offset  = $end + 1;
			} elseif ( $offset + 2 < $length && 2 === strspn( $text, '0123456789abcdefABCDEF', $offset + 1, 2 ) ) {
				$result .= substr( $text, $offset, 3 );
				$offset += 3;
			} else {
				$result .= substr( $text, $offset, $end - $offset + 1 );
				$offset  = $end + 1;
			}
		}
		return $result;
	}

	/** @param array<string, mixed> $context Source context. */
	private function canonical_key( string $identifier, Formula_Variables $previous, Formula_Variables $proposed, array $context ): ?string {
		$folded = Formula_Variables::fold_identifier( $identifier );
		if ( 'validation' === ( $context['consumer'] ?? null ) && ( 'value' === $folded || 'empty' === $folded || 'parsevalid' === $folded ) ) {
			return $identifier;
		}
		$current = $proposed->resolve( $identifier );
		if ( $current['found'] && Formula_Variables::fold_identifier( $current['key'] ) === $folded ) {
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
	 * @param array<int, mixed>                                                $blocks      Parsed blocks.
	 * @param array<int, array{key: string, label: string, inputType: string}> $descriptors Collected descriptors.
	 */
	private function collect_field_descriptors( array $blocks, array &$descriptors ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name  = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( Formula_Source_Catalog::is_field_block( $name ) && 'password' !== (string) ( $attrs['inputType'] ?? '' ) ) {
				$key = is_string( $attrs['fieldKey'] ?? null ) ? trim( $attrs['fieldKey'] ) : '';
				if ( '' !== $key ) {
					$descriptors[] = array(
						'key'       => $key,
						'label'     => is_string( $attrs['label'] ?? null ) ? $attrs['label'] : '',
						'inputType' => is_string( $attrs['inputType'] ?? null ) ? $attrs['inputType'] : '',
					);
				}
			}
			if ( is_array( $block['innerBlocks'] ?? null ) && array() !== $block['innerBlocks'] ) {
				$this->collect_field_descriptors( $block['innerBlocks'], $descriptors );
			}
		}
	}

	/**
	 * @param array<int, array{key: string, label: string, inputType: string}> $fields  Form fields.
	 * @param array<int, mixed>                                                $actions Action envelopes.
	 * @return array<int, array<int, array{key: string, label: string, inputType: string}>>
	 */
	private function action_scopes( array $fields, array $actions ): array {
		if ( array() === $actions ) {
			return array();
		}
		if ( is_callable( $this->action_definitions ) ) {
			$resolved                 = ( $this->action_definitions )();
			$this->action_definitions = is_array( $resolved ) ? $resolved : array();
		}
		$defs        = is_array( $this->action_definitions ) ? $this->action_definitions : array();
		$scopes      = array();
		$descriptors = $fields;
		foreach ( $actions as $position => $action ) {
			$scopes[ $position ] = $descriptors;
			if ( ! is_array( $action ) ) {
				continue;
			}
			$type     = is_string( $action['type'] ?? null ) ? $action['type'] : '';
			$def      = is_array( $defs[ $type ] ?? null ) ? $defs[ $type ] : array();
			$settings = array_replace( is_array( $def['defaults'] ?? null ) ? $def['defaults'] : array(), is_array( $action['settings'] ?? null ) ? $action['settings'] : array() );
			foreach ( is_array( $def['outputs'] ?? null ) ? $def['outputs'] : array() as $output ) {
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
}
