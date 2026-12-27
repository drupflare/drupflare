<?php

declare(strict_types=1);

namespace Drupal\drupflare\PhpStorage;

use Drupal\Component\PhpStorage\FileStorage;
use Drupal\Core\Database\Database;
use Drupal\Core\Site\Settings;
use Twig\Environment;

/**
 * Compiled Twig that outlives the interpreter.
 *
 * The files land on a filesystem that is remounted on every boot, so a template the pack does not
 * carry was compiled again after each one. This keeps a copy in the site's database and writes the
 * file back when it is missing.
 *
 * A row is executed, so it is used only when its HMAC under the site's hash salt verifies, it was
 * written by the same build, and the template's source still hashes to what it was compiled from.
 */
class CfwTwigStorage extends FileStorage
{
	/**
	 * Named as a cache bin, so a dump carries no rows and a replica keeps its own.
	 */
	public const TABLE = 'cache_cfw_twig';

	/**
	 * The HMAC key, which the factory sets to the hash salt.
	 */
	private readonly string $secret;

	/**
	 * {@inheritdoc}
	 */
	public function __construct(array $configuration)
	{
		parent::__construct($configuration);
		$this->secret = (string) $configuration['secret'];
	}

	/**
	 * {@inheritdoc}
	 */
	public function load($name)
	{
		if (!is_file($this->getFullPath($name))) {
			$code = $this->stored($name);
			if ($code !== null) {
				parent::save($name, $code);
			}
		}
		return parent::load($name);
	}

	/**
	 * {@inheritdoc}
	 */
	public function save($name, $code)
	{
		$saved = parent::save($name, $code);
		$this->store($name, $code);
		return $saved;
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete($name)
	{
		$this->forget($name);
		return parent::delete($name);
	}

	/**
	 * {@inheritdoc}
	 */
	public function deleteAll()
	{
		$this->forget(null);
		return parent::deleteAll();
	}

	/**
	 * The stored code for a key, or null when no row can be trusted.
	 */
	private function stored(string $name): ?string
	{
		try {
			$row = Database::getConnection()
				->query(
					'SELECT build, source, mac, code FROM {' . self::TABLE . '} WHERE name = :name',
					[':name' => $name],
				)
				->fetchObject();
			if (!$row || $row->build !== $this->build()) {
				return null;
			}
			$code = (string) $row->code;
			$mac = $this->mac($name, (string) $row->source, $code);
			if (!hash_equals($mac, (string) $row->mac)) {
				return null;
			}
			return $this->sourceHash($code) === $row->source ? $code : null;
		} catch (\Exception) {
			// no table yet, or a template that no longer exists; compiling is the answer to both
			return null;
		}
	}

	/**
	 * Keeps one compiled template. A failure costs a later recompile and nothing else.
	 */
	private function store(string $name, string $code): void
	{
		try {
			$source = $this->sourceHash($code);
			if ($source === null) {
				return;
			}
			$fields = [
				'name' => $name,
				'build' => $this->build(),
				'source' => $source,
				'mac' => $this->mac($name, $source, $code),
				'code' => $code,
			];
			$db = Database::getConnection();
			$upsert = static fn() => $db
				->upsert(self::TABLE)
				->key('name')
				->fields(array_keys($fields))
				->values($fields)
				->execute();
			try {
				$upsert();
			} catch (\Exception) {
				$db->schema()->createTable(self::TABLE, self::schema());
				$upsert();
			}
		} catch (\Exception) {
			// a read-only or full database still renders
		}
	}

	/**
	 * Drops one row, or every row.
	 */
	private function forget(?string $name): void
	{
		try {
			$delete = Database::getConnection()->delete(self::TABLE);
			if ($name !== null) {
				$delete->condition('name', $name);
			}
			$delete->execute();
		} catch (\Exception) {
			// no table means no rows
		}
	}

	/**
	 * The hash of the template source a compiled file was built from, or null without one.
	 */
	private function sourceHash(string $code): ?string
	{
		$pattern = '/(?:new Source|Source::createWithLazyPath)\("", "((?:[^"\\\\]|\\\\.)*)"/';
		if (preg_match($pattern, $code, $match) !== 1) {
			return null;
		}
		$loader = \Drupal::service('twig')->getLoader();
		return hash('xxh128', $loader->getSourceContext(stripcslashes($match[1]))->getCode());
	}

	/**
	 * What compiled the code; a row from any other build is ignored.
	 */
	private function build(): string
	{
		return hash(
			'xxh128',
			implode('|', [
				\Drupal::VERSION,
				Environment::VERSION,
				PHP_VERSION_ID,
				Settings::get('deployment_identifier', ''),
				Settings::get('drupflare')['twig_build'] ?? '',
			]),
		);
	}

	/**
	 * Binds the code to its key, its build and its source.
	 */
	private function mac(string $name, string $source, string $code): string
	{
		$data = implode("\0", [$this->build(), $name, $source, $code]);
		return hash_hmac('sha256', $data, $this->secret);
	}

	/**
	 * The table, created on the first compile rather than by an install hook.
	 *
	 * @return array<string, mixed>
	 *   A Drupal schema definition.
	 */
	private static function schema(): array
	{
		$ascii = ['type' => 'varchar_ascii', 'length' => 64, 'not null' => true];
		return [
			'fields' => [
				'name' => ['type' => 'varchar', 'length' => 255, 'not null' => true],
				'build' => $ascii,
				'source' => $ascii,
				'mac' => $ascii,
				'code' => ['type' => 'blob', 'size' => 'big', 'not null' => true],
			],
			'primary key' => ['name'],
		];
	}
}
