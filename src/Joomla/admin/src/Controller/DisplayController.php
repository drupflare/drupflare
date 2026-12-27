<?php

namespace Joomla\Component\Drupflare\Administrator\Controller;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;

\defined('_JEXEC') or die();

class DisplayController extends BaseController
{
	protected $default_view = 'screen';

	public function display($cachable = false, $urlparams = [])
	{
		if (!$this->app->getIdentity()->authorise('core.manage', 'com_drupflare')) {
			throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
		}

		return parent::display($cachable, $urlparams);
	}
}
