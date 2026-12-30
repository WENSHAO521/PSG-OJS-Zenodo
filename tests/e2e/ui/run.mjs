/**
 * @file plugins/generic/psgZenodo/tests/e2e/ui/run.mjs
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Uses the plugin's pages as a person would. Started by UiTest.php, which makes the journal and its articles.
 */
import assert from 'node:assert/strict';
import {open} from './browser.mjs';
import {editByHand} from './zenodo.mjs';

const {journal, user, pass, draftId, publishedId, sectionId, zenodo, locale = 'en', part} = JSON.parse(process.argv[2]);

/** The browser page and the things a person does on it */
async function visit(path) {
	const page = await open(journal, path, {user, pass, locale});
	const {d, w, text, until} = page;
	const find = (selector, label, root = d) => [...root.querySelectorAll(selector)].find((element) => !label || text(element) === label);
	return {
		...page,
		find,
		press: async (label, root) => (await until(() => {
			const button = find('button, a', label, root?.() ?? d);
			return button && !button.disabled && button;
		})).click(),
		choose(select, value) {
			select.value = value;
			select.dispatchEvent(new w.Event('change', {bubbles: true}));
		},
		type(input, value) {
			input.value = value;
			input.dispatchEvent(new w.Event('input', {bubbles: true}));
		},
		check(input) {
			input.click();
		},
		/** Go to one of the plugin's pages by the names in its menu */
		tab: async (group, label) => {
			(await until(() => find('.psgZenodo__nav button', group))).click();
			(await until(() => find('.psgZenodo__subnav button', label))).click();
		},
		submit(form) {
			form.dispatchEvent(new w.Event('submit', {bubbles: true, cancelable: true}));
		},
	};
}

const isUntranslated = (content) => content.match(/##[\w.]+##|\bplugins\.generic\.\w+|\b(ui|status|setting|setup|plan|conflict|action|check|gate|provider|operation|jobStatus)\.[a-z]\w+/g);

const parts = {
	/** Every page opens, without an error or a text that is missing */
	async pages() {
		const page = await visit('psgZenodo');
		const {d, text, until} = page;
		await until(() => d.querySelector('.psgZenodo__nav button'));
		const seen = [];
		const look = async (tab) => {
			tab.click();
			await until(() => tab.hasAttribute('aria-current') && d.querySelector('.psgZenodo__page') && !d.querySelector('.psgZenodo__page .pkpSpinner') && text(d.querySelector('.psgZenodo__page')).length > 20);
			seen.push(text(tab));
			const content = text(d.querySelector('.psgZenodo'));
			assert.equal(isUntranslated(content), null, `${text(tab)}: ${content}`);
			for (const date of d.querySelectorAll('.psgZenodo__date-text')) {
				assert.equal(date.placeholder, 'YYYY-MM-DD', 'The date format stays the same in every language');
				assert.ok(date.getAttribute('aria-label'));
				const picker = date.closest('.psgZenodo__date-control').querySelector('input[type="date"]');
				assert.ok(picker.getAttribute('aria-label') && !isUntranslated(picker.getAttribute('aria-label')));
			}
			for (const input of d.querySelectorAll('.psgZenodo__page input, .psgZenodo__page select, .psgZenodo__page textarea')) {
				assert.ok(input.closest('label') || input.getAttribute('aria-label') || d.querySelector(`label[for="${input.id}"]`), `${text(tab)}: a field without a label: ${input.outerHTML.slice(0, 200)}`);
			}
		};
		for (const group of [...d.querySelectorAll('.psgZenodo__nav button')]) {
			await look(group);
			for (const tab of [...d.querySelectorAll('.psgZenodo__subnav button')]) {
				await look(tab);
			}
		}
		assert.equal(seen.length, 6 + 12, `Six entries, and five of them have twelve pages: ${seen}`);
		assert.deepEqual(page.errors, []);
	},

	/** Give a section to Zenodo, change a setting, and find both again */
	async settings() {
		let page = await visit('psgZenodo');
		await page.tab('Settings', 'DOI channels');
		const row = () => [...page.d.querySelectorAll('.psgZenodo__page tr')].find((tr) => page.text(tr).startsWith('News'));
		await page.until(row);
		const other = () => [...page.d.querySelectorAll('.psgZenodo__page tr')].find((tr) => page.text(tr).startsWith('Journal'));
		const [route, mode] = row().querySelectorAll('select');
		page.choose(route, 'zenodo');
		page.choose(mode, 'assisted');
		page.choose(other().querySelector('select'), 'crossref');
		await page.until(() => page.text().includes('2 not saved yet'));
		// One button saves every row that was changed
		await page.press('Save all');
		await page.until(() => /Zenodo\s+Section/.test(page.text(row())) && /Crossref\s+Journal/.test(page.text(other())));
		assert.ok(!page.text().includes('not saved yet'));
		assert.equal(page.d.querySelectorAll('.psgZenodo__date-text').length, 0, 'Ordinary DOI channels do not show date settings');
		await page.tab('Settings', 'Date routing');
		await page.until(() => row()?.querySelector('.psgZenodo__date-text'));
		const dateInput = () => row().querySelector('.psgZenodo__date-text');
		const datePicker = () => row().querySelector('input[type="date"]');
		assert.equal(dateInput().placeholder, 'YYYY-MM-DD');
		assert.ok(dateInput().closest('label').querySelector('.-screenReader'), 'The repeated date label is visually hidden');
		assert.equal(dateInput().getAttribute('aria-label'), 'Effective date: News (YYYY-MM-DD)');
		assert.match(datePicker().getAttribute('aria-label'), /Choose effective date/);
		page.type(dateInput(), '2027-02-30');
		await page.until(() => dateInput().getAttribute('aria-invalid') === 'true' && page.find('button', 'Save all').disabled);
		page.type(dateInput(), '2027-01-02');
		await page.until(() => datePicker().value === '2027-01-02' && dateInput().getAttribute('aria-invalid') === 'false');
		// Selecting the same kind of date in the native calendar updates the ISO text, not the browser locale.
		page.type(datePicker(), '2027-01-01');
		await page.until(() => dateInput().value === '2027-01-01');
		await page.until(() => row().querySelector('.psgZenodo__date-policy select'));
		page.choose(row().querySelector('.psgZenodo__date-policy select'), 'crossref');
		await page.press('Save all');
		await page.until(() => !page.text().includes('not saved yet'));
		await page.tab('Settings', 'DOI channels');
		await page.until(() => row() && page.text(row()).includes('Date rule configured'));
		assert.equal(row().querySelectorAll('select')[0].value, 'zenodo');
		assert.equal(row().querySelectorAll('select')[1].value, 'assisted');
		page.choose(row().querySelectorAll('select')[1], 'manual');
		await page.press('Save all');
		await page.until(() => !page.text().includes('not saved yet'));
		await page.tab('Settings', 'Date routing');
		await page.until(() => row() && dateInput()?.value === '2027-01-01');
		assert.equal(row().querySelector('.psgZenodo__date-policy select').value, 'crossref');
		assert.equal(datePicker().value, '2027-01-01');
		// Restore the original fixture so the remaining publication tests keep their old route.
		page.type(dateInput(), '');
		await page.press('Save all');
		await page.until(() => !page.text().includes('not saved yet'));
		await page.tab('Settings', 'DOI channels');
		await page.until(() => row()?.querySelectorAll('select').length === 2 && !page.text(row()).includes('Date rule configured'));
		assert.equal(row().querySelectorAll('select')[0].value, 'zenodo');
		assert.equal(row().querySelectorAll('select')[1].value, 'manual');
		await page.tab('Settings', 'General settings');
		await page.until(() => page.find('label', 'Deposit the JATS XML too'));
		page.check(page.find('label', 'Deposit the JATS XML too').querySelector('input'));
		page.submit(page.d.querySelector('.psgZenodo__page form'));
		await page.until(() => page.text().includes('Saved.'));
		assert.deepEqual(page.errors, []);

		page = await visit('psgZenodo');
		await page.tab('Settings', 'General settings');
		const box = await page.until(() => page.find('label', 'Deposit the JATS XML too')?.querySelector('input'));
		assert.equal(box.checked, true);
	},

	/** Look at the preview for an older article, start it, and find its job */
	async history() {
		const page = await visit('psgZenodo');
		await page.tab('Articles', 'Published articles');
		const row = await page.until(() => [...page.d.querySelectorAll('.psgZenodo__page tbody tr')].find((tr) => tr.querySelector('input[type=checkbox]')?.value === String(publishedId)));
		assert.ok(!page.text(row).includes('#') && page.text(row).includes(String(publishedId)), 'The number that OJS gives an article is there as it is');
		page.check(row.querySelector('input[type=checkbox]'));
		await page.press('Preview (1)');
		await page.until(() => page.text().includes('Preview: nothing has been changed'));
		assert.match(page.text(), /Create an additional record that keeps the article's DOI\. No new DOI\./);
		await page.press('Start, without publishing');
		const dialog = await page.until(() => page.find('[role=dialog]'));
		assert.match(page.text(dialog), /Drafts are prepared and nothing is published/);
		await page.press('Start', () => page.find('[role=dialog]'));
		await page.until(() => page.text().includes('1 in the queue, 0 left out.'));
		// The queue opens by itself, with the jobs of this batch
		await page.until(() => /Prepare record/.test(page.text(page.d.querySelector('.psgZenodo__page'))));
		assert.deepEqual(page.errors, []);
	},

	/** Publish a record, look at it in the panel from the side, and see that an update would change nothing */
	async records() {
		const page = await visit('psgZenodo');
		const {d, text, until, find} = page;
		const panel = (title) => until(() => [...d.querySelectorAll('[role=dialog]')].find((dialog) => text(dialog).includes(title)));
		const content = () => text(d.querySelector('.psgZenodo__page'));
		await page.tab('Articles', 'Published articles');
		await page.check(await until(() => d.querySelector(`.psgZenodo__page tbody input[value="${publishedId}"]`)));
		await page.press('Preview (1)');
		await page.press('Show content');
		let side = await panel('Show content');
		await until(() => /Title .+ Authors .+ Abstract .+ Publication date/.test(text(side)));
		assert.match(text(side), /\.pdf \d/, 'The files are named with their sizes');
		assert.equal(find('button', 'Publish on Zenodo', side), undefined, 'This is only for looking');
		find('button', 'Close', side).click();
		await until(() => !d.querySelector('.psgZenodo--side'));

		await page.press('Start and publish');
		await page.press('Start', () => find('[role=dialog]'));
		await until(() => /Publish record/.test(content()));
		// The list is there still when the panel closes, and a filter takes effect without a button
		await until(() => {
			const select = d.querySelector('.psgZenodo__filters select');
			if (!/Done/.test(content())) {
				page.choose(select, select.value === 'done' ? '' : 'done');
			}
			return /Publish record.+Done/.test(content());
		}, 40000, 1500);

		await page.tab('Articles', 'Records');
		const box = await until(() => d.querySelector('.psgZenodo__page tbody input[type=checkbox]:not([disabled])'));
		page.check(box);
		await page.press('Update metadata (1)');
		side = await panel('What will change on Zenodo');
		await until(() => /Zenodo already shows what OJS has/.test(text(side)) && /1 of 1 compared/.test(text(side)));
		assert.ok(find('button', 'Update 0 records', side).disabled);
		find('button', 'Cancel', side).click();
		await until(() => !d.querySelector('.psgZenodo--side'));

		d.querySelector('.psgZenodo__page tbody .psgZenodo__link').click();
		side = await until(() => d.querySelector('.psgZenodo--side dl')?.closest('[role=dialog]'));
		// OJS's own head of the panel can lack a text
		const own = (dialog) => text(dialog.querySelector('.psgZenodo--side'));
		assert.equal(isUntranslated(own(side)), null, own(side));
		await page.press('Update metadata', () => side);
		const second = await panel('What will change on Zenodo');
		await until(() => /Zenodo already shows what OJS has/.test(text(second)));
		assert.ok(find('button', 'Update metadata', second).disabled, 'There is nothing to send');
		assert.equal(isUntranslated(own(second)), null, own(second));
		find('button', 'Cancel', second).click();
		await until(() => d.querySelectorAll('.psgZenodo--side').length === 1);
		find('button', 'Close', side).click();
		await until(() => !d.querySelector('.psgZenodo--side'));

		// Someone changes the record on Zenodo. The update names what it takes away, and takes it away.
		await editByHand(...zenodo, d.querySelector('.psgZenodo__page tbody a[href*="/records/"]').href.split('/').pop());
		await page.press('Update metadata (1)');
		side = await panel('What will change on Zenodo');
		await until(() => /Title, Publisher, Keywords/.test(text(side)));
		assert.match(text(side), /PSG Panorama Scholarly Group/);
		assert.match(text(side), /added on Zenodo/);
		await page.press('Update 1 records', () => side);
		await until(() => text().includes('1 in the queue, 0 left out.') && /Update metadata/.test(content()));
		assert.deepEqual(page.errors, []);
	},

	/** Close one task, then the others together, without a word about them */
	async tasks() {
		const page = await visit('psgZenodo');
		const {d, text, until, find} = page;
		await page.tab('To do', 'Tasks');
		const boxes = () => [...d.querySelectorAll('.psgZenodo__task input[type=checkbox]')];
		await until(() => boxes().length === 3);
		await page.press('Close', () => d.querySelector('.psgZenodo__task'));
		await until(() => text().includes('1 closed.') && boxes().length === 2);
		page.check(find('label', 'Choose all on this page').querySelector('input'));
		await until(() => find('button', 'Close selected (2)'));
		page.submit(d.querySelector('.psgZenodo__bar'));
		await until(() => text().includes('There are no tasks.'));
		page.choose(d.querySelector('.psgZenodo__filters select'), 'done');
		await until(() => d.querySelectorAll('.psgZenodo__task').length === 3 && boxes().length === 0);
		assert.deepEqual(page.errors, []);
	},

	/** Reserve a DOI in the editorial workflow and give it up again */
	async workflow() {
		const page = await visit(`dashboard/editorial?workflowSubmissionId=${draftId}`);
		const link = await page.until(() => [...page.d.querySelectorAll('a, button')].find((element) => page.text(element) === 'Zenodo' && !/psgZenodo$/.test(element.href || '')));
		link.click();
		const panel = await page.until(() => page.d.querySelector('.psgZenodo--panel dl')?.closest('.psgZenodo--panel'));
		assert.match(page.text(panel), /None yet/);
		// Zenodo is busy at first: the panel keeps looking until the job that waits for its next try is done
		const {fetch, setTimeout: wait} = page.w;
		const waits = [];
		let isBusy = true;
		page.w.setTimeout = (work, time, ...rest) => wait.call(page.w, work, time === 20000 ? (waits.push(time), (isBusy = false), 50) : time, ...rest);
		const sent = [];
		page.w.fetch = async (address, options) => {
			sent.push(options?.method === 'POST' ? options.body : String(address));
			const response = await fetch(address, options);
			if (!isBusy || !String(address).includes('/submissions/')) {
				return response;
			}
			const state = await response.json();
			return {ok: response.ok, status: response.status, json: async () => (state.job ? {...state, job: {...state.job, status: 'retry_scheduled'}} : state)};
		};
		await page.press('Reserve DOI', () => panel);
		await page.until(() => waits.length && sent.length > 1, 10000);
		assert.match(sent[0], /"publicationId":\d+/, 'The action is about the version that the page shows');
		assert.match(sent[1], /submissions\/\d+\?publicationId=\d+/);
		// The number shows a moment before the job is done, so this waits for the end of it
		await page.until(() => /DOI reserved and in OJS/.test(page.text(panel)), 25000);
		assert.match(page.text(panel), /10\.5072\/zenodo\.\d+/);
		assert.match(page.text(panel), /DOI registered Not done/, 'A reservation is not shown as a registration');
		assert.equal(panel.querySelector('a[href^="https://doi.org/"]'), null, 'A reserved DOI is not a link');
		await page.press('Cancel reservation', () => panel);
		await page.until(() => page.find('[role=dialog]', undefined) && page.text().includes('The test draft on Zenodo Sandbox is deleted.'));
		const dialogs = [...page.d.querySelectorAll('[role=dialog]')];
		await page.press('Cancel reservation', () => dialogs.find((dialog) => page.text(dialog).includes('The test draft')) );
		await page.until(() => /State Cancelled/.test(page.text(panel)), 25000);
		assert.deepEqual(page.errors, []);
	},
};

await parts[part]();
process.exit(0);
