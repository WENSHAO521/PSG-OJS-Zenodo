/**
 * @file plugins/generic/psgZenodo/js/common.js
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief What the plugin's scripts share: texts, calls to the API, and the badges for states.
 */
(function () {
	const {texts, api} = window.psgZenodo;

	/** A text in the language of the page. The texts come from the locale files. */
	function t(key, params = {}) {
		let text = texts[key] ?? `##${key}##`;
		Object.entries(params).forEach(([name, value]) => {
			text = text.replaceAll(`{$${name}}`, value ?? '');
		});
		return text;
	}

	function url(path, query = {}) {
		const address = new URL(`${api}/${path}`, window.location.href);
		Object.entries(query).forEach(([name, value]) => {
			if (value !== '' && value !== null && value !== undefined) {
				address.searchParams.set(name, value);
			}
		});
		return address.toString();
	}

	/** Call the API. On a refusal the reason is shown, and null comes back. */
	async function call(method, path, {query, body} = {}) {
		let message = t('ui.noAnswer');
		try {
			const response = await fetch(url(path, query), {
				method,
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					...(method === 'GET'
						? {}
						: {
								'Content-Type': 'application/json',
								'X-Csrf-Token': window.pkp.currentUser?.csrfToken ?? '',
							}),
				},
				body: method === 'GET' ? undefined : JSON.stringify(body ?? {}),
			});
			const data = await response.json();
			if (response.ok) {
				return data;
			}
			message = data.error || data.errorMessage || message;
		} catch (error) {
			window.console.error(error);
		}
		notify(message, 'warning');
		return null;
	}

	function notify(message, level = 'success') {
		window.pkp.eventBus.$emit('notify', message, level);
	}

	function date(value) {
		return value ? new Date(value).toLocaleString(document.documentElement.lang || undefined) : '';
	}

	function size(bytes) {
		const units = ['B', 'KB', 'MB', 'GB'];
		let index = 0;
		while (bytes >= 1000 && index < units.length - 1) {
			bytes /= 1000;
			index++;
		}
		return `${bytes.toFixed(index ? 1 : 0)} ${units[index]}`;
	}

	const GOOD = [
		'published', 'verified', 'registered', 'resolving', 'accepted', 'succeeded', 'success', 'ok', 'found', 'confirmed', 'current',
	];
	const BAD = [
		'failed', 'dead', 'mismatch', 'blocked', 'unresolved', 'declined', 'missing', 'deleted', 'invalid', 'failure', 'refused', 'error',
		'retracted', 'withdrawn', 'other', 'not_found',
	];
	const ATTENTION = [
		'manual_review_required', 'synchronization_required', 'retry_scheduled', 'changed', 'expired', 'limited', 'unreachable', 'warning',
		'corrected', 'expression_of_concern', 'unknown', 'untested', 'unpublished',
	];

	/** A state in words, with a color as a hint only */
	const PsgState = {
		props: {group: {type: String, required: true}, value: {type: String, default: ''}},
		computed: {
			text() {
				return this.value ? t(`${this.group}.${this.value}`) : '';
			},
			tone() {
				if (GOOD.includes(this.value)) {
					return 'psgZenodo__state--good';
				}
				if (BAD.includes(this.value)) {
					return 'psgZenodo__state--bad';
				}
				return ATTENTION.includes(this.value) ? 'psgZenodo__state--attention' : '';
			},
		},
		template: '<span v-if="value" class="psgZenodo__state" :class="tone">{{ text }}</span>',
	};

	/** A DOI with a button that copies it. A reserved DOI is not a link: it leads nowhere yet. */
	const PsgDoi = {
		props: {doi: {type: String, default: ''}, isRegistered: Boolean, isTest: Boolean},
		data: () => ({copied: false}),
		methods: {
			t,
			async copy() {
				const address = `https://doi.org/${this.doi}`;
				if (navigator.clipboard) {
					await navigator.clipboard.writeText(address);
				} else {
					const input = document.createElement('input');
					input.value = address;
					document.body.appendChild(input);
					input.select();
					document.execCommand('copy');
					input.remove();
				}
				this.copied = true;
				window.setTimeout(() => (this.copied = false), 2000);
			},
		},
		template: `
			<span v-if="doi" class="psgZenodo__doi">
				<a v-if="isRegistered && !isTest" :href="'https://doi.org/' + doi" target="_blank" rel="noopener">{{ doi }}</a>
				<span v-else>{{ doi }}</span>
				<button type="button" class="psgZenodo__copy" @click="copy">{{ copied ? t('ui.copied') : t('ui.copy') }}</button>
				<span class="-screenReader" role="status">{{ copied ? t('ui.copied') : '' }}</span>
			</span>`,
	};

	/** The way of a DOI, from its reservation to a reader who follows it */
	const PsgTrack = {
		props: {record: {type: Object, required: true}},
		computed: {
			steps() {
				const {doiStatus, ojsStatus, recordStatus} = this.record;
				const isRegistered = ['registered', 'resolving', 'unresolved'].includes(doiStatus);
				return [
					['reserved', isRegistered || ['reserved', 'assigned'].includes(doiStatus)],
					['assigned', isRegistered || doiStatus === 'assigned'],
					['ojsPublished', ojsStatus === 'published'],
					['recordPublished', recordStatus === 'published'],
					['registered', isRegistered],
					['resolves', doiStatus === 'resolving'],
				].map(([name, isDone]) => ({name, isDone}));
			},
			next() {
				return this.steps.find((step) => !step.isDone);
			},
		},
		methods: {t},
		template: `
			<ol v-if="record.purpose === 'primary' && record.status !== 'cancelled'" class="psgZenodo__track">
				<li v-for="step in steps" :key="step.name" :class="{'psgZenodo__track--done': step.isDone, 'psgZenodo__track--next': step === next}">
					{{ t('ui.step.' + step.name) }}
					<span class="-screenReader">{{ step.isDone ? t('ui.done') : t('ui.notDone') }}</span>
				</li>
			</ol>`,
	};

	/** Ask before something that can not be undone. Resolves to whether the person agreed. */
	function confirmAction(title, message, label) {
		return new Promise((resolve) => {
			const {useModal} = window.pkp.modules.useModal;
			useModal().openDialog({
				name: 'psgZenodoConfirm',
				title,
				message: message
					.split('\n')
					.map((line) => {
						const paragraph = document.createElement('p');
						paragraph.textContent = line;
						return paragraph.outerHTML;
					})
					.join(''),
				actions: [
					{
						label,
						isWarnable: true,
						callback: (close) => {
							// First: closing the dialog calls its close() below, which answers no
							resolve(true);
							close();
						},
					},
					{
						label: t('ui.cancel'),
						callback: (close) => {
							close();
						},
					},
				],
				close: () => resolve(false),
			});
		});
	}

	/** The questions for actions on a record that are final */
	async function confirmRecordAction(action, record) {
		if (!['publish', 'cancel'].includes(action)) {
			return {};
		}
		const isTest = record?.environment === 'sandbox';
		const message = t(`ui.confirm.${action}${isTest ? 'Test' : ''}`, {doi: record?.doi || ''});
		return (await confirmAction(t(`action.${action}`), message, t(`action.${action}`))) ? {confirm: true} : null;
	}

	window.pkp.registry.registerComponent('PsgState', PsgState);
	window.pkp.registry.registerComponent('PsgDoi', PsgDoi);
	window.pkp.registry.registerComponent('PsgTrack', PsgTrack);
	Object.assign(window.psgZenodo, {t, url, call, notify, date, size, confirmAction, confirmRecordAction});
})();
