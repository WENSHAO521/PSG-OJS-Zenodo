{**
 * plugins/generic/psgZenodo/templates/notices.tpl
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Corrections and retractions on the page that readers see.
 *
 * @uses $psgZenodoNotices array Each with label, statement, doi and isAboutThisArticle
 *}
<section class="item psg_zenodo_notices" aria-labelledby="psgZenodoNotices">
	<h2 class="label" id="psgZenodoNotices">{translate key="plugins.generic.psgZenodo.notice.public.heading"}</h2>
	<div class="value">
		<ul>
			{foreach from=$psgZenodoNotices item="notice"}
				<li>
					{if $notice.isAboutThisArticle}
						<strong>{$notice.label|escape}</strong>
						{if $notice.statement}<div>{$notice.statement|escape|nl2br}</div>{/if}
					{else}
						{translate key="plugins.generic.psgZenodo.notice.public.about"}
					{/if}
					{if $notice.doi}<div><a href="https://doi.org/{$notice.doi|escape}">https://doi.org/{$notice.doi|escape}</a></div>{/if}
				</li>
			{/foreach}
		</ul>
	</div>
</section>
