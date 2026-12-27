<?php
/**
 * Branching service.
 *
 * Decides which page the visitor sees next. This round implements LINEAR
 * navigation only (next sequential page, or end on the last page). The
 * `branchingRules` page attribute is parsed into the page structure but is inert
 * (decision #4); the rule branch below is the seam for future conditional logic
 * via Condition_Evaluator. Mirrors questionnaire's Branching_Service.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Services\Visibility\Visibility_Result;

/**
 * Evaluates page navigation for multi-page forms.
 */
final class Branching_Service {

	/**
	 * Special target value indicating the form should complete.
	 */
	public const TARGET_END = '_end';

	/**
	 * Determine the next page after the current one.
	 *
	 * Linear fallback: the next sequential page index, or TARGET_END when there
	 * is no following page. Stored branching rules remain a compatibility seam
	 * and are intentionally ignored until the feature has a complete contract.
	 *
	 * @param array<string, mixed>             $current_page Current page descriptor (parse_pages()).
	 * @param array<int, array<string, mixed>> $all_pages    All pages in document order.
	 * @param array<string, mixed>             $values       Accumulated values keyed by field key.
	 * @param array<int, int>|Visibility_Result|null $visibility Visible page indexes or evaluated visibility.
	 * @return int|string Next page index, or self::TARGET_END.
	 */
	public function evaluate_next_page(
		array $current_page,
		array $all_pages,
		array $values,
		array|Visibility_Result|null $visibility = null
	): int|string {
		unset( $values );

		$current = (int) ( $current_page['index'] ?? 0 );
		$visible = $visibility instanceof Visibility_Result
			? array_fill_keys( $visibility->visible_page_indexes(), true )
			: ( is_array( $visibility ) ? array_fill_keys( array_map( 'intval', $visibility ), true ) : null );

		foreach ( $all_pages as $page ) {
			$index = (int) ( $page['index'] ?? 0 );
			if ( $index > $current && ( null === $visible || isset( $visible[ $index ] ) ) ) {
				return $index;
			}
		}

		return self::TARGET_END;
	}
}
