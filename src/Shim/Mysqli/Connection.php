<?php

declare(strict_types=1);

namespace Drupal\drupflare\Shim\Mysqli;

use Drupflare\Wp\Bridge;

/**
 * The `mysqli` class over the worker's MySQL bridge, `cfwMysqlExec`.
 *
 * The Durable Object is the address, so the host, user, password and port of a connect are
 * accepted and not used. The database name is not checked either; the object has one database.
 * Every statement goes through the bridge's translator, so the rows, column types and errors are the
 * ones the translator gives, which are checked against a pinned MySQL by the differential harness.
 *
 * What the bridge does not serve is refused by name (see {@see Refuses}).
 */
class Connection
{
	use Refuses;

	public const SERVER_INFO = '8.0.17-drupflare';

	public const TRANS_START_WITH_CONSISTENT_SNAPSHOT = 1;

	public const TRANS_START_READ_WRITE = 2;

	public const TRANS_START_READ_ONLY = 4;

	public const TRANS_COR_AND_CHAIN = 1;

	public const TRANS_COR_AND_NO_CHAIN = 2;

	public const TRANS_COR_RELEASE = 4;

	public const TRANS_COR_NO_RELEASE = 8;

	public int|string $affected_rows = 0;

	public string $client_info = 'drupflare-bridge';

	public int $client_version = 0;

	public int $connect_errno = 0;

	public ?string $connect_error = null;

	public int $errno = 0;

	public string $error = '';

	public array $error_list = [];

	public int $field_count = 0;

	public string $host_info = 'drupflare Durable Object';

	public ?string $info = null;

	public int|string $insert_id = 0;

	public string $server_info = self::SERVER_INFO;

	public int $server_version = 80017;

	public string $sqlstate = '00000';

	public int $protocol_version = 10;

	public int $thread_id = 0;

	public int $warning_count = 0;

	private Bridge $bridge;

	private static int $lastConnectErrno = 0;

	private static ?string $lastConnectError = null;

	private bool $connected = false;

	private string $charset = 'utf8mb4';

	private ?Result $current = null;

	/** @var list<array<string, mixed>> the replies of a multi_query, in order */
	private array $multi = [];

	private int $multiAt = 0;

	public function __construct(
		?string $hostname = null,
		?string $username = null,
		?string $password = null,
		?string $database = null,
		?int $port = null,
		?string $socket = null,
	) {
		$this->bridge = new Bridge();
		if (
			$hostname !== null ||
			$username !== null ||
			$password !== null ||
			$database !== null ||
			$port !== null ||
			$socket !== null
		) {
			$this->real_connect($hostname, $username, $password, $database, $port, $socket);
		}
	}

	public function real_connect(
		?string $hostname = null,
		?string $username = null,
		?string $password = null,
		?string $database = null,
		?int $port = null,
		?string $socket = null,
		int $flags = 0,
	): bool {
		if (!$this->bridge->available()) {
			$this->connect_errno = 2002;
			$this->connect_error = 'the Durable Object bridge is not installed';
			self::$lastConnectErrno = $this->connect_errno;
			self::$lastConnectError = $this->connect_error;
			if (self::strict()) {
				throw new SqlException($this->connect_error, 2002, 'HY000');
			}
			return false;
		}
		$this->connected = true;
		$this->connect_errno = 0;
		$this->connect_error = null;
		self::$lastConnectErrno = 0;
		self::$lastConnectError = null;
		return true;
	}

	/** the errno of the last connect attempt in this process, for mysqli_connect_errno() */
	public static function lastConnectErrno(): int
	{
		return self::$lastConnectErrno;
	}

	/** the message of the last connect attempt in this process, for mysqli_connect_error() */
	public static function lastConnectError(): ?string
	{
		return self::$lastConnectError;
	}

	public function connect(
		?string $hostname = null,
		?string $username = null,
		?string $password = null,
		?string $database = null,
		?int $port = null,
		?string $socket = null,
	): bool {
		return $this->real_connect($hostname, $username, $password, $database, $port, $socket);
	}

	public function init(): bool
	{
		return true;
	}

	public function close(): true
	{
		$this->connected = false;
		return true;
	}

	public function query(string $query, int $result_mode = 0): Result|bool
	{
		$reply = $this->dispatch($query);
		if ($reply === null) {
			return false;
		}
		return $this->adopt($reply, false) ?? true;
	}

	public function real_query(string $query): bool
	{
		$reply = $this->dispatch($query);
		if ($reply === null) {
			return false;
		}
		$this->current = $this->adopt($reply, false);
		return true;
	}

	public function store_result(int $mode = 0): Result|false
	{
		return $this->current ?? false;
	}

	public function use_result(): Result|false
	{
		return $this->current ?? false;
	}

	public function multi_query(string $query): bool
	{
		$this->multi = $this->bridge->execMulti($query);
		$this->multiAt = 0;
		return $this->showMulti();
	}

	public function more_results(): bool
	{
		return $this->multiAt + 1 < count($this->multi);
	}

	public function next_result(): bool
	{
		$this->multiAt++;
		return $this->showMulti();
	}

	public function prepare(string $query): Statement|false
	{
		$statement = new Statement($this);
		return $statement->prepare($query) ? $statement : false;
	}

	public function stmt_init(): Statement
	{
		return new Statement($this);
	}

	/** @param list<mixed>|null $params */
	public function execute_query(string $query, ?array $params = null): Result|bool
	{
		$statement = $this->prepare($query);
		if ($statement === false || !$statement->execute($params)) {
			return false;
		}
		return $statement->get_result() ?: true;
	}

	public function begin_transaction(int $flags = 0, ?string $name = null): bool
	{
		if ($name !== null) {
			self::refuse('mysqli::begin_transaction() with a name');
		}
		$sql = 'START TRANSACTION';
		if (($flags & self::TRANS_START_READ_ONLY) !== 0) {
			$sql .= ' READ ONLY';
		} elseif (($flags & self::TRANS_START_READ_WRITE) !== 0) {
			$sql .= ' READ WRITE';
		}
		if (($flags & self::TRANS_START_WITH_CONSISTENT_SNAPSHOT) !== 0) {
			$sql .= ' WITH CONSISTENT SNAPSHOT';
		}
		return $this->dispatch($sql) !== null;
	}

	public function commit(int $flags = 0, ?string $name = null): bool
	{
		if ($name !== null) {
			self::refuse('mysqli::commit() with a name');
		}
		return $this->dispatch(self::endSql('COMMIT', $flags)) !== null;
	}

	/**
	 * The name is not used. PHP 8.5.7 over MySQL 8 and 9 rolls the whole transaction back when a name
	 * is given, and the differential corpus records that; a ROLLBACK TO would keep the rows before
	 * the savepoint.
	 */
	public function rollback(int $flags = 0, ?string $name = null): bool
	{
		return $this->dispatch(self::endSql('ROLLBACK', $flags)) !== null;
	}

	public function savepoint(string $name): bool
	{
		return $this->dispatch('SAVEPOINT ' . self::identifier($name)) !== null;
	}

	public function release_savepoint(string $name): bool
	{
		return $this->dispatch('RELEASE SAVEPOINT ' . self::identifier($name)) !== null;
	}

	public function autocommit(bool $enable): bool
	{
		return $this->dispatch('SET autocommit = ' . ($enable ? '1' : '0')) !== null;
	}

	public function set_charset(string $charset): bool
	{
		if (preg_match('/^[A-Za-z0-9_]+$/', $charset) !== 1) {
			$this->fail([
				'errno' => 2019,
				'sqlstate' => 'HY000',
				'error' => 'Invalid character set',
			]);
			return false;
		}
		if ($this->dispatch("SET NAMES $charset") === null) {
			return false;
		}
		$this->charset = $charset;
		return true;
	}

	public function character_set_name(): string
	{
		return $this->charset;
	}

	public function real_escape_string(string $string): string
	{
		return strtr($string, [
			"\0" => '\\0',
			"\n" => '\\n',
			"\r" => '\\r',
			'\\' => '\\\\',
			"'" => "\\'",
			'"' => '\\"',
			"\x1a" => '\\Z',
		]);
	}

	public function escape_string(string $string): string
	{
		return $this->real_escape_string($string);
	}

	public function ping(): bool
	{
		return $this->dispatch('SELECT 1') !== null;
	}

	public function get_server_info(): string
	{
		return self::SERVER_INFO;
	}

	public function get_server_version(): int
	{
		return 80017;
	}

	public function get_host_info(): string
	{
		return $this->host_info;
	}

	public function get_proto_info(): int
	{
		return 10;
	}

	public function get_client_info(): string
	{
		return $this->client_info;
	}

	public function get_charset(): ?object
	{
		return self::refuse('mysqli::get_charset()');
	}

	public function get_connection_stats(): array
	{
		return self::refuse('mysqli::get_connection_stats()');
	}

	public function get_warnings(): Warning|false
	{
		return self::refuse('mysqli::get_warnings()');
	}

	public function change_user(string $username, string $password, ?string $database): bool
	{
		return self::refuse('mysqli::change_user()');
	}

	public function debug(string $options): true
	{
		return self::refuse('mysqli::debug()');
	}

	public function dump_debug_info(): bool
	{
		return self::refuse('mysqli::dump_debug_info()');
	}

	public function kill(int $process_id): bool
	{
		return self::refuse('mysqli::kill()');
	}

	public function options(int $option, $value): bool
	{
		return self::refuse('mysqli::options()');
	}

	public function set_opt(int $option, $value): bool
	{
		return self::refuse('mysqli::set_opt()');
	}

	public function select_db(string $database): bool
	{
		return self::refuse('mysqli::select_db()');
	}

	public function ssl_set(
		?string $key,
		?string $certificate,
		?string $ca_certificate,
		?string $ca_path,
		?string $cipher_algos,
	): true {
		return self::refuse('mysqli::ssl_set()');
	}

	public function stat(): string|false
	{
		return self::refuse('mysqli::stat()');
	}

	public function thread_safe(): bool
	{
		return self::refuse('mysqli::thread_safe()');
	}

	public function refresh(int $flags): bool
	{
		return self::refuse('mysqli::refresh()');
	}

	public function reap_async_query(): Result|bool
	{
		return self::refuse('mysqli::reap_async_query()');
	}

	public static function poll(
		?array &$read,
		?array &$error,
		array &$reject,
		int $seconds,
		int $microseconds = 0,
	): int|false {
		return self::refuse('mysqli::poll()');
	}

	/**
	 * Sends one statement with its bound values, and records the error when it fails.
	 *
	 * @param list<mixed>|null $params
	 *
	 * @return array<string, mixed>|null the reply, or NULL after the error was recorded
	 *
	 * @internal
	 */
	public function dispatch(string $sql, ?array $params = null): ?array
	{
		if (!$this->connected) {
			return $this->fail([
				'errno' => 2006,
				'sqlstate' => 'HY000',
				'error' => 'MySQL server has gone away',
			]);
		}
		$reply = $this->bridge->exec($sql, $params);
		if (($reply['ok'] ?? false) !== true) {
			return $this->fail($reply);
		}
		$this->errno = 0;
		$this->error = '';
		$this->sqlstate = '00000';
		$this->error_list = [];
		return $reply;
	}

	/**
	 * Sets the affected rows and insert id from a reply and returns its result set, if it has one.
	 *
	 * @param array<string, mixed> $reply
	 *
	 * @internal
	 */
	public function adopt(array $reply, bool $prepared): ?Result
	{
		return self::settle($reply, $prepared, $this, $this->affected_rows, $this->insert_id);
	}

	/**
	 * @param array<string, mixed> $reply
	 *
	 * @internal
	 */
	public static function settle(
		array $reply,
		bool $prepared,
		Connection $mysql,
		int|string &$affected,
		int|string &$insertId,
	): ?Result {
		$affected = 0;
		$insertId = 0;
		if (($reply['kind'] ?? '') === 'write') {
			$affected = (int) $reply['affected'];
			$insertId = (int) $reply['insertId'];
			return null;
		}
		if (($reply['kind'] ?? '') !== 'rows') {
			return null;
		}
		$result = new Result($mysql);
		$result->fill($reply['columns'], $reply['rows'], $reply['types'] ?? null, $prepared);
		$affected = $result->num_rows;
		return $result;
	}

	/** the error a reply carries, recorded on the connection; NULL so the caller can return it */
	private function fail(array $reply): null
	{
		$this->errno = (int) ($reply['errno'] ?? 1105);
		$this->sqlstate = (string) ($reply['sqlstate'] ?? 'HY000');
		$this->error = (string) ($reply['error'] ?? '');
		$this->error_list = [
			['errno' => $this->errno, 'sqlstate' => $this->sqlstate, 'error' => $this->error],
		];
		if (self::strict()) {
			throw new SqlException($this->error, $this->errno, $this->sqlstate);
		}
		return null;
	}

	/** shows the reply at the current position of a multi_query; false when there is none or it failed */
	private function showMulti(): bool
	{
		$reply = $this->multi[$this->multiAt] ?? null;
		if ($reply === null) {
			return false;
		}
		if (($reply['ok'] ?? false) !== true) {
			$this->fail($reply);
			return false;
		}
		$this->current = $this->adopt($reply, false);
		return true;
	}

	/** native raises an exception only when the error and strict bits are both set */
	private static function strict(): bool
	{
		$both = Driver::REPORT_ERROR | Driver::REPORT_STRICT;
		return (Driver::shared()->report_mode & $both) === $both;
	}

	private static function endSql(string $verb, int $flags): string
	{
		$sql = $verb;
		if (($flags & self::TRANS_COR_AND_CHAIN) !== 0) {
			$sql .= ' AND CHAIN';
		} elseif (($flags & self::TRANS_COR_AND_NO_CHAIN) !== 0) {
			$sql .= ' AND NO CHAIN';
		}
		if (($flags & self::TRANS_COR_RELEASE) !== 0) {
			$sql .= ' RELEASE';
		} elseif (($flags & self::TRANS_COR_NO_RELEASE) !== 0) {
			$sql .= ' NO RELEASE';
		}
		return $sql;
	}

	private static function identifier(string $name): string
	{
		return '`' . str_replace('`', '``', $name) . '`';
	}
}
