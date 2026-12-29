<?php
/** Provider-specific setup boundary for multilingual integration scenarios. */

declare( strict_types=1 );

interface PWForms_Provider_Behavior_Adapter {
	public function provider_id(): string;
	public function begin_request(): void;
	public function end_request(): void;
	public function configure(): void;
	public function assert_isolated(): void;
	public function assign_language( int $post_id, string $language ): void;
	public function create_translation( int $source_id, string $language ): int;
	public function with_language( string $language, callable $callback ): mixed;
}
