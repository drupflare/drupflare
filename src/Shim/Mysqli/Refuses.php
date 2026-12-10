<?php

declare(strict_types=1);

namespace Drupal\drupflare\Shim\Mysqli;

/**
 * The refusal every member the bridge does not serve throws, named by the member.
 *
 * A method that is in the API but not served throws here rather than returning a value that looks
 * like an answer. The message names the member, so a log line is enough to see what was asked.
 */
trait Refuses
{
	private static function refuse(string $member): never
	{
		throw new SqlException("$member is not served by the Durable Object bridge", 1235, '42000');
	}
}
