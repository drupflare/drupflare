<?php

declare(strict_types=1);

namespace Drupal\drupflare\Shim\Mysqli;

use RuntimeException;

/**
 * The error mysqli raises under MYSQLI_REPORT_STRICT, carrying the SQLSTATE of the failure.
 *
 * It is also what a refused member throws, so a caller that catches mysqli errors catches a
 * refusal too and reads the method's name in the message.
 */
class SqlException extends RuntimeException
{
	protected string $sqlstate = '00000';

	public function __construct(string $message = '', int $code = 0, string $sqlstate = '00000')
	{
		parent::__construct($message, $code);
		$this->sqlstate = $sqlstate;
	}

	public function getSqlState(): string
	{
		return $this->sqlstate;
	}
}
