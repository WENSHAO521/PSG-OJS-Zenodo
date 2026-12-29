/**
 * @file plugins/generic/psgZenodo/js/admin.js
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The plugin's page: one component for each section.
 */
(function () {
	const {t, url, call, notify, date, size, confirmAction, askRecordAction, openPanel, closePanel, preview} = window.psgZenodo;
	const ROUTES = ['inherit', 'crossref', 'zenodo', 'existing', 'manual', 'none'];
	const MODES = ['inherit', 'manual', 'assisted', 'automatic'];
	const helpers = {t, date, size};

	/** Lists that come from the API in pages */
	const list = (path) => ({
		data: () => ({items: null, total: 0, offset: 0, count: 50, filters: {}, busy: false, visit: 0, typing: null}),
		watch: {
			/** A choice takes effect at once, and a word when the person stops typing */
			filters: {
				deep: true,
				handler() {
					window.clearTimeout(this.typing);
					this.typing = window.setTimeout(() => this.load(), 350);
				},
			},
		},
		mounted() {
			this.load();
		},
		beforeUnmount() {
			window.clearTimeout(this.typing);
		},
		methods: {
			async load(offset = 0) {
				window.clearTimeout(this.typing);
				const visit = ++this.visit;
				this.busy = true;
				const page = await call('GET', path, {query: {...this.filters, offset}});
				// An answer that comes after a newer question is of no use any more
				if (visit !== this.visit) {
					return;
				}
				this.busy = false;
				if (page) {
					this.items = page.items;
					this.total = page.total;
					this.offset = page.offset;
					this.count = page.count;
					this.onLoad?.(page);
				}
			},
		},
	});

	/** Rows that can be chosen, and what is done with all of them */
	const picking = (key, isPickable = () => true) => ({
		data: () => ({picked: []}),
		computed: {
			pickable() {
				return (this.items ?? []).filter(isPickable).map((item) => item[key]);
			},
		},
		watch: {
			items() {
				this.picked = this.picked.filter((id) => this.pickable.includes(id));
			},
		},
		methods: {
			pickAll(event) {
				this.picked = event.target.checked ? this.pickable : [];
			},
		},
	});

	const Pager = {
		props: {total: Number, offset: Number, count: Number},
		emits: ['go'],
		methods: helpers,
		template: `
			<nav v-if="total > count" class="psgZenodo__pager" :aria-label="t('ui.pages')">
				<pkp-button :is-disabled="offset === 0" @click="$emit('go', Math.max(0, offset - count))">{{ t('ui.previous') }}</pkp-button>
				<span>{{ t('ui.range', {from: offset + 1, to: Math.min(offset + count, total), total}) }}</span>
				<pkp-button :is-disabled="offset + count >= total" @click="$emit('go', offset + count)">{{ t('ui.next') }}</pkp-button>
			</nav>`,
	};

	//
	// Overview
	//

	/** Where a number of the overview is dealt with */
	const ATTENTION = {tasks: 'tasks', failed: 'queue', review: 'records', unresolved: 'records', files: 'records', outdated: 'records'};

	const Dashboard = {
		props: {state: Object, can: Object},
		emits: ['open'],
		data: () => ({totals: ['published', 'reserved', 'waiting']}),
		computed: {
			attention() {
				return Object.entries(ATTENTION).filter(([name]) => this.state.counts[name] > 0).map(([name, page]) => ({name, page, count: this.state.counts[name]}));
			},
			nextStep() {
				return this.state.setup?.find((step) => !step.isDone);
			},
		},
		methods: helpers,
		template: `
			<p v-if="!state.active" class="psgZenodo__notice">{{ t('ui.inactiveNotice') }}</p>

			<section v-if="can.manage && nextStep" class="psgZenodo__card">
				<h2>{{ t('ui.setup') }}</h2>
				<ol class="psgZenodo__track psgZenodo__track--numbered">
					<li v-for="step in state.setup" :key="step.name" :class="{'psgZenodo__track--done': step.isDone, 'psgZenodo__track--next': step === nextStep}" :aria-current="step === nextStep ? 'step' : undefined">
						{{ t('setup.' + step.name) }}
						<span class="-screenReader">{{ step.isDone ? t('ui.done') : t('ui.notDone') }}</span>
					</li>
				</ol>
				<p>{{ t('setup.help.' + nextStep.name) }}</p>
				<pkp-button is-primary @click="$emit('open', nextStep.page)">{{ t('ui.goTo', {page: t('ui.page.' + nextStep.page)}) }}</pkp-button>
			</section>

			<div class="psgZenodo__columns">
				<section class="psgZenodo__card">
					<h2>{{ t('ui.attention') }}</h2>
					<p v-if="!attention.length" class="psgZenodo__calm">{{ t('ui.nothingToDo') }}</p>
					<ul v-else class="psgZenodo__attention">
						<li v-for="item in attention" :key="item.name">
							<button type="button" @click="$emit('open', item.page)"><strong>{{ item.count }}</strong> {{ t('ui.count.' + item.name) }}</button>
						</li>
					</ul>
					<ul v-if="state.problems.length" class="psgZenodo__list">
						<li v-for="record in state.problems" :key="record.id">
							<button type="button" class="psgZenodo__link" @click="showRecord(record.id, can, () => $emit('changed'))">{{ record.title }}</button>
							<psg-state group="status" :value="record.status"></psg-state>
							<span class="psgZenodo__error">{{ record.error }}</span>
						</li>
					</ul>
				</section>
				<section class="psgZenodo__card">
					<h2>{{ t('ui.totals') }}</h2>
					<dl class="psgZenodo__totals">
						<div v-for="name in totals" :key="name"><dt>{{ t('ui.count.' + name) }}</dt><dd>{{ state.counts[name] }}</dd></div>
						<div><dt>{{ t('ui.connection') }}</dt><dd><psg-state group="connection" :value="state.connection.status"></psg-state></dd></div>
					</dl>
				</section>
			</div>`,
	};

	//
	// All journals, for the administrators of the installation
	//

	const Group = {
		props: {can: Object},
		data: () => ({state: null}),
		computed: {
			/** Those that wait for a person come first */
			journals() {
				const rows = this.state.journals.map((journal) => ({
					...journal,
					attention: Object.entries(ATTENTION).filter(([name]) => journal.counts[name] > 0).map(([name, page]) => ({name, page, count: journal.counts[name]})),
				}));
				const rank = (row) => (row.attention.length ? 0 : row.active ? 1 : 2);
				return rows.sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name));
			},
			totals() {
				const sum = (name) => this.state.journals.reduce((total, journal) => total + journal.counts[name], 0);
				return ['published', 'reserved', 'waiting', 'failed', 'tasks'].map((name) => ({name, count: sum(name)}));
			},
		},
		async mounted() {
			this.state = await call('GET', 'group');
		},
		methods: helpers,
		template: `
			<pkp-spinner v-if="!state"></pkp-spinner>
			<template v-else>
				<dl class="psgZenodo__numbers"><div v-for="item in totals" :key="item.name"><dt>{{ t('ui.count.' + item.name) }}</dt><dd>{{ item.count }}</dd></div></dl>
				<div class="psgZenodo__scroll"><table class="psgZenodo__table">
					<thead><tr><th scope="col">{{ t('scope.journal') }}</th><th scope="col">{{ t('ui.workingInShort') }}</th><th scope="col">{{ t('ui.connection') }}</th><th scope="col">{{ t('ui.count.published') }}</th><th scope="col">{{ t('ui.count.reserved') }}</th><th scope="col">{{ t('ui.attention') }}</th></tr></thead>
					<tbody><tr v-for="journal in journals" :key="journal.id">
						<th scope="row"><a :href="journal.url">{{ journal.name }}</a></th>
						<td><template v-if="journal.active">{{ t('environment.' + journal.environment) }}</template><span v-else class="psgZenodo__muted">{{ t('ui.turnedOff') }}</span></td>
						<td><psg-state v-if="journal.active" group="connection" :value="journal.connection"></psg-state></td>
						<td>{{ journal.counts.published }}</td>
						<td>{{ journal.counts.reserved }}</td>
						<td><a v-for="item in journal.attention" :key="item.name" class="psgZenodo__state psgZenodo__state--attention" :href="journal.url + '#' + item.page">{{ t('ui.count.' + item.name) }}: {{ item.count }}</a></td>
					</tr></tbody>
				</table></div>
				<template v-if="state.tasks.length">
					<h2 class="psgZenodo__later">{{ t('ui.newestTasks') }}</h2>
					<ul class="psgZenodo__tasks"><li v-for="task in state.tasks" :key="task.id">
						<a class="psgZenodo__title" :href="state.journals.find((journal) => journal.id === task.journalId).url + '#tasks'">{{ task.journal }}</a>
						<span class="psgZenodo__meta">{{ task.title }} ({{ task.submissionId }}), {{ date(task.createdAt) }}</span>
						<p>{{ task.text }}</p>
					</li></ul>
				</template>
			</template>`,
	};

	//
	// Connection, production and settings
	//

	const Connections = {
		props: {can: Object},
		emits: ['changed'],
		data: () => ({connections: null, production: null, tokens: {}, forGroup: {}, busy: '', confirmPath: ''}),
		mounted() {
			this.load();
		},
		methods: {
			...helpers,
			async load() {
				const [connections, production] = await Promise.all([call('GET', 'connections'), call('GET', 'production')]);
				this.connections = connections?.connections ?? [];
				this.production = production;
			},
			async save(environment) {
				this.busy = environment;
				const body = {token: this.tokens[environment], group: !!this.forGroup[environment]};
				// The token leaves the page's memory as soon as it was sent
				this.tokens[environment] = '';
				const connection = await call('PUT', `connections/${environment}`, {body});
				this.busy = '';
				if (connection) {
					notify(t('ui.tokenSaved'));
					this.load();
				}
			},
			async remove(environment) {
				if (await confirmAction(t('ui.removeToken'), t('ui.confirm.removeToken'), t('ui.removeToken'))) {
					await call('DELETE', `connections/${environment}`, {body: {group: !!this.forGroup[environment]}});
					this.load();
				}
			},
			async test(environment) {
				this.busy = environment;
				await call('POST', `connections/${environment}/test`);
				this.busy = '';
				this.load();
			},
			async accept() {
				if (await confirmAction(t('ui.acceptSandbox'), t('ui.confirm.acceptSandbox'), t('ui.acceptSandbox'))) {
					this.production = (await call('POST', 'production/accept')) ?? this.production;
				}
			},
			async unlock() {
				if (await confirmAction(t('ui.unlock'), t('ui.confirm.unlock'), t('ui.unlock'))) {
					const production = await call('POST', 'production/unlock', {body: {confirm: this.confirmPath}});
					if (production) {
						this.production = production;
						this.$emit('changed');
					}
				}
			},
			async lock() {
				const production = await call('POST', 'production/lock');
				if (production) {
					this.production = production;
					this.$emit('changed');
				}
			},
		},
		template: `
			<pkp-spinner v-if="!connections"></pkp-spinner>
			<template v-else>
				<div class="psgZenodo__pair">
					<section v-for="connection in connections" :key="connection.environment" class="psgZenodo__card">
						<h2>{{ t('environment.' + connection.environment) }}</h2>
						<dl class="psgZenodo__facts">
							<dt>{{ t('ui.state') }}</dt>
							<dd><psg-state group="connection" :value="connection.status"></psg-state> <span v-if="connection.checkedAt" class="psgZenodo__muted">{{ date(connection.checkedAt) }}</span></dd>
							<template v-if="connection.hasToken">
								<dt>{{ t('ui.tokenSource') }}</dt>
								<dd>{{ t('connection.source.' + connection.source) }}<template v-if="connection.isGroupToken">, {{ t('scope.group') }}</template></dd>
								<dt>{{ t('ui.fingerprint') }}</dt>
								<dd><code>{{ connection.fingerprint }}</code></dd>
							</template>
							<template v-for="(value, name) in connection.capabilities || {}" :key="name">
								<dt>{{ t('connection.can.' + name) }}</dt>
								<dd>{{ t('connection.answer.' + value) }}</dd>
							</template>
						</dl>
						<p v-if="connection.error" class="psgZenodo__error">{{ connection.error }}</p>
						<form v-if="can.manage" class="psgZenodo__form" autocomplete="off" @submit.prevent="save(connection.environment)">
							<label>{{ connection.hasToken ? t('ui.replaceToken') : t('ui.token') }}
								<input v-model="tokens[connection.environment]" type="password" autocomplete="off" required minlength="20" maxlength="255" />
							</label>
							<label v-if="can.administer" class="psgZenodo__check"><input v-model="forGroup[connection.environment]" type="checkbox" /> {{ t('ui.groupToken') }}</label>
							<div class="psgZenodo__actions">
								<pkp-button type="submit" :is-disabled="busy === connection.environment">{{ t('ui.saveToken') }}</pkp-button>
								<pkp-button :is-disabled="!connection.hasToken || busy === connection.environment" @click="test(connection.environment)">{{ t('ui.test') }}</pkp-button>
								<pkp-button v-if="connection.source === 'database'" is-warnable @click="remove(connection.environment)">{{ t('ui.removeToken') }}</pkp-button>
							</div>
							<p class="psgZenodo__muted">{{ t('ui.testExplained') }}</p>
						</form>
					</section>
				</div>

				<section v-if="production" class="psgZenodo__card">
					<h2>{{ t('ui.goLive') }}</h2>
					<p>{{ t('ui.workingIn') }} <strong>{{ t('environment.' + production.environment) }}</strong></p>
					<template v-if="production.environment === 'sandbox'">
						<ul class="psgZenodo__checklist">
							<li v-for="(isMet, name) in production.conditions" :key="name" :class="{'psgZenodo__checklist--done': isMet}">
								{{ t('gate.' + name) }}
								<span class="-screenReader">{{ isMet ? t('ui.done') : t('ui.notDone') }}</span>
							</li>
						</ul>
						<div class="psgZenodo__actions">
							<pkp-button v-if="can.manage" :is-disabled="!production.conditions.sandboxRun || production.conditions.sandboxAccepted" @click="accept">{{ t('ui.acceptSandbox') }}</pkp-button>
						</div>
						<form v-if="can.administer && production.isOpen" class="psgZenodo__form" @submit.prevent="unlock">
							<label>{{ t('ui.confirmPath') }} <input v-model="confirmPath" type="text" required /></label>
							<pkp-button type="submit" is-warnable>{{ t('ui.unlock') }}</pkp-button>
						</form>
						<p v-else-if="production.isOpen">{{ t('ui.askAdministrator') }}</p>
					</template>
					<pkp-button v-else-if="can.manage" @click="lock">{{ t('ui.lock') }}</pkp-button>
				</section>
			</template>`,
	};

	const SettingsForm = {
		props: {can: Object},
		emits: ['changed'],
		data: () => ({state: null, form: null, busy: false, posiKey: ''}),
		mounted() {
			this.load();
		},
		methods: {
			...helpers,
			async load() {
				this.show(await call('GET', 'settings'));
			},
			show(state) {
				if (state) {
					this.state = state;
					this.form = {...state.settings, auditorUserGroupIds: [...state.settings.auditorUserGroupIds], reminderUserIds: [...state.settings.reminderUserIds]};
				}
			},
			async save() {
				this.busy = true;
				const state = await call('PUT', 'settings', {body: this.form});
				this.busy = false;
				if (state) {
					this.show(state);
					notify(t('ui.saved'));
					this.$emit('changed');
				}
			},
			async newPosiKey(remove = false) {
				const answer = await call('PUT', 'posiKey', {body: {remove}});
				if (answer) {
					this.posiKey = answer.key ?? '';
					this.state.hasPosiKey = !!answer.key;
				}
			},
		},
		template: `
			<pkp-spinner v-if="!form"></pkp-spinner>
			<form v-else class="psgZenodo__form psgZenodo__form--settings" @submit.prevent="save">
				<fieldset :disabled="!can.manage">
					<label class="psgZenodo__check psgZenodo__check--main"><input v-model="form.active" type="checkbox" /> {{ t('setting.active') }}</label>
					<section class="psgZenodo__group">
						<div>
							<h2>{{ t('ui.automation') }}</h2>
							<p class="psgZenodo__muted">{{ t('ui.automationExplained') }}</p>
						</div>
						<div>
							<label class="psgZenodo__check"><input v-model="form.autoReserve" type="checkbox" /> {{ t('setting.autoReserve') }}</label>
							<label>{{ t('setting.reserveAt') }}
								<select v-model="form.reserveAt">
									<option value="accept">{{ t('setting.reserveAt.accept') }}</option>
									<option value="production">{{ t('setting.reserveAt.production') }}</option>
								</select>
							</label>
							<label class="psgZenodo__check"><input v-model="form.autoPublish" type="checkbox" /> {{ t('setting.autoPublish') }}</label>
							<label class="psgZenodo__check"><input v-model="form.autoRetry" type="checkbox" /> {{ t('setting.autoRetry') }}</label>
							<label>{{ t('setting.maxAttempts') }} <input v-model.number="form.maxAttempts" type="number" min="1" max="20" /></label>
						</div>
					</section>
					<section class="psgZenodo__group">
						<div>
							<h2>{{ t('ui.safeguards') }}</h2>
						</div>
						<div>
							<label class="psgZenodo__check"><input v-model="form.requireDoiCheck" type="checkbox" /> {{ t('setting.requireDoiCheck') }}</label>
							<label class="psgZenodo__check"><input v-model="form.blockPublishWithoutDoi" type="checkbox" /> {{ t('setting.blockPublishWithoutDoi') }}</label>
							<label class="psgZenodo__check"><input v-model="form.showNotices" type="checkbox" /> {{ t('setting.showNotices') }}</label>
						</div>
					</section>
					<section class="psgZenodo__group">
						<div>
							<h2>{{ t('ui.files') }}</h2>
						</div>
						<div>
							<label class="psgZenodo__check"><input v-model="form.includeSupplementary" type="checkbox" /> {{ t('setting.includeSupplementary') }}</label>
							<label class="psgZenodo__check"><input v-model="form.includeJats" type="checkbox" /> {{ t('setting.includeJats') }}</label>
						</div>
					</section>
					<section class="psgZenodo__group">
						<div>
							<h2>{{ t('ui.auditors') }}</h2>
							<p class="psgZenodo__muted">{{ t('ui.auditorsExplained') }}</p>
						</div>
						<div>
							<details class="psgZenodo__details">
								<summary>{{ t('ui.auditorGroups', {count: form.auditorUserGroupIds.length}) }}</summary>
								<label v-for="group in state.userGroups" :key="group.id" class="psgZenodo__check"><input v-model="form.auditorUserGroupIds" type="checkbox" :value="group.id" /> {{ group.name }}</label>
							</details>
						</div>
					</section>
					<section v-if="can.manage" class="psgZenodo__group">
						<div>
							<h2>{{ t('ui.reminders') }}</h2>
							<p class="psgZenodo__muted">{{ t('ui.remindersExplained') }}</p>
						</div>
						<div>
							<label v-for="person in state.people" :key="person.id" class="psgZenodo__check"><input v-model="form.reminderUserIds" type="checkbox" :value="person.id" /> <span>{{ person.name }} <span class="psgZenodo__meta">{{ person.email }}</span></span></label>
						</div>
					</section>
					<section class="psgZenodo__group">
						<div>
							<h2>POSI</h2>
						</div>
						<div>
							<label class="psgZenodo__check"><input v-model="form.posiEnabled" type="checkbox" /> {{ t('setting.posiEnabled') }}</label>
							<p v-if="form.posiEnabled" class="psgZenodo__muted">{{ t('ui.posiAddress') }} <code>{{ state.posiUrl }}</code></p>
							<div class="psgZenodo__actions">
								<pkp-button @click="newPosiKey()">{{ state.hasPosiKey ? t('ui.replacePosiKey') : t('ui.makePosiKey') }}</pkp-button>
								<pkp-button v-if="state.hasPosiKey" is-warnable @click="newPosiKey(true)">{{ t('ui.removePosiKey') }}</pkp-button>
							</div>
							<p v-if="posiKey" class="psgZenodo__notice">{{ t('ui.posiKeyOnce') }} <code>{{ posiKey }}</code></p>
						</div>
					</section>
				</fieldset>
				<div v-if="can.manage" class="psgZenodo__actions psgZenodo__bar"><pkp-button type="submit" is-primary :is-disabled="busy">{{ t('ui.save') }}</pkp-button></div>
			</form>`,
	};

	//
	// Policies
	//

	const Policies = {
		props: {can: Object, journalId: Number},
		data: () => ({rows: null, busy: false, dateOnly: false}),
		computed: {
			changed() {
				return this.rows.filter((row) => this.dateOnly
					? row.effectiveFrom !== row.saved.effectiveFrom || row.priorRoute !== row.saved.priorRoute
					: row.route !== row.saved.route || row.mode !== row.saved.mode || row.communities !== row.saved.communities);
			},
			invalidDates() {
				return this.dateOnly && this.changed.some((row) => !this.validDate(row.effectiveFrom));
			},
		},
		async mounted() {
			window.addEventListener('beforeunload', this.warn);
			this.show(await call('GET', 'policies'));
		},
		beforeUnmount() {
			window.removeEventListener('beforeunload', this.warn);
		},
		methods: {
			...helpers,
			routes: () => ROUTES,
			modes: () => MODES,
			// The text field uses the same exact, timezone-independent calendar day as the API.
			validDate(value) {
				if (value === '') {
					return true;
				}
				const parts = typeof value === 'string' && value.length === 10 && /^([0-9]{4})-([0-9]{2})-([0-9]{2})$/.exec(value);
				if (!parts) {
					return false;
				}
				const [, year, month, day] = parts.map(Number);
				const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
				const days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
				return year > 0 && month >= 1 && month <= 12 && day >= 1 && day <= days[month - 1];
			},
			openDatePicker(event) {
				// The actual native input stays in the document as a working fallback.
				// showPicker is optional and needs a real user gesture; do not suppress the native click if it fails.
				try {
					if (typeof event.currentTarget.showPicker === 'function') {
						event.currentTarget.showPicker();
						event.preventDefault();
					}
				} catch {
					// Older browsers and blocked pickers can still use the input or direct ISO typing.
				}
			},
			show(policies) {
				if (!policies) {
					return;
				}
				const row = (scope, scopeId, name, mayEdit, {route, mode, communities, effective, effectiveFrom = '', priorRoute = 'crossref'}) => {
					const saved = {route, mode, communities: communities.join(', '), effectiveFrom, priorRoute};
					return {key: `${scope}/${scopeId}`, scope, scopeId, name, mayEdit, effective, saved, ...saved};
				};
				this.rows = [
					row('group', 0, t('scope.group'), this.can.administer, policies.group),
					row('journal', this.journalId, t('scope.journal'), this.can.manage, policies.journal),
					...policies.sections.map((section) => row('section', section.id, section.title, this.can.manage, section)),
				];
			},
			/** The browser asks before it leaves the page with changes that are not saved */
			warn(event) {
				if (this.rows && this.changed.length) {
					event.preventDefault();
				}
			},
			undo() {
				this.changed.forEach((row) => Object.assign(row, row.saved));
			},
			/** All changed rows go in one request: they are saved together or not at all */
			async save() {
				if (this.busy || this.invalidDates) {
					return;
				}
				const names = (row) => row.communities.split(/[\s,]+/).filter(Boolean);
				const policies = this.changed.map((row) => ({scope: row.scope, scopeId: row.scopeId, ...(this.dateOnly
					? {dateOnly: true, effectiveFrom: row.effectiveFrom, priorRoute: row.priorRoute}
					: {route: row.route, mode: row.mode, communities: names(row)})}));
				const known = this.rows.flatMap((row) => row.saved.communities.split(', '));
				this.busy = true;
				for (const community of new Set(policies.flatMap((policy) => policy.communities ?? []))) {
					if (!known.includes(community) && !(await call('GET', `communities/${encodeURIComponent(community)}`))) {
						this.busy = false;
						return;
					}
				}
				const answer = await call('PUT', 'policies', {body: {policies}});
				this.busy = false;
				if (answer) {
					this.show(answer);
					notify(t('ui.saved'));
				}
			},
		},
		template: `
			<pkp-spinner v-if="!rows"></pkp-spinner>
			<form v-else @submit.prevent="save">
				<p>{{ t(dateOnly ? 'ui.submissionDateExplained' : 'ui.routingExplained') }}</p>
				<div class="psgZenodo__scroll">
					<table class="psgZenodo__table psgZenodo__table--form">
						<thead><tr><th scope="col">{{ t('ui.level') }}</th><th scope="col">{{ t('ui.channel') }}</th><th v-if="!dateOnly" scope="col">{{ t('ui.mode') }}</th><th v-if="dateOnly" scope="col">{{ t('ui.effectiveFrom') }}</th><th v-if="dateOnly" scope="col">{{ t('ui.priorRoute') }}</th><th v-if="!dateOnly" scope="col">{{ t('ui.communities') }}</th><th scope="col">{{ t('ui.result') }}</th></tr></thead>
						<tbody>
							<tr v-for="row in rows" :key="row.key" :class="{'psgZenodo__changed': changed.includes(row)}">
								<th scope="row">{{ row.name }}</th>
								<td><template v-if="dateOnly">{{ t('route.' + row.route) }}</template><select v-else v-model="row.route" :disabled="!row.mayEdit || busy" :aria-label="t('ui.channel') + ': ' + row.name"><option v-for="value in routes()" :key="value" :value="value">{{ t('route.' + value) }}</option></select></td>
								<td v-if="!dateOnly"><select v-model="row.mode" :disabled="!row.mayEdit || busy" :aria-label="t('ui.mode') + ': ' + row.name"><option v-for="value in modes()" :key="value" :value="value">{{ t('mode.' + value) }}</option></select></td>
								<td v-if="dateOnly" class="psgZenodo__date-policy">
									<div class="psgZenodo__date-control">
										<label><span class="-screenReader">{{ t('ui.effectiveFrom') }}</span>
											<input v-model="row.effectiveFrom" class="psgZenodo__date-text" type="text" placeholder="YYYY-MM-DD" maxlength="10" autocomplete="off" spellcheck="false" :disabled="!row.mayEdit || busy" :aria-label="t('ui.effectiveFrom') + ': ' + row.name + ' (YYYY-MM-DD)'" :aria-invalid="!validDate(row.effectiveFrom)" :aria-describedby="!validDate(row.effectiveFrom) ? 'date-error-' + row.scope + '-' + row.scopeId : undefined" />
										</label>
										<span class="psgZenodo__date-picker">
											<input type="date" :value="validDate(row.effectiveFrom) ? row.effectiveFrom : ''" :disabled="!row.mayEdit || busy" :aria-label="t('ui.chooseEffectiveDate') + ': ' + row.name" @click="openDatePicker" @keydown.enter="openDatePicker" @keydown.space="openDatePicker" @input="row.effectiveFrom = $event.target.value" @change="row.effectiveFrom = $event.target.value" />
										</span>
									</div>
									<span v-if="!validDate(row.effectiveFrom)" class="psgZenodo__date-error" :id="'date-error-' + row.scope + '-' + row.scopeId" role="status">{{ t('ui.invalidEffectiveDate') }}</span>
								</td>
								<td v-if="dateOnly" class="psgZenodo__date-policy">
									<select v-if="row.effectiveFrom" v-model="row.priorRoute" :disabled="!row.mayEdit || busy" :aria-label="t('ui.priorRoute') + ': ' + row.name"><option v-for="value in routes()" :key="value" :value="value">{{ t('route.' + value) }}</option></select>
									<span v-else class="psgZenodo__muted">—</span>
								</td>
								<td v-if="!dateOnly"><input v-model="row.communities" type="text" :disabled="!row.mayEdit || busy" :aria-label="t('ui.communities') + ': ' + row.name" /></td>
								<td>
									<span v-if="changed.includes(row)" class="psgZenodo__muted">{{ t('ui.notSaved') }}</span>
									<template v-else-if="row.effective">{{ t('route.' + row.effective.route) }} <span class="psgZenodo__meta">{{ row.effective.source ? t('scope.' + row.effective.source) : t('scope.default') }}</span></template>
									<span v-if="!dateOnly && row.effectiveFrom" class="psgZenodo__meta">{{ t('ui.dateRuleActive') }}</span>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
				<p v-if="!dateOnly" class="psgZenodo__muted">{{ t('ui.communitiesExplained') }}</p>
				<div v-if="can.manage" class="psgZenodo__actions psgZenodo__bar">
					<pkp-button type="submit" is-primary :is-disabled="!changed.length || busy || invalidDates">{{ t('ui.saveAll') }}</pkp-button>
					<pkp-button v-if="changed.length" :is-disabled="busy" @click="undo">{{ t('ui.undoChanges') }}</pkp-button>
					<span role="status">{{ changed.length ? t('ui.unsaved', {count: changed.length}) : '' }}</span>
				</div>
			</form>`,
	};

	// Share loading, undo and validation without dates in the everyday route table.
	const DatePolicies = {...Policies, data: () => ({rows: null, busy: false, dateOnly: true})};

	//
	// Records
	//

	const RecordDetails = {
		props: {recordId: Number, can: Object},
		data: () => ({record: null, busy: false, timer: null}),
		watch: {recordId: {immediate: true, handler: 'load'}},
		beforeUnmount() {
			window.clearTimeout(this.timer);
		},
		methods: {
			...helpers,
			async load() {
				this.record = await call('GET', `records/${this.recordId}`);
			},
			async act(action) {
				const body = await askRecordAction(action, this.record);
				if (!body) {
					return;
				}
				this.busy = true;
				const record = await call('POST', `records/${this.recordId}/${action}`, {body});
				this.busy = false;
				if (record) {
					this.record = record;
					notify(t(action === 'confirmDoi' ? 'ui.saved' : 'ui.queued'));
					this.timer = window.setTimeout(this.load, 4000);
				}
			},
			async resubmit(community) {
				this.record = (await call('POST', `records/${this.recordId}/communities/${community.id}/resubmit`)) ?? this.record;
			},
		},
		template: `
			<psg-side-frame>
				<template #title>{{ record?.title || t('ui.zenodoRecord') }}</template>
				<div class="psgZenodo psgZenodo--side">
				<pkp-spinner v-if="!record"></pkp-spinner>
				<template v-else>
					<psg-track :record="record"></psg-track>
					<p v-if="record.error" class="psgZenodo__error" role="alert">{{ record.error }}</p>
					<dl class="psgZenodo__facts psgZenodo__facts--wide">
						<dt>{{ t('ui.article') }}</dt><dd>{{ record.submissionId }} · {{ record.section }} <span class="psgZenodo__muted">{{ t('purpose.' + record.purpose) }}</span></dd>
						<dt>{{ t('ui.doi') }}</dt><dd><psg-doi :doi="record.doi" :is-registered="['registered', 'resolving', 'unresolved'].includes(record.doiStatus)" :is-test="record.environment === 'sandbox'"></psg-doi> <span class="psgZenodo__meta">{{ t('provider.' + record.provider) }} {{ record.agency }}</span></dd>
						<dt>{{ t('ui.state') }}</dt><dd><psg-state group="status" :value="record.status"></psg-state></dd>
						<dt>{{ t('ui.doiState') }}</dt><dd><psg-state group="doiStatus" :value="record.doiStatus"></psg-state> <psg-state v-if="record.doiCheck" group="doiCheck" :value="record.doiCheck"></psg-state></dd>
						<dt>{{ t('ui.fileState') }}</dt><dd><psg-state group="fileStatus" :value="record.fileStatus"></psg-state></dd>
						<dt>{{ t('ui.zenodoRecord') }}</dt><dd><a v-if="record.url" :href="record.url" target="_blank" rel="noopener">{{ record.recordId || record.draftId }}</a> <psg-state group="recordStatus" :value="record.recordStatus"></psg-state></dd>
						<dt>{{ t('ui.ojsState') }}</dt><dd><psg-state group="ojsStatus" :value="record.ojsStatus"></psg-state></dd>
						<dt>{{ t('ui.communityState') }}</dt><dd><psg-state group="communityStatus" :value="record.communityStatus"></psg-state></dd>
						<dt>{{ t('ui.lifecycle') }}</dt><dd><psg-state group="lifecycle" :value="record.lifecycle"></psg-state></dd>
						<template v-if="record.conceptDoi"><dt>{{ t('ui.conceptDoi') }}</dt><dd>{{ record.conceptDoi }}</dd></template>
						<template v-if="record.verifiedAt"><dt>{{ t('ui.verifiedAt') }}</dt><dd>{{ date(record.verifiedAt) }}</dd></template>
					</dl>
					<div v-if="can.manage" class="psgZenodo__actions">
						<pkp-button v-for="action in record.actions" :key="action" :is-warnable="action === 'cancel'" :is-disabled="busy" @click="act(action)">{{ t('action.' + action) }}</pkp-button>
					</div>

					<template v-if="record.files.length">
						<h3>{{ t('ui.files') }}</h3>
						<div class="psgZenodo__scroll"><table class="psgZenodo__table">
							<thead><tr><th scope="col">{{ t('ui.fileName') }}</th><th scope="col">{{ t('ui.fileSize') }}</th><th scope="col">{{ t('ui.state') }}</th><th scope="col">SHA-256</th><th scope="col">{{ t('ui.remoteChecksum') }}</th></tr></thead>
							<tbody><tr v-for="file in record.files" :key="file.name"><td>{{ file.name }}</td><td>{{ size(file.size) }}</td><td><psg-state group="fileStatus" :value="file.status"></psg-state></td><td><code>{{ file.sha256 }}</code></td><td><code>{{ file.remoteChecksum }}</code></td></tr></tbody>
						</table></div>
					</template>
					<template v-if="record.versions.length">
						<h3>{{ t('ui.versions') }}</h3>
						<ul class="psgZenodo__list"><li v-for="version in record.versions" :key="version.recordId">{{ version.label }} {{ version.versionDoi }} <span class="psgZenodo__muted">{{ date(version.publishedAt) }}</span></li></ul>
					</template>
					<template v-if="record.communities.length">
						<h3>{{ t('ui.communities') }}</h3>
						<ul class="psgZenodo__list"><li v-for="community in record.communities" :key="community.id">{{ community.slug }} <psg-state group="communityStatus" :value="community.status"></psg-state> <span class="psgZenodo__error">{{ community.error }}</span> <pkp-button v-if="can.manage && ['declined', 'failed', 'expired', 'cancelled'].includes(community.status)" is-link @click="resubmit(community)">{{ t('ui.resubmit') }}</pkp-button></li></ul>
					</template>
					<template v-if="record.notices.length">
						<h3>{{ t('ui.notices') }}</h3>
						<ul class="psgZenodo__list"><li v-for="notice in record.notices" :key="notice.id">{{ notice.effectiveAt }} {{ t('notice.' + notice.type) }}<template v-if="notice.status !== 'active'"> ({{ t('notice.withdrawn') }})</template>: {{ notice.statement }} {{ notice.doi }}</li></ul>
					</template>
					<h3>{{ t('ui.history') }}</h3>
					<ol class="psgZenodo__history"><li v-for="entry in record.history" :key="entry.id"><time :datetime="entry.at">{{ date(entry.at) }}</time> <template v-if="entry.to"><psg-state group="status" :value="entry.to"></psg-state></template> <span>{{ entry.message }}</span> <span v-if="entry.kind === 'api'" class="psgZenodo__muted">{{ entry.httpStatus || t('ui.noAnswerShort') }}</span></li></ol>
				</template>
				</div>
			</psg-side-frame>`,
	};

	/** The details of a record come in from the side. The page behind them stays where it was. */
	function showRecord(recordId, can, onClose = () => {}) {
		openPanel(RecordDetails, {recordId, can}, onClose);
	}
	helpers.showRecord = showRecord;

	/** What an update would change in several records, one after the other */
	const UpdatePanel = {
		props: {records: {type: Array, required: true}, answer: {type: Function, required: true}},
		data: () => ({previews: {}, isClosed: false}),
		computed: {
			done() {
				return Object.keys(this.previews).length;
			},
			ready() {
				return this.records.filter(({id}) => this.previews[id]?.hasChanges && !this.previews[id].errors.length);
			},
		},
		async mounted() {
			for (const {id} of this.records) {
				if (this.isClosed) {
					return;
				}
				this.previews[id] = (await call('GET', `records/${id}/preview`)) ?? {hasFailed: true, errors: [], fields: []};
			}
		},
		beforeUnmount() {
			this.isClosed = true;
		},
		methods: {
			t,
			summary(preview) {
				const names = preview.fields.filter((field) => field.isChanged).map((field) => t(`field.${field.name}`));
				return preview.hasFailed ? t('ui.previewFailed') : names.length ? names.join(', ') : t('ui.noChanges');
			},
			agree() {
				this.answer(this.ready.map(({id}) => id));
				this.close();
			},
			close: () => closePanel(UpdatePanel),
		},
		template: `
			<psg-side-frame>
				<template #title>{{ t('ui.previewUpdate') }}</template>
				<template #default>
					<div class="psgZenodo psgZenodo--side">
						<p class="psgZenodo__muted">{{ t('ui.previewUpdateExplained') }}</p>
						<ul class="psgZenodo__tasks">
							<li v-for="record in records" :key="record.id">
								<span class="psgZenodo__title">{{ record.title }}</span> <span class="psgZenodo__meta">{{ record.submissionId }}</span>
								<span v-if="!previews[record.id]" class="psgZenodo__muted">{{ t('ui.comparing') }}</span>
								<template v-else>
									<p v-for="error in previews[record.id].errors" :key="error" class="psgZenodo__error">{{ t(error) }}</p>
									<details v-if="previews[record.id].hasChanges"><summary>{{ summary(previews[record.id]) }}</summary><psg-fields :preview="previews[record.id]"></psg-fields></details>
									<span v-else class="psgZenodo__muted">{{ summary(previews[record.id]) }}</span>
								</template>
							</li>
						</ul>
						<div class="psgZenodo__bar">
							<div class="psgZenodo__actions">
								<pkp-button is-primary :is-disabled="done < records.length || !ready.length" @click="agree">{{ t('ui.updateCount', {count: ready.length}) }}</pkp-button>
								<pkp-button @click="close">{{ t('ui.cancel') }}</pkp-button>
								<span class="psgZenodo__muted" role="status">{{ t('ui.compared', {done, total: records.length}) }}</span>
							</div>
						</div>
					</div>
				</template>
			</psg-side-frame>`,
	};

	const Records = {
		components: {Pager},
		mixins: [list('records'), picking('id', (record) => record.actions.includes('update'))],
		props: {can: Object},
		emits: ['open'],
		data: () => ({filters: {search: '', status: '', fileStatus: ''}}),
		methods: {
			...helpers,
			statuses: () => [
				'pending', 'draft_created', 'doi_reserved', 'doi_assigned', 'metadata_ready', 'files_ready', 'ready_to_publish', 'publishing',
				'published', 'doi_verification_pending', 'verified', 'synchronization_required', 'retry_scheduled', 'failed',
				'manual_review_required', 'cancelled', 'retracted',
			],
			async update() {
				const records = this.items.filter((record) => this.picked.includes(record.id));
				const ids = await new Promise((resolve) => openPanel(UpdatePanel, {records, answer: resolve}, () => resolve(null)));
				const result = ids && (await call('POST', 'records/update', {body: {ids, confirm: true}}));
				if (result) {
					notify(t('ui.batchQueued', {queued: result.queued, skipped: result.skipped}));
					this.$emit('open', 'queue', result.batchId);
				}
			},
		},
		template: `
			<form class="psgZenodo__filters" @submit.prevent="load()">
				<label>{{ t('ui.search') }} <input v-model="filters.search" type="search" /></label>
				<label>{{ t('ui.state') }} <select v-model="filters.status"><option value="">{{ t('ui.all') }}</option><option v-for="status in statuses()" :key="status" :value="status">{{ t('status.' + status) }}</option></select></label>
				<label>{{ t('ui.fileState') }} <select v-model="filters.fileStatus"><option value="">{{ t('ui.all') }}</option><option v-for="status in ['pending', 'verified', 'mismatch', 'changed', 'blocked']" :key="status" :value="status">{{ t('fileStatus.' + status) }}</option></select></label>
			</form>
			<pkp-spinner v-if="!items"></pkp-spinner>
			<p v-else-if="!items.length" class="psgZenodo__empty">{{ t('ui.noRecords') }}</p>
			<div v-else class="psgZenodo__scroll"><table class="psgZenodo__table">
				<thead><tr><th v-if="can.manage" scope="col"><input type="checkbox" :aria-label="t('ui.pickAll')" :disabled="!pickable.length" :checked="picked.length > 0 && picked.length === pickable.length" @change="pickAll" /></th><th scope="col">{{ t('ui.article') }}</th><th scope="col">{{ t('ui.doi') }}</th><th scope="col">{{ t('ui.zenodoRecord') }}</th><th scope="col">{{ t('ui.fileState') }}</th><th scope="col">{{ t('ui.state') }}</th><th scope="col">{{ t('ui.updatedAt') }}</th></tr></thead>
				<tbody><tr v-for="record in items" :key="record.id">
					<td v-if="can.manage"><input v-model="picked" type="checkbox" :value="record.id" :disabled="!pickable.includes(record.id)" :aria-label="record.title" /></td>
					<td><button type="button" class="psgZenodo__link" @click="showRecord(record.id, can, () => load(offset))">{{ record.title }}</button> <span class="psgZenodo__meta">{{ record.submissionId }} · {{ record.section }}</span></td>
					<td>{{ record.doi }} <span class="psgZenodo__meta">{{ t('provider.' + record.provider) }}</span></td>
					<td><a v-if="record.url" :href="record.url" target="_blank" rel="noopener">{{ record.recordId || record.draftId }}</a></td>
					<td><psg-state group="fileStatus" :value="record.fileStatus"></psg-state></td>
					<td><psg-state group="status" :value="record.status"></psg-state></td>
					<td>{{ date(record.updatedAt) }}</td>
				</tr></tbody>
			</table></div>
			<pager :total="total" :offset="offset" :count="count" @go="load"></pager>
			<div v-if="can.manage && items?.length" class="psgZenodo__actions psgZenodo__bar">
				<pkp-button is-primary :is-disabled="!picked.length" @click="update">{{ t('ui.updateSelected', {count: picked.length}) }}</pkp-button>
				<span class="psgZenodo__muted">{{ t('ui.updateSelectedExplained') }}</span>
			</div>`,
	};

	//
	// Published articles
	//

	const History = {
		components: {Pager},
		mixins: [list('history'), picking('submissionId')],
		props: {can: Object},
		emits: ['open'],
		data: () => ({
			filters: {search: '', year: '', volume: '', issueId: '', sectionId: '', provider: '', doiRegistered: '', deposit: '', fileStatus: '', lifecycle: '', versions: ''},
			issues: [],
			sections: [],
			plan: null,
			assignments: null,
			dois: {},
		}),
		computed: {
			runnable() {
				return (this.plan ?? []).filter((item) => item.operation && !item.errors.length);
			},
			/** Filters that are out of sight */
			moreCount() {
				return ['year', 'volume', 'doiRegistered', 'deposit', 'fileStatus', 'lifecycle', 'versions'].filter((name) => this.filters[name] !== '').length;
			},
			matches() {
				return (this.assignments ?? []).filter((item) => item.result === 'match');
			},
		},
		methods: {
			...helpers,
			onLoad(page) {
				this.issues = page.issues;
				this.sections = page.sections;
				this.picked = [];
				this.plan = null;
			},
			showContent: (submissionId) => preview(`history/${submissionId}/preview`),
			async preview() {
				this.busy = true;
				this.plan = (await call('POST', 'history/plan', {body: {ids: this.picked}}))?.items ?? null;
				this.busy = false;
			},
			async run(publish) {
				const count = this.runnable.length;
				const message = t(publish ? 'ui.confirm.batchPublish' : 'ui.confirm.batch', {count});
				if (!(await confirmAction(t('ui.runBatch'), message, t('ui.runBatch')))) {
					return;
				}
				this.finish(await call('POST', 'history/run', {body: {ids: this.runnable.map((item) => item.submissionId), publish, confirm: true}}));
			},
			finish(result) {
				if (result) {
					notify(t('ui.batchQueued', {queued: result.queued, skipped: result.skipped}));
					this.$emit('open', 'queue', result.batchId);
				}
			},
			async checkDois() {
				this.busy = true;
				for (let start = 0; start < this.picked.length; start += 20) {
					const result = await call('POST', 'history/checkDois', {body: {ids: this.picked.slice(start, start + 20)}});
					(result?.items ?? []).forEach((item) => (this.dois[item.submissionId] = item));
				}
				this.busy = false;
			},
			async readFile(event) {
				const [file] = event.target.files;
				event.target.value = '';
				if (file) {
					this.assignments = (await call('POST', 'history/import', {body: {csv: await file.text()}}))?.items ?? null;
				}
			},
			async runAssignments() {
				const recordIds = Object.fromEntries(this.matches.map((item) => [item.submissionId, item.zenodoRecordId]));
				this.finish(await call('POST', 'history/run', {body: {ids: this.matches.map((item) => item.submissionId), recordIds}}));
			},
			exportUrl() {
				return url('history/export', this.filters);
			},
		},
		template: `
			<p>{{ t('ui.historyExplained') }}</p>
			<form class="psgZenodo__filters" @submit.prevent="load()">
				<label>{{ t('ui.search') }} <input v-model="filters.search" type="search" /></label>
				<label>{{ t('ui.issue') }} <select v-model="filters.issueId"><option value="">{{ t('ui.all') }}</option><option v-for="issue in issues" :key="issue.id" :value="issue.id">{{ issue.title }}</option></select></label>
				<label>{{ t('ui.section') }} <select v-model="filters.sectionId"><option value="">{{ t('ui.all') }}</option><option v-for="section in sections" :key="section.id" :value="section.id">{{ section.title }}</option></select></label>
				<label>{{ t('ui.provider') }} <select v-model="filters.provider"><option value="">{{ t('ui.all') }}</option><option v-for="provider in ['crossref', 'zenodo', 'other', 'none']" :key="provider" :value="provider">{{ t('provider.' + provider) }}</option></select></label>
				<details class="psgZenodo__more">
					<summary>{{ moreCount ? t('ui.moreFiltersUsed', {count: moreCount}) : t('ui.moreFilters') }}</summary>
					<div class="psgZenodo__filters">
						<label>{{ t('ui.year') }} <input v-model="filters.year" type="number" min="1600" max="2100" /></label>
						<label>{{ t('ui.volume') }} <input v-model="filters.volume" type="number" min="0" /></label>
						<label>{{ t('ui.registration') }} <select v-model="filters.doiRegistered"><option value="">{{ t('ui.all') }}</option><option value="yes">{{ t('ui.registeredInOjs') }}</option><option value="no">{{ t('ui.notRegisteredInOjs') }}</option></select></label>
						<label>{{ t('ui.deposit') }} <select v-model="filters.deposit"><option value="">{{ t('ui.all') }}</option><option v-for="state in ['none', 'draft', 'published', 'problem']" :key="state" :value="state">{{ t('ui.deposit.' + state) }}</option></select></label>
						<label>{{ t('ui.fileState') }} <select v-model="filters.fileStatus"><option value="">{{ t('ui.all') }}</option><option v-for="status in ['verified', 'mismatch', 'changed', 'blocked']" :key="status" :value="status">{{ t('fileStatus.' + status) }}</option></select></label>
						<label>{{ t('ui.lifecycle') }} <select v-model="filters.lifecycle"><option value="">{{ t('ui.all') }}</option><option value="corrected">{{ t('lifecycle.corrected') }}</option><option value="retracted">{{ t('lifecycle.retracted') }}</option></select></label>
						<label>{{ t('ui.versions') }} <select v-model="filters.versions"><option value="">{{ t('ui.all') }}</option><option value="one">{{ t('ui.oneVersion') }}</option><option value="many">{{ t('ui.manyVersions') }}</option></select></label>
					</div>
				</details>
			</form>
			<details class="psgZenodo__more">
				<summary>{{ t('ui.csv') }}</summary>
				<div class="psgZenodo__actions">
					<pkp-button element="a" :href="exportUrl()" download>{{ t('ui.exportCsv') }}</pkp-button>
					<label v-if="can.manage" class="psgZenodo__upload">{{ t('ui.importCsv') }} <input type="file" accept=".csv,text/csv" @change="readFile" /></label>
				</div>
				<p class="psgZenodo__muted">{{ t('ui.csvExplained') }}</p>
			</details>

			<section v-if="assignments" class="psgZenodo__card" aria-live="polite">
				<h2>{{ t('ui.importPreview') }}</h2>
				<ul class="psgZenodo__list"><li v-for="item in assignments" :key="item.submissionId">{{ item.submissionId }} · {{ item.title }} → {{ item.zenodoRecordId }}: {{ t('plan.' + item.result) }}</li></ul>
				<div class="psgZenodo__actions"><pkp-button is-primary :is-disabled="!matches.length" @click="runAssignments">{{ t('ui.matchCount', {count: matches.length}) }}</pkp-button><pkp-button is-link @click="assignments = null">{{ t('ui.close') }}</pkp-button></div>
			</section>

			<section v-if="plan" class="psgZenodo__card" aria-live="polite">
				<h2>{{ t('ui.dryRun') }}</h2>
				<p>{{ t('ui.dryRunExplained', {count: runnable.length, total: plan.length}) }}</p>
				<div class="psgZenodo__scroll"><table class="psgZenodo__table">
					<thead><tr><th scope="col">{{ t('ui.article') }}</th><th scope="col">{{ t('ui.doi') }}</th><th scope="col">{{ t('ui.whatHappens') }}</th><th scope="col">{{ t('ui.files') }}</th><th scope="col">{{ t('ui.remarks') }}</th></tr></thead>
					<tbody><tr v-for="item in plan" :key="item.submissionId">
						<td><span class="psgZenodo__title">{{ item.title }}</span> <span class="psgZenodo__meta">{{ item.submissionId }}</span></td>
						<td>{{ item.doi }}</td>
						<td>{{ t('plan.' + item.reason) }} <button v-if="['prepare', 'update'].includes(item.operation)" type="button" class="psgZenodo__link" @click="showContent(item.submissionId)">{{ t('ui.previewContent') }}</button></td>
						<td><template v-if="item.files">{{ item.files }} ({{ size(item.size) }})</template></td>
						<td><span v-for="error in item.errors" :key="error" class="psgZenodo__error">{{ t(error) }} </span><span v-for="warning in item.warnings" :key="warning" class="psgZenodo__muted">{{ t(warning) }} </span></td>
					</tr></tbody>
				</table></div>
				<div class="psgZenodo__actions">
					<pkp-button is-primary :is-disabled="!runnable.length" @click="run(false)">{{ t('ui.runPrepare') }}</pkp-button>
					<pkp-button is-warnable :is-disabled="!runnable.some((item) => item.operation === 'prepare')" @click="run(true)">{{ t('ui.runPublish') }}</pkp-button>
					<pkp-button is-link @click="plan = null">{{ t('ui.close') }}</pkp-button>
				</div>
			</section>

			<pkp-spinner v-if="!items"></pkp-spinner>
			<p v-else-if="!items.length" class="psgZenodo__empty">{{ t('ui.noArticles') }}</p>
			<template v-else>
				<div class="psgZenodo__scroll"><table class="psgZenodo__table">
					<thead><tr><th scope="col"><input v-if="can.manage" type="checkbox" :aria-label="t('ui.pickAll')" :checked="picked.length > 0 && picked.length === items.length" @change="pickAll" /></th><th scope="col">{{ t('ui.article') }}</th><th scope="col">{{ t('ui.datePublished') }}</th><th scope="col">{{ t('ui.doi') }}</th><th scope="col">{{ t('ui.deposit') }}</th><th scope="col">{{ t('ui.fileState') }}</th></tr></thead>
					<tbody><tr v-for="item in items" :key="item.submissionId">
						<td><input v-if="can.manage" v-model="picked" type="checkbox" :value="item.submissionId" :aria-label="item.title" /></td>
						<td><span class="psgZenodo__title">{{ item.title }}</span> <span class="psgZenodo__meta">{{ item.submissionId }}</span> <psg-state v-if="item.lifecycle !== 'current'" group="lifecycle" :value="item.lifecycle"></psg-state></td>
						<td class="psgZenodo__date">{{ item.datePublished }}</td>
						<td>{{ item.doi }} <span class="psgZenodo__meta">{{ t('provider.' + item.provider) }}</span>
							<template v-if="dois[item.submissionId]"> <psg-state group="doiStatus" :value="dois[item.submissionId].result"></psg-state> {{ dois[item.submissionId].agency }}</template>
							<div v-for="conflict in item.conflicts" :key="conflict" class="psgZenodo__error">{{ t('conflict.' + conflict) }}</div></td>
						<td><template v-if="item.record"><button type="button" class="psgZenodo__link" @click="showRecord(item.record.id, can)"><psg-state group="status" :value="item.record.status"></psg-state></button></template></td>
						<td><psg-state v-if="item.record" group="fileStatus" :value="item.record.fileStatus"></psg-state></td>
					</tr></tbody>
				</table></div>
				<pager :total="total" :offset="offset" :count="count" @go="load"></pager>
				<div v-if="can.manage" class="psgZenodo__actions psgZenodo__bar">
					<pkp-button is-primary :is-disabled="!picked.length || busy" @click="preview">{{ t('ui.preview', {count: picked.length}) }}</pkp-button>
					<pkp-button :is-disabled="!picked.length || busy" @click="checkDois">{{ t('ui.checkDois') }}</pkp-button>
				</div>
			</template>`,
	};

	//
	// Queue, notices, tasks, audit log, diagnostics
	//

	const Queue = {
		components: {Pager},
		mixins: [list('jobs')],
		props: {can: Object, initialId: String},
		data() {
			return {filters: {status: this.initialId ? '' : 'active', batchId: this.initialId ?? ''}, timer: null};
		},
		beforeUnmount() {
			window.clearTimeout(this.timer);
		},
		methods: {
			...helpers,
			onLoad() {
				window.clearTimeout(this.timer);
				if (this.items.some((job) => ['queued', 'running'].includes(job.status))) {
					this.timer = window.setTimeout(() => this.load(this.offset), 6000);
				}
			},
			async act(job, action) {
				if (await call('POST', `jobs/${job.id}/${action}`)) {
					this.load(this.offset);
				}
			},
			async retryFailed() {
				const result = await call('POST', 'jobs/retryFailed', {body: {batchId: this.filters.batchId}});
				if (result) {
					notify(t('ui.retried', {count: result.count}));
					this.load();
				}
			},
		},
		template: `
			<form class="psgZenodo__filters" @submit.prevent="load()">
				<label>{{ t('ui.state') }} <select v-model="filters.status"><option value="">{{ t('ui.all') }}</option><option v-for="state in ['active', 'failed', 'done']" :key="state" :value="state">{{ t('ui.jobs.' + state) }}</option></select></label>
				<label>{{ t('ui.batch') }} <input v-model="filters.batchId" type="text" /></label>
				<pkp-button v-if="can.manage" @click="retryFailed">{{ t('ui.retryFailed') }}</pkp-button>
			</form>
			<pkp-spinner v-if="!items"></pkp-spinner>
			<p v-else-if="!items.length" class="psgZenodo__empty">{{ t('ui.noJobs') }}</p>
			<div v-else class="psgZenodo__scroll"><table class="psgZenodo__table">
				<thead><tr><th scope="col">{{ t('ui.job') }}</th><th scope="col">{{ t('ui.article') }}</th><th scope="col">{{ t('ui.state') }}</th><th scope="col">{{ t('ui.attempts') }}</th><th scope="col">{{ t('ui.remarks') }}</th><th scope="col"><span class="-screenReader">{{ t('ui.actions') }}</span></th></tr></thead>
				<tbody><tr v-for="job in items" :key="job.id">
					<td><span class="psgZenodo__title">{{ t('operation.' + job.operation) }}</span> <span class="psgZenodo__meta">{{ job.id }}, {{ date(job.createdAt) }}</span></td>
					<td><button type="button" class="psgZenodo__link" @click="showRecord(job.recordId, can, () => load(offset))">{{ job.title || job.submissionId }}</button> <span class="psgZenodo__meta">{{ job.submissionId }}</span></td>
					<td><psg-state group="jobStatus" :value="job.status"></psg-state></td>
					<td>{{ job.attempts }} / {{ job.maxAttempts }} <span v-if="job.status === 'retry_scheduled'" class="psgZenodo__muted">{{ date(job.nextAttemptAt) }}</span></td>
					<td>{{ job.error }}</td>
					<td><template v-if="can.manage"><pkp-button v-if="job.canRetry" size-variant="compact" @click="act(job, 'retry')">{{ t('ui.retry') }}</pkp-button> <pkp-button v-if="job.canCancel" size-variant="compact" is-warnable @click="act(job, 'cancel')">{{ t('ui.cancelJob') }}</pkp-button></template></td>
				</tr></tbody>
			</table></div>
			<pager :total="total" :offset="offset" :count="count" @go="load"></pager>`,
	};

	const Notices = {
		components: {Pager},
		mixins: [list('notices')],
		props: {can: Object},
		data: () => ({form: null, reasons: {}}),
		methods: {
			...helpers,
			types: () => [
				'metadata_correction', 'minor_correction', 'major_correction', 'new_version', 'correction_notice', 'retraction_notice',
				'expression_of_concern', 'withdrawal', 'republication',
			],
			start() {
				this.form = {submissionId: '', type: 'correction_notice', statement: '', effectiveAt: new Date().toISOString().slice(0, 10), noticeSubmissionId: '', noticeDoi: ''};
			},
			async save() {
				if (await call('POST', 'notices', {body: this.form})) {
					this.form = null;
					notify(t('ui.saved'));
					this.load();
				}
			},
			async withdraw(notice) {
				if (await call('POST', `notices/${notice.id}/withdraw`, {body: {reason: this.reasons[notice.id]}})) {
					this.load(this.offset);
				}
			},
		},
		template: `
			<p>{{ t('ui.noticesExplained') }}</p>
			<pkp-button v-if="can.manage && !form" is-primary @click="start">{{ t('ui.addNotice') }}</pkp-button>
			<form v-if="form" class="psgZenodo__form psgZenodo__card" @submit.prevent="save">
				<label>{{ t('ui.articleNumber') }} <input v-model="form.submissionId" type="number" min="1" required /></label>
				<label>{{ t('ui.noticeType') }} <select v-model="form.type"><option v-for="type in types()" :key="type" :value="type">{{ t('notice.' + type) }}</option></select></label>
				<label>{{ t('ui.effectiveAt') }} <input v-model="form.effectiveAt" type="date" required /></label>
				<label>{{ t('ui.statement') }} <textarea v-model="form.statement" rows="4" maxlength="5000"></textarea></label>
				<label>{{ t('ui.noticeArticle') }} <input v-model="form.noticeSubmissionId" type="number" min="1" /></label>
				<label>{{ t('ui.noticeDoi') }} <input v-model="form.noticeDoi" type="text" /></label>
				<div class="psgZenodo__actions"><pkp-button type="submit" is-primary>{{ t('ui.save') }}</pkp-button><pkp-button is-link @click="form = null">{{ t('ui.cancel') }}</pkp-button></div>
			</form>
			<pkp-spinner v-if="!items"></pkp-spinner>
			<p v-else-if="!items.length" class="psgZenodo__empty">{{ t('ui.noNotices') }}</p>
			<div v-else class="psgZenodo__scroll"><table class="psgZenodo__table">
				<thead><tr><th scope="col">{{ t('ui.effectiveAt') }}</th><th scope="col">{{ t('ui.noticeType') }}</th><th scope="col">{{ t('ui.article') }}</th><th scope="col">{{ t('ui.statement') }}</th><th scope="col">{{ t('ui.noticeDoi') }}</th><th scope="col"><span class="-screenReader">{{ t('ui.actions') }}</span></th></tr></thead>
				<tbody><tr v-for="notice in items" :key="notice.id">
					<td class="psgZenodo__date">{{ notice.effectiveAt }}</td>
					<td>{{ t('notice.' + notice.type) }} <span v-if="notice.status !== 'active'" class="psgZenodo__muted">{{ t('notice.withdrawn') }}</span></td>
					<td>{{ notice.title }} <span class="psgZenodo__meta">{{ notice.submissionId }}</span></td>
					<td>{{ notice.statement }}</td>
					<td>{{ notice.doi }}</td>
					<td><form v-if="can.manage && notice.status === 'active'" class="psgZenodo__inline" @submit.prevent="withdraw(notice)"><input v-model="reasons[notice.id]" type="text" required :placeholder="t('ui.reason')" :aria-label="t('ui.reason')" /><pkp-button type="submit" size-variant="compact">{{ t('ui.withdrawNotice') }}</pkp-button></form></td>
				</tr></tbody>
			</table></div>
			<pager :total="total" :offset="offset" :count="count" @go="load"></pager>`,
	};

	const Tasks = {
		components: {Pager},
		mixins: [list('tasks'), picking('id', (task) => task.status === 'open')],
		props: {can: Object},
		emits: ['changed'],
		data: () => ({filters: {status: 'open'}, resolution: ''}),
		methods: {
			...helpers,
			async close(ids) {
				this.busy = true;
				const result = await call('POST', 'tasks/close', {body: {ids, resolution: this.resolution}});
				this.busy = false;
				if (result) {
					this.resolution = '';
					notify(t('ui.tasksClosed', {count: result.closed}));
					this.load();
					this.$emit('changed');
				}
			},
		},
		template: `
			<p>{{ t('ui.tasksExplained') }}</p>
			<form class="psgZenodo__filters"><label>{{ t('ui.state') }} <select v-model="filters.status"><option value="open">{{ t('ui.tasks.open') }}</option><option value="done">{{ t('ui.tasks.done') }}</option></select></label></form>
			<pkp-spinner v-if="!items"></pkp-spinner>
			<p v-else-if="!items.length" class="psgZenodo__empty">{{ t('ui.noTasks') }}</p>
			<template v-else>
				<label v-if="can.manage && pickable.length" class="psgZenodo__check"><input type="checkbox" :checked="picked.length === pickable.length" @change="pickAll" /> {{ t('ui.pickAll') }}</label>
				<ul class="psgZenodo__tasks">
					<li v-for="task in items" :key="task.id" class="psgZenodo__task">
						<input v-if="can.manage && task.status === 'open'" v-model="picked" type="checkbox" :value="task.id" :aria-label="task.title || task.text" />
						<div>
							<button v-if="task.recordId" type="button" class="psgZenodo__link" @click="showRecord(task.recordId, can)">{{ task.title || task.submissionId }}</button>
							<span v-else class="psgZenodo__title">{{ task.title }}</span>
							<span class="psgZenodo__meta">{{ task.submissionId }} · {{ date(task.createdAt) }}</span>
							<p>{{ task.text }}</p>
							<p v-if="task.resolution" class="psgZenodo__muted">{{ task.resolution }}</p>
						</div>
						<pkp-button v-if="can.manage && task.status === 'open'" size-variant="compact" :is-disabled="busy" @click="close([task.id])">{{ t('ui.closeTask') }}</pkp-button>
					</li>
				</ul>
				<pager :total="total" :offset="offset" :count="count" @go="load"></pager>
				<form v-if="can.manage && pickable.length" class="psgZenodo__actions psgZenodo__bar" @submit.prevent="close(picked)">
					<pkp-button type="submit" is-primary :is-disabled="!picked.length || busy">{{ t('ui.closeSelected', {count: picked.length}) }}</pkp-button>
					<input v-model="resolution" type="text" maxlength="900" :placeholder="t('ui.noteOptional')" :aria-label="t('ui.noteOptional')" />
				</form>
			</template>`,
	};

	const Audit = {
		components: {Pager},
		mixins: [list('audit')],
		data: () => ({filters: {outcome: '', action: ''}}),
		methods: {...helpers, exportUrl: () => url('audit/export')},
		template: `
			<form class="psgZenodo__filters" @submit.prevent="load()">
				<label>{{ t('ui.outcome') }} <select v-model="filters.outcome"><option value="">{{ t('ui.all') }}</option><option v-for="outcome in ['success', 'refused', 'failure']" :key="outcome" :value="outcome">{{ t('outcome.' + outcome) }}</option></select></label>
				<label>{{ t('ui.auditAction') }} <input v-model="filters.action" type="text" /></label>
				<pkp-button element="a" :href="exportUrl()" download>{{ t('ui.exportCsv') }}</pkp-button>
			</form>
			<pkp-spinner v-if="!items"></pkp-spinner>
			<p v-else-if="!items.length" class="psgZenodo__empty">{{ t('ui.noEntries') }}</p>
			<div v-else class="psgZenodo__scroll"><table class="psgZenodo__table">
				<thead><tr><th scope="col">{{ t('ui.time') }}</th><th scope="col">{{ t('ui.user') }}</th><th scope="col">{{ t('ui.auditAction') }}</th><th scope="col">{{ t('ui.object') }}</th><th scope="col">{{ t('ui.outcome') }}</th><th scope="col">{{ t('ui.details') }}</th></tr></thead>
				<tbody><tr v-for="entry in items" :key="entry.id"><td>{{ date(entry.at) }}</td><td>{{ entry.user || t('ui.system') }}</td><td><code>{{ entry.action }}</code></td><td>{{ entry.object }}</td><td><psg-state group="outcome" :value="entry.outcome"></psg-state></td><td><code v-if="entry.detail">{{ JSON.stringify(entry.detail) }}</code></td></tr></tbody>
			</table></div>
			<pager :total="total" :offset="offset" :count="count" @go="load"></pager>`,
	};

	const Diagnostics = {
		data: () => ({checks: null}),
		async mounted() {
			this.checks = (await call('GET', 'diagnostics'))?.checks ?? [];
		},
		methods: helpers,
		template: `
			<pkp-spinner v-if="!checks"></pkp-spinner>
			<div v-else class="psgZenodo__scroll"><table class="psgZenodo__table">
				<thead><tr><th scope="col">{{ t('ui.check') }}</th><th scope="col">{{ t('ui.result') }}</th><th scope="col">{{ t('ui.details') }}</th></tr></thead>
				<tbody><tr v-for="check in checks" :key="check.check"><th scope="row">{{ t('check.' + check.check) }}</th><td><psg-state group="check.result" :value="check.result"></psg-state></td><td>{{ check.value }} <span v-if="check.result !== 'ok'" class="psgZenodo__muted">{{ t('check.help.' + check.check) }}</span></td></tr></tbody>
			</table></div>`,
	};

	//
	// The page
	//

	const PAGES = {
		dashboard: Dashboard, group: Group, records: Records, history: History, queue: Queue, notices: Notices, tasks: Tasks, routing: Policies, dateRouting: DatePolicies,
		connections: Connections, settings: SettingsForm, audit: Audit, diagnostics: Diagnostics,
	};

	/** The menu: what belongs together is behind one entry */
	const GROUPS = {
		dashboard: ['dashboard', 'group'], articles: ['records', 'history'], notices: ['notices'], work: ['tasks', 'queue'],
		setup: ['connections', 'routing', 'dateRouting', 'settings'], system: ['diagnostics', 'audit'],
	};

	const PsgZenodoAdmin = {
		data: () => ({page: 'dashboard', initialId: null, info: null, state: null, visit: 0}),
		computed: {
			component() {
				return PAGES[this.page];
			},
			groups() {
				return Object.entries(GROUPS).map(([name, pages]) => ({
					name,
					pages: pages.filter((page) => page !== 'group' || this.info?.can.administer),
					label: t((pages.length > 1 ? 'ui.group.' : 'ui.page.') + name),
				}));
			},
			group() {
				return this.groups.find(({name}) => GROUPS[name].includes(this.page));
			},
			/** What waits for a person */
			waiting() {
				return this.state ? this.state.counts.tasks + this.state.counts.failed : 0;
			},
			attributes() {
				const names = Object.keys(this.component.props ?? {});
				const all = {can: this.info.can, state: this.state, initialId: this.initialId ?? undefined, journalId: window.psgZenodo.journalId};
				return Object.fromEntries(Object.entries(all).filter(([name]) => names.includes(name)));
			},
		},
		mounted() {
			this.follow();
			window.addEventListener('hashchange', this.follow);
			this.loadInfo();
		},
		beforeUnmount() {
			window.removeEventListener('hashchange', this.follow);
		},
		methods: {
			...helpers,
			/** Links from mails and from the page of all journals name the page after a # */
			follow() {
				const wanted = window.location.hash.slice(1);
				if (PAGES[wanted]) {
					this.page = wanted;
					this.initialId = null;
				}
			},
			async loadInfo() {
				[this.info] = await Promise.all([call('GET', 'settings'), this.loadState()]);
			},
			async loadState() {
				this.state = (await call('GET', 'dashboard')) ?? this.state;
			},
			open(page, id = null) {
				this.loadState();
				this.page = page;
				this.initialId = id;
				this.visit++;
				window.history.replaceState(null, '', `#${page}`);
			},
		},
		template: `
			<div class="psgZenodo">
				<header class="psgZenodo__header">
					<h1 class="app__pageHeading">{{ t('ui.title') }}</h1>
					<p v-if="info" class="psgZenodo__environment" :class="'psgZenodo__environment--' + info.environment">{{ t('ui.environmentBanner.' + info.environment) }}</p>
				</header>
				<nav class="psgZenodo__nav" :aria-label="t('ui.title')">
					<button v-for="entry in groups" :key="entry.name" type="button" :aria-current="entry === group ? 'true' : undefined" @click="open(entry.pages[0])">{{ entry.label }}<span v-if="entry.name === 'work' && waiting" class="psgZenodo__badge">{{ waiting }}</span></button>
				</nav>
				<nav v-if="group.pages.length > 1" class="psgZenodo__subnav" :aria-label="group.label">
					<button v-for="name in group.pages" :key="name" type="button" :aria-current="name === page ? 'page' : undefined" @click="open(name)">{{ t('ui.page.' + name) }}</button>
				</nav>
				<div v-if="info && state" class="psgZenodo__page" :class="{'psgZenodo__page--open': ['dashboard', 'connections'].includes(page)}">
					<component :is="component" :key="page + visit" v-bind="attributes" @open="open" @changed="loadInfo"></component>
				</div>
				<pkp-spinner v-else></pkp-spinner>
			</div>`,
	};

	// Vue warns about listeners that a page does not declare
	Object.values(PAGES).forEach((component) => {
		component.emits = [...new Set([...(component.emits ?? []), 'open', 'changed'])];
	});

	window.pkp.registry.registerComponent('PsgZenodoAdmin', PsgZenodoAdmin);
})();
