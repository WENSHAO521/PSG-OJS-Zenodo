/**
 * @file plugins/generic/psgZenodo/js/workflow.js
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The Zenodo panel of an article in the editorial workflow.
 */
(function () {
	const {t, call, date, confirmRecordAction} = window.psgZenodo;

	const PsgZenodoPanel = {
		props: {submissionId: {type: Number, required: true}},
		data: () => ({state: null, busy: false, timer: null, policy: {route: 'inherit', mode: 'inherit', reason: ''}, showsPolicy: false}),
		computed: {
			record() {
				return this.state?.record;
			},
			isRegistered() {
				return ['registered', 'resolving', 'unresolved'].includes(this.record?.doiStatus);
			},
			steps() {
				const record = this.record;
				const after = (...states) => states.includes(record?.doiStatus);
				return [
					['reserved', after('reserved', 'assigned', 'registered', 'resolving', 'unresolved')],
					['assigned', after('assigned', 'registered', 'resolving', 'unresolved')],
					['ojsPublished', record?.ojsStatus === 'published'],
					['recordPublished', record?.recordStatus === 'published'],
					['registered', this.isRegistered],
					['resolves', record?.doiStatus === 'resolving'],
				].map(([name, isDone]) => ({name, isDone}));
			},
		},
		watch: {
			submissionId: {immediate: true, handler: 'load'},
		},
		beforeUnmount() {
			window.clearTimeout(this.timer);
		},
		methods: {
			t,
			date,
			async load() {
				window.clearTimeout(this.timer);
				const state = await call('GET', `submissions/${this.submissionId}`);
				if (state) {
					this.show(state);
				}
			},
			show(state) {
				this.state = state;
				if (state.policy) {
					this.policy = {...state.policy, reason: ''};
				}
				window.clearTimeout(this.timer);
				// Look again while there is work in the queue
				if (state.job && ['queued', 'running'].includes(state.job.status)) {
					this.timer = window.setTimeout(this.load, 4000);
				}
			},
			async act(action) {
				const body = await confirmRecordAction(action, this.record);
				if (!body) {
					return;
				}
				this.busy = true;
				const state = await call('POST', `submissions/${this.submissionId}/${action}`, {body});
				this.busy = false;
				if (state) {
					this.show(state);
				}
			},
			async savePolicy() {
				this.busy = true;
				const state = await call('PUT', `policies/article/${this.submissionId}`, {body: this.policy});
				this.busy = false;
				if (state) {
					this.showsPolicy = false;
					this.show(state);
				}
			},
		},
		template: `
			<div class="psgZenodo psgZenodo--panel">
				<pkp-spinner v-if="!state"></pkp-spinner>
				<template v-else>
					<p v-if="state.environment === 'sandbox' && !state.decision.conflicts.includes('sandboxDoi')" class="psgZenodo__notice">{{ t('ui.sandboxNotice') }}</p>

					<dl class="psgZenodo__facts">
						<dt>{{ t('ui.channel') }}</dt>
						<dd>
							{{ t('route.' + state.decision.route) }}
							<span class="psgZenodo__muted">{{ state.decision.source ? t('scope.' + state.decision.source) : t('scope.default') }}</span>
						</dd>
						<dt>{{ t('ui.doi') }}</dt>
						<dd>
							<psg-doi v-if="record?.doi || state.decision.doi" :doi="record?.doi || state.decision.doi" :is-registered="isRegistered || !record" :is-test="state.environment === 'sandbox' && !!record"></psg-doi>
							<span v-else>{{ t('ui.noDoiYet') }}</span>
						</dd>
						<template v-if="record">
							<dt>{{ t('ui.state') }}</dt>
							<dd><psg-state group="status" :value="record.status"></psg-state></dd>
							<dt v-if="record.url">{{ t('ui.zenodoRecord') }}</dt>
							<dd v-if="record.url"><a :href="record.url" target="_blank" rel="noopener">{{ record.recordId || record.draftId }}</a></dd>
						</template>
					</dl>

					<ul v-if="state.decision.conflicts.length" class="psgZenodo__list psgZenodo__list--attention">
						<li v-for="conflict in state.decision.conflicts" :key="conflict">{{ t('conflict.' + conflict) }}</li>
					</ul>

					<ol v-if="record && record.purpose === 'primary' && record.status !== 'cancelled'" class="psgZenodo__steps">
						<li v-for="step in steps" :key="step.name" :class="{'psgZenodo__step--done': step.isDone}">
							<span aria-hidden="true">{{ step.isDone ? '✓' : '○' }}</span>
							{{ t('ui.step.' + step.name) }}
							<span class="-screenReader">{{ step.isDone ? t('ui.done') : t('ui.notDone') }}</span>
						</li>
					</ol>

					<p v-if="record?.error" class="psgZenodo__error" role="alert">{{ record.error }}</p>
					<p v-if="record?.doiCheck && !['found', 'confirmed'].includes(record.doiCheck)" class="psgZenodo__notice">{{ t('doiCheck.' + record.doiCheck) }}</p>
					<p v-if="state.job" role="status">
						{{ t('operation.' + state.job.operation) }}: {{ t('jobStatus.' + state.job.status) }}
						<span v-if="state.job.status === 'retry_scheduled'">({{ date(state.job.nextAttemptAt) }})</span>
					</p>

					<div class="psgZenodo__actions">
						<pkp-button v-for="action in state.actions" :key="action" :is-primary="action === state.actions[0] && action !== 'cancel'" :is-warnable="action === 'cancel'" :is-disabled="busy || !!state.job" @click="act(action)">{{ t('action.' + action) }}</pkp-button>
						<pkp-button v-if="state.can.manage" is-link @click="showsPolicy = !showsPolicy" :aria-expanded="showsPolicy ? 'true' : 'false'">{{ t('ui.changeChannel') }}</pkp-button>
					</div>

					<form v-if="showsPolicy" class="psgZenodo__form" @submit.prevent="savePolicy">
						<label>{{ t('ui.channel') }}
							<select v-model="policy.route">
								<option v-for="route in ['inherit', 'crossref', 'zenodo', 'existing', 'manual', 'none']" :key="route" :value="route">{{ t('route.' + route) }}</option>
							</select>
						</label>
						<label>{{ t('ui.mode') }}
							<select v-model="policy.mode">
								<option v-for="mode in ['inherit', 'manual', 'assisted', 'automatic']" :key="mode" :value="mode">{{ t('mode.' + mode) }}</option>
							</select>
						</label>
						<label>{{ t('ui.reason') }}
							<input v-model="policy.reason" type="text" required maxlength="500" />
						</label>
						<pkp-button element="button" type="submit" is-primary :is-disabled="busy">{{ t('ui.save') }}</pkp-button>
					</form>
				</template>
			</div>`,
	};

	window.pkp.registry.registerComponent('PsgZenodoPanel', PsgZenodoPanel);

	window.pkp.registry.storeExtend('workflow', (piniaContext) => {
		const {extender} = piniaContext.store;
		extender.extendFn('getMenuItems', (items) =>
			items.map((item) =>
				item.key === 'publication'
					? {
							...item,
							items: [
								...item.items,
								{
									key: 'publication_psgZenodo',
									label: t('ui.panelTitle'),
									state: {
										primaryMenuItem: 'publication',
										secondaryMenuItem: 'psgZenodo',
										title: t('ui.panelTitle'),
									},
								},
							],
						}
					: item,
			),
		);
		extender.extendFn('getPrimaryItems', (items, {selectedMenuState, submission}) =>
			selectedMenuState?.secondaryMenuItem === 'psgZenodo' && submission
				? [{component: 'PsgZenodoPanel', props: {submissionId: submission.id}}]
				: items,
		);
	});
})();
