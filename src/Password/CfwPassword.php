<?php

declare(strict_types=1);

namespace Drupal\drupflare\Password;

use Drupal\Core\Password\PasswordInterface;
use Drupal\drupflare\Degradation;

/**
 * Password hashing computed on the host rather than in PHP.
 *
 * Bcrypt is always computed there when it can be, in the same `$2y$` form and at core's cost, so
 * nothing stored changes. Argon2id is opt-in and changes what a new password is stored as.
 *
 * WHY THIS IS A SERVICE AND NOT A SHIM. `password_hash()` is a built-in and is always declared, so
 * the conditional-declaration pattern the other capability shims use cannot bind here. Drupal's
 * `password` service is the supported seam, and swapping it from our own module is ordinary Drupal
 * rather than a core patch.
 *
 * WHY THE HOST AND NOT THE INTERPRETER. ext-argon2 is not in the build, and compiling it in would
 * put a 19 MiB arena inside PHP's linear memory where `memory.grow` has no inverse -- the first
 * hash would raise that object's floor for the rest of its life. A host-side arena is
 * garbage-collected. Measured on a deployed throwaway: 19 MiB of transient JS allocation coexists
 * with a 117 MiB wasm heap, ten times consecutively.
 *
 * DELEGATES RATHER THAN REPLACES. A site that has been running has bcrypt hashes in `users_field_
 * data`, and every one of them must keep working. `check()` reads the hash's own prefix and hands
 * anything that is not argon2id back to core. Turning it on changes what new and changed passwords
 * are stored as; an existing bcrypt hash is not rewritten at login.
 *
 * @see \Drupal\drupflare\Degradation
 */
final class CfwPassword implements PasswordInterface
{
	/**
	 * The prefix PHP's own argon2id encoding uses.
	 *
	 * Matched rather than assumed: a hash written here has to verify on an ordinary PHP with
	 * ext-argon2, so that a site leaving this platform does not leave every password behind.
	 */
	public const ARGON2ID_PREFIX = '$argon2id$';

	public function __construct(
		private readonly PasswordInterface $fallback,
		private readonly bool $enabled,
		private readonly ?string $algorithm = null,
		private readonly array $options = [],
	) {}

	/**
	 * Whether the host can stand in for PHP on this password.
	 *
	 * Core's own limits are kept by leaving anything outside them to core: a password over its
	 * maximum, one with a NUL byte, and one that is not UTF-8, which the host cannot take as bytes.
	 */
	private function hostBcrypt($password): bool
	{
		return function_exists('cfw_bcrypt_verify') &&
			is_string($password) &&
			strlen($password) <= 512 &&
			!str_contains($password, "\0") &&
			preg_match('//u', $password) === 1;
	}

	/**
	 * A bcrypt hash at the cost core is configured with, or null to leave it to core.
	 */
	private function bcryptHash($password): ?string
	{
		if (
			!in_array($this->algorithm, [null, PASSWORD_BCRYPT], true) ||
			!$this->hostBcrypt($password)
		) {
			return null;
		}
		return cfw_bcrypt_hash($password, $this->options['cost'] ?? PASSWORD_BCRYPT_DEFAULT_COST);
	}

	/**
	 * Whether the host bridge is present at all.
	 *
	 * Separate from `$enabled`, which is the operator's choice. Both have to be true, and the two
	 * are distinguished so the status report can say which one is missing.
	 */
	public static function bridgeAvailable(): bool
	{
		return function_exists('cfw_argon2_available');
	}

	/**
	 * {@inheritdoc}
	 */
	public function hash(#[\SensitiveParameter] $password)
	{
		if (!$this->enabled || !self::bridgeAvailable()) {
			return $this->bcryptHash($password) ?? $this->fallback->hash($password);
		}

		$encoded = cfw_argon2_hash($password);
		if (!is_string($encoded) || $encoded === '') {
			// DECLARED rather than silent. A refused hash falling back to bcrypt is the correct
			// behaviour and is also exactly the kind of downgrade nobody notices.
			Degradation::record(
				'argon2id hashing',
				'the host refused the hash; this password was stored with the fallback algorithm',
			);
			return $this->fallback->hash($password);
		}
		return $encoded;
	}

	/**
	 * {@inheritdoc}
	 */
	public function check(#[\SensitiveParameter] $password, #[\SensitiveParameter] $hash)
	{
		if (!is_string($hash) || strncmp($hash, self::ARGON2ID_PREFIX, 10) !== 0) {
			if (
				is_string($hash) &&
				str_starts_with($hash, '$2y$') &&
				$this->hostBcrypt($password)
			) {
				$match = cfw_bcrypt_verify($password, $hash);
				if ($match !== null) {
					return $match;
				}
			}
			// Drupal's legacy $S$ form, or anything the host refused; core owns both
			return $this->fallback->check($password, $hash);
		}
		if (!self::bridgeAvailable()) {
			// an argon2id hash with no host to verify it. Refusing is the only safe answer -- the
			// alternative is treating an unverifiable hash as a match
			Degradation::record(
				'argon2id verification',
				'a stored argon2id hash cannot be verified because the host bridge is absent',
			);
			return false;
		}
		return cfw_argon2_verify($password, $hash) === true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function needsRehash(#[\SensitiveParameter] $hash)
	{
		// an existing bcrypt hash stays one: rewriting it at login costs that login a hash and a
		// user save, and core still decides when its own cost is out of date
		if (
			!$this->enabled ||
			!self::bridgeAvailable() ||
			!is_string($hash) ||
			strncmp($hash, self::ARGON2ID_PREFIX, 10) !== 0
		) {
			return $this->fallback->needsRehash($hash);
		}
		return cfw_argon2_needs_rehash($hash) === true;
	}
}
