<?php

/**
 * Makes Joomla's `mysqli` database driver the bridge driver, with no change to Joomla's files.
 *
 * The caller names the Joomla root. Composer's loader is added to here rather than raced: a class
 * map entry wins over its PSR-4 lookup, so when the framework asks for its own
 * `Joomla\Database\Mysqli\MysqliDriver` the class it gets is `Joomla\Database\Cfw\CfwDriver`.
 */

return (static function (string $root): \Composer\Autoload\ClassLoader {
	$loader = require $root . '/libraries/vendor/autoload.php';
	$loader->addPsr4('Joomla\\Database\\Cfw\\', __DIR__ . '/Cfw');
	$loader->addPsr4('Drupflare\\Wp\\', __DIR__ . '/../Wp');
	$loader->addClassMap([
		'Joomla\\Database\\Mysqli\\MysqliDriver' => __DIR__ . '/MysqliDriver.php',
	]);
	return $loader;
})($root ?? getenv('CFW_JOOMLA_ROOT'));
