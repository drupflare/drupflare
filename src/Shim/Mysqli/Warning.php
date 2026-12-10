<?php

declare(strict_types=1);

namespace Drupal\drupflare\Shim\Mysqli;

/**
 * A server warning. Nothing creates one yet: get_warnings() refuses, so this class exists for the
 * name and for `instanceof` checks, and it cannot be constructed.
 */
final class Warning
{
	public string $message = '';

	public string $sqlstate = '00000';

	public int $errno = 0;

	private function __construct() {}

	public function next(): bool
	{
		return false;
	}
}
