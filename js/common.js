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

	//
	// What a record shows, before it does
	//

	/** The lines of a field. Lists can have a hundred. */
	const Lines = {
		props: {lines: {type: Array, required: true}},
		data: () => ({limit: 6}),
		methods: {t},
		template: `
			<span v-if="!lines.length" class="psgZenodo__muted">{{ t('ui.nothing') }}</span>
			<div v-for="line in lines.slice(0, limit)" :key="line">{{ line }}</div>
			<button v-if="lines.length > limit" type="button" class="psgZenodo__link" @click="limit = lines.length">{{ t('ui.showMore', {count: lines.length - limit}) }}</button>`,
	};

	/** The metadata of a preview: all of it for a new record, the differences for one that is there */
	const PsgFields = {
		components: {Lines},
		props: {preview: {type: Object, required: true}},
		computed: {
			changed() {
				return this.preview.fields
					.filter((field) => field.isChanged)
					.map((field) => {
						// Of a long list only the lines that differ matter, unless only their order does
						const gone = field.now.filter((line) => !field.next.includes(line));
						const added = field.next.filter((line) => !field.now.includes(line));
						const isOrder = !gone.length && !added.length;
						return {name: field.name, now: isOrder ? field.now : gone, next: isOrder ? field.next : added, same: isOrder ? 0 : field.now.length - gone.length};
					});
			},
			same() {
				return this.preview.fields.filter((field) => !field.isChanged);
			},
		},
		methods: {t},
		template: `
			<template v-if="preview.isPublished">
				<p v-if="!changed.length" class="psgZenodo__calm">{{ t('ui.noChanges') }}</p>
				<div v-else class="psgZenodo__scroll"><table class="psgZenodo__table psgZenodo__table--compare">
					<thead><tr><th scope="col">{{ t('ui.field') }}</th><th scope="col">{{ t('ui.onZenodoNow') }}</th><th scope="col">{{ t('ui.afterUpdate') }}</th></tr></thead>
					<tbody><tr v-for="field in changed" :key="field.name">
						<th scope="row">{{ t('field.' + field.name) }} <span v-if="field.same" class="psgZenodo__meta">{{ t('ui.sameLines', {count: field.same}) }}</span></th>
						<td><lines :lines="field.now"></lines></td>
						<td><lines :lines="field.next"></lines></td>
					</tr></tbody>
				</table></div>
				<details v-if="same.length" class="psgZenodo__more">
					<summary>{{ t('ui.unchanged', {count: same.length}) }}</summary>
					<dl class="psgZenodo__facts"><template v-for="field in same" :key="field.name"><dt>{{ t('field.' + field.name) }}</dt><dd><lines :lines="field.now"></lines></dd></template></dl>
				</details>
			</template>
			<dl v-else class="psgZenodo__facts"><template v-for="field in preview.fields" :key="field.name"><dt>{{ t('field.' + field.name) }}</dt><dd><lines :lines="field.next"></lines></dd></template></dl>`,
	};

	/**
	 * The frame of a panel from the side. OJS 3.5.0-0 and 3.5.0-1 have one and do not offer it to plugins,
	 * so there the same is put together from their styles.
	 */
	const SideFrame = {
		setup() {
			const {inject} = window.pkp.modules.vue;
			return {closeModal: inject('closeModal'), closeModalButton: inject('closeModalButton')};
		},
		data: () => ({titleId: `psgZenodoTitle${Math.random().toString(36).slice(2)}`}),
		mounted() {
			this.$el.closest('[role=dialog]')?.setAttribute('aria-labelledby', this.titleId);
		},
		methods: {t},
		template: `
			<div class="pointer-events-auto h-screen w-screen max-w-[93vw]">
				<div class="shadow-xl flex h-full flex-col bg-default">
					<div class="mt-4 flex items-start">
						<button ref="closeModalButton" type="button" class="psgZenodo__back ms-4" @click="closeModal()"><span class="sr-only">{{ t('ui.close') }}</span></button>
						<div class="ml-8 mr-8 flex-grow">
							<h1 :id="titleId" class="mt-1 text-4xl-bold text-heading"><slot name="title"></slot></h1>
							<p class="mt-1 text-3xl-normal"><slot name="description"></slot></p>
						</div>
					</div>
					<div class="pkp-modal-scroll-container relative mt-6 flex-1 overflow-y-scroll"><slot></slot></div>
				</div>
			</div>`,
	};

	/** A panel from the side with what an action would put on Zenodo, and the button that does it */
	const PreviewPanel = {
		props: {path: {type: String, required: true}, action: {type: String, default: ''}, answer: {type: Function, required: true}},
		data: () => ({preview: null, hasFailed: false}),
		computed: {
			title() {
				return t(this.action === 'update' ? 'ui.previewUpdate' : this.action ? 'ui.previewPublish' : 'ui.previewContent');
			},
			isReady() {
				return this.preview && this.preview.hasChanges && !this.preview.errors.length;
			},
			warning() {
				return this.action === 'publish' && this.preview ? t(this.preview.environment === 'sandbox' ? 'ui.confirm.publishTest' : 'ui.confirm.publish', {doi: this.preview.doi || ''}) : '';
			},
		},
		async mounted() {
			this.preview = await call('GET', this.path);
			this.hasFailed = !this.preview;
		},
		methods: {
			t,
			size,
			agree() {
				this.answer({confirm: true});
				this.close();
			},
			close: () => closePanel(PreviewPanel),
		},
		template: `
			<psg-side-frame>
				<template #title>{{ title }}</template>
				<template #description>{{ preview?.title }}</template>
				<template #default>
					<div class="psgZenodo psgZenodo--side">
						<p v-if="hasFailed" class="psgZenodo__empty">{{ t('ui.previewFailed') }}</p>
						<pkp-spinner v-else-if="!preview"></pkp-spinner>
						<template v-else>
							<div v-if="preview.errors.length" class="psgZenodo__notice psgZenodo__notice--bad" role="alert"><strong>{{ t('ui.previewProblems') }}</strong><ul class="psgZenodo__list"><li v-for="error in preview.errors" :key="error">{{ t(error) }}</li></ul></div>
							<ul v-if="preview.warnings.length" class="psgZenodo__list psgZenodo__list--attention"><li v-for="code in preview.warnings" :key="code">{{ t(code) }}</li></ul>
							<p v-if="action === 'update'" class="psgZenodo__muted">{{ t('ui.previewUpdateExplained') }}</p>
							<dl v-if="!preview.isPublished && preview.doi" class="psgZenodo__facts"><dt>{{ t('ui.doi') }}</dt><dd>{{ preview.doi }}</dd></dl>
							<psg-fields :preview="preview"></psg-fields>
							<h3>{{ t('ui.files') }}</h3>
							<p v-if="!preview.files.length" class="psgZenodo__muted">{{ t('ui.nothing') }}</p>
							<ul v-else class="psgZenodo__list"><li v-for="file in preview.files" :key="file.name">{{ file.name }} <span class="psgZenodo__muted">{{ size(file.size) }}</span></li></ul>
							<template v-if="preview.communities.length"><h3>{{ t('ui.willOffer') }}</h3><p>{{ preview.communities.join(', ') }}</p></template>
							<div v-if="action" class="psgZenodo__bar">
								<p v-if="warning" class="psgZenodo__notice">{{ warning }}</p>
								<div class="psgZenodo__actions">
									<pkp-button is-primary :is-disabled="!isReady" @click="agree">{{ t('action.' + action) }}</pkp-button>
									<pkp-button @click="close">{{ t('ui.cancel') }}</pkp-button>
								</div>
							</div>
						</template>
					</div>
				</template>
			</psg-side-frame>`,
	};

	function openPanel(component, props, onClose) {
		window.pkp.modules.useModal.useModal().openSideModal(component, props, {onClose});
	}

	function closePanel(component) {
		window.pkp.modules.useModal.useModal().closeSideModal(component);
	}

	/** Show what would be on Zenodo. Resolves to the body of the request, or null when the person does not go on. */
	function preview(path, action = '') {
		return new Promise((resolve) => openPanel(PreviewPanel, {path, action, answer: resolve}, () => resolve(null)));
	}

	/** What a person sees before an action on a record starts */
	async function askRecordAction(action, record) {
		if (['publish', 'update'].includes(action)) {
			return preview(`records/${record.id}/preview`, action);
		}
		if (action !== 'cancel') {
			return {};
		}
		if (record?.uncertainDraftAt) {
			return (await confirmAction(t('action.cancel'), t('ui.confirm.cancelUncertain'), t('action.cancel')))
				? {confirm: true, confirmedMissingDraftAt: record.uncertainDraftAt} : null;
		}
		const message = t(record?.environment === 'sandbox' ? 'ui.confirm.cancelTest' : 'ui.confirm.cancel', {doi: record?.doi || ''});
		return (await confirmAction(t('action.cancel'), message, t('action.cancel'))) ? {confirm: true} : null;
	}

	window.pkp.registry.registerComponent('PsgState', PsgState);
	window.pkp.registry.registerComponent('PsgDoi', PsgDoi);
	window.pkp.registry.registerComponent('PsgTrack', PsgTrack);
	window.pkp.registry.registerComponent('PsgFields', PsgFields);
	window.pkp.registry.registerComponent('PsgSideFrame', window.pkp.registry.getComponent('PkpSideModalBody') ?? SideFrame);
	Object.assign(window.psgZenodo, {t, url, call, notify, date, size, confirmAction, askRecordAction, openPanel, closePanel, preview});
})();
