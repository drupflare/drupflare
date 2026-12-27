<?php

declare(strict_types=1);

namespace Drupal\drupflare\Form;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\drupflare\Controller\OwnerPanelController;
use Drupal\drupflare\Hook\OwnerTier;
use Drupal\drupflare\Ops\CommandLine;
use Drupal\drupflare\Ops\OpsRegistry;

/**
 * An admin page where a Drush user can type the commands this runtime has.
 *
 * There is no shell here: no `exec`, no `proc_open`, no sockets. Drush exists to give a shell a way
 * into Drupal, so it is not shipped. {@see OpsRegistry} covers the eight operations that carry most
 * of its value, and this form is the surface over them.
 *
 * NOTHING RUNS ON SUBMIT WITHOUT A CONFIRMATION STEP for an operation that writes. The form parses
 * the line, shows what it resolved to and what it will cost, and only then offers to run it. A
 * cache rebuild typed by accident is a denial-of-service primitive on this platform -- the next
 * request rebuilds `cache_discovery`, which is 82 entries and 574 bound parameters against a
 * measured ceiling of 100.
 */
final class OpsTerminalForm extends FormBase
{
	/**
	 * What to call this line in a message.
	 *
	 * A package line has no `op`; reading one would be an undefined-index notice on the success
	 * path, which is the half nobody exercises by hand.
	 *
	 * @param array $parsed
	 *   A successful parse result.
	 *
	 * @return string
	 *   The operation name, or the manager and verb.
	 */
	private static function name(array $parsed): string
	{
		return $parsed['kind'] === 'package'
			? sprintf('%s %s', $parsed['typed'], $parsed['verb'])
			: (string) $parsed['op'];
	}

	/**
	 * {@inheritdoc}
	 */
	public function getFormId(): string
	{
		return 'drupflare_ops_terminal';
	}

	/**
	 * {@inheritdoc}
	 */
	public function buildForm(array $form, FormStateInterface $form_state): array
	{
		$parsed = $form_state->get('parsed');

		$form['line'] = [
			'#type' => 'textfield',
			'#title' => $this->t('Command'),
			'#description' => $this->t(
				'The operations this runtime has, in Drush spelling. A leading <code>drush</code> is accepted and ignored.',
			),
			'#default_value' => (string) $form_state->getValue('line', ''),
			'#attributes' => ['placeholder' => 'en pathauto', 'autocomplete' => 'off'],
			'#required' => true,
		];

		$rows = [];
		foreach (OpsRegistry::operations() as $name => $spec) {
			$rows[] = [
				$name,
				$spec['label'],
				$spec['writes'] ? $this->t('writes') : $this->t('read only'),
				$spec['sliced'] ? $this->t('driven in the background') : $this->t('inline'),
			];
		}
		$form['available'] = [
			'#type' => 'details',
			'#title' => $this->t('Available Operations'),
			'#open' => $parsed === null,
			'#attached' => ['library' => ['drupflare/admin']],
			'table' => [
				'#type' => 'table',
				'#prefix' => '<div class="cfw-scroll">',
				'#suffix' => '</div>',
				'#header' => [
					$this->t('Command'),
					$this->t('What it Does'),
					$this->t('Effect'),
					$this->t('How it Runs'),
				],
				'#rows' => $rows,
			],
		];

		$form['actions']['#type'] = 'actions';
		$form['actions']['check'] = [
			'#type' => 'submit',
			'#value' => $this->t('Check'),
			'#submit' => ['::checkCommand'],
		];

		if ($parsed !== null && ($parsed['ok'] ?? false) === true) {
			$form['plan'] = [
				'#type' => 'item',
				'#title' => $this->t('This Will Run'),
				'#markup' => CommandLine::plan($parsed),
				'#weight' => -10,
			];
			$form['run'] = self::runner($parsed);
		}

		return $form;
	}

	/**
	 * What runs a checked line.
	 *
	 * The browser calls the Worker's `/ops` owner route: PHP has no host function that can run an
	 * operation, so a form submit here could only report that it did not run.
	 *
	 * @param array $parsed
	 *   A successful parse result.
	 *
	 * @return array
	 *   A render array placed below the form's buttons.
	 */
	private static function runner(array $parsed): array
	{
		if ($parsed['kind'] === 'package') {
			return [
				'#markup' => new TranslatableMarkup(
					'Packages are installed on the <a href=":url">Packages</a> screen.',
					[':url' => Url::fromRoute('drupflare.modules')->toString()],
				),
				'#weight' => 200,
			];
		}

		$panel = OwnerPanelController::panel('ops', 'drupflare.ops_terminal');
		$panel['#attributes']['data-cfw-op'] = (string) $parsed['op'];
		$panel['#attributes']['data-cfw-args'] = Json::encode($parsed['args']);
		$panel['#weight'] = 200;
		return $panel;
	}

	/**
	 * Parses without running, which is the whole first half of the form.
	 *
	 * @param array $form
	 *   The form.
	 * @param \Drupal\Core\Form\FormStateInterface $form_state
	 *   The form state.
	 */
	public function checkCommand(array &$form, FormStateInterface $form_state): void
	{
		$parsed = CommandLine::parse((string) $form_state->getValue('line', ''));
		$form_state->set('parsed', $parsed);
		$form_state->setRebuild(true);

		if (($parsed['ok'] ?? false) !== true) {
			// a REFUSAL and an unknown command read differently: one says "this platform does not
			// do that and here is why", the other says "check your spelling"
			$this->messenger()->addWarning((string) $parsed['error']);
			return;
		}
		if (
			self::deliversCode($parsed) &&
			!$this->currentUser()->hasPermission(OwnerTier::PERMISSION)
		) {
			$form_state->set('parsed', [
				'ok' => false,
				'error' => 'code delivery is not permitted',
			]);
			$this->messenger()->addWarning(
				$this->t(
					'@what delivers code this site did not ship with, which needs the "Own the Drupflare site" permission.',
					[
						'@what' => self::name($parsed),
					],
				),
			);
			return;
		}
		$this->messenger()->addStatus(
			$this->t('@what resolved. Nothing has run yet.', ['@what' => self::name($parsed)]),
		);
	}

	/**
	 * Whether a parsed line delivers code the site did not ship with.
	 *
	 * A package line installs from a registry; `en` installs a module, which on this platform means
	 * mounting a tree the pack does not carry. Both are a different trust level from rebuilding a
	 * cache, which is why they have their own permission -- a site can grant the operations terminal
	 * without granting the ability to add code to the runtime.
	 *
	 * @param array $parsed
	 *   A successful parse result.
	 *
	 * @return bool
	 *   TRUE when the line delivers code.
	 */
	private static function deliversCode(array $parsed): bool
	{
		return $parsed['kind'] === 'package' || ($parsed['op'] ?? '') === 'en';
	}

	/**
	 * {@inheritdoc}
	 */
	public function submitForm(array &$form, FormStateInterface $form_state): void
	{
		// check is the only button, and it has a handler of its own
	}
}
