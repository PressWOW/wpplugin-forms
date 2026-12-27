<?php
/**
 * Branching service unit tests (pure PHP — linear navigation + seam).
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Branching_Service;

final class BranchingServiceUnitTest extends TestCase {

	/**
	 * Build a minimal page descriptor.
	 *
	 * @param int    $index Page index.
	 * @param string $key   Page key.
	 * @param array  $rules Branching rules.
	 * @return array<string, mixed>
	 */
	private function page( int $index, string $key = '', array $rules = array() ): array {
		return array(
			'index'           => $index,
			'page_key'        => '' !== $key ? $key : 'page-' . $index,
			'branching_rules' => $rules,
			'field_keys'      => array(),
		);
	}

	public function test_middle_page_advances_to_next_index(): void {
		$pages   = array( $this->page( 0 ), $this->page( 1 ), $this->page( 2 ) );
		$service = new Branching_Service();

		$this->assertSame( 1, $service->evaluate_next_page( $pages[0], $pages, array() ) );
		$this->assertSame( 2, $service->evaluate_next_page( $pages[1], $pages, array() ) );
	}

	public function test_last_page_returns_end(): void {
		$pages   = array( $this->page( 0 ), $this->page( 1 ) );
		$service = new Branching_Service();

		$this->assertSame( Branching_Service::TARGET_END, $service->evaluate_next_page( $pages[1], $pages, array() ) );
	}

	public function test_single_page_returns_end(): void {
		$pages   = array( $this->page( 0 ) );
		$service = new Branching_Service();

		$this->assertSame( Branching_Service::TARGET_END, $service->evaluate_next_page( $pages[0], $pages, array() ) );
	}

	public function test_empty_rules_fall_through_to_linear(): void {
		// branchingRules present but inert this round — linear fallback still wins.
		$pages   = array( $this->page( 0, 'a', array() ), $this->page( 1, 'b' ) );
		$service = new Branching_Service();

		$this->assertSame( 1, $service->evaluate_next_page( $pages[0], $pages, array( 'x' => 'y' ) ) );
	}

	public function test_stored_rules_are_inert_and_navigation_stays_linear(): void {
		$rules = array(
			array(
				'source_field' => 'plan',
				'operator'     => '==',
				'value'        => 'skip',
				'target_page'  => Branching_Service::TARGET_END,
			),
		);
		$pages   = array( $this->page( 0, 'a', $rules ), $this->page( 1, 'b' ) );
		$service = new Branching_Service();

		$this->assertSame( 1, $service->evaluate_next_page( $pages[0], $pages, array( 'plan' => 'skip' ) ) );
	}
}
