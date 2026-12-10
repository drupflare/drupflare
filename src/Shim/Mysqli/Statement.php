<?php

declare(strict_types=1);

namespace Drupal\drupflare\Shim\Mysqli;

use ValueError;

/**
 * The `mysqli_stmt` class: a prepared statement sent to the bridge with its `?` values bound.
 *
 * The statement text is kept and sent at execute(), each time with its values, so a value is a
 * literal the translator reads and never part of the SQL text. `prepare()` counts the placeholders
 * and does not ask the server to parse the text, so a syntax error shows at execute() rather than
 * at prepare(). A prepared SELECT answers native PHP types (see {@see Result}).
 */
class Statement
{
	use Refuses;

	public int|string $affected_rows = 0;

	public int|string $insert_id = 0;

	public int|string $num_rows = 0;

	public int $param_count = 0;

	public int $field_count = 0;

	public int $errno = 0;

	public string $error = '';

	public array $error_list = [];

	public string $sqlstate = '00000';

	public int $id = 0;

	private string $query = '';

	private ?Result $result = null;

	/** @var list<mixed> the bound variables, by reference, in placeholder order */
	private array $bound = [];

	private string $types = '';

	/** @var list<mixed> the variables bind_result() writes each fetched cell into */
	private array $resultVars = [];

	public function __construct(private Connection $mysql, ?string $query = null)
	{
		if ($query !== null) {
			$this->prepare($query);
		}
	}

	public function prepare(string $query): bool
	{
		$this->query = $query;
		$this->param_count = self::markCount($query);
		$this->result = null;
		return true;
	}

	/** @param list<mixed>|null $params */
	public function execute(?array $params = null): bool
	{
		$values = $params !== null ? self::asStrings($params) : $this->boundValues();
		if (count($values) !== $this->param_count) {
			throw new ValueError(
				"Number of variables doesn't match number of parameters in prepared statement",
			);
		}
		$reply = $this->mysql->dispatch($this->query, $values);
		if ($reply === null) {
			$this->copyError();
			return false;
		}
		$this->result = Connection::settle(
			$reply,
			true,
			$this->mysql,
			$this->affected_rows,
			$this->insert_id,
		);
		$this->num_rows = $this->result?->num_rows ?? 0;
		$this->field_count = $this->result?->field_count ?? 0;
		return true;
	}

	public function bind_param(string $types, mixed &...$vars): bool
	{
		if (strlen($types) !== count($vars)) {
			throw new ValueError(
				"Number of variables doesn't match number of parameters in prepared statement",
			);
		}
		for ($i = 0; $i < strlen($types); $i++) {
			if (!str_contains('idsb', $types[$i])) {
				throw new ValueError("Undefined bind type '{$types[$i]}'");
			}
		}
		$this->types = $types;
		$this->bound = $vars;
		return true;
	}

	public function bind_result(mixed &...$vars): bool
	{
		$this->resultVars = $vars;
		return true;
	}

	public function fetch(): ?bool
	{
		if ($this->result === null) {
			return false;
		}
		$row = $this->result->nextRow();
		if ($row === null) {
			return null;
		}
		foreach ($row as $i => $cell) {
			if (array_key_exists($i, $this->resultVars)) {
				$this->resultVars[$i] = $cell;
			}
		}
		return true;
	}

	public function get_result(): Result|false
	{
		return $this->result ?? false;
	}

	public function store_result(): bool
	{
		return $this->result !== null;
	}

	public function free_result(): void
	{
		$this->result = null;
	}

	public function reset(): bool
	{
		$this->result = null;
		return true;
	}

	public function close(): true
	{
		$this->result = null;
		return true;
	}

	public function data_seek(int $offset): void
	{
		$this->result?->data_seek($offset);
	}

	public function num_rows(): int|string
	{
		return $this->result?->num_rows ?? 0;
	}

	public function attr_get(int $attribute): int
	{
		return self::refuse('mysqli_stmt::attr_get()');
	}

	public function attr_set(int $attribute, int $value): bool
	{
		return self::refuse('mysqli_stmt::attr_set()');
	}

	public function get_warnings(): Warning|false
	{
		return self::refuse('mysqli_stmt::get_warnings()');
	}

	public function result_metadata(): Result|false
	{
		return self::refuse('mysqli_stmt::result_metadata()');
	}

	public function more_results(): bool
	{
		return self::refuse('mysqli_stmt::more_results()');
	}

	public function next_result(): bool
	{
		return self::refuse('mysqli_stmt::next_result()');
	}

	public function send_long_data(int $param_num, string $data): bool
	{
		return self::refuse('mysqli_stmt::send_long_data()');
	}

	/** the values bind_param() holds, converted to the types it named */
	private function boundValues(): array
	{
		$out = [];
		foreach ($this->bound as $i => $var) {
			$type = $this->types[$i];
			if ($var === null) {
				$out[] = null;
				continue;
			}
			if ($type === 'i') {
				$out[] = (int) $var;
			} elseif ($type === 'd') {
				$out[] = (float) $var;
			} else {
				$text = (string) $var;
				if (preg_match('//u', $text) !== 1) {
					throw new ValueError('Invalid utf8mb4 character string in a bound value');
				}
				$out[] = $text;
			}
		}
		return $out;
	}

	/**
	 * @param list<mixed> $params
	 *
	 * @return list<string|null>
	 */
	private static function asStrings(array $params): array
	{
		return array_map(
			static fn(mixed $v): ?string => $v === null ? null : (string) $v,
			array_values($params),
		);
	}

	private function copyError(): void
	{
		$this->errno = $this->mysql->errno;
		$this->error = $this->mysql->error;
		$this->sqlstate = $this->mysql->sqlstate;
		$this->error_list = $this->mysql->error_list;
	}

	/** counts the `?` placeholders that are outside a string, a quoted identifier and a comment */
	private static function markCount(string $sql): int
	{
		$n = strlen($sql);
		$marks = 0;
		for ($i = 0; $i < $n; $i++) {
			$c = $sql[$i];
			if ($c === "'" || $c === '"' || $c === '`') {
				$i = self::endOfQuoted($sql, $i);
			} elseif (
				$c === '#' ||
				($c === '-' && ($sql[$i + 1] ?? '') === '-' && self::isSpace($sql[$i + 2] ?? ''))
			) {
				$end = strpos($sql, "\n", $i);
				$i = $end === false ? $n : $end;
			} elseif ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
				$end = strpos($sql, '*/', $i + 2);
				$i = $end === false ? $n : $end + 1;
			} elseif ($c === '?') {
				$marks++;
			}
		}
		return $marks;
	}

	/** the index of the closing quote of the string or identifier that opens at $at */
	private static function endOfQuoted(string $sql, int $at): int
	{
		$quote = $sql[$at];
		$n = strlen($sql);
		for ($i = $at + 1; $i < $n; $i++) {
			if ($quote !== '`' && $sql[$i] === '\\') {
				$i++;
				continue;
			}
			if ($sql[$i] === $quote) {
				if (($sql[$i + 1] ?? '') === $quote) {
					$i++;
					continue;
				}
				return $i;
			}
		}
		return $n;
	}

	private static function isSpace(string $c): bool
	{
		return $c === '' || ctype_space($c) || ord($c) < 32;
	}
}
