/**
 * @file plugins/generic/psgZenodo/tests/e2e/ui/pictures.mjs
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Takes pictures of the plugin's pages in Chrome, for a person to look at. Started by UiTest.php in the CI.
 */
import {mkdirSync} from 'node:fs';
import {chromium} from 'playwright-core';
import {crowded} from './spacing.mjs';
import {editByHand} from './zenodo.mjs';

const {journal, user, pass, draftId, publishedId, zenodo, locale, labels} = JSON.parse(process.argv[2]);
const base = `${process.env.PSG_E2E_URL}/index.php/${journal}/${locale}`;
const folder = `${process.env.PSG_PICTURES}/${locale}`;
mkdirSync(folder, {recursive: true});

const browser = await chromium.launch({channel: 'chrome'});
const page = await browser.newPage({viewport: {width: 1400, height: 900}});
const problems = [];
page.on('pageerror', (error) => problems.push(error.message));
await page.goto(`${base}/login`);
await page.fill('#username', user);
await page.fill('#password', pass);
await Promise.all([page.waitForNavigation(), page.press('#password', 'Enter')]);

await page.goto(`${base}/psgZenodo`);
const tabs = page.locator('.psgZenodo__nav button');
await tabs.first().waitFor();
// What an administrator sees more of is known then
await page.locator('.psgZenodo__environment').waitFor();
// Zenodo's icon is in the menu, and only there
const icons = await page.evaluate(() => [...document.querySelectorAll('a > span:first-child')].filter((span) => getComputedStyle(span).backgroundImage.includes('zenodo-icon.svg')).map((span) => span.parentElement.textContent.trim()));
if (icons.join() !== 'Zenodo' || !(await page.request.get(`${process.env.PSG_E2E_URL}/plugins/generic/psgZenodo/images/zenodo-icon.svg`)).ok()) {
	problems.push(`Zenodo's icon is at: ${icons.join() || 'no entry'}`);
}
let number = 0;
async function picture() {
	number++;
	await page.waitForTimeout(1200);
	const name = String(number).padStart(2, '0');
	await page.locator('.psgZenodo').first().screenshot({path: `${folder}/part-${name}.png`});
	await page.screenshot({path: `${folder}/admin-${name}.png`, fullPage: true});
	// Nothing may be wider than the page, except tables, which scroll by themselves
	const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
	if (overflow > 1) {
		problems.push(`Page ${number} is ${overflow} pixels too wide`);
	}
}
for (let index = 0; index < (await tabs.count()); index++) {
	await tabs.nth(index).click();
	const pages = page.locator('.psgZenodo__subnav button');
	const count = await pages.count();
	for (let second = 0; second < Math.max(count, 1); second++) {
		if (count) {
			await pages.nth(second).click();
		}
		await picture();
		const bar = page.locator('.psgZenodo__bar');
		const dateFields = page.locator('.psgZenodo__date-text:enabled');
		const rows = page.locator('.psgZenodo__table select:enabled');
		if (await dateFields.count()) {
			// The optional date page is separate. Capture a filled date and its previous route in Chrome.
			const dateField = dateFields.nth(Math.min(2, (await dateFields.count()) - 1));
			await dateField.fill('2027-01-02');
			const dateRow = dateField.locator('xpath=ancestor::tr');
			const native = dateRow.locator('input[type=date]');
			if (await native.inputValue() !== '2027-01-02' || await dateField.getAttribute('placeholder') !== 'YYYY-MM-DD') {
				problems.push('ISO text and native date selection are not synchronized');
			}
			await native.fill('2027-01-01');
			if (await dateField.inputValue() !== '2027-01-01') {
				problems.push('Native date selection did not update the ISO text');
			}
			await dateRow.locator('select').selectOption('crossref');
			if (!(await page.request.get(`${process.env.PSG_E2E_URL}/plugins/generic/psgZenodo/images/calendar.svg`)).ok()) {
				problems.push('The calendar icon is missing from the installed plugin');
			}
			await page.screenshot({path: `${folder}/date-routing.png`, fullPage: true});
			await bar.locator('button').nth(1).click();
		} else if (await rows.count()) {
			// The button for all rows is in view before the end of the table is, and says how much is not saved
			await rows.nth(0).selectOption('crossref');
			await rows.nth(2).selectOption('zenodo');
			await page.setViewportSize({width: 1400, height: 560});
			await page.evaluate(() => window.scrollTo(0, 0));
			await page.waitForTimeout(400);
			const box = await bar.boundingBox();
			if (!box || box.y + box.height > 561) {
				problems.push(`The button that saves all rows is out of view: ${JSON.stringify(box)}`);
			}
			await page.screenshot({path: `${folder}/save-all.png`});
			await page.setViewportSize({width: 1400, height: 900});
			await bar.locator('button').nth(1).click();
		}
	}
}

await page.goto(`${base}/dashboard/editorial?workflowSubmissionId=${draftId}`);
await page.getByRole('link', {name: 'Zenodo', exact: true}).or(page.getByRole('button', {name: 'Zenodo', exact: true})).last().click();
await page.locator('.psgZenodo--panel dl').waitFor();
await page.getByRole('button', {name: labels.reserve, exact: true}).click();
await page.getByText(labels.reserved, {exact: true}).first().waitFor({timeout: 30000});
await page.locator('.psgZenodo--panel').screenshot({path: `${folder}/part-workflow.png`});
problems.push(...(await crowded(page.locator('.psgZenodo--panel'))));
await page.screenshot({path: `${folder}/workflow.png`});
await page.getByRole('button', {name: labels.cancel, exact: true}).click();
await page.waitForTimeout(800);
await page.screenshot({path: `${folder}/confirm.png`});

// What would be published, from the side and with the list still in view
const press = (name, root = page) => root.getByRole('button', {name, exact: true}).last().click();
const side = page.locator('.psgZenodo--side').last();
await page.goto(`${base}/psgZenodo#history`);
await page.locator(`.psgZenodo__table input[value="${publishedId}"]`).check();
await press(labels.preview);
await press(labels.content);
await side.locator('dl').first().waitFor();
await page.waitForTimeout(800);
await page.screenshot({path: `${folder}/preview.png`});
problems.push(...(await crowded(side)));
const box = await side.boundingBox();
if (box.x < 250) {
	problems.push(`The panel from the side covers the list: ${JSON.stringify(box)}`);
}
await page.keyboard.press('Escape');
await side.waitFor({state: 'detached'});
await press(labels.publish);
await press(labels.start);

// What an update would change after somebody edited the record on Zenodo
await page.goto(`${base}/psgZenodo#records`);
const link = page.locator('.psgZenodo__table a[href*="/records/"]').first();
for (let round = 0; round < 30 && !(await link.count()); round++) {
	await page.waitForTimeout(1500);
	await page.reload();
	await page.locator('.psgZenodo__table').waitFor();
}
await editByHand(...zenodo, (await link.getAttribute('href')).split('/').pop());
await page.locator('.psgZenodo__table tr:has(a[href*="/records/"]) .psgZenodo__link').first().click();
await page.locator('.psgZenodo__facts--wide').waitFor();
await page.waitForTimeout(800);
await page.screenshot({path: `${folder}/record.png`});
problems.push(...(await crowded(side)));
await press(labels.update, side);
await page.locator('.psgZenodo__table--compare').waitFor();
await page.waitForTimeout(800);
await page.screenshot({path: `${folder}/changes.png`});
problems.push(...(await crowded(side)));

await page.setViewportSize({width: 390, height: 844});
await page.goto(`${base}/psgZenodo`);
await tabs.first().waitFor();
await page.waitForTimeout(1200);
await page.screenshot({path: `${folder}/phone.png`, fullPage: true});
await page.goto(`${base}/article/view/${publishedId}`);
await page.screenshot({path: `${folder}/article.png`, fullPage: true});
await browser.close();
if (problems.length) {
	console.error(problems.join('\n'));
	process.exit(1);
}
