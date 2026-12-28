/**
 * @file plugins/generic/psgZenodo/tests/e2e/ui/spacing.mjs
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Measures in Chrome whether two blocks of a page stick together: on every page as it is, with everything
 *   opened, and with nothing to list. Started by UiTest.php in the CI.
 */
import {mkdirSync} from 'node:fs';
import {pathToFileURL} from 'node:url';
import {chromium} from 'playwright-core';

/** The least number of pixels under or over a button or a field, and under or over a block with a colored back */
const LEAST = {control: 8, block: 12};

/** Pairs of blocks, one under the other, with less space between them than that */
export function crowded(root) {
	return root.evaluate((element, least) => {
		const seen = (node) => {
			const box = node.getBoundingClientRect();
			return box.width > 2 && box.height > 2 && node.checkVisibility({visibilityProperty: true});
		};
		const isControl = (node) => node.matches('button, a.pkpButton, input, select, textarea');
		const hasBack = (node) => isControl(node) || !['transparent', 'rgba(0, 0, 0, 0)'].includes(getComputedStyle(node).backgroundColor);
		// What is inside of these belongs together and has a rhythm of its own
		const together = 'label, li, nav, table, dl, .psgZenodo__nav, .psgZenodo__subnav, .psgZenodo__state, .psgZenodo__badge';
		// The bar that stays in view lies over the page. Here it is measured where it belongs.
		const bars = [...element.querySelectorAll('.psgZenodo__bar')];
		bars.forEach((bar) => (bar.style.position = 'static'));
		const blocks = [...element.querySelectorAll('p, h2, h3, ul, ol, dl, table, summary, label, form, section, div, button, a.pkpButton, input, select, textarea')]
			.filter((node) => seen(node) && !node.parentElement.closest(together))
			.filter((node) => hasBack(node) || node.matches('p, h2, h3, ul, ol, dl, table, summary, label'))
			.map((node) => ({node, box: node.getBoundingClientRect(), back: hasBack(node), isBlock: hasBack(node) && !isControl(node)}));
		const name = ({node}) => `${node.tagName.toLowerCase()}${[...node.classList].filter((one) => one.startsWith('psgZenodo__')).map((one) => '.' + one).join('')} "${node.textContent.trim().replace(/\s+/g, ' ').slice(0, 30)}"`;
		const found = [];
		for (const above of blocks) {
			for (const below of blocks) {
				const space = below.box.top - above.box.bottom;
				const isBeside = above.box.right <= below.box.left || below.box.right <= above.box.left;
				if (above !== below && (above.back || below.back) && !isBeside && space > -1 && space < (above.isBlock || below.isBlock ? least.block : least.control) - 0.5
					&& !above.node.contains(below.node) && !below.node.contains(above.node)) {
					found.push(`${name(above)} and ${name(below)}: ${Math.round(space * 10) / 10} pixels`);
				}
			}
		}
		bars.forEach((bar) => (bar.style.position = ''));
		return found;
	}, LEAST);
}

async function main() {
	const {journal, user, pass, locale} = JSON.parse(process.argv[2]);
	const base = `${process.env.PSG_E2E_URL}/index.php/${journal}/${locale}`;
	const folder = `${process.env.PSG_PICTURES}/${locale}`;
	mkdirSync(folder, {recursive: true});
	const browser = await chromium.launch({channel: 'chrome'});
	const context = await browser.newContext();
	const first = await context.newPage();
	await first.goto(`${base}/login`);
	await first.fill('#username', user);
	await first.fill('#password', pass);
	await Promise.all([first.waitForNavigation(), first.press('#password', 'Enter')]);

	async function look(state, width) {
		const problems = [];
		const page = await context.newPage();
		await page.setViewportSize({width, height: 900});
		if (state === 'nothing to list') {
			await page.route(/\/psgZenodo\//, async (route) => {
				if (route.request().method() !== 'GET' || !route.request().url().includes('/api/v1/')) {
					return route.continue();
				}
				const response = await route.fetch();
				const json = await response.json().catch(() => null);
				if (Array.isArray(json?.items)) {
					Object.assign(json, {items: [], total: 0});
				}
				if (json?.counts) {
					Object.assign(json, {active: false, problems: []});
					Object.keys(json.counts).forEach((key) => (json.counts[key] = 0));
				}
				if (json?.conditions) {
					json.environment = 'production';
				}
				return json ? route.fulfill({response, json}) : route.fulfill({response});
			});
		}
		await page.goto(`${base}/psgZenodo`);
		const tabs = page.locator('.psgZenodo__nav button');
		await page.locator('.psgZenodo__environment').waitFor();
		let number = 0;
		for (let index = 0; index < (await tabs.count()); index++) {
			await tabs.nth(index).click();
			const pages = page.locator('.psgZenodo__subnav button');
			const count = await pages.count();
			for (let second = 0; second < Math.max(count, 1); second++) {
				if (count) {
					await pages.nth(second).click();
				}
				const title = `${await tabs.nth(index).innerText()} ${count ? await pages.nth(second).innerText() : ''}`.replace(/\s+/g, ' ').trim();
				await page.waitForTimeout(100);
				await page.waitForFunction(() => !document.querySelector('.psgZenodo .pkpSpinner'));
				if (state === 'everything open') {
					await page.evaluate(() => document.querySelectorAll('.psgZenodo details').forEach((details) => (details.open = true)));
					// The form for a notice
					const add = page.locator('.psgZenodo__page > button');
					if (await add.count()) {
						await add.first().click();
					}
					await page.waitForTimeout(100);
				}
				number++;
				if (state === 'nothing to list' && width > 1000) {
					await page.locator('.psgZenodo').first().screenshot({path: `${folder}/empty-${String(number).padStart(2, '0')}.png`});
				}
				(await crowded(page.locator('.psgZenodo').first())).forEach((pair) => problems.push(`${title}, ${state}, ${width} wide: ${pair}`));
			}
		}
		await page.close();
		return problems;
	}

	const problems = (await Promise.all([
		look('as it is', 1400), look('everything open', 1400), look('nothing to list', 1400),
		look('as it is', 390), look('everything open', 390), look('nothing to list', 390),
	])).flat();
	await browser.close();
	if (problems.length) {
		console.error([...new Set(problems)].join('\n'));
		process.exit(1);
	}
}

if (import.meta.url === pathToFileURL(process.argv[1]).href) {
	await main();
}
