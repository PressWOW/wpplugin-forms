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
 *
 * Carries the server-normalized submission data only — never request-body
 * values that could redirect mail/webhooks (see the design spec, §7).
 */
final class Action_Context {

	/**
	 * Captured server-owned submission details.
	 */
	public readonly Submission_Details $details;

	/**
	 * Absolute monotonic deadline, or null when unbounded.
	 */
	private ?float $deadline = null;

	/**
	 * Monotonic clock used by remaining_time().
	 *
	 * @var Closure(): float|null
	 */
	private ?Closure $clock = null;

	/** Formula template runtime shared by every action using this context. */
	private Template_Resolver $template_resolver;

	/**
	 * Constructor.
	 *
	 * @param int                   $form_id       Form post ID.
	 * @param int                   $submission_id Stored submission post ID.
	 * @param array<string, mixed>  $payload       Normalized field key => value map.
	 * @param array<string, string> $labels        Field key => label map.
	 * @param string                $source_url    Submission source URL (display/Akismet).
	 * @param Submission_Details|null $details     Captured details; generated for legacy callers when omitted.
	 * @param Template_Resolver|null  $template_resolver Request-scoped formula template runtime.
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

	/**
	 * Return a context snapshot containing the current ordered field bag.
	 *
	 * @param Field_Bag $fields Current fields.
	 * @return self
	 */
	public function with_fields( Field_Bag $fields ): self {
		$context          = clone $this;
		$context->payload = $fields->payload();
		$context->labels  = $fields->labels();

		return $context;
	}

	/**
	 * Resolve placeholders against this context's field snapshot.
	 *
	 * @param string $template   Placeholder-bearing text.
	 * @param bool   $url_encode Whether to rawurlencode each resolved value.
	 * @return string
	 */
	public function resolve_placeholders( string $template, bool $url_encode = false ): string {
		return Placeholder_Resolver::resolve( $template, $this->payload, $this->labels, $url_encode, $this->details->variables() );
	}

	/**
	 * Resolve an explicitly formula-capable action template.
	 *
	 * @param string $template                  Authored template.
	 * @param bool   $encode_plain_placeholders Encode legacy placeholder values.
	 * @param bool   $encode_formula_segments   Encode evaluated formula values.
	 */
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
	 * @param string $template Authored template.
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
	 * @param float                 $deadline Absolute monotonic deadline in seconds.
	 * @param (callable(): float)|null $clock Optional deterministic monotonic clock.
	 * @return self
	 */
	public function with_deadline( float $deadline, ?callable $clock = null ): self {
		$context           = clone $this;
		$context->deadline = $deadline;
		$context->clock    = null === $clock ? null : Closure::fromCallable( $clock );

		return $context;
	}

	/**
	 * Return the non-negative seconds remaining before the deadline.
	 *
	 * A context without a deadline is safely treated as unbounded.
	 *
	 * @return float
	 */
	public function remaining_time(): float {
		if ( null === $this->deadline ) {
			return PHP_FLOAT_MAX;
		}

		$now = null === $this->clock ? hrtime( true ) / 1_000_000_000 : ( $this->clock )();

		return max( 0.0, $this->deadline - $now );
	}
}
