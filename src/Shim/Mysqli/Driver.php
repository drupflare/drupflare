<?php

declare(strict_types=1);

namespace Drupal\drupflare\Shim\Mysqli;

/**
 * The process-wide mysqli driver: the report mode every connection reads.
 *
 * mysqli_report() and mysqli_driver::$report_mode both write this one object, as they share one
 * setting in ext/mysqli.
 */
final class Driver
{
	public const REPORT_ERROR = 1;

	public const REPORT_STRICT = 2;

	public string $client_info = 'drupflare-bridge';

	public int $client_version = 0;

	public int $driver_version = 0;

	/** mysqli's default since PHP 8.1: errors reported, and raised as exceptions */
	public int $report_mode = self::REPORT_ERROR | self::REPORT_STRICT;

	private static ?self $shared = null;

	public static function shared(): self
	{
		return self::$shared ??= new self();
	}
}
