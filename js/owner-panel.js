(function () {
	const LOGIN_PATH = '/_cfw/login';
	const POLL_MS = 2000;
	const MAX_POLLS = 100;
	const STALL_POLLS = 3;
	const PROVIDERS = {
		github: 'GitHub',
		gitlab: 'GitLab',
		bitbucket: 'Bitbucket',
		gitea: 'Gitea / Forgejo',
		generic: 'Any Git Remote'
	};

	class SignedOut extends Error {}

	const make = (tag, props, ...kids) => {
		const node = document.createElement(tag);
		for (const [key, value] of Object.entries(props || {})) {
			if (value === undefined || value === null || value === false) continue;
			if (key === 'text') node.textContent = String(value);
			else if (key === 'class') node.className = value;
			else if (key === 'on') node.addEventListener(value[0], value[1]);
			else if (['value', 'disabled', 'checked', 'href'].includes(key)) node[key] = value;
			else node.setAttribute(key, String(value));
		}
		node.append(...kids.filter(Boolean));
		return node;
	};
	const qs = (params) => new URLSearchParams(params).toString();
	const sleep = () => new Promise((done) => setTimeout(done, POLL_MS));

	function context(root) {
		const d = root.dataset;
		return {
			root,
			view: d.cfwPanel,
			next: d.cfwNext || location.pathname,
			cms: d.cfwCms || 'drupal',
			cls: {
				button: d.cfwButton ?? 'button',
				primary: d.cfwPrimary ?? 'button button--primary',
				danger: d.cfwDanger ?? 'button button--danger',
				table: d.cfwTable ?? ''
			}
		};
	}

	function signIn(ctx) {
		ctx.root.replaceChildren(
			make('p', { class: 'dim', text: 'Sign in to load this screen.' }),
			make('a', {
				class: ctx.cls.primary,
				href: LOGIN_PATH + '?next=' + encodeURIComponent(ctx.next),
				text: 'Sign In With Your Owner Token'
			})
		);
	}

	async function ask(ctx, path, query, init) {
		const url = query ? path + '?' + query : path;
		const res = await fetch(url, Object.assign({ credentials: 'same-origin' }, init || {}));
		if (res.status === 401) {
			signIn(ctx);
			throw new SignedOut('signed out');
		}
		const text = await res.text();
		let data;
		try {
			data = JSON.parse(text);
		} catch (e) {
			data = { ok: false, error: text.slice(0, 300) };
		}
		return { ok: res.ok && data.ok !== false, status: res.status, data };
	}

	async function call(ctx, path, query, init) {
		const reply = await ask(ctx, path, query, init);
		if (!reply.ok)
			throw new Error(reply.data.refused || reply.data.error || 'HTTP ' + reply.status);
		return reply.data;
	}

	function fail(out, prefix, err) {
		if (err instanceof SignedOut) return;
		out.textContent = prefix + err.message;
	}

	function report(out, line, data) {
		const more = make(
			'details',
			{},
			make('summary', { text: 'Details' }),
			make('pre', { text: JSON.stringify(data, null, 2).slice(0, 4000) })
		);
		out.replaceChildren(make('p', { text: line }), more);
	}

	// a wide table scrolls inside itself rather than widening the admin page
	function table(ctx, heads, rows) {
		return make(
			'div',
			{ style: 'overflow-x:auto' },
			make(
				'table',
				{ class: ctx.cls.table },
				make('thead', {}, make('tr', {}, ...heads.map((h) => make('th', { text: h })))),
				make('tbody', {}, ...rows)
			)
		);
	}

	const button = (ctx, label, kind, onClick) =>
		make('button', {
			type: 'button',
			class: ctx.cls[kind],
			text: label,
			on: ['click', onClick]
		});

	const submit = (ctx, label) =>
		make('button', { type: 'submit', class: ctx.cls.primary, text: label });

	// the hosts lay a label out inline, so each field stacks itself
	const field = (label, input) =>
		make(
			'label',
			{
				style: 'display:flex;flex-direction:column;gap:.25rem;margin:0 0 .75rem;max-width:32rem'
			},
			make('span', { text: label }),
			input
		);

	const fact = (label, value) =>
		make(
			'p',
			{},
			make('span', { class: 'dim', text: label + ' ' }),
			make('code', { text: value })
		);

	const intro = (text) => make('p', { class: 'dim', text });

	// #region code

	function syncText(r) {
		if (r.lastError) return 'Error: ' + r.lastError;
		if (r.previewOf) return 'Previewing #' + r.previewOf;
		if (!r.installed) return 'Nothing pulled yet';
		if (r.head && r.installed !== r.head) return 'Behind';
		return (r.files || 0) + ' files';
	}

	function showChanges(ctx, detail, data) {
		const c = data.counts || {};
		const lines = [
			make('h2', { text: String(data.sha || '').slice(0, 12) }),
			make('p', {
				class: 'dim',
				text:
					'+' +
					(c.added || 0) +
					' added, ~' +
					(c.modified || 0) +
					' modified, -' +
					(c.removed || 0) +
					' removed, ' +
					(c.unchanged || 0) +
					' unchanged. ' +
					(data.rowsWritten || 0) +
					' rows would be written.'
			})
		];
		if (data.modules && data.modules.length) {
			lines.push(
				make('p', {
					text:
						'Modules: ' +
						data.modules.map((m) => m.name + ' (' + m.type + ')').join(', ')
				})
			);
		}
		if (data.conflicts && data.conflicts.length) {
			lines.push(
				make('p', {
					text:
						data.conflicts.length +
						' conflicting path(s): ' +
						data.conflicts.map((x) => x.path + ' (owned by ' + x.owner + ')').join(', ')
				})
			);
		}
		const rows = (data.changes || [])
			.filter((ch) => ch.kind !== 'unchanged')
			.map((ch) =>
				make(
					'tr',
					{},
					make('td', {}, make('code', { text: ch.path })),
					make('td', { text: ch.kind }),
					make('td', {
						class: 'dim',
						text: '+' + (ch.added || 0) + ' / -' + (ch.removed || 0)
					})
				)
			);
		lines.push(
			rows.length
				? table(ctx, ['File', 'Change', 'Lines'], rows)
				: make('p', { class: 'dim', text: 'No file differs.' })
		);
		detail.replaceChildren(make('div', { class: 'card' }, ...lines));
	}

	function showPulls(ctx, detail, out, data, id) {
		const rows = (data.pulls || []).map((p) =>
			make(
				'tr',
				{},
				make('td', { text: '#' + p.id }),
				make('td', { text: p.title }),
				make(
					'td',
					{},
					make('code', { text: p.branch }),
					' to ',
					make('code', { text: p.target })
				),
				make('td', { text: p.author + (p.draft ? ' (draft)' : '') }),
				make(
					'td',
					{},
					button(ctx, 'Preview', 'button', async () => {
						out.textContent = 'Previewing #' + p.id + '...';
						try {
							const preview = await call(
								ctx,
								'/git',
								qs({ action: 'preview', id, pr: p.id })
							);
							out.textContent = 'Previewing #' + p.id + '.';
							showChanges(ctx, detail, preview);
						} catch (err) {
							fail(out, 'Failed: ', err);
						}
					})
				)
			)
		);
		detail.replaceChildren(
			make(
				'div',
				{ class: 'card' },
				make('h2', { text: 'Open Requests' }),
				rows.length
					? table(ctx, ['#', 'Title', 'Branch', 'Author', ''], rows)
					: make('p', { class: 'dim', text: 'Nothing open.' }),
				make('p', {
					class: 'dim',
					text: "A preview installs that request's head instead of the branch. Polling and pushes are held until you leave it."
				})
			)
		);
	}

	function remoteRow(ctx, r, out, detail, again) {
		const select = make(
			'select',
			{ 'aria-label': 'Switch Branch' },
			make('option', { value: '', text: 'Switch Branch...' })
		);
		select.addEventListener('focus', async () => {
			if (select.dataset.loaded) return;
			try {
				const data = await call(ctx, '/git', qs({ action: 'branches', id: r.id }));
				select.dataset.loaded = '1';
				for (const b of data.branches || []) {
					select.append(
						make('option', {
							value: b,
							text: b + (b === data.current ? ' (current)' : '')
						})
					);
				}
			} catch (err) {
				fail(out, 'Could not list branches: ', err);
			}
		});
		select.addEventListener('change', async () => {
			if (!select.value) return;
			out.textContent = 'Switching to ' + select.value + '...';
			try {
				const data = await call(
					ctx,
					'/git',
					qs({ action: 'switch', id: r.id, branch: select.value })
				);
				showChanges(ctx, detail, data);
				out.textContent = 'Switched to ' + select.value + '.';
			} catch (err) {
				fail(out, 'Could not switch: ', err);
			}
		});

		const interval = make('input', {
			type: 'number',
			min: '0',
			step: '5',
			value: String(r.intervalMinutes ?? 60),
			title: '0 turns polling off',
			'aria-label': 'Minutes Between Checks'
		});
		interval.addEventListener('change', async () => {
			try {
				const data = await call(
					ctx,
					'/git',
					qs({ action: 'interval', id: r.id, minutes: interval.value })
				);
				out.textContent = data.message || 'Saved.';
			} catch (err) {
				fail(out, 'Failed: ', err);
			}
		});

		const act = (label, kind, action, confirmText) =>
			button(ctx, label, kind, async () => {
				if (confirmText && !window.confirm(confirmText)) return;
				out.textContent = action + '...';
				try {
					const wire =
						action === 'hook' && r.provider === 'generic' ? 'hooksecret' : action;
					const data = await call(ctx, '/git', qs({ action: wire, id: r.id }));
					if (['diff', 'pull', 'unpreview'].includes(action)) {
						showChanges(ctx, detail, data);
						out.textContent =
							data.applied === false && data.rolledBack ? data.error : 'done';
					} else if (action === 'prs') {
						showPulls(ctx, detail, out, data, r.id);
						out.textContent = 'done';
					} else if (action === 'hook') {
						out.textContent = data.secret
							? 'Add this delivery URL and secret to your host. URL: ' +
								data.deliverTo +
								'  Secret: ' +
								data.secret
							: data.message + ' Delivery URL: ' + data.deliverTo;
					} else if (action === 'remove') {
						await again(data.message || 'done');
					} else {
						out.textContent = data.message || 'done';
					}
				} catch (err) {
					fail(out, 'Failed: ', err);
				}
			});

		const plan = r.lastPlan
			? '+' +
				(r.lastPlan.added ?? 0) +
				' ~' +
				(r.lastPlan.modified ?? 0) +
				' -' +
				(r.lastPlan.removed ?? 0)
			: '';

		return make(
			'tr',
			{},
			make(
				'td',
				{},
				make('strong', { text: r.repo }),
				' ',
				make('span', { class: 'dim', text: PROVIDERS[r.provider] || r.provider })
			),
			make('td', {}, make('code', { text: r.branch }), ' ', select),
			make(
				'td',
				{},
				r.head
					? make('code', { text: String(r.head).slice(0, 12) })
					: make('span', { class: 'dim', text: 'unknown' }),
				' ',
				make('span', {
					class: 'dim',
					text: r.checkedAt ? new Date(r.checkedAt).toLocaleString() : 'never checked'
				})
			),
			make(
				'td',
				{},
				make('span', { text: syncText(r) }),
				' ',
				make('span', { class: 'dim', text: plan })
			),
			make(
				'td',
				{},
				make('span', {
					text: r.hookInstalled ? r.proof || 'no delivery yet' : 'polling only'
				})
			),
			make('td', {}, interval, ' ', make('span', { class: 'dim', text: 'min' })),
			make(
				'td',
				{},
				make(
					'div',
					{ class: 'actions' },
					act('Pull Now', 'primary', 'pull'),
					act('Check', 'button', 'check'),
					act('Show Changes', 'button', 'diff'),
					act('Pull Requests', 'button', 'prs'),
					r.previewOf ? act('Exit Preview', 'button', 'unpreview') : null,
					act('Set Up Webhook', 'button', 'hook'),
					act(
						'Remove',
						'danger',
						'remove',
						'Disconnect ' + r.id + '? Its files stay installed.'
					)
				)
			)
		);
	}

	function addRepoForm(ctx, again) {
		const out = make('p', { role: 'status' });
		const provider = make(
			'select',
			{ name: 'provider' },
			...Object.entries(PROVIDERS).map(([v, t]) => make('option', { value: v, text: t }))
		);
		const text = (name, extra) =>
			make(
				'input',
				Object.assign(
					{ type: 'text', name, autocomplete: 'off', spellcheck: 'false' },
					extra
				)
			);
		const token = make('input', { type: 'password', name: 'token', autocomplete: 'off' });
		const interval = make('input', {
			type: 'number',
			name: 'interval',
			min: '0',
			step: '5',
			value: '60',
			title: '0 turns polling off'
		});
		const bitbucket = [
			field('Bitbucket Account Email', text('email')),
			field('Bitbucket Username', text('username'))
		];
		// only Bitbucket takes them; the fields set their own display, so hidden alone would lose
		const showBitbucket = () => {
			for (const node of bitbucket)
				node.style.display = provider.value === 'bitbucket' ? 'flex' : 'none';
		};
		provider.addEventListener('change', showBitbucket);
		showBitbucket();
		const form = make(
			'form',
			{},
			field('Provider', provider),
			field('Repository', text('repo', { placeholder: 'https://github.com/owner/repo' })),
			field('Branch', text('branch', { placeholder: 'Optional' })),
			field('Check Every (Minutes)', interval),
			field('Access Token', token),
			...bitbucket,
			submit(ctx, 'Connect')
		);
		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const f = new FormData(form);
			if (!f.get('repo')) {
				out.textContent = 'A repository is needed.';
				return;
			}
			if (!f.get('token') && f.get('provider') !== 'generic') {
				out.textContent = 'That provider needs an access token.';
				return;
			}
			out.textContent = 'Connecting...';
			try {
				const data = await call(
					ctx,
					'/git',
					qs({
						action: 'add',
						provider: f.get('provider'),
						repo: f.get('repo'),
						branch: f.get('branch') || '',
						email: f.get('email') || '',
						username: f.get('username') || '',
						interval: f.get('interval') || '60'
					}),
					// request logs record the query, so the token travels in a header
					{ headers: { 'x-drupflare-git-stored-token': f.get('token') || '' } }
				);
				await again('Connected ' + data.repo + ' at ' + (data.head || 'unknown') + '.');
			} catch (err) {
				fail(out, 'Could not connect: ', err);
			}
		});
		return make(
			'details',
			{ class: 'card', open: ctx.remotes === 0 },
			make('summary', { text: 'Add a Repository' }),
			form,
			out
		);
	}

	async function drawCode(ctx, note) {
		const reply = await call(ctx, '/git', qs({ action: 'list' }));
		const remotes = reply.remotes || [];
		const out = make('p', { role: 'status', text: note || '' });
		const detail = make('div');
		const again = (msg) => drawCode(ctx, msg);
		const addForm = addRepoForm({ ...ctx, remotes: remotes.length }, again);
		ctx.root.replaceChildren(
			intro('Every push to a connected repository installs on the site.'),
			remotes.length
				? table(
						ctx,
						[
							'Repository',
							'Branch',
							'Latest',
							'Installed',
							'Webhook',
							'Check Every',
							'Actions'
						],
						remotes.map((r) => remoteRow(ctx, r, out, detail, again))
					)
				: make('p', { class: 'dim', text: 'No repository connected yet.' }),
			out,
			detail,
			addForm
		);
		return detail;
	}

	// #endregion

	// #region packages

	function machineName(pkg) {
		return String(pkg).split('/').pop().replace(/-/g, '_');
	}

	function enableProgress(machine, body) {
		if (body.busy)
			return 'Enabling ' + machine + ': another request holds the object, waiting...';
		return 'Enabling ' + machine + ': step ' + (body.next + 1) + ' of ' + body.total + '.';
	}

	async function installPackage(ctx, name, force, out, enable) {
		out.textContent = 'Installing ' + name + '...';
		try {
			const data = await call(
				ctx,
				'/install',
				qs(force ? { module: name, force: '1' } : { module: name })
			);
			out.textContent =
				'Installed ' + name + ': ' + (data.files || 0) + ' files. Now enable it.';
			enable.disabled = false;
		} catch (err) {
			fail(out, 'Refused: ', err);
		}
	}

	async function enableModule(ctx, name, out) {
		const machine = machineName(name);
		out.textContent = 'Enabling ' + machine + '...';
		const query = qs({ module: machine });
		try {
			let body = await call(ctx, '/enable', query);
			let idle = 0;
			for (let polls = 0; body.done === false || body.retry === true; polls++) {
				if (polls === MAX_POLLS) {
					out.textContent =
						'Enabling ' +
						machine +
						' is still running after ' +
						MAX_POLLS +
						' polls. The job is open; enable it again to resume.';
					return;
				}
				idle = body.faults === 0 ? idle + 1 : 0;
				if (idle === STALL_POLLS) {
					out.textContent =
						'Enabling ' +
						machine +
						' stopped: ' +
						STALL_POLLS +
						' cut slices in a row ran no PHP. A cut step keeps the site on 503 until the job is enabled again.';
					return;
				}
				out.textContent =
					body.done === false
						? enableProgress(machine, body)
						: 'Enabling ' + machine + ': restarting the interpreter...';
				await sleep();
				body = await call(ctx, '/enable', query);
			}
			if (!body.nowEnabled) {
				out.textContent =
					'Not enabled: ' +
					(body.error || body.throwMessage || body.readbackError || 'unknown');
				return;
			}
			out.textContent = 'Enabled ' + machine + '.';
			if (body.armFill) {
				out.textContent = 'Enabled ' + machine + '. Waking the fill chain...';
				try {
					await call(ctx, '/armfill');
					out.textContent = 'Enabled ' + machine + '. Pages are regenerating.';
				} catch (err) {
					if (!(err instanceof SignedOut)) {
						out.textContent =
							'Enabled ' +
							machine +
							', but the fill chain did not wake: ' +
							err.message;
					}
				}
			}
		} catch (err) {
			fail(out, 'Refused: ', err);
		}
	}

	function packageResult(ctx, data, query) {
		const name = data.name || query;
		const verdict = data.verdict || 'unknown';
		const reason =
			data.reason ||
			(data.conflicts || [])
				.map((c) => c.reason)
				.filter(Boolean)
				.join('; ');
		const installable = verdict === 'installable' || verdict === 'unverifiable';
		const out = make('p', { role: 'status' });
		const enable = button(ctx, 'Enable', 'button', () => enableModule(ctx, name, out));
		enable.disabled = true;
		const install = button(ctx, 'Install', 'primary', () =>
			installPackage(ctx, name, verdict === 'unverifiable', out, enable)
		);
		const actions = installable
			? make('div', { class: 'actions' }, install, enable)
			: make('span', { class: 'dim', text: '-' });
		return make(
			'div',
			{},
			table(
				ctx,
				['Package', 'Version', 'Verdict', 'Reason', 'Actions'],
				[
					make(
						'tr',
						{},
						make('td', { text: name }),
						make('td', { text: data.version || '-' }),
						make('td', { text: verdict }),
						make('td', { text: reason }),
						make('td', {}, actions)
					)
				]
			),
			out
		);
	}

	async function drawPackages(ctx) {
		if (ctx.cms === 'wordpress') return drawWpPackages(ctx);
		const out = make('p', { role: 'status' });
		const result = make('div');
		const name = make('input', {
			type: 'text',
			name: 'q',
			placeholder: 'drupal/pathauto',
			spellcheck: 'false',
			autocomplete: 'off'
		});
		const form = make('form', {}, field('Package', name), submit(ctx, 'Check'));
		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const q = name.value.trim();
			if (!q) {
				out.textContent = 'Enter a package name.';
				return;
			}
			out.textContent = 'Checking ' + q + '...';
			try {
				const data = await call(ctx, '/installable', qs({ module: q }));
				result.replaceChildren(packageResult(ctx, data, q));
				out.textContent = '';
			} catch (err) {
				fail(out, 'The installability check could not run: ', err);
			}
		});
		ctx.root.replaceChildren(
			intro('Type a package name the way you would for Composer, then install it.'),
			form,
			out,
			result
		);
	}

	async function drawWpPackages(ctx) {
		const out = make('div', { role: 'status' });
		const slug = make('input', {
			type: 'text',
			name: 'slug',
			spellcheck: 'false',
			autocomplete: 'off'
		});
		const reply = await call(ctx, '/wp-packages');
		const run = (op, label, kind) =>
			button(ctx, label, kind, async () => {
				const name = slug.value.trim();
				if (!name) {
					out.textContent = 'Enter a package slug.';
					return;
				}
				if (op === 'delete' && !window.confirm('Delete ' + name + ' from this site?'))
					return;
				out.textContent = op + ' ' + name + '...';
				try {
					const res = await ask(ctx, '/wp-packages', qs({ op, slug: name }), {
						method: 'POST'
					});
					const line = res.ok
						? op + ' ' + name + ': done.'
						: 'Refused: ' + (res.data.error || res.data.reason || 'HTTP ' + res.status);
					report(out, line, res.data);
				} catch (err) {
					fail(out, 'Failed: ', err);
				}
			});
		const body = make(
			'div',
			{},
			field('Plugin or Theme Slug', slug),
			make(
				'div',
				{ class: 'actions' },
				run('install', 'Install', 'primary'),
				run('rollback', 'Roll Back', 'button'),
				run('delete', 'Delete', 'danger')
			)
		);
		const state = make('div');
		report(state, 'The packages this site holds are under Details.', reply);
		ctx.root.replaceChildren(
			intro('Install, roll back or delete a plugin or theme by its slug.'),
			body,
			out,
			state
		);
	}

	// #endregion

	// #region mail

	function mailLine(query, d) {
		if (!query) {
			return d.stage === 'ready'
				? 'Mail is ready. Send a test to be sure.'
				: 'Next step: ' + d.waitingOn + '.';
		}
		return 'Done.';
	}

	async function runMail(ctx, out, query, method) {
		out.textContent = 'Working...';
		try {
			const reply = await ask(ctx, '/setup/mail', query, { method });
			const d = reply.data;
			if (!reply.ok && !d.waitingOn) {
				report(out, 'Failed: ' + (d.error || d.reason || 'HTTP ' + reply.status), d);
				return;
			}
			report(out, mailLine(query, d), d);
		} catch (err) {
			fail(out, 'Failed: ', err);
		}
	}

	async function drawMail(ctx) {
		const outAccount = make('p', { role: 'status' });
		const cf = await call(ctx, '/setup/cf', qs({ action: 'status' }));

		let account;
		if (cf.connected) {
			account = make(
				'div',
				{},
				make('p', { text: cf.accountId ? 'Account ' + cf.accountId + '.' : 'Connected.' }),
				button(ctx, 'Disconnect This Account', 'danger', async () => {
					if (
						!window.confirm(
							'Disconnect Cloudflare? Mail stops until you connect again.'
						)
					)
						return;
					outAccount.textContent = 'Disconnecting...';
					try {
						const data = await call(ctx, '/setup/cf', qs({ action: 'disconnect' }));
						outAccount.textContent = data.revoked
							? 'Disconnected and revoked at Cloudflare.'
							: 'Disconnected here; Cloudflare did not confirm the revocation, so revoke it in your dashboard too.';
						setTimeout(() => draw(ctx.root), 1200);
					} catch (err) {
						fail(outAccount, 'Could not disconnect: ', err);
					}
				})
			);
		} else {
			const clientId = make('input', {
				type: 'text',
				name: 'client_id',
				autocomplete: 'off',
				spellcheck: 'false'
			});
			const form = make(
				'form',
				{},
				field('Client ID', clientId),
				submit(ctx, 'Connect With Cloudflare')
			);
			form.addEventListener('submit', async (e) => {
				e.preventDefault();
				const id = clientId.value.trim();
				if (!id) {
					outAccount.textContent = 'Enter the client ID from your OAuth client.';
					return;
				}
				outAccount.textContent = 'Starting...';
				try {
					const data = await call(
						ctx,
						'/setup/cf',
						qs({ action: 'connect', client_id: id })
					);
					if (!String(data.authorizeUrl || '').startsWith('https://')) {
						throw new Error('Cloudflare did not return an https address.');
					}
					window.location.href = data.authorizeUrl;
				} catch (err) {
					fail(outAccount, 'Could not start: ', err);
				}
			});
			account = form;
		}

		const outSetup = make('div', { role: 'status' });
		const outTest = make('p', { role: 'status' });
		const to = make('input', {
			type: 'email',
			name: 'to',
			placeholder: 'A verified destination address',
			spellcheck: 'false',
			autocomplete: 'off'
		});
		const testForm = make(
			'form',
			{},
			field('Send a Test To', to),
			submit(ctx, 'Send a Test Message')
		);
		testForm.addEventListener('submit', async (e) => {
			e.preventDefault();
			const address = to.value.trim();
			if (!address) {
				outTest.textContent = 'Enter an address to send the test to.';
				return;
			}
			outTest.textContent = 'Sending...';
			try {
				const reply = await ask(ctx, '/setup/mail', qs({ action: 'test', to: address }), {
					method: 'POST'
				});
				const t = reply.data.test || reply.data;
				outTest.textContent = t.ok
					? 'Sent through ' +
						(t.transport || 'the configured transport') +
						' as ' +
						(t.from || '?') +
						'. Check the inbox.'
					: 'Refused' +
						(t.transport ? ' by ' + t.transport : '') +
						': ' +
						(t.error || 'no reason given');
			} catch (err) {
				fail(outTest, 'Failed: ', err);
			}
		});

		ctx.root.replaceChildren(
			intro('Your site sends mail through your own Cloudflare account.'),
			make(
				'section',
				{ class: 'card' },
				make('h2', { text: 'Cloudflare Account' }),
				account,
				outAccount
			),
			make(
				'section',
				{ class: 'card' },
				make('h2', { text: 'Mail Setup' }),
				make(
					'div',
					{ class: 'actions' },
					button(ctx, 'Check Mail Setup', 'button', () =>
						runMail(ctx, outSetup, undefined, 'GET')
					),
					button(ctx, 'Apply Mail DNS', 'button', () =>
						runMail(ctx, outSetup, 'action=apply', 'GET')
					)
				),
				outSetup
			),
			make(
				'section',
				{ class: 'card' },
				make('h2', { text: 'Send a Test' }),
				testForm,
				outTest
			)
		);
	}

	// #endregion

	// #region sign-in

	function startUrl(redirect) {
		try {
			return new URL('/oidc', redirect).toString();
		} catch (e) {
			return '/oidc';
		}
	}

	function discoveryNode(dd) {
		if (!dd) return make('div');
		if (!dd.ok) {
			return make('p', { text: 'Discovery failed: ' + (dd.error || 'no reason given') });
		}
		return make(
			'div',
			{},
			make('p', { text: 'Discovery found the provider.' }),
			fact('Authorization', dd.authorization),
			fact('Token', dd.token),
			fact('JWKS', dd.jwks)
		);
	}

	async function drawSignin(ctx) {
		const reply = await ask(ctx, '/setup/oidc', qs({ action: 'status' }));
		const row = reply.data;
		const configured = Boolean(row.issuer && row.clientId);
		const out = make('p', { role: 'status' });
		const discovery = make('div');

		const issuer = make('input', {
			type: 'text',
			name: 'issuer',
			placeholder: 'https://accounts.example.com',
			value: row.issuer || '',
			spellcheck: 'false'
		});
		const clientId = make('input', {
			type: 'text',
			name: 'clientId',
			value: row.clientId || '',
			spellcheck: 'false'
		});
		const form = make(
			'form',
			{},
			field('Issuer', issuer),
			field('Client ID', clientId),
			submit(ctx, 'Save')
		);
		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			out.textContent = 'Saving...';
			try {
				const saved = await ask(ctx, '/setup/oidc', 'action=save', {
					method: 'POST',
					headers: { 'content-type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams(new FormData(form)).toString()
				});
				if (!saved.ok) throw new Error(saved.data.error || 'HTTP ' + saved.status);
				out.textContent = 'Saved.';
				discovery.replaceChildren(discoveryNode(saved.data.discovery));
				clear.disabled = false;
			} catch (err) {
				fail(out, 'Refused: ', err);
			}
		});

		const clear = button(ctx, 'Clear', 'danger', async () => {
			if (!window.confirm('Clear the issuer and client id? Single sign-on stops working.'))
				return;
			out.textContent = 'Clearing...';
			try {
				const cleared = await ask(ctx, '/setup/oidc', 'action=clear');
				if (!cleared.ok) throw new Error(cleared.data.error || 'HTTP ' + cleared.status);
				draw(ctx.root);
			} catch (err) {
				fail(out, 'Refused: ', err);
			}
		});
		clear.disabled = !configured;
		form.append(clear);

		ctx.root.replaceChildren(
			intro('Let people sign in with your OpenID Connect provider.'),
			make(
				'section',
				{ class: 'card' },
				make('h2', { text: configured ? 'Configured' : 'Not Configured' }),
				fact('Issuer', row.issuer || 'not set'),
				fact('Client ID', row.clientId || 'not set'),
				fact('Client Secret', row.secretPresent ? 'set' : 'not set'),
				fact('Redirect URI', row.redirectUri || 'not known'),
				configured
					? make(
							'p',
							{},
							make('span', { class: 'dim', text: 'Start URL ' }),
							make('code', { text: startUrl(row.redirectUri) }),
							' ',
							make('a', { href: '/oidc', text: 'Try It' })
						)
					: null,
				row.error ? make('p', { role: 'alert', text: row.error }) : null
			),
			make(
				'section',
				{ class: 'card' },
				make('h2', { text: 'Configure' }),
				form,
				out,
				discovery
			)
		);
	}

	// #endregion

	// #region operations

	// the terminal's form has already parsed the line; `en` installs a module, which has its own steps
	async function drawOps(ctx) {
		const op = ctx.root.dataset.cfwOp;
		const args = JSON.parse(ctx.root.dataset.cfwArgs || '[]');
		const out = make('div', { role: 'status' });
		ctx.root.replaceChildren(
			button(ctx, 'Run ' + op, 'primary', async () => {
				out.textContent = 'Running ' + op + '...';
				if (op === 'en' && args[0]) return enableModule(ctx, args[0], out);
				try {
					const query = qs([['op', op], ...args.map((a) => ['arg', a])]);
					const reply = await ask(ctx, '/ops', query);
					report(
						out,
						reply.ok
							? op + ' ran.'
							: op + ' did not run: ' + (reply.data.error || 'HTTP ' + reply.status),
						reply.data
					);
				} catch (err) {
					fail(out, 'Failed: ', err);
				}
			}),
			out
		);
	}

	// #endregion

	const VIEWS = {
		code: drawCode,
		packages: drawPackages,
		mail: drawMail,
		signin: drawSignin,
		ops: drawOps
	};

	function draw(root) {
		const ctx = context(root);
		const view = VIEWS[ctx.view];
		if (!view) return;
		root.replaceChildren(make('p', { role: 'status', text: 'Loading...' }));
		view(ctx).catch((err) => {
			if (err instanceof SignedOut) return;
			root.replaceChildren(
				make('p', { role: 'alert', text: 'Could not load this screen: ' + err.message })
			);
		});
	}

	function drawAll() {
		document.querySelectorAll('[data-cfw-panel]').forEach(draw);
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', drawAll);
	else drawAll();
})();
