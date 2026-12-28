/**
 * @file plugins/generic/psgZenodo/tests/e2e/ui/zenodo.mjs
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Edits a published record on the simulated Zenodo, as its owner could on Zenodo's own pages.
 */
export async function editByHand(base, token, id) {
	const call = async (method, path, body) => {
		const response = await fetch(`${base}records/${id}/${path}`, {
			method,
			headers: {Authorization: `Bearer ${token}`, Accept: 'application/vnd.inveniordm.v1+json', 'Content-Type': 'application/json'},
			body: body && JSON.stringify(body),
		});
		if (!response.ok) {
			throw new Error(`${method} ${path}: ${response.status} ${await response.text()}`);
		}
		return response.json();
	};
	const {metadata, custom_fields, access, files, pids} = await call('POST', 'draft');
	metadata.title += ' (draft title)';
	metadata.publisher = 'PSG';
	metadata.subjects = [...(metadata.subjects ?? []), {subject: 'added on Zenodo'}];
	await call('PUT', 'draft', {metadata, custom_fields, access, files, pids});
	await call('POST', 'draft/actions/publish');
}
