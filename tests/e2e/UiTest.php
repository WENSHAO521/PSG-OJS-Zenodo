<?php

/**
 * @file plugins/generic/psgZenodo/tests/e2e/UiTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The plugin's pages with OJS's own scripts, used in jsdom. Needs PSG_E2E_URL, node, and "npm install" in tests/e2e/ui.
 */

namespace APP\plugins\generic\psgZenodo\tests\e2e;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyScope;
use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\lifecycle\NoticeService;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\NoticeType;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversNothing]
class UiTest extends ZenodoTestCase
{
    protected function setUp(): void
    {
        if (!getenv('PSG_E2E_URL') || !is_dir(__DIR__ . '/ui/node_modules/jsdom')) {
            $this->markTestSkipped('PSG_E2E_URL is not set, or jsdom is not installed');
        }
        parent::setUp();
        DB::commit();
    }

    public static function parts(): array
    {
        return [
            'every page, in English' => ['pages', 'en'],
            'every page, in Chinese' => ['pages', 'zh_Hans'],
            'every page, in Traditional characters' => ['pages', 'zh_Hant'],
            'every page, in Korean' => ['pages', 'ko'],
            'policies and settings' => ['settings', 'en'],
            'older articles' => ['history', 'en'],
            'a record, its preview and its update' => ['records', 'en'],
            'tasks' => ['tasks', 'en'],
            'an article in the workflow' => ['workflow', 'en'],
            'pictures of the pages' => ['pictures', 'en'],
            'pictures in Traditional Chinese' => ['pictures', 'zh_Hant'],
            'space between the blocks of every page' => ['spacing', 'en'],
        ];
    }

    #[DataProvider('parts')]
    public function testPart(string $part, string $locale): void
    {
        if (in_array($part, ['pictures', 'spacing'], true) && !getenv('PSG_PICTURES')) {
            $this->markTestSkipped('PSG_PICTURES is not set');
        }
        if (!in_array($locale, $this->journal->getSupportedLocales(), true)) {
            $locales = [...$this->journal->getSupportedLocales(), $locale];
            $this->journal = app()->get('context')->edit(
                $this->journal,
                ['supportedLocales' => $locales, 'supportedFormLocales' => $locales],
                Application::get()->getRequest()
            );
        }
        $this->createSection($this->journal, 'News');
        $this->setPolicy(PolicyScope::Section, $this->sectionId, DoiRoute::Zenodo);
        $draft = $this->createArticle();
        // An older article with the journal's own DOI
        $older = $this->createSection($this->journal, 'Older');
        $published = $this->createArticle(sectionId: $older);
        $doiId = Repo::doi()->add(Repo::doi()->newDataObject(['doi' => '10.63802/ui.' . $published->getId(), 'contextId' => $this->journal->getId()]));
        Repo::publication()->edit($published->getCurrentPublication(), ['doiId' => $doiId]);
        $published = Repo::submission()->get($published->getId());
        $this->addGalley($published, $this->pdf('text'));
        $this->publishInOjs($published);
        Repo::doi()->edit(Repo::doi()->get($doiId), ['status' => \PKP\doi\Doi::STATUS_REGISTERED]);

        app(NoticeService::class)->create($published, NoticeType::CorrectionNotice, 'Table 2 had the wrong unit.', '2026-03-01', null, null, 1);

        foreach ([ManualTasks::RETRACTION, ManualTasks::ARTICLE_DELETED, ManualTasks::DOI_UNRESOLVED] as $index => $type) {
            ManualTask::create([
                'context_id' => $this->journal->getId(), 'submission_id' => $published->getId(), 'type' => $type,
                'params' => ['doi' => '10.5072/zenodo.1'], 'status' => 'open', 'open_key' => "ui{$index}:{$published->getId()}",
            ]);
        }

        $argument = json_encode([
            'part' => $part,
            'locale' => $locale,
            'journal' => $this->journal->getPath(),
            'user' => 'admin',
            'pass' => 'admin',
            'draftId' => $draft->getId(),
            'publishedId' => $published->getId(),
            'sectionId' => $this->sectionId,
            // Of the simulated Zenodo
            'zenodo' => [getenv('PSG_SANDBOX_API') ?: 'http://127.0.0.1:8099/api/', $this->zenodo->token],
            'labels' => [
                'reserve' => __('plugins.generic.psgZenodo.action.reserve', [], $locale),
                'cancel' => __('plugins.generic.psgZenodo.action.cancel', [], $locale),
                'preview' => __('plugins.generic.psgZenodo.ui.preview', ['count' => 1], $locale),
                'content' => __('plugins.generic.psgZenodo.ui.previewContent', [], $locale),
                'publish' => __('plugins.generic.psgZenodo.ui.runPublish', [], $locale),
                'start' => __('plugins.generic.psgZenodo.ui.runBatch', [], $locale),
                'update' => __('plugins.generic.psgZenodo.action.update', [], $locale),
                'reserved' => __('plugins.generic.psgZenodo.status.doi_assigned', [], $locale),
            ],
        ]);
        exec('timeout 90 node ' . escapeshellarg(__DIR__ . '/ui/' . (in_array($part, ['pictures', 'spacing'], true) ? "{$part}.mjs" : 'run.mjs')) . ' ' . escapeshellarg($argument) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", array_slice($output, 0, 40)));
    }
}
