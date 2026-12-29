<?php
/**
 * Form Page block server render.
 *
 * @var array<string, mixed> $attributes Block attributes.
 * @var string               $content    InnerBlocks content (already rendered).
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

$pwforms_page_index = (int) ( $attributes['pageIndex'] ?? 0 );
$pwforms_raw_key    = (string) ( $attributes['pageKey'] ?? '' );
$pwforms_page_key   = '' !== $pwforms_raw_key ? sanitize_key( $pwforms_raw_key ) : 'page-' . $pwforms_page_index;
?>
<div class="pwforms-page" data-page-index="<?php echo esc_attr( (string) $pwforms_page_index ); ?>" data-page-key="<?php echo esc_attr( $pwforms_page_key ); ?>">
	<div class="pwforms-page__content">
		<?php echo (string) $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Inner block HTML is escaped per block renderer. ?>
	</div>
</div>
