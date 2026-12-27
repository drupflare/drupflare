<?php

\defined('_JEXEC') or die();

use Joomla\CMS\Dispatcher\ComponentDispatcherFactoryInterface;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Extension\MVCComponent;
use Joomla\CMS\Extension\Service\Provider\ComponentDispatcherFactory;
use Joomla\CMS\Extension\Service\Provider\MVCFactory;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;

// the namespace map is built once per install, so a component added later registers its own root
$cfwLoader = include JPATH_LIBRARIES . '/vendor/autoload.php';
$cfwLoader->setPsr4(
	'Joomla\\Component\\Drupflare\\Administrator\\',
	JPATH_ADMINISTRATOR . '/components/com_drupflare/src/',
);

return new class implements ServiceProviderInterface {
	public function register(Container $container)
	{
		$container->registerServiceProvider(new MVCFactory('\\Joomla\\Component\\Drupflare'));
		$container->registerServiceProvider(
			new ComponentDispatcherFactory('\\Joomla\\Component\\Drupflare'),
		);

		$container->set(ComponentInterface::class, function (Container $container) {
			$component = new MVCComponent(
				$container->get(ComponentDispatcherFactoryInterface::class),
			);

			$component->setMVCFactory($container->get(MVCFactoryInterface::class));

			return $component;
		});
	}
};
