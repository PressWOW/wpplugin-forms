<?php
/**
 * Submission action context DTO.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use Closure;
use PressWOW\Forms\Services\Formulas\Template_Resolver;
use PressWOW\Forms\Services\Formulas\Template_Result;
use PressWOW\Forms\Services\Placeholder_Resolver;
use PressWOW\Forms\Services\Submission_Details;

/**
 * Immutable context passed to every action run.
 */
final class Action_Context {

	public readonly Submission_Details $details;

	private ?float $deadline = null;

	/** @var Closure(): float|null */
	private ?Closure $clock = null;

	private Template_Resolver $template_resolver;

	/**
	 * @param array<string, mixed>  $payload Normalized field key => value map.
	 * @param array<string, string> $labels  Field key => label map.
	 */
	public function __construct(
		public int $form_id,
		public int $submission_id,
		public array $payload,
		public array $labels,
		public string $source_url,
		?Submission_Details $details = null,
		?Template_Resolver $template_resolver = null
	) {
		$this->details           = $details ?? new Submission_Details( $source_url, current_time( 'mysql' ) );
		$this->template_resolver = $template_resolver ?? new Template_Resolver();
	}

	/** Return a context snapshot containing the current ordered field bag. */
	public function with_fields( Field_Bag $fields ): self {
		$context          = clone $this;
		$context->payload = $fields->payload();
		$context->labels  = $fields->labels();
		return $context;
	}

	/** Resolve placeholders against this context's field snapshot. */
	public function resolve_placeholders( string $template, bool $url_encode = false ): string {
		return Placeholder_Resolver::resolve( $template, $this->payload, $this->labels, $url_encode, $this->details->variables() );
	}

	/** Resolve an explicitly formula-capable action template. */
	public function resolve_template(
		string $template,
		bool $encode_plain_placeholders = false,
		bool $encode_formula_segments = false
	): Template_Result {
		return $this->template_resolver->resolve(
			$template,
			$this->payload,
			$this->labels,
			$encode_plain_placeholders,
			$encode_formula_segments,
			false,
			true,
			$this->details->variables()
		);
	}

	/**
	 * Locate legacy placeholder dependencies with the shared template scanner.
	 *
	 * @return array<int, int> Byte offsets in source order.
	 */
	public function inspect_plain_dependency_offsets( string $template ): array {
		return $this->template_resolver->inspect_plain_dependency_offsets(
			$template,
			$this->payload,
			$this->labels,
			$this->details->variables()
		);
	}

	/**
	 * Return a context snapshot with an absolute monotonic deadline.
	 *
	 * @param (callable(): float)|null $clock Optional deterministic monotonic clock.
	 */
	public function with_deadline( float $deadline, ?callable $clock = null ): self {
		$context           = clone $this;
		$context->deadline = $deadline;
		$context->clock    = null === $clock ? null : Closure::fromCallable( $clock );
		return $context;
	}

	/** Return the non-negative seconds remaining before the deadline. */
	public function remaining_time(): float {
		if ( null === $this->deadline ) {
			return PHP_FLOAT_MAX;
		}
		$now = null === $this->clock ? hrtime( true ) / 1_000_000_000 : ( $this->clock )();
		return max( 0.0, $this->deadline - $now );
	}
}
