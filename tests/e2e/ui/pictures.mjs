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
for (let index = 0; index < (await tabs.count()); index++) {
	await tabs.nth(index).click();
	await page.waitForTimeout(1200);
	await page.locator('.psgZenodo').first().screenshot({path: `${folder}/part-${String(index + 1).padStart(2, '0')}.png`});
	await page.screenshot({path: `${folder}/admin-${String(index + 1).padStart(2, '0')}.png`, fullPage: true});
	// Nothing may be wider than the page, except tables, which scroll by themselves
	const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
	if (overflow > 1) {
		problems.push(`Page ${index + 1} is ${overflow} pixels too wide`);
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
