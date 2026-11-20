<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Qonnect\Kobo\Support\Logger;

/**
 * Keeps log entries in memory for assertions.
 */
final class RecordingLogger implements Logger {

	/** @var array<int, array{level: string, context: string, message: string, formId: int|null}> */
	public array $entries = [];

	public function log( string $level, string $context, string $message, ?int $formId = null ): void {
		$this->entries[] = [
			'level'   => $level,
			'context' => $context,
			'message' => $message,
			'formId'  => $formId,
		];
	}

	public function text(): string {
		return implode( "\n", array_column( $this->entries, 'message' ) );
	}
}
