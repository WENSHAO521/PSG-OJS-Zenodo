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

const {journal, user, pass, draftId, publishedId, sectionId, locale = 'en', part} = JSON.parse(process.argv[2]);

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
		assert.equal(seen.length, 6 + 9, `Six entries, and four of them have nine pages: ${seen}`);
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

	/** Reserve a DOI in the editorial workflow and give it up again */
	async workflow() {
		const page = await visit(`dashboard/editorial?workflowSubmissionId=${draftId}`);
		const link = await page.until(() => [...page.d.querySelectorAll('a, button')].find((element) => page.text(element) === 'Zenodo' && !/psgZenodo$/.test(element.href || '')));
		link.click();
		const panel = await page.until(() => page.d.querySelector('.psgZenodo--panel dl')?.closest('.psgZenodo--panel'));
		assert.match(page.text(panel), /None yet/);
		await page.press('Reserve DOI', () => panel);
		await page.until(() => /10\.5072\/zenodo\.\d+/.test(page.text(panel)), 25000);
		assert.match(page.text(panel), /DOI reserved and in OJS/);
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
