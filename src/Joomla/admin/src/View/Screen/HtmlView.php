<?php

namespace Joomla\Component\Drupflare\Administrator\View\Screen;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;

\defined('_JEXEC') or die();

class HtmlView extends BaseHtmlView
{
	/** the panels the owner panel draws here; packages has no Joomla route */
	public const PANELS = ['code', 'mail'];

	public $panel = 'code';

	public function display($tpl = null)
	{
		$panel = (string) Factory::getApplication()->getInput()->getWord('panel', 'code');
		$this->panel = in_array($panel, self::PANELS, true) ? $panel : 'code';

		return parent::display($tpl);
	}
}
