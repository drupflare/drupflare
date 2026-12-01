<?php

/**
 * A Joomla database driver whose connection is the host's MySQL bridge.
 *
 * Modelled on Joomla\Database\Mysqli\MysqliDriver (GPL-2.0-or-later). It reports itself as a
 * `mysql` server so extension SQL takes its MySQL branch, and sends every statement through
 * Drupflare\Wp\Bridge, which ends at the object's SQLite.
 */

namespace Joomla\Database\Cfw;

use Drupflare\Wp\Bridge;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseEvents;
use Joomla\Database\Event\ConnectionEvent;
use Joomla\Database\Exception\ConnectionFailureException;
use Joomla\Database\Exception\ExecutionFailureException;
use Joomla\Database\StatementInterface;
use Joomla\Database\UTF8MB4SupportInterface;

class CfwDriver extends DatabaseDriver implements UTF8MB4SupportInterface
{
	public $name = 'mysqli';

	public $serverType = 'mysql';

	protected $nameQuote = '`';

	protected $nullDate = '0000-00-00 00:00:00';

	protected $utf8mb4 = true;

	protected $mariadb = false;

	protected static $dbMinimum = '5.6';

	protected static $dbMinMariadb = '10.0';

	private ?Bridge $bridge = null;

	private int $insertId = 0;

	private string $serverVersion = '';

	public function __construct(array $options)
	{
		$options['host'] = $options['host'] ?? 'localhost';
		$options['user'] = $options['user'] ?? '';
		$options['password'] = $options['password'] ?? '';
		$options['database'] = $options['database'] ?? '';
		$options['select'] = isset($options['select']) ? (bool) $options['select'] : true;
		$options['utf8mb4'] = isset($options['utf8mb4']) ? (bool) $options['utf8mb4'] : true;
		$options['sqlModes'] = isset($options['sqlModes'])
			? (array) $options['sqlModes']
			: ['STRICT_TRANS_TABLES', 'ERROR_FOR_DIVISION_BY_ZERO', 'NO_ENGINE_SUBSTITUTION'];
		parent::__construct($options);
	}

	public static function isSupported()
	{
		return class_exists(Bridge::class);
	}

	public function getServerType()
	{
		return 'mysql';
	}

	/** @return array<string, mixed> the bridge reply, which is never thrown on */
	public function send(string $sql): array
	{
		$this->connect();
		return $this->bridge->exec($sql);
	}

	public function noteInsertId(int $id): void
	{
		$this->insertId = $id;
	}

	public function connect()
	{
		if ($this->connection) {
			return;
		}
		$bridge = new Bridge();
		if (!$bridge->available()) {
			throw new ConnectionFailureException(
				'Could not connect to database: no host bridge',
				2002,
			);
		}
		$this->bridge = $bridge;
		$this->connection = $bridge;
		if ($this->options['sqlModes'] !== []) {
			$this->executeUnpreparedQuery(
				"SET @@SESSION.sql_mode = '" . implode(',', $this->options['sqlModes']) . "'",
			);
		}
		$this->options['sqlModes'] = explode(
			',',
			(string) $this->setQuery('SELECT @@SESSION.sql_mode;')->loadResult(),
		);
		$this->serverVersion = (string) $this->setQuery('SELECT VERSION()')->loadResult();
		$this->utf = $this->setUtf();
		$this->dispatchEvent(new ConnectionEvent(DatabaseEvents::POST_CONNECT, $this));
	}

	public function convertUtf8mb4QueryToUtf8($query)
	{
		return $query;
	}

	public function disconnect()
	{
		$this->bridge = null;
		parent::disconnect();
	}

	public function escape($text, $extra = false)
	{
		if (is_int($text)) {
			return $text;
		}
		if (is_float($text)) {
			return str_replace(',', '.', (string) $text);
		}
		$result = strtr((string) $text, [
			"\0" => '\\0',
			"\n" => '\\n',
			"\r" => '\\r',
			'\\' => '\\\\',
			"'" => "\\'",
			'"' => '\\"',
			"\x1a" => '\\Z',
		]);
		return $extra ? addcslashes($result, '%_') : $result;
	}

	public function connected()
	{
		return $this->bridge !== null;
	}

	public function getAlterDbCharacterSet($dbName)
	{
		return 'ALTER DATABASE ' .
			$this->quoteName($dbName) .
			' CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`';
	}

	public function getCollation()
	{
		$this->connect();
		return $this->setQuery('SELECT @@collation_database;')->loadResult();
	}

	public function getConnectionCollation()
	{
		$this->connect();
		return $this->setQuery('SELECT @@collation_connection;')->loadResult();
	}

	public function getConnectionEncryption(): string
	{
		return '';
	}

	public function isConnectionEncryptionSupported(): bool
	{
		return false;
	}

	protected function getCreateDatabaseQuery($options, $utf)
	{
		return $utf
			? 'CREATE DATABASE ' .
					$this->quoteName($options->db_name) .
					' CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`'
			: 'CREATE DATABASE ' . $this->quoteName($options->db_name);
	}

	public function getTableCreate($tables)
	{
		$this->connect();
		$result = [];
		foreach ((array) $tables as $table) {
			$row = $this->setQuery(
				'SHOW CREATE TABLE ' . $this->quoteName($this->escape($table)),
			)->loadRow();
			$result[$table] = $row[1];
		}
		return $result;
	}

	public function getTableColumns($table, $typeOnly = true)
	{
		$this->connect();
		$result = [];
		$fields = $this->setQuery(
			'SHOW FULL COLUMNS FROM ' . $this->quoteName($this->escape($table)),
		)->loadObjectList();
		foreach ($fields as $field) {
			$result[$field->Field] = $typeOnly
				? preg_replace('/[(0-9)]/', '', $field->Type)
				: $field;
		}
		return $result;
	}

	public function getTableKeys($table)
	{
		$this->connect();
		return $this->setQuery('SHOW KEYS FROM ' . $this->quoteName($table))->loadObjectList();
	}

	public function getTableList()
	{
		$this->connect();
		// the translator refuses the WHERE form, and no view can exist here
		return $this->setQuery('SHOW TABLES')->loadColumn();
	}

	public function getVersion()
	{
		$this->connect();
		return $this->serverVersion;
	}

	public function getMinimum()
	{
		return static::$dbMinimum;
	}

	public function hasUTF8mb4Support()
	{
		return $this->utf8mb4;
	}

	public function isMariaDb(): bool
	{
		return false;
	}

	public function insertid()
	{
		$this->connect();
		return $this->insertId;
	}

	public function insertObject($table, &$object, $key = null)
	{
		$fields = [];
		$values = [];
		$tableColumns = $this->getTableColumns($table);
		foreach (get_object_vars($object) as $k => $v) {
			if (!array_key_exists($k, $tableColumns)) {
				continue;
			}
			if (is_array($v) || is_object($v) || $v === null) {
				continue;
			}
			if ($k[0] === '_') {
				continue;
			}
			if ($tableColumns[$k] === 'datetime' && empty($v)) {
				continue;
			}
			if (stristr($tableColumns[$k], 'int') !== false && $v === '') {
				continue;
			}
			$fields[] = $this->quoteName($k);
			$values[] = $this->quote($v);
		}
		$query = $this->createQuery()
			->insert($this->quoteName($table))
			->columns($fields)
			->values(implode(',', $values));
		$this->setQuery($query)->execute();
		$id = $this->insertid();
		if ($key && $id && is_string($key)) {
			$object->$key = $id;
		}
		return true;
	}

	public function lockTable($table)
	{
		$this->executeUnpreparedQuery(
			$this->replacePrefix('LOCK TABLES ' . $this->quoteName($table) . ' WRITE'),
		);
		return $this;
	}

	public function renameTable($oldTable, $newTable, $backup = null, $prefix = null)
	{
		$this->setQuery('RENAME TABLE ' . $oldTable . ' TO ' . $newTable)->execute();
		return $this;
	}

	public function select($database)
	{
		$this->connect();
		return (bool) $database;
	}

	public function setUtf()
	{
		if (!$this->utf) {
			return false;
		}
		$this->connect();
		return $this->send('SET NAMES utf8mb4')['ok'] === true;
	}

	public function transactionCommit($toSavepoint = false)
	{
		if (!$toSavepoint || $this->transactionDepth <= 1) {
			$this->executeUnpreparedQuery('COMMIT');
			$this->transactionDepth = 0;
			return;
		}
		$this->transactionDepth--;
	}

	public function transactionRollback($toSavepoint = false)
	{
		if (!$toSavepoint || $this->transactionDepth <= 1) {
			$this->executeUnpreparedQuery('ROLLBACK');
			$this->transactionDepth = 0;
			return;
		}
		$savepoint = 'SP_' . ($this->transactionDepth - 1);
		$this->executeUnpreparedQuery('ROLLBACK TO SAVEPOINT ' . $this->quoteName($savepoint));
		$this->transactionDepth--;
	}

	public function transactionStart($asSavepoint = false)
	{
		if (!$asSavepoint || !$this->transactionDepth) {
			$this->executeUnpreparedQuery('START TRANSACTION');
			$this->transactionDepth = 1;
			return;
		}
		$this->executeUnpreparedQuery(
			'SAVEPOINT ' . $this->quoteName('SP_' . $this->transactionDepth),
		);
		$this->transactionDepth++;
	}

	protected function executeUnpreparedQuery($sql)
	{
		$reply = $this->send($sql);
		if (($reply['ok'] ?? false) !== true) {
			throw new ExecutionFailureException(
				$sql,
				(string) ($reply['error'] ?? ''),
				(int) ($reply['errno'] ?? 0),
			);
		}
		if (($reply['kind'] ?? '') === 'write') {
			$this->insertId = (int) $reply['insertId'];
		}
		return true;
	}

	protected function prepareStatement(string $query): StatementInterface
	{
		return new CfwStatement($this, $query);
	}

	public function unlockTables()
	{
		$this->executeUnpreparedQuery('UNLOCK TABLES');
		return $this;
	}

	public function getNullDate()
	{
		if (in_array('NO_ZERO_DATE', $this->options['sqlModes']) !== false) {
			$this->nullDate = '1000-01-01 00:00:00';
		}
		return $this->nullDate;
	}
}
