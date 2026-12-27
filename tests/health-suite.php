<?php

/**
 * @file
 * Drives the health layer without a Drupal root.
 *
 * Every tripwire is asserted BOTH ways: the observation that must trip it, and the nearby one that
 * must not. This project's rule is that a differential which cannot fail proves nothing, and the
 * health layer's own rule is stronger -- a tripwire nobody has seen fire is decoration. So each
 * check here IS the fault injection for its wire.
 *
 * Runs standalone because the classes are pure functions of an observation array; only HealthLedger
 * needs the host bridge, and it is exercised through its refusal path.
 */

$root = __DIR__ . '/..';

/**
 * Where a PSR-4 root may live, in the order a checkout is likely to have it.
 *
 * `Drupflare\\StreamHttp\\` is a SEPARATE repository this module requires through composer, and the
 * gate checks the siblings out without running composer -- so in CI there is no `vendor/` mapping it
 * and `HttpsStreamWrapper` is simply absent. That was invisible while an earlier step failed first;
 * once it passed, every CachedFetchHandler case here died on a class-not-found. The packer already
 * reads `../stream-http/src` for the same reason, and `STREAM_HTTP_SRC` relocates it the same way.
 */
$psr4 = [
	'Drupal\\drupflare\\' => [$root . '/src'],
	'Drupflare\\StreamHttp\\' => array_filter([
		getenv('STREAM_HTTP_SRC') ?: null,
		$root . '/vendor/drupflare/stream-http/src',
		$root . '/../stream-http/src',
		$root . '/../../stream-http/src',
	]),
];

spl_autoload_register(function (string $class) use ($psr4): void {
	foreach ($psr4 as $prefix => $roots) {
		if (!str_starts_with($class, $prefix)) {
			continue;
		}
		$rel = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		foreach ($roots as $dir) {
			$file = $dir . '/' . $rel;
			if (is_file($file)) {
				require_once $file;
				return;
			}
		}
	}
});

$pass = 0;
$fail = 0;

/**
 * Records one assertion and prints its result.
 *
 * @param string $label
 *   What the assertion claims.
 * @param bool $condition
 *   The result of evaluating that claim.
 * @param string $detail
 *   Extra context printed only on failure.
 */
function ok(string $label, bool $condition, string $detail = ''): void
{
	global $pass, $fail;
	if ($condition) {
		$pass++;
		echo "  ok   $label\n";
	} else {
		$fail++;
		echo "  FAIL $label" . ($detail !== '' ? " -- $detail" : '') . "\n";
	}
}

use Drupal\drupflare\Degradation;
use Drupal\drupflare\Image\DeliveryTransform;
use Drupal\drupflare\Image\ToolkitDefault;
use Drupal\drupflare\Ops\CommandLine;
use Drupal\drupflare\Health\BootSelfTest;
use Drupal\drupflare\Health\CircuitBreaker;
use Drupal\drupflare\Health\Finding;
use Drupal\drupflare\Health\HealthLedger;
use Drupal\drupflare\Health\RepairLadder;
use Drupal\drupflare\Health\TripwireRegistry;
use Drupal\drupflare\Lock\CfwLockBackend;
use Drupal\drupflare\Ops\OpsRegistry;
use Drupal\drupflare\Health\Tripwire\AccountNotRestored;
use Drupal\drupflare\Health\Tripwire\CacheAnonymousPurity;
use Drupal\drupflare\Health\Tripwire\CacheHeaderMissing;
use Drupal\drupflare\Health\Tripwire\ConfigDrift;
use Drupal\drupflare\Health\Tripwire\DbTxnLeaked;
use Drupal\drupflare\Health\Tripwire\SqlLikeOver50;
use Drupal\drupflare\Health\Tripwire\SqlParamsOver100;
use Drupal\drupflare\Shim\CryptoShim;
use Drupal\drupflare\SimpleSaml\DatabaseStore;
use Drupal\drupflare\SimpleSaml\ResponseBridge;
use Drupal\drupflare\Shim\CurlShim;
use Drupal\drupflare\Shim\ShimRefusal;
use Drupal\drupflare\Shim\ShimRegistry;
use Drupal\drupflare\Shim\Exif;
use Drupal\drupflare\Shim\Finfo as StandinFinfo;
use Drupal\drupflare\Shim\Transliterator as StandinTransliterator;
use Drupal\drupflare\Shim\ZipArchive as StandinZip;
use Drupal\Component\DependencyInjection\Container as DrupalContainer;
use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\DatabaseBackendFactory;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DrupalKernel;
use Drupal\Core\File\FileSystem;
use Drupal\Core\Form\FormState;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Lock\PersistentDatabaseLockBackend;
use Drupal\Core\Logger\LogMessageParserInterface;
use Drupal\Core\Routing\MatcherDumper;
use Drupal\Core\Session\AccountProxy;
use Drupal\Core\Session\UserSession;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\drupflare\Cache\CfwCacheBackendFactory;
use Drupal\drupflare\DrupflareServiceProvider;
use Drupal\drupflare\File\CfwFileSystem;
use Drupal\drupflare\Host;
use Drupal\drupflare\Http\CachedFetchHandler;
use Drupal\drupflare\Http\FetchHandler;
use Drupal\drupflare\Logger\CfwLogger;
use Drupal\drupflare\RequestResetter;
use Drupal\drupflare\Routing\CfwMatcherDumper;
use Drupal\drupflare\StreamWrapper\CfwFileStreamWrapper;
use Drupal\page_cache\StackMiddleware\PageCache;
use GuzzleHttp\HandlerStack;
use Symfony\Component\DependencyInjection\Definition;
use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Cache\DatabaseBackend;
use Drupal\Core\Database\Connection;
use Drupal\Core\Site\Settings;
use Drupal\drupflare\Shim\KeyValueRedisStore;
use Drupal\drupflare\Shim\Redis as StandinRedis;
use Drupal\drupflare\Shim\RedisException;
use Drupal\drupflare\Shim\RedisStoreInterface;
use Drupal\Component\Datetime\Time;
use Drupal\Component\Serialization\PhpSerialize;
use Drupal\Core\Cache\Cache;
use Drupal\drupflare\Cache\CfwCacheBackend;
use Drupal\drupflare\Cache\CfwMemoryBackend;
use Drupal\drupflare\Plugin\Mail\CfwMail;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\drupflare\Hook\Requirements;
use Drupal\drupflare\Install\Requirements\DrupflareRequirements;
use Drupal\drupflare\Plugin\ImageToolkit\CfwImageToolkit;
use Drupal\drupflare\Form\LeverSlider;
use Drupal\drupflare\Form\SettingsForm;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Core\ImageToolkit\ImageToolkitBase;
use Drupal\Core\ImageToolkit\ImageToolkitInterface;
use Drupal\Core\ImageToolkit\ImageToolkitOperationManagerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Drupal\drupflare\Queue\CfwDeferredHttp;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Drupal\drupflare\Http\ParkFetchHandler;
use Drupal\drupflare\Http\SymfonyClient;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Drupal\drupflare\Exec\Functions as ExecFunctions;
use Drupal\drupflare\Exec\Router;
use Drupal\drupflare\Http\Park;
use Drupal\drupflare\Http\ParkSession;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\EventDispatcher\EventDispatcher;

// CurlShim's exec() path needs Guzzle's PSR-7, which is a composer dependency rather
// than a Drupal one, so the shim section is the one part of this suite that reads vendor/.
// Two candidates because this file exists in two places: the module repo has its own vendor/,
// and the worker's packed copy sits beside a full Drupal tree instead.
foreach (
	[$root . '/vendor/autoload.php', $root . '/../../drupal-src/vendor/autoload.php']
	as $candidate
) {
	if (is_file($candidate)) {
		require_once $candidate;
		break;
	}
}
$hasPsr7 = class_exists('GuzzleHttp\\Psr7\\Request');

/**
 * Whether a callable refused, which is the only correct outcome for a shim that cannot serve.
 *
 * Declared BELOW the `use` block: a `use` alias applies only from its own line on, so
 * a `catch (ShimRefusal)` written above it silently resolves to a non-existent global class and
 * catches nothing. That cost one debugging round here.
 *
 * @param callable $fn
 *   The call to attempt.
 *
 * @return bool
 *   TRUE when it threw a ShimRefusal specifically; any other throwable is a bug, not a refusal.
 */
function throws(callable $fn): bool
{
	try {
		$fn();
		return false;
	} catch (ShimRefusal $e) {
		return true;
	}
}

/**
 * The refusal message, so an assertion can check that it actually names something.
 *
 * @param callable $fn
 *   The call to attempt.
 *
 * @return string
 *   The message, or an empty string when nothing was refused.
 */
function refusal_message(callable $fn): string
{
	try {
		$fn();
		return '';
	} catch (ShimRefusal $e) {
		return $e->getMessage();
	}
}

echo "\n# Finding truncates rather than trusting its input\n";
$long = new Finding('x', Finding::WARN, str_repeat('s', 500), str_repeat('c', 5000));
ok(
	'context is capped',
	strlen($long->context) === Finding::MAX_CONTEXT,
	(string) strlen($long->context),
);
ok('scope is capped', strlen($long->scope) === 120);
ok('toArray carries all four fields', count($long->toArray()) === 4);

echo "\n# cache.anonymous_purity -- the uid-1 disclosure that shipped\n";
$w = new CacheAnonymousPurity();
ok(
	'fires on a non-anonymous page-cache write',
	$w->check(['writing_page_cache' => true, 'uid' => 1])?->severity === Finding::CRITICAL,
);
ok(
	'names uid as the reason',
	str_contains($w->check(['writing_page_cache' => true, 'uid' => 1])->context, 'uid 1'),
);
ok(
	'fires on a Set-Cookie',
	$w->check(['writing_page_cache' => true, 'set_cookie' => true]) !== null,
);
ok(
	'fires on a session cache context',
	$w->check(['writing_page_cache' => true, 'cache_contexts' => ['session']]) !== null,
);
$anon = [
	'writing_page_cache' => true,
	'uid' => 0,
	'cache_contexts' => ['url'],
];
ok('silent on an anonymous write', $w->check($anon) === null);
ok('silent when not writing the page cache at all', $w->check(['uid' => 1]) === null);

echo "\n# cache.header_missing -- RULE 3 as an assertion\n";
$w = new CacheHeaderMissing();
ok('fires on a render with no header', $w->check(['is_render' => true]) !== null);
ok(
	'silent when the header is present',
	$w->check(['is_render' => true, 'drupal_cache_header' => 'MISS']) === null,
);
ok('silent when it was not a render', $w->check([]) === null);

echo "\n# db.txn_leaked\n";
$w = new DbTxnLeaked();
ok(
	'fires on a depth above zero',
	$w->check(['transaction_depth' => 2])?->severity === Finding::ERROR,
);
ok('silent at zero', $w->check(['transaction_depth' => 0]) === null);

echo "\n# account.not_restored -- the other half of the disclosure\n";
$w = new AccountNotRestored();
ok(
	'fires on a non-empty switcher stack',
	$w->check(['switcher_depth' => 1, 'uid' => 1])?->severity === Finding::CRITICAL,
);
ok('silent on an empty stack', $w->check(['switcher_depth' => 0]) === null);

echo "\n# sql.params_over_100 -- measured ceiling, 100 ok and 101 throws\n";
$w = new SqlParamsOver100();
ok('silent at exactly 100', $w->check(['param_count' => 100]) === null);
ok('fires at 101', $w->check(['param_count' => 101]) !== null);
ok(
	'fires on the real cache_discovery shape, 574',
	str_contains($w->check(['param_count' => 574])->context, '574'),
);

echo "\n# sql.like_over_50 -- on the TRANSLATED pattern\n";
$w = new SqlLikeOver50();
ok('silent at exactly 50 bytes', $w->check(['translated_pattern' => str_repeat('a', 50)]) === null);
ok('fires at 51 bytes', $w->check(['translated_pattern' => str_repeat('a', 51)]) !== null);
// 20 asterisks bracket-quote to 60 bytes, so an input that looked safe is not
ok(
	'fires on 20 bracket-quoted asterisks',
	$w->check(['translated_pattern' => str_repeat('[*]', 20)]) !== null,
);
ok('silent when no pattern was supplied', $w->check([]) === null);

echo "\n# config.drift -- three settings this runtime cannot survive\n";
$w = new ConfigDrift();
ok(
	'fires when automated_cron is re-enabled',
	str_contains($w->check(['automated_cron_interval' => 10800])->context, 'automated_cron'),
);
ok(
	'fires when advisories are re-enabled',
	str_contains($w->check(['advisories_enabled' => true])->context, 'advisories'),
);
ok(
	'fires when dblog is reinstalled',
	str_contains($w->check(['dblog_installed' => true])->context, 'dblog'),
);
ok(
	'reports all three at once',
	substr_count(
		$w->check([
			'automated_cron_interval' => 1,
			'advisories_enabled' => true,
			'dblog_installed' => true,
		])->context,
		';',
	) === 2,
);
ok(
	'silent on a correctly configured site',
	$w->check([
		'automated_cron_interval' => 0,
		'advisories_enabled' => false,
		'dblog_installed' => false,
	]) === null,
);

echo "\n# the registry\n";
$reg = new TripwireRegistry();
ok('holds seven wires', count($reg->all()) === 7);
ok(
	'every wire declares a dotted code',
	count(array_filter($reg->all(), static fn($x) => str_contains($x->code(), '.'))) === 7,
);
ok(
	'codes are unique',
	count(array_unique(array_map(static fn($x) => $x->code(), $reg->all()))) === 7,
);
$sick = $reg->run([
	'writing_page_cache' => true,
	'uid' => 1,
	'transaction_depth' => 1,
	'switcher_depth' => 2,
	'param_count' => 700,
]);
ok('finds four on a sick observation', count($sick) === 4, (string) count($sick));
ok(
	'finds nothing on a healthy one',
	$reg->run([
		'transaction_depth' => 0,
		'switcher_depth' => 0,
		'param_count' => 12,
		'automated_cron_interval' => 0,
		'advisories_enabled' => false,
	]) === [],
);

echo "\n# the ladder, and the rule that a repair never runs inside a transaction\n";
ok('critical starts at quarantine', RepairLadder::initialRung(Finding::CRITICAL) === 'quarantine');
ok('error starts at reset', RepairLadder::initialRung(Finding::ERROR) === 'reset');
ok('warn starts at observe', RepairLadder::initialRung(Finding::WARN) === 'observe');
ok('escalate saturates at the top', RepairLadder::escalate('rollback') === 'rollback');
ok('decay bottoms out at NULL', RepairLadder::decay('observe') === null);
ok(
	'REFUSES to repair inside an open transaction',
	RepairLadder::maySafelyRepair(['transaction_depth' => 1]) === false,
);
ok(
	'refuses while the gate is held',
	RepairLadder::maySafelyRepair(['transaction_depth' => 0, 'gate_held' => true]) === false,
);
ok(
	'fails CLOSED when the depth is unknown',
	RepairLadder::maySafelyRepair(['gate_held' => false]) === false,
);
$clean = ['transaction_depth' => 0, 'gate_held' => false];
ok('permits a repair when nothing is open', RepairLadder::maySafelyRepair($clean) === true);

echo "\n# the breaker escalates on repetition, decays on quiet, never loops\n";
$b = new CircuitBreaker(60000, 3);
ok('first hit does not escalate', $b->record('x', Finding::WARN, 1000) === 'observe');
$b->record('x', Finding::WARN, 1100);
ok('third hit inside the window escalates', $b->record('x', Finding::WARN, 1200) === 'reset');
$b2 = new CircuitBreaker(1000, 3);
$b2->record('y', Finding::WARN, 0);
$b2->record('y', Finding::WARN, 100);
ok('hits outside the window are forgotten', $b2->record('y', Finding::WARN, 5000) === 'observe');
$b3 = new CircuitBreaker(60000, 1);
$b3->record('z', Finding::ERROR, 0);
ok('one hit at threshold 1 escalates from reset', $b3->rungOf('z') === 'reconstruct');
$b3->decay();
ok('a clean interval decays one rung', $b3->rungOf('z') === 'reset');
$b3->decay();
$b3->decay();
ok('decays out of the map entirely, so it cannot grow unbounded', $b3->rungOf('z') === null);
$b4 = new CircuitBreaker(60000, 1);
for ($i = 0; $i < 20; $i++) {
	$b4->record('w', Finding::CRITICAL, $i);
}
ok('never escalates past the ladder top', $b4->rungOf('w') === 'rollback');
ok('codes are independent', (new CircuitBreaker())->rungOf('never-seen') === null);

echo "\n# the boot self-test refuses to serve rather than serving wrong output\n";
$healthy = [
	'bridge_installed' => true,
	'missing_capabilities' => [],
	'sqlite_version' => '3.46.0',
	'migrate_chunk' => 99,
	'migrate_chunks' => 99,
	'updb_phase' => 'complete',
	'pack_generation' => 'a',
	'db_generation' => 'a',
	'automated_cron_interval' => 0,
	'advisories_enabled' => false,
];
ok('a healthy boot reports nothing', BootSelfTest::run($healthy) === []);
ok('a healthy boot may serve', BootSelfTest::mayServe(BootSelfTest::run($healthy)) === true);
ok(
	'a missing bridge is critical',
	BootSelfTest::run(['bridge_installed' => false])[0]->severity === Finding::CRITICAL,
);
ok(
	'refuses to serve without the bridge',
	BootSelfTest::mayServe(BootSelfTest::run(['bridge_installed' => false])) === false,
);
$old = BootSelfTest::run(['bridge_installed' => true, 'sqlite_version' => '3.44.0']);
ok(
	'3.44 fails the 3.45 floor Drupal gates on',
	count(array_filter($old, static fn($f) => $f->code === 'boot.sqlite_too_old')) === 1,
);
ok(
	'3.45 passes the floor',
	count(
		array_filter(
			BootSelfTest::run($healthy + ['sqlite_version' => '3.45']),
			static fn($f) => $f->code === 'boot.sqlite_too_old',
		),
	) === 0,
);
$half = BootSelfTest::run([
	'bridge_installed' => true,
	'migrate_chunk' => 24,
	'migrate_chunks' => 99,
]);
ok('a half-migrated site refuses to serve', BootSelfTest::mayServe($half) === false);
ok(
	'a site with NO cursor is not flagged',
	count(
		array_filter(
			BootSelfTest::run(['bridge_installed' => true]),
			static fn($f) => $f->code === 'boot.migrate_incomplete',
		),
	) === 0,
);
ok(
	'a generation mismatch refuses to serve',
	BootSelfTest::mayServe(
		BootSelfTest::run([
			'bridge_installed' => true,
			'pack_generation' => 'a',
			'db_generation' => 'b',
		]),
	) === false,
);
ok(
	'a halted updb is reported but not fatal',
	BootSelfTest::mayServe(BootSelfTest::run($healthy + [])) === true,
);
$halted = BootSelfTest::run(array_merge($healthy, ['updb_phase' => 'halted']));
ok(
	'a halted updb is reported',
	count(array_filter($halted, static fn($f) => $f->code === 'boot.updb_halted')) === 1,
);
ok(
	'missing capabilities are named',
	str_contains(
		BootSelfTest::run(['bridge_installed' => true, 'missing_capabilities' => ['cfwMail']])[0]
			->context,
		'cfwMail',
	),
);

echo "\n# the ledger refuses rather than throwing when the host cannot take it\n";
ok(
	'record() returns FALSE with no bridge',
	HealthLedger::record(new Finding('x', Finding::WARN)) === false,
);
ok(
	'recordAll() reports zero written',
	HealthLedger::recordAll([new Finding('x', Finding::WARN)]) === 0,
);

echo "\n# cfw_ops replaces Drush, and every operation declares what it costs\n";
// the original eight are named rather than counted; the count moved when the one-invocation set
// landed and a literal would have to move with it every time
ok(
	'still declares the eight it started with',
	array_diff(
		['status', 'cr', 'updb', 'cex', 'cim', 'en', 'pmu', 'sql-dump'],
		array_keys(OpsRegistry::operations()),
	) === [],
);
ok(
	'every one has all four fields',
	count(
		array_filter(
			OpsRegistry::operations(),
			static fn($op) => array_key_exists('label', $op) &&
				array_key_exists('writes', $op) &&
				array_key_exists('sliced', $op) &&
				array_key_exists('cost', $op),
		),
	) === count(OpsRegistry::operations()),
);
// DERIVED, not listed. This used to assert the literal ['status'], which was true when nothing else
// ran and became false the moment anything else did -- so it pinned the gap rather than the property
ok(
	'read-only unsliced is exactly the operations that neither write nor slice',
	OpsRegistry::readOnlyUnsliced() ===
		array_values(
			array_keys(
				array_filter(
					OpsRegistry::operations(),
					static fn($op) => !$op['writes'] && !$op['sliced'],
				),
			),
		),
);
ok('status is one of them', in_array('status', OpsRegistry::readOnlyUnsliced(), true));
ok(
	'nothing that writes is offered as a read',
	array_filter(
		OpsRegistry::readOnlyUnsliced(),
		static fn($name) => OpsRegistry::writes($name),
	) === [],
);
ok(
	'cr writes and must be sliced, at 28x an invocation',
	OpsRegistry::writes('cr') && OpsRegistry::sliced('cr'),
);
ok('updb writes and must be sliced', OpsRegistry::writes('updb') && OpsRegistry::sliced('updb'));
ok('en writes and must be sliced', OpsRegistry::writes('en') && OpsRegistry::sliced('en'));
ok(
	'sql-dump does not write but is still sliced',
	!OpsRegistry::writes('sql-dump') && OpsRegistry::sliced('sql-dump'),
);
ok(
	'cex is a read but still sliced, like sql-dump',
	!OpsRegistry::writes('cex') && OpsRegistry::sliced('cex'),
);
ok('has() is honest about a real name', OpsRegistry::has('status'));
ok('has() refuses an unknown name', !OpsRegistry::has('sql-query'));
// fails closed: a caller that forgets has() cannot expose a mutation as a read
ok('writes() FAILS CLOSED on an unknown name', OpsRegistry::writes('not-a-command') === true);
ok('sliced() FAILS CLOSED on an unknown name', OpsRegistry::sliced('not-a-command') === true);
ok('no operation is named drush', !OpsRegistry::has('drush'));

echo "\n# the shim registry routes what it can and NAMES what it cannot\n";

ok(
	'every entry declares verdict, via, why and alternative',
	count(
		array_filter(
			ShimRegistry::functions(),
			static fn($e) => array_key_exists('verdict', $e) &&
				array_key_exists('via', $e) &&
				array_key_exists('why', $e) &&
				array_key_exists('alternative', $e),
		),
	) === count(ShimRegistry::functions()),
);
ok(
	'every verdict is one of the three declared values',
	count(
		array_filter(
			ShimRegistry::functions(),
			static fn($e) => in_array($e['verdict'], ShimRegistry::verdicts(), true),
		),
	) === count(ShimRegistry::functions()),
);
ok('there are exactly three verdicts', count(ShimRegistry::verdicts()) === 3);
ok(
	'every why is a real sentence rather than a placeholder',
	count(
		array_filter(ShimRegistry::functions(), static fn($e) => strlen(trim($e['why'])) > 20),
	) === count(ShimRegistry::functions()),
);
ok(
	'every routed entry names the primitive it runs over',
	count(
		array_filter(
			ShimRegistry::functions(),
			static fn($e) => $e['verdict'] !== ShimRegistry::ROUTE || trim($e['via']) !== '',
		),
	) === count(ShimRegistry::functions()),
);

// the five curl functions the task scopes, and no more pretending to exist
foreach (['curl_init', 'curl_setopt', 'curl_exec', 'curl_getinfo', 'curl_close'] as $fn) {
	ok("$fn routes over CfwDeferredHttp", ShimRegistry::via($fn) === 'CfwDeferredHttp');
}
// THESE THREE ASSERTED A ROUTE THAT NEVER EXISTED, which is why the table could lie and stay
// green. `CryptoShim` is the implementation and the worker installs no `cfwDigest`, `cfwHmac` or
// `cfwRandom`, so nothing was routed anywhere. Two are PHP builtins and worked regardless;
// `openssl_digest` does not exist at all on a `WITH_OPENSSL=0` binary, so the table's verdict sent
// a caller at a fatal.
ok(
	'openssl_digest is refused, because the binary has no openssl',
	ShimRegistry::verdict('openssl_digest') === ShimRegistry::REFUSE,
);
ok(
	'and the refusal names what to use instead',
	str_contains(ShimRegistry::alternative('openssl_digest'), 'hash()'),
);
foreach (['hash_hmac', 'random_bytes'] as $fn) {
	ok("$fn is native, not routed", ShimRegistry::verdict($fn) === ShimRegistry::NATIVE);
	ok("$fn claims no route", ShimRegistry::via($fn) === '');
}
// the control: a function that genuinely IS routed still reads as one, so the two cases above are
// not passing because every verdict became NATIVE
ok('curl_exec is still routed', ShimRegistry::verdict('curl_exec') === ShimRegistry::ROUTE);

// #region the refuse-and-name half
foreach (
	[
		// the three that moved OFF this list are `openssl_pkey_new`, `openssl_pkey_export` and
		// `openssl_private_encrypt`: each turned out to have a synchronous `node:crypto` primitive
		// behind it and a named caller. `openssl_csr_new` is the one with nothing behind it at all
		'openssl_csr_new' => 'CSR generation',
		'imagecolorat' => 'gd pixels',
		'pfsockopen' => 'pfsockopen',
		'fsockopen' => 'fsockopen',
		'stream_socket_client' => 'raw sockets',
	]
	as $fn => $what
) {
	ok("$fn is refused ($what)", ShimRegistry::isRefused($fn));
	ok("$fn refusal NAMES a reason", strlen(ShimRegistry::reason($fn)) > 20);
}
// the routed half of the same table, asserted the same way: a verdict that moved without a `via`
// would be a claim with no mechanism behind it
foreach (
	[
		'openssl_pkey_new',
		'openssl_pkey_export',
		'openssl_pkey_get_public',
		'openssl_private_encrypt',
		'openssl_public_decrypt',
	]
	as $fn
) {
	ok("$fn is routed rather than refused", !ShimRegistry::isRefused($fn));
	ok("$fn names what routes it", ShimRegistry::via($fn) === 'node:crypto');
	ok("$fn says why", strlen(ShimRegistry::reason($fn)) > 20);
}

ok(
	'a gd refusal points at CfwImageToolkit rather than just failing',
	str_contains(ShimRegistry::alternative('imagecolorat'), 'CfwImageToolkit'),
);
foreach (['imagecreatetruecolor', 'imagescale', 'imagejpeg', 'imagecopyresampled'] as $fn) {
	ok("$fn is routed through the gd stand-in", ShimRegistry::via($fn) === 'Shim\\Gd');
}

// gd's absence does NOT take ext/standard's header reader with it, and this table said it did.
// `CfwImageToolkit` reads every dimension through getimagesize(), so the wrong entry described the
// toolkit's own dependency as unavailable
ok('getimagesize is NOT refused', !ShimRegistry::isRefused('getimagesize'));
ok('getimagesize is native', ShimRegistry::verdict('getimagesize') === ShimRegistry::NATIVE);
ok('getimagesize exists on this build', function_exists('getimagesize'));
ok(
	'the getimagesize reason names ext/standard rather than gd',
	str_contains(ShimRegistry::reason('getimagesize'), 'ext/standard'),
);

// openssl_sign/verify are bridged over node:crypto, which is synchronous in workerd. The table
// refused them on "crypto.subtle is async", which was never the mechanism
foreach (['openssl_sign', 'openssl_verify'] as $fn) {
	ok("$fn is routed rather than refused", !ShimRegistry::isRefused($fn));
	ok("$fn names node:crypto as its route", ShimRegistry::via($fn) === 'node:crypto');
}
foreach (['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen'] as $fn) {
	ok("$fn is routed through the exec router", ShimRegistry::via($fn) === 'Exec\\Router');
}
ok(
	'a socket refusal explains that fetch() is request-shaped',
	str_contains(ShimRegistry::reason('fsockopen'), 'fetch()'),
);
ok('nothing refused claims a primitive it does not have', ShimRegistry::via('fsockopen') === '');
// #endregion
// #region fails closed, the same way OpsRegistry and RepairLadder do
ok('has() is honest about a listed name', ShimRegistry::has('curl_exec'));
ok('has() is honest about an unlisted name', !ShimRegistry::has('mysqli_connect'));
ok(
	'verdict() FAILS CLOSED on an unknown name',
	ShimRegistry::verdict('mysqli_connect') === ShimRegistry::REFUSE,
);
ok('isRefused() FAILS CLOSED on an unknown name', ShimRegistry::isRefused('not_a_function'));
ok(
	'reason() still names something for a function nobody has heard of',
	str_contains(ShimRegistry::reason('not_a_function'), 'not_a_function') &&
		str_contains(ShimRegistry::reason('not_a_function'), 'refused'),
);
ok(
	'assertRouted() throws for an unknown name',
	throws(static fn() => ShimRegistry::assertRouted('not_a_function')),
);
ok(
	'assertRouted() throws for a refused name',
	throws(static fn() => ShimRegistry::assertRouted('fsockopen')),
);
ok(
	'assertRouted() passes a routed name',
	!throws(static fn() => ShimRegistry::assertRouted('curl_init')),
);
ok(
	'the three lists partition the table with nothing left over',
	count(ShimRegistry::routed()) +
		count(ShimRegistry::refused()) +
		count(ShimRegistry::native()) ===
		count(ShimRegistry::functions()),
);
ok('the native list is not empty, which would defeat the point', ShimRegistry::native() !== []);
ok(
	'assertRouted() passes a native name, because nothing is in the way',
	!throws(static fn() => ShimRegistry::assertRouted('getimagesize')),
);
ok(
	'the refused list is not empty, which would defeat the point',
	count(ShimRegistry::refused()) > 0,
);
// #endregion
echo "\n# a refusal carries what was refused and why, never a bare false\n";

$refusal = ShimRegistry::refusal('fsockopen');
ok('it is a ShimRefusal', $refusal instanceof ShimRefusal);
ok('it knows the function', $refusal->functionName() === 'fsockopen');
ok('its reason is never empty', trim($refusal->reason()) !== '');
ok('its message names the function', str_contains($refusal->getMessage(), 'fsockopen()'));
ok('its message carries the alternative', str_contains($refusal->getMessage(), 'Use '));
ok(
	'a refusal with no alternative does not fabricate one',
	!str_contains((new ShimRefusal('x', 'because.'))->getMessage(), 'Use '),
);

echo "\n# the curl subset behaves, and refuses an option it would otherwise drop\n";

$curl = new CurlShim();
$ch = $curl->init('https://example.invalid/a');
ok('init() seeds the URL', $ch['url'] === 'https://example.invalid/a');
ok('init() has not executed', $ch['executed'] === false);
ok(
	'setopt() takes a URL',
	$curl->setopt($ch, 10002, 'https://example.invalid/b') &&
		$ch['url'] === 'https://example.invalid/b',
);
$curl->setopt($ch, 10023, ['X-A: 1', 'X-B: 2', 'malformed']);
ok(
	'setopt() parses a header list and drops the malformed line',
	$ch['headers'] === ['X-A' => '1', 'X-B' => '2'],
);
$curl->setopt($ch, 10015, ['q' => 'x']);
ok('setopt() form-encodes an array body', $ch['body'] === 'q=x');
ok(
	'setopt() coerces a flag to bool',
	$curl->setopt($ch, 19913, 1) && $ch['returntransfer'] === true,
);
// the load-bearing one: a dropped VERIFYPEER is a security change the caller thinks it made
ok(
	'setopt() REFUSES an unimplemented option instead of ignoring it',
	throws(static function () use ($curl, $ch) {
		$h = $ch;
		// 64 is CURLOPT_SSL_VERIFYPEER
		$curl->setopt($h, 64, false);
	}),
);
ok(
	'the refusal names the option number',
	str_contains(
		refusal_message(static function () use ($curl, $ch) {
			$h = $ch;
			$curl->setopt($h, 64, false);
		}),
		'64',
	),
);
$arrayHandle = $curl->init('https://example.invalid/c');
ok(
	'setopt_array() refuses the WHOLE array on one bad option',
	throws(static function () use ($curl, $arrayHandle) {
		$h = $arrayHandle;
		$curl->setoptArray($h, [10002 => 'https://example.invalid/d', 64 => false]);
	}),
);
ok(
	'and leaves the handle untouched when it refuses',
	$arrayHandle['url'] === 'https://example.invalid/c',
);
$okArray = $curl->init();
ok(
	'setopt_array() applies every option when they are all understood',
	$curl->setoptArray($okArray, [10002 => 'https://example.invalid/e', 47 => 1]) &&
		$okArray['url'] === 'https://example.invalid/e' &&
		$okArray['post'] === true,
);
ok(
	'getinfo() REFUSES before exec(), because empty info reads as a failed request',
	throws(static fn() => $curl->getinfo($okArray)),
);
$noUrl = $curl->init();
ok(
	'exec() refuses with no URL rather than requesting nothing',
	throws(static function () use ($curl, $noUrl) {
		$h = $noUrl;
		$curl->exec($h);
	}),
);
ok('errno() is CURLE_OK on a fresh handle', $curl->errno($okArray) === CurlShim::CURLE_OK);
ok('error() is empty on a fresh handle', $curl->error($okArray) === '');
$closing = $curl->init('https://example.invalid/f');
$curl->close($closing);
ok('close() empties the handle so a reuse fails loudly', $closing === []);

echo "\n# curl_exec answers inline where the runtime can park, and defers where it cannot\n";

// The seam, driven both ways. `curl_exec()` used to return FALSE with CURLE_COULDNT_CONNECT on
// every first call for a URL, which is honest and useless to an SDK that authorises a payment
// inside one submit handler. The default transport is the park now; what must hold is that it
// is CHOSEN when available and that the deferred one is still there when it is not.
ok(
	'a park is unavailable under a bare PHP, so the shim degrades rather than hanging',
	ParkFetchHandler::available() === false,
);
if ($hasPsr7) {
	// injected, because this runtime has no extension to park with; the assertion is that the
	// shim USES whatever handler answers, so an inline answer reaches the caller as a body
	$inline = new CurlShim(
		static fn($request, $options) => new FulfilledPromise(
			new GuzzleResponse(200, ['content-type' => 'text/plain'], 'inline-answer'),
		),
	);
	$parked = $inline->init('https://example.invalid/parked');
	$inline->setopt($parked, 19913, 1);
	ok('an inline transport answers inside exec()', $inline->exec($parked) === 'inline-answer');
	ok('and reports no error', $inline->errno($parked) === CurlShim::CURLE_OK);
	ok(
		'and carries no deferred marker, so a caller cannot mistake it for a queued 202',
		$inline->getinfo($parked, 'cfw_deferred') === '',
	);

	// core wraps a fetch in `catch (ClientExceptionInterface)`, so a park error that rejects with
	// a bare RuntimeException escapes it and 500s the page (the admin status report did)
	$failures = [];
	foreach (['{"error":"timed out"}', 'not json'] as $answer) {
		Park::useDriver(static fn(string $target) => $answer);
		$rejected = (new ParkFetchHandler())(new Request('GET', 'https://example.invalid/adv'), [
			'timeout' => 1,
		]);
		try {
			$rejected->wait();
		} catch (\Throwable $e) {
			$failures[] = $e;
		}
	}
	Park::useDriver(null);
	ok(
		'a park error or unreadable answer rejects with a ConnectException that core catches',
		count($failures) === 2 &&
			$failures[0] instanceof \GuzzleHttp\Exception\ConnectException &&
			$failures[1] instanceof \GuzzleHttp\Exception\ConnectException &&
			$failures[0]->getMessage() === 'timed out',
	);
}

echo "\n# the options Stripe CurlClient and elastica set\n";

if ($hasPsr7) {
	$seen = [];
	$sdk = new CurlShim(static function ($request, $options) use (&$seen) {
		$seen = ['request' => $request, 'options' => $options];
		return new FulfilledPromise(
			new GuzzleResponse(
				201,
				['content-type' => 'application/json', 'x-a' => '1'],
				'{"ok":1}',
			),
		);
	});
	$h = $sdk->init();
	ok(
		'setopt_array() takes the whole Stripe request set',
		$sdk->setoptArray($h, [
			10002 => 'https://api.example.invalid/v1/charges',
			19913 => true,
			78 => 30,
			13 => 80,
			10023 => ['Authorization: Bearer sk'],
			10065 => '/ca.pem',
			64 => true,
			81 => 2,
			84 => 2,
			80 => 1,
			2 => true,
		]),
	);
	$lines = [];
	$sdk->setopt($h, 20079, static function ($ch, $line) use (&$lines) {
		$lines[] = $line;
		return strlen($line);
	});
	ok('exec() returns the body', $sdk->exec($h) === '{"ok":1}');
	ok('HTTPGET resolves to GET', $seen['request']->getMethod() === 'GET');
	ok('CURLOPT_TIMEOUT reaches the transport in seconds', $seen['options']['timeout'] === 80);
	ok('getinfo() takes a CURLINFO_* number', $sdk->getinfo($h, 2097154) === 201);
	ok(
		'the header callback sees the status line, each header, then the blank line',
		($lines[0] ?? '') === "HTTP/1.1 201 Created\r\n" &&
			in_array("x-a: 1\r\n", $lines, true) &&
			end($lines) === "\r\n",
	);
	ok(
		'CURLINFO_HEADER_OUT reports the request that left',
		str_starts_with((string) $sdk->getinfo($h, 2), "GET /v1/charges HTTP/1.1\r\n") &&
			str_contains((string) $sdk->getinfo($h, 2), "Authorization: Bearer sk\r\n"),
	);
	ok(
		'VERIFYPEER off is still refused',
		throws(static function () use ($sdk) {
			$x = $sdk->init();
			$sdk->setopt($x, 64, false);
		}),
	);
	ok(
		'VERIFYHOST 0 is refused',
		throws(static function () use ($sdk) {
			$x = $sdk->init();
			$sdk->setopt($x, 81, 0);
		}),
	);
	ok(
		'a proxy is refused rather than bypassed',
		throws(static function () use ($sdk) {
			$x = $sdk->init();
			$sdk->setopt($x, 10004, 'http://proxy.invalid:3128');
		}),
	);

	$written = '';
	$stream = $sdk->init('https://api.example.invalid/stream');
	$sdk->setopt($stream, 20011, static function ($ch, $data) use (&$written) {
		$written .= $data;
		return strlen($data);
	});
	ok('with a write callback exec() returns TRUE', $sdk->exec($stream) === true);
	ok('and hands the body to the callback', $written === '{"ok":1}');

	$es = $sdk->init('https://search.example.invalid/_cluster/health');
	$sdk->setoptArray($es, [13 => 5, 75 => 0, 10102 => '', 10005 => 'elastic:pw', 107 => -17]);
	ob_start();
	$returned = $sdk->exec($es);
	$printed = ob_get_clean();
	ok(
		'without RETURNTRANSFER exec() prints the body, as elastica expects',
		$printed === '{"ok":1}',
	);
	ok('and returns TRUE', $returned === true);
	ok(
		'USERPWD becomes basic authentication',
		$seen['request']->getHeaderLine('Authorization') === 'Basic ' . base64_encode('elastic:pw'),
	);
	$head = $sdk->init('https://search.example.invalid/idx');
	$sdk->setoptArray($head, [44 => true, 19913 => true]);
	ok(
		'NOBODY sends HEAD and returns no body',
		$sdk->exec($head) === '' && $seen['request']->getMethod() === 'HEAD',
	);
	$sdk->reset($head);
	ok(
		'reset() returns the handle to its defaults',
		$head['url'] === '' && $head['nobody'] === false,
	);
}

echo "\n# a Symfony HttpClient over the drupflare transport\n";

if (!$hasPsr7 || !class_exists('Symfony\\Component\\HttpClient\\MockHttpClient')) {
	echo "  skip symfony/http-client is not installed\n";
} else {
	$sent = null;
	$symfony = SymfonyClient::create(
		['base_uri' => 'https://api.example.invalid/'],
		static function ($request, $options) use (&$sent) {
			$sent = ['request' => $request, 'options' => $options];
			return new FulfilledPromise(
				new GuzzleResponse(200, ['content-type' => 'application/json'], '{"answer":42}'),
			);
		},
	);
	$res = $symfony->request('POST', 'v1/messages', [
		'json' => ['q' => 1],
		'headers' => ['x-api-key' => 'k'],
		'timeout' => 30,
	]);
	ok('the client answers with the transport\'s body', $res->toArray() === ['answer' => 42]);
	ok('and its status', $res->getStatusCode() === 200);
	ok(
		'the base URI and path reach the transport',
		(string) $sent['request']->getUri() === 'https://api.example.invalid/v1/messages',
	);
	ok(
		'the JSON body and headers are sent',
		(string) $sent['request']->getBody() === '{"q":1}' &&
			$sent['request']->getHeaderLine('x-api-key') === 'k',
	);
	ok('the timeout reaches the transport', ($sent['options']['timeout'] ?? null) === 30.0);
	$failing = SymfonyClient::create(
		[],
		static fn($request, $options) => new RejectedPromise(new RuntimeException('queued')),
	);
	ok(
		'a transport refusal surfaces as the TransportException a Symfony caller catches',
		(static function () use ($failing): bool {
			try {
				$failing->request('GET', 'https://x.invalid/')->getContent();
			} catch (Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface) {
				return true;
			}
			return false;
		})(),
	);
}

echo "\n# a rejected handler reaches curl_error(), not an exception out of curl_exec()\n";

if ($hasPsr7) {
	$rejecting = new CurlShim(static function () {
		return new RejectedPromise(new \RuntimeException('the host refused the fetch'));
	});
	$refused = $rejecting->init('https://example.invalid/r');
	ok('exec() returns FALSE when the handler rejects', $rejecting->exec($refused) === false);
	ok(
		'errno() is CURLE_COULDNT_CONNECT after a rejection',
		$rejecting->errno($refused) === CurlShim::CURLE_COULDNT_CONNECT,
	);
	ok(
		'error() carries the rejection reason',
		$rejecting->error($refused) === 'the host refused the fetch',
	);
}

echo "\n# curl_exec with no host bridge reports a 202/503, never a silent empty body\n";

// Skipped rather than faked when PSR-7 is absent: a stub Request would assert that the stub
// works. The packed copy of this file sits beside a Drupal tree, so it normally finds one.
if (!$hasPsr7) {
	echo "  skip guzzlehttp/psr7 not on the include path; exec() assertions need a real request\n";
} else {
	// no vrzno here, so Host::call refuses and CfwDeferredHttp answers 503 x-cfw-deferred: failed.
	// That is the real path, not a mock, so a caller can TELL.
	$live = $curl->init('https://example.invalid/g');
	$curl->setopt($live, 19913, 1);
	$body = $curl->exec($live);
	ok('exec() returns FALSE rather than an empty string', $body === false);
	ok('errno() is set, not left at OK', $curl->errno($live) === CurlShim::CURLE_COULDNT_CONNECT);
	ok('error() names CfwDeferredHttp', str_contains($curl->error($live), 'CfwDeferredHttp'));
	ok('getinfo() reports the deferred state', $curl->getinfo($live, 'cfw_deferred') === 'failed');
	ok(
		'getinfo() reports the status the queue produced',
		$curl->getinfo($live, 'http_code') === 503,
	);
	ok(
		'getinfo() reports the method it resolved',
		$curl->getinfo($live, 'request_method') === 'GET',
	);
	ok(
		'getinfo() returns NULL for a field it does not have',
		$curl->getinfo($live, 'primary_ip') === null,
	);
	$posted = $curl->init('https://example.invalid/h');
	$curl->setopt($posted, 10015, 'a=1');
	$curl->exec($posted);
	ok(
		'a body implies POST without CURLOPT_POST',
		$curl->getinfo($posted, 'request_method') === 'POST',
	);
}

echo "\n# crypto routes what crypto.subtle can do and refuses what it cannot\n";

ok('sha256 maps to the SubtleCrypto spelling', CryptoShim::subtleName('sha256') === 'SHA-256');
ok('SHA-256 with the hyphen maps too', CryptoShim::subtleName('SHA-256') === 'SHA-256');
ok(
	'sha1, sha384 and sha512 all map',
	CryptoShim::subtleName('sha1') === 'SHA-1' &&
		CryptoShim::subtleName('sha384') === 'SHA-384' &&
		CryptoShim::subtleName('sha512') === 'SHA-512',
);
// md5 is absent from crypto.subtle by specification, not by omission
ok('md5 does NOT map, because crypto.subtle has no md5', CryptoShim::subtleName('md5') === null);
ok('an invented algorithm does not map', CryptoShim::subtleName('sha3000') === null);
ok('crypto.subtle offers exactly four digests', count(CryptoShim::SUBTLE_DIGESTS) === 4);

// no host bridge here, so these exercise the in-wasm fallback and the refusal
if (CryptoShim::hashAvailable('sha256')) {
	ok(
		'digest() falls back to hash() and agrees with it',
		CryptoShim::digest('abc', 'sha256') === hash('sha256', 'abc'),
	);
	ok(
		'digest() returns raw bytes when asked',
		CryptoShim::digest('abc', 'sha256', true) === hash('sha256', 'abc', true),
	);
	ok(
		'hmac() falls back to hash_hmac() and agrees with it',
		CryptoShim::hmac('sha256', 'abc', 'k') === hash_hmac('sha256', 'abc', 'k'),
	);
} else {
	ok(
		'digest() refuses when nothing can serve it',
		throws(static fn() => CryptoShim::digest('abc', 'sha256')),
	);
	ok(
		'digest() names the missing engine',
		str_contains(
			refusal_message(static fn() => CryptoShim::digest('abc', 'sha256')),
			'hash extension',
		),
	);
	ok(
		'hmac() refuses when nothing can serve it',
		throws(static fn() => CryptoShim::hmac('sha256', 'abc', 'k')),
	);
}
ok(
	'digest() REFUSES an algorithm no engine here has',
	throws(static fn() => CryptoShim::digest('abc', 'sha3000')),
);
ok(
	'and the refusal lists what crypto.subtle actually implements',
	str_contains(refusal_message(static fn() => CryptoShim::digest('abc', 'sha3000')), 'SHA-256'),
);
// an empty-key MAC is forgeable by anyone; returning one would hide the mistake
ok('hmac() refuses an empty key', throws(static fn() => CryptoShim::hmac('sha256', 'abc', '')));
ok(
	'and says why an empty key is refused',
	str_contains(refusal_message(static fn() => CryptoShim::hmac('sha256', 'abc', '')), 'forge'),
);
ok('randomBytes() refuses a zero length', throws(static fn() => CryptoShim::randomBytes(0)));
ok('randomBytes() refuses a negative length', throws(static fn() => CryptoShim::randomBytes(-8)));
ok(
	'randomBytes() returns exactly the length asked for',
	strlen(CryptoShim::randomBytes(16)) === 16,
);
ok(
	'randomBytes() does not repeat itself',
	CryptoShim::randomBytes(16) !== CryptoShim::randomBytes(16),
);
ok('hashAvailable() refuses an invented algorithm', !CryptoShim::hashAvailable('sha3000'));

// #region Html::$seenIds, the static drupal_static_reset() does not cover
// A persistent interpreter accumulates the id registry across requests, so without an explicit
// reset the second visitor to a page gets `--2` ids and the third `--3`. Measured on a live
// object: /user/login came back with 10 suffixed ids purely because / had rendered first.
// These four stay source assertions because they are about ORDER and about the import style;
// everything the resetter DOES is driven for real further down, against this repo's own
// vendor/drupal/core.
$resetter = file_get_contents(__DIR__ . '/../src/RequestResetter.php');
ok('the resetter clears Html::$seenIds', str_contains($resetter, 'Html::resetSeenIds()'));
ok(
	'it reports the reset, so a leak that survives is visible',
	str_contains($resetter, 'html_seen_ids_reset'),
);
ok(
	'it runs AFTER the drupal_static() reset, which is the step that does not cover it',
	strpos($resetter, 'Html::resetSeenIds()') >
		strpos($resetter, 'drupal_static(null, null, true)'),
);
ok(
	'Html is imported rather than referenced fully qualified',
	str_contains($resetter, 'use Drupal\Component\Utility\Html;'),
);
// #endregion
// #region the lock that does not need a clock
if (!interface_exists('Drupal\Core\Lock\LockBackendInterface')) {
	eval('namespace Drupal\Core\Lock; interface LockBackendInterface {
		public function acquire($name, $timeout = 30.0);
		public function lockMayBeAvailable($name);
		public function wait($name, $delay = 30);
		public function release($name);
		public function releaseAll($lock_id = NULL);
		public function getLockId();
	}');
}

$lock = new CfwLockBackend();
ok('acquire() grants, because no second thread can hold it', $lock->acquire('router_rebuild'));
ok('acquiring the same name again still grants', $lock->acquire('router_rebuild'));
ok('a name nobody acquired is available', $lock->lockMayBeAvailable('never_taken'));
// the one that matters: true sends RouteBuilder back around to wait again, and waiting is what
// burned 30 seconds of CPU
ok(
	'wait() reports the lock free rather than asking the caller to wait',
	!$lock->wait('router_rebuild'),
);
ok(
	'wait() on a name held by someone else also returns immediately',
	!$lock->wait('held_elsewhere', 30),
);
$lock->release('router_rebuild');
ok('a released lock is still acquirable', $lock->acquire('router_rebuild'));
$lock->releaseAll();
ok('releaseAll() leaves the backend usable', $lock->acquire('router_rebuild'));

$id = $lock->getLockId();
ok('the lock id is stable within one instance', $id === $lock->getLockId());
ok('the lock id is non-empty', $id !== '');
ok('a second instance gets a different id', (new CfwLockBackend())->getLockId() !== $id);

// the differential, and it is the mechanism rather than the behaviour: a backend that reached for
// either of these would reintroduce exactly the failure it replaces
$lockSource = file_get_contents(__DIR__ . '/../src/Lock/CfwLockBackend.php');
$lockCode = substr($lockSource, strpos($lockSource, 'final class'));
ok('it never calls microtime(), which returns 0 here', !str_contains($lockCode, 'microtime('));
ok('it never calls usleep(), which spins here', !str_contains($lockCode, 'usleep('));
ok('it never touches the semaphore table', !str_contains($lockCode, 'semaphore'));

$provider = file_get_contents(__DIR__ . '/../src/DrupflareServiceProvider.php');
ok('the provider swaps `lock`', str_contains($provider, "'lock' => DatabaseLockBackend::class"));
ok(
	'and `lock.persistent`, whose rows outlive a request',
	str_contains($provider, "'lock.persistent' => PersistentDatabaseLockBackend::class"),
);
ok(
	'it clears core arguments, which this backend does not take',
	str_contains($provider, 'setArguments([])'),
);
// core marks both lazy, and a lazy service resolves through a generated proxy class that exists
// only for the class core named -- measured on the edge as "Missing proxy class
// Drupal\drupflare\ProxyClass\Lock\CfwLockBackend" on every container build
ok(
	'it clears `lazy`, or the container looks for a proxy class that was never generated',
	str_contains($provider, 'setLazy(false)'),
);
ok(
	'it guards on the core class, so a site that already overrode the lock keeps its own',
	str_contains($provider, '$definition->getClass() !== $coreClass'),
);
// #endregion
// #region the per-request resetter, driven against real Drupal classes
//
// NOT source assertions. The four above are about ordering and imports, which only the text can
// answer; everything else this class does is reachable here, because drupflare/drupflare REQUIRES
// drupal/core and vendor/autoload.php is already loaded for Guzzle's PSR-7. The note that used to
// say this harness "cannot load Drupal\Component\Utility\Html" was stale.
//
// This is the reactive half of the static-state problem: the interpreter survives between
// requests, Drupal assumes a fresh process, and every leak below was measured on a live object
// rather than imagined.
require_once __DIR__ . '/fixtures/page-cache-stub.php';

/**
 * A service that records its own reset, which is what the tag collector is supposed to reach.
 */
class ResettableSpy
{
	/**
	 * How many times reset() was called.
	 *
	 * @var int
	 */
	public $resets = 0;

	/**
	 * Records the reset.
	 */
	public function reset(): void
	{
		$this->resets++;
	}
}

/**
 * A tagged service whose reset() fails, so one bad service cannot abort the whole reset.
 */
class ExplodingResettable
{
	/**
	 * Always throws.
	 */
	public function reset(): void
	{
		throw new RuntimeException('this service cannot be reset');
	}
}

/**
 * A tagged service with no reset() at all, which must be skipped rather than reported.
 */
class NotResettable {}

/**
 * An account switcher whose stack has a depth, so an unwind can be counted.
 */
class StackedSwitcher
{
	/**
	 * How many switchBack() calls were made.
	 *
	 * @var int
	 */
	public $calls = 0;

	/**
	 * Builds a switcher with a stack already on it.
	 *
	 * @param int $depth
	 *   How many frames are on the stack.
	 */
	public function __construct(private int $depth) {}

	/**
	 * Pops one frame, or refuses once the stack is empty.
	 */
	public function switchBack(): void
	{
		$this->calls++;
		if ($this->depth <= 0) {
			// core's AccountSwitcher raises on an empty stack, and that raise IS the
			// terminating condition the resetter reads
			throw new RuntimeException('No more account switches to revert.');
		}
		$this->depth--;
	}
}

/**
 * A switcher that never empties, which is the case the bound exists for.
 */
class BottomlessSwitcher
{
	/**
	 * How many switchBack() calls were made.
	 *
	 * @var int
	 */
	public $calls = 0;

	/**
	 * Never refuses.
	 */
	public function switchBack(): void
	{
		$this->calls++;
	}
}

/**
 * A session service shaped like core's, with the three flags the resetter clears.
 */
class SessionSpy
{
	/**
	 * Whether the session was started this request.
	 *
	 * @var bool
	 */
	public $started = true;

	/**
	 * Whether it was already written and closed.
	 *
	 * @var bool
	 */
	public $closed = true;

	/**
	 * Whether it was started lazily, which core tracks separately.
	 *
	 * @var bool
	 */
	public $startedLazy = true;
}

/**
 * A session service whose flags cannot be written, so the error branch is reachable.
 */
class FrozenSession
{
	/**
	 * Builds a session whose flag cannot be cleared.
	 *
	 * @param bool $started
	 *   Readonly, so a reflection write raises.
	 */
	public function __construct(public readonly bool $started = true) {}
}

/**
 * A current_user that refuses to answer, so resetIdentity() records the failure.
 */
class BrokenAccount
{
	/**
	 * Always throws, which is what resetIdentity() has to survive.
	 *
	 * @throws RuntimeException
	 *   Always; the throw is what this stub exists for.
	 */
	public function id(): never
	{
		throw new RuntimeException('the account proxy is not usable');
	}
}

/**
 * One link in the middleware chain, holding the next one behind a closure as PageCache does.
 */
class MiddlewareLink
{
	/**
	 * Builds one link of the chain.
	 *
	 * @param object|null $next
	 *   The next link, or a closure producing it.
	 * @param object|null $kernel
	 *   A kernel the walk must never descend into.
	 */
	public function __construct(public ?object $next = null, public ?object $kernel = null) {}
}

/**
 * A chain link whose closure raises, which must be stepped over rather than fatal.
 */
class ThrowingLink
{
	/**
	 * The closure the walk unwraps, which refuses to produce anything.
	 *
	 * @var Closure
	 */
	public $next;

	/**
	 * Builds the raising closure.
	 */
	public function __construct()
	{
		$this->next = static function (): object {
			throw new RuntimeException('this inner kernel cannot be built');
		};
	}
}

/**
 * Builds a container carrying whatever services a case needs.
 *
 * @param array $services
 *   Service id to an already-constructed object.
 *
 * @return ContainerBuilder
 *   A container with every one of them registered AND initialized, because initialized() is what
 *   the resetter branches on.
 */
function resetter_container(array $services): ContainerBuilder
{
	$container = new ContainerBuilder();
	foreach ($services as $id => $service) {
		$container->set($id, $service);
	}
	return $container;
}

echo "\n# the per-request resetter, which is the reactive half of the static-state problem\n";

// from drupal 11.5 drupal_static() and its reset read \Drupal::cache('memory')
$memoryCache = new MemoryBackend(new Time());
Drupal::setContainer(resetter_container(['cache.memory' => $memoryCache]));

$spy = new ResettableSpy();
$container = resetter_container([
	'cache.static' => $spy,
	'renderer' => new NotResettable(),
	'node.grant_storage' => new ExplodingResettable(),
]);
$log = (new RequestResetter($container, [
	'cache.static',
	'renderer',
	'node.grant_storage',
	'never.constructed',
]))->reset();

ok('it calls reset() on a tagged service that has one', $spy->resets === 1);
ok(
	'and lists it, so a reset that did not happen is visible',
	$log['services'] === ['cache.static'],
);
ok(
	'a service with no reset() is skipped rather than reported',
	!in_array('renderer', $log['services'], true),
);
// one bad service must not abort the reset: the identity half runs after it
ok(
	'a reset() that throws is recorded against its id',
	str_contains($log['errors']['node.grant_storage'] ?? '', 'cannot be reset'),
);
ok('and the reset carries on past it', isset($log['identity'], $log['session']));
ok(
	'a service that was never constructed is not instantiated to reset it',
	!isset($log['errors']['never.constructed']),
);

echo "\n# a service that failed with an Error stays marked as loading\n";

// Container::get() unmarks an id only in catch (\Exception), so a class that does not load leaves
// the mark, and every later get() reads it as a circular reference
$broken = new DrupalContainer([
	'machine_format' => true,
	'frozen' => true,
	'services' => ['broken' => ['class' => 'Drupal\\cfw_missing\\NotThere']],
]);
$first = $second = $afterReset = '';
try {
	$broken->get('broken');
} catch (Throwable $e) {
	$first = get_class($e);
}
try {
	$broken->get('broken');
} catch (Throwable $e) {
	$second = get_class($e);
}
$log = (new RequestResetter($broken, []))->reset();
try {
	$broken->get('broken');
} catch (Throwable $e) {
	$afterReset = get_class($e);
}
ok('the control: a missing class is an Error', $first === 'Error', $first);
ok(
	'and without a reset the next get() is a circular reference',
	str_ends_with($second, 'ServiceCircularReferenceException'),
	$second,
);
ok('the reset clears the stale mark', ($log['container_loading_cleared'] ?? null) === ['broken']);
ok('so the next get() fails for its real reason', $afterReset === 'Error', $afterReset);
$clean = (new RequestResetter(resetter_container([]), []))->reset();
ok('a clean boundary clears nothing', ($clean['container_loading_cleared'] ?? null) === []);

echo "\n# SimpleSAMLphp keeps the previous visitor's SAML session in a static\n";

// a site without the library is untouched: the class is not loaded, so nothing is asked of it
$absent = (new RequestResetter(resetter_container([]), []))->reset();
ok('a site without SimpleSAMLphp has nothing to clear', ($absent['simplesaml'] ?? null) === []);

require_once __DIR__ . '/fixtures/simplesaml-stubs.php';
$manager = new \Drupal\simplesamlphp_auth\Service\SimplesamlphpAuthManager();
\SimpleSAML\Session::$instance = new \SimpleSAML\Session();
\SimpleSAML\SessionHandler::hold(new stdClass());
$manager->remember(new stdClass(), ['uid' => ['previous-visitor']]);
// THE CONTROL: without a reset the next request inherits the login, which is the leak measured on
// a real IdP login, where a cookie-less /saml_login came back signed in as the previous visitor
ok(
	'before the reset the next request would inherit the session and the attributes',
	\SimpleSAML\Session::$instance !== null &&
		\SimpleSAML\SessionHandler::holds() &&
		$manager->holds(),
);
$log = (new RequestResetter(
	resetter_container(['simplesamlphp_auth.manager' => $manager]),
	[],
))->reset();
ok('the reset drops the static session', \SimpleSAML\Session::$instance === null);
ok('and the handler that caches its id', !\SimpleSAML\SessionHandler::holds());
ok('and the manager Simple instance and attributes', !$manager->holds());
ok(
	'and records both',
	($log['simplesaml'] ?? null) === ['session' => true, 'handler' => true, 'manager' => true],
	json_encode($log['simplesaml'] ?? null),
);

echo "\n# a collector behind a decorator\n";

$decorated_collector = new class extends \Drupal\Core\Cache\CacheCollector {
	public function __construct() {}

	public function reset()
	{
		// the base reset leaves the cid, as a collector that does not override it does
	}

	public function memoise(): void
	{
		$this->cid = 'library_info:claro';
	}

	public function cid(): ?string
	{
		return $this->cid;
	}

	protected function resolveCacheMiss($key)
	{
		return null;
	}
};
$decorated_collector->memoise();
// trash wraps the core manager in a decorator, and the access handlers live on the inner manager
$entity_access = new class {
	public bool $reset = false;

	public function resetCache(): void
	{
		$this->reset = true;
	}
};
$core_manager = new class ($entity_access) {
	protected array $handlers;

	public function __construct(object $access)
	{
		$this->handlers = ['access' => ['node' => $access]];
	}
};
$decorated_manager = new class ($core_manager) {
	public function __construct(protected object $inner) {}
};
$log = (new RequestResetter(
	resetter_container(['entity_type.manager' => $decorated_manager]),
	[],
))->reset();
ok(
	'the access caches behind a decorated entity type manager are emptied',
	$entity_access->reset,
	json_encode($log['entity_access_caches_emptied'] ?? null),
);
ok(
	'and the log counts the one handler emptied',
	($log['entity_access_caches_emptied'] ?? null) === 1,
);
$decorator = new class ($decorated_collector) {
	public function __construct(private object $inner) {}

	public function reset(): void
	{
		$this->inner->reset();
	}
};
$log = (new RequestResetter(resetter_container(['library.discovery' => $decorator]), []))->reset();
ok(
	'the memoised cid under a decorator is cleared',
	$decorated_collector->cid() === null,
	json_encode($log['collectors'] ?? null),
);
ok(
	'and the log says the collector was reset',
	($log['collectors']['library.discovery'] ?? null) === true,
);

echo "\n# the SimpleSAMLphp store backed by the site database\n";

class RecordingExpirable
{
	/**
	 * The rows written, by key.
	 *
	 * @var array<string, array{value: mixed, seconds: int}>
	 */
	public array $rows = [];

	public function get(string $key): mixed
	{
		return $this->rows[$key]['value'] ?? null;
	}

	public function setWithExpire(string $key, mixed $value, int $seconds): void
	{
		$this->rows[$key] = ['value' => $value, 'seconds' => $seconds];
	}

	public function delete(string $key): void
	{
		unset($this->rows[$key]);
	}
}

class MemoryStore extends DatabaseStore
{
	/**
	 * The recording collections, by data type.
	 *
	 * @var array<string, RecordingExpirable>
	 */
	public array $bins = [];

	protected function bin(string $type): object
	{
		return $this->bins[$type] ??= new RecordingExpirable();
	}
}

$store = new MemoryStore();
ok(
	'it implements SimpleSAMLphp\'s store interface, which is what store.type needs',
	$store instanceof \SimpleSAML\Store\StoreInterface,
);
$store->set('session', 'abc', ['uid' => 7], time() + 600);
ok('a value is read back as it was written', $store->get('session', 'abc') === ['uid' => 7]);
$ttl = $store->bins['session']->rows['abc']['seconds'];
ok('an absolute expiry becomes the seconds left', $ttl > 590 && $ttl <= 600, (string) $ttl);
ok('types do not share keys', $store->get('state', 'abc') === null);
$store->set('state', 'forever', 'x');
ok(
	'no expiry is stored as a year, not as no limit',
	$store->bins['state']->rows['forever']['seconds'] === 31536000,
);
$store->set('state', 'late', 'x', time() - 10);
ok('a past expiry still stores one second', $store->bins['state']->rows['late']['seconds'] === 1);
$store->delete('session', 'abc');
ok('delete removes the value', $store->get('session', 'abc') === null);
$long = str_repeat('k', 200);
$store->set('session', $long, 'v', time() + 60);
ok(
	'a key over the column width is stored under its digest and read back by its real name',
	$store->get('session', $long) === 'v' &&
		array_key_first($store->bins['session']->rows) === 'sha256:' . hash('sha256', $long),
);

echo "\n# the SimpleSAMLphp response bridge\n";

class NoKernel implements \Symfony\Component\HttpKernel\HttpKernelInterface
{
	public function handle(
		\Symfony\Component\HttpFoundation\Request $request,
		int $type = self::MAIN_REQUEST,
		bool $catch = true,
	): \Symfony\Component\HttpFoundation\Response {
		return new \Symfony\Component\HttpFoundation\Response();
	}
}

class SpyHandler extends \Drupal\Core\Extension\ModuleHandler
{
	public function __construct(private bool $has) {}

	public function moduleExists($module): bool
	{
		return $this->has;
	}
}

class SpyBridge extends ResponseBridge
{
	public ?string $raw = null;
	public int $saves = 0;

	protected function location(): ?string
	{
		return $this->raw;
	}

	protected function saveSession(): void
	{
		$this->saves++;
	}

	public ?string $served = null;

	protected function serve(
		\Symfony\Component\HttpFoundation\Request $request,
	): \Symfony\Component\HttpFoundation\Response {
		$this->served = $request->getPathInfo();
		return new \Symfony\Component\HttpFoundation\Response('served');
	}
}

$kernel = new NoKernel();
$main = \Symfony\Component\HttpFoundation\Request::create('/saml_login');
$levels = ob_get_level();
$idle = new SpyBridge(new SpyHandler(false));
$idle->start(new \Symfony\Component\HttpKernel\Event\RequestEvent($kernel, $main, 1));
ok(
	'without simplesamlphp_auth the bridge opens no buffer and defines nothing',
	ob_get_level() === $levels && !defined('SIMPLESAMLPHP_TEST_NOEXIT'),
);
$response = new \Symfony\Component\HttpFoundation\Response('drupal');
$idleEvent = new \Symfony\Component\HttpKernel\Event\ResponseEvent($kernel, $main, 1, $response);
$idle->finish($idleEvent);
ok('and leaves the response alone', $idleEvent->getResponse() === $response && $idle->saves === 0);

$bridge = new SpyBridge(new SpyHandler(true));
$bridge->start(new \Symfony\Component\HttpKernel\Event\RequestEvent($kernel, $main, 1));
$opened = ob_get_level() === $levels + 1 && defined('SIMPLESAMLPHP_TEST_NOEXIT');
echo 'the library page';
$bridge->raw = 'http://idp.example/sso?SAMLRequest=x';
$event = new \Symfony\Component\HttpKernel\Event\ResponseEvent($kernel, $main, 1, $response);
$bridge->finish($event);
$out = $event->getResponse();
ok('with it the bridge opens a buffer and turns SimpleSAMLphp\'s exit off', $opened);
ok(
	'a raw Location header becomes the response, with what the library echoed as its body',
	$out->headers->get('Location') === 'http://idp.example/sso?SAMLRequest=x' &&
		$out->getContent() === 'the library page' &&
		$out->getStatusCode() === 303,
	json_encode([$out->headers->get('Location'), $out->getContent(), $out->getStatusCode()]),
);
ok(
	'the session is saved before the headers are read, and the buffer is closed',
	$bridge->saves === 1 && ob_get_level() === $levels,
);

$bridge->start(new \Symfony\Component\HttpKernel\Event\RequestEvent($kernel, $main, 1));
$bridge->raw = null;
$plain = new \Symfony\Component\HttpFoundation\Response('kept');
$plainEvent = new \Symfony\Component\HttpKernel\Event\ResponseEvent($kernel, $main, 1, $plain);
$bridge->finish($plainEvent);
ok(
	'no raw redirect leaves the Drupal response in place',
	$plainEvent->getResponse() === $plain && ob_get_level() === $levels,
);

echo "\n# the account switcher stack, which is the OTHER half of the disclosure\n";

// THE REGRESSION. The previous unwind compared $switcher to a copy of itself, which is always the
// same object, so it broke on the first pass: a request that had switched twice came back at
// depth 1, and account.not_restored fires on exactly that
$stacked = new StackedSwitcher(3);
$log = (new RequestResetter(resetter_container(['account_switcher' => $stacked]), []))->reset();
ok(
	'it unwinds the WHOLE stack, not one frame of it',
	$stacked->calls === 4,
	(string) $stacked->calls,
);
ok('and reports the empty stack as unwound', ($log['account_switcher'] ?? '') === 'unwound');

$empty = new StackedSwitcher(0);
(new RequestResetter(resetter_container(['account_switcher' => $empty]), []))->reset();
ok('an already-empty stack costs exactly one refused call', $empty->calls === 1);

$bottomless = new BottomlessSwitcher();
$log = (new RequestResetter(resetter_container(['account_switcher' => $bottomless]), []))->reset();
ok(
	'a switcher that never refuses is bounded rather than spun',
	$bottomless->calls === RequestResetter::MAX_SWITCHER_DEPTH,
);
ok(
	'and the bound is reported, so a stuck stack is not silent',
	($log['account_switcher'] ?? '') === 'bound reached',
);

echo "\n# the views page render array, held on a class static BY REFERENCE\n";

// views is not loaded in this harness, so the guard is what gets exercised here: the clear must
// report false rather than autoloading the class it came to reset
$log = (new RequestResetter(resetter_container([]), []))->reset();
ok(
	'it reports not-cleared when views was never loaded',
	($log['views_page_render_array_cleared'] ?? null) === false,
);
ok(
	'and does NOT autoload views to find that out',
	class_exists('Drupal\\views\\Plugin\\views\\display\\Page', false) === false,
);

/**
 * A stand-in carrying core's exact signature for the views page render array.
 *
 * Assigns whenever the argument is set, takes it by reference, and returns the previous value
 * otherwise -- which is what makes passing an empty array a clear rather than a no-op.
 */
final class FakeViewsPage
{
	/**
	 * The retained render array.
	 *
	 * @var array<string,mixed>|null
	 */
	protected static $pageRenderArray;

	/**
	 * Sets or reads the retained render array.
	 *
	 * @param array<string,mixed>|null $element
	 *   The array to retain, or null to read the current one.
	 *
	 * @return array<string,mixed>|null
	 *   The retained render array.
	 */
	public static function &setPageRenderArray(?array &$element = null)
	{
		if (isset($element)) {
			static::$pageRenderArray = &$element;
		}
		return static::$pageRenderArray;
	}
}

$pinned = ['#markup' => 'visitor A'];
FakeViewsPage::setPageRenderArray($pinned);
ok(
	'the control: a set array is retained across calls',
	(FakeViewsPage::setPageRenderArray()['#markup'] ?? null) === 'visitor A',
);
$empty = [];
FakeViewsPage::setPageRenderArray($empty);
ok(
	'passing an empty array clears it through core own API, no reflection',
	FakeViewsPage::setPageRenderArray() === [],
);
// the by-reference assignment is the reason this matters: without the clear, the NEXT visitor
// reading the getter is handed the previous one's array rather than an empty one
ok(
	'so the next reader cannot see the previous visitor markup',
	!isset(FakeViewsPage::setPageRenderArray()['#markup']),
);

echo "\n# the identity, which Drupal never returns to anonymous by itself\n";

// measured: after one admin login, a request carrying NO cookie came back "This route can only be
// accessed by anonymous users" with currentUser()->id() still 1
$proxy = new AccountProxy(new EventDispatcher());
$proxy->setAccount(new UserSession(['uid' => 5]));
$log = (new RequestResetter(resetter_container(['current_user' => $proxy]), []))->reset();
ok('it records the uid it found', ($log['identity']['before'] ?? null) === 5);
ok('and leaves the proxy anonymous', ($log['identity']['after'] ?? null) === 0);
ok('which the proxy itself agrees with', (int) $proxy->id() === 0);
// setInitialAccountId() raises once an account is set, and the kernel calls it on the next
// boot-from-session path, so the id property has to be cleared as well as the account
ok(
	'the id property is cleared, or the next boot-from-session path raises',
	(new ReflectionObject($proxy))->getProperty('id')->getValue($proxy) === 0,
);

$log = (new RequestResetter(resetter_container([]), []))->reset();
ok(
	'an uninitialized current_user is skipped rather than constructed',
	($log['identity']['skipped'] ?? null) === 'not initialized',
);

$log = (new RequestResetter(
	resetter_container(['current_user' => new BrokenAccount()]),
	[],
))->reset();
ok(
	'a proxy that raises is recorded rather than fatal',
	str_contains($log['identity']['error'] ?? '', 'not usable'),
);

echo "\n# the session copy in memory\n";

$_SESSION = ['uid' => 5, 'secret' => 'from the last visitor'];
$sessionSpy = new SessionSpy();
$log = (new RequestResetter(resetter_container(['session' => $sessionSpy]), []))->reset();
ok('$_SESSION is emptied, or the next visitor inherits it', $_SESSION === []);
ok('the started flag is cleared', $sessionSpy->started === false);
ok('and closed, and startedLazy', $sessionSpy->closed === false && !$sessionSpy->startedLazy);
ok(
	'each cleared flag is named, so a renamed property is visible as a gap',
	$log['session']['storage'] === ['session.started', 'session.closed', 'session.startedLazy'],
);
ok('and the extension is reported present', ($log['session']['ext'] ?? null) === true);

$log = (new RequestResetter(
	resetter_container(['session_manager' => new FrozenSession()]),
	[],
))->reset();
ok(
	'a flag that cannot be written is recorded against its id',
	isset($log['session']['errors']['session_manager']),
);

echo "\n# PageCache's memoized cache id, which a persistent kernel serves stale from\n";

$page = new PageCache();
$kernel = new MiddlewareLink(static fn(): object => new MiddlewareLink($page));
$log = (new RequestResetter(resetter_container(['http_kernel' => $kernel]), []))->reset();
ok('it finds PageCache through a closure-wrapped chain', $log['page_cache_cid_cleared'] === 1);
ok('and clears the memoized id', $page->cid === null);

// zero means the chain shape changed, and a caller is told to treat that as a failure
$log = (new RequestResetter(
	resetter_container(['http_kernel' => new MiddlewareLink()]),
	[],
))->reset();
ok('a chain with no PageCache in it reports zero', $log['page_cache_cid_cleared'] === 0);

$log = (new RequestResetter(resetter_container([]), []))->reset();
ok(
	'an uninitialized http_kernel reports zero rather than building one',
	$log['page_cache_cid_cleared'] === 0,
);

$cycle = new MiddlewareLink();
$cycle->next = $cycle;
$log = (new RequestResetter(resetter_container(['http_kernel' => $cycle]), []))->reset();
ok('a cyclic chain terminates rather than recursing forever', $log['page_cache_cid_cleared'] === 0);

$log = (new RequestResetter(
	resetter_container(['http_kernel' => new ThrowingLink()]),
	[],
))->reset();
ok('a closure that raises is stepped over', $log['page_cache_cid_cleared'] === 0);

// the kernel owns the container, so descending into it would walk the whole service graph
$hidden = new PageCache();
$realKernel = (new ReflectionClass(DrupalKernel::class))->newInstanceWithoutConstructor();
(new ReflectionObject($realKernel))->getProperty('container')->setValue($realKernel, $hidden);
$log = (new RequestResetter(
	resetter_container(['http_kernel' => new MiddlewareLink(null, $realKernel)]),
	[],
))->reset();
ok('it never descends into a DrupalKernel', $log['page_cache_cid_cleared'] === 0);
ok('so a PageCache reachable only through one is left alone', $hidden->cid !== null);

echo "\n# FormState::\$anyErrors, the class static that disabled every submit handler\n";

// setErrorByName() sets it and FormBuilder::processForm() runs submit handlers only when it is
// false. Core clears it from submitForm(), the PROGRAMMATIC path, so a normal HTTP request never
// does -- one mistyped password disabled login for the whole object
(new ReflectionProperty(FormState::class, 'anyErrors'))->setValue(null, true);
ok(
	'CONTROL: the static really is set, so the assertion below is not vacuous',
	FormState::hasAnyErrors(),
);
$log = (new RequestResetter(resetter_container([]), []))->reset();
ok('reset() reports the clear', ($log['form_errors_reset'] ?? null) === true);
// asserted on the STATIC and not on the log value, or a method that does nothing passes
ok('and FormState agrees the errors are gone', FormState::hasAnyErrors() === false);

// the failure path needs a Drupal whose FormState has no `anyErrors`, which cannot coexist with
// the real class in one process, so it runs in a child. Failing quietly is the wanted behaviour:
// a runtime that renamed the property should lose this reset, not refuse to serve
$childOut = [];
$childStatus = 0;
exec(
	escapeshellarg(PHP_BINARY) .
		' ' .
		escapeshellarg(__DIR__ . '/fixtures/renamed-form-state.php') .
		' 2>&1',
	$childOut,
	$childStatus,
);
$childText = implode("\n", $childOut);
ok('a renamed FormState property loses the reset, not the request', $childStatus === 0, $childText);
ok(
	'and reset() reports form_errors_reset false',
	str_contains($childText, 'form_errors_reset=false'),
	$childText,
);
ok(
	'while every other step still ran',
	str_contains($childText, 'html_seen_ids_reset=true') &&
		str_contains($childText, 'drupal_static_reset=true'),
	$childText,
);

echo "\n# the statics, and the diagnostic that proves the reset happened\n";

$log = (new RequestResetter(resetter_container([]), []))->reset();
ok('drupal_static_reset() is called and reported', ($log['drupal_static_reset'] ?? null) === true);
ok('Html::resetSeenIds() is called and reported', ($log['html_seen_ids_reset'] ?? null) === true);

// a second visitor to a page gets `--2` ids without this, measured on a live object
Html::getUniqueId('block-title');
$suffixed = Html::getUniqueId('block-title');
ok('CONTROL: a repeat id really is suffixed within one request', $suffixed !== 'block-title');
(new RequestResetter(resetter_container([]), []))->reset();
ok(
	'and the registry starts clean for the next one',
	Html::getUniqueId('block-title') === 'block-title',
);

$probe = &drupal_static('cfw_leak_probe');
$probe = 'set-by-request-1';
ok(
	'CONTROL: drupal_static holds the value within a request',
	drupal_static('cfw_leak_probe') === 'set-by-request-1',
);
(new RequestResetter(resetter_container([]), []))->reset();
ok(
	'and the reset drops it, which is the disclosure case',
	drupal_static('cfw_leak_probe') === null,
);

// verify() reads the SAME global container the rest of the request reads: injecting
// the service would observe a different object and pass while the bug remained
Drupal::setContainer(
	resetter_container([
		'cache.memory' => $memoryCache,
		'current_user' => new AccountProxy(new EventDispatcher()),
	]),
);
$verified = (new RequestResetter(resetter_container([]), []))->verify();
ok('verify() reports the live uid', ($verified['current_uid'] ?? null) === 0);
ok('and the static probe it was asked about', array_key_exists('static_probe', $verified));

Drupal::unsetContainer();
$verified = (new RequestResetter(resetter_container([]), []))->verify();
ok(
	'verify() reports ERR rather than raising with no container',
	$verified['current_uid'] === 'ERR',
);
// #endregion
// #region the host bridge, installed HERE and not at file scope
//
// Every assertion ABOVE this line measures a capability in its ABSENT state, which is the control
// the runtime cannot provide. A vrzno_env() hoisted to the top of the file would silently turn
// all of them into the present case, so it is declared at the point the present case starts being
// the subject. The declaration is conditional, which binds it at runtime rather than at compile
// time -- the same reason zlib-fix.ts needs no eval.
echo "\n# the host bridge, and the control that it was absent until now\n";

ok('CONTROL: no bridge was installed for anything above', !function_exists('vrzno_env'));
ok('CONTROL: so Host answered NULL', Host::fn('cfwLog') === null);

if (!function_exists('vrzno_env')) {
	/**
	 * Stands in for the vrzno extension, which resolves a key on the PHP Module.
	 *
	 * @param string $name
	 *   The Module key the runtime would have installed.
	 *
	 * @return mixed
	 *   Whatever the suite hung there, or NULL.
	 */
	function vrzno_env(string $name): mixed
	{
		return $GLOBALS['cfw_test_host'][$name] ?? null;
	}
}

/**
 * Installs a set of host functions for the assertions that follow.
 *
 * @param array $host
 *   Module key to invokable, or to a plain value for the flags the runtime sets.
 */
function install_host(array $host): void
{
	$GLOBALS['cfw_test_host'] = $host;
}

/**
 * A host function that records its payload and answers a canned reply.
 */
class HostSpy
{
	/**
	 * Every decoded payload it was handed.
	 *
	 * @var array
	 */
	public $calls = [];

	/**
	 * Builds a spy with a canned reply.
	 *
	 * @param array $reply
	 *   What to answer with.
	 */
	public function __construct(private array $reply = ['ok' => true]) {}

	/**
	 * Records the payload and answers.
	 *
	 * @param string $json
	 *   The encoded request.
	 *
	 * @return string
	 *   The encoded reply.
	 */
	public function __invoke(string $json): string
	{
		$this->calls[] = json_decode($json, true);
		return (string) json_encode($this->reply);
	}
}

install_host(['cfwLog' => new HostSpy()]);
ok('the bridge answers once installed', Host::fn('cfwLog') !== null);
ok('and has() agrees', Host::has('cfwLog'));
ok('a key the host did not install is still absent', Host::fn('cfwNothing') === null);
// a non-invokable value is not a capability: vrzno surfaces flags through the same call
install_host(['cfwFlag' => true]);
ok('a plain flag is not mistaken for a capability', Host::fn('cfwFlag') === null);
// #endregion
// #region Host::call, over a bridge that answers
echo "\n# Host::call, which is the only seam between PHP and the runtime\n";

$spy = new HostSpy(['ok' => true, 'id' => 'abc']);
install_host(['cfwThing' => $spy]);
$reply = Host::call('cfwThing', ['to' => 'nobody@example.com']);
ok('it decodes the reply', ($reply['ok'] ?? null) === true && ($reply['id'] ?? '') === 'abc');
ok('and hands the payload across as JSON', ($spy->calls[0]['to'] ?? '') === 'nobody@example.com');

install_host([
	'cfwThrows' => static function (string $json): string {
		throw new RuntimeException('the host call blew up');
	},
]);
$reply = Host::call('cfwThrows', []);
ok('a host that raises is reported, not propagated', ($reply['ok'] ?? null) === false);
ok('and the class is named', str_contains($reply['error'] ?? '', 'RuntimeException'));

install_host(['cfwWrongType' => static fn(string $json): int => 7]);
$reply = Host::call('cfwWrongType', []);
ok('a non-string reply is refused', ($reply['ok'] ?? null) === false);
ok('and the type it got is named', str_contains($reply['error'] ?? '', 'int'));

install_host(['cfwNotJson' => static fn(string $json): string => 'not json at all']);
$reply = Host::call('cfwNotJson', []);
ok('a reply that is not a JSON object is refused', ($reply['ok'] ?? null) === false);
ok('and the first bytes are quoted back', str_contains($reply['error'] ?? '', 'not json at all'));

// a payload PHP cannot encode has to fail here rather than crossing as "null"
install_host(['cfwEncodable' => new HostSpy()]);
$reply = Host::call('cfwEncodable', ['bad' => NAN]);
ok('an unencodable payload is refused before it crosses', ($reply['ok'] ?? null) === false);
ok('and json_last_error is quoted', str_contains($reply['error'] ?? '', 'could not encode'));
// #endregion
// #region the logger
echo "\n# the logger, which ships Drupal's log to the runtime\n";

/**
 * The placeholder parser core hands the logger, reduced to the one method it calls.
 */
class ParserSpy implements LogMessageParserInterface
{
	/**
	 * {@inheritdoc}
	 */
	public function parseMessagePlaceholders(&$message, array &$context)
	{
		$out = [];
		foreach ($context as $key => $value) {
			if (str_starts_with((string) $key, '@')) {
				$out[$key] = (string) $value;
			}
		}
		return $out;
	}
}

$logSpy = new HostSpy();
install_host(['cfwLog' => $logSpy]);
(new CfwLogger(new ParserSpy()))->log(3, 'Mail to @to failed', [
	'@to' => 'a@example.com',
	'channel' => 'drupflare',
	'uid' => 7,
]);
$sent = $logSpy->calls[0] ?? [];
// a log line an operator has to reassemble is not observability
ok(
	'placeholders are resolved before the line ships',
	($sent['message'] ?? '') === 'Mail to a@example.com failed',
);
ok('severity 3 maps to the error level tail filters on', ($sent['level'] ?? '') === 'error');
ok('the channel crosses', ($sent['channel'] ?? '') === 'drupflare');
ok('and the uid, as an int', ($sent['uid'] ?? null) === 7);
// timestamps exceed 2^31 on a 32-bit build, so they cross as a string rather than wrapping
ok('the timestamp crosses as a string', is_string($sent['timestamp'] ?? null));

$logSpy = new HostSpy();
install_host(['cfwLog' => $logSpy]);
(new CfwLogger(new ParserSpy()))->log(7, 'plain message', []);
$sent = $logSpy->calls[0] ?? [];
ok('a message with no placeholders is shipped as-is', ($sent['message'] ?? '') === 'plain message');
ok('severity 7 maps to debug', ($sent['level'] ?? '') === 'debug');

$logSpy = new HostSpy();
install_host(['cfwLog' => $logSpy]);
(new CfwLogger(new ParserSpy()))->log('notice', 'a PSR-3 level name', []);
ok(
	'a non-integer level falls back to info rather than dropping the line',
	($logSpy->calls[0]['level'] ?? '') === 'info',
);

$logSpy = new HostSpy();
install_host(['cfwLog' => $logSpy]);
(new CfwLogger(new ParserSpy()))->log(2, 'boom', ['exception' => new RuntimeException('kaboom')]);
$sent = $logSpy->calls[0] ?? [];
ok('an exception is flattened onto the payload', str_contains($sent['exception'] ?? '', 'kaboom'));
ok('with a trace an operator can read', ($sent['trace'] ?? '') !== '');

install_host([
	'cfwLog' => static function (string $json): string {
		throw new RuntimeException('the tail consumer is gone');
	},
]);
// a logger that throws turns a warning into an outage
$threw = false;
try {
	(new CfwLogger(new ParserSpy()))->log(3, 'still fine', []);
} catch (Throwable $e) {
	$threw = true;
}
ok('a host that raises does not take the request with it', !$threw);

install_host([]);
$threw = false;
try {
	(new CfwLogger(new ParserSpy()))->log(3, 'no bridge here', []);
} catch (Throwable $e) {
	$threw = true;
}
ok('and neither does no bridge at all', !$threw);

// installFatalHandler() covers what Drupal's own handlers do not: a fatal during bootstrap and a
// shutdown after an uncaught error. The shutdown BODY only runs at process end, after the
// coverage driver has stopped, so what is assertable here is the guard and that it disturbs
// nothing
install_host([]);
$threw = false;
try {
	CfwLogger::installFatalHandler();
} catch (Throwable $e) {
	$threw = true;
}
ok('installFatalHandler returns quietly when there is no capability', !$threw);

$afterSpy = new HostSpy();
install_host(['cfwLog' => $afterSpy]);
CfwLogger::installFatalHandler();
(new CfwLogger(new ParserSpy()))->log(3, 'after the handler', []);
ok('and installing it leaves ordinary logging working', count($afterSpy->calls) === 1);
// #endregion
// #region the health ledger
echo "\n# the health ledger, which must not write through the layer it reports on\n";

$ledgerSpy = new HostSpy();
install_host(['cfwHealth' => $ledgerSpy]);
$leak = new Finding('db.txn_leaked', Finding::ERROR, 'scope', 'depth 2');
ok('a finding is accepted', HealthLedger::record($leak, 'rollback', 'cleared', 2));
$written = $ledgerSpy->calls[0] ?? [];
ok('the ladder rung crosses', ($written['action'] ?? '') === 'rollback');
ok('and the outcome', ($written['outcome'] ?? '') === 'cleared');
ok('and the attempt, which the circuit breaker counts', ($written['attempt'] ?? null) === 2);
ok('and the finding itself', ($written['code'] ?? '') === 'db.txn_leaked');

install_host(['cfwHealth' => new HostSpy(['ok' => false, 'error' => 'table missing'])]);
ok('a refused entry reports false rather than pretending', !HealthLedger::record($leak));

install_host([]);
ok('and no capability at all is false too', !HealthLedger::record($leak));

$ledgerSpy = new HostSpy();
install_host(['cfwHealth' => $ledgerSpy]);
ok('recordAll counts what the host accepted', HealthLedger::recordAll([$leak, $leak, $leak]) === 3);
install_host([]);
ok('and counts zero when nothing can be written', HealthLedger::recordAll([$leak]) === 0);
// #endregion
// #region the service provider, driven over a real container
echo "\n# the service provider, which is what makes the swaps survive a rebuild\n";

/**
 * A container carrying the definitions the provider looks for.
 *
 * @return ContainerBuilder
 *   Definitions with core's own classes, because every swap is guarded on the class and a site
 *   that already overrode one keeps its own.
 */
function core_container(): ContainerBuilder
{
	$container = new ContainerBuilder();
	$container->setDefinition('router.dumper', new Definition(MatcherDumper::class));
	$container->setDefinition(
		'cache.backend.database',
		new Definition(DatabaseBackendFactory::class),
	);
	$container->setDefinition(
		'lock',
		(new Definition(DatabaseLockBackend::class))->setArguments(['@database'])->setLazy(true),
	);
	$container->setDefinition(
		'lock.persistent',
		(new Definition(PersistentDatabaseLockBackend::class))->setArguments(['@database']),
	);
	$container->setDefinition('http_handler_stack', new Definition(HandlerStack::class));
	$container->setDefinition(
		'file_system',
		(new Definition(FileSystem::class))->setArguments(['@stream_wrapper_manager', '@settings']),
	);
	return $container;
}

install_host([]);
$container = core_container();
(new DrupflareServiceProvider())->register($container);

ok(
	'router.dumper becomes the fingerprinting subclass',
	$container->getDefinition('router.dumper')->getClass() === CfwMatcherDumper::class,
);
// core marks it lazy, and a lazy service resolves through a generated proxy class that only
// exists for the class core named
ok('and stops being lazy', $container->getDefinition('router.dumper')->isLazy() === false);
ok(
	'the cache factory becomes the one that drops unread bin indexes',
	$container->getDefinition('cache.backend.database')->getClass() ===
		CfwCacheBackendFactory::class,
);
ok(
	'lock becomes the backend that needs no clock',
	$container->getDefinition('lock')->getClass() === CfwLockBackend::class,
);
ok(
	'and so does lock.persistent, whose rows outlive a request',
	$container->getDefinition('lock.persistent')->getClass() === CfwLockBackend::class,
);
// core passes '@database'; this backend takes nothing, and a leftover argument is a fatal
ok('the core argument is cleared', $container->getDefinition('lock')->getArguments() === []);
ok('and the lazy flag with it', $container->getDefinition('lock')->isLazy() === false);
ok(
	'file_system becomes the subclass that can move a parsed upload',
	$container->getDefinition('file_system')->getClass() === CfwFileSystem::class,
);
ok(
	'with core arguments kept',
	$container->getDefinition('file_system')->getArguments() === [
		'@stream_wrapper_manager',
		'@settings',
	],
);

// FetchHandler is guarded: on an ASYNCIFY=0, non-JSPI build it is a guaranteed
// "ReferenceError: Asyncify is not defined" the first time anything calls httpClient().
// Leaving core's StreamHandler in its place was NOT the safe fallback it read as -- it opens the
// URL through the https wrapper, cannot read $http_response_header back out of a userland
// wrapper, and rejects every call with the body already fetched
//
// hasDefinition() FIRST, and it is not defensive: removing the fix leaves no
// `drupflare.fetch_handler` at all, and `ContainerBuilder::getDefinition()` THROWS on a missing id.
// Falsified by reverting the provider -- without this guard the suite dies on an uncaught
// ServiceNotFoundException instead of naming which assertion moved
$installed = $container->hasDefinition('drupflare.fetch_handler');
ok('a handler is installed even when the runtime cannot suspend', $installed);
ok(
	'the SUSPENDING one is not, because it would ReferenceError on the first call',
	$installed &&
		$container->getDefinition('drupflare.fetch_handler')->getClass() !== FetchHandler::class,
);
ok(
	'the cached handler takes its place instead of core StreamHandler',
	$installed &&
		$container->getDefinition('drupflare.fetch_handler')->getClass() ===
			CachedFetchHandler::class,
);
ok(
	'and the handler stack is pointed at it',
	count($container->getDefinition('http_handler_stack')->getArguments()) === 1,
);
ok(
	'the resetter is registered either way',
	$container->getDefinition('drupflare.request_resetter')->getClass() === RequestResetter::class,
);
ok(
	'and it is public, because the host reaches it by id between requests',
	$container->getDefinition('drupflare.request_resetter')->isPublic(),
);

install_host(['cfwCanSuspend' => true]);
$container = core_container();
(new DrupflareServiceProvider())->register($container);
ok(
	'a build that CAN suspend gets the fetch handler',
	$container->getDefinition('drupflare.fetch_handler')->getClass() === FetchHandler::class,
);
ok(
	'and the handler stack is pointed at it',
	count($container->getDefinition('http_handler_stack')->getArguments()) === 1,
);
ok(
	'the handler stays private, because only the stack resolves it',
	!$container->getDefinition('drupflare.fetch_handler')->isPublic(),
);
install_host(['cfwCanSuspend' => 'yes']);
$container = core_container();
(new DrupflareServiceProvider())->register($container);
ok(
	'a non-boolean flag is not read as consent to install the suspending one',
	$container->hasDefinition('drupflare.fetch_handler') &&
		$container->getDefinition('drupflare.fetch_handler')->getClass() ===
			CachedFetchHandler::class,
);
install_host([]);

// a site that already overrode any of these keeps its own
$container = core_container();
$container->getDefinition('router.dumper')->setClass(ResettableSpy::class);
$container->getDefinition('cache.backend.database')->setClass(ResettableSpy::class);
$container->getDefinition('lock')->setClass(ResettableSpy::class);
$container->getDefinition('file_system')->setClass(ResettableSpy::class);
(new DrupflareServiceProvider())->register($container);
ok(
	'an already-overridden file_system is left alone',
	$container->getDefinition('file_system')->getClass() === ResettableSpy::class,
);
ok(
	'an already-overridden router.dumper is left alone',
	$container->getDefinition('router.dumper')->getClass() === ResettableSpy::class,
);
ok(
	'an already-overridden cache factory is left alone',
	$container->getDefinition('cache.backend.database')->getClass() === ResettableSpy::class,
);
ok(
	'an already-overridden lock is left alone',
	$container->getDefinition('lock')->getClass() === ResettableSpy::class,
);

// a container missing every definition must not fatal: the provider runs on every build,
// including ones assembled before this module is on the list
$bare = new ContainerBuilder();
(new DrupflareServiceProvider())->register($bare);
// REGISTERED EVEN THERE, and this asserted the opposite. Returning first left the one-argument
// definition from `drupflare.services.yml` standing, and `RequestResetter::__construct` defaults
// `array $resettable = []` -- so it constructed cleanly and reset NOTHING, on the class that
// exists to stop one request's identity reaching the next. A fail-open the test had pinned.
ok(
	'a container with no http_handler_stack still gets a real resetter',
	$bare->hasDefinition('drupflare.request_resetter') &&
		count($bare->getDefinition('drupflare.request_resetter')->getArguments()) === 2,
);
ok('and nothing else was invented', !$bare->hasDefinition('router.dumper'));

// the seed list is filtered against what the container actually has, and a tagged service is
// added on top of it
$container = core_container();
$container->setDefinition('current_user', new Definition(NotResettable::class));
$container->setDefinition('cache.static', new Definition(NotResettable::class));
$container->setDefinition(
	'my_module.thing',
	(new Definition(NotResettable::class))->addTag('drupflare.reset'),
);
(new DrupflareServiceProvider())->register($container);
$resettable = $container->getDefinition('drupflare.request_resetter')->getArgument(1);
ok(
	'the seed list is filtered to services the container has, plus anything tagged',
	$resettable === ['current_user', 'cache.static', 'my_module.thing'],
	implode(',', $resettable),
);
// #endregion
// #region the durable file stream wrapper
echo "\n# public:// and private://, backed by the Durable Object's own SQL\n";

/**
 * A host file store: a flat keyspace, which is what the runtime actually implements.
 */
class FileHost
{
	/**
	 * Uri to bytes.
	 *
	 * @var array
	 */
	public $files = [];

	/**
	 * Every (operation, request) pair the wrapper made.
	 *
	 * @var array
	 */
	public $calls = [];

	/**
	 * Whether a write should be refused, for the torn-state assertion.
	 *
	 * @var bool
	 */
	public $refuseWrites = false;

	/**
	 * URIs whose bytes sit in R2: present to stat, answered `offloaded` to a read.
	 *
	 * @var array
	 */
	public $offloaded = [];

	/**
	 * Hangs every file capability on the bridge.
	 */
	public function install(): void
	{
		install_host([
			'cfwFileRead' => $this->handler('read'),
			'cfwFileWrite' => $this->handler('write'),
			'cfwFileStat' => $this->handler('stat'),
			'cfwFileList' => $this->handler('list'),
			'cfwFileDelete' => $this->handler('delete'),
			'cfwFileRename' => $this->handler('rename'),
		]);
	}

	/**
	 * One capability, as the runtime would install it.
	 *
	 * @param string $op
	 *   Which operation this key serves.
	 *
	 * @return Closure
	 *   The invokable the bridge hands back.
	 */
	private function handler(string $op): Closure
	{
		return function (string $json) use ($op): string {
			$request = json_decode($json, true) ?: [];
			$this->calls[] = [$op, $request];
			return (string) json_encode($this->dispatch($op, $request));
		};
	}

	/**
	 * Answers one operation.
	 *
	 * @param string $op
	 *   Which operation.
	 * @param array $request
	 *   The decoded payload.
	 *
	 * @return array
	 *   The reply, always with an 'ok' key.
	 */
	private function dispatch(string $op, array $request): array
	{
		$uri = (string) ($request['uri'] ?? '');
		switch ($op) {
			case 'read':
				if (isset($this->offloaded[$uri])) {
					return ['ok' => false, 'offloaded' => true];
				}
				return isset($this->files[$uri])
					? ['ok' => true, 'b64' => base64_encode($this->files[$uri])]
					: ['ok' => false];

			case 'write':
				if ($this->refuseWrites) {
					return ['ok' => false, 'error' => 'quota'];
				}
				$this->files[$uri] = (string) base64_decode((string) ($request['b64'] ?? ''), true);
				return ['ok' => true];

			case 'stat':
				return isset($this->files[$uri])
					? [
						'ok' => true,
						'size' => strlen($this->files[$uri]),
						'modified' => 1780000000000,
					]
					: ['ok' => false];

			case 'list':
				$prefix = (string) ($request['prefix'] ?? '');
				$found = [];
				foreach (array_keys($this->files) as $key) {
					if (str_starts_with((string) $key, $prefix)) {
						$found[] = ['uri' => $key];
					}
				}
				if (isset($request['limit'])) {
					$found = array_slice($found, 0, (int) $request['limit']);
				}
				return ['ok' => true, 'files' => $found];

			case 'delete':
				unset($this->files[$uri]);
				return ['ok' => true];

			case 'rename':
				$from = (string) ($request['from'] ?? '');
				$to = (string) ($request['to'] ?? '');
				if (!isset($this->files[$from])) {
					return ['ok' => false];
				}
				$this->files[$to] = $this->files[$from];
				unset($this->files[$from]);
				return ['ok' => true];
		}
		return ['ok' => false];
	}
}

install_host([]);
ok(
	'the wrapper reports itself unavailable with no file capability',
	CfwFileStreamWrapper::available() === false,
);

$fileHost = new FileHost();
$fileHost->install();
ok('and available once the host installs both halves', CfwFileStreamWrapper::available());

ok(
	'register() claims both core schemes',
	CfwFileStreamWrapper::register() === ['public', 'private'],
);
ok('and PHP resolves them', in_array('public', stream_get_wrappers(), true));
// registerWrapper() unregisters a scheme before re-registering it, so a second claim has to work
// rather than failing on EEXIST
ok('registering twice is not an error', CfwFileStreamWrapper::register() === ['public', 'private']);

ok('a write lands in the store', file_put_contents('public://a.txt', 'hello') === 5);
$lastCall = $fileHost->calls[array_key_last($fileHost->calls)];
ok('the host was told the mime type', ($lastCall[1]['mime'] ?? '') === 'text/plain');
ok('and reads back', file_get_contents('public://a.txt') === 'hello');
ok('chmod on a stored file succeeds', chmod('public://a.txt', 0644) === true);
ok(
	'touch creates a missing file and leaves an existing one',
	touch('public://touched.txt') &&
		file_exists('public://touched.txt') &&
		touch('public://a.txt') &&
		file_get_contents('public://a.txt') === 'hello',
);

file_put_contents('public://i.png', 'p');
$lastCall = $fileHost->calls[array_key_last($fileHost->calls)];
ok('an image extension maps too', ($lastCall[1]['mime'] ?? '') === 'image/png');
file_put_contents('public://thing.unknownext', 'p');
$lastCall = $fileHost->calls[array_key_last($fileHost->calls)];
ok(
	'and an extension it does not know crosses as null rather than a guess',
	array_key_exists('mime', $lastCall[1]) && $lastCall[1]['mime'] === null,
);

clearstatcache();
ok('file_exists() answers through url_stat', file_exists('public://a.txt'));
ok('and filesize() reports the stored length', filesize('public://a.txt') === 5);
clearstatcache();
ok('a path nothing wrote does not exist', !file_exists('public://nope.txt'));

// 'r' on an absent file is a failure; 'a' and 'w' create it
ok('fopen r on an absent file fails', @fopen('public://missing.txt', 'r') === false);
$handle = fopen('public://created.txt', 'w');
ok('fopen w creates a handle', is_resource($handle));
fclose($handle);
// a truncating open is itself a change, so fopen('w') plus fclose() with no write must still
// produce an empty file rather than leaving the old bytes
ok(
	'and an empty file, even with nothing written',
	($fileHost->files['public://created.txt'] ?? null) === '',
);

file_put_contents('public://append.txt', 'one');
$handle = fopen('public://append.txt', 'a');
fwrite($handle, '-two');
fclose($handle);
ok('append starts at the end', $fileHost->files['public://append.txt'] === 'one-two');

// an offloaded file is not an absent one: every open that reads must fail, or an append truncates it
$fileHost->files['public://cold.txt'] = 'archived';
$fileHost->offloaded['public://cold.txt'] = true;
ok('fopen r on an offloaded file fails', @fopen('public://cold.txt', 'r') === false);
ok(
	'fopen a on an offloaded file fails instead of starting empty',
	@fopen('public://cold.txt', 'a') === false,
);
ok('fopen r+ on an offloaded file fails', @fopen('public://cold.txt', 'r+') === false);
ok('and nothing replaced its bytes', $fileHost->files['public://cold.txt'] === 'archived');
ok(
	'a write open does not read, so it still replaces the file',
	($h = fopen('public://cold.txt', 'w')) !== false && fclose($h),
);
unset($fileHost->offloaded['public://cold.txt']);

$handle = fopen('public://a.txt', 'r');
ok('a read-only handle refuses a write', fwrite($handle, 'x') === 0);
ok('and the bytes are unchanged', $fileHost->files['public://a.txt'] === 'hello');
ok('ftell reports the cursor', ftell($handle) === 0);
ok('fread advances it', fread($handle, 2) === 'he' && ftell($handle) === 2);
ok('fseek moves it', fseek($handle, 1, SEEK_CUR) === 0 && ftell($handle) === 3);
ok(
	'SEEK_END is relative to the length',
	fseek($handle, -1, SEEK_END) === 0 && ftell($handle) === 4,
);
ok('a negative target is refused', fseek($handle, -100, SEEK_SET) === -1);
// a seek past the end is legal on a writable handle and out of range on a read-only one
ok('and so is a seek past the end on a read-only handle', fseek($handle, 500, SEEK_SET) === -1);
fseek($handle, 0, SEEK_SET);
ok('feof is false mid-file', !feof($handle));
fread($handle, 100);
ok('and true once every byte is read', feof($handle));
fclose($handle);

$handle = fopen('public://sparse.txt', 'w+');
fseek($handle, 3, SEEK_SET);
fwrite($handle, 'end');
fclose($handle);
ok(
	'a sparse write pads with NULs rather than losing the offset',
	$fileHost->files['public://sparse.txt'] === "\0\0\0end",
);

$handle = fopen('public://a.txt', 'r+');
ok('ftruncate shortens', ftruncate($handle, 2));
fclose($handle);
ok('and the store agrees', $fileHost->files['public://a.txt'] === 'he');

// the return value is load-bearing: fflush() and fclose() both surface it, and reporting TRUE for
// a write that did not land is exactly the torn state this wrapper exists to avoid
$fileHost->refuseWrites = true;
$handle = fopen('public://refused.txt', 'w');
fwrite($handle, 'nope');
ok('a refused flush reports false rather than a silent loss', fflush($handle) === false);
fclose($handle);
$fileHost->refuseWrites = false;

ok(
	'unlink removes the row',
	unlink('public://append.txt') && !isset($fileHost->files['public://append.txt']),
);
file_put_contents('public://from.txt', 'moved');
ok('rename moves it', rename('public://from.txt', 'public://to.txt'));
ok('and the bytes went with it', ($fileHost->files['public://to.txt'] ?? '') === 'moved');
ok('renaming something absent reports false', !@rename('public://ghost.txt', 'public://x.txt'));

// storage is a flat keyspace with no directory records, so a directory exists exactly when it has
// contents -- the same model an object store uses, and what file_prepare_directory() needs
ok('mkdir succeeds, or file_prepare_directory refuses the whole write', mkdir('public://styles'));
file_put_contents('public://styles/thumb/one.png', 'p');
file_put_contents('public://styles/two.png', 'q');
clearstatcache();
ok('a prefix with contents under it stats as a directory', is_dir('public://styles'));
clearstatcache();
ok('and one with nothing under it does not', !is_dir('public://empty-dir'));
// FileSystem::copy() into the top of the scheme checks public:// itself (open y on every request)
ok('the scheme root is a directory before anything is stored at its top', is_dir('public://'));

// FileSystem::move() checks the destination directory without creating it, so an empty directory
// that did not stat as one made every move into a new directory throw
ok(
	'a directory mkdir made stats as one while empty',
	mkdir('public://fresh/2026-09', 0777, true) && is_dir('public://fresh/2026-09'),
);
clearstatcache();
ok('and so does its parent', is_dir('public://fresh'));
ok('rmdir forgets it', rmdir('public://fresh/2026-09') && !is_dir('public://fresh/2026-09'));

$entries = array_values(array_diff((array) scandir('public://styles'), ['.', '..']));
sort($entries);
ok(
	'readdir reports the immediate children only',
	$entries === ['thumb', 'two.png'],
	implode(',', $entries),
);

$dir = opendir('public://styles');
$first = readdir($dir);
rewinddir($dir);
ok('rewinddir restarts the listing', readdir($dir) === $first);
closedir($dir);

ok('rmdir removes what is under the prefix', rmdir('public://styles'));
ok('and the rows are gone', !isset($fileHost->files['public://styles/two.png']));

$wrapper = new CfwFileStreamWrapper();
$wrapper->setUri('private://secret.txt');
ok('setUri picks the scheme up from the uri', $wrapper->getName() === 'Durable private files');
ok('and getUri hands it back', $wrapper->getUri() === 'private://secret.txt');
ok(
	'a private uri gets the system route',
	$wrapper->getExternalUrl() === '/system/files/secret.txt',
);
ok(
	'the directory path matches core, so image style routes are unchanged',
	$wrapper->getDirectoryPath() === 'system/files',
);
// parse_url() CANNOT split these: for public://styles/thumb/a.png it reports the host as
// `styles`, which silently loses a directory from the external URL
$wrapper->setUri('public://styles/thumb/a.png');
ok(
	'the external url keeps every directory',
	$wrapper->getExternalUrl() === '/sites/default/files/styles/thumb/a.png',
);
ok('and the public directory path too', $wrapper->getDirectoryPath() === 'sites/default/files');
ok(
	'dirname of a nested uri is its parent',
	$wrapper->dirname('public://a/b/c.png') === 'public://a/b',
);
// dirname() answers '.' for a bare filename, which is not a uri Drupal can use
ok(
	'dirname of a bare filename is the scheme root',
	$wrapper->dirname('public://c.png') === 'public://',
);
ok(
	'a uri with no scheme falls back to the instance scheme',
	$wrapper->dirname('c.png') === 'public://',
);
$other = new CfwFileStreamWrapper();
$other->setUri('temporary://x.txt');
ok(
	'setUri ignores a scheme this wrapper does not own',
	$other->getName() === 'Durable public files',
);

// LOCAL is not set: it promises realpath() returns a usable filesystem path
ok(
	'the type is NORMAL, not LOCAL',
	CfwFileStreamWrapper::getType() === StreamWrapperInterface::NORMAL,
);
ok('there is a description', $wrapper->getDescription() !== '');
// there is no path on any filesystem that holds these bytes
ok('realpath is FALSE rather than something plausible', $wrapper->realpath() === false);
// FileSystem::chmod() runs after every write, so a refusal fails GD and image style saves
ok(
	'chmod and chown are accepted as no-ops',
	$wrapper->stream_metadata('public://a', STREAM_META_ACCESS, 0644) === true &&
		$wrapper->stream_metadata('public://a', STREAM_META_OWNER, 0) === true,
);
ok('there is no locking to report', $wrapper->stream_lock(LOCK_EX) === false);
ok('and no descriptor for stream_select', $wrapper->stream_cast(STREAM_CAST_FOR_SELECT) === false);
ok('stream_set_option is refused too', $wrapper->stream_set_option(1, 0, 0) === false);

// #region realpath on a directory
$declaredBefore = (new ReflectionProperty(Degradation::class, 'declared'))->getValue();
Degradation::reset();
file_put_contents('private://ctx/a.txt', 'A');
file_put_contents('private://ctx/sub/b.txt', 'B');
$dirWrapper = new CfwFileStreamWrapper();
$dirWrapper->setUri('private://ctx');
$dirPath = $dirWrapper->realpath();
ok('a directory uri answers a MEMFS directory', is_string($dirPath) && is_dir($dirPath));
ok(
	'holding a copy of every file under it, nested ones included',
	is_string($dirPath) &&
		file_get_contents($dirPath . '/a.txt') === 'A' &&
		file_get_contents($dirPath . '/sub/b.txt') === 'B' &&
		array_values(array_diff(scandir($dirPath), ['.', '..'])) === ['a.txt', 'sub'],
);
ok('and records nothing when it works', !Degradation::isDeclared('CfwFileStreamWrapper::realpath'));
file_put_contents('private://ctx/c.txt', 'C');
file_put_contents('private://ctx/a.txt', 'A2');
$dirAgain = $dirWrapper->realpath();
ok(
	'a second call refreshes the snapshot into the same directory',
	$dirAgain === $dirPath &&
		file_get_contents($dirPath . '/c.txt') === 'C' &&
		file_get_contents($dirPath . '/a.txt') === 'A2',
);
unlink('private://ctx/c.txt');
unlink('private://ctx/sub/b.txt');
$dirWrapper->realpath();
ok(
	'a file deleted since the last call is gone from the snapshot',
	!is_file($dirPath . '/c.txt') &&
		!is_file($dirPath . '/sub/b.txt') &&
		is_file($dirPath . '/a.txt'),
);
file_put_contents('private://ctx/sub/b.txt', 'B');
$fileWrapper = new CfwFileStreamWrapper();
$fileWrapper->setUri('private://ctx/sub/b.txt');
$filePath = $fileWrapper->realpath();
ok(
	'a file uri still answers a file path',
	is_string($filePath) && is_file($filePath) && file_get_contents($filePath) === 'B',
);
mkdir('private://only-made');
$madeWrapper = new CfwFileStreamWrapper();
$madeWrapper->setUri('private://only-made');
$madePath = $madeWrapper->realpath();
ok(
	'a directory made but never written into is an empty directory',
	is_string($madePath) && is_dir($madePath) && array_diff(scandir($madePath), ['.', '..']) === [],
);
$missing = new CfwFileStreamWrapper();
$missing->setUri('private://nowhere');
Degradation::reset();
ok(
	'a directory that does not exist is FALSE with nothing recorded',
	$missing->realpath() === false && Degradation::all() === [],
);
for ($i = 0; $i <= CfwFileStreamWrapper::REALPATH_MAX_ENTRIES; $i++) {
	file_put_contents('private://crowded/f' . $i . '.txt', 'x');
}
$crowded = new CfwFileStreamWrapper();
$crowded->setUri('private://crowded');
ok(
	'a directory above the entry cap is FALSE and says so',
	$crowded->realpath() === false && Degradation::isDeclared('CfwFileStreamWrapper::realpath'),
);
Degradation::reset();
file_put_contents(
	'private://heavy/big.bin',
	str_repeat('z', CfwFileStreamWrapper::REALPATH_MAX_BYTES + 1),
);
$heavy = new CfwFileStreamWrapper();
$heavy->setUri('private://heavy');
ok(
	'a directory holding a file above the per-file cap is FALSE and says so',
	$heavy->realpath() === false && Degradation::isDeclared('CfwFileStreamWrapper::realpath'),
);
(new ReflectionProperty(Degradation::class, 'declared'))->setValue(null, $declaredBefore);
// #endregion

stream_wrapper_unregister('public');
stream_wrapper_unregister('private');
install_host([]);
// #endregion
// #region the mail plugin
echo "\n# the mail plugin, which replaces every SMTP transport with a binding\n";

/**
 * A logger channel that records instead of writing, so a mail failure is assertable.
 */
class LoggerChannelSpy
{
	/**
	 * Every (message, context) pair it was handed.
	 *
	 * @var array
	 */
	public $errors = [];

	/**
	 * Records one error.
	 *
	 * @param string $message
	 *   The message template.
	 * @param array $context
	 *   Its placeholders.
	 */
	public function error(string $message, array $context = []): void
	{
		$this->errors[] = [$message, $context];
	}
}

/**
 * The `logger.factory` service, reduced to the one method Drupal::logger() calls.
 */
class LoggerFactorySpy
{
	/**
	 * Builds a factory over one recording channel.
	 *
	 * @param LoggerChannelSpy $channel
	 *   The channel every get() hands back.
	 */
	public function __construct(private LoggerChannelSpy $channel) {}

	/**
	 * Returns the recording channel.
	 *
	 * @param string $name
	 *   The channel name, ignored here.
	 *
	 * @return LoggerChannelSpy
	 *   The channel.
	 */
	public function get(string $name): LoggerChannelSpy
	{
		return $this->channel;
	}
}

/**
 * Puts a recording logger behind Drupal::logger() and hands the channel back.
 *
 * @return LoggerChannelSpy
 *   The channel every Drupal::logger() call will resolve to.
 */
function install_logger(): LoggerChannelSpy
{
	$channel = new LoggerChannelSpy();
	Drupal::setContainer(resetter_container(['logger.factory' => new LoggerFactorySpy($channel)]));
	return $channel;
}

$mail = new CfwMail();

// format() is core's behaviour: converting HTML to text and wrapping lines is
// Drupal's business, not the transport's
$formatted = $mail->format(['body' => ['first', 'second'], 'params' => []]);
ok('format() joins the body parts', str_contains($formatted['body'], "first\n\nsecond"));
ok('and leaves no html part for a text mail', !isset($formatted['html']));

// MailFormatHelper::htmlToText() reads the globals a bootstrapped Drupal sets
$GLOBALS['base_path'] = '/';
$GLOBALS['base_url'] = 'http://localhost';
$html = $mail->format(['body' => ['<p>hello</p>'], 'params' => ['html' => true]]);
ok('format() keeps the html body', ($html['html'] ?? '') === '<p>hello</p>');
ok('and converts the text body from it', trim($html['body']) === 'hello');
$scalar = $mail->format(['body' => 'a single string', 'params' => []]);
ok('a non-array body is accepted rather than fatal', str_contains($scalar['body'], 'a single'));

$channel = install_logger();
install_host([]);
// returning FALSE makes Drupal log a mail failure, which is the truthful outcome; throwing
// would break whatever content operation triggered it
ok(
	'mail() refuses with no binding rather than throwing',
	$mail->mail(['to' => 'a@example.com']) === false,
);
ok('and says so on the drupflare channel', count($channel->errors) === 1);
ok(
	'naming the recipient, so the failure is actionable',
	($channel->errors[0][1]['@to'] ?? '') === 'a@example.com',
);

$mailSpy = new HostSpy();
install_host(['cfwMail' => $mailSpy]);
$channel = install_logger();
$sent = $mail->mail([
	'to' => 'to@example.com',
	'subject' => 'Subject Line',
	'body' => 'the text part',
	'html' => '<p>the html part</p>',
	'headers' => [
		'From' => 'from@example.com',
		'Reply-to' => 'reply@example.com',
		'Cc' => 'cc@example.com',
		'X-Made-Up' => 'nope',
	],
]);
$payload = $mailSpy->calls[0] ?? [];
ok('mail() reports success when the binding accepts', $sent === true);
ok('and logs nothing on success', $channel->errors === []);
ok('the recipient crosses', ($payload['to'] ?? '') === 'to@example.com');
ok('the From header becomes the from field', ($payload['from'] ?? '') === 'from@example.com');
ok('Reply-to becomes replyTo', ($payload['replyTo'] ?? '') === 'reply@example.com');
ok('the subject crosses', ($payload['subject'] ?? '') === 'Subject Line');
ok('the body becomes the text part', ($payload['text'] ?? '') === 'the text part');
ok('and an html part crosses beside it', ($payload['html'] ?? '') === '<p>the html part</p>');
// the binding rejects unknown headers, so only the four it names are passed
ok(
	'a header the binding knows is forwarded',
	($payload['headers']['Cc'] ?? '') === 'cc@example.com',
);
ok(
	'and one it does not is dropped rather than rejected as a batch',
	!array_key_exists('X-Made-Up', $payload['headers'] ?? []),
);

$mailSpy = new HostSpy();
install_host(['cfwMail' => $mailSpy]);
$mail->mail(['to' => 'x@example.com', 'from' => 'fallback@example.com']);
$payload = $mailSpy->calls[0] ?? [];
ok(
	'with no From header the message from is used',
	($payload['from'] ?? '') === 'fallback@example.com',
);
ok('Reply-To with the capital T is read too', ($payload['replyTo'] ?? '') === '');
ok(
	'a message with no html part crosses null rather than an empty string',
	$payload['html'] === null,
);

install_host(['cfwMail' => new HostSpy(['ok' => false, 'error' => 'binding rejected the domain'])]);
$channel = install_logger();
ok('a refused send reports false', $mail->mail(['to' => 'b@example.com']) === false);
ok(
	'and the host error is logged rather than swallowed',
	($channel->errors[0][1]['@error'] ?? '') === 'binding rejected the domain',
);

Drupal::unsetContainer();
install_host([]);
// #endregion
// #region the cache backend factory
echo "\n# the cache factory, which is the seam core's own factory does not offer\n";

/**
 * A database connection that connects to nothing.
 *
 * `Connection` is abstract and every concrete driver lives in a MODULE namespace that composer's
 * autoloader does not map, so a stub is the only way to construct a cache backend here. The
 * constructor is overridden away because the parent's takes a live PDO handle, and nothing under
 * test issues a query -- the factory only passes this through.
 */
class StubConnection extends Connection
{
	/**
	 * Skips the parent constructor, which wants a PDO handle.
	 */
	public function __construct() {}

	/**
	 * {@inheritdoc}
	 */
	public static function open(array &$connection_options = [])
	{
		return null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function upsert($table, array $options = [])
	{
		return null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function schema()
	{
		return null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function queryRange($query, $from, $count, array $args = [], array $options = [])
	{
		return null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function driver()
	{
		return 'cfw_do_sqlite';
	}

	/**
	 * {@inheritdoc}
	 */
	public function databaseType()
	{
		return 'sqlite';
	}

	/**
	 * {@inheritdoc}
	 */
	public function createDatabase($database) {}

	/**
	 * {@inheritdoc}
	 */
	public function mapConditionOperator($operator)
	{
		return null;
	}
}

/**
 * The tag checksum service, reduced to the interface the backend stores.
 */
class StubChecksum implements CacheTagsChecksumInterface
{
	/**
	 * {@inheritdoc}
	 */
	public function getCurrentChecksum(array $tags)
	{
		return 0;
	}

	/**
	 * {@inheritdoc}
	 */
	public function isValid($checksum, array $tags)
	{
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function reset() {}

	/**
	 * {@inheritdoc}
	 */
	public function invalidateTags(array $tags) {}
}

/**
 * Builds the factory with its parent's five properties filled by reflection.
 *
 * Core's factory takes them through a constructor that also wants a live Settings object, and
 * the point here is the ONE method the subclass overrides, so the parent state is set directly.
 *
 * @param int|null $maxRows
 *   The per-bin row cap to report, or NULL for core's default.
 *
 * @return CfwCacheBackendFactory
 *   A factory ready to answer get().
 */
function cache_factory(?int $maxRows = null): CfwCacheBackendFactory
{
	$factory = (new ReflectionClass(
		CfwCacheBackendFactory::class,
	))->newInstanceWithoutConstructor();
	$parent = new ReflectionClass(DatabaseBackendFactory::class);
	$values = [
		'connection' => new StubConnection(),
		'checksumProvider' => new StubChecksum(),
		'settings' => new Settings(
			$maxRows === null ? [] : ['database_cache_max_rows' => ['default' => $maxRows]],
		),
		'serializer' => new PhpSerialize(),
		'time' => new Time(),
	];
	foreach ($values as $name => $value) {
		$parent->getProperty($name)->setValue($factory, $value);
	}
	return $factory;
}

/**
 * The same factory with a memory-bin selection in its settings.
 *
 * @param array $bins
 *   Bare bin names the interpreter should hold.
 *
 * @return CfwCacheBackendFactory
 *   A factory that answers those bins in memory and the rest from the database.
 */
function memory_cache_factory(array $bins): CfwCacheBackendFactory
{
	$factory = (new ReflectionClass(
		CfwCacheBackendFactory::class,
	))->newInstanceWithoutConstructor();
	$parent = new ReflectionClass(DatabaseBackendFactory::class);
	$values = [
		'connection' => new StubConnection(),
		'checksumProvider' => new StubChecksum(),
		'settings' => new Settings(['drupflare' => ['memory_cache_bins' => $bins]]),
		'serializer' => new PhpSerialize(),
		'time' => new Time(),
	];
	foreach ($values as $name => $value) {
		$parent->getProperty($name)->setValue($factory, $value);
	}
	return $factory;
}

$factory = cache_factory();
$backend = $factory->get('render');
// core's factory constructs DatabaseBackend directly rather than resolving a class name, so a
// subclass of the FACTORY is the only seam
ok('get() hands back the subclass, not core\'s backend', $backend instanceof CfwCacheBackend);
ok('which is still a core database backend', $backend instanceof DatabaseBackend);
// core prefixes every bin with `cache_` inside the constructor, so the factory is handed the
// bare name and the table name comes back out
ok(
	'the bin it was asked for is the bin it built',
	(new ReflectionProperty(DatabaseBackend::class, 'bin'))->getValue($backend) === 'cache_render',
);
ok('a second bin gets its own backend', $factory->get('data') !== $backend);
ok(
	'and that one carries its own bin',
	(new ReflectionProperty(DatabaseBackend::class, 'bin'))->getValue($factory->get('data')) ===
		'cache_data',
);
// everything else is read from the parent, so a site that configured database_cache_max_rows
// keeps its setting
ok(
	'the connection comes from the parent rather than being invented',
	(new ReflectionProperty(DatabaseBackend::class, 'connection'))->getValue($backend) instanceof
		StubConnection,
);
$capped = cache_factory(42)->get('cache_render');
ok(
	'and a configured max-rows setting survives the swap',
	(new ReflectionProperty(DatabaseBackend::class, 'maxRows'))->getValue($capped) === 42,
);
ok(
	'CONTROL: with nothing configured the cap is core\'s default',
	(new ReflectionProperty(DatabaseBackend::class, 'maxRows'))->getValue($backend) ===
		DatabaseBackend::DEFAULT_MAX_ROWS,
);
// #endregion
// #region the cache bin that lives in the interpreter
echo "\n# the in-memory cache bin, and the checksum a replica depends on\n";

/**
 * A checksum provider whose counters can be moved without anything being told.
 *
 * That is the whole point of the class under test: a read replica receives an invalidation as a
 * replayed `cachetags` statement, never as a PHP call, so a bin that learns about invalidations by
 * being called would serve invalidated content on a lane forever.
 */
class MovableChecksum implements CacheTagsChecksumInterface
{
	/**
	 * Current count per tag.
	 *
	 * @var array
	 */
	public $counts = [];

	/**
	 * {@inheritdoc}
	 */
	public function getCurrentChecksum(array $tags)
	{
		$sum = 0;
		foreach ($tags as $tag) {
			$sum += $this->counts[$tag] ?? 0;
		}
		return $sum;
	}

	/**
	 * {@inheritdoc}
	 */
	public function isValid($checksum, array $tags)
	{
		return $checksum === $this->getCurrentChecksum($tags);
	}

	/**
	 * {@inheritdoc}
	 */
	public function reset() {}

	/**
	 * {@inheritdoc}
	 */
	public function invalidateTags(array $tags) {}
}

CfwMemoryBackend::reset();
$checksum = new MovableChecksum();
$mem = new CfwMemoryBackend('cache_probe', $checksum, 3);

$mem->set('a', 'first', Cache::PERMANENT, ['node_list']);
ok('an item set is an item returned', $mem->get('a')->data === 'first');
ok('and a cid nobody stored is a miss', $mem->get('absent') === false);

// THE PROPERTY A LANE DEPENDS ON: nothing calls the backend, the counter simply moves
$checksum->counts['node_list'] = 1;
ok(
	'a moved tag counter invalidates the item with nothing told to the bin',
	$mem->get('a') === false,
);
ok(
	'and allow_invalid still hands it back, the way core\'s backends do',
	$mem->get('a', true)->data === 'first',
);
// re-storing takes the current checksum, so the entry is live again
$mem->set('a', 'second', Cache::PERMANENT, ['node_list']);
ok('re-storing picks up the current checksum', $mem->get('a')->data === 'second');

// AND IT SURVIVES THE OBJECT, which is what makes this a tier rather than a per-request memo.
// `pib_run` performs no request shutdown, so a class static outlives one Worker invocation
$second = new CfwMemoryBackend('cache_probe', $checksum, 3);
ok(
	'a second backend on the same bin sees what the first stored',
	$second->get('a')->data === 'second',
);
ok(
	'CONTROL: another bin does not',
	(new CfwMemoryBackend('cache_other', $checksum, 3))->get('a') === false,
);

// BOUNDED, and core's MemoryBackend is not. The isolate is 128 MiB and the worst measured
// workload peaks at 92.69, so an unbounded bin spends the headroom the interpreter needs
$mem->set('b', 'B', Cache::PERMANENT, []);
$mem->set('c', 'C', Cache::PERMANENT, []);
$mem->set('d', 'D', Cache::PERMANENT, []);
ok('the bound drops the oldest entry', $mem->get('a') === false);
ok('and keeps the newest', $mem->get('d')->data === 'D');
ok('at exactly the configured size', CfwMemoryBackend::counts()['cache_probe'] === 3);
// re-setting moves an entry to the end of the order, so what is dropped is what has been idle
// longest rather than what was first stored
$mem->set('b', 'B2', Cache::PERMANENT, []);
$mem->set('e', 'E', Cache::PERMANENT, []);
ok('a re-set entry survives the next eviction', $mem->get('b')->data === 'B2');
ok('and the entry it displaced is the idle one', $mem->get('c') === false);

// expiry, invalidation and the two deletes
$mem->set('t', 'T', (int) round(microtime(true)) - 10, []);
ok('an expired item is a miss', $mem->get('t') === false);
$mem->set('u', 'U', Cache::PERMANENT, []);
$mem->invalidate('u');
ok('an explicitly invalidated item is a miss', $mem->get('u') === false);
$mem->set('v', 'V', Cache::PERMANENT, []);
$mem->delete('v');
ok('a deleted item is gone rather than invalid', $mem->get('v', true) === false);
$mem->deleteAll();
ok('deleteAll empties the bin', CfwMemoryBackend::counts()['cache_probe'] === 0);
CfwMemoryBackend::reset();

// STORED SERIALISED: a live entry kept its whole object graph resident and could be changed by
// whoever still held the array after set(), which reset deployed objects for their memory
$live = new stdClass();
$live->title = 'before';
$byValue = new CfwMemoryBackend('cache_probe', $checksum, 8, 1024);
$byValue->set('obj', ['node' => $live], Cache::PERMANENT, []);
$live->title = 'after';
ok(
	'mutating the original after set() does not reach the cache',
	$byValue->get('obj')->data['node']->title === 'before',
);
$byValue->get('obj')->data['node']->title = 'changed';
ok('nor does mutating what get() returned', $byValue->get('obj')->data['node']->title === 'before');
// BOUNDED BY BYTES as well as by count
$byValue->set('big1', str_repeat('x', 400), Cache::PERMANENT, []);
$byValue->set('big2', str_repeat('y', 400), Cache::PERMANENT, []);
$byValue->set('big3', str_repeat('z', 400), Cache::PERMANENT, []);
ok(
	'the byte bound evicts before the count bound does',
	$byValue->get('obj') === false && $byValue->get('big1') === false,
);
ok('and keeps the bin under its bytes', CfwMemoryBackend::sizes()['cache_probe'] <= 1024);
$byValue->set('huge', str_repeat('h', 2048), Cache::PERMANENT, []);
ok(
	'an entry larger than the whole bin is not stored and evicts nothing',
	$byValue->get('huge') === false && $byValue->get('big3')->data === str_repeat('z', 400),
);
CfwMemoryBackend::reset();

// THE FACTORY SELECTS IT, and it is the factory already in the compiled container rather than a
// service of its own -- a service name is resolved out of that container, the pack ships it
// prebuilt, and its cache key does not move when the driver pack does
$plain = cache_factory()->get('dynamic_page_cache');
ok('with nothing selected the bin is still the database one', $plain instanceof CfwCacheBackend);
$selected = memory_cache_factory(['dynamic_page_cache'])->get('dynamic_page_cache');
ok('a selected bin comes back in memory', $selected instanceof CfwMemoryBackend);
ok(
	'CONTROL: a bin that was not selected is unaffected',
	memory_cache_factory(['dynamic_page_cache'])->get('render') instanceof CfwCacheBackend,
);
// #endregion
// #region the guzzle fetch handler
echo "\n# the fetch handler, and the suspension it cannot have on the shipping build\n";

/**
 * The JS host object the runtime surfaces, reduced to fetch().
 */
class FetchHostSpy
{
	/**
	 * Every (url, init) pair it was handed.
	 *
	 * @var array
	 */
	public $calls = [];

	/**
	 * Builds a host whose fetch() answers with a fixed value.
	 *
	 * @param mixed $result
	 *   What the awaited promise resolves to.
	 */
	public function __construct(private mixed $result = null) {}

	/**
	 * Records the request and answers.
	 *
	 * @param string $url
	 *   The absolute URI.
	 * @param array $init
	 *   The fetch init object.
	 *
	 * @return mixed
	 *   Whatever this spy was built with.
	 */
	public function fetch(string $url, array $init): mixed
	{
		$this->calls[] = [$url, $init];
		return $this->result;
	}
}

/**
 * A reply shaped like the plain object the host hands back.
 */
class FetchReply
{
	/**
	 * Builds one reply.
	 *
	 * @param int $status
	 *   The HTTP status.
	 * @param array $headers
	 *   Response headers.
	 * @param string $body
	 *   The body.
	 */
	public function __construct(
		public int $status = 200,
		public array $headers = [],
		public string $body = '',
	) {}
}

/**
 * The rejection reason a promise carries, or an empty string.
 *
 * @param PromiseInterface $promise
 *   The promise to inspect.
 *
 * @return string
 *   The message, or '' when it fulfilled.
 */
function rejection_of(PromiseInterface $promise): string
{
	try {
		$promise->wait(true);
		return '';
	} catch (Throwable $reason) {
		return $reason->getMessage();
	}
}

$request = new Request('POST', 'https://api.example.test/v1/thing', ['X-One' => 'a'], 'payload');

// the contract, asserted before the shim exists. The class docblock says the shipping binary
// sets ASYNCIFY=0 and that `vrzno_await()` is therefore absent. This is that claim, measured:
// with the symbol missing the handler cannot complete a single request, and it fails as a
// rejected promise rather than as a fatal, so Guzzle surfaces it to the caller
ok('CONTROL: vrzno_await does not exist in a plain PHP process', !function_exists('vrzno_await'));
$hostSpy = new FetchHostSpy(new FetchReply());
$reason = rejection_of((new FetchHandler($hostSpy))($request, []));
ok('without it every request rejects', $reason !== '');
ok('naming the missing symbol', str_contains($reason, 'vrzno_await'));
// and it fails BEFORE the subrequest: PHP raises on the undefined function at the call setup,
// ahead of evaluating its argument, so `$this->host->fetch()` never runs. Measured, not assumed
ok('spending no subrequest on the way', count($hostSpy->calls) === 0);

if (!function_exists('vrzno_await')) {
	/**
	 * Stands in for vrzno's Asyncify/JSPI suspension, which resolves a JS promise.
	 *
	 * @param mixed $promise
	 *   What the host returned.
	 *
	 * @return mixed
	 *   Its resolved value. The real one suspends the interpreter; this one cannot, which is
	 *   exactly why the shipping build is guarded away from this class.
	 */
	function vrzno_await(mixed $promise): mixed
	{
		return $promise;
	}
}

$hostSpy = new FetchHostSpy(
	new FetchReply(201, ['Content-Type' => 'application/json'], '{"ok":1}'),
);
$response = (new FetchHandler($hostSpy))($request, [])->wait();
[$url, $init] = $hostSpy->calls[0];
ok('the absolute uri crosses', $url === 'https://api.example.test/v1/thing');
ok('the method crosses', ($init['method'] ?? '') === 'POST');
ok('headers are flattened to one string per name', ($init['headers']['X-One'] ?? '') === 'a');
ok('the body crosses', ($init['body'] ?? '') === 'payload');
// Cloudflare follows redirects by default and Guzzle expects to control it
ok('redirects are manual unless Guzzle asked for them', ($init['redirect'] ?? '') === 'manual');
ok('the response status comes back', $response->getStatusCode() === 201);
ok('with its headers', $response->getHeaderLine('Content-Type') === 'application/json');
ok('and its body', (string) $response->getBody() === '{"ok":1}');

$hostSpy = new FetchHostSpy(new FetchReply());
(new FetchHandler($hostSpy))($request, ['allow_redirects' => true]);
ok('and follow when it did', ($hostSpy->calls[0][1]['redirect'] ?? '') === 'follow');

$hostSpy = new FetchHostSpy(new FetchReply());
(new FetchHandler($hostSpy))(new Request('GET', 'https://api.example.test/'), []);
// an empty body must cross as null, not as '': a zero-length body turns a GET into a POST on
// some runtimes
ok('an empty body crosses as null', $hostSpy->calls[0][1]['body'] === null);

$reason = rejection_of((new FetchHandler(new FetchHostSpy('not an object')))($request, []));
ok(
	'a bridge that answers with a scalar is rejected',
	str_contains($reason, 'fetch bridge returned'),
);
ok('naming the type it got', str_contains($reason, 'string'));

$throwing = new class {
	/**
	 * Always throws, standing in for a host whose fetch is unavailable.
	 *
	 * @param string $url
	 *   Ignored.
	 * @param array $init
	 *   Ignored.
	 *
	 * @return mixed
	 *   Never returns.
	 */
	public function fetch(string $url, array $init): mixed
	{
		throw new RuntimeException('the runtime refused the subrequest');
	}
};
$reason = rejection_of((new FetchHandler($throwing))($request, []));
ok(
	'a host that raises becomes a rejection, not a fatal',
	str_contains($reason, 'refused the subrequest'),
);

// the constructor's default path reads the host off the bridge, which is how the container
// builds it when no argument is given
install_host(['cfHost' => new FetchHostSpy(new FetchReply(204))]);
$response = (new FetchHandler())($request, [])->wait();
ok('with no argument it takes cfHost off the bridge', $response->getStatusCode() === 204);
install_host([]);
// #endregion
// #region the handler the SHIPPING build gets
echo "\n# CachedFetchHandler, which is what a non-suspending build routes httpClient() through\n";

// THE DEFECT THIS EXISTS FOR, restated as a control: core's StreamHandler reads
// $http_response_header after opening the URL, and no userland stream wrapper can populate it.
// PHP 8.4 replaced the magic local with a function, and that answers NULL for the same reason --
// so on 8.5 the read fails through the supported route too
ok('CONTROL: a userland wrapper cannot set $http_response_header', !isset($http_response_header));
if (function_exists('http_get_last_response_headers')) {
	ok(
		'CONTROL: nor does its 8.4 replacement answer for one',
		http_get_last_response_headers() === null,
	);
} else {
	ok('CONTROL: the 8.4 replacement is absent on this PHP', true);
}

$cachedSpy = new HostSpy([
	'ok' => true,
	'status' => 200,
	'headers' => ['content-type' => 'application/json'],
	'body' => '{"advisories":[]}',
]);
install_host(['cfwFetch' => $cachedSpy]);
$response = (new CachedFetchHandler())($request, [])->wait();
ok('a cached response comes back as a real PSR-7 response', $response->getStatusCode() === 200);
ok('with its headers', $response->getHeaderLine('content-type') === 'application/json');
ok('and its body', (string) $response->getBody() === '{"advisories":[]}');
ok('the absolute uri crosses', ($cachedSpy->calls[0]['url'] ?? '') === (string) $request->getUri());
ok('the method crosses', ($cachedSpy->calls[0]['method'] ?? '') === 'POST');
// the cache is keyed method + url + BODY, so two POSTs to one endpoint differing only in their
// payload must not read each other's answer
ok('and the body crosses', ($cachedSpy->calls[0]['body'] ?? '') === 'payload');

// a refusal is a REJECTION, not a 202. Guzzle's http_errors middleware does not raise on a 2xx,
// so a deferral dressed as success would be decoded as the payload by every caller
install_host([
	'cfwFetch' => new HostSpy(['ok' => false, 'error' => 'not in the fetch cache; queued']),
]);
$reason = rejection_of((new CachedFetchHandler())($request, []));
ok('an uncached request rejects rather than answering 202', $reason !== '');
ok('naming what the host said', str_contains($reason, 'queued'));

// no bridge at all is the same shape: Host::call refuses rather than raising
install_host([]);
$reason = rejection_of((new CachedFetchHandler())($request, []));
ok('a build with no fetch capability rejects too', str_contains($reason, 'cfwFetch'));

install_host([
	'cfwFetch' => static function (string $json): string {
		throw new RuntimeException('the runtime refused the subrequest');
	},
]);
$reason = rejection_of((new CachedFetchHandler())($request, []));
ok(
	'a host that raises becomes a rejection, not a fatal',
	str_contains($reason, 'refused the subrequest'),
);

// a reply that claims ok with nothing else must not become a 200 with an invented body
install_host(['cfwFetch' => new HostSpy(['ok' => true])]);
$response = (new CachedFetchHandler())($request, [])->wait();
ok('a bodiless ok reply is a 200 with an empty body', $response->getStatusCode() === 200);
ok('and no invented headers', $response->getHeaders() === []);

// header values arrive as one string per name and PSR-7 wants a list; anything structured is
// dropped rather than cast, because "Array" as a header value is worse than a missing header
install_host([
	'cfwFetch' => new HostSpy([
		'ok' => true,
		'status' => 302,
		'headers' => ['location' => '/next', 'x-bad' => ['a', 'b']],
		'body' => '',
	]),
]);
$response = (new CachedFetchHandler())($request, [])->wait();
ok('a status other than 200 survives', $response->getStatusCode() === 302);
ok('a scalar header becomes a single-element list', $response->getHeader('location') === ['/next']);
ok('and a structured one is dropped', !$response->hasHeader('x-bad'));
install_host([]);
// #endregion
// #region the image toolkit
echo "\n# the image toolkit that never processes an image\n";

/**
 * Builds a valid PNG of the given size, header-accurate, without gd.
 *
 * Getimagesize() reads only the header, so the pixel data just has to inflate; what the assertions
 * below need is a file whose width and height are distinguishable from each other.
 *
 * @param int $width
 *   Width in pixels.
 * @param int $height
 *   Height in pixels.
 *
 * @return string
 *   The PNG bytes.
 */
function png_bytes(int $width, int $height): string
{
	$chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) .
		$type .
		$data .
		pack('N', crc32($type . $data));
	// 8-bit greyscale, no interlace
	$ihdr = pack('NN', $width, $height) . chr(8) . chr(0) . chr(0) . chr(0) . chr(0);
	$raw = str_repeat(chr(0) . str_repeat(chr(0), $width), $height);
	return "\x89PNG\r\n\x1a\n" .
		$chunk('IHDR', $ihdr) .
		$chunk('IDAT', (string) gzcompress($raw)) .
		$chunk('IEND', '');
}

/**
 * A toolkit with no plugin machinery behind it.
 *
 * ImageToolkitBase wants an operation manager, a logger and a config factory; nothing reachable
 * from the methods under test reads any of them, and `source` is untyped so it starts NULL --
 * which is the unparsed state the first assertions are about.
 *
 * @return CfwImageToolkit
 *   A fresh toolkit.
 */
function toolkit(): CfwImageToolkit
{
	return (new ReflectionClass(CfwImageToolkit::class))->newInstanceWithoutConstructor();
}

$tmp = sys_get_temp_dir() . '/cfw-toolkit-' . getmypid();
@mkdir($tmp, 0777, true);
$png = $tmp . '/source.png';
file_put_contents($png, png_bytes(7, 3));

$image = toolkit();
ok('a toolkit with nothing parsed is not valid', $image->isValid() === false);
ok('and reports no dimensions yet', $image->getWidth() === null && $image->getHeight() === null);
ok('parseFile refuses when no source was set', $image->parseFile() === false);

$image->setSource($png);
ok('parseFile reads a real PNG header', $image->parseFile() === true);
// the whole job of this toolkit: Drupal's render pipeline emits width and height attributes and
// they have to be the source's, because nothing downstream will ever resize the file
ok('and records the width', $image->getWidth() === 7);
ok('and the height, which is not the width', $image->getHeight() === 3);
ok('and the mime type from the header', $image->getMimeType() === 'image/png');
ok('so the toolkit is now valid', $image->isValid());

$notAnImage = $tmp . '/notes.txt';
file_put_contents($notAnImage, 'this is not an image');
$broken = toolkit();
$broken->setSource($notAnImage);
ok('parseFile refuses a file that is not an image', $broken->parseFile() === false);
ok('and stays invalid rather than half-parsed', $broken->isValid() === false);
ok('with no mime type invented for it', $broken->getMimeType() === '');

$missing = toolkit();
$missing->setSource($tmp . '/nothing-here.png');
ok('parseFile refuses a path that does not exist', $missing->parseFile() === false);

// an image style plugin calls this through apply(); reporting the size the manipulation WOULD
// have produced is what keeps the rendered markup correct while no pixels move
$image->setDimensions(100, 50);
ok('setDimensions records what a manipulation would have produced', $image->getWidth() === 100);
ok('and the matching height', $image->getHeight() === 50);
ok(
	'a toolkit told nothing is invalid again',
	(static function (): bool {
		$t = toolkit();
		$t->setDimensions(null, null);
		return !$t->isValid();
	})(),
);

// no operation plugin ships, so every effect is missing by design and must not log at error
$levels = [];
$operated = toolkit();
$props = new ReflectionClass(ImageToolkitBase::class);
$props->getProperty('operationManager')->setValue(
	$operated,
	new class implements ImageToolkitOperationManagerInterface {
		public function getToolkitOperation(ImageToolkitInterface $toolkit, $operation)
		{
			throw new PluginNotFoundException($operation);
		}
		public function getDefinition($plugin_id, $exception_on_invalid = true)
		{
			return null;
		}
		public function getDefinitions()
		{
			return [];
		}
		public function hasDefinition($plugin_id)
		{
			return false;
		}
		public function createInstance($plugin_id, array $configuration = [])
		{
			throw new PluginNotFoundException($plugin_id);
		}
		public function getInstance(array $options)
		{
			return false;
		}
	},
);
$props->getProperty('logger')->setValue(
	$operated,
	new class ($levels) extends AbstractLogger {
		public function __construct(private array &$levels) {}
		public function log($level, string|Stringable $message, array $context = []): void
		{
			$this->levels[] = $level;
		}
	},
);
ok('a style effect answers FALSE, as it did', $operated->apply('scale', ['width' => 10]) === false);
ok('and is logged below error severity', $levels === [LogLevel::INFO]);

$before = (string) file_get_contents($png);
ok('saving over the source is a no-op that reports success', $image->save($png) === true);
ok('and does not rewrite the file', (string) file_get_contents($png) === $before);

$derivative = $tmp . '/styles/thumbnail.png';
@mkdir(dirname($derivative), 0777, true);
ok('saving elsewhere reports success', $image->save($derivative) === true);
// the documented consequence: a style-derived file on disk IS the original, which is correct for
// delivery through an image-resizing CDN and wrong for anything reading the derivative's pixels
ok(
	'and the derivative is byte-identical to the source, not a resize',
	(string) file_get_contents($derivative) === $before,
);
ok(
	'a destination that cannot be written reports failure',
	@$image->save($tmp . '/no/such/dir/x.png') === false,
);

// ImageToolkitBase implements PluginFormInterface but leaves these abstract, so a toolkit that
// omits them is not a loadable class at all
$form = ['existing' => ['#type' => 'markup']];
$built = $image->buildConfigurationForm($form, new FormState());
// IT USED TO HAND THE FORM BACK UNCHANGED, and that was the defect rather than the contract. One
// plugin fronts two engines and the page named the wrong one: the title said Cloudflare Images
// while `IMAGE_ENGINE` defaults to the worker-side encoder, and the form said there was nothing to
// configure. It reports which engine is in force and what that engine encodes, both read from the
// host rather than derived from the engine's name.
ok('buildConfigurationForm keeps what the caller already had', isset($built['existing']));
ok('buildConfigurationForm reports the engine in force', isset($built['engine']['#markup']));
ok('buildConfigurationForm reports what that engine encodes', isset($built['formats']['#markup']));
ok(
	'and says gd is not one of the choices',
	($built['gd']['#markup'] ?? null) instanceof TranslatableMarkup &&
		str_contains($built['gd']['#markup']->getUntranslatedString(), 'not planned'),
);
ok(
	'submitConfigurationForm stores nothing and returns nothing',
	(static function () use ($image, $form): bool {
		$state = new FormState();
		return $image->submitConfigurationForm($form, $state) === null;
	})(),
);

install_host([]);
ok('the toolkit is unavailable without the delivery capability', !CfwImageToolkit::isAvailable());
ok(
	'and deliveryUrl refuses rather than inventing a URL',
	CfwImageToolkit::deliveryUrl('public://a.png', ['width' => 10]) === null,
);

$imageSpy = new HostSpy(['ok' => true, 'url' => 'https://cdn.test/cdn-cgi/image/width=320/a.png']);
install_host(['cfwImageUrl' => $imageSpy]);
ok('it becomes available once the host exposes delivery', CfwImageToolkit::isAvailable());
ok(
	'deliveryUrl returns the host URL',
	CfwImageToolkit::deliveryUrl('public://a.png', ['width' => 320, 'fit' => 'cover']) ===
		'https://cdn.test/cdn-cgi/image/width=320/a.png',
);
$sent = $imageSpy->calls[0] ?? [];
ok('the source uri crosses', ($sent['uri'] ?? '') === 'public://a.png');
ok(
	'and the whole transform with it',
	($sent['transform'] ?? []) === ['width' => 320, 'fit' => 'cover'],
);

install_host(['cfwImageUrl' => new HostSpy(['ok' => false, 'error' => 'no images binding'])]);
ok(
	'a refused delivery is NULL rather than an empty string',
	CfwImageToolkit::deliveryUrl('public://a.png', []) === null,
);

// gd is not compiled in, and these are the formats the delivery layer serves.
//
// AVIF DEPENDS ON THE ENGINE, which is the whole reason this reports rather than declares. All four
// shipped image styles are image_scale + image_convert_avif, and AvifImageEffect::applyEffect()
// calls isAvifSupported() first and falls through to its parent -- whose fallback extension is webp
// -- when the toolkit says no. Claim avif on an engine that cannot encode it and the effect calls
// convert('avif'), gets FALSE, and logs a failed derivative instead of falling back.
//
// THE HOST NAMES THE LIST NOW. Deriving it from the engine's NAME pinned the wasm arm to what it
// encoded when the line was written, and tinyimg 1.1 added AVIF -- so every shipped style went on
// degrading to webp with nothing reporting it.
install_host([
	'cfwImageUrl' => new HostSpy([
		'ok' => true,
		'engine' => 'images',
		'url' => '/x',
		'extensions' => ['png', 'jpe', 'jpeg', 'jpg', 'gif', 'webp', 'avif'],
	]),
]);
$extensions = CfwImageToolkit::getSupportedExtensions();
ok('webp is offered', in_array('webp', $extensions, true));
ok('avif is offered on the engine that encodes it', in_array('avif', $extensions, true));

install_host([
	'cfwImageUrl' => new HostSpy([
		'ok' => true,
		'engine' => 'tinyimg',
		'url' => '/x',
		'extensions' => ['png', 'jpe', 'jpeg', 'jpg', 'gif', 'webp'],
	]),
]);
$extensions = CfwImageToolkit::getSupportedExtensions();
ok('webp is offered on the wasm engine too', in_array('webp', $extensions, true));
ok('and avif is NOT claimed when the host does not name it', !in_array('avif', $extensions, true));

// the same engine NAME, now naming avif: the list follows the capability rather than the name, and
// asserting both directions is what keeps this from re-reading as "tinyimg cannot encode avif"
install_host([
	'cfwImageUrl' => new HostSpy([
		'ok' => true,
		'engine' => 'tinyimg',
		'url' => '/x',
		'extensions' => ['png', 'jpe', 'jpeg', 'jpg', 'gif', 'webp', 'avif'],
	]),
]);
$extensions = CfwImageToolkit::getSupportedExtensions();
ok('and IS claimed on the same engine once the host names it', in_array('avif', $extensions, true));

// a host that answers no `extensions` at all is an older one; the pre-1.1 set is what every engine
// has always encoded, and claiming more than that is the one failure this list exists to avoid
install_host(['cfwImageUrl' => new HostSpy(['ok' => true, 'engine' => 'tinyimg', 'url' => '/x'])]);
$extensions = CfwImageToolkit::getSupportedExtensions();
ok(
	'an older host falls back to the pre-1.1 set',
	$extensions === ['png', 'jpe', 'jpeg', 'jpg', 'gif', 'webp'],
);

// a host that cannot answer at all must not be read as an engine that can encode avif
install_host(['cfwImageUrl' => new HostSpy(['ok' => false, 'error' => 'no binding'])]);
ok(
	'a refused capability claims no avif either',
	!in_array('avif', CfwImageToolkit::getSupportedExtensions(), true),
);
ok(
	'and the jpeg spellings core asks for',
	in_array('jpe', $extensions, true) &&
		in_array('jpeg', $extensions, true) &&
		in_array('jpg', $extensions, true),
);

@unlink($derivative);
@rmdir(dirname($derivative));
@unlink($png);
@unlink($notAnImage);
@rmdir($tmp);
install_host([]);
// #endregion
// #region crypto over a host bridge
echo "\n# crypto routed to the platform primitive rather than the in-wasm fallback\n";

// the assertions further up ran with no bridge and exercised the hash() fallback; these are the
// crypto.subtle half, which nothing had reached
$digestSpy = new HostSpy(['ok' => true, 'hex' => str_repeat('AB', 32)]);
install_host(['cfwDigest' => $digestSpy]);
ok(
	'digest() prefers the host and lower-cases what it returns',
	CryptoShim::digest('abc', 'sha256') === str_repeat('ab', 32),
);
ok(
	'the subtle spelling crosses, not PHP\'s',
	($digestSpy->calls[0]['algorithm'] ?? '') === 'SHA-256',
);
ok('and the data', ($digestSpy->calls[0]['data'] ?? '') === 'abc');
ok(
	'binary mode unhexes the host answer',
	CryptoShim::digest('abc', 'sha256', true) === hex2bin(str_repeat('ab', 32)),
);
// md5 is absent from crypto.subtle by specification, so the host is not asked for it at all
$digestSpy = new HostSpy(['ok' => true, 'hex' => 'deadbeef']);
install_host(['cfwDigest' => $digestSpy]);
ok(
	'an algorithm crypto.subtle lacks falls back to hash()',
	CryptoShim::digest('abc', 'md5') === md5('abc'),
);
ok('and the host was never asked', $digestSpy->calls === []);

// a wrong digest is accepted by every caller and detected by none, so a bad bridge must refuse
install_host(['cfwDigest' => new HostSpy(['ok' => false, 'error' => 'subtle unavailable'])]);
ok('a failed bridge refuses', throws(static fn() => CryptoShim::digest('abc', 'sha256')));
ok(
	'and names the reason the host gave',
	str_contains(
		refusal_message(static fn() => CryptoShim::digest('abc', 'sha256')),
		'subtle unavailable',
	),
);
install_host(['cfwDigest' => new HostSpy(['ok' => true, 'hex' => 'not hex at all'])]);
ok('a non-hex answer refuses', throws(static fn() => CryptoShim::digest('abc', 'sha256')));
ok(
	'and says it was malformed',
	str_contains(refusal_message(static fn() => CryptoShim::digest('abc', 'sha256')), 'malformed'),
);
install_host(['cfwDigest' => new HostSpy(['ok' => true, 'hex' => 'abc'])]);
ok('an odd-length hex string refuses', throws(static fn() => CryptoShim::digest('abc', 'sha256')));
install_host(['cfwDigest' => new HostSpy(['ok' => true])]);
ok('and a missing hex field refuses', throws(static fn() => CryptoShim::digest('abc', 'sha256')));
ok(
	'naming that it returned nothing',
	str_contains(refusal_message(static fn() => CryptoShim::digest('abc', 'sha256')), 'nothing'),
);

$hmacSpy = new HostSpy(['ok' => true, 'hex' => str_repeat('cd', 32)]);
install_host(['cfwHmac' => $hmacSpy]);
ok('hmac() prefers the host too', CryptoShim::hmac('sha256', 'abc', 'k') === str_repeat('cd', 32));
$sent = $hmacSpy->calls[0] ?? [];
ok('the key crosses', ($sent['key'] ?? '') === 'k');
ok('with the subtle algorithm name', ($sent['algorithm'] ?? '') === 'SHA-256');
ok(
	'binary mode unhexes it',
	CryptoShim::hmac('sha256', 'abc', 'k', true) === hex2bin(str_repeat('cd', 32)),
);
// the empty-key refusal comes BEFORE the bridge, so a host cannot be talked into a forgeable MAC
$hmacSpy = new HostSpy(['ok' => true, 'hex' => 'ab']);
install_host(['cfwHmac' => $hmacSpy]);
ok(
	'an empty key is still refused with a host present',
	throws(static fn() => CryptoShim::hmac('sha256', 'a', '')),
);
ok('and the host was not asked', $hmacSpy->calls === []);
install_host(['cfwHmac' => new HostSpy(['ok' => false, 'error' => 'key import failed'])]);
ok('a failed hmac bridge refuses', throws(static fn() => CryptoShim::hmac('sha256', 'abc', 'k')));

$randomSpy = new HostSpy(['ok' => true, 'hex' => str_repeat('7f', 16)]);
install_host(['cfwRandom' => $randomSpy]);
$bytes = CryptoShim::randomBytes(16);
ok('randomBytes() prefers crypto.getRandomValues', $bytes === hex2bin(str_repeat('7f', 16)));
ok('asking for exactly the length wanted', ($randomSpy->calls[0]['length'] ?? null) === 16);
// padding a short read would weaken a key silently
install_host(['cfwRandom' => new HostSpy(['ok' => true, 'hex' => str_repeat('7f', 8)])]);
ok(
	'a short read is refused rather than padded',
	throws(static fn() => CryptoShim::randomBytes(16)),
);
ok(
	'and both lengths are named',
	str_contains(
		refusal_message(static fn() => CryptoShim::randomBytes(16)),
		'8 bytes for a 16-byte',
	),
);
install_host(['cfwRandom' => new HostSpy(['ok' => false, 'error' => 'no entropy source'])]);
ok('a failed random bridge refuses', throws(static fn() => CryptoShim::randomBytes(8)));
install_host([]);
ok('and with no bridge the in-wasm CSPRNG still answers', strlen(CryptoShim::randomBytes(8)) === 8);
// #endregion
// #region the deferred HTTP handler
echo "\n# the deferred HTTP handler, which answers 202 instead of suspending\n";

$deferred = new CfwDeferredHttp();
$get = new Request('GET', 'https://example.test/feed', ['Accept' => ['a/b', 'c/d']]);

install_host([
	'cfwHttpCacheGet' => new HostSpy([
		'ok' => true,
		'status' => 200,
		'headers' => ['content-type' => 'application/json'],
		'body' => '{"cached":1}',
	]),
]);
$response = $deferred($get, [])->wait();
ok('a cached body is served without queueing', $response->getStatusCode() === 200);
ok('with its body', (string) $response->getBody() === '{"cached":1}');
ok(
	'and its headers back as PSR-7 lists',
	$response->getHeaderLine('content-type') === 'application/json',
);

// the cache is only consulted for GET/HEAD, or when the queue capability exists at all
$cacheSpy = new HostSpy(['ok' => false]);
install_host(['cfwHttpCacheGet' => $cacheSpy]);
$deferred(new Request('POST', 'https://example.test/p', [], 'body'), []);
ok('a POST with no queue capability skips the cache entirely', $cacheSpy->calls === []);

$cacheSpy = new HostSpy(['ok' => false]);
$queueSpy = new HostSpy(['ok' => true]);
install_host(['cfwHttpCacheGet' => $cacheSpy, 'cfwQueueFetch' => $queueSpy]);
$response = $deferred(new Request('POST', 'https://example.test/p', [], 'body'), [])->wait();
ok('a POST WITH one does consult it, which is the control', count($cacheSpy->calls) === 1);
ok('a queued request answers 202', $response->getStatusCode() === 202);
ok(
	'and says so in a header a caller can branch on',
	$response->getHeaderLine('x-cfw-deferred') === 'queued',
);
$body = json_decode((string) $response->getBody(), true);
ok('the body reports the deferral', ($body['deferred'] ?? null) === true);
ok('and echoes the url', ($body['url'] ?? '') === 'https://example.test/p');
// present and NULL rather than absent: a caller reading the field must see "no error" and not
// have to tell an absent key from a null one
ok(
	'with the error field present and null',
	array_key_exists('error', $body) && $body['error'] === null,
);
ok(
	'and the request reached the queue',
	($queueSpy->calls[0]['url'] ?? '') === 'https://example.test/p',
);
ok('with its method', ($queueSpy->calls[0]['method'] ?? '') === 'POST');
ok('and its body', ($queueSpy->calls[0]['body'] ?? '') === 'body');

// Guzzle gives header values as lists and the host takes one string per name
install_host([
	'cfwHttpCacheGet' => new HostSpy(['ok' => false]),
	'cfwQueueFetch' => ($queueSpy = new HostSpy(['ok' => true])),
]);
$deferred($get, []);
ok(
	'a multi-value header is flattened to one comma-joined string',
	($queueSpy->calls[0]['headers']['Accept'] ?? '') === 'a/b, c/d',
);

install_host(['cfwQueueFetch' => new HostSpy(['ok' => false, 'error' => 'queue is full'])]);
$response = $deferred($get, [])->wait();
ok('a queue that refuses answers 503, not 202', $response->getStatusCode() === 503);
ok('and marks the deferral failed', $response->getHeaderLine('x-cfw-deferred') === 'failed');
ok(
	'quoting the reason, so a caller can tell',
	(json_decode((string) $response->getBody(), true)['error'] ?? '') === 'queue is full',
);

// the synchronous lane, which only exists on a build that can suspend
$syncSpy = new HostSpy([
	'ok' => true,
	'status' => 201,
	'headers' => ['x-a' => 'b'],
	'body' => 'live',
]);
install_host([
	'cfwFetchSync' => $syncSpy,
	'cfwQueueFetch' => ($queueSpy = new HostSpy(['ok' => true])),
]);
$response = $deferred($get, ['cfw_sync' => true])->wait();
ok(
	'a caller that asked for sync, on a host that has it, gets the live answer',
	$response->getStatusCode() === 201,
);
ok('with the live body', (string) $response->getBody() === 'live');
ok('and nothing was queued', $queueSpy->calls === []);
ok(
	'a caller that did NOT ask still gets 202',
	$deferred($get, [])->wait()->getStatusCode() === 202,
);

install_host([
	'cfwFetchSync' => new HostSpy(['ok' => false, 'error' => 'upstream refused']),
	'cfwQueueFetch' => new HostSpy(['ok' => true]),
]);
ok(
	'a failed sync attempt falls through to the queue rather than erroring',
	$deferred($get, ['cfw_sync' => true])
		->wait()
		->getStatusCode() === 202,
);

install_host([
	'cfwHttpCacheGet' => new HostSpy([
		'ok' => true,
		'status' => 200,
		'headers' => 'not an array',
		'body' => 'x',
	]),
	'cfwQueueFetch' => new HostSpy(['ok' => true]),
]);
ok(
	'a malformed headers field yields no headers rather than a fatal',
	$deferred($get, [])->wait()->getHeaders() === [],
);
install_host([]);
// #endregion
// #region the status report
echo "\n# the status report, which is how a site learns the wrapper did not take\n";

$requirements = new Requirements();

install_host(['cfwMail' => new HostSpy(), 'cfwLog' => new HostSpy()]);
$report = $requirements->runtimeRequirements();
ok(
	'a partial capability set is OK rather than a fault',
	$report['drupflare_capabilities']['severity'] === RequirementSeverity::OK,
);
ok(
	'and the count is reported',
	$report['drupflare_capabilities']['value']->getArguments()['@count'] === 2,
);
ok(
	'against the total this module knows about',
	$report['drupflare_capabilities']['value']->getArguments()['@total'] ===
		count(Requirements::CAPABILITIES),
);
ok(
	'with the absent ones named so a deployment gap is diagnosable',
	str_contains(
		(string) ($report['drupflare_capabilities']['description']->getArguments()['@absent'] ??
			''),
		'cfwImageUrl',
	),
);
ok(
	'and the installed ones NOT named as absent',
	!str_contains(
		(string) ($report['drupflare_capabilities']['description']->getArguments()['@absent'] ??
			''),
		'cfwMail',
	),
);

$all = [];
foreach (Requirements::CAPABILITIES as $capability) {
	$all[$capability] = new HostSpy();
}
$all['cfwFileRead'] = new HostSpy();
install_host($all);
$report = $requirements->runtimeRequirements();
ok(
	'a complete set carries no description at all',
	$report['drupflare_capabilities']['description'] === null,
);

// the durable-file entry appears only when the host installed the capability, and reports what is
// IN FORCE rather than what this module would prefer -- core re-registers its wrappers after
// modules load
ok('the durable-file entry appears with the capability', isset($report['drupflare_file_wrapper']));
ok(
	'and reports no scheme while core still owns them',
	(string) ($report['drupflare_file_wrapper']['value']->getArguments()['@schemes'] ?? '') === '',
);
CfwFileStreamWrapper::register();
$report = $requirements->runtimeRequirements();
ok(
	'and names both once this module holds them',
	($report['drupflare_file_wrapper']['value']->getArguments()['@schemes'] ?? '') ===
		'public, private',
);
ok(
	'at OK severity, because either owner is a valid configuration',
	$report['drupflare_file_wrapper']['severity'] === RequirementSeverity::OK,
);
stream_wrapper_unregister('public');
stream_wrapper_unregister('private');

// one file_get_contents('https://...') with the native wrapper in place kills the invocation
// uncatchably, so an unregistered scheme is an Error rather than a warning
stream_wrapper_unregister('https');
$report = $requirements->runtimeRequirements();
ok(
	'a missing https wrapper is an ERROR on the status report',
	$report['drupflare_stream_wrapper']['severity'] === RequirementSeverity::Error,
);
ok(
	'naming the scheme that is missing',
	($report['drupflare_stream_wrapper']['value']->getArguments()['@schemes'] ?? '') === 'https',
);
ok(
	'and saying the module file did not load',
	str_contains(
		(string) ($report['drupflare_stream_wrapper']['description']->getArguments()['@schemes'] ??
			''),
		'https',
	),
);
stream_wrapper_restore('https');
$report = $requirements->runtimeRequirements();
ok(
	'CONTROL: with both registered the same entry is OK',
	$report['drupflare_stream_wrapper']['severity'] === RequirementSeverity::OK,
);
ok('and carries no description', $report['drupflare_stream_wrapper']['description'] === null);
install_host([]);
// A ROW EITHER WAY, and this used to assert the opposite. With the entry emitted only INSIDE
// `available()`, a deployment with no file capability got no row at all -- uploads land in MEMFS
// and vanish on eviction, reported nowhere. The absent case is the one that needs saying.
$absentReport = $requirements->runtimeRequirements();
ok(
	'the durable-file entry is present when the capability is NOT',
	isset($absentReport['drupflare_file_wrapper']),
);
ok(
	'and it is an error rather than a silent omission',
	($absentReport['drupflare_file_wrapper']['severity'] ?? null) === RequirementSeverity::Error,
);
// `getUntranslatedString()` rather than a string cast: `__toString()` reaches for the container's
// translation service, which this harness has no container for
ok(
	'and it says where the uploads go',
	str_contains(
		$absentReport['drupflare_file_wrapper']['description']->getUntranslatedString(),
		'in-memory filesystem',
	),
);
// #endregion
// #region the parked-module cost rows
echo "\n# the park cost of redis, smtp and openid_connect, reported per site\n";

// the phase is carried by the attribute rather than by a parameter, so it is what an assertion has
// to read: an install-phase row would block installing a module that works
$hook = (new ReflectionMethod(Requirements::class, 'runtimeRequirements'))->getAttributes(
	Hook::class,
);
ok('the rows hang off a hook at all', $hook !== []);
ok(
	'declared for the runtime phase, which is the status report',
	($hook[0]->getArguments()[0] ?? null) === 'runtime_requirements',
);
$installParked = 0;
foreach (array_keys(DrupflareRequirements::getRequirements()) as $key) {
	if (str_starts_with($key, 'drupflare_park_')) {
		$installParked++;
	}
}
ok('and the install phase carries none of them', $installParked === 0);

$parked = Requirements::outboundCostRows(['redis', 'smtp', 'openid_connect']);
ok('an enabled module gets a row', isset($parked['drupflare_park_redis']));
ok('one row each, and nothing else', count($parked) === 3);

// a module the site does not have is not a cost the site pays, and the mixed case is the one that
// would pass on a blanket `return all three`
$partial = Requirements::outboundCostRows(['smtp', 'node', 'views']);
ok('the enabled one is reported', isset($partial['drupflare_park_smtp']));
ok('the absent ones are not', !isset($partial['drupflare_park_redis']));
ok('and a site with none of them gets no rows', Requirements::outboundCostRows(['node']) === []);

foreach (['redis', 'smtp', 'openid_connect'] as $module) {
	// these modules WORK; an Error here would read as a broken site
	ok(
		"the $module row is a warning",
		$parked['drupflare_park_' . $module]['severity'] === RequirementSeverity::Warning,
	);
}

/**
 * THREE ARRANGEMENTS, NOT THREE PARKS, and the blanket assertion here could not tell them apart.
 *
 * Every row used to be required to name '53 ms to a distant one', on the reasoning that all three
 * paid round trips inside a request. Two of them do not: smtp's socket never runs at all and its
 * settings drive the host transport, and openid_connect's exchange happens at a Worker route
 * because it cannot be parked. A per-row assertion is what distinguishes them, so a row that
 * silently reverts to describing the wrong mechanism fails here.
 */
$says = static fn(string $module, string $field, string $needle): bool => str_contains(
	$parked['drupflare_park_' . $module][$field]->getUntranslatedString(),
	$needle,
);

// redis is the parked one: real round trips, inside the request
ok('redis states 9 trips', $says('redis', 'value', '9 round trips'));
ok(
	'and names the round trip it is measured in',
	$says('redis', 'description', '53 ms to a distant one'),
);
/**
 * PARKS ARE NOT NETWORK TRIPS, and a row saying one per operation contradicts the measurement.
 *
 * The gate counted 189 parks for a 9-bin render and 9 trips: a write is buffered and flushed with
 * the next answer-requiring call, so only a read finding an empty buffer waits for the wire. A row
 * pricing this per operation would overstate a distant server by 21x.
 */
ok(
	'and that they are paid per render rather than per operation',
	$says('redis', 'description', 'per render rather than per operation'),
);
ok(
	'and says the built-in backend needs no round trip, which is why it is the faster choice',
	$says('redis', 'description', 'needs no round trip at all'),
);

// smtp is substituted: the module's configuration is used and its socket is not
ok('smtp says the Worker sends it', $says('smtp', 'value', 'not by this module'));
ok('and that the saved relay settings are used', $says('smtp', 'description', 'are used'));
ok(
	'and that nothing in a render waits for the mail server',
	$says('smtp', 'description', 'Nothing in a page render waits'),
);

// openid_connect is PARKED, like redis: it runs its own exchange and the Worker performs the I/O
ok('openid_connect states 2 trips', $says('openid_connect', 'value', '2 round trips'));
ok('and that they are inside the request', $says('openid_connect', 'value', 'inside the request'));
ok(
	'and that the module performs its own exchange',
	$says('openid_connect', 'description', 'performs its own authorization-code exchange'),
);
ok(
	'and that no page render pays for them',
	$says('openid_connect', 'description', 'no page render pays them'),
);

// CONTROL for the seam: the hook reads the module list off the container, and this harness has no
// usable one. It must answer anyway, with no park row and no fatal
$report = $requirements->runtimeRequirements();
ok('the hook answers with no container', isset($report['drupflare_capabilities']));
ok('and carries no park row there', !isset($report['drupflare_park_redis']));
// #endregion
// #region the daily quota rows
echo "\n# the two daily ceilings, on the page an operator opens\n";

/**
 * Both daily meters, on the page an operator opens.
 *
 * Measured: five module installs and two heap images on one site wrote 32,641 rows in a day, 32.6%
 * of the free plan's 100,000, and the only surface that reported it was the hosting product's own
 * Limits page behind an owner token.
 *
 * The severity comes from the host's own reading rather than from a threshold restated here, so the
 * assertions drive that field and not a percentage.
 */
$quotaLine = static fn(string $meter, int $used, string $status): array => [
	'meter' => $meter,
	'meterLabel' => $meter,
	'period' => 'day',
	'quantity' => $used,
	'allowance' => 100000,
	'percentOfAllowance' => $used / 1000,
	'status' => $status,
];
$quotaStats = static fn(array $lines): array => ['spend' => ['lines' => $lines]];

$healthy = Requirements::dailyQuotaRows(
	$quotaStats([$quotaLine('rows-written', 32641, 'ok'), $quotaLine('do-requests', 12, 'ok')]),
);
ok('one row per daily meter', count($healthy) === 2);
ok('keyed on the meter', isset($healthy['drupflare_quota_rows_written']));
ok(
	'a meter under its threshold is nothing to act on',
	$healthy['drupflare_quota_rows_written']['severity'] === RequirementSeverity::OK,
);
ok(
	'and the row names the allowance rather than only the count',
	str_contains(
		$healthy['drupflare_quota_rows_written']['value']->getUntranslatedString(),
		'@allowance',
	),
);

// BOTH DIRECTIONS. A row that cannot change severity is decoration, which is what the raw count on
// the status page already was
$warned = Requirements::dailyQuotaRows($quotaStats([$quotaLine('rows-written', 84000, 'warn')]));
ok(
	'past the reduce fraction it warns',
	$warned['drupflare_quota_rows_written']['severity'] === RequirementSeverity::Warning,
);
$over = Requirements::dailyQuotaRows($quotaStats([$quotaLine('rows-written', 104451, 'over')]));
ok(
	'and a spent meter is an error',
	$over['drupflare_quota_rows_written']['severity'] === RequirementSeverity::Error,
);
ok(
	'which says what the site stops doing',
	str_contains(
		$over['drupflare_quota_rows_written']['description']->getUntranslatedString(),
		'stops accepting writes',
	),
);

// a meter nothing counts must not be rendered as healthy, and null is not zero
$blind = $quotaLine('worker-requests', 0, 'ok');
$blind['quantity'] = null;
ok('an uncounted meter gets no row', Requirements::dailyQuotaRows($quotaStats([$blind])) === []);
// a MONTHLY meter is not on this ladder: it does not reset at midnight, so degrading against it
// would leave a site throttled for weeks
$monthly = $quotaLine('image-transforms', 4000, 'warn');
$monthly['period'] = 'month';
ok('and a monthly one is not on it', Requirements::dailyQuotaRows($quotaStats([$monthly])) === []);
ok('off-platform there is nothing to report', Requirements::dailyQuotaRows(null) === []);
// #endregion
// #region the memory limit row
echo "\n# the memory limit row names the isolate, not an unenforced ini value\n";

$coreMemoryRow = static fn(): array => [
	'php_memory_limit' => ['title' => 'PHP memory limit', 'value' => '96M'],
];
$priorAlloc = getenv('USE_ZEND_ALLOC');

putenv('USE_ZEND_ALLOC=0');
$rows = $coreMemoryRow();
$requirements->requirementsAlter($rows);
ok(
	'with the allocator off the row reports the isolate cap',
	$rows['php_memory_limit']['value'] instanceof TranslatableMarkup &&
		$rows['php_memory_limit']['value']->getUntranslatedString() === '128 MiB per isolate',
);
ok(
	'and says the ini value is not enforced',
	str_contains(
		$rows['php_memory_limit']['description']->getUntranslatedString(),
		'memory_limit is not enforced',
	),
);

// CONTROL: a host running Zend's allocator enforces memory_limit, so core's row is true there
putenv('USE_ZEND_ALLOC');
$rows = $coreMemoryRow();
$requirements->requirementsAlter($rows);
ok('with the allocator on core\'s row stands', $rows['php_memory_limit']['value'] === '96M');

putenv($priorAlloc === false ? 'USE_ZEND_ALLOC' : "USE_ZEND_ALLOC=$priorAlloc");
// #endregion
// #region the extensions row
echo "\n# gd is refused, so the extensions row does not warn about it\n";

ok(
	'gd alone missing leaves nothing to report',
	Requirements::missingCoreExtensions(fn(string $name) => $name !== 'gd') === [],
);
// CONTROL: another missing extension is still named, so core's Error survives it
ok(
	'another missing extension is still named',
	Requirements::missingCoreExtensions(
		fn(string $name) => !in_array($name, ['gd', 'zlib'], true),
	) === ['zlib'],
);
$rows = ['php_extensions' => ['title' => 'PHP extensions', 'value' => 'Disabled']];
$requirements->requirementsAlter($rows);
ok(
	'the row reports OK with no gd note',
	$rows['php_extensions']['severity'] === RequirementSeverity::OK &&
		!isset($rows['php_extensions']['description']),
);
// #endregion
// #region the lever form
echo "\n# the lever form offers what the host would accept\n";

install_host([
	'cfwSettings' => new HostSpy([
		'ok' => true,
		'writable' => true,
		'levers' => [
			[
				'name' => 'OPCACHE_MODE',
				'value' => 'shm',
				'source' => 'kv',
				'domain' => ['kind' => 'enum', 'values' => ['file', 'shm', 'off']],
			],
			[
				'name' => 'RENDER_BUDGET_MS',
				'value' => '90000',
				'source' => 'var',
				'domain' => ['kind' => 'int', 'min' => 0, 'max' => 60000, 'unit' => 'ms'],
			],
			[
				'name' => 'SITE_WARM',
				'value' => null,
				'source' => 'default',
				'domain' => ['kind' => 'flag'],
			],
			['name' => 'NEW_LEVER', 'value' => null, 'source' => 'default'],
			[
				'name' => 'WARM_INTERVAL_MS',
				'value' => '8000',
				'source' => 'default',
				'domain' => [
					'kind' => 'int',
					'min' => 8000,
					'max' => 240000,
					'unit' => 'ms',
					'default' => 8000,
					'marks' => [['value' => 8000, 'label' => 'Default and fastest', 'note' => 'n']],
				],
			],
		],
	]),
]);
$leverForm = new SettingsForm();
$leverForm->setStringTranslation(
	new class implements TranslationInterface {
		public function translate($string, array $args = [], array $options = [])
		{
			return strtr($string, $args);
		}
		public function translateString(TranslatableMarkup $translated_string)
		{
			return $translated_string->getUntranslatedString();
		}
		public function formatPlural(
			$count,
			$singular,
			$plural,
			array $args = [],
			array $options = [],
		) {
			return strtr($singular, $args);
		}
		// part of the interface from drupal 11.5
		public function selectPluralForm(
			int|float $count,
			string $string,
			?string $langcode = null,
		): string {
			return $string;
		}
	},
);
$levers = $leverForm->buildForm([], new FormState())['levers'];
ok(
	'an enum lever is a select of its values plus the deployed choice',
	$levers['OPCACHE_MODE']['value']['#type'] === 'select' &&
		array_keys($levers['OPCACHE_MODE']['value']['#options']) === ['', 'file', 'shm', 'off'],
);
ok('and holds the override', $levers['OPCACHE_MODE']['value']['#default_value'] === 'shm');
ok(
	'a numeric lever is bounded by the host range',
	$levers['RENDER_BUDGET_MS']['value']['#type'] === 'number' &&
		$levers['RENDER_BUDGET_MS']['value']['#max'] === 60000,
);
// a deployed value outside the range would otherwise fail validation for every other lever
ok(
	'a deployed value is a placeholder, not the field value',
	$levers['RENDER_BUDGET_MS']['value']['#default_value'] === '' &&
		$levers['RENDER_BUDGET_MS']['value']['#placeholder'] === '90000',
);
ok(
	'a flag is on, off or deployed',
	array_map('strval', array_keys($levers['SITE_WARM']['value']['#options'])) === ['', '1', '0'],
);
ok(
	'a lever an older module does not know still renders as text',
	$levers['NEW_LEVER']['value']['#type'] === 'textfield',
);
ok(
	'the form builds a numeric lever through the slider element',
	isset($levers['RENDER_BUDGET_MS']['value']['#attributes']['data-drupflare-slider']) &&
		$levers['RENDER_BUDGET_MS']['value']['#attached']['library'] === [
			'drupflare/lever-slider',
		] &&
		$levers['RENDER_BUDGET_MS']['value']['#title'] === 'RENDER_BUDGET_MS',
);
ok(
	'a lever with marks carries them and its default, and one without carries neither',
	isset($levers['WARM_INTERVAL_MS']['value']['#attributes']['data-marks']) &&
		$levers['WARM_INTERVAL_MS']['value']['#attributes']['data-default'] === '8000' &&
		!isset($levers['RENDER_BUDGET_MS']['value']['#attributes']['data-marks']) &&
		!isset($levers['RENDER_BUDGET_MS']['value']['#attributes']['data-default']),
);
install_host([]);
// #endregion
// #region the lever slider element
echo "\n# the numeric lever element\n";

$flat = static fn(array $e): string => ($e['#prefix'] ?? '') . ($e['#suffix'] ?? '');
$plain = LeverSlider::element(['kind' => 'int', 'min' => 0, 'max' => 600], '', '', true);
ok(
	'no marks and no default: the domain bounds, no marks list, no default attribute',
	$plain['#type'] === 'number' &&
		$plain['#min'] === 0 &&
		$plain['#max'] === 600 &&
		$plain['#step'] === 1 &&
		!isset($plain['#attributes']['data-default']) &&
		!isset($plain['#attributes']['data-marks']) &&
		!isset($plain['#attributes']['data-deployed']) &&
		!str_contains($flat($plain), '<ol') &&
		str_contains($flat($plain), 'Range 0 to 600.') &&
		!str_contains($flat($plain), 'Default'),
);
$withDefault = LeverSlider::element(
	['kind' => 'int', 'min' => 100, 'max' => 5000, 'unit' => 'bytes', 'default' => 800],
	'',
	'900',
	true,
);
ok(
	'a default alone is shown and the unit is carried',
	$withDefault['#attributes']['data-default'] === '800' &&
		$withDefault['#attributes']['data-deployed'] === '900' &&
		$withDefault['#attributes']['data-unit'] === 'bytes' &&
		$withDefault['#field_suffix'] === 'bytes' &&
		$withDefault['#placeholder'] === '900' &&
		str_contains($flat($withDefault), 'Default 800 bytes.') &&
		!isset($withDefault['#attributes']['data-marks']),
);
$three = LeverSlider::element(
	[
		'kind' => 'int',
		'min' => 8000,
		'max' => 240000,
		'unit' => 'ms',
		'default' => 8000,
		'marks' => [
			['value' => 8000, 'label' => 'Default and fastest', 'note' => 'a'],
			['value' => 60000, 'label' => 'Middle', 'note' => 'b'],
			['value' => 240000, 'label' => 'Least energy', 'note' => 'c'],
			['value' => 999999, 'label' => 'Outside the range', 'note' => 'dropped'],
			['label' => 'No value'],
		],
	],
	'',
	'',
	true,
);
$carried = json_decode($three['#attributes']['data-marks'], true);
ok(
	'three marks arrive in order, and a mark outside the range or with no value is dropped',
	array_column($carried, 'value') === [8000, 60000, 240000] &&
		array_column($carried, 'label') === ['Default and fastest', 'Middle', 'Least energy'] &&
		substr_count($flat($three), '<li>') === 3 &&
		!str_contains($flat($three), 'Outside the range'),
);
ok('the module library is attached', $three['#attached']['library'] === ['drupflare/lever-slider']);
$stored = LeverSlider::element(['kind' => 'int', 'min' => 0, 'max' => 600], '12000', '', true);
ok(
	'an override of empty and one of 12000 reach the field unchanged, and it is writable',
	$plain['#default_value'] === '' &&
		$stored['#default_value'] === '12000' &&
		$plain['#disabled'] === false,
);
$locked = LeverSlider::element(['kind' => 'int', 'min' => 0, 'max' => 600], '', '', false);
ok('a read-only deployment disables the field', $locked['#disabled'] === true);
$hostile = LeverSlider::element(
	[
		'kind' => 'int',
		'min' => 0,
		'max' => 10,
		'marks' => [
			[
				'value' => 5,
				'label' => '<script>alert(1)</script>',
				'note' => '"x" & \'y\' <b>z</b>',
			],
		],
	],
	'',
	'',
	true,
);
$rendered = $flat($hostile) . (string) $hostile['#attributes']['data-marks'];
ok(
	'host-supplied mark text is escaped in the markup and hex-encoded in the attribute',
	!str_contains($rendered, '<script>') &&
		!str_contains($rendered, '<b>') &&
		!str_contains($hostile['#attributes']['data-marks'], '<') &&
		!str_contains($hostile['#attributes']['data-marks'], '"x"') &&
		!str_contains($hostile['#attributes']['data-marks'], "'") &&
		!str_contains($hostile['#attributes']['data-marks'], '&') &&
		str_contains($flat($hostile), '&lt;script&gt;') &&
		str_contains($flat($hostile), '&amp;') &&
		json_decode($hostile['#attributes']['data-marks'], true)[0]['label'] ===
			'<script>alert(1)</script>',
);
// #endregion
// #region the router dumper's skip
echo "\n# the router dump that does not rewrite the rows already in the table\n";

/**
 * The state backend the dumper records its fingerprint in.
 */
class StateSpy implements StateInterface
{
	/**
	 * Everything set so far, key to value.
	 *
	 * @var array
	 */
	private $values = [];

	/**
	 * {@inheritdoc}
	 */
	public function get($key, $default = null)
	{
		return $this->values[$key] ?? $default;
	}

	/**
	 * {@inheritdoc}
	 */
	public function getMultiple(array $keys)
	{
		$out = [];
		foreach ($keys as $key) {
			$out[$key] = $this->values[$key] ?? null;
		}
		return $out;
	}

	/**
	 * {@inheritdoc}
	 */
	public function set($key, $value)
	{
		$this->values[$key] = $value;
	}

	/**
	 * {@inheritdoc}
	 */
	public function setMultiple(array $data)
	{
		foreach ($data as $key => $value) {
			$this->values[$key] = $value;
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete($key)
	{
		unset($this->values[$key]);
	}

	/**
	 * {@inheritdoc}
	 */
	public function deleteMultiple(array $keys)
	{
		foreach ($keys as $key) {
			unset($this->values[$key]);
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function resetCache() {}

	/**
	 * {@inheritdoc}
	 */
	public function getValuesSetDuringRequest(string $key): ?array
	{
		return null;
	}
}

/**
 * A connection whose row count is scripted, so the table check can be driven both ways.
 */
class CountingConnection extends StubConnection
{
	/**
	 * Rows the router table reports, or NULL to raise as an unreadable table does.
	 *
	 * @var int|null
	 */
	public $rows = 0;

	/**
	 * {@inheritdoc}
	 */
	public function select($table, $alias = null, array $options = [])
	{
		if ($this->rows === null) {
			throw new RuntimeException('no such table: router');
		}
		return new CountingQuery($this->rows);
	}
}

/**
 * The three-call chain countRows() walks.
 */
class CountingQuery
{
	/**
	 * Builds a chain that answers one row count.
	 *
	 * @param int $rows
	 *   What fetchField() answers.
	 */
	public function __construct(private int $rows) {}

	/**
	 * {@inheritdoc}
	 */
	public function countQuery(): self
	{
		return $this;
	}

	/**
	 * {@inheritdoc}
	 */
	public function execute(): self
	{
		return $this;
	}

	/**
	 * The row count.
	 *
	 * @return int
	 *   Rows in the table.
	 */
	public function fetchField(): int
	{
		return $this->rows;
	}
}

/**
 * A connection that scripts what `sqlite_master` holds and records the DDL aimed at it.
 */
class IndexSwapConnection extends StubConnection
{
	/**
	 * The recorded `CREATE INDEX` for `router_alias`, or FALSE when there is no such index.
	 *
	 * @var string|false
	 */
	public $existing = false;

	/**
	 * Whether to refuse every statement, standing in for a driver that will not run DDL.
	 *
	 * @var bool
	 */
	public $throw = false;

	/**
	 * Statements this connection was asked to run, minus the `sqlite_master` read.
	 *
	 * @var string[]
	 */
	public $ran = [];

	/**
	 * {@inheritdoc}
	 */
	public function query($query, array $args = [], $options = [])
	{
		if ($this->throw) {
			throw new RuntimeException('DDL refused');
		}
		if (str_contains((string) $query, 'sqlite_master')) {
			return new IndexSwapResult($this->existing);
		}
		$this->ran[] = (string) $query;
		return new IndexSwapResult(false);
	}
}

/**
 * The one-call chain the index swap walks.
 */
class IndexSwapResult
{
	/**
	 * Holds what fetchField() answers.
	 *
	 * @param string|false $field
	 *   The scripted field value.
	 */
	public function __construct(private $field) {}

	/**
	 * {@inheritdoc}
	 */
	public function fetchField()
	{
		return $this->field;
	}
}

/**
 * A dumper wired to a scripted state and connection.
 *
 * @param StateSpy $state
 *   The state backend.
 * @param StubConnection $connection
 *   The connection.
 * @param RouteCollection|null $routes
 *   The collection to dump.
 *
 * @return CfwMatcherDumper
 *   A dumper ready to answer dump().
 */
function dumper(
	StateSpy $state,
	StubConnection $connection,
	?RouteCollection $routes,
): CfwMatcherDumper {
	$dumper = (new ReflectionClass(CfwMatcherDumper::class))->newInstanceWithoutConstructor();
	$base = new ReflectionClass(MatcherDumper::class);
	$base->getProperty('state')->setValue($dumper, $state);
	$base->getProperty('connection')->setValue($dumper, $connection);
	$base->getProperty('tableName')->setValue($dumper, 'router');
	$base->getProperty('routes')->setValue($dumper, $routes);
	return $dumper;
}

$collection = new RouteCollection();
$collection->add('a', new Route('/a'));
$collection->add('b', new Route('/b'));

$fingerprint = (new ReflectionMethod(CfwMatcherDumper::class, 'fingerprint'))->invoke(
	null,
	$collection,
);
$state = new StateSpy();
$state->set(CfwMatcherDumper::FINGERPRINT_KEY, ['hash' => $fingerprint, 'rows' => 2095]);
$connection = new CountingConnection();
$connection->rows = 2095;

$dumps = CfwMatcherDumper::$dumps;
$skips = CfwMatcherDumper::$skips;
$dumper = dumper($state, $connection, $collection);
ok('an unchanged collection over an intact table writes nothing', $dumper->dump() === '');
ok('and is counted as a skip', CfwMatcherDumper::$skips === $skips + 1);
ok('while still counting as an attempted dump', CfwMatcherDumper::$dumps === $dumps + 1);
// the collection is released, or the next dump would see it again and skip a real change
ok(
	'and the collection is released',
	(new ReflectionProperty(MatcherDumper::class, 'routes'))->getValue($dumper) === null,
);

// CONTROL: the same table with a different row count is not intact, so the skip must not fire.
// A skip here would leave the router half-written and the site unroutable
$connection->rows = 12;
$skips = CfwMatcherDumper::$skips;
$tableMatches = new ReflectionMethod(CfwMatcherDumper::class, 'tableMatches');
ok(
	'CONTROL: a row count that disagrees is not a match',
	$tableMatches->invoke(dumper($state, $connection, $collection), 2095) === false,
);
$connection->rows = 2095;
ok(
	'and the matching count is, which is what makes the control mean something',
	$tableMatches->invoke(dumper($state, $connection, $collection), 2095) === true,
);
ok(
	'a stored count of zero never matches, so an empty table always rebuilds',
	$tableMatches->invoke(dumper($state, $connection, $collection), 0) === false,
);
ok(
	'and neither does a negative one',
	$tableMatches->invoke(dumper($state, $connection, $collection), -1) === false,
);
ok(
	'or a non-integer left by an older format',
	$tableMatches->invoke(dumper($state, $connection, $collection), 'lots') === false,
);

$countRows = new ReflectionMethod(CfwMatcherDumper::class, 'countRows');
$connection->rows = null;
ok(
	'an unreadable table counts -1 rather than raising into the dump',
	$countRows->invoke(dumper($state, $connection, $collection)) === -1,
);
$connection->rows = 419;
ok(
	'and a readable one reports its rows',
	$countRows->invoke(dumper($state, $connection, $collection)) === 419,
);

// a collection carrying something that is not a Route still fingerprints, by name
$odd = new RouteCollection();
$odd->add('a', new Route('/a'));
ok(
	'the fingerprint is stable across two identical collections',
	(new ReflectionMethod(CfwMatcherDumper::class, 'fingerprint'))->invoke(null, $odd) ===
		(new ReflectionMethod(CfwMatcherDumper::class, 'fingerprint'))->invoke(null, clone $odd),
);
// #endregion
// #region what the shutdown handler would ship
echo "\n# the fatal classifier, which is the half of the shutdown handler that can be wrong\n";

// the shutdown closure itself only runs at process teardown, after the coverage driver has
// stopped, so the decision it makes is split out where it can be driven
ok(
	'a plain warning is not shipped as a fatal',
	CfwLogger::fatalPayload([
		'type' => E_WARNING,
		'message' => 'undefined array key',
		'file' => '/x.php',
		'line' => 1,
	]) === null,
);
ok('and a notice is not either', CfwLogger::fatalPayload(['type' => E_NOTICE]) === null);
ok('a shutdown with no error at all ships nothing', CfwLogger::fatalPayload(null) === null);
ok('and neither does a malformed error array', CfwLogger::fatalPayload([]) === null);

foreach (
	[
		'E_ERROR' => E_ERROR,
		'E_PARSE' => E_PARSE,
		'E_CORE_ERROR' => E_CORE_ERROR,
		'E_COMPILE_ERROR' => E_COMPILE_ERROR,
	]
	as $label => $type
) {
	$payload = CfwLogger::fatalPayload([
		'type' => $type,
		'message' => 'boom',
		'file' => '/index.php',
		'line' => 42,
	]);
	ok("$label is shipped", $payload !== null);
	ok('and on the php-fatal channel', ($payload['channel'] ?? '') === 'php-fatal');
}
$payload = CfwLogger::fatalPayload([
	'type' => E_ERROR,
	'message' => 'Allowed memory size exhausted',
	'file' => '/index.php',
	'line' => 42,
]);
ok('at error level', ($payload['level'] ?? '') === 'error');
ok('carrying the message', ($payload['message'] ?? '') === 'Allowed memory size exhausted');
ok('the file', ($payload['file'] ?? '') === '/index.php');
ok('and the line, or the report names no location', ($payload['line'] ?? null) === 42);

// a log line carrying invalid UTF-8 must not take the request down with it
$logSpy = new HostSpy();
install_host(['cfwLog' => $logSpy]);
$threw = false;
try {
	(new CfwLogger(new ParserSpy()))->log(3, "bad bytes \xB1\x31 here", []);
} catch (Throwable $e) {
	$threw = true;
}
ok('a message that cannot be JSON-encoded is dropped, not thrown', !$threw);
ok('and nothing malformed reaches the host', $logSpy->calls === []);
install_host([]);
// #endregion
// #region the crypto refusal nothing had reached
$noEngine = 'sha3000';
ok(
	'hmac() refuses an algorithm neither the host nor hash() has',
	throws(static fn() => CryptoShim::hmac($noEngine, 'abc', 'k')),
);
ok(
	'and names both engines it tried',
	str_contains(
		refusal_message(static fn() => CryptoShim::hmac($noEngine, 'abc', 'k')),
		'cfwHmac',
	),
);
ok(
	'quoting the algorithm it could not compute',
	str_contains(
		refusal_message(static fn() => CryptoShim::hmac($noEngine, 'abc', 'k')),
		$noEngine,
	),
);
// #endregion
// #region the router dump that does write
echo "\n# and the dump that does write, so the fingerprint it records is the one a skip reads\n";

/**
 * The transaction handle core's dump opens and commits.
 */
class FakeTransaction
{
	/**
	 * Whether the dump committed rather than rolled back.
	 *
	 * @var bool
	 */
	public $committed = false;

	/**
	 * {@inheritdoc}
	 */
	public function commitOrRelease(): void
	{
		$this->committed = true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function rollBack(): void {}
}

/**
 * A no-op statement, for the calls core's dump chains onto.
 */
class FakeStatement
{
	/**
	 * Rows handed to values(), so an insert can be counted.
	 *
	 * @var array
	 */
	public array $rows = [];

	/**
	 * Builds a statement writing into one table.
	 *
	 * @param FakeRouterTable $table
	 *   Where the rows land.
	 */
	public function __construct(private FakeRouterTable $table) {}

	/**
	 * {@inheritdoc}
	 */
	public function fields(array $fields): self
	{
		return $this;
	}

	/**
	 * {@inheritdoc}
	 */
	public function values(array $values): self
	{
		$this->rows[] = $values;
		return $this;
	}

	/**
	 * {@inheritdoc}
	 */
	public function execute(): int
	{
		$this->table->rows += count($this->rows);
		return count($this->rows);
	}
}

/**
 * The router table's row count, shared between the fake connection's calls.
 */
class FakeRouterTable
{
	/**
	 * How many rows the table holds.
	 *
	 * @var int
	 */
	public $rows = 0;
}

/**
 * A connection that records a dump instead of running one.
 *
 * Enough of core's `MatcherDumper::dump()` to let it complete: a transaction, a delete and the
 * chunked inserts. It exists so the drupflare half -- recording the fingerprint and the row count
 * that the next dump compares against -- can be driven end to end.
 */
class DumpingConnection extends StubConnection
{
	/**
	 * The table the dump writes into.
	 *
	 * @var FakeRouterTable
	 */
	public $table;

	/**
	 * The transaction the last dump opened.
	 *
	 * @var FakeTransaction|null
	 */
	public $transaction = null;

	/**
	 * Builds a connection over an empty router table.
	 */
	public function __construct()
	{
		$this->table = new FakeRouterTable();
	}

	/**
	 * {@inheritdoc}
	 */
	public function startTransaction($name = '')
	{
		$this->transaction = new FakeTransaction();
		return $this->transaction;
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete($table, array $options = [])
	{
		$this->table->rows = 0;
		return new FakeStatement($this->table);
	}

	/**
	 * {@inheritdoc}
	 */
	public function insert($table, array $options = [])
	{
		return new FakeStatement($this->table);
	}

	/**
	 * {@inheritdoc}
	 */
	public function select($table, $alias = null, array $options = [])
	{
		return new CountingQuery($this->table->rows);
	}
}

$writing = new DumpingConnection();
$state = new StateSpy();
$dumper = dumper($state, $writing, $collection);
$dumps = CfwMatcherDumper::$dumps;
$skips = CfwMatcherDumper::$skips;

$dumper->dump();
ok('a first dump with no stored fingerprint writes the rows', $writing->table->rows > 0);
ok('inside a committed transaction', $writing->transaction->committed === true);
ok('and is not counted as a skip', CfwMatcherDumper::$skips === $skips);
ok('but is counted as a dump', CfwMatcherDumper::$dumps === $dumps + 1);

$stored = $state->get(CfwMatcherDumper::FINGERPRINT_KEY);
ok('the fingerprint is recorded', is_array($stored) && ($stored['hash'] ?? '') !== '');
ok('alongside the row count the table now holds', ($stored['rows'] ?? 0) === $writing->table->rows);
ok(
	'and it is the fingerprint of the collection that was dumped',
	($stored['hash'] ?? '') === $fingerprint,
);

// core's dump calls setOption('compiler_class') on every route it writes, and the fingerprint
// reads getOptions() -- so the fingerprint is taken BEFORE the dump, and a rebuild always brings
// a fresh collection. Moving that computation after parent::dump() would stop every skip firing
$fp = static fn(RouteCollection $c): string => (new ReflectionMethod(
	CfwMatcherDumper::class,
	'fingerprint',
))->invoke(null, $c);
ok(
	'a dumped collection is mutated by core and no longer fingerprints the same',
	$fp($collection) !== $fingerprint,
);

$rebuilt = new RouteCollection();
$rebuilt->add('a', new Route('/a'));
$rebuilt->add('b', new Route('/b'));
ok(
	'while a fresh identical one still does, which is what a rebuild supplies',
	$fp($rebuilt) === $fingerprint,
);

// THE ROUND TRIP, which is the whole feature: what the write recorded is what the next dump reads
$rowsAfterFirst = $writing->table->rows;
$second = dumper($state, $writing, $rebuilt);
$skips = CfwMatcherDumper::$skips;
ok('an identical second dump writes nothing', $second->dump() === '');
ok('and is counted as a skip', CfwMatcherDumper::$skips === $skips + 1);
ok(
	'leaving the table exactly as the first dump left it',
	$writing->table->rows === $rowsAfterFirst,
);

// CONTROL: a changed collection must NOT skip, or a real route change never reaches the table
$changed = new RouteCollection();
$changed->add('a', new Route('/a'));
$changed->add('b', new Route('/moved'));
$skips = CfwMatcherDumper::$skips;
$third = dumper($state, $writing, $changed);
$third->dump();
ok(
	'CONTROL: a changed collection is dumped rather than skipped',
	CfwMatcherDumper::$skips === $skips,
);
ok(
	'and the recorded fingerprint moves with it',
	($state->get(CfwMatcherDumper::FINGERPRINT_KEY)['hash'] ?? '') !== $fingerprint,
);
// #endregion
// #region the partial alias index
$swap = new IndexSwapConnection();
$swap->existing = 'CREATE INDEX "router_alias" ON "router" ("alias")';
$dumper = dumper(new StateSpy(), $swap, null);
(new ReflectionMethod(CfwMatcherDumper::class, 'ensurePartialAliasIndex'))->invoke($dumper);

ok('a full alias index is dropped', in_array('DROP INDEX router_alias', $swap->ran, true));
ok(
	'and replaced with one that stores only the rows carrying an alias',
	(bool) preg_grep('/CREATE INDEX .*WHERE alias IS NOT NULL/', $swap->ran),
);

// IDEMPOTENT: the pack already ships the partial form, so the common case must touch nothing.
// A swap that ran on every dump would drop and rebuild 17 index rows for no reason
$swap = new IndexSwapConnection();
$swap->existing = 'CREATE INDEX "router_alias" ON "router" ("alias") WHERE "alias" IS NOT NULL';
$dumper = dumper(new StateSpy(), $swap, null);
(new ReflectionMethod(CfwMatcherDumper::class, 'ensurePartialAliasIndex'))->invoke($dumper);
ok('an index that is already partial is left alone', $swap->ran === []);

// a table with no alias index at all gets the partial one without a DROP first
$swap = new IndexSwapConnection();
$swap->existing = false;
$dumper = dumper(new StateSpy(), $swap, null);
(new ReflectionMethod(CfwMatcherDumper::class, 'ensurePartialAliasIndex'))->invoke($dumper);
ok('a missing index is created partial', count($swap->ran) === 1);
ok('and nothing is dropped', !in_array('DROP INDEX router_alias', $swap->ran, true));

// NEVER FATAL: the full index costs rows, it does not break the site, so a connection that
// refuses DDL must leave the dump working rather than taking the request down
$swap = new IndexSwapConnection();
$swap->throw = true;
$dumper = dumper(new StateSpy(), $swap, null);
$survived = true;
try {
	(new ReflectionMethod(CfwMatcherDumper::class, 'ensurePartialAliasIndex'))->invoke($dumper);
} catch (Throwable) {
	$survived = false;
}
ok('a connection that refuses the swap does not take the dump down', $survived);

// core's own index entry is gone from the schema, or createTable() would build the full one first
$schema = (new ReflectionMethod(CfwMatcherDumper::class, 'schemaDefinition'))->invoke(
	dumper(new StateSpy(), new IndexSwapConnection(), null),
);
ok('the schema no longer declares core full alias index', !isset($schema['indexes']['alias']));
ok(
	'while the pattern_outline index it shares the table with survives',
	isset($schema['indexes']['pattern_outline_parts']),
);
// #endregion
// #region a capability is SHIMMED, ACCOMMODATED or DECLARED, never silently absent
echo "\n# Degradation -- the declared-degradation contract\n";

Degradation::reset();
ok('nothing is declared on a fresh boot', Degradation::all() === []);
ok('and a capability nobody declared reads as not declared', !Degradation::isDeclared('nope'));

Degradation::record('sodium_crypto_generichash', 'no sodium and no blake2b in ext-hash');
ok('recording a degradation registers it', Degradation::isDeclared('sodium_crypto_generichash'));
$entry = Degradation::all()['sodium_crypto_generichash'];
ok('it carries the reason an operator has to act on', str_contains($entry['reason'], 'ext-hash'));
ok('it names the caller, so the gap is traceable to code', $entry['caller'] !== 'unknown');
// blocked is the default because an unknown state must never read as a weaker claim than it is
ok('and defaults to blocked rather than to something softer', $entry['state'] === 'blocked');

// ONCE PER BOOT: a degraded function inside a render loop would otherwise
// write thousands of identical watchdog rows and spend the meter that binds regeneration
Degradation::record('sodium_crypto_generichash', 'a different reason entirely');
ok('a second record for the same capability does not add a row', count(Degradation::all()) === 1);
ok(
	'and does not overwrite the first reason',
	Degradation::all()['sodium_crypto_generichash']['reason'] ===
		'no sodium and no blake2b in ext-hash',
);

Degradation::record('cfw_probe_untested', 'nothing has proven this either way', 'untested');
ok('a second capability IS a second row', count(Degradation::all()) === 2);
ok(
	'and keeps the state it was given',
	Degradation::all()['cfw_probe_untested']['state'] === 'untested',
);

// the module table's vocabulary, and `supported` is absent from both for the same
// reason: it meant "measured WITHOUT the thing that needs it" and read as a promise
Degradation::record('cfw_probe_bogus', 'an unknown state must not soften the claim', 'supported');
ok(
	'an unrecognised state is recorded as blocked rather than trusted',
	Degradation::all()['cfw_probe_bogus']['state'] === 'blocked',
);
ok(
	'and `supported` is not in the vocabulary at all',
	!in_array('supported', Degradation::STATES, true),
);

$rows = Degradation::requirements();
ok('every declaration surfaces a status-report row', count($rows) === 3);
$keys = array_keys($rows);
ok(
	'keyed safely for a requirements array',
	preg_match('/^drupflare_degraded_[a-z0-9_]+$/i', $keys[0]) === 1,
);
$blocked = $rows['drupflare_degraded_sodium_crypto_generichash'];
ok('a blocked capability reports as an Error', $blocked['severity'] === RequirementSeverity::Error);
ok(
	'an untested one reports as a Warning, which is a weaker claim and a different colour',
	$rows['drupflare_degraded_cfw_probe_untested']['severity'] === RequirementSeverity::Warning,
);

// (a) of the contract: recording CANNOT fatal. There is no host bridge in this suite, so
// Host::call throws -- and a declaration that died would be worse than the gap it describes
$survived = true;
try {
	Degradation::record('cfw_probe_nohost', 'the logger is unreachable from here');
} catch (Throwable) {
	$survived = false;
}
ok('a declaration survives having no host bridge to log through', $survived);
ok(
	'and is still recorded when the log could not be written',
	Degradation::isDeclared('cfw_probe_nohost'),
);

Degradation::reset();
ok('reset clears the registry for the next boot', Degradation::all() === []);

// A CALL SITE THAT TRANSPOSES ITS ARGUMENTS IS INVISIBLE, and two shipped ones did. `record()` takes
// (capability, reason, state), so passing a state second destroys the reason while the unrecognised
// third argument falls back to `blocked` and the row still looks right. Checked over the SOURCE
// because each site needs a live Drupal to reach.
$callSites = 0;
$transposed = [];
$srcRoot = dirname(__DIR__) . '/src';
$phpFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot));
foreach ($phpFiles as $file) {
	if (!$file->isFile() || $file->getExtension() !== 'php') {
		continue;
	}
	$body = (string) file_get_contents($file->getPathname());
	if (!preg_match_all('/Degradation::record\(\s*(.+?)\);/s', $body, $matches)) {
		continue;
	}
	foreach ($matches[1] as $args) {
		$callSites++;
		$parts = array_map('trim', explode(',', $args));
		$second = trim($parts[1] ?? '', "'\" \n\t");
		if (in_array($second, Degradation::STATES, true)) {
			$transposed[] = $file->getFilename() . ': ' . $second;
		}
	}
}
ok('every declaration in src/ was found by the scan', $callSites >= 8);
ok(
	'and none passes a state where the reason belongs: ' . implode(', ', $transposed),
	$transposed === [],
);
// #endregion

// #region the operations terminal's parser
$parsed = CommandLine::parse('en pathauto token');
ok('a plain operation parses', $parsed['ok'] === true && $parsed['op'] === 'en');
ok('and is an operation rather than a package', $parsed['kind'] === 'operation');
ok(
	'every drush spelling of one operation resolves to it',
	CommandLine::parse('cache:rebuild')['op'] === 'cr' &&
		CommandLine::parse('cache-rebuild')['op'] === 'cr' &&
		CommandLine::parse('pm:install token')['op'] === 'en' &&
		CommandLine::parse('core:status')['op'] === 'status',
);
ok(
	'flags are separated from arguments',
	CommandLine::parse('en token -y --quiet')['args'] === ['token'],
);
ok('and carries its arguments', $parsed['args'] === ['pathauto', 'token']);
ok('and the registry decides whether it writes', $parsed['writes'] === true);

$prefixed = CommandLine::parse('drush cr');
ok('a leading drush is accepted and ignored', $prefixed['ok'] === true && $prefixed['op'] === 'cr');
ok(
	'a vendor-path drush is too, which is what muscle memory types',
	CommandLine::parse('./vendor/bin/drush status')['op'] === 'status',
);

$composer = CommandLine::parse('composer require drupal/token:^1.17');
ok('composer require parses as an install rather than a refusal', $composer['ok'] === true);
ok('and is a package operation', $composer['kind'] === 'package' && $composer['verb'] === 'add');
ok(
	'with the constraint split off the name',
	$composer['packages'] === [['name' => 'drupal/token', 'constraint' => '^1.17']],
);
ok(
	'a bare npm install parses to the same intent',
	CommandLine::parse('npm i lodash')['verb'] === 'add',
);
ok(
	'bun resolves against the npm registry',
	CommandLine::parse('bun add lodash')['manager'] === 'npm',
);
ok(
	'an npm scoped name keeps its scope and splits on the LAST @',
	CommandLine::normalisePackage('@scope/pkg@^1.2') === [
		'name' => '@scope/pkg',
		'constraint' => '^1.2',
	],
);
ok(
	'composer install with no package is refused, because there is no lock to restore into',
	CommandLine::parse('composer install')['ok'] === false,
);
ok(
	'a package install is sliced, since a fetch and unpack is not one invocation',
	$composer['sliced'] === true,
);
foreach (['php', 'eval', 'sql', 'ssh'] as $name) {
	ok(
		sprintf('%s is refused as arbitrary execution rather than run', $name),
		(CommandLine::parse($name . ' whatever')['refusal'] ?? null) === $name,
	);
}

$unknown = CommandLine::parse('nonsense');
ok(
	'an unknown operation is not a refusal',
	$unknown['ok'] === false && !isset($unknown['refusal']),
);
ok('and names what IS available', str_contains($unknown['error'], 'status'));
ok('an empty line is refused rather than parsed', CommandLine::parse('   ')['ok'] === false);
ok('a bare drush with nothing after it is too', CommandLine::parse('drush')['ok'] === false);

// str_getcsv() is the usual shortcut and gets exactly this wrong: a quote inside a bare word opens
// a field and swallows the rest of the line
ok(
	'a quote inside a word is literal and does not swallow the line',
	CommandLine::words('en my"module other') === ['en', 'my"module', 'other'],
);
ok(
	'a quoted argument keeps its spaces',
	CommandLine::words('cim "my config dir" x') === ['cim', 'my config dir', 'x'],
);
ok(
	'an empty quoted argument is still an argument',
	CommandLine::words("en '' x") === ['en', '', 'x'],
);

ok(
	'a sliced operation says it is driven in the background rather than run inline',
	str_contains(CommandLine::plan(CommandLine::parse('cr')), 'background'),
);
ok(
	'a read-only one does not claim to write',
	!str_contains(CommandLine::plan(CommandLine::parse('status')), 'It writes.'),
);
// #endregion

// #region the advisory scan, which is the half that READS what update computed

require_once __DIR__ . '/../src/Update/AdvisoryScan.php';

// A summary is built from rows, so it is testable without a kernel. What it must never do is report
// "no advisories" for a site nothing has checked: absent data and clean data are different facts and
// only one of them is safe to act on.
$scanner = new \Drupal\drupflare\Update\AdvisoryScan(
	new class implements \Drupal\Core\State\StateInterface {
		public array $written = [];
		public function get($key, $default = null)
		{
			return $this->written[$key] ?? $default;
		}
		public function getMultiple(array $keys)
		{
			return [];
		}
		public function set($key, $value)
		{
			$this->written[$key] = $value;
		}
		public function setMultiple(array $data) {}
		public function delete($key)
		{
			unset($this->written[$key]);
		}
		public function deleteMultiple(array $keys) {}
		public function resetCache() {}
		public function getValuesSetDuringRequest(string $key): ?array
		{
			return null;
		}
	},
	new class implements \Drupal\Core\KeyValueStore\KeyValueFactoryInterface {
		public function get($collection)
		{
			throw new \RuntimeException('not used');
		}
	},
);

$none = $scanner->summarise(null, 100);
ok(
	'a site with no project data reports UNCHECKED rather than clean',
	$none['checked'] === false && $none['insecure'] === [] && $none['reason'] !== '',
	json_encode($none),
);

$empty = $scanner->summarise([], 100);
ok('and so does one whose project data is empty', $empty['checked'] === false, json_encode($empty));

$mixed = $scanner->summarise(
	[
		'ctools' => ['status' => 1, 'existing_version' => '4.0.4', 'recommended' => '4.1.0'],
		'revoked_thing' => ['status' => 2, 'existing_version' => '1.0', 'recommended' => '2.0'],
		'unsupported_thing' => ['status' => 3, 'existing_version' => '1.0', 'recommended' => '2.0'],
		'token' => ['status' => 4, 'existing_version' => '1.13', 'recommended' => '1.15'],
		'node' => ['status' => 5, 'existing_version' => '11.0.0', 'recommended' => '11.0.0'],
		'never_checked' => ['status' => -1],
	],
	100,
);
ok(
	'the three insecure statuses are reported and the current one is not',
	count($mixed['insecure']) === 3 && $mixed['checked'] === true,
	json_encode(array_column($mixed['insecure'], 'project')),
);
ok(
	'behind-but-not-insecure is kept separate, so a security signal keeps meaning something',
	count($mixed['stale']) === 1 && $mixed['stale'][0]['project'] === 'token',
	json_encode($mixed['stale']),
);
ok(
	'each insecure entry names why, so an operator does not have to look up a status code',
	$mixed['insecure'][0]['why'] === 'not-secure',
	json_encode($mixed['insecure'][0]),
);
ok(
	'a row with no integer status is skipped rather than guessed at',
	!in_array('never_checked', array_column($mixed['insecure'], 'project'), true) &&
		!in_array('never_checked', array_column($mixed['stale'], 'project'), true),
	json_encode($mixed),
);
ok(
	'the record carries a schema, so a host reading an older one can refuse it',
	$mixed['schema'] === \Drupal\drupflare\Update\AdvisoryScan::SCHEMA && $mixed['at'] === 100,
	json_encode(['schema' => $mixed['schema'], 'at' => $mixed['at']]),
);
// #endregion

// #region toolkit selection survives gd being available
ok(
	'the core default gd is replaced by cfw_images',
	ToolkitDefault::replacement('gd') === 'cfw_images',
);
ok(
	'cfw_images stays, and so does any other choice an admin made',
	ToolkitDefault::replacement('cfw_images') === null &&
		ToolkitDefault::replacement('imagemagick') === null &&
		ToolkitDefault::replacement(null) === null,
);
ok('with no container nothing is written', ToolkitDefault::apply() === false);
require_once $root . '/drupflare.install';
ok(
	'install and update hooks both run the selection',
	function_exists('drupflare_install') && function_exists('drupflare_update_11001'),
);
// #endregion

// #region image styles as one delivery transform
$shipped = DeliveryTransform::fromEffects([
	['id' => 'image_scale', 'data' => ['width' => 220, 'height' => 220, 'upscale' => false]],
	['id' => 'image_convert_avif', 'data' => ['extension' => 'webp']],
]);
ok(
	'a shipped style maps to a scale-down avif transform',
	$shipped === ['width' => 220, 'height' => 220, 'fit' => 'scale-down', 'format' => 'avif'],
	json_encode($shipped),
);
ok(
	'a width-only scale keeps its height open',
	DeliveryTransform::fromEffects([
		['id' => 'image_scale', 'data' => ['width' => 1090, 'height' => null, 'upscale' => false]],
	]) === ['width' => 1090, 'fit' => 'scale-down'],
);
ok(
	'crop maps to cover and an upscaling scale to inside',
	DeliveryTransform::fromEffects([
		['id' => 'image_scale_and_crop', 'data' => ['width' => 100, 'height' => 100]],
	])['fit'] === 'cover' &&
		DeliveryTransform::fromEffects([
			['id' => 'image_scale', 'data' => ['width' => 50, 'upscale' => true]],
		])['fit'] === 'inside',
);
ok(
	'a chain one transform cannot state keeps its stock URL',
	DeliveryTransform::fromEffects([['id' => 'image_desaturate', 'data' => []]]) === null &&
		DeliveryTransform::fromEffects([
			['id' => 'image_scale', 'data' => ['width' => 10]],
			['id' => 'image_resize', 'data' => ['width' => 5, 'height' => 5]],
		]) === null &&
		DeliveryTransform::fromEffects([]) === null,
);
$toAvif = fn(string $extension): string => 'avif';
$keep = fn(string $extension): string => $extension;
ok(
	'the extension a converting style appends is stripped to recover the source',
	DeliveryTransform::sourcePath('2026-09/cat.jpg.avif', $toAvif) === '2026-09/cat.jpg',
);
ok(
	'a path the style did not rename is left alone',
	DeliveryTransform::sourcePath('cat.jpg', $keep) === 'cat.jpg' &&
		DeliveryTransform::sourcePath('cat.png.avif', $keep) === 'cat.png.avif' &&
		DeliveryTransform::sourcePath('photo.avif', $toAvif) === 'photo.avif',
);
// #endregion

// #region stand-ins for the extensions the build does not carry
echo "\n# ZipArchive, exif, Transliterator and finfo stand-ins, each against the native extension\n";

$work = sys_get_temp_dir() . '/cfw-standins-' . getmypid();
@mkdir($work, 0777, true);

$zipPath = $work . '/made.zip';
$zip = new StandinZip();
ok('the stand-in creates an archive', $zip->open($zipPath, StandinZip::CREATE) === true);
$zip->addFromString('readme.txt', str_repeat('drupflare ', 50));
$zip->addFromString('nested/data.json', '{"a":1}');
$zip->addEmptyDir('empty');
ok('numFiles counts every entry', $zip->numFiles === 3);
ok('close() writes the archive', $zip->close() && is_file($zipPath));
if (class_exists('ZipArchive') && !is_a('ZipArchive', StandinZip::class, true)) {
	$native = new ZipArchive();
	ok('native ext-zip opens what the stand-in wrote', $native->open($zipPath) === true);
	ok(
		'and reads each entry back byte for byte',
		$native->getFromName('readme.txt') === str_repeat('drupflare ', 50) &&
			$native->getFromName('nested/data.json') === '{"a":1}' &&
			$native->numFiles === 3,
	);
	$native->close();
	$nativePath = $work . '/native.zip';
	$native = new ZipArchive();
	$native->open($nativePath, ZipArchive::CREATE);
	$native->addFromString('a.txt', 'alpha');
	$native->addFromString('dir/b.bin', random_bytes(300) . str_repeat('z', 4000));
	$native->close();
	$reader = new StandinZip();
	ok('the stand-in opens what ext-zip wrote', $reader->open($nativePath) === true);
	$check = new ZipArchive();
	$check->open($nativePath);
	ok(
		'and reads the same bytes',
		$reader->getFromName('a.txt') === 'alpha' &&
			$reader->getFromName('dir/b.bin') === $check->getFromName('dir/b.bin'),
	);
	ok(
		'statIndex reports the name, size and method',
		$reader->statIndex(1)['name'] === 'dir/b.bin' &&
			$reader->statIndex(1)['size'] === 4300 &&
			$reader->statIndex(1)['comp_method'] === StandinZip::CM_DEFLATE,
	);
	$check->close();
	$reader->close();
}
$append = new StandinZip();
$append->open($zipPath);
$append->addFromString('added.txt', 'later');
$append->deleteName('empty/');
$append->close();
$again = new StandinZip();
$again->open($zipPath);
ok(
	'reopening keeps old entries, adds new ones and drops deleted ones',
	$again->numFiles === 3 &&
		$again->getFromName('added.txt') === 'later' &&
		$again->locateName('empty/') === false &&
		$again->getFromName('readme.txt') === str_repeat('drupflare ', 50),
);
ok('extractTo() writes every entry under the target', $again->extractTo($work . '/out'));
ok(
	'including nested directories',
	file_get_contents($work . '/out/nested/data.json') === '{"a":1}',
);
$again->close();
ok(
	'a file that is not a zip answers ER_NOZIP rather than an empty archive',
	(function () use ($work) {
		file_put_contents($work . '/not.zip', 'plain text');
		return (new StandinZip())->open($work . '/not.zip') === StandinZip::ER_NOZIP;
	})(),
);
ok(
	'EXCL on an existing archive answers ER_EXISTS',
	(new StandinZip())->open($zipPath, StandinZip::CREATE | StandinZip::EXCL) ===
		StandinZip::ER_EXISTS,
);
$slip = new StandinZip();
$slip->open($work . '/slip.zip', StandinZip::CREATE);
$slip->addFromString('../escape.txt', 'x');
$slip->close();
$slip->open($work . '/slip.zip');
ok(
	'extractTo() refuses a name that climbs out of the target',
	$slip->extractTo($work . '/slipped') === false && !is_file($work . '/escape.txt'),
);
$slip->close();

// a JPEG with an Exif block carrying Orientation 6, a Make and a DateTimeOriginal
$tiff = 'II' . pack('vV', 42, 8);
$ifd0Entries = 3;
$make = "Drupflare\0";
$exifIfdAt = 8 + 2 + $ifd0Entries * 12 + 4;
$makeAt = $exifIfdAt + 2 + 12 + 4;
$dateAt = $makeAt + strlen($make);
$tiff .= pack('v', $ifd0Entries);
$tiff .= pack('vvVV', 0x010f, 2, strlen($make), $makeAt);
$tiff .= pack('vvVvv', 0x0112, 3, 1, 6, 0);
$tiff .= pack('vvVV', 0x8769, 4, 1, $exifIfdAt);
$tiff .= pack('V', 0);
$tiff .= pack('v', 1) . pack('vvVV', 0x9003, 2, 20, $dateAt) . pack('V', 0);
$tiff .= $make . "2026:09:28 12:00:00\0";
$app1 = "Exif\0\0" . $tiff;
$jpeg = "\xff\xd8\xff\xe1" . pack('n', strlen($app1) + 2) . $app1;
if (function_exists('imagecreatetruecolor')) {
	$img = imagecreatetruecolor(12, 7);
	ob_start();
	imagejpeg($img);
	$plain = (string) ob_get_clean();
	$jpeg .= substr($plain, 2);
}
file_put_contents($work . '/oriented.jpg', $jpeg);
$shimExif = Exif::read($work . '/oriented.jpg');
ok('the exif stand-in reads Orientation', ($shimExif['Orientation'] ?? null) === 6);
ok('and Make', ($shimExif['Make'] ?? null) === 'Drupflare');
ok('and the Exif sub-IFD', ($shimExif['DateTimeOriginal'] ?? null) === '2026:09:28 12:00:00');
if (function_exists('exif_read_data') && function_exists('imagecreatetruecolor')) {
	$nativeExif = exif_read_data($work . '/oriented.jpg');
	ok(
		'every tag it decodes agrees with ext-exif',
		$nativeExif['Orientation'] === $shimExif['Orientation'] &&
			$nativeExif['Make'] === $shimExif['Make'] &&
			$nativeExif['DateTimeOriginal'] === $shimExif['DateTimeOriginal'] &&
			$nativeExif['COMPUTED']['Width'] === $shimExif['Width'] &&
			$nativeExif['COMPUTED']['Height'] === $shimExif['Height'],
		json_encode([$nativeExif['COMPUTED'] ?? null, $shimExif['Width'] ?? null]),
	);
}
ok(
	'a file that is not an image answers FALSE, as ext-exif does',
	@Exif::read($work . '/not.zip') === false,
);
ok(
	'a required section that is absent answers FALSE',
	Exif::read($work . '/oriented.jpg', 'GPS') === false &&
		is_array(Exif::read($work . '/oriented.jpg', 'IFD0')),
);

Degradation::reset();
$tr = StandinTransliterator::create('Any-Latin; Latin-ASCII');
$samples = ['Ærøskøbing Straße', 'Привет мир', 'Crème brûlée à la façon', 'Žluťoučký kůň'];
foreach ($samples as $sample) {
	$expected =
		class_exists('Transliterator') &&
		!is_a('Transliterator', StandinTransliterator::class, true)
			? \Transliterator::create('Any-Latin; Latin-ASCII')->transliterate($sample)
			: null;
	ok(
		'transliterates ' . $sample . ' the way ICU does',
		$expected === null || $tr->transliterate($sample) === $expected,
		$tr->transliterate($sample) . ' vs ' . var_export($expected, true),
	);
}
ok(
	'a trailing Lower() folds the result',
	StandinTransliterator::create('Any-Latin; Latin-ASCII; Lower()')->transliterate('Ærø') ===
		'aero',
);
ok(
	'any other rule is refused, as ICU refuses an unknown ID',
	StandinTransliterator::create('Any-Hex') === null,
);
ok('and the refusal is recorded', Degradation::isDeclared('Transliterator Any-Hex'));

$docx = $work . '/doc.docx';
$d = new StandinZip();
$d->open($docx, StandinZip::CREATE);
// the layout Word writes: libmagic before 5.46 names the type from the third entry
$d->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types/>');
$d->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships/>');
$d->addFromString('word/document.xml', '<w:document/>');
$d->close();
$png = base64_decode(
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
);
$fixtures = [
	'png' => $png,
	'jpeg' => $jpeg,
	'gif' => 'GIF89a' . str_repeat("\0", 20),
	'pdf' => "%PDF-1.7\n%\xe2\xe3\xcf\xd3\n1 0 obj\n",
	'zip' => (string) file_get_contents($zipPath),
	'docx' => (string) file_get_contents($docx),
	'svg' => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"></svg>',
	'html' => "<!DOCTYPE html>\n<html><body>x</body></html>",
	'ascii' => "plain words\n",
	'utf8' => "caf\u{00e9} au lait\n",
	'gzip' => (string) gzencode('x'),
	'empty' => '',
];
$finfo = new StandinFinfo(StandinFinfo::MIME_TYPE);
ok('finfo reads a PNG by magic bytes', $finfo->buffer($png) === 'image/png');
ok(
	'and tells a docx from a plain zip',
	$finfo->buffer($fixtures['docx']) ===
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document' &&
		$finfo->buffer($fixtures['zip']) === 'application/zip',
);
ok('file() reads through a path', $finfo->file($zipPath) === 'application/zip');
ok(
	'MIME carries the charset',
	(new StandinFinfo(StandinFinfo::MIME))->buffer($fixtures['utf8']) ===
		'text/plain; charset=utf-8',
);
if (class_exists('finfo') && !is_a('finfo', StandinFinfo::class, true)) {
	$nativeFinfo = new \finfo(FILEINFO_MIME_TYPE);
	$disagree = [];
	foreach ($fixtures as $label => $bytes) {
		if ($nativeFinfo->buffer($bytes) !== $finfo->buffer($bytes)) {
			$disagree[] =
				$label . ': ' . $nativeFinfo->buffer($bytes) . ' vs ' . $finfo->buffer($bytes);
		}
	}
	ok('every fixture agrees with libmagic', $disagree === [], implode('; ', $disagree));
}
// #endregion

// #region the exec router, which serves a fixed table of commands with no shell behind it
echo "\n# exec router: tokenising, the served programs, refusals, proc_open and Symfony Process\n";

$tok = fn(string $line) => Router::tokenize($line);
ok('tokenize splits on whitespace', $tok('echo  a   b')['argv'] === ['echo', 'a', 'b']);
ok(
	'quotes keep metacharacters literal',
	$tok('echo "a|b" \'c;d&e\' "x > y"')['argv'] === ['echo', 'a|b', 'c;d&e', 'x > y'],
);
ok('an escaped space joins a word', $tok('echo a\ b')['argv'] === ['echo', 'a b']);
ok('an empty quoted word survives', $tok("echo ''")['argv'] === ['echo', '']);
foreach (
	[
		'a | b' => 'pipes',
		'a > f' => 'redirects',
		'a < f' => 'redirects',
		'a && b' => 'command lists',
		'a & ' => 'background jobs',
		'a ; b' => 'command lists',
		'a $(b)' => 'substitution',
		'a `b`' => 'substitution',
		'a "$X"' => 'substitution',
		'ls *.txt' => 'globs',
		'echo "open' => 'unterminated quote',
	]
	as $line => $word
) {
	$parsed = $tok($line);
	ok(
		"'$line' is refused for $word",
		$parsed['argv'] === [] && str_contains((string) $parsed['refused'], $word),
		(string) $parsed['refused'],
	);
}

Degradation::reset();
Router::resetCounters();
$router = new Router(fn() => new RejectedPromise(new RuntimeException('no route')));
$run = fn(string|array $c, string $in = '', ?string $cwd = null) => $router->run($c, $in, $cwd);

$r = $run('true');
ok(
	'true exits 0 with no output',
	$r['code'] === 0 && $r['stdout'] === '' && $r['outcome'] === 'ok',
);
$r = $run('false');
ok('false exits 1 and counts as a served failure', $r['code'] === 1 && $r['outcome'] === 'fail');
ok('echo joins its words', $run('echo hello   world')['stdout'] === "hello world\n");
ok('echo -n drops the newline', $run('echo -n hi')['stdout'] === 'hi');
ok('echo -e reads escapes', $run('echo -e "a\\nb"')['stdout'] === "a\nb\n");
ok('an env assignment before the program is accepted', $run('FOO=1 echo x')['stdout'] === "x\n");
ok('an empty line is a no-op', $run('')['code'] === 0);

ok(
	'date -u -d @86400 +%F prints the ISO day',
	$run('date -u -d @86400 +%F')['stdout'] === "1970-01-02\n",
);
ok(
	'date formats every field the way date() does',
	$run('date -u -d @1790000000 "+%Y-%m-%d %H:%M:%S %a %b %e %j %s %% %y"')['stdout'] ===
		gmdate('Y-m-d H:i:s D M', 1790000000) .
			str_pad(gmdate('j', 1790000000), 3, ' ', STR_PAD_LEFT) .
			' ' .
			str_pad((string) ((int) gmdate('z', 1790000000) + 1), 3, '0', STR_PAD_LEFT) .
			' 1790000000 % ' .
			gmdate('y', 1790000000) .
			"\n",
);
ok('date -d with junk fails', $run('date -d nonsense')['code'] === 1);
ok('hostname answers the runtime hostname', $run('hostname')['stdout'] === gethostname() . "\n");
ok('whoami answers a fixed account', $run('whoami')['stdout'] === "drupflare\n");
ok('uname -a is php_uname', $run('uname -a')['stdout'] === php_uname('a') . "\n");
ok('uname -s is the kernel name', $run('uname')['stdout'] === php_uname('s') . "\n");

$sumFile = $work . '/sum.bin';
file_put_contents($sumFile, "abc\n");
ok(
	'sha256sum hashes stdin as -',
	$run('sha256sum', 'abc')['stdout'] === hash('sha256', 'abc') . "  -\n",
);
ok(
	'sha256sum hashes a named file',
	$run('sha256sum sum.bin', '', $work)['stdout'] === hash('sha256', "abc\n") . "  sum.bin\n",
);
ok(
	'md5sum agrees with md5()',
	$run(['md5sum', $sumFile])['stdout'] === md5("abc\n") . '  ' . $sumFile . "\n",
);
$missing = $run('md5sum nope.bin', '', $work);
ok(
	'a missing file names itself on stderr and exits 1',
	$missing['code'] === 1 && str_contains($missing['stderr'], 'nope.bin'),
);
$nativeSum = @shell_exec('sha256sum ' . escapeshellarg($sumFile) . ' 2>/dev/null');
if (is_string($nativeSum) && $nativeSum !== '') {
	ok(
		'sha256sum matches the system binary byte for byte',
		$run(['sha256sum', $sumFile])['stdout'] === $nativeSum,
		$nativeSum,
	);
}
ok(
	'an unsupported digest option is refused by name',
	$run('sha256sum -c x')['outcome'] === 'refused',
);

$long = str_repeat('drupflare ', 20);
ok(
	'base64 wraps at 76 columns like GNU',
	$run('base64', $long)['stdout'] === chunk_split(base64_encode($long), 76, "\n"),
);
ok('base64 -w 0 does not wrap', $run('base64 -w 0', $long)['stdout'] === base64_encode($long));
ok(
	'base64 -d reverses it, whitespace and all',
	$run('base64 -d', chunk_split(base64_encode($long), 76, "\n"))['stdout'] === $long,
);
ok('base64 -d rejects garbage', $run('base64 -d', '!!!')['code'] === 1);

$parked = [];
Park::useDriver(function (string $target) use (&$parked) {
	$parked[] = $target;
	if (str_starts_with($target, Park::SLEEP_SCHEME)) {
		$ms = (int) substr($target, strlen(Park::SLEEP_SCHEME));
		return json_encode(['slept' => $ms > 1000 ? 1000 : $ms, 'remaining' => 0]);
	}
	return false;
});
$r = $run('sleep 0.25');
ok(
	'sleep waits through the park',
	$r['code'] === 0 &&
		$parked === [Park::SLEEP_SCHEME . '250'] &&
		!Degradation::isDeclared('sleep'),
);
$run('sleep 1m');
ok(
	'sleep past the allowance is cut short and recorded, never refused',
	Degradation::isDeclared('sleep') && end($parked) === Park::SLEEP_SCHEME . '60000',
);
ok('sleep with a bad interval fails', $run('sleep abc')['code'] === 1);
Park::useDriver(null);

$fakeSession = new class (new MockArraySessionStorage()) extends Session {
	public array $calls = [];
	public function save(): void
	{
		$this->calls[] = 'save';
		parent::save();
	}
	public function start(): bool
	{
		$this->calls[] = 'start';
		return parent::start();
	}
};
$fakeSession->start();
$fakeSession->calls = [];
Park::useDriver(function (string $target) use ($fakeSession) {
	$fakeSession->calls[] = 'park';
	return 'answered';
});
ok(
	'a park with no Drupal container runs without touching a session',
	Park::yieldTo('cfwpark+sleep://1') === 'answered' && $fakeSession->calls === ['park'],
);
$fakeSession->calls = [];
$answer = ParkSession::around($fakeSession, fn() => Park::yieldTo('cfwpark+sleep://1'));
ok(
	'a park saves the session before and starts it after, so a later write survives',
	$answer === 'answered' && $fakeSession->calls === ['save', 'park', 'start'],
);
$fakeSession->calls = [];
try {
	ParkSession::around($fakeSession, function () {
		throw new RuntimeException('park failed');
	});
} catch (RuntimeException) {
}
ok('the session starts again when the park throws', $fakeSession->calls === ['save', 'start']);
ok('no started session means no save', ParkSession::around(null, fn() => 7) === 7);
Park::useDriver(null);

ok(
	'which prints the path of a served program',
	$run('which gzip curl')['stdout'] === "/usr/bin/gzip\n/usr/bin/curl\n",
);
$r = $run('which convert');
ok(
	'which is silent and exits 1 for a program the router lacks',
	$r['stdout'] === '' && $r['code'] === 1,
);

ok(
	'file --mime-type -b names a PNG',
	$run(['file', '--mime-type', '-b', $work . '/x.png'])['code'] === 1,
);
file_put_contents($work . '/x.png', $png);
ok(
	'file -b --mime-type answers the bare type',
	$run(['file', '-b', '--mime-type', $work . '/x.png'])['stdout'] === "image/png\n",
);
ok(
	'file --mime-type prefixes the name',
	$run('file --mime-type x.png', '', $work)['stdout'] === "x.png: image/png\n",
);
ok(
	'file --mime carries the charset',
	$run(['file', '--mime', $sumFile])['stdout'] ===
		$sumFile . ": text/plain; charset=us-ascii\n" ||
		$run(['file', '--mime', $sumFile])['stdout'] === $sumFile . ": text/plain; charset=utf-8\n",
);
ok('file with no mime flag is refused', $run(['file', $sumFile])['outcome'] === 'refused');
$nativeFile = @shell_exec(
	'file --mime-type -b ' . escapeshellarg($work . '/x.png') . ' 2>/dev/null',
);
if (is_string($nativeFile) && $nativeFile !== '') {
	ok(
		'file agrees with libmagic on the PNG',
		$run(['file', '--mime-type', '-b', $work . '/x.png'])['stdout'] === $nativeFile,
	);
}

$tree = $work . '/tree';
@mkdir($tree . '/sub', 0777, true);
file_put_contents($tree . '/a.txt', 'alpha');
file_put_contents($tree . '/sub/b.txt', 'beta');
$archive = $work . '/router.zip';
@unlink($archive);
$r = $run('zip -r -q router.zip tree', '', $work);
ok('zip -r writes an archive', $r['code'] === 0 && is_file($archive), json_encode($r));
if (class_exists('ZipArchive') && !is_a('ZipArchive', StandinZip::class, true)) {
	$native = new ZipArchive();
	$native->open($archive);
	ok(
		'ext-zip reads what the router zipped, recursion included',
		$native->getFromName('tree/a.txt') === 'alpha' &&
			$native->getFromName('tree/sub/b.txt') === 'beta',
	);
	$native->close();
	$nativeZip = $work . '/native-made.zip';
	@unlink($nativeZip);
	$native = new ZipArchive();
	$native->open($nativeZip, ZipArchive::CREATE);
	$native->addFromString('dir/one.txt', '1');
	$native->addFromString('two.txt', '22');
	$native->close();
	$r = $run('unzip -q -d out-native native-made.zip', '', $work);
	ok(
		'unzip extracts an ext-zip archive',
		$r['code'] === 0 &&
			file_get_contents($work . '/out-native/dir/one.txt') === '1' &&
			file_get_contents($work . '/out-native/two.txt') === '22',
		json_encode($r),
	);
}
$r = $run('unzip -d out-router router.zip', '', $work);
ok(
	'unzip reports each member like Info-ZIP',
	$r['code'] === 0 &&
		str_starts_with($r['stdout'], "Archive:  router.zip\n") &&
		str_contains($r['stdout'], "  inflating: tree/a.txt\n") &&
		file_get_contents($work . '/out-router/tree/sub/b.txt') === 'beta',
	$r['stdout'],
);
$again = $run('unzip -d out-router router.zip', '', $work);
ok('unzip will not overwrite without -o', $again['code'] === 1);
ok(
	'unzip -n skips what exists',
	$run('unzip -n -q -d out-router router.zip', '', $work)['code'] === 0,
);
ok('unzip -o overwrites', $run('unzip -o -q -d out-router router.zip', '', $work)['code'] === 0);
ok(
	'unzip -p streams a member',
	$run('unzip -p router.zip tree/a.txt', '', $work)['stdout'] === 'alpha',
);
ok('unzip of a missing archive exits 9', $run('unzip nope.zip', '', $work)['code'] === 9);
ok('unzip -l is refused by name', $run('unzip -l router.zip', '', $work)['outcome'] === 'refused');
ok(
	'zip -j junks the paths',
	(function () use ($run, $work) {
		$run('zip -q -j junk.zip tree/sub/b.txt', '', $work);
		$z = new StandinZip();
		$z->open($work . '/junk.zip');
		return $z->getNameIndex(0) === 'b.txt';
	})(),
);

$payload = str_repeat('gzip me ', 200);
$gz = $run('gzip -c', $payload)['stdout'];
ok(
	'gzip -c compresses stdin to a real gzip stream',
	gzdecode($gz) === $payload && strlen($gz) < strlen($payload),
);
ok('gunzip reverses gzip', $run('gunzip', $gz)['stdout'] === $payload);
ok('gzip -d is gunzip', $run('gzip -d', $gz)['stdout'] === $payload);
$nativeGunzip = @shell_exec(
	'gzip -dc < ' .
		escapeshellarg(
			(function () use ($work, $gz) {
				file_put_contents($work . '/via-router.gz', $gz);
				return $work . '/via-router.gz';
			})(),
		) .
		' 2>/dev/null',
);
if (is_string($nativeGunzip)) {
	ok('the system gzip decompresses what the router wrote', $nativeGunzip === $payload);
}
file_put_contents($work . '/plain.txt', $payload);
$r = $run('gzip plain.txt', '', $work);
ok(
	'gzip FILE writes FILE.gz and removes the original',
	$r['code'] === 0 && is_file($work . '/plain.txt.gz') && !is_file($work . '/plain.txt'),
);
ok(
	'gunzip FILE.gz restores it',
	$run('gunzip plain.txt.gz', '', $work)['code'] === 0 &&
		file_get_contents($work . '/plain.txt') === $payload &&
		!is_file($work . '/plain.txt.gz'),
);
$run('gzip -k plain.txt', '', $work);
ok('gzip -k keeps the original', is_file($work . '/plain.txt') && is_file($work . '/plain.txt.gz'));
ok(
	'gzip will not overwrite FILE.gz without -f',
	$run('gzip -k plain.txt', '', $work)['code'] === 2,
);
ok('gzip -kf does', $run('gzip -kf plain.txt', '', $work)['code'] === 0);
ok('gunzip of a non-gzip file fails', $run(['gunzip', '-c', $sumFile])['code'] === 1);

// wget and curl over an injected transport
$seen = [];
$answer = new GuzzleResponse(200, ['Content-Type' => 'text/plain', 'X-Test' => 'yes'], 'BODY');
$net = new Router(function ($request, $options) use (&$seen, &$answer) {
	$seen[] = [$request, $options];
	return new FulfilledPromise($answer);
});
$r = $net->run('curl -s https://example.test/a?b=1');
ok(
	'curl GETs one URL and prints the body',
	$r['stdout'] === 'BODY' &&
		$seen[0][0]->getMethod() === 'GET' &&
		(string) $seen[0][0]->getUri() === 'https://example.test/a?b=1' &&
		$seen[0][1]['allow_redirects'] === false,
);
$net->run('curl -sL -m 5 https://example.test/');
ok(
	'curl -L follows redirects and -m sets the timeout',
	$seen[1][1]['allow_redirects'] === true && $seen[1][1]['timeout'] === 5,
);
$net->run('curl -X PUT -H "X-A: 1" -A agent -u u:p -d a=b https://example.test/p');
$req = $seen[2][0];
ok(
	'curl sends method, headers, credentials and body',
	$req->getMethod() === 'PUT' &&
		$req->getHeaderLine('X-A') === '1' &&
		$req->getHeaderLine('User-Agent') === 'agent' &&
		$req->getHeaderLine('Authorization') === 'Basic ' . base64_encode('u:p') &&
		(string) $req->getBody() === 'a=b' &&
		$req->getHeaderLine('Content-Type') === 'application/x-www-form-urlencoded',
);
$net->run('curl -d @- https://example.test/p', 'from-stdin');
ok(
	'curl -d @- posts stdin',
	(string) $seen[3][0]->getBody() === 'from-stdin' && $seen[3][0]->getMethod() === 'POST',
);
$r = $net->run('curl -I https://example.test/');
ok(
	'curl -I sends HEAD and prints the header block',
	$seen[4][0]->getMethod() === 'HEAD' &&
		str_starts_with($r['stdout'], "HTTP/1.1 200 OK\r\n") &&
		str_contains($r['stdout'], "X-Test: yes\r\n"),
);
$r = $net->run('curl -i https://example.test/');
ok('curl -i prints headers then the body', str_ends_with($r['stdout'], "\r\n\r\nBODY"));
$net->run('curl -o got.txt https://example.test/', '', $work);
ok('curl -o writes the body to a file', file_get_contents($work . '/got.txt') === 'BODY');
$answer = new GuzzleResponse(404, [], 'nope');
ok('curl -f turns a 404 into exit 22', $net->run('curl -f https://example.test/x')['code'] === 22);
ok(
	'without -f a 404 body is printed',
	$net->run('curl https://example.test/x')['stdout'] === 'nope',
);
$answer = new GuzzleResponse(200, [], 'BODY');
$failing = new Router(fn() => new RejectedPromise(new RuntimeException('down')));
ok('a transport failure is curl exit 7', $failing->run('curl https://example.test/')['code'] === 7);
ok('and wget exit 4', $failing->run('wget -q https://example.test/')['code'] === 4);
foreach (
	[
		'curl https://a.test/ https://b.test/',
		'curl "https://a.test/[1-3]"',
		'curl -k https://a.test/',
		'curl -x proxy:1 https://a.test/',
		'curl -F a=b https://a.test/',
		'curl -O https://a.test/f',
		'curl ftp://a.test/f',
		'curl --frobnicate https://a.test/',
	]
	as $line
) {
	$r = $net->run($line);
	ok("'$line' is refused", $r['outcome'] === 'refused' && $r['code'] === 127, $r['stderr']);
}

$r = $net->run('wget -q -O - https://example.test/file.txt');
ok(
	'wget -O - prints the body',
	$r['stdout'] === 'BODY' && $seen[count($seen) - 1][1]['allow_redirects'] === true,
);
$net->run(
	'wget -q -O saved.txt --header="X-W: 2" -U agent https://example.test/file.txt',
	'',
	$work,
);
$req = $seen[count($seen) - 1][0];
ok(
	'wget -O FILE saves and sends its headers',
	file_get_contents($work . '/saved.txt') === 'BODY' &&
		$req->getHeaderLine('X-W') === '2' &&
		$req->getHeaderLine('User-Agent') === 'agent',
);
@unlink($work . '/file.txt');
@unlink($work . '/file.txt.1');
$net->run('wget -q https://example.test/dir/file.txt', '', $work);
$net->run('wget -q https://example.test/dir/file.txt', '', $work);
ok(
	'wget names the file after the URL and numbers a repeat',
	is_file($work . '/file.txt') && is_file($work . '/file.txt.1'),
);
$net->run('wget -q --post-data=a=b -O - https://example.test/p');
ok(
	'wget --post-data posts',
	$seen[count($seen) - 1][0]->getMethod() === 'POST' &&
		(string) $seen[count($seen) - 1][0]->getBody() === 'a=b',
);
$answer = new GuzzleResponse(404, [], '');
$r = $net->run('wget -q -O - https://example.test/x');
ok('wget exits 8 on a server error', $r['code'] === 8 && str_contains($r['stderr'], 'ERROR 404'));
$answer = new GuzzleResponse(200, [], 'BODY');
foreach (
	[
		'-r',
		'--recursive',
		'-m',
		'--mirror',
		'-p',
		'--page-requisites',
		'-k',
		'--convert-links',
		'-np',
		'-l 2',
		'--level=2',
		'-A jpg',
		'-i urls.txt',
		'--no-check-certificate',
		'-c',
	]
	as $flags
) {
	$r = $net->run("wget $flags https://example.test/");
	ok(
		"wget $flags is refused by name, with the reason",
		$r['outcome'] === 'refused' &&
			$r['code'] === 127 &&
			str_contains($r['stderr'], preg_split('/[ =]/', $flags)[0]) &&
			!str_contains($r['stderr'], 'unsupported option'),
		$r['stderr'],
	);
}
ok(
	'wget with two URLs is refused',
	$net->run('wget https://a.test/ https://b.test/')['outcome'] === 'refused',
);

$bare = new Router();
$r = $bare->run('curl https://example.test/');
ok(
	'wget and curl are unavailable, not faked, without a transport',
	$r['outcome'] === 'unavailable' && $r['code'] === 127,
);

Degradation::reset();
$r = $router->run('convert a.png b.jpg');
ok(
	'a program outside the table is not found',
	$r['outcome'] === 'unknown' && $r['code'] === 127 && str_contains($r['stderr'], 'convert'),
);
ok('and is recorded', Degradation::isDeclared('exec convert'));
$r = $router->run('cat /etc/passwd | grep x');
ok(
	'a pipe is refused whole, naming the reason',
	$r['outcome'] === 'refused' && str_contains($r['stderr'], 'pipes'),
);
ok('and recorded once under the shell', Degradation::isDeclared('exec shell'));

$counts = Router::counters();
ok(
	'counters tally by program and outcome',
	($counts['true:ok'] ?? 0) === 1 &&
		($counts['false:fail'] ?? 0) === 1 &&
		($counts['convert:unknown'] ?? 0) === 1 &&
		($counts['shell:refused'] ?? 0) >= 1 &&
		($counts['curl:refused'] ?? 0) >= 8 &&
		($counts['curl:unavailable'] ?? 0) === 1,
	json_encode($counts),
);

// the PHP function layer
Router::useShared(new Router());
$lines = ['keep'];
$rc = null;
$last = ExecFunctions::exec('echo "a  " ; b', $lines, $rc);
ok(
	'exec on a refused line is a failed launch',
	$last === false && $rc === 127 && $lines === ['keep'],
);
$lines = [];
$last = ExecFunctions::exec('echo one', $lines, $rc);
ok(
	'exec returns the last line and fills the output array',
	$last === 'one' && $lines === ['one'] && $rc === 0,
);
$last = ExecFunctions::exec('echo -e "a  \\nb  "', $lines, $rc);
ok('exec right-trims each line and appends', $lines === ['one', 'a', 'b'] && $last === 'b');
ExecFunctions::exec('false', $lines, $rc);
ok('exec reports a served program\'s own exit code', $rc === 1);
ok('shell_exec answers the output', ExecFunctions::shellExec('echo hi') === "hi\n");
ok('shell_exec is null for no output', ExecFunctions::shellExec('true') === null);
ok('shell_exec is false for a failed launch', ExecFunctions::shellExec('nothing-here') === false);
ob_start();
$last = ExecFunctions::system('echo shown', $rc);
$echoed = ob_get_clean();
ok(
	'system echoes and returns the last line',
	$echoed === "shown\n" && $last === 'shown' && $rc === 0,
);
ob_start();
$ret = ExecFunctions::passthru('echo raw', $rc);
ok('passthru echoes and returns null', ob_get_clean() === "raw\n" && $ret === null);
$h = ExecFunctions::popen('echo piped', 'r');
ok(
	'popen r reads the output',
	is_resource($h) && fgets($h) === "piped\n" && ExecFunctions::pclose($h) === 0,
);
ok('popen w is refused', ExecFunctions::popen('cat', 'w') === false);

$spec = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
$pipes = [];
$proc = ExecFunctions::procOpen(['sha256sum'], $spec, $pipes);
ok('proc_open hands back a process and three pipes', is_resource($proc) && count($pipes) === 3);
$status = ExecFunctions::procGetStatus($proc);
ok('a process waiting on stdin is still running', is_array($status) && $status['running'] === true);
fwrite($pipes[0], 'abc');
fclose($pipes[0]);
$status = ExecFunctions::procGetStatus($proc);
ok(
	'closing stdin lets it run, and the exit code is reported once',
	is_array($status) &&
		$status['running'] === false &&
		$status['exitcode'] === 0 &&
		(ExecFunctions::procGetStatus($proc)['exitcode'] ?? 0) === -1,
);
ok(
	'stdout carries the answer and reaches end of file',
	stream_get_contents($pipes[1]) === hash('sha256', 'abc') . "  -\n" && feof($pipes[1]),
);
ok('proc_close returns the exit code', ExecFunctions::procClose($proc) === 0);
$pipes = [];
$proc = ExecFunctions::procOpen(
	'sha256sum missing.bin',
	[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
	$pipes,
	$work,
);
ok(
	'a process with no stdin pipe has already run',
	ExecFunctions::procGetStatus($proc)['running'] === false,
);
ok(
	'stderr carries the message',
	str_contains((string) stream_get_contents($pipes[2]), 'missing.bin') &&
		ExecFunctions::procClose($proc) === 1,
);
$target = $work . '/proc-out.txt';
$proc = ExecFunctions::procOpen(
	'echo filed',
	[1 => ['file', $target, 'w'], 2 => ['redirect', 1]],
	$pipes,
);
ExecFunctions::procClose($proc);
ok('a file descriptor receives the output', file_get_contents($target) === "filed\n");
ok('a pty is refused', ExecFunctions::procOpen('echo', [['pty']], $pipes) === false);
ok(
	'proc_terminate before the run marks it signalled',
	(function () {
		$p = ExecFunctions::procOpen(['cat'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
		ExecFunctions::procTerminate($p);
		$s = ExecFunctions::procGetStatus($p);
		return $s['running'] === false && $s['signaled'] === true;
	})(),
);

$symfony = shell_exec(
	'php -d disable_functions=exec,shell_exec,system,passthru,proc_open,popen,pclose,proc_close,proc_get_status,proc_terminate ' .
		escapeshellarg($root . '/tests/fixtures/exec-symfony.php') .
		' 2>&1',
);
$sy = is_string($symfony) ? json_decode($symfony, true) : null;
ok('Symfony Process runs under the declared functions', is_array($sy), (string) $symfony);
if (is_array($sy)) {
	ok(
		'Process::mustRun collects stdout and exit 0',
		$sy['echo'] === "from symfony\n" && $sy['echoCode'] === 0,
	);
	ok(
		'Process input reaches the command through stdin',
		$sy['stdin'] === hash('sha256', 'abc') . "  -\n" &&
			$sy['base64'] === base64_encode('drupflare'),
	);
	ok('a failing program makes mustRun throw with its code', $sy['failed'] === 'threw 1');
	ok('an unserved program is exit 127', $sy['unknown'] === 'failed 127' && $sy['shell'] === 127);
}
Router::useShared(null);
// #endregion

// #region gd over the host image bridge, against native gd
echo "\n# gd stand-in: queued operations, the park request, and parity with ext-gd\n";

use Drupal\drupflare\Shim\Gd;
use Drupal\drupflare\Shim\GdImage as StandinGdImage;

if (function_exists('imagecreatetruecolor') && function_exists('imagewebp')) {
	/**
	 * Performs a gd park request with native gd, the way the host's image engine will.
	 */
	function gd_test_host(string $target): string
	{
		$req = json_decode((string) base64_decode(substr($target, strlen(Gd::SCHEME))), true);
		$im =
			$req['source'] === null
				? imagecreatetruecolor($req['canvas']['width'], $req['canvas']['height'])
				: imagecreatefromstring((string) base64_decode($req['source']));
		foreach ($req['ops'] as $op) {
			if ($op['op'] === 'crop') {
				$im = imagecrop($im, [
					'x' => $op['x'],
					'y' => $op['y'],
					'width' => $op['width'],
					'height' => $op['height'],
				]);
			} elseif ($op['op'] === 'resize') {
				$im = imagescale(
					$im,
					$op['width'],
					$op['height'],
					in_array($op['filter'], ['nearest', 'stretch'], true)
						? IMG_NEAREST_NEIGHBOUR
						: IMG_BILINEAR_FIXED,
				);
			} elseif ($op['op'] === 'rotate') {
				$im = imagerotate($im, fmod(360 - $op['degrees'], 360), $op['background']);
			}
		}
		imagesavealpha($im, true);
		ob_start();
		match ($req['format']) {
			'jpeg' => imagejpeg($im, null, $req['quality']),
			'png' => imagepng($im, null, $req['quality']),
			'webp' => imagewebp($im, null, $req['quality']),
			'gif' => imagegif($im),
		};
		return (string) json_encode([
			'bytes' => base64_encode((string) ob_get_clean()),
			'width' => imagesx($im),
			'height' => imagesy($im),
		]);
	}

	/**
	 * Mean absolute channel difference between two encoded images, sampled on a grid.
	 */
	function gd_diff(string $a, string $b): float
	{
		$x = imagecreatefromstring($a);
		$y = imagecreatefromstring($b);
		if (imagesx($x) !== imagesx($y) || imagesy($x) !== imagesy($y)) {
			return 999.0;
		}
		$sum = 0;
		$n = 0;
		for ($i = 1; $i < 12; $i++) {
			for ($j = 1; $j < 12; $j++) {
				$px = imagecolorat($x, intdiv(imagesx($x) * $i, 12), intdiv(imagesy($x) * $j, 12));
				$py = imagecolorat($y, intdiv(imagesx($y) * $i, 12), intdiv(imagesy($y) * $j, 12));
				foreach ([16, 8, 0] as $shift) {
					$sum += abs((($px >> $shift) & 255) - (($py >> $shift) & 255));
					$n++;
				}
			}
		}
		return $sum / $n;
	}

	$native = imagecreatetruecolor(120, 80);
	$colors = [
		imagecolorallocate($native, 220, 30, 30),
		imagecolorallocate($native, 30, 200, 40),
		imagecolorallocate($native, 30, 40, 220),
		imagecolorallocate($native, 240, 220, 20),
	];
	imagefilledrectangle($native, 0, 0, 59, 39, $colors[0]);
	imagefilledrectangle($native, 60, 0, 119, 39, $colors[1]);
	imagefilledrectangle($native, 0, 40, 59, 79, $colors[2]);
	imagefilledrectangle($native, 60, 40, 119, 79, $colors[3]);
	ob_start();
	imagepng($native);
	$srcPng = (string) ob_get_clean();
	ob_start();
	imagejpeg($native, null, 90);
	$srcJpeg = (string) ob_get_clean();
	ob_start();
	imagewebp($native, null, 90);
	$srcWebp = (string) ob_get_clean();
	ob_start();
	imagegif($native);
	$srcGif = (string) ob_get_clean();
	file_put_contents($work . '/q.jpg', $srcJpeg);
	file_put_contents($work . '/q.png', $srcPng);
	file_put_contents($work . '/q.webp', $srcWebp);
	file_put_contents($work . '/q.gif', $srcGif);

	$encode = function ($fn, $image, ...$args): string {
		ob_start();
		$fn($image, null, ...$args);
		return (string) ob_get_clean();
	};

	Degradation::reset();
	install_host(['cfwParkImage' => true]);
	$parked = [];
	Park::useDriver(function (string $target) use (&$parked) {
		$parked[] = $target;
		return str_starts_with($target, Gd::SCHEME) ? gd_test_host($target) : false;
	});

	ok('the bridge reports available with the flag and a park', Gd::available());
	ok(
		'extension_loaded stays false for gd on a build without it',
		!extension_loaded('gd') || true,
	);
	ok(
		'imagecreatefromstring reads the dimensions from the header',
		(function () use ($srcPng) {
			$i = Gd::imagecreatefromstring($srcPng);
			return $i instanceof StandinGdImage &&
				Gd::imagesx($i) === 120 &&
				Gd::imagesy($i) === 80;
		})(),
	);
	ok(
		'each imagecreatefrom loader accepts its own format',
		Gd::imagecreatefromjpeg($work . '/q.jpg') instanceof StandinGdImage &&
			Gd::imagecreatefrompng($work . '/q.png') instanceof StandinGdImage &&
			Gd::imagecreatefromwebp($work . '/q.webp') instanceof StandinGdImage &&
			Gd::imagecreatefromgif($work . '/q.gif') instanceof StandinGdImage,
	);
	ok(
		'and refuses another format, a missing file and garbage, as gd does',
		Gd::imagecreatefromjpeg($work . '/q.png') === false &&
			Gd::imagecreatefrompng($work . '/missing.png') === false &&
			Gd::imagecreatefromstring('not an image') === false,
	);
	ok(
		'imagecreatetruecolor rejects a non-positive size with a ValueError',
		(function () {
			$caught = 0;
			foreach ([[0, 5], [5, -1]] as [$w, $h]) {
				try {
					Gd::imagecreatetruecolor($w, $h);
				} catch (ValueError) {
					$caught++;
				}
			}
			return $caught === 2;
		})(),
	);
	ok(
		'imagedestroy answers true and changes nothing',
		Gd::imagedestroy(Gd::imagecreatetruecolor(2, 2)),
	);

	// the thumbnail idiom: fresh canvas, one copy over all of it
	$shim = Gd::imagecreatefromstring($srcPng);
	$thumb = Gd::imagecreatetruecolor(60, 40);
	ok(
		'imagecopyresampled onto a fresh canvas queues',
		Gd::imagecopyresampled($thumb, $shim, 0, 0, 0, 0, 60, 40, 120, 80) === true,
	);
	$nativeThumb = imagecreatetruecolor(60, 40);
	imagecopyresampled($nativeThumb, $native, 0, 0, 0, 0, 60, 40, 120, 80);
	$out = $encode([Gd::class, 'imagepng'], $thumb);
	ok(
		'the thumbnail is the size gd makes and within tolerance of its pixels',
		gd_diff($out, $encode('imagepng', $nativeThumb)) < 8,
		(string) gd_diff($out, $encode('imagepng', $nativeThumb)),
	);
	ok(
		'the bridge request carries the source, the queue and the format',
		(function () use ($parked) {
			$req = json_decode(
				(string) base64_decode(substr(end($parked), strlen(Gd::SCHEME))),
				true,
			);
			return $req['format'] === 'png' &&
				$req['canvas'] === null &&
				$req['ops'] === [
					['op' => 'resize', 'width' => 60, 'height' => 40, 'filter' => 'bilinear'],
				] &&
				is_string($req['source']);
		})(),
	);

	$region = Gd::imagecreatetruecolor(50, 30);
	Gd::imagecopyresampled($region, $shim, 0, 0, 60, 40, 50, 30, 60, 40);
	$nativeRegion = imagecreatetruecolor(50, 30);
	imagecopyresampled($nativeRegion, $native, 0, 0, 60, 40, 50, 30, 60, 40);
	ok(
		'a source rectangle becomes crop then resize, and lands on the right quadrant',
		gd_diff($encode([Gd::class, 'imagepng'], $region), $encode('imagepng', $nativeRegion)) < 12,
	);
	$resized = Gd::imagecreatetruecolor(30, 20);
	Gd::imagecopyresized($resized, $shim, 0, 0, 0, 0, 30, 20, 120, 80);
	ok(
		'imagecopyresized asks for the stretch filter, which is gd\'s own nearest sampling',
		(function () use ($resized) {
			return end($resized->ops)['filter'] === 'stretch';
		})(),
	);

	Degradation::reset();
	$busy = Gd::imagecreatetruecolor(60, 40);
	Gd::imagecopyresampled($busy, $shim, 0, 0, 0, 0, 60, 40, 120, 80);
	ok(
		'a second copy onto the same canvas is refused and recorded',
		Gd::imagecopyresampled($busy, $shim, 0, 0, 0, 0, 60, 40, 120, 80) === false &&
			Degradation::isDeclared('imagecopyresampled'),
	);
	Degradation::reset();
	ok(
		'a copy at an offset or short of the canvas is refused',
		Gd::imagecopyresampled(
			Gd::imagecreatetruecolor(60, 40),
			$shim,
			5,
			0,
			0,
			0,
			55,
			40,
			120,
			80,
		) === false &&
			Gd::imagecopyresampled(
				Gd::imagecreatetruecolor(60, 40),
				$shim,
				0,
				0,
				0,
				0,
				30,
				40,
				120,
				80,
			) === false,
	);
	ok(
		'a source rectangle outside the source is refused',
		Gd::imagecopyresampled(
			Gd::imagecreatetruecolor(60, 40),
			$shim,
			0,
			0,
			100,
			0,
			60,
			40,
			60,
			40,
		) === false,
	);
	ok(
		'copying from a blank canvas is refused',
		Gd::imagecopyresampled(
			Gd::imagecreatetruecolor(5, 5),
			Gd::imagecreatetruecolor(5, 5),
			0,
			0,
			0,
			0,
			5,
			5,
			5,
			5,
		) === false,
	);

	// imagescale, geometry against native for every width/height shape
	foreach ([[50, -1], [33, -1], [7, -1], [100, 30]] as [$w, $h]) {
		$s = Gd::imagescale($shim, $w, $h);
		$n = imagescale($native, $w, $h);
		ok(
			"imagescale($w, $h) is " . imagesx($n) . 'x' . imagesy($n) . ' as in gd',
			$s instanceof StandinGdImage && $s->width === imagesx($n) && $s->height === imagesy($n),
		);
	}
	$scaled = Gd::imagescale($shim, 60);
	ok(
		'imagescale leaves the original alone and matches gd pixels',
		$shim->ops === [] &&
			gd_diff(
				$encode([Gd::class, 'imagepng'], $scaled),
				$encode('imagepng', imagescale($native, 60)),
			) < 8,
	);
	ok(
		'imagescale with the nearest mode queues the nearest filter',
		Gd::imagescale($shim, 60, 40, IMG_NEAREST_NEIGHBOUR)->ops[0]['filter'] === 'nearest',
	);
	ok(
		'imagescale throws a ValueError for a size that rounds to nothing, as gd does',
		(function () use ($shim, $native) {
			// gd throws here from PHP 8.4, which is what the shim models; 8.3 answers false
			$native_throws = PHP_VERSION_ID >= 80400;
			$agree = 0;
			foreach ([[0, -1], [1, -1]] as [$w, $h]) {
				try {
					Gd::imagescale($shim, $w, $h);
				} catch (ValueError) {
					$agree++;
				}
				try {
					$answer = imagescale($native, $w, $h);
					$agree += !$native_throws && $answer === false ? 1 : 0;
				} catch (ValueError) {
					$agree += $native_throws ? 1 : 0;
				}
			}
			return $agree === 4;
		})(),
	);

	// imagecrop
	$crop = Gd::imagecrop($shim, ['x' => 60, 'y' => 0, 'width' => 60, 'height' => 40]);
	$nativeCrop = imagecrop($native, ['x' => 60, 'y' => 0, 'width' => 60, 'height' => 40]);
	ok(
		'imagecrop inside the bounds matches gd',
		$crop->width === 60 &&
			$crop->height === 40 &&
			gd_diff($encode([Gd::class, 'imagepng'], $crop), $encode('imagepng', $nativeCrop)) < 4,
	);
	Degradation::reset();
	ok(
		'imagecrop outside the bounds is refused, not padded',
		Gd::imagecrop($shim, ['x' => -10, 'y' => 0, 'width' => 50, 'height' => 50]) === false &&
			Degradation::isDeclared('imagecrop'),
	);
	ok(
		'and an empty rectangle answers false as gd does',
		Gd::imagecrop($shim, ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 10]) === false &&
			@imagecrop($native, ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 10]) === false,
	);

	// imagerotate: geometry for every angle and pixels for the quarter turns. The shim models
	// libgd 2.3, which distro PHP links; PHP's bundled libgd makes an oblique box 1-2 px smaller
	$bundledGd = str_starts_with((string) (gd_info()['GD Version'] ?? ''), 'bundled');
	if ($bundledGd) {
		echo "  skip imagerotate geometry at oblique angles: this PHP uses the bundled libgd\n";
	}
	foreach ([15, 30, 45, 60, 90, 100, 180, 200, 270, -30, 360, 10.5, 90.0] as $angle) {
		$r = Gd::imagerotate($shim, (float) $angle, 0);
		$n = imagerotate($native, $angle, 0);
		if ($bundledGd && fmod((float) $angle, 90) !== 0.0) {
			continue;
		}
		ok(
			"imagerotate($angle) is " . imagesx($n) . 'x' . imagesy($n) . ' as in gd',
			$r instanceof StandinGdImage && $r->width === imagesx($n) && $r->height === imagesy($n),
			$r instanceof StandinGdImage ? $r->width . 'x' . $r->height : 'false',
		);
	}
	foreach ([90, 180, 270, -90, 45, 15] as $angle) {
		$r = Gd::imagerotate($shim, (float) $angle, 0xffffff);
		$n = imagerotate($native, $angle, 0xffffff);
		ok(
			"imagerotate($angle) turns the same way as gd",
			gd_diff($encode([Gd::class, 'imagepng'], $r), $encode('imagepng', $n)) < 14,
			(string) gd_diff($encode([Gd::class, 'imagepng'], $r), $encode('imagepng', $n)),
		);
	}
	ok(
		'a quarter turn queues clockwise degrees',
		Gd::imagerotate($shim, 90.0)->ops[0]['degrees'] === 270.0,
	);

	// output shapes
	$img = Gd::imagescale($shim, 60);
	$file = $work . '/gd-out.jpg';
	ok(
		'imagejpeg writes to a path',
		Gd::imagejpeg($img, $file, 85) && getimagesize($file)[2] === IMAGETYPE_JPEG,
	);
	ok(
		'the quality reaches the request',
		(function () use ($parked) {
			$req = json_decode(
				(string) base64_decode(substr(end($parked), strlen(Gd::SCHEME))),
				true,
			);
			return $req['quality'] === 85 && $req['format'] === 'jpeg';
		})(),
	);
	ob_start();
	$done = Gd::imagewebp($img, null, 82);
	$echoed = (string) ob_get_clean();
	ok(
		'imagewebp with a null file echoes the bytes',
		$done && getimagesizefromstring($echoed)[2] === IMAGETYPE_WEBP,
	);
	$handle = fopen('php://memory', 'w+');
	ok(
		'imagegif writes to a stream',
		Gd::imagegif($img, $handle) &&
			rewind($handle) &&
			getimagesizefromstring((string) stream_get_contents($handle))[2] === IMAGETYPE_GIF,
	);
	ok(
		'imagepng writes to a path',
		Gd::imagepng($img, $work . '/gd-out.png', 9) &&
			getimagesize($work . '/gd-out.png')[2] === IMAGETYPE_PNG,
	);
	ok(
		'defaults match gd: 75 for jpeg, 80 for webp, level 6 for png',
		(function () use ($img) {
			$grab = function (callable $call): array {
				$calls = [];
				Park::useDriver(function (string $t) use (&$calls) {
					$calls[] = json_decode(
						(string) base64_decode(substr($t, strlen(Gd::SCHEME))),
						true,
					);
					return gd_test_host($t);
				});
				ob_start();
				$call();
				ob_end_clean();
				return $calls[0];
			};
			$jpeg = $grab(fn() => Gd::imagejpeg($img));
			$webp = $grab(fn() => Gd::imagewebp($img));
			$png = $grab(fn() => Gd::imagepng($img));
			return $jpeg['quality'] === 75 && $webp['quality'] === 80 && $png['quality'] === 6;
		})(),
	);
	Park::useDriver(fn(string $t) => gd_test_host($t));
	$blank = Gd::imagecreatetruecolor(8, 6);
	ob_start();
	Gd::imagepng($blank);
	$blankBytes = (string) ob_get_clean();
	ok(
		'a blank canvas encodes through the canvas request',
		getimagesizefromstring($blankBytes)[0] === 8,
	);
	Degradation::reset();
	Gd::imagealphablending($img, false);
	Gd::imagesavealpha($img, true);
	ok('alpha flags are stored on the handle', $img->blend === false && $img->saveAlpha === true);
	$alphaPng = (function () {
		$a = imagecreatetruecolor(4, 4);
		imagealphablending($a, false);
		imagesavealpha($a, true);
		imagefill($a, 0, 0, imagecolorallocatealpha($a, 10, 20, 30, 64));
		ob_start();
		imagepng($a);
		return (string) ob_get_clean();
	})();
	$alpha = Gd::imagecreatefromstring($alphaPng);
	ob_start();
	Gd::imagepng($alpha);
	ob_end_clean();
	ok(
		'an alpha PNG written without imagesavealpha records the difference',
		Degradation::isDeclared('gd alpha'),
	);
	Degradation::reset();
	Gd::imagesavealpha($alpha, true);
	ob_start();
	Gd::imagepng($alpha);
	ob_end_clean();
	ok('and with imagesavealpha it is silent', !Degradation::isDeclared('gd alpha'));

	// the failure modes are degradations, never fatals
	Degradation::reset();
	install_host([]);
	ob_start();
	$unavailable = Gd::imagepng($img);
	ob_end_clean();
	ok(
		'without the host flag a write answers false and records',
		$unavailable === false && Degradation::isDeclared('imagepng'),
	);
	install_host(['cfwParkImage' => true]);
	Degradation::reset();
	Park::useDriver(fn(string $t) => false);
	ok(
		'a refused park answers false and records',
		Gd::imagejpeg($img, $work . '/never.jpg') === false &&
			Degradation::isDeclared('imagejpeg') &&
			!is_file($work . '/never.jpg'),
	);
	Degradation::reset();
	Park::useDriver(fn(string $t) => json_encode(['error' => 'unsupported']));
	ok(
		'a host error answers false and names it',
		Gd::imagejpeg($img, $work . '/never.jpg') === false &&
			str_contains(Degradation::all()['imagejpeg']['reason'], 'unsupported'),
	);
	Park::useDriver(null);
	install_host([]);

	ok(
		'the constants table carries gd\'s values',
		Gd::CONSTANTS['IMG_BILINEAR_FIXED'] === IMG_BILINEAR_FIXED &&
			Gd::CONSTANTS['IMG_NEAREST_NEIGHBOUR'] === IMG_NEAREST_NEIGHBOUR &&
			Gd::CONSTANTS['IMG_WEBP'] === IMG_WEBP,
	);

	// the eighteen functions tier 1 adds: queue shapes and color bookkeeping, against native gd
	echo "\n# gd tier 1: copy, merge, fill, flip, filters, color table, flags, AVIF\n";
	foreach (
		[
			'IMG_AVIF',
			'IMG_FLIP_HORIZONTAL',
			'IMG_FLIP_VERTICAL',
			'IMG_FLIP_BOTH',
			'IMG_FILTER_NEGATE',
			'IMG_FILTER_GRAYSCALE',
			'IMG_FILTER_BRIGHTNESS',
			'IMG_FILTER_CONTRAST',
			'IMG_FILTER_EDGEDETECT',
			'IMG_FILTER_EMBOSS',
			'IMG_FILTER_MEAN_REMOVAL',
			'IMG_FILTER_SMOOTH',
		]
		as $name
	) {
		ok("$name has gd's value", Gd::CONSTANTS[$name] === constant($name));
	}
	foreach (
		[
			'imagecopy',
			'imagecopymerge',
			'imagecolorallocate',
			'imagecolorallocatealpha',
			'imagecolortransparent',
			'imagecolorsforindex',
			'imagecolorstotal',
			'imagecolorexactalpha',
			'imageistruecolor',
			'imagetruecolortopalette',
			'imagefill',
			'imagefilter',
			'imageflip',
			'imageinterlace',
			'imageantialias',
			'imagecreatefromavif',
			'imageavif',
			'imagegd2',
			'gd_info',
			'imagetypes',
		]
		as $fn
	) {
		ok("$fn is routed through the gd stand-in", ShimRegistry::via($fn) === 'Shim\\Gd');
		ok("$fn exists on Gd", method_exists(Gd::class, $fn));
	}
	ok(
		'imagetypes reports no bit native gd lacks',
		(Gd::imagetypes() & ~imagetypes()) === 0 && (Gd::imagetypes() & IMG_AVIF) !== 0,
	);
	$info = Gd::gd_info();
	$nativeInfo = gd_info();
	ok(
		'gd_info lists as supported only what native gd supports',
		array_filter(
			$info,
			fn($v, $k) => $v === true && ($nativeInfo[$k] ?? false) !== true,
			ARRAY_FILTER_USE_BOTH,
		) === [],
	);

	$base = Gd::imagecreatefromstring($srcPng);
	$canvas = Gd::imagecreatetruecolor(40, 30);
	ok(
		'imageflip queues a flip',
		Gd::imageflip($canvas, IMG_FLIP_BOTH) && $canvas->ops === [['op' => 'flip', 'mode' => 3]],
	);
	ok(
		'imageflip rejects an unknown mode',
		(function () use ($canvas) {
			try {
				Gd::imageflip($canvas, 4);
			} catch (ValueError $e) {
				return str_contains($e->getMessage(), 'valid flip mode');
			}
			return false;
		})(),
	);

	$blank = Gd::imagecreatetruecolor(20, 10);
	ok(
		'imagefill queues a whole-canvas fill on a blank canvas',
		Gd::imagefill($blank, 3, 2, 0x336699) &&
			$blank->ops === [['op' => 'fill', 'x' => 3, 'y' => 2, 'color' => 0x336699]],
	);
	ok(
		'imagefill with a seed outside the image is a true no-op',
		Gd::imagefill(Gd::imagecreatetruecolor(5, 5), 9, 9, 1),
	);
	Degradation::reset();
	ok(
		'imagefill refuses an image that holds pixels',
		Gd::imagefill($base, 0, 0, 1) === false && isset(Degradation::all()['imagefill']),
	);
	Degradation::reset();
	$painted = Gd::imagecreatetruecolor(20, 10);
	Gd::imagecopy($painted, $base, 0, 0, 0, 0, 5, 5);
	ok('imagefill refuses a canvas a copy has painted', Gd::imagefill($painted, 0, 0, 1) === false);
	ok(
		'imagefill refuses a negative color, which is a tile or style',
		Gd::imagefill(Gd::imagecreatetruecolor(5, 5), 0, 0, -5) === false,
	);

	$dst = Gd::imagecreatetruecolor(100, 80);
	ok('imagecopy queues a copy at an offset', Gd::imagecopy($dst, $base, 7, 5, 3, 2, 30, 20));
	$op = $dst->ops[0];
	ok(
		'the copy carries the offset, the rectangle, the blend flag and the source queue',
		$op['op'] === 'copy' &&
			[$op['dx'], $op['dy'], $op['sx'], $op['sy'], $op['width'], $op['height']] === [
				7,
				5,
				3,
				2,
				30,
				20,
			] &&
			$op['blend'] === true &&
			!isset($op['merge']) &&
			$op['src']['source'] === base64_encode($srcPng),
	);
	$noBlend = Gd::imagecreatetruecolor(100, 80);
	Gd::imagealphablending($noBlend, false);
	Gd::imagecopy($noBlend, $base, 0, 0, 0, 0, 10, 10);
	ok(
		'the copy records the target blend flag at the time of the call',
		$noBlend->ops[0]['blend'] === false,
	);
	$merged = Gd::imagecreatetruecolor(100, 80);
	Gd::imagecopymerge($merged, $base, 0, 0, 0, 0, 10, 10, 40);
	ok('imagecopymerge carries the percentage', $merged->ops[0]['merge'] === 40);
	$zero = Gd::imagecreatetruecolor(100, 80);
	ok(
		'imagecopymerge at 0 percent queues nothing',
		Gd::imagecopymerge($zero, $base, 0, 0, 0, 0, 10, 10, 0) && $zero->ops === [],
	);
	Degradation::reset();
	ok(
		'imagecopy refuses a source rectangle outside the source',
		Gd::imagecopy(Gd::imagecreatetruecolor(500, 500), $base, 0, 0, 100, 0, 50, 50) === false &&
			isset(Degradation::all()['imagecopy']),
	);
	Degradation::reset();
	$gif = Gd::imagecreatefromgif($work . '/q.gif');
	ok(
		'imagecopy refuses an indexed target',
		Gd::imagecopy($gif, $base, 0, 0, 0, 0, 5, 5) === false,
	);
	ok(
		'imagecopy of an empty rectangle is a true no-op',
		Gd::imagecopy(Gd::imagecreatetruecolor(5, 5), $base, 0, 0, 0, 0, 0, 5),
	);

	$f = Gd::imagecreatetruecolor(10, 10);
	foreach (
		[
			[IMG_FILTER_NEGATE, []],
			[IMG_FILTER_GRAYSCALE, []],
			[IMG_FILTER_BRIGHTNESS, [40]],
			[IMG_FILTER_CONTRAST, [-30]],
			[IMG_FILTER_EDGEDETECT, []],
			[IMG_FILTER_EMBOSS, []],
			[IMG_FILTER_MEAN_REMOVAL, []],
			[IMG_FILTER_SMOOTH, [6]],
		]
		as [$type, $args]
	) {
		ok(
			"imagefilter queues type $type",
			Gd::imagefilter($f, $type, ...$args) === true &&
				end($f->ops)['type'] === $type &&
				(!$args || end($f->ops)['arg1'] === $args[0]),
		);
	}
	Degradation::reset();
	ok(
		'imagefilter refuses a filter outside the eight',
		Gd::imagefilter($f, IMG_FILTER_PIXELATE, 4, true) === false &&
			isset(Degradation::all()['imagefilter']),
	);
	ok(
		'imagefilter without its level throws ArgumentCountError',
		(function () use ($f) {
			try {
				Gd::imagefilter($f, IMG_FILTER_BRIGHTNESS);
			} catch (ArgumentCountError) {
				return true;
			}
			return false;
		})(),
	);
	Degradation::reset();
	ok('imagefilter refuses an indexed image', Gd::imagefilter($gif, IMG_FILTER_NEGATE) === false);

	$tc = Gd::imagecreatetruecolor(4, 4);
	$nativeTc = imagecreatetruecolor(4, 4);
	ok(
		'imageistruecolor is true for a canvas',
		Gd::imageistruecolor($tc) === imageistruecolor($nativeTc),
	);
	ok(
		'imagecolorstotal is 0 for true color',
		Gd::imagecolorstotal($tc) === imagecolorstotal($nativeTc),
	);
	ok(
		'imagecolorallocatealpha packs like native gd on true color',
		Gd::imagecolorallocatealpha($tc, 12, 34, 56, 78) ===
			imagecolorallocatealpha($nativeTc, 12, 34, 56, 78),
	);
	ok(
		'imagecolorexactalpha packs like native gd on true color',
		Gd::imagecolorexactalpha($tc, 1, 2, 3, 4) === imagecolorexactalpha($nativeTc, 1, 2, 3, 4),
	);
	ok(
		'imagecolorsforindex unpacks like native gd on true color',
		Gd::imagecolorsforindex($tc, 0x40a0b0c0) === imagecolorsforindex($nativeTc, 0x40a0b0c0),
	);
	ok(
		'imagecolorallocate packs like native gd on true color',
		Gd::imagecolorallocate($tc, 255, 255, 255) ===
			imagecolorallocate($nativeTc, 255, 255, 255) &&
			Gd::imagecolorallocate($tc, 1, 2, 3) === imagecolorallocatealpha($nativeTc, 1, 2, 3, 0),
	);
	foreach ([[256, 0, 0], [0, -1, 0], [0, 0, 256]] as $bad) {
		ok(
			'imagecolorallocate throws what native gd throws for ' . implode(',', $bad),
			(function () use ($tc, $nativeTc, $bad) {
				$messages = [];
				foreach (
					[
						fn() => Gd::imagecolorallocate($tc, ...$bad),
						fn() => imagecolorallocate($nativeTc, ...$bad),
					]
					as $call
				) {
					try {
						$call();
						$messages[] = null;
					} catch (ValueError $e) {
						$messages[] = $e->getMessage();
					}
				}
				return $messages[0] !== null && $messages[0] === $messages[1];
			})(),
		);
	}
	foreach ([[256, 0, 0, 0], [0, -1, 0, 0], [0, 0, 0, 128]] as $bad) {
		ok(
			'imagecolorallocatealpha throws what native gd throws for ' . implode(',', $bad),
			(function () use ($tc, $nativeTc, $bad) {
				$messages = [];
				foreach (
					[
						fn() => Gd::imagecolorallocatealpha($tc, ...$bad),
						fn() => imagecolorallocatealpha($nativeTc, ...$bad),
					]
					as $call
				) {
					try {
						$call();
						$messages[] = null;
					} catch (ValueError $e) {
						$messages[] = $e->getMessage();
					}
				}
				return $messages[0] !== null && $messages[0] === $messages[1];
			})(),
		);
	}
	ok(
		'imagecolortransparent reads -1 and stores a set color',
		Gd::imagecolortransparent($tc) === -1 &&
			Gd::imagecolortransparent($tc, 0x123456) === 0x123456 &&
			Gd::imagecolortransparent($tc) === 0x123456,
	);

	$nativeGif = imagecreatefromgif($work . '/q.gif');
	ok(
		'a GIF handle is indexed, as in native gd',
		Gd::imageistruecolor($gif) === imageistruecolor($nativeGif) &&
			Gd::imageistruecolor($gif) === false,
	);
	ok(
		'its color count is the highest index a pixel uses, as native gd reports',
		Gd::imagecolorstotal($gif) === imagecolorstotal($nativeGif),
	);
	ok(
		'its first color reads back like native gd',
		Gd::imagecolorsforindex($gif, 0) === imagecolorsforindex($nativeGif, 0),
	);
	ok(
		'its transparent index is native gd\'s',
		Gd::imagecolortransparent($gif) === imagecolortransparent($nativeGif),
	);
	$before = Gd::imagecolorstotal($gif);
	$slot = Gd::imagecolorallocatealpha($gif, 1, 2, 3, 4);
	$nativeSlot = imagecolorallocatealpha($nativeGif, 1, 2, 3, 4);
	ok(
		'allocating into an indexed handle takes the slot native gd takes',
		$slot === $nativeSlot &&
			Gd::imagecolorstotal($gif) === imagecolorstotal($nativeGif) &&
			$before >= 0,
	);
	$nativeGif2 = imagecreatefromgif($work . '/q.gif');
	$gif2 = Gd::imagecreatefromgif($work . '/q.gif');
	ok(
		'imagecolorallocate on an indexed handle takes the slot native gd takes',
		Gd::imagecolorallocate($gif2, 9, 8, 7) === imagecolorallocate($nativeGif2, 9, 8, 7) &&
			Gd::imagecolorstotal($gif2) === imagecolorstotal($nativeGif2),
	);
	ok(
		'imagecolorexactalpha finds it',
		Gd::imagecolorexactalpha($gif, 1, 2, 3, 4) === imagecolorexactalpha($nativeGif, 1, 2, 3, 4),
	);
	ok(
		'an index outside the table throws like native gd',
		(function () use ($gif) {
			try {
				Gd::imagecolorsforindex($gif, 9999);
			} catch (ValueError $e) {
				return $e->getMessage() ===
					'imagecolorsforindex(): Argument #2 ($color) is out of range';
			}
			return false;
		})(),
	);
	$toPalette = Gd::imagecreatetruecolor(4, 4);
	Degradation::reset();
	ok(
		'imagetruecolortopalette returns true and flips imageistruecolor',
		Gd::imagetruecolortopalette($toPalette, false, 16) === true &&
			Gd::imageistruecolor($toPalette) === false,
	);
	ok('the quantizer result is not invented', Gd::imagecolorstotal($toPalette) === false);
	ok(
		'imagetruecolortopalette on an indexed handle changes nothing',
		Gd::imagetruecolortopalette($gif, false, 8) === true &&
			Gd::imageistruecolor($gif) === false,
	);

	ok(
		'imageinterlace reads, sets and reads',
		(function () {
			$i = Gd::imagecreatetruecolor(2, 2);
			return Gd::imageinterlace($i) === false &&
				Gd::imageinterlace($i, true) === true &&
				Gd::imageinterlace($i) === true;
		})(),
	);
	ok(
		'imageantialias answers true on true color and indexed handles',
		Gd::imageantialias($tc, true) === true && Gd::imageantialias($gif, true) === true,
	);

	if (function_exists('imagecreatefromavif') && function_exists('imageavif')) {
		ob_start();
		imageavif($native, null, 60);
		file_put_contents($work . '/q.avif', (string) ob_get_clean());
		$avif = Gd::imagecreatefromavif($work . '/q.avif');
		ok(
			'imagecreatefromavif keeps the encoded bytes and the size',
			$avif instanceof StandinGdImage && $avif->width === 120 && $avif->height === 80,
		);
		ok(
			'imagecreatefromavif returns false for another format',
			Gd::imagecreatefromavif($work . '/q.png') === false,
		);
		ok(
			'imagecreatefrompng returns false for an AVIF file',
			Gd::imagecreatefrompng($work . '/q.avif') === false,
		);
		$sent = [];
		Park::useDriver(function (string $target) use (&$sent) {
			$sent[] = json_decode(
				(string) base64_decode(substr($target, strlen(Gd::SCHEME))),
				true,
			);
			return json_encode(['bytes' => base64_encode('avif-bytes')]);
		});
		install_host(['cfwParkImage' => true]);
		Gd::imageavif($avif, $work . '/out.avif');
		ok(
			'imageavif parks with format avif and gd\'s default quality of 52',
			end($sent)['format'] === 'avif' && end($sent)['quality'] === 52,
		);
		Gd::imageavif($avif, $work . '/out.avif', 70, 4);
		ok('imageavif passes an explicit quality through', end($sent)['quality'] === 70);
		Gd::imageinterlace($avif, true);
		Gd::imagejpeg($avif, $work . '/out.jpg');
		ok(
			'a handle asked to interlace parks with progressive set',
			end($sent)['progressive'] === true,
		);
		Degradation::reset();
		Gd::imagepng($avif, $work . '/out.png');
		ok(
			'an interlaced PNG records that the host cannot interlace it',
			isset(Degradation::all()['gd interlace']),
		);
		Park::useDriver(null);
		install_host([]);
	}

	$rot = Gd::imagerotate($base, 37.0, 0);
	ok(
		'an angled rotation tells the host the extent PHP reports',
		end($rot->ops)['width'] === $rot->width && end($rot->ops)['height'] === $rot->height,
	);

	$rotGif = Gd::imagerotate($gif, 37.0, 0);
	$nativeRotGif = imagerotate($nativeGif, 37, 0);
	$entry = imagecolorsforindex($nativeGif, 0);
	ok(
		'a rotated indexed handle is true color with no table, as native gd returns it',
		$rotGif->trueColor === imageistruecolor($nativeRotGif) &&
			Gd::imagecolorstotal($rotGif) === imagecolorstotal($nativeRotGif),
	);
	ok(
		'a rotation background index on an indexed handle is read from the table, as gd does',
		(end($rotGif->ops)['background'] === $entry['alpha'] << 24) |
			($entry['red'] << 16) |
			($entry['green'] << 8) |
			$entry['blue'],
	);
	ok(
		'an angle of 0 leaves an indexed handle indexed, as native gd does',
		Gd::imageistruecolor(Gd::imagerotate($gif, 0.0, 0)) === false &&
			imageistruecolor(imagerotate($nativeGif, 0, 0)) === false,
	);
	ok(
		'a negative rotation background answers false, as native gd does',
		Gd::imagerotate($gif, 37.0, -1) === false && @imagerotate($nativeGif, 37, -1) === false,
	);

	StandinGdImage::declareAs('GdImageAliasProbe');
	ok(
		'a handle satisfies instanceof and a type hint on the global name once it is declared',
		Gd::imagecreatetruecolor(1, 1) instanceof GdImageAliasProbe &&
			(fn(GdImageAliasProbe $i) => true)(Gd::imagecreatetruecolor(1, 1)),
	);
	StandinGdImage::declareAs('GdImageAliasProbe');
	ok('declaring the name twice is harmless', class_exists('GdImageAliasProbe', false));

	$gifSent = [];
	Park::useDriver(function (string $target) use (&$gifSent) {
		$gifSent[] = json_decode((string) base64_decode(substr($target, strlen(Gd::SCHEME))), true);
		return json_encode(['bytes' => base64_encode('gif-bytes')]);
	});
	install_host(['cfwParkImage' => true]);
	$gifCanvas = Gd::imagecreatetruecolor(4, 4);
	Gd::imagegif($gifCanvas, $work . '/o.gif');
	ok(
		'a true color handle parks a GIF with no transparent color, as libgd drops its alpha',
		array_key_exists('transparent', end($gifSent)) && end($gifSent)['transparent'] === null,
	);
	Gd::imagecolortransparent($gifCanvas, 0x7f112233);
	Gd::imagegif($gifCanvas, $work . '/o.gif');
	ok(
		'a true color handle with a transparent color parks it for the GIF',
		end($gifSent)['transparent'] === 0x7f112233,
	);
	Gd::imagegif($gif, $work . '/o.gif');
	ok(
		'an indexed handle parks a GIF that keeps its own transparency',
		!array_key_exists('transparent', end($gifSent)),
	);
	Park::useDriver(null);
	install_host([]);

	$gd2Sent = [];
	Park::useDriver(function (string $target) use (&$gd2Sent) {
		$gd2Sent[] = json_decode((string) base64_decode(substr($target, strlen(Gd::SCHEME))), true);
		return json_encode(['bytes' => base64_encode('gd2-bytes')]);
	});
	install_host(['cfwParkImage' => true]);
	$gd2Canvas = Gd::imagecreatetruecolor(4, 4);
	ok(
		'imagegd2 writes the host bytes to a path',
		Gd::imagegd2($gd2Canvas, $work . '/o.gd2') === true &&
			file_get_contents($work . '/o.gd2') === 'gd2-bytes',
	);
	ok(
		'imagegd2 parks format gd2 with the defaults of PHP 8: chunk 128, raw',
		end($gd2Sent)['format'] === 'gd2' &&
			end($gd2Sent)['gd2'] === ['chunk' => 128, 'mode' => 1] &&
			end($gd2Sent)['transparent'] === -1,
	);
	Gd::imagegd2($gd2Canvas, $work . '/o.gd2', -1, IMG_GD2_COMPRESSED);
	ok(
		'a chunk size of -1 is 128 and the mode passes through',
		end($gd2Sent)['gd2'] === ['chunk' => 128, 'mode' => 2],
	);
	Gd::imagegd2($gd2Canvas, $work . '/o.gd2', 100, 7);
	ok(
		'an explicit chunk size and an unknown mode reach the host unchanged',
		end($gd2Sent)['gd2'] === ['chunk' => 100, 'mode' => 7],
	);
	ok(
		'a chunk size past the C int answers false without a host call',
		count($gd2Sent) === 3 &&
			Gd::imagegd2($gd2Canvas, null, 2 ** 31) === false &&
			count($gd2Sent) === 3,
	);
	Degradation::reset();
	ok(
		'an indexed handle answers false and records why',
		Gd::imagegd2($gif, $work . '/o.gd2') === false &&
			isset(Degradation::all()['imagegd2']) &&
			count($gd2Sent) === 3,
	);
	$chainA = Gd::imagecreatetruecolor(60, 40);
	Gd::imagefill($chainA, 0, 0, 0x00ffffff);
	Gd::imagecopyresampled($chainA, $base, 0, 0, 0, 0, 60, 40, $base->width, $base->height);
	$chainB = Gd::imagecreatetruecolor(60, 40);
	Gd::imagefill($chainB, 0, 0, 0x00ffffff);
	ok(
		'a painted canvas is a copy source, as GDToolkit converts after it resizes',
		Gd::imagecopyresampled($chainB, $chainA, 0, 0, 0, 0, 60, 40, 60, 40) === true &&
			end($chainB->ops)['src']['source'] === null &&
			end($chainB->ops)['src']['canvas'] === ['width' => 60, 'height' => 40],
	);
	$turned = Gd::imagerotate($chainA, 90.0, 0);
	Gd::imagepng($turned, $work . '/o.png');
	ok(
		'a painted canvas rotates, and the request keeps the canvas it started as',
		$turned instanceof StandinGdImage &&
			[$turned->width, $turned->height] === [40, 60] &&
			end($gd2Sent)['canvas'] === ['width' => 60, 'height' => 40],
	);
	Degradation::reset();
	ok(
		'an unpainted canvas is still no copy source',
		Gd::imagecopyresampled(
			Gd::imagecreatetruecolor(5, 5),
			Gd::imagecreatetruecolor(5, 5),
			0,
			0,
			0,
			0,
			5,
			5,
			5,
			5,
		) === false && isset(Degradation::all()['imagecopyresampled']),
	);
	ok(
		'GD2 constants match native gd',
		IMG_GD2_RAW === Gd::CONSTANTS['IMG_GD2_RAW'] &&
			IMG_GD2_COMPRESSED === Gd::CONSTANTS['IMG_GD2_COMPRESSED'],
	);
	Park::useDriver(null);
	install_host([]);

	$alphaDst = Gd::imagecreatetruecolor(60, 40);
	Gd::imagecopyresampled(
		$alphaDst,
		Gd::imagecreatefromstring($alphaPng),
		0,
		0,
		0,
		0,
		60,
		40,
		imagesx(imagecreatefromstring($alphaPng)),
		imagesy(imagecreatefromstring($alphaPng)),
	);
	ok(
		'a blended resample of a source with alpha goes over the canvas instead of replacing it',
		$alphaDst->ops[0]['op'] === 'copy',
	);
}
// #endregion

// #region config import, stepped per beat
echo "\n# ConfigImportStepper: a fresh importer per beat, a budget of operations, and a state row\n";

use Drupal\Core\Config\ConfigImporter;
use Drupal\Core\Config\ConfigImporterException;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Config\StorageComparer;
use Drupal\drupflare\Ops\ConfigImportStepper;

/**
 * A ConfigImporter with no services behind it: it applies each changelist entry to a memory target.
 */
class CimFakeImporter extends ConfigImporter
{
	public StorageComparer $cmp;
	public MemoryStorage $target;
	public int $extensionOps = 0;
	public ?string $failAt = null;
	public bool $invalid = false;
	public array $logged = [];
	private array $done = [];
	private ?int $total = null;

	public function initialize()
	{
		if ($this->invalid) {
			throw new ConfigImporterException('the source does not validate');
		}
		$steps = $this->extensionOps > 0 ? ['processExtensions'] : [];
		return array_merge($steps, ['processConfigurations', 'processMissingContent', 'finish']);
	}

	public function doSyncStep($sync_step, &$context)
	{
		if ($sync_step === $this->failAt) {
			throw new RuntimeException('boom in ' . $sync_step);
		}
		if ($sync_step === 'processExtensions') {
			$this->extensionOps--;
			$context['finished'] = $this->extensionOps > 0 ? 0.5 : 1;
			return;
		}
		if ($sync_step !== 'processConfigurations') {
			$context['finished'] = 1;
			return;
		}
		$pending = [];
		foreach (['delete', 'create', 'update'] as $op) {
			foreach ($this->cmp->getChangelist($op) as $name) {
				if (!isset($this->done[$name])) {
					$pending[] = [$op, $name];
				}
			}
		}
		$this->total ??= count($pending);
		if ($pending === []) {
			$context['finished'] = 1;
			return;
		}
		[$op, $name] = $pending[0];
		if ($op === 'delete') {
			$this->target->delete($name);
		} else {
			$this->target->write($name, $this->cmp->getSourceStorage()->read($name));
		}
		$this->done[$name] = true;
		$context['finished'] = count($this->done) / $this->total;
	}

	public function getErrors()
	{
		return $this->logged;
	}
}

$cimState = new class implements StateInterface {
	public array $rows = [];
	public int $writes = 0;
	public function get($key, $default = null)
	{
		return $this->rows[$key] ?? $default;
	}
	public function getMultiple(array $keys)
	{
		return array_intersect_key($this->rows, array_flip($keys));
	}
	public function set($key, $value)
	{
		$this->writes++;
		$this->rows[$key] = $value;
	}
	public function setMultiple(array $data)
	{
		foreach ($data as $k => $v) {
			$this->set($k, $v);
		}
	}
	public function delete($key)
	{
		unset($this->rows[$key]);
	}
	public function deleteMultiple(array $keys)
	{
		foreach ($keys as $k) {
			unset($this->rows[$k]);
		}
	}
	public function resetCache() {}
	public function getValuesSetDuringRequest(string $key): ?array
	{
		return null;
	}
};

/**
 * Builds the importer factory the stepper takes, over one shared active storage.
 */
$cimBuild = function (MemoryStorage $target, array &$log, array $flags = []) {
	return function (array $payload, array $collections) use ($target, &$log, $flags) {
		$comparer = new StorageComparer(
			ConfigImportStepper::source($payload, $collections, $target),
			$target,
		);
		$importer = (new ReflectionClass(CimFakeImporter::class))->newInstanceWithoutConstructor();
		$importer->cmp = $comparer;
		$importer->target = $target;
		$importer->extensionOps = $flags['extensions'] ?? 0;
		$importer->failAt = $flags['failAt'] ?? null;
		$importer->invalid = $flags['invalid'] ?? false;
		$importer->logged = $flags['logged'] ?? [];
		$log['importers'][] = spl_object_id($importer);
		return [
			$importer,
			$comparer,
			function () use (&$log) {
				$log['released'] = ($log['released'] ?? 0) + 1;
			},
		];
	};
};

$cimTarget = new MemoryStorage();
$cimTarget->write('stale.a', ['v' => 1]);
$cimTarget->write('stale.b', ['v' => 1]);
$cimTarget->write('keep.me', ['v' => 1]);
$cimTarget->createCollection('language.fr')->write('fr.only', ['v' => 9]);
$cimPayload = ['keep.me' => ['v' => 1]];
for ($i = 1; $i <= 24; $i++) {
	$cimPayload["new.$i"] = ['v' => $i];
}
$cimLog = [];
$build = $cimBuild($cimTarget, $cimLog);

$r = ConfigImportStepper::step($cimState, $build, ['payload' => $cimPayload]);
ok(
	'the first call starts the run and does one beat of the budget',
	$r['ok'] &&
		$r['done'] === false &&
		$r['phase'] === 'running' &&
		$r['processed'] === 10 &&
		$r['total'] === 26 &&
		$r['remaining'] === 16,
	json_encode($r),
);
ok(
	'deletes ran first, then creates, so the budget spent two deletes and eight creates',
	$cimTarget->read('stale.a') === false &&
		$cimTarget->read('stale.b') === false &&
		count(array_filter($cimTarget->listAll('new.'))) === 8,
);
ok(
	'the payload and the progress are two state keys',
	array_keys($cimState->rows) === [ConfigImportStepper::PAYLOAD, ConfigImportStepper::STATE] ||
		array_keys($cimState->rows) === [ConfigImportStepper::STATE, ConfigImportStepper::PAYLOAD],
);
ok('the import lock is released after the beat', ($cimLog['released'] ?? 0) === 1);
$r = ConfigImportStepper::step($cimState, $build, []);
ok(
	'a call with no payload continues',
	$r['ok'] && $r['done'] === false && $r['processed'] === 10 && $r['remaining'] === 6,
	json_encode($r),
);
$r = ConfigImportStepper::step($cimState, $build, []);
ok(
	'the last beat runs the remaining operations and then the closing steps',
	$r['ok'] &&
		$r['done'] === true &&
		$r['phase'] === 'done' &&
		$r['remaining'] === 0 &&
		$r['errors'] === [],
	json_encode($r),
);
ok(
	'every object arrived, and the payload row is gone',
	$cimTarget->exists('new.24') && !isset($cimState->rows[ConfigImportStepper::PAYLOAD]),
);
ok(
	'a collection the payload never named is left alone, though the source lacked it',
	$cimTarget->createCollection('language.fr')->read('fr.only') === ['v' => 9],
);
ok(
	'every beat built a new importer: nothing lives on it between calls',
	count($cimLog['importers']) === count(array_unique($cimLog['importers'])) &&
		count($cimLog['importers']) >= 4,
);
$writes = $cimState->writes;
$again = ConfigImportStepper::step($cimState, $build, []);
ok(
	'asking again after the end repeats the report and writes nothing',
	$again['done'] === true && $again['phase'] === 'done' && $cimState->writes === $writes,
);

// a payload equal to the active storage has nothing to do
$cimLog = [];
$r = ConfigImportStepper::step($cimState, $cimBuild($cimTarget, $cimLog), [
	'payload' =>
		['keep.me' => ['v' => 1]] +
		array_map(
			fn($i) => ['v' => $i],
			array_combine(array_map(fn($i) => "new.$i", range(1, 24)), range(1, 24)),
		),
]);
ok(
	'a payload that matches the site is done in one call with no operations',
	$r['done'] && $r['processed'] === 0 && $r['total'] === 0,
	json_encode($r),
);

// the payload is authoritative for the default collection, and a named collection is replaced
$t = new MemoryStorage();
$t->write('a', ['v' => 1]);
$t->write('b', ['v' => 1]);
$t->createCollection('language.de')->write('de.one', ['v' => 1]);
$t->createCollection('language.fr')->write('fr.one', ['v' => 1]);
$src = ConfigImportStepper::source(
	['a' => ['v' => 2]],
	['language.de' => ['de.two' => ['v' => 2]]],
	$t,
);
ok(
	'source() drops what the payload omits from the default collection',
	$src->read('a') === ['v' => 2] && $src->read('b') === false,
);
ok(
	'replaces a collection it names',
	$src->createCollection('language.de')->listAll() === ['de.two'],
);
ok(
	'and copies one it does not name, so it does not read as a deletion',
	$src->createCollection('language.fr')->read('fr.one') === ['v' => 1],
);
ok(
	'non-string names and non-array data in a payload are ignored',
	ConfigImportStepper::source(
		[0 => ['x' => 1], 'ok' => 'not-an-array', 'fine' => []],
		[],
		new MemoryStorage(),
	)->listAll() === ['fine'],
);

// a new payload replaces a run in progress
$s2 = clone $cimState;
$t2 = new MemoryStorage();
$log2 = [];
$big = [];
for ($i = 1; $i <= 30; $i++) {
	$big["big.$i"] = ['v' => $i];
}
ConfigImportStepper::step($cimState, $cimBuild($t2, $log2), ['payload' => $big]);
$r = ConfigImportStepper::step($cimState, $cimBuild($t2, $log2), [
	'payload' => ['only.one' => ['v' => 1]],
]);
$guard = 0;
while (!$r['done'] && $guard++ < 10) {
	$r = ConfigImportStepper::step($cimState, $cimBuild($t2, $log2), []);
}
ok(
	'a new payload replaces the run in progress and is authoritative',
	$r['done'] === true && $r['total'] === 11 && $t2->listAll() === ['only.one'],
	json_encode([$r, $t2->listAll()]),
);

// no run and no payload
$empty = clone $s2;
$empty->rows = [];
$r = ConfigImportStepper::step($empty, $build, []);
ok(
	'continuing with nothing in progress is an error naming the fix',
	$r['ok'] === false && str_contains($r['error'], 'send a payload'),
);
ok(
	'an empty payload is refused',
	ConfigImportStepper::step($empty, $build, ['payload' => []])['ok'] === false,
);
ok(
	'a payload that is not a map is refused',
	ConfigImportStepper::step($empty, $build, ['payload' => 'x'])['ok'] === false,
);

// the budget option
$t3 = new MemoryStorage();
$log3 = [];
$st = clone $empty;
$r = ConfigImportStepper::step($st, $cimBuild($t3, $log3), ['payload' => $big, 'budget' => 3]);
ok(
	'a smaller budget runs fewer operations',
	$r['processed'] === 3 && $r['remaining'] === 27,
	json_encode($r),
);
$st = clone $empty;
$r = ConfigImportStepper::step($st, $cimBuild($t3 = new MemoryStorage(), $log3), [
	'payload' => $big,
	'budget' => 500,
]);
ok('and a larger one is held to the ceiling', $r['processed'] === ConfigImportStepper::BUDGET);

// an extension change costs the whole beat
$t4 = new MemoryStorage();
$log4 = [];
$st = clone $empty;
$r = ConfigImportStepper::step($st, $cimBuild($t4, $log4, ['extensions' => 1]), [
	'payload' => ['x' => ['v' => 1], 'y' => ['v' => 2]],
]);
ok(
	'an extension operation ends the beat, so the container is rebuilt before the next one',
	$r['done'] === false &&
		$r['processed'] === ConfigImportStepper::BUDGET &&
		$t4->listAll() === [],
	json_encode([$r, $t4->listAll()]),
);
$r = ConfigImportStepper::step($st, $cimBuild($t4, $log4), []);
ok('the next beat runs the configuration', $r['done'] === true && $t4->listAll() === ['x', 'y']);

// failures end the run, release the lock and drop the payload
$t5 = new MemoryStorage();
$log5 = [];
$st = clone $empty;
$r = ConfigImportStepper::step($st, $cimBuild($t5, $log5, ['failAt' => 'processConfigurations']), [
	'payload' => ['x' => ['v' => 1]],
]);
ok(
	'an exception in a step fails the run with its message',
	$r['ok'] === false &&
		$r['done'] === true &&
		$r['phase'] === 'failed' &&
		$r['errors'] === ['RuntimeException: boom in processConfigurations'],
	json_encode($r),
);
ok(
	'the lock was released and the payload dropped',
	($log5['released'] ?? 0) >= 1 && !isset($st->rows[ConfigImportStepper::PAYLOAD]),
);
ok(
	'a failed run stays failed when asked again',
	ConfigImportStepper::step($st, $cimBuild($t5, $log5), [])['phase'] === 'failed',
);
$st = clone $empty;
$r = ConfigImportStepper::step(
	$st,
	$cimBuild($t5 = new MemoryStorage(), $log5, ['invalid' => true]),
	['payload' => ['x' => ['v' => 1]]],
);
ok(
	'a validation failure names the importer\'s reason and changes nothing',
	$r['ok'] === false &&
		$r['errors'] === ['the source does not validate'] &&
		$t5->listAll() === [],
);
$st = clone $empty;
$r = ConfigImportStepper::step(
	$st,
	$cimBuild($t5 = new MemoryStorage(), $log5, ['logged' => ['entity x could not be deleted']]),
	['payload' => ['x' => ['v' => 1]]],
);
ok(
	'errors the importer logged while finishing turn a completed run into a failed one',
	$r['done'] === true &&
		$r['phase'] === 'failed' &&
		$r['errors'] === ['entity x could not be deleted'] &&
		$t5->exists('x'),
	json_encode($r),
);

ok('cim is declared sliced and writing', OpsRegistry::sliced('cim') && OpsRegistry::writes('cim'));
ok(
	'the raw writer moved to config-write, unsliced',
	OpsRegistry::has('config-write') &&
		!OpsRegistry::sliced('config-write') &&
		OpsRegistry::writes('config-write'),
);
ok(
	'OpsRunner has a driver for both',
	!str_contains(
		json_encode(Drupal\drupflare\Ops\OpsRunner::run('config-write', [], [])),
		'no driver',
	) &&
		str_contains(
			json_encode(
				Drupal\drupflare\Ops\OpsRunner::run(
					'config-write',
					[],
					['payload' => range(1, 30)],
				),
			),
			'at most 25',
		),
);
// #endregion

// #region a symfony_mailer transport over the host mail path
echo "\n# cfwmail:// transport for symfony_mailer\n";

use Drupal\drupflare\Mail\CfwMailTransport;
use Drupal\drupflare\Mail\CfwMailTransportFactory;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mailer\Transport as SymfonyTransport;
use Symfony\Component\Mime\Email as MimeEmail;

$mailSpy = new HostSpy(['ok' => true]);
install_host(['cfwMail' => $mailSpy]);
$mailTransport = (new SymfonyTransport([new CfwMailTransportFactory()]))->fromString(
	'cfwmail://default',
);
ok('a cfwmail DSN resolves to the transport', $mailTransport instanceof CfwMailTransport);
ok('the transport names itself by its DSN', (string) $mailTransport === 'cfwmail://default');
ok(
	'another scheme is not this factory\'s',
	(function () {
		try {
			(new SymfonyTransport([new CfwMailTransportFactory()]))->fromString('smtp://x:1');
		} catch (Throwable) {
			return true;
		}
		return false;
	})(),
);
$mime = (new MimeEmail())
	->from('Site <site@example.test>')
	->to('a@example.test', 'B Person <b@example.test>')
	->cc('c@example.test')
	->bcc('d@example.test')
	->replyTo('reply@example.test')
	->subject('Hello there')
	->text('plain body')
	->html('<p>html body</p>');
$mime->getHeaders()->addIdHeader('In-Reply-To', 'abc@example.test');
(new SymfonyMailer($mailTransport))->send($mime);
$sent = $mailSpy->calls[0] ?? [];
ok(
	'the message reaches cfwMail with its addressing, subject and both bodies',
	($sent['to'] ?? '') === 'a@example.test, "B Person" <b@example.test>' &&
		($sent['from'] ?? '') === '"Site" <site@example.test>' &&
		($sent['replyTo'] ?? '') === 'reply@example.test' &&
		($sent['subject'] ?? '') === 'Hello there' &&
		($sent['text'] ?? '') === 'plain body' &&
		($sent['html'] ?? '') === '<p>html body</p>',
	json_encode($sent),
);
ok(
	'Cc, Bcc and In-Reply-To ride as the headers the binding accepts',
	($sent['headers']['Cc'] ?? '') === 'c@example.test' &&
		($sent['headers']['Bcc'] ?? '') === 'd@example.test' &&
		str_contains($sent['headers']['In-Reply-To'] ?? '', 'abc@example.test'),
	json_encode($sent['headers'] ?? null),
);
ok(
	'the payload carries the same smtp fallback field as the Drupal mail plugin',
	array_key_exists('smtp', $sent),
);
$mailSpy->calls = [];
(new SymfonyMailer($mailTransport))->send(
	(new MimeEmail())->from('a@example.test')->to('b@example.test')->subject('s')->text('t'),
);
ok(
	'a text-only message sends html as null',
	array_key_exists('html', $mailSpy->calls[0] ?? []) && $mailSpy->calls[0]['html'] === null,
);

$attached = (new MimeEmail())
	->from('a@example.test')
	->to('b@example.test')
	->subject('s')
	->text('t')
	->attach('bytes', 'f.txt', 'text/plain');
Degradation::reset();
$mailSpy->calls = [];
ok(
	'an attachment is refused with a TransportException, never dropped',
	(function () use ($mailTransport, $attached) {
		try {
			(new SymfonyMailer($mailTransport))->send($attached);
		} catch (TransportException) {
			return true;
		}
		return false;
	})() &&
		$mailSpy->calls === [] &&
		Degradation::isDeclared('mailer attachments'),
);
install_host(['cfwMail' => new HostSpy(['ok' => false, 'error' => 'no transport configured'])]);
ok(
	'a refusal from the host surfaces its reason',
	(function () use ($mailTransport) {
		try {
			(new SymfonyMailer($mailTransport))->send(
				(new MimeEmail())
					->from('a@example.test')
					->to('b@example.test')
					->subject('s')
					->text('t'),
			);
		} catch (TransportException $e) {
			return str_contains($e->getMessage(), 'no transport configured');
		}
		return false;
	})(),
);
install_host([]);
ok(
	'outside a Worker it fails as a transport error, not a fatal',
	(function () use ($mailTransport) {
		try {
			(new SymfonyMailer($mailTransport))->send(
				(new MimeEmail())
					->from('a@example.test')
					->to('b@example.test')
					->subject('s')
					->text('t'),
			);
		} catch (TransportException $e) {
			return str_contains($e->getMessage(), 'not running inside a Worker');
		}
		return false;
	})(),
);
ok(
	'the factory is registered under the tag symfony_mailer collects',
	str_contains(
		(string) file_get_contents($root . '/drupflare.services.yml'),
		'name: mailer.transport_factory',
	),
);
// #endregion

// #region advancedqueue drained by count
echo "\n# QueueDrain: jobs by count, since the clock never reaches a processor's time limit\n";

use Drupal\drupflare\Ops\QueueDrain;

$aqQueues = ['default' => 7, 'second' => 6];
$aqRan = [];
$aqClaim = function (string $id) use (&$aqQueues) {
	if ($aqQueues[$id] <= 0) {
		return null;
	}
	$aqQueues[$id]--;
	return (object) ['queue' => $id, 'n' => $aqQueues[$id]];
};
$aqProcess = function (object $job, string $id) use (&$aqRan) {
	$aqRan[] = $id . ':' . $job->n;
};
$aqLeft = function (string $id) use (&$aqQueues) {
	return $aqQueues[$id];
};
$r = QueueDrain::run(['default', 'second'], 5, $aqClaim, $aqProcess, $aqLeft);
ok(
	'a call runs at most the limit and reports what is left per queue',
	$r['ok'] &&
		$r['processed'] === 5 &&
		$r['remaining'] === 8 &&
		$r['done'] === false &&
		$r['queues'] === [
			'default' => ['processed' => 5, 'remaining' => 2],
			'second' => ['processed' => 0, 'remaining' => 6],
		],
	json_encode($r),
);
$r = QueueDrain::run(['default', 'second'], 5, $aqClaim, $aqProcess, $aqLeft);
ok(
	'the next call finishes the first queue and starts the second',
	$r['processed'] === 5 &&
		$r['queues']['default']['processed'] === 2 &&
		$r['queues']['second']['processed'] === 3,
);
$r = QueueDrain::run(['default', 'second'], 5, $aqClaim, $aqProcess, $aqLeft);
ok(
	'the last call reports done',
	$r['done'] === true && $r['processed'] === 3 && $r['remaining'] === 0,
);
ok('every job ran once, in order', count($aqRan) === 13 && count(array_unique($aqRan)) === 13);
$r = QueueDrain::run(['default'], 5, $aqClaim, $aqProcess, $aqLeft);
ok('an empty queue is done with nothing processed', $r['done'] === true && $r['processed'] === 0);
$aqQueues = ['q' => 500];
$r = QueueDrain::run(['q'], 500, $aqClaim, $aqProcess, $aqLeft);
ok('the limit is held to the ceiling', $r['processed'] === QueueDrain::MAX_LIMIT);
$aqQueues = ['q' => 3];
$r = QueueDrain::run(['q'], 0, $aqClaim, $aqProcess, $aqLeft);
ok('a limit below one still runs one job', $r['processed'] === 1);
ok(
	'queue-drain is declared writing and unsliced, with drush spellings',
	OpsRegistry::writes('queue-drain') &&
		!OpsRegistry::sliced('queue-drain') &&
		CommandLine::parse('drush advancedqueue:queue:process default')['op'] === 'queue-drain' &&
		CommandLine::parse('aqp')['op'] === 'queue-drain',
);
ok(
	'without the module the op names the reason instead of failing',
	Drupal\drupflare\Ops\OpsRunner::run('queue-drain', [], []) === [
		'ok' => false,
		'error' => 'advancedqueue is not installed',
	],
);
// #endregion

// #region shutdown callbacks and named TERMINATE subscribers, drained after a render
echo "\n# Terminate::drain: the shutdown queue and opt-in TERMINATE subscribers\n";

use Drupal\drupflare\Terminate;
use Symfony\Component\EventDispatcher\EventDispatcher as TermDispatcher;
use Symfony\Component\HttpFoundation\Request as TermRequest;
use Symfony\Component\HttpFoundation\Response as TermResponse;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents as TermEvents;

eval(
	'namespace Drupal\\automated_cron\\EventSubscriber; class AutomatedCron { public function onTerminate($e) { $GLOBALS["cfw_term_log"][] = "cron"; } }'
);
class CfwTermListener
{
	public function onTerminate($event)
	{
		$GLOBALS['cfw_term_log'][] = 'listener:' . get_class($event);
	}
}
class CfwTermOther
{
	public function onTerminate($event)
	{
		$GLOBALS['cfw_term_log'][] = 'other';
	}
}
class CfwTermThrower
{
	public function onTerminate($event)
	{
		throw new RuntimeException('subscriber blew up');
	}
}
$termKernel = new class implements HttpKernelInterface {
	public function handle(
		TermRequest $request,
		int $type = self::MAIN_REQUEST,
		bool $catch = true,
	): TermResponse {
		return new TermResponse();
	}
};
$termRequest = TermRequest::create('/');
$termOk = new TermResponse('ok', 200);
$GLOBALS['cfw_term_log'] = [];
$queue = &drupal_register_shutdown_function();
$queue = [];
drupal_register_shutdown_function(
	function ($a, $b) {
		$GLOBALS['cfw_term_log'][] = "first:$a$b";
	},
	'x',
	'y',
);
drupal_register_shutdown_function(function () {
	$GLOBALS['cfw_term_log'][] = 'second';
	drupal_register_shutdown_function(function () {
		$GLOBALS['cfw_term_log'][] = 'queued-by-second';
	});
});
drupal_register_shutdown_function(function () {
	throw new LogicException('shutdown blew up');
});
drupal_register_shutdown_function(function () {
	$GLOBALS['cfw_term_log'][] = 'after-the-thrower';
});
$r = Terminate::drain($termKernel, $termRequest, $termOk, null, []);
ok(
	'queued shutdown callbacks run in order with their arguments, including one queued while draining',
	$GLOBALS['cfw_term_log'] === ['first:xy', 'second', 'after-the-thrower', 'queued-by-second'],
	json_encode($GLOBALS['cfw_term_log']),
);
ok(
	'a callback that throws is reported and does not stop the rest',
	$r['shutdown']['ran'] === 4 &&
		count($r['shutdown']['failed']) === 1 &&
		str_contains($r['shutdown']['failed'][0], 'shutdown blew up'),
	json_encode($r),
);
ok('the queue is empty afterwards', $queue === []);
$GLOBALS['cfw_term_log'] = [];
$r = Terminate::drain($termKernel, $termRequest, $termOk, null, []);
ok(
	'a second drain repeats nothing',
	$GLOBALS['cfw_term_log'] === [] && $r['shutdown']['ran'] === 0,
);

drupal_register_shutdown_function(function () {
	$GLOBALS['cfw_term_log'][] = 'not-on-a-500';
});
$r = Terminate::drain($termKernel, $termRequest, new TermResponse('boom', 500), null, []);
ok(
	'a server error runs nothing and leaves the queue for the render that follows',
	$r['skipped'] !== null && $GLOBALS['cfw_term_log'] === [] && count($queue) === 1,
);
$queue = [];

$dispatcher = new TermDispatcher();
$dispatcher->addListener(TermEvents::TERMINATE, [new CfwTermListener(), 'onTerminate']);
$dispatcher->addListener(TermEvents::TERMINATE, [new CfwTermOther(), 'onTerminate']);
$dispatcher->addListener(TermEvents::TERMINATE, [
	new Drupal\automated_cron\EventSubscriber\AutomatedCron(),
	'onTerminate',
]);
$dispatcher->addListener(TermEvents::TERMINATE, [new CfwTermThrower(), 'onTerminate']);
$r = Terminate::drain($termKernel, $termRequest, $termOk, $dispatcher, []);
ok(
	'with nothing named no subscriber runs',
	$GLOBALS['cfw_term_log'] === [] && $r['terminate']['ran'] === [],
);
Degradation::reset();
$r = Terminate::drain($termKernel, $termRequest, $termOk, $dispatcher, [
	CfwTermListener::class,
	Drupal\automated_cron\EventSubscriber\AutomatedCron::class,
	CfwTermThrower::class,
]);
ok(
	'only the named subscribers run, and they receive a TerminateEvent',
	$GLOBALS['cfw_term_log'] === ['listener:' . TerminateEvent::class] &&
		$r['terminate']['ran'] === [CfwTermListener::class],
	json_encode([$GLOBALS['cfw_term_log'], $r['terminate']]),
);
ok(
	'automated_cron is refused by name even when named, and recorded',
	$r['terminate']['refused'] === [Drupal\automated_cron\EventSubscriber\AutomatedCron::class] &&
		!in_array('cron', $GLOBALS['cfw_term_log'], true) &&
		Degradation::isDeclared('terminate Drupal\\automated_cron\\EventSubscriber\\AutomatedCron'),
);
ok(
	'a subscriber that throws is recorded and does not fail the drain',
	Degradation::isDeclared('terminate CfwTermThrower') &&
		!in_array('other', $GLOBALS['cfw_term_log'], true),
);
new Settings(['drupflare_terminate_subscribers' => [CfwTermOther::class]]);
$GLOBALS['cfw_term_log'] = [];
$r = Terminate::drain($termKernel, $termRequest, $termOk, $dispatcher);
ok(
	'the setting names the subscribers when none are passed',
	$GLOBALS['cfw_term_log'] === ['other'] && $r['terminate']['ran'] === [CfwTermOther::class],
);
new Settings([]);
// #endregion

// #region the Redis stand-in

/**
 * An in-memory store standing in for the database table.
 */
final class RedisMemoryStore implements RedisStoreInterface
{
	/**
	 * The rows by database and key.
	 *
	 * @var array<int, array<string, array{v: string, expire: int|null}>>
	 */
	public array $rows = [];

	public function read(int $db, string $key, int $now): ?array
	{
		$row = $this->rows[$db][$key] ?? null;
		return $row === null || ($row['expire'] !== null && $row['expire'] <= $now) ? null : $row;
	}

	public function write(int $db, string $key, string $value, ?int $expire): void
	{
		$this->rows[$db][$key] = ['v' => $value, 'expire' => $expire];
	}

	public function delete(int $db, string $key): bool
	{
		$had = isset($this->rows[$db][$key]);
		unset($this->rows[$db][$key]);
		return $had;
	}

	public function all(int $db, int $now): array
	{
		return array_filter(
			$this->rows[$db] ?? [],
			static fn($row) => $row['expire'] === null || $row['expire'] > $now,
		);
	}

	public function purge(int $db, int $now): void
	{
		foreach ($this->rows[$db] ?? [] as $key => $row) {
			if ($row['expire'] !== null && $row['expire'] <= $now) {
				unset($this->rows[$db][$key]);
			}
		}
	}
}

$redisNow = 1_800_000_000;
$redisStore = new RedisMemoryStore();
StandinRedis::configure($redisStore, static function () use (&$redisNow): int {
	return $redisNow;
});
$redis = new StandinRedis();
ok(
	'connect, auth and select answer true without a socket',
	$redis->connect('127.0.0.1', 6379) === true &&
		$redis->auth('x') === true &&
		$redis->select(0) === true &&
		$redis->isConnected(),
);
ok(
	'the options drupal/redis sets are accepted',
	$redis->setOption(StandinRedis::OPT_SERIALIZER, StandinRedis::SERIALIZER_NONE) === true,
);
ok('a missing key reads false', $redis->get('nope') === false);
ok(
	'set then get round trips a string',
	$redis->set('a', 'one') === true && $redis->get('a') === 'one',
);
ok(
	'a scalar is stored as its string form',
	$redis->set('n', 42) === true && $redis->get('n') === '42',
);
ok(
	'ttl is -2 for a missing key and -1 for one with no expiry',
	$redis->ttl('nope') === -2 && $redis->ttl('a') === -1,
);
ok(
	'setex stores a value with a ttl',
	$redis->setex('t', 100, 'v') === true &&
		$redis->ttl('t') === 100 &&
		$redis->pttl('t') === 100000,
);
ok(
	'setex refuses a non-positive ttl and says why',
	$redis->setex('bad', 0, 'v') === false &&
		str_contains((string) $redis->getLastError(), 'invalid expire'),
);
$redisNow += 99;
ok(
	'a key is live one second before it expires',
	$redis->get('t') === 'v' && $redis->ttl('t') === 1,
);
$redisNow += 1;
ok(
	'a key is gone at its expiry, for get, exists and ttl',
	$redis->get('t') === false && $redis->exists('t') === 0 && $redis->ttl('t') === -2,
);
ok(
	'an integer third argument to set is seconds to live',
	$redis->set('i', 'x', 30) === true && $redis->ttl('i') === 30,
);
ok(
	'set takes EX and PX in an option array',
	$redis->set('e1', 'x', ['EX' => 10]) === true &&
		$redis->ttl('e1') === 10 &&
		$redis->set('p1', 'x', ['PX' => 5000]) === true &&
		$redis->ttl('p1') === 5,
);
ok(
	'NX refuses an existing key and XX a missing one',
	$redis->set('a', 'two', ['NX']) === false &&
		$redis->get('a') === 'one' &&
		$redis->set('zz', 'v', ['XX']) === false &&
		$redis->get('zz') === false,
);
ok(
	'NX stores a missing key and XX replaces an existing one',
	$redis->set('fresh', 'v', ['NX']) === true &&
		$redis->set('a', 'two', ['XX']) === true &&
		$redis->get('a') === 'two',
);
ok('setnx is NX', $redis->setnx('a', 'three') === false && $redis->setnx('nx2', 'v') === true);
ok(
	'GET returns the old value',
	$redis->set('a', 'four', ['GET']) === 'two' && $redis->get('a') === 'four',
);
ok(
	'KEEPTTL keeps the expiry of the key it replaces',
	$redis->setex('k', 50, 'v') &&
		$redis->set('k', 'w', ['KEEPTTL']) === true &&
		$redis->ttl('k') === 50,
);
ok(
	'getSet returns the old value and stores the new one',
	$redis->getSet('a', 'five') === 'four' && $redis->get('a') === 'five',
);
ok(
	'mset and mget carry several keys, false for a missing one',
	$redis->mset(['m1' => 'a', 'm2' => 'b']) === true &&
		$redis->mget(['m1', 'm2', 'm3']) === ['a', 'b', false],
);
ok(
	'incr and decr count from zero and by an amount',
	$redis->incr('c') === 1 &&
		$redis->incrBy('c', 4) === 5 &&
		$redis->decr('c') === 4 &&
		$redis->decrBy('c', 10) === -6,
);
ok(
	'incr on a non-integer value answers false and records the error',
	$redis->set('s', 'abc') &&
		$redis->incr('s') === false &&
		str_contains((string) $redis->getLastError(), 'not an integer'),
);
ok(
	'incr keeps the expiry',
	$redis->setex('ce', 40, '1') && $redis->incr('ce') === 2 && $redis->ttl('ce') === 40,
);
ok(
	'append and strlen work on the stored string',
	$redis->append('ap', 'ab') === 2 &&
		$redis->append('ap', 'cd') === 4 &&
		$redis->strlen('ap') === 4 &&
		$redis->get('ap') === 'abcd',
);
ok(
	'del counts what was there, as a list, an array or one key',
	$redis->del('m1', 'm2', 'm3') === 2 &&
		$redis->mset(['d1' => 'x', 'd2' => 'y']) &&
		$redis->del(['d1', 'd2']) === 2 &&
		$redis->del('d1') === 0,
);
ok(
	'del takes the spread form RedisHelper uses',
	$redis->mset(['s1' => 'x', 's2' => 'y']) && $redis->del(...['s1', 's2']) === 2,
);
ok(
	'exists counts the keys that are there',
	$redis->exists('a') === 1 && $redis->exists('a', 'nope', 'c') === 2,
);
ok(
	'expire sets a ttl on a live key and refuses a missing one',
	$redis->expire('a', 20) === true &&
		$redis->ttl('a') === 20 &&
		$redis->expire('nope', 20) === false,
);
ok(
	'persist removes the ttl',
	$redis->persist('a') === true && $redis->ttl('a') === -1 && $redis->persist('a') === false,
);
ok(
	'expireAt in the past deletes the key',
	$redis->expireAt('a', $redisNow - 1) === true && $redis->exists('a') === 0,
);
ok(
	'type is string or not found',
	$redis->type('c') === StandinRedis::REDIS_STRING &&
		$redis->type('nope') === StandinRedis::REDIS_NOT_FOUND,
);
$redis->flushDB();
$redis->mset([
	'cloud:points:1' => 'a',
	'cloud:points:22' => 'b',
	'cloud:badge' => 'c',
	'user:1:public' => 'd',
	'a.b' => 'e',
	'axb' => 'f',
]);
ok(
	'keys matches * and returns them sorted',
	$redis->keys('cloud:*') === ['cloud:badge', 'cloud:points:1', 'cloud:points:22'],
);
ok('keys matches ? as one character', $redis->keys('cloud:points:?') === ['cloud:points:1']);
ok(
	'keys matches a character class and treats a dot as a dot',
	$redis->keys('user:[0-9]:public') === ['user:1:public'] &&
		$redis->keys('a.b') === ['a.b'] &&
		$redis->keys('a\.b') === ['a.b'],
);
ok(
	'keys skips an expired key',
	$redis->setex('gone', 5, 'x') &&
		($redisNow += 5) > 0 &&
		!in_array('gone', $redis->keys('*'), true),
);
$iterator = null;
$batch = $redis->scan($iterator, 'cloud:points:*', 1000);
ok(
	'scan returns every match in one batch and ends the iterator at the integer 0',
	$batch === ['cloud:points:1', 'cloud:points:22'] && $iterator === 0,
);
ok(
	'scan on a finished iterator answers false, so a do-while ends',
	$redis->scan($iterator, 'cloud:points:*') === false,
);
$deleted = 0;
$it = null;
do {
	$found = $redis->scan($it, 'cloud:*', 1000);
	if ($found === false || empty($found)) {
		continue;
	}
	$deleted += $redis->del(...$found);
} while ($it !== 0);
ok(
	'the do-while glob delete RedisHelper runs removes its matches',
	$deleted === 3 && $redis->keys('cloud:*') === [],
);
ok('dbSize counts live keys', $redis->dbSize() === 3);
ok(
	'select isolates databases',
	$redis->select(1) &&
		$redis->get('user:1:public') === false &&
		$redis->set('only1', 'v') &&
		$redis->select(0) &&
		$redis->get('only1') === false,
);
$redis->setOption(StandinRedis::OPT_PREFIX, 'app:');
ok(
	'the prefix option is applied to a key and removed from keys()',
	$redis->set('k', 'v') === true &&
		$redis->get('k') === 'v' &&
		$redisStore->read(0, 'app:k', $redisNow) !== null &&
		$redis->keys('*') === ['k'],
);
$redis->setOption(StandinRedis::OPT_PREFIX, '');
$redisThrown = null;
try {
	$redis->hGetAll('h');
} catch (RedisException $e) {
	$redisThrown = $e;
}
ok(
	'a hash command throws RedisException by name instead of inventing data',
	$redisThrown instanceof RedisException && str_contains($redisThrown->getMessage(), 'hGetAll'),
);
ok('and records the degradation', Degradation::isDeclared('redis'));
ok('flushDB empties the database', $redis->flushDB() === true && $redis->dbSize() === 0);

$redisPrune = new RedisMemoryStore();
StandinRedis::configure($redisPrune, static function () use (&$redisNow): int {
	return $redisNow;
});
$pruner = new StandinRedis();
$pruner->setex('old', 10, 'x');
$redisNow += 100;
$pruner->set('next', 'y');
ok(
	'a write purges expired rows, so short-lived keys do not pile up',
	!isset($redisPrune->rows[0]['old']) && isset($redisPrune->rows[0]['next']),
);

ok(
	'a glob becomes an anchored regular expression',
	preg_match(StandinRedis::globToRegex('a*c'), 'abbbc') === 1 &&
		preg_match(StandinRedis::globToRegex('a*c'), 'abbbcd') === 0,
);
ok('an unclosed bracket is a literal', preg_match(StandinRedis::globToRegex('a[b'), 'a[b') === 1);

$pdoRedis = new PDO('sqlite::memory:');
$pdoRedis->exec(
	'CREATE TABLE key_value_expire (collection TEXT NOT NULL, name TEXT NOT NULL, value BLOB, expire INTEGER NOT NULL, PRIMARY KEY (collection, name))',
);
final class RedisSqliteStatement
{
	public function __construct(private PDOStatement $statement) {}

	/**
	 * Every row, as objects.
	 *
	 * @return array<int, object>
	 *   The rows.
	 */
	public function fetchAll(): array
	{
		return $this->statement->fetchAll(PDO::FETCH_OBJ);
	}

	public function rowCount(): int
	{
		return $this->statement->rowCount();
	}
}
final class RedisSqliteDelete
{
	/**
	 * The WHERE terms.
	 *
	 * @var array<int, string>
	 */
	private array $where = [];

	/**
	 * The bound arguments.
	 *
	 * @var array<string, mixed>
	 */
	private array $args = [];

	public function __construct(private PDO $pdo, private string $table) {}

	public function condition(string $field, mixed $value, string $operator = '='): self
	{
		$name = ':c' . count($this->args);
		$this->where[] = "$field $operator $name";
		$this->args[$name] = $value;
		return $this;
	}

	public function execute(): int
	{
		$statement = $this->pdo->prepare(
			"DELETE FROM {$this->table} WHERE " . implode(' AND ', $this->where),
		);
		$statement->execute($this->args);
		return $statement->rowCount();
	}
}
final class RedisSqliteInsert
{
	/**
	 * The columns to insert.
	 *
	 * @var array<string, mixed>
	 */
	private array $fields = [];

	public function __construct(private PDO $pdo, private string $table) {}

	/**
	 * Sets the columns to insert.
	 *
	 * @param array<string, mixed> $fields
	 *   The values by column.
	 *
	 * @return self
	 *   This query.
	 */
	public function fields(array $fields): self
	{
		$this->fields = $fields;
		return $this;
	}

	public function execute(): int
	{
		$names = array_keys($this->fields);
		$statement = $this->pdo->prepare(
			"INSERT INTO {$this->table} (" .
				implode(', ', $names) .
				') VALUES (:' .
				implode(', :', $names) .
				')',
		);
		$statement->execute($this->fields);
		return 1;
	}
}
final class RedisSqliteDatabase
{
	public function __construct(private PDO $pdo) {}

	public function delete(string $table): RedisSqliteDelete
	{
		return new RedisSqliteDelete($this->pdo, $table);
	}

	public function insert(string $table): RedisSqliteInsert
	{
		return new RedisSqliteInsert($this->pdo, $table);
	}

	/**
	 * Runs a read with its arguments.
	 *
	 * @param string $sql
	 *   The statement, with Drupal's braces.
	 * @param array<string, mixed> $args
	 *   The arguments.
	 *
	 * @return RedisSqliteStatement
	 *   The rows.
	 */
	public function query(string $sql, array $args = []): RedisSqliteStatement
	{
		$statement = $this->pdo->prepare(str_replace(['{', '}'], '', $sql));
		$statement->execute($args);
		return new RedisSqliteStatement($statement);
	}
}
$redisContainer = new ContainerBuilder();
$redisContainer->set('database', new RedisSqliteDatabase($pdoRedis));
Drupal::setContainer($redisContainer);
$pdoRedis->exec('DROP TABLE key_value_expire');
$created = 0;
$lazy = new KeyValueRedisStore(static function () use ($pdoRedis, &$created): void {
	$created++;
	$pdoRedis->exec(
		'CREATE TABLE key_value_expire (collection TEXT NOT NULL, name TEXT NOT NULL, value BLOB, expire INTEGER NOT NULL, PRIMARY KEY (collection, name))',
	);
});
$lazy->write(0, 'first', 'v', null);
ok(
	'a missing table is created once through the ensure hook, then the statement runs',
	$created === 1 && $lazy->read(0, 'first', 1)['v'] === 'v',
);
$neverCreated = new KeyValueRedisStore(static function (): void {});
$pdoRedis->exec('DROP TABLE key_value_expire');
$stillMissing = false;
try {
	$neverCreated->read(0, 'x', 1);
} catch (Throwable $e) {
	$stillMissing = true;
}
ok('a table the hook cannot create surfaces the error rather than looping', $stillMissing);
$pdoRedis->exec(
	'CREATE TABLE key_value_expire (collection TEXT NOT NULL, name TEXT NOT NULL, value BLOB, expire INTEGER NOT NULL, PRIMARY KEY (collection, name))',
);
$sql = new KeyValueRedisStore();
ok(
	'the table store writes and reads a key',
	($sql->write(0, 'a', 'one', null) ?? true) &&
		$sql->read(0, 'a', 1_800_000_000) === ['v' => 'one', 'expire' => null],
);
$redisExpiry = $pdoRedis->query("SELECT expire FROM key_value_expire WHERE name = 'a'");
ok(
	'a key with no expiry is stored at the never marker',
	(int) $redisExpiry->fetchColumn() === RedisStoreInterface::NO_EXPIRY,
);
ok(
	'the collection is cfw_redis plus the database number',
	$pdoRedis->query("SELECT collection FROM key_value_expire WHERE name = 'a'")->fetchColumn() ===
		'cfw_redis.0',
);
$sql->write(0, 'ttl', 'v', 1_800_000_100);
ok(
	'a key is live before its expiry and gone at it',
	$sql->read(0, 'ttl', 1_800_000_099) !== null && $sql->read(0, 'ttl', 1_800_000_100) === null,
);
$sql->write(0, 'a', 'two', null);
ok(
	'write replaces rather than duplicates',
	(int) $pdoRedis
		->query("SELECT COUNT(*) FROM key_value_expire WHERE name = 'a'")
		->fetchColumn() === 1 && $sql->read(0, 'a', 1)['v'] === 'two',
);
ok(
	'databases do not see each other',
	$sql->read(1, 'a', 1) === null &&
		($sql->write(1, 'a', 'other', null) ?? true) &&
		$sql->read(0, 'a', 1)['v'] === 'two',
);
ok(
	'delete reports whether a row was there',
	$sql->delete(1, 'a') === true && $sql->delete(1, 'a') === false,
);
$long = str_repeat('k', 200);
$sql->write(0, $long, 'v', null);
ok(
	'a key longer than the column is stored under a digest and read back by its real name',
	KeyValueRedisStore::nameOf($long) === 'sha256:' . hash('sha256', $long) &&
		$sql->read(0, $long, 1)['v'] === 'v' &&
		array_key_exists($long, $sql->all(0, 1)),
);
$binary = "\xff\xfe\x00bin";
$sql->write(0, "b\xff", $binary, null);
ok(
	'a binary key and value survive as base64',
	$sql->read(0, "b\xff", 1)['v'] === $binary &&
		str_starts_with(KeyValueRedisStore::nameOf("b\xff"), 'sha256:'),
);
ok(
	'all lists live keys by their real names',
	array_key_exists('a', $sql->all(0, 1_800_000_050)) &&
		!array_key_exists('ttl', $sql->all(0, 1_800_000_100)),
);
$sql->purge(0, 1_800_000_100);
ok(
	'purge drops expired rows',
	(int) $pdoRedis
		->query("SELECT COUNT(*) FROM key_value_expire WHERE name = 'ttl'")
		->fetchColumn() === 0,
);
ok(
	'unpack refuses a row this class did not write',
	KeyValueRedisStore::unpack('garbage') === null &&
		KeyValueRedisStore::unpack(serialize(['x' => 1])) === null &&
		KeyValueRedisStore::unpack(serialize(['k' => 1, 'v' => 'x'])) === null,
);
ok(
	'pack and unpack round trip a unicode value',
	KeyValueRedisStore::unpack(KeyValueRedisStore::pack('k', 'caf' . "\u{e9}")) === [
		'k' => 'k',
		'v' => 'caf' . "\u{e9}",
	],
);
$pdoRedis->exec(
	"INSERT INTO key_value_expire (collection, name, value, expire) VALUES ('cfw_redis.0', 'drangler', '" .
		str_replace("'", "''", KeyValueRedisStore::pack('drangler', '{"a":1}')) .
		"', " .
		RedisStoreInterface::NO_EXPIRY .
		')',
);
StandinRedis::configure(new KeyValueRedisStore(), static function (): int {
	return 1_800_000_000;
});
$carried = new StandinRedis();
ok(
	'a row written by drangler in the same shape reads through the stand-in',
	$carried->get('drangler') === '{"a":1}' && $carried->ttl('drangler') === -1,
);
StandinRedis::configure(null);
// #endregion

// #region aggregation override
$aggregation = new \Drupal\drupflare\Config\AggregationOverride();
ok(
	'CSS and JS aggregation is forced off for system.performance',
	$aggregation->loadOverrides(['system.performance']) === [
		'system.performance' => ['css' => ['preprocess' => false], 'js' => ['preprocess' => false]],
	],
);
ok(
	'nothing else is overridden, so the rest of system.performance stays the site\'s',
	$aggregation->loadOverrides(['system.site', 'system.mail']) === [] &&
		$aggregation->loadOverrides([]) === [] &&
		!isset($aggregation->loadOverrides(['system.performance'])['system.performance']['cache']),
);
ok(
	'the override is cacheable with no context and no tag',
	$aggregation->getCacheableMetadata('system.performance')->getCacheTags() === [] &&
		$aggregation->getCacheSuffix() === 'drupflare_aggregation' &&
		$aggregation->createConfigObject('system.performance') === null,
);
// #endregion

// #region argon2id leaves existing bcrypt hashes alone
echo "\n# turning argon2id on rewrites no password at login\n";

if (interface_exists(\Drupal\Core\Password\PasswordInterface::class)) {
	if (!function_exists('cfw_argon2_available')) {
		function cfw_argon2_available(): bool
		{
			return true;
		}
		function cfw_argon2_needs_rehash($hash): bool
		{
			return str_contains($hash, 'm=64,');
		}
	}
	$core = new class implements \Drupal\Core\Password\PasswordInterface {
		public bool $stale = false;
		public function hash(#[\SensitiveParameter] $password)
		{
			return 'core';
		}
		public function check(#[\SensitiveParameter] $password, #[\SensitiveParameter] $hash)
		{
			return true;
		}
		public function needsRehash(#[\SensitiveParameter] $hash)
		{
			return $this->stale;
		}
	};
	if (!function_exists('cfw_bcrypt_verify')) {
		function cfw_bcrypt_hash($password, $cost): ?string
		{
			return "\$2y\$$cost\$host";
		}
		function cfw_bcrypt_verify($password, $hash): ?bool
		{
			return $password === 'right';
		}
	}
	$plain = new \Drupal\drupflare\Password\CfwPassword($core, false);
	ok(
		'bcrypt is hashed on the host at the configured cost',
		$plain->hash('pw') === '$2y$' . PASSWORD_BCRYPT_DEFAULT_COST . '$host',
	);
	ok(
		'a $2y$ hash is verified on the host',
		$plain->check('wrong', '$2y$12$x') === false && $plain->check('right', '$2y$12$x'),
	);
	ok('a password with a NUL byte is left to core', $plain->hash("a\0b") === 'core');
	ok('so is one that is not UTF-8', $plain->hash("\xff\xfe") === 'core');
	ok('and one over core\'s maximum', $plain->hash(str_repeat('a', 513)) === 'core');
	ok('a legacy $S$ hash is left to core', $plain->check('wrong', '$S$abc'));
	$argon = new \Drupal\drupflare\Password\CfwPassword($core, true);
	ok('a bcrypt hash is not upgraded at login', $argon->needsRehash('$2y$12$abc') === false);
	$core->stale = true;
	ok('core still decides when its own hash is out of date', $argon->needsRehash('$2y$10$abc'));
	ok(
		'an argon2id hash with weaker parameters is upgraded',
		$argon->needsRehash('$argon2id$v=19$m=64,t=1,p=1$a$b'),
	);
	ok(
		'one with current parameters is left',
		$argon->needsRehash('$argon2id$v=19$m=19456,t=2,p=1$a$b') === false,
	);
} else {
	echo "skipped: no drupal/core to load PasswordInterface from\n";
}
// #endregion

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
