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

const {journal, user, pass, draftId, publishedId, locale, labels} = JSON.parse(process.argv[2]);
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
		if (await bar.count()) {
			// The button for all rows is in view before the end of the table is, and says how much is not saved
			const rows = page.locator('.psgZenodo__table select:enabled');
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
await page.screenshot({path: `${folder}/workflow.png`});
await page.getByRole('button', {name: labels.cancel, exact: true}).click();
await page.waitForTimeout(800);
await page.screenshot({path: `${folder}/confirm.png`});

await page.goto(`${base}/psgZenodo#records`);
await page.locator('.psgZenodo__table .psgZenodo__link').first().click();
await page.locator('.psgZenodo__facts--wide').waitFor();
await page.waitForTimeout(600);
await page.screenshot({path: `${folder}/record.png`, fullPage: true});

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
