<?php

declare(strict_types=1);

namespace Drupal\drupflare\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;

/**
 * The Code, Mail and Sign-In screens. Each one is a mount point that js/owner-panel.js draws into.
 *
 * The script calls the Worker's owner routes from the browser. The owner signs in once at
 * /_cfw/login, and that cookie rides on same-origin requests, so no Drupal form sits in between and
 * PHP gets no new power. Access is the owner permission on the route; the Worker checks the token.
 */
final class OwnerPanelController extends ControllerBase
{
	/**
	 * Builds the mount point for one panel view.
	 *
	 * @param string $view
	 *   The view the script draws: code, packages, mail, signin or ops.
	 * @param string $route
	 *   The route this page is served at; the sign-in link returns the owner here.
	 *
	 * @return array
	 *   A render array.
	 */
	public static function panel(string $view, string $route): array
	{
		return [
			'#type' => 'html_tag',
			'#tag' => 'div',
			'#attributes' => [
				'data-cfw-panel' => $view,
				'data-cfw-next' => Url::fromRoute($route)->toString(),
			],
			'#attached' => ['library' => ['drupflare/owner-panel']],
		];
	}

	/**
	 * The Code screen: connected repositories and how a pull reaches the site.
	 *
	 * @return array
	 *   A render array.
	 */
	public function code(): array
	{
		return [
			'panel' => self::panel('code', 'drupflare.code'),
			'how' => [
				'#type' => 'details',
				'#title' => $this->t('How It Works'),
				'#open' => false,
				'copy' => [
					'#markup' =>
						'<p>' .
						$this->t(
							'A pull fetches one commit and writes the PHP, YAML, Twig, JS and CSS files. Tests, <code>vendor/</code> and <code>node_modules/</code> are left out, and module names come from <code>*.info.yml</code>. If the site does not start on the new code, the previous files are restored. The result is written back as a commit status.',
						) .
						'</p>',
				],
				'providers' => [
					'#theme' => 'table',
					'#header' => [
						$this->t('Provider'),
						$this->t('Read the Tree'),
						$this->t('Write a Status'),
						$this->t('Create a Webhook'),
					],
					'#rows' => [
						['GitHub', 'Contents: read', 'Commit statuses: write', 'Webhooks: write'],
						['GitLab', 'read_api', 'api', 'api + Maintainer'],
						['Bitbucket', 'repository:read', 'repository:read', 'webhook'],
						[
							'Gitea / Forgejo',
							'read:repository',
							'write:repository',
							'write:repository',
						],
						[
							'Any Git Remote',
							$this->t('Read access over HTTPS'),
							$this->t('No API'),
							$this->t('Register by hand'),
						],
					],
				],
				'bitbucket' => [
					'#markup' =>
						'<p>' .
						$this->t(
							'Bitbucket uses your Atlassian account email for the API and your Bitbucket username, which is case sensitive, for git over HTTPS. For a plain remote, press <strong>Set Up Webhook</strong> to get a secret and the delivery URL.',
						) .
						'</p>',
				],
			],
		];
	}

	/**
	 * The Mail screen: the Cloudflare account that sends mail, and the sending checks.
	 *
	 * @return array
	 *   A render array.
	 */
	public function mail(): array
	{
		return [
			'panel' => self::panel('mail', 'drupflare.mail'),
			'client' => [
				'#type' => 'details',
				'#title' => $this->t('How to Get a Client ID'),
				'#open' => false,
				'copy' => [
					'#markup' =>
						'<p>' .
						$this->t(
							'In the Cloudflare dashboard, open <em>Manage account &rsaquo; OAuth clients</em>, create a client with <strong>private</strong> visibility and register this callback: your site address followed by <code>/setup/cf/callback</code>.',
						) .
						'</p><p class="description">' .
						$this->t(
							'The grant is short-lived and you can revoke it from the dashboard. An account ID and API token set on the Worker also work.',
						) .
						'</p>',
				],
			],
			'free' => [
				'#type' => 'details',
				'#title' => $this->t('Sending on the Free Plan'),
				'#open' => false,
				'copy' => [
					'#markup' =>
						'<p>' .
						$this->t(
							'The free Workers plan sends only to verified destination addresses on your own routing domains, so registration and password-reset mail to visitors is refused. A paid plan, or an SMTP relay through <code>MAIL_TRANSPORT=smtp</code>, reaches anyone.',
						) .
						'</p>',
				],
			],
		];
	}

	/**
	 * The Sign-In screen: the OpenID Connect provider that single sign-on uses.
	 *
	 * @return array
	 *   A render array.
	 */
	public function signin(): array
	{
		return [
			'panel' => self::panel('signin', 'drupflare.signin'),
			'first' => [
				'#type' => 'details',
				'#title' => $this->t('Before the First Login'),
				'#open' => false,
				'copy' => [
					'#markup' =>
						'<p>' .
						$this->t(
							'Add the redirect URI shown above at your provider. Install <code>drupal/externalauth</code> on the Packages screen; without it a login has no account to land in.',
						) .
						'</p>',
				],
			],
			'refuses' => [
				'#type' => 'details',
				'#title' => $this->t('What a Login Refuses'),
				'#open' => false,
				'list' => [
					'#theme' => 'item_list',
					'#items' => [
						$this->t("A signature from a key outside the provider's JWKS"),
						$this->t('A token whose <code>iss</code> is not the issuer above'),
						$this->t(
							'A token whose <code>aud</code> belongs to another client of the same provider',
						),
						$this->t('An expired token'),
						$this->t('A nonce from a different login'),
					],
				],
			],
		];
	}
}
