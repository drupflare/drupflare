<?php

/**
 * A Joomla database statement over the host's MySQL bridge.
 *
 * Modelled on Joomla\Database\Mysqli\MysqliStatement (GPL-2.0-or-later). The bridge takes SQL
 * text, so bound values are rendered into the statement as MySQL literals before it is sent.
 */

namespace Joomla\Database\Cfw;

use Joomla\Database\Exception\ExecutionFailureException;
use Joomla\Database\FetchMode;
use Joomla\Database\FetchOrientation;
use Joomla\Database\ParameterType;
use Joomla\Database\StatementInterface;

class CfwStatement implements StatementInterface
{
	private const ESCAPES = [
		"\0" => '\\0',
		"\n" => '\\n',
		"\r" => '\\r',
		'\\' => '\\\\',
		"'" => "\\'",
		'"' => '\\"',
		"\x1a" => '\\Z',
	];

	/** @var array<int|string, mixed> */
	protected array $bound = [];

	/** @var array<int|string, string> */
	protected array $types = [];

	/** @var list<string>|false|null */
	protected array|false|null $columnNames = null;

	/** @var list<list<mixed>> */
	protected array $rows = [];

	protected int $position = 0;

	protected int $affected = 0;

	protected bool $result = false;

	protected int $defaultFetchStyle = FetchMode::MIXED;

	protected ?string $customClass = null;

	protected int $errno = 0;

	protected string $error = '';

	public function __construct(protected CfwDriver $driver, protected string $query) {}

	public function bindParam(
		$parameter,
		&$variable,
		string $dataType = ParameterType::STRING,
		?int $length = null,
		?array $driverOptions = null,
	) {
		if (!$this->knownType($dataType)) {
			throw new \InvalidArgumentException(
				sprintf('Unsupported parameter type `%s`', $dataType),
			);
		}
		$this->bound[$parameter] = &$variable;
		$this->types[$parameter] = $dataType;
		return true;
	}

	private function knownType(string $type): bool
	{
		return in_array(
			$type,
			[
				ParameterType::BOOLEAN,
				ParameterType::INTEGER,
				ParameterType::LARGE_OBJECT,
				ParameterType::NULL,
				ParameterType::STRING,
			],
			true,
		);
	}

	public function closeCursor(): void
	{
		$this->rows = [];
		$this->position = 0;
		$this->result = false;
	}

	public function errorCode()
	{
		return $this->errno;
	}

	public function errorInfo()
	{
		return $this->error;
	}

	public function execute(?array $parameters = null)
	{
		$values = [];
		$types = [];
		if ($this->bound !== []) {
			foreach ($this->bound as $key => $value) {
				$values[$key] = $value;
				$types[$key] = $this->types[$key];
			}
		} elseif ($parameters !== null) {
			foreach (array_values($parameters) as $i => $value) {
				$values[$i + 1] = $value;
				$types[$i + 1] = ParameterType::STRING;
			}
		}
		$sql = $this->render($values, $types);
		$reply = $this->driver->send($sql);
		if (($reply['ok'] ?? false) !== true) {
			$this->errno = (int) ($reply['errno'] ?? 0);
			$this->error = (string) ($reply['error'] ?? '');
			throw new ExecutionFailureException($this->query, $this->error, $this->errno);
		}
		$this->errno = 0;
		$this->error = '';
		$this->position = 0;
		$this->rows = [];
		$this->affected = 0;
		if ($reply['kind'] === 'rows') {
			$this->columnNames = $reply['columns'];
			$this->rows = $reply['rows'];
		} else {
			$this->columnNames = false;
			$this->affected = (int) ($reply['affected'] ?? 0);
			if ($reply['kind'] === 'write') {
				$this->driver->noteInsertId((int) ($reply['insertId'] ?? 0));
			}
		}
		$this->result = true;
		return true;
	}

	public function fetch(
		?int $fetchStyle = null,
		int $cursorOrientation = FetchOrientation::NEXT,
		int $cursorOffset = 0,
	) {
		if (!$this->result || $this->columnNames === false) {
			return false;
		}
		$fetchStyle = $fetchStyle ?: $this->defaultFetchStyle;
		if ($fetchStyle === FetchMode::COLUMN) {
			return $this->fetchColumn();
		}
		$values = $this->rows[$this->position++] ?? null;
		if ($values === null) {
			return false;
		}
		switch ($fetchStyle) {
			case FetchMode::NUMERIC:
				return $values;
			case FetchMode::ASSOCIATIVE:
				return array_combine($this->columnNames, $values);
			case FetchMode::MIXED:
				return array_combine($this->columnNames, $values) + $values;
			case FetchMode::STANDARD_OBJECT:
				return (object) array_combine($this->columnNames, $values);
			case FetchMode::CUSTOM_OBJECT:
				$object = new $this->customClass() ?? \stdClass::class();
				foreach (array_combine($this->columnNames, $values) as $name => $value) {
					$object->$name = $value;
				}
				return $object;
			default:
				throw new \InvalidArgumentException("Unknown fetch type '{$fetchStyle}'");
		}
	}

	public function fetchColumn($columnIndex = 0)
	{
		$row = $this->fetch(FetchMode::NUMERIC);
		if ($row === false) {
			return false;
		}
		return $row[$columnIndex] ?? null;
	}

	public function rowCount(): int
	{
		return $this->columnNames === false ? $this->affected : count($this->rows);
	}

	public function setFetchMode(int $fetchMode, ...$args): void
	{
		$this->defaultFetchStyle = $fetchMode;
		$this->customClass = $fetchMode === FetchMode::CUSTOM_OBJECT ? $args[0] ?? null : null;
	}

	/**
	 * Replaces each `:name` and `?` outside quotes with the literal bound to it.
	 *
	 * @param array<int|string, mixed> $values
	 * @param array<int|string, string> $types
	 */
	protected function render(array $values, array $types): string
	{
		if ($values === []) {
			return $this->query;
		}
		$sql = trim($this->query);
		$length = strlen($sql);
		$out = '';
		$position = 0;
		$i = 0;
		while ($i < $length) {
			$c = $sql[$i];
			if ($c === "'" || $c === '"' || $c === '`') {
				$end = $this->closingQuote($sql, $i, $length);
				$out .= substr($sql, $i, $end - $i + 1);
				$i = $end + 1;
				continue;
			}
			if ($c === ':' && preg_match('/\G:[a-zA-Z0-9_]+/', $sql, $m, 0, $i) === 1) {
				$out .= $this->literal($values, $types, $m[0]);
				$i += strlen($m[0]);
				continue;
			}
			if ($c === '?') {
				$out .= $this->literal($values, $types, ++$position);
				$i++;
				continue;
			}
			$out .= $c;
			$i++;
		}
		return $out;
	}

	private function closingQuote(string $sql, int $start, int $length): int
	{
		$quote = $sql[$start];
		for ($i = $start + 1; $i < $length; $i++) {
			if ($sql[$i] === '\\' && $quote !== '`') {
				$i++;
			} elseif ($sql[$i] === $quote) {
				if ($i + 1 < $length && $sql[$i + 1] === $quote) {
					$i++;
				} else {
					return $i;
				}
			}
		}
		return $length - 1;
	}

	/**
	 * @param array<int|string, mixed> $values
	 * @param array<int|string, string> $types
	 */
	private function literal(array $values, array $types, int|string $key): string
	{
		if (!array_key_exists($key, $values)) {
			throw new ExecutionFailureException($this->query, 'no value is bound to ' . $key, 2031);
		}
		$value = $values[$key];
		$type = $types[$key] ?? ParameterType::STRING;
		if ($value === null || $type === ParameterType::NULL) {
			return 'NULL';
		}
		if ($type === ParameterType::INTEGER || $type === ParameterType::BOOLEAN) {
			return (string) (int) $value;
		}
		return "'" . strtr((string) $value, self::ESCAPES) . "'";
	}
}
