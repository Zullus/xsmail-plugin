/* global wp */
(function () {
	'use strict';

	const { __ } = wp.i18n;

	// Abas. A aba aberta volta a ser mostrada depois de salvar.
	const tabs = [...document.querySelectorAll('.xs-mail-tabs .nav-tab')];
	const panels = [...document.querySelectorAll('.xs-mail-panel')];
	const STORAGE_KEY = 'xs-mail-tab';
	// Abas fora do formulário de opções: o "Salvar alterações" não se aplica.
	const NO_SUBMIT = ['teste', 'dominio', 'ferramentas'];

	function show(name) {
		if (!panels.some((p) => p.dataset.panel === name)) {
			name = 'geral';
		}
		panels.forEach((p) => {
			p.hidden = p.dataset.panel !== name;
		});
		const submit = document.querySelector('.xs-mail-main-submit');
		if (submit) {
			submit.hidden = NO_SUBMIT.includes(name);
		}
		tabs.forEach((t) => {
			const active = t.dataset.tab === name;
			t.classList.toggle('nav-tab-active', active);
			t.setAttribute('aria-current', active ? 'page' : 'false');
		});
		try {
			sessionStorage.setItem(STORAGE_KEY, name);
		} catch (e) {
			// Armazenamento indisponível: só não lembra a aba.
		}
	}

	if (tabs.length) {
		tabs.forEach((tab) => {
			tab.addEventListener('click', (event) => {
				event.preventDefault();
				show(tab.dataset.tab);
				history.replaceState(null, '', '#' + tab.dataset.tab);
			});
		});

		const goImport = document.querySelector('.xs-mail-go-import');
		if (goImport) {
			goImport.addEventListener('click', (event) => {
				event.preventDefault();
				show('ferramentas');
				history.replaceState(null, '', '#ferramentas');
			});
		}

		let initial = decodeURIComponent(location.hash.slice(1));
		if (!initial) {
			try {
				initial = sessionStorage.getItem(STORAGE_KEY);
			} catch (e) {
				initial = null;
			}
		}
		show(initial || 'geral');
	}

	// Cada conta SMTP (principal e backup) tem a própria tabela de campos.
	document.querySelectorAll('.xs-mail-connection').forEach((table) => {
		const c = table.dataset.connection;
		const field = (key) => document.getElementById('xs-mail-' + c + '_' + key);
		const radios = [...table.querySelectorAll('.xs-mail-encryption input[type=radio]')];
		const port = field('port');
		const autotls = table.querySelector('.xs-mail-autotls');
		const defaultPorts = radios.map((r) => r.dataset.port);

		// Criptografia: troca a porta padrão junto (se a porta atual for uma das padrão) e
		// mostra "TLS automático" só quando faz sentido (sem criptografia).
		function syncEncryption(changed) {
			const checked = radios.find((r) => r.checked);
			if (!checked) {
				return;
			}
			if (autotls) {
				autotls.hidden = checked.value !== 'none';
			}
			if (changed && port && !port.disabled && (port.value === '' || defaultPorts.includes(port.value))) {
				port.value = checked.dataset.port;
			}
		}
		radios.forEach((r) => r.addEventListener('change', () => syncEncryption(true)));
		syncEncryption(false);

		// Provedor: mostra só as linhas que valem para ele (data-for = fichas separadas por espaço).
		const API = ['ses', 'sendgrid', 'mailgun', 'brevo', 'postmark', 'resend'];
		const OAUTH = ['gmail', 'outlook'];
		const providerRadios = [...table.querySelectorAll('.xs-mail-providers input[type=radio]')];
		const modeRadios = [...table.querySelectorAll('.xs-mail-mode input[type=radio]')];
		const zohoRegion = field('region_zoho');
		const zohoModes = [...table.querySelectorAll('.xs-mail-zoho-mode input[type=radio]')];
		const auth = field('auth');
		const checkedValue = (list, fallback) => (list.find((r) => r.checked) || { value: fallback }).value;
		const mailer = () => checkedValue(providerRadios, 'smtp');
		const mode = () => checkedValue(modeRadios, 'oauth');

		function tokens() {
			const m = mailer();
			const list = [m];
			if (OAUTH.includes(m)) {
				list.push(m + ':' + mode());
			}
			if (API.includes(m)) {
				list.push('api');
			}
			return list;
		}

		function syncProvider() {
			const current = tokens();
			table.querySelectorAll('[data-for]').forEach((node) => {
				node.hidden = !node.dataset.for.split(' ').some((t) => current.includes(t));
			});
			// Usuário e senha do "Outro SMTP" só com autenticação ligada.
			if (mailer() === 'smtp' && auth && !auth.checked) {
				table.querySelectorAll('.xs-mail-auth-row').forEach((row) => {
					row.hidden = true;
				});
			}
			table.querySelectorAll('.xs-mail-provider').forEach((label) => {
				label.classList.toggle('is-selected', label.querySelector('input').checked);
			});
			syncZoho();
		}

		function syncZoho() {
			const host = table.querySelector('.xs-mail-zoho-host');
			if (!host || !zohoRegion) {
				return;
			}
			const region = zohoRegion.value || 'com';
			const domain = region === 'ca' ? 'zohocloud.ca' : 'zoho.' + region;
			host.textContent = (checkedValue(zohoModes, 'pro') === 'personal' ? 'smtp.' : 'smtppro.') + domain;
		}

		[...providerRadios, ...modeRadios, ...zohoModes].forEach((r) => r.addEventListener('change', syncProvider));
		if (zohoRegion) {
			zohoRegion.addEventListener('change', syncZoho);
		}
		if (auth) {
			auth.addEventListener('change', syncProvider);
		}
		syncProvider();

		// E-mail no Client ID: engano comum de quem tem uma senha de app.
		const clientId = field('client_id');
		const clientIdWarning = table.querySelector('.xs-mail-client-id-email');
		if (clientId && clientIdWarning) {
			const syncClientId = () => {
				clientIdWarning.hidden = !clientId.value.includes('@');
			};
			clientId.addEventListener('input', syncClientId);
			syncClientId();

			clientIdWarning.querySelector('.xs-mail-use-app-password').addEventListener('click', () => {
				const radio = modeRadios.find((r) => r.value === 'smtp');
				if (!radio || radio.disabled) {
					return;
				}
				radio.checked = true;
				if (!field('user').disabled) {
					field('user').value = clientId.value.trim();
				}
				clientId.value = '';
				syncClientId();
				syncProvider();
				field('pass').focus();
			});
		}

		// "Preencher com…": host, porta e criptografia de um provedor conhecido.
		const shortcut = table.querySelector('.xs-mail-shortcut');
		if (shortcut) {
			shortcut.addEventListener('change', () => {
				const option = shortcut.selectedOptions[0];
				if (!option || !option.value) {
					return;
				}
				field('host').value = option.dataset.host;
				const radio = radios.find((r) => r.value === option.dataset.encryption);
				if (radio) {
					radio.checked = true;
				}
				syncEncryption(false);
				port.value = option.dataset.port;
				if (auth) {
					auth.checked = true;
				}
				syncProvider();
				shortcut.value = '';
				field('user').focus();
			});
		}

		// Diferença entre o formulário e o que veio do servidor: 'pass', 'other' ou ''.
		function unsaved() {
			const changed = [...table.querySelectorAll('input[name], select[name], textarea[name]')].filter((node) => {
				if (node.disabled) {
					return false;
				}
				if (node.type === 'checkbox' || node.type === 'radio') {
					return node.checked !== node.defaultChecked;
				}
				if (node.tagName === 'SELECT') {
					const saved = [...node.options].find((o) => o.defaultSelected) || node.options[0];
					return Boolean(saved) && node.value !== saved.value;
				}
				return node.value !== node.defaultValue;
			});
			if (!changed.length) {
				return '';
			}
			return changed.includes(field('pass')) ? 'pass' : 'other';
		}

		// Testar conexão: usa os valores do formulário, salvos ou não.
		const button = table.querySelector('.xs-mail-connection-test');
		if (button) {
			button.addEventListener('click', () => {
				const checked = radios.find((r) => r.checked);
				const m = mailer();
				const value = (key) => (field(key) ? field(key).value : '');
				run(button, button.parentElement.querySelector('.spinner'), table.querySelector('.xs-mail-test-result'), {
					path: '/xs-mail/v1/connection',
					method: 'POST',
					data: {
						connection: c === 'backup' ? 'backup' : 'primary',
						mailer: m,
						mode: m === 'zoho' ? checkedValue(zohoModes, 'pro') : mode(),
						region: value('region_' + m),
						api_id: value('api_id'),
						api_key: value('api_key'),
						domain: value('domain'),
						host: value('host'),
						port: parseInt(port.value, 10) || 0,
						encryption: checked ? checked.value : 'tls',
						autotls: field('autotls').checked,
						auth: auth.checked,
						user: value('user'),
						pass: value('pass'),
					},
				}, unsaved());
			});
		}
	});

	// Botão Copiar (URI de redirecionamento do OAuth).
	document.querySelectorAll('.xs-mail-copy').forEach((button) => {
		button.addEventListener('click', async () => {
			const input = button.parentElement.querySelector('.xs-mail-copy-source');
			try {
				await navigator.clipboard.writeText(input.value);
			} catch (e) {
				input.select();
				document.execCommand('copy');
			}
			const original = button.lastChild.textContent;
			button.lastChild.textContent = __('Copiado!', 'xs-mail');
			setTimeout(() => {
				button.lastChild.textContent = original;
			}, 1500);
		});
	});

	// Resultado dos testes (envio e conexão), com botão Limpar.
	function render(box, res, unsaved) {
		const notice = box.querySelector('.xs-mail-test-notice');
		const errorBox = box.querySelector('.xs-mail-test-error');
		const hintsBox = box.querySelector('.xs-mail-test-hints');
		const debug = box.querySelector('.xs-mail-test-debug');

		box.hidden = false;
		notice.classList.remove('notice-success', 'notice-error');
		notice.classList.add(res.ok ? 'notice-success' : 'notice-error');
		box.querySelector('.xs-mail-test-message').textContent = res.message || '';

		// O teste usa os valores da tela: avisa que funcionar aqui não é o mesmo que estar salvo.
		const warning = box.querySelector('.xs-mail-test-unsaved');
		if (warning) {
			warning.hidden = !res.ok || !unsaved;
			warning.querySelector('.xs-mail-test-unsaved-text').textContent =
				unsaved === 'pass'
					? __('Atenção: a senha ainda não foi salva. O site só vai usá-la depois que você salvar.', 'xs-mail')
					: __('Atenção: as alterações desta conta ainda não foram salvas. O site só vai usá-las depois que você salvar.', 'xs-mail');
		}

		errorBox.hidden = !res.error;
		box.querySelector('.xs-mail-test-error-text').textContent = res.error || '';

		hintsBox.querySelector('ul').replaceChildren(
			...(res.hints || []).map((hint) => {
				const li = document.createElement('li');
				li.textContent = hint;
				return li;
			})
		);
		hintsBox.hidden = !(res.hints && res.hints.length);

		debug.hidden = !res.debug;
		debug.querySelector('pre').textContent = res.debug || '';
		debug.open = !res.ok;
	}

	function clear(box) {
		box.hidden = true;
		const warning = box.querySelector('.xs-mail-test-unsaved');
		if (warning) {
			warning.hidden = true;
		}
		box.querySelector('.xs-mail-test-message').textContent = '';
		box.querySelector('.xs-mail-test-error-text').textContent = '';
		box.querySelector('.xs-mail-test-hints ul').replaceChildren();
		box.querySelector('.xs-mail-test-debug pre').textContent = '';
	}

	document.querySelectorAll('.xs-mail-test-save').forEach((button) => {
		button.addEventListener('click', () => document.querySelector('.xs-mail-main-submit [type=submit]').click());
	});

	document.querySelectorAll('.xs-mail-test-clear').forEach((button) => {
		button.addEventListener('click', () => clear(button.closest('.xs-mail-test-result')));
	});

	async function run(button, spinner, box, request, unsaved = '') {
		button.disabled = true;
		spinner.classList.add('is-active');
		clear(box);
		try {
			render(box, await wp.apiFetch(request), unsaved);
		} catch (error) {
			render(box, { ok: false, message: error.message || __('Falha na requisição.', 'xs-mail') });
		} finally {
			button.disabled = false;
			spinner.classList.remove('is-active');
		}
	}

	// E-mail de teste (aba Teste).
	const sendButton = document.getElementById('xs-mail-test-send');
	if (sendButton) {
		const to = document.getElementById('xs-mail-test-to');
		const html = document.getElementById('xs-mail-test-html');
		sendButton.addEventListener('click', () => {
			if (!to.reportValidity()) {
				return;
			}
			run(sendButton, document.getElementById('xs-mail-test-spinner'), document.querySelector('[data-result=email]'), {
				path: '/xs-mail/v1/test',
				method: 'POST',
				data: {
					to: to.value,
					html: html.checked,
					connection: (document.querySelector('input[name="xs-mail-test-connection"]:checked') || { value: '' }).value,
				},
			});
		});
	}

	// Verificação de SPF, DKIM e DMARC (aba Domínio).
	const dnsButton = document.getElementById('xs-mail-dns-check');
	if (dnsButton) {
		const selector = document.getElementById('xs-mail-dkim-selector');
		const spinner = document.getElementById('xs-mail-dns-spinner');
		const result = document.getElementById('xs-mail-dns-result');
		const clearButton = document.getElementById('xs-mail-dns-clear');
		const SELECTOR_KEY = 'xs-mail-dkim-selector';
		const ICONS = { ok: 'yes-alt', warning: 'warning', error: 'dismiss' };
		const LABELS = { ok: __('OK', 'xs-mail'), warning: __('Atenção', 'xs-mail'), error: __('Problema', 'xs-mail') };

		try {
			selector.value = localStorage.getItem(SELECTOR_KEY) || '';
		} catch (e) {
			// sem armazenamento local
		}

		const el = (tag, className, text) => {
			const node = document.createElement(tag);
			if (className) {
				node.className = className;
			}
			if (text !== undefined) {
				node.textContent = text;
			}
			return node;
		};
		const icon = (name) => {
			const span = el('span', 'dashicons dashicons-' + name);
			span.setAttribute('aria-hidden', 'true');
			return span;
		};

		function card(name, item) {
			const box = el('div', 'xs-mail-dns-card is-' + item.status);
			const head = el('h4');
			head.append(icon(ICONS[item.status] || 'info'), name + ' — ', el('span', 'xs-mail-dns-title', item.title));
			const badge = el('span', 'xs-mail-dns-badge', LABELS[item.status] || item.status);
			head.append(badge);
			box.append(head);
			if (item.record) {
				box.append(el('pre', 'xs-mail-dns-record', item.record));
			}
			if (item.details && item.details.length) {
				const ul = el('ul', 'xs-mail-dns-details');
				item.details.forEach((d) => ul.append(el('li', '', d)));
				box.append(ul);
			}
			if (item.fix && item.fix.length) {
				box.append(el('p', 'xs-mail-dns-fix-title', __('Como corrigir:', 'xs-mail')));
				const ul = el('ul', 'xs-mail-dns-fix');
				item.fix.forEach((f) => ul.append(el('li', '', f)));
				box.append(ul);
			}
			return box;
		}

		function renderDns(accounts) {
			result.replaceChildren();
			accounts.forEach((acc) => {
				const section = el('div', 'xs-mail-dns-account');
				section.append(el('h3', '', acc.account + ': ' + acc.domain));
				const meta = el('p', 'description');
				meta.textContent =
					__('Remetente:', 'xs-mail') + ' ' + acc.email + ' · ' +
					__('Servidor SMTP:', 'xs-mail') + ' ' + (acc.host || __('nenhum (mail() do PHP)', 'xs-mail'));
				section.append(meta);
				section.append(card('SPF', acc.spf), card('DKIM', acc.dkim), card('DMARC', acc.dmarc));
				result.append(section);
			});
			clearButton.hidden = false;
		}

		clearButton.addEventListener('click', () => {
			result.replaceChildren();
			clearButton.hidden = true;
		});

		dnsButton.addEventListener('click', async () => {
			const sel = selector.value.trim();
			try {
				localStorage.setItem(SELECTOR_KEY, sel);
			} catch (e) {
				// sem armazenamento local
			}
			dnsButton.disabled = true;
			spinner.classList.add('is-active');
			try {
				renderDns(await wp.apiFetch({ path: '/xs-mail/v1/dns?selector=' + encodeURIComponent(sel) }));
			} catch (error) {
				result.replaceChildren(el('div', 'notice notice-error inline', error.message || __('Falha na requisição.', 'xs-mail')));
				clearButton.hidden = false;
			} finally {
				dnsButton.disabled = false;
				spinner.classList.remove('is-active');
			}
		});
	}

	// Alerta de teste (aba Geral).
	const alertButton = document.getElementById('xs-mail-alert-test');
	if (alertButton) {
		const spinner = document.getElementById('xs-mail-alert-spinner');
		const out = document.getElementById('xs-mail-alert-result');
		alertButton.addEventListener('click', async () => {
			alertButton.disabled = true;
			spinner.classList.add('is-active');
			out.className = 'xs-mail-inline-result';
			out.textContent = '';
			try {
				const res = await wp.apiFetch({ path: '/xs-mail/v1/alert-test', method: 'POST' });
				out.textContent = res.message;
				out.classList.add(res.ok ? 'is-ok' : 'is-error');
			} catch (error) {
				out.textContent = error.message || __('Falha na requisição.', 'xs-mail');
				out.classList.add('is-error');
			} finally {
				alertButton.disabled = false;
				spinner.classList.remove('is-active');
			}
		});
	}
})();
