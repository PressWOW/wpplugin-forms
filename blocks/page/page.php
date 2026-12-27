<?php
/**
 * Form Page block server render.
 *
 * Renders one step of a multi-page form. In Phase 1 the page renders VISIBLE
 * (no `display:none`): the submission flow stays single-shot and every page is
 * shown, so a single-page form renders and submits exactly as before. The
 * hide/reveal multi-step controller arrives in Phase 2, which will toggle
 * visibility via the `data-page-*` attributes emitted here.
 *
 * @var array<string, mixed> $attributes Block attributes.
 * @var string               $content    InnerBlocks content (already rendered).
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

$pwforms_attributes = $attributes;
$pwforms_content    = (string) $content;

$pwforms_page_index = isset( $pwforms_attributes['pageIndex'] ) ? (int) $pwforms_attributes['pageIndex'] : 0;
$pwforms_page_key   = isset( $pwforms_attributes['pageKey'] ) && '' !== (string) $pwforms_attributes['pageKey']
	? sanitize_key( (string) $pwforms_attributes['pageKey'] )
	: 'page-' . $pwforms_page_index;
$pwforms_rules      = is_array( $pwforms_attributes['branchingRules'] ?? null ) ? $pwforms_attributes['branchingRules'] : array();
$pwforms_rules_json = wp_json_encode( $pwforms_rules, JSON_HEX_TAG );
if ( false === $pwforms_rules_json ) {
	$pwforms_rules_json = '[]';
}
?>
<div
	class="pwforms-page"
	data-page-index="<?php echo esc_attr( (string) $pwforms_page_index ); ?>"
	data-page-key="<?php echo esc_attr( $pwforms_page_key ); ?>"
	data-branching-rules="<?php echo esc_attr( $pwforms_rules_json ); ?>"
>
	<div class="pwforms-page__content">
		<?php echo $pwforms_content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Inner block HTML is escaped per block renderer. ?>
	</div>
</div>
