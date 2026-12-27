<?php

declare(strict_types=1);

namespace Drupal\drupflare\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\drupflare\Host;
use Exception;

/**
 * The Packages screen on the modules page, with the list of what this site already holds.
 *
 * Composer never runs here, so `composer require` delivers nothing. The install, enable and check
 * steps are the Worker's owner routes, drawn by js/owner-panel.js; this controller adds only the
 * page and the delivered list, which the Worker reports through the host.
 */
final class ModulesController extends ControllerBase
{
	/**
	 * Asks the host what it holds.
	 *
	 * @return array|null
	 *   The decoded reply, or NULL when this is not running inside a Worker.
	 */
	private static function delivered(): ?array
	{
		try {
			$reply = Host::call('cfwModules', ['action' => 'list']);
		} catch (Exception) {
			return null;
		}
		return !empty($reply['ok']) ? $reply : null;
	}

	/**
	 * The page.
	 *
	 * @return array
	 *   A render array.
	 */
	public function page(): array
	{
		$held = self::delivered();
		if ($held === null) {
			return [
				'none' => [
					'#markup' =>
						'<p>' .
						$this->t(
							'This site is not running inside a Drupflare Worker, so there is nothing to report.',
						) .
						'</p>',
				],
			];
		}

		$build = [];
		$build['panel'] = OwnerPanelController::panel('packages', 'drupflare.modules');

		$rows = [];
		foreach ((array) ($held['packages'] ?? []) as $package) {
			$rows[] = [
				(string) ($package['name'] ?? ''),
				(string) ($package['source'] ?? ''),
				(string) ($package['revisions'] ?? ''),
				(string) ($package['active'] ?? ''),
			];
		}

		$build['held'] = [
			'#type' => 'details',
			'#title' => $this->t('Delivered to This Site'),
			'#open' => true,
			'table' => [
				'#theme' => 'table',
				'#prefix' => '<div class="cfw-scroll">',
				'#suffix' => '</div>',
				'#header' => [
					$this->t('Package'),
					$this->t('Source'),
					$this->t('Revisions'),
					$this->t('Active'),
				],
				'#rows' => $rows,
				'#empty' => $this->t('Nothing has been delivered to this site yet.'),
			],
		];
		return $build;
	}
}
