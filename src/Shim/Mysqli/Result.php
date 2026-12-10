<?php

declare(strict_types=1);

namespace Drupal\drupflare\Shim\Mysqli;

use ArrayIterator;
use Iterator;
use IteratorAggregate;
use stdClass;

/**
 * A buffered result set, the `mysqli_result` the bridge's rows become.
 *
 * Every row is read at once, so `num_rows` is exact and `data_seek()` is a pointer move. Cells
 * keep the mysqlnd split. A plain `query()` answers strings (and NULL); a prepared statement answers
 * the PHP type its MySQL field type names, which is the binary protocol's behaviour.
 */
class Result implements IteratorAggregate
{
	use Refuses;

	public const ASSOC = 1;

	public const NUM = 2;

	public const BOTH = 3;

	/** the MySQL field types that come back as PHP integers */
	private const INTEGER_TYPES = [1, 2, 3, 8, 9, 13];

	/** the MySQL field types that come back as PHP floats */
	private const FLOAT_TYPES = [4, 5];

	public int $current_field = 0;

	public int $field_count = 0;

	public ?array $lengths = null;

	public int|string $num_rows = 0;

	public int $type = 0;

	/** @var list<string> */
	private array $columns = [];

	/** @var list<list<mixed>> */
	private array $rows = [];

	private int $pos = 0;

	public function __construct(Connection $mysql, int $result_mode = 0) {}

	/**
	 * Fills the set from a bridge reply. Internal: the connection calls it, not user code.
	 *
	 * @param list<string> $columns
	 * @param list<list<mixed>> $rows
	 * @param list<string>|null $types the MySQL field type of each column, as the bridge names it
	 * @param bool $prepared whether the cells take the PHP types their field types name
	 *
	 * @internal
	 */
	public function fill(array $columns, array $rows, ?array $types, bool $prepared): void
	{
		$this->columns = $columns;
		$this->field_count = count($columns);
		$this->rows = [];
		foreach ($rows as $row) {
			$cells = [];
			foreach ($row as $i => $cell) {
				$type = (string) ($types[$i] ?? '');
				$cells[] = self::cellOf($cell, $type, $prepared);
			}
			$this->rows[] = $cells;
		}
		$this->num_rows = count($this->rows);
		$this->pos = 0;
	}

	/**
	 * The next row as a list, or NULL at the end. Internal: the statement's fetch() reads it.
	 *
	 * @return list<mixed>|null
	 *
	 * @internal
	 */
	public function nextRow(): ?array
	{
		if ($this->pos >= count($this->rows)) {
			return null;
		}
		return $this->rows[$this->pos++];
	}

	/** @return array<string, mixed>|null */
	public function fetch_assoc(): ?array
	{
		$row = $this->nextRow();
		return $row === null ? null : $this->named($row);
	}

	/** @return list<mixed>|null */
	public function fetch_row(): ?array
	{
		return $this->nextRow();
	}

	/** @return array<int|string, mixed>|null */
	public function fetch_array(int $mode = self::BOTH): ?array
	{
		$row = $this->nextRow();
		if ($row === null) {
			return null;
		}
		$out = [];
		foreach ($row as $i => $cell) {
			if ($mode & self::NUM) {
				$out[$i] = $cell;
			}
			if ($mode & self::ASSOC) {
				$out[$this->columns[$i] ?? $i] = $cell;
			}
		}
		return $out;
	}

	/** @return list<array<int|string, mixed>> */
	public function fetch_all(int $mode = self::NUM): array
	{
		$all = [];
		while (($row = $this->fetch_array($mode)) !== null) {
			$all[] = $row;
		}
		return $all;
	}

	public function fetch_object(string $class = 'stdClass', array $constructor_args = []): ?object
	{
		$row = $this->fetch_assoc();
		if ($row === null) {
			return null;
		}
		$object = $class === stdClass::class ? new stdClass() : new $class(...$constructor_args);
		foreach ($row as $name => $value) {
			$object->{$name} = $value;
		}
		return $object;
	}

	public function fetch_column(int $column = 0): mixed
	{
		$row = $this->nextRow();
		return $row === null ? null : $row[$column] ?? false;
	}

	public function data_seek(int $offset): bool
	{
		if ($offset < 0 || $offset >= count($this->rows)) {
			return false;
		}
		$this->pos = $offset;
		return true;
	}

	public function fetch_field(): never
	{
		self::refuse('mysqli_result::fetch_field()');
	}

	public function fetch_fields(): never
	{
		self::refuse('mysqli_result::fetch_fields()');
	}

	public function fetch_field_direct(int $index): never
	{
		self::refuse('mysqli_result::fetch_field_direct()');
	}

	public function field_seek(int $index): never
	{
		self::refuse('mysqli_result::field_seek()');
	}

	public function close(): void
	{
		$this->free_result();
	}

	public function free(): void
	{
		$this->free_result();
	}

	public function free_result(): void
	{
		$this->columns = [];
		$this->rows = [];
		$this->num_rows = 0;
		$this->field_count = 0;
		$this->pos = 0;
	}

	public function getIterator(): Iterator
	{
		return new ArrayIterator(
			array_map(fn(array $row): array => $this->named($row), $this->rows),
		);
	}

	/**
	 * @param list<mixed> $row
	 *
	 * @return array<string, mixed>
	 */
	private function named(array $row): array
	{
		$out = [];
		foreach ($this->columns as $i => $name) {
			$out[$name] = $row[$i] ?? null;
		}
		return $out;
	}

	/**
	 * A DECIMAL is text with its declared scale in both protocols; the bridge carries it as a REAL, so
	 * the scale is restored here (a value with more digits than a double holds is a known ceiling).
	 */
	private static function cellOf(mixed $cell, string $type, bool $prepared): mixed
	{
		if ($cell === null) {
			return null;
		}
		[$name, $scale] = explode(':', $type, 2) + [1 => null];
		if ($name === 'NEWDECIMAL' && $scale !== null) {
			return sprintf('%.' . (int) $scale . 'F', (float) $cell);
		}
		return $prepared ? self::asType($cell, $name) : (string) $cell;
	}

	private static function asType(mixed $cell, string $type): mixed
	{
		if ($cell === null) {
			return null;
		}
		$code = self::codeOf($type);
		if (in_array($code, self::INTEGER_TYPES, true)) {
			return (int) $cell;
		}
		if (in_array($code, self::FLOAT_TYPES, true)) {
			return (float) $cell;
		}
		return (string) $cell;
	}

	/** the numeric MYSQLI_TYPE_ code of a type name, or -1 for a name it does not know */
	private static function codeOf(string $name): int
	{
		return match ($name) {
			'DECIMAL' => 0,
			'TINY' => 1,
			'SHORT' => 2,
			'LONG' => 3,
			'FLOAT' => 4,
			'DOUBLE' => 5,
			'NULL' => 6,
			'TIMESTAMP' => 7,
			'LONGLONG' => 8,
			'INT24' => 9,
			'DATE' => 10,
			'TIME' => 11,
			'DATETIME' => 12,
			'YEAR' => 13,
			'NEWDATE' => 14,
			'BIT' => 16,
			'JSON' => 245,
			'NEWDECIMAL' => 246,
			'ENUM' => 247,
			'SET' => 248,
			'BLOB' => 252,
			'VAR_STRING' => 253,
			'STRING' => 254,
			default => -1,
		};
	}
}
