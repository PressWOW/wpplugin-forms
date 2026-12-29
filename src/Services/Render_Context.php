<?php
/**
 * Scoped render state for one Form_Renderer execution.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Carries immutable scoped state for a single form or page render pass.
 *
 * @internal
 */
final readonly class Render_Context {

	/**
	 * @param string                              $error_id_prefix        Unique HTML ID prefix for this form instance.
	 * @param array<string, array<string, mixed>> $fields                 Resolved field schema keyed by field key.
	 * @param array<int, array<string, mixed>>    $visibility_descriptors Ordered condition descriptors.
	 * @param int                                 $page_count             Number of authored pages in this render.
	 * @param int|null                            $page_position          Document-order page position currently being rendered.
	 * @param string|null                         $nested_label_position  Active label position while rendering a nested Core block.
	 */
	public function __construct(
		public string $error_id_prefix,
		public array $fields = array(),
		public array $visibility_descriptors = array(),
		public int $page_count = 1,
		public ?int $page_position = null,
		public ?string $nested_label_position = null,
	) {}

	public function with_page_position( ?int $page_position ): self {
		return new self( $this->error_id_prefix, $this->fields, $this->visibility_descriptors, $this->page_count, $page_position, $this->nested_label_position );
	}

	public function with_nested_label_position( ?string $nested_label_position ): self {
		return new self( $this->error_id_prefix, $this->fields, $this->visibility_descriptors, $this->page_count, $this->page_position, $nested_label_position );
	}
}
