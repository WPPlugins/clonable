// Loads Crisp only after a click; otherwise the link opens the direct chat in a new tab.
(function () {
	'use strict';

	var config = window.clonableSupportChat;
	if (!config || !config.websiteId) {
		return;
	}

	var START_TIMEOUT_MS = 15000;
	var CRISP_SCRIPT_URL = 'https://client.crisp.chat/l.js';
	var WORKFLOW_STORAGE_KEY = 'clonableSupportChatWorkflowSession';

	var state = 'idle'; // idle | loading | ready | failed
	var timer = null;
	var workflowStarted = false;

	function sessionData() {
		return [
			['plugin_version', config.pluginVersion],
			['wp_version', config.wpVersion],
			['php_version', config.phpVersion],
			['site', config.site],
			['clonable_site_id', config.clonableSiteId],
			['wp_user_email', config.wpUserEmail],
			['wp_user_name', config.wpUserName]
		].filter(function (pair) {
			return typeof pair[1] === 'string' && pair[1] !== '';
		});
	}

	// Last Crisp session Hugo was started for: once per conversation, not per page load.
	function workflowSession(sessionId) {
		try {
			if (sessionId === undefined) {
				return window.localStorage.getItem(WORKFLOW_STORAGE_KEY);
			}
			window.localStorage.setItem(WORKFLOW_STORAGE_KEY, sessionId);
		} catch (error) {
			// Storage blocked: fall back to the session:ongoing check.
		}
		return null;
	}

	// Start Hugo workflow after Crisp loaded. Already started for this session, or conversation
	// has messages: skip, no Hugo restart mid-chat (every Clonable admin page is a new page load).
	function startWorkflow(sessionId) {
		var crisp = window.$crisp;
		if (typeof config.workflowId !== 'string' || config.workflowId === '' || workflowStarted || !crisp || typeof crisp.push !== 'function') {
			return;
		}
		workflowStarted = true;

		var session = typeof sessionId === 'string' ? sessionId : '';
		if (session === '') {
			try {
				session = crisp.get('session:identifier') || '';
			} catch (error) {
				session = '';
			}
		}
		// No session id: cannot tell new from ongoing, skip rather than restart Hugo.
		if (typeof session !== 'string' || session === '' || workflowSession() === session) {
			return;
		}
		try {
			if (crisp.is('session:ongoing')) {
				return;
			}
		} catch (error) {
			// is() not ready: treat as new conversation.
		}
		// Crisp wants scenario_ prefix on id; config may give bare workflow id.
		var scenarioId = config.workflowId.startsWith('scenario_')
			? config.workflowId
			: 'scenario_' + config.workflowId;
		crisp.push(['do', 'bot:scenario:run', [scenarioId]]);
		workflowSession(session);
	}

	function showError(container, kind) {
		var status = container ? container.querySelector('[data-clonable-support-chat-status]') : null;
		if (!status) {
			return;
		}
		var notice = status.querySelector('.notice');
		var text = status.querySelector('.notice p');
		if (!notice || !text) {
			return;
		}
		text.textContent = status.getAttribute('data-error-' + kind) || '';
		notice.hidden = false;
	}

	function fail(button, container, kind) {
		state = 'failed';
		window.clearTimeout(timer);
		button.removeAttribute('aria-busy');
		showError(container, kind);
	}

	function load(button) {
		var container = button.closest('.clonable-support-chat');
		var crisp = [];
		var data = sessionData();

		state = 'loading';
		button.setAttribute('aria-busy', 'true');

		window.$crisp = crisp;
		window.CRISP_WEBSITE_ID = config.websiteId;
		// Read by the loader only: set before the script tag.
		if (config.locale) {
			window.CRISP_RUNTIME_CONFIG = { locale: config.locale };
		}

		if (data.length) {
			crisp.push(['set', 'session:data', [data]]);
		}
		if (config.email) {
			crisp.push(['set', 'user:email', [config.email]]);
		}
		if (config.nickname) {
			crisp.push(['set', 'user:nickname', [config.nickname]]);
		}
		// Crisp launcher takes over, also after a timeout: hide our button.
		crisp.push(['on', 'session:loaded', function (sessionId) {
			state = 'ready';
			window.clearTimeout(timer);
			button.removeAttribute('aria-busy');
			if (container) {
				container.hidden = true;
			}
			startWorkflow(sessionId);
		}]);
		crisp.push(['do', 'chat:open']);

		var script = document.createElement('script');
		script.src = CRISP_SCRIPT_URL;
		script.async = true;
		script.onload = function () {
			if (state === 'loading') {
				state = 'ready';
			}
		};
		script.onerror = function () {
			fail(button, container, 'load');
		};
		document.head.appendChild(script);

		timer = window.setTimeout(function () {
			fail(button, container, 'timeout');
		}, START_TIMEOUT_MS);
	}

	document.addEventListener('click', function (event) {
		var target = event.target;
		var button = target instanceof Element ? target.closest('[data-clonable-support-chat]') : null;
		if (!button || event.defaultPrevented) {
			return;
		}
		// Modifier or middle click: let the link open a new tab.
		if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
			return;
		}

		if (state === 'failed') {
			return;
		}

		if (state === 'idle') {
			// Crisp from another plugin: let the link open a new tab.
			if (window.$crisp || window.CRISP_WEBSITE_ID) {
				return;
			}
			event.preventDefault();
			load(button);
			return;
		}

		event.preventDefault();
		window.$crisp.push(['do', 'chat:open']);
	});
})();
