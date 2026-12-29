<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/PreviewTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\lifecycle\Reminders;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataSummary;
use APP\plugins\generic\psgZenodo\classes\models\AuditEntry;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\sync\NeedsReview;
use APP\plugins\generic\psgZenodo\classes\sync\RecordPreview;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use Carbon\Carbon;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\facades\Locale;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

#[CoversClass(RecordPreview::class)]
#[CoversClass(MetadataSummary::class)]
#[CoversClass(Reminders::class)]
class PreviewTest extends ZenodoTestCase
{
    private ?TransportInterface $transport = null;

    protected function tearDown(): void
    {
        if ($this->transport) {
            Mail::mailer()->setSymfonyTransport($this->transport);
        }
        parent::tearDown();
    }

    /** Mails go through OJS's own mailer, and only the last step is another */
    private function catchMails(?callable $check = null): ArrayTransport
    {
        $this->transport ??= Mail::mailer()->getSymfonyTransport();
        $transport = new class ($check) extends ArrayTransport {
            public function __construct(private $check)
            {
                parent::__construct();
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->check && ($this->check)();
                return parent::send($message, $envelope);
            }
        };
        Mail::mailer()->setSymfonyTransport($transport);
        return $transport;
    }

    private function mail(ArrayTransport $transport, int $index): Email
    {
        return $transport->messages()[$index]->getOriginalMessage();
    }

    /** @return array<string, array> The fields that would change, by name */
    private function changes(DepositRecord $record): array
    {
        return array_column(array_filter(app(RecordPreview::class)->of($record->refresh())['fields'], fn (array $field) => $field['isChanged']), null, 'name');
    }

    private function writes(): int
    {
        return count(array_filter($this->zenodo->log, fn (array $call) => $call['method'] !== 'GET'));
    }

    public function testAPreviewBeforePublishingShowsEverythingAndSendsNothing(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $calls = count($this->zenodo->log);

        $preview = app(RecordPreview::class)->of($record->refresh());
        $this->assertSame(['file.notPublished'], $preview['errors'], 'It can not be published before the article is');

        $this->addGalley($submission, $this->pdf($record->doi));
        $this->publishInOjs($submission);
        $preview = app(RecordPreview::class)->of($record->refresh());
        $this->assertSame([], $preview['errors']);
        $this->assertSame($record->doi, $preview['doi']);
        $this->assertCount(1, $preview['files']);
        $this->assertGreaterThan(0, $preview['files'][0]['size']);
        $fields = array_column($preview['fields'], 'next', 'name');
        $this->assertSame([$this->article($submission)->getLocalizedTitle()], $fields['title']);
        $this->assertNotEmpty($fields['creators']);
        $this->assertStringContainsString('ISSN 2049-3630', $fields['journal'][0]);
        $this->assertCount($calls, $this->zenodo->log, 'Zenodo was not even asked');
    }

    public function testNothingDiffersRightAfterPublishing(): void
    {
        [, $record] = $this->depositedArticle();
        $this->assertSame([], $this->changes($record));
    }

    public function testChangesOnBothSidesAreShownAndAPersonsUpdateSettlesThem(): void
    {
        [$submission, $record] = $this->depositedArticle();
        $writes = $this->writes();
        // Somebody edited the record on Zenodo
        $body = &$this->zenodo->state['records'][$record->zenodo_record_id]['body'];
        $body['metadata']['publisher'] = 'Somebody else';
        $body['metadata']['subjects'][] = ['subject' => 'added by hand'];
        $body['metadata']['formats'] = ['application/pdf'];
        unset($body);
        $changes = $this->changes($record);
        $this->assertSame(['publisher', 'subjects', 'other'], array_keys($changes));
        $this->assertSame(['Somebody else'], $changes['publisher']['now']);
        $this->assertContains('added by hand', $changes['subjects']['now']);
        $this->assertNotContains('added by hand', $changes['subjects']['next']);
        $this->assertSame([['formats: application/pdf'], []], [$changes['other']['now'], $changes['other']['next']]);
        $this->assertSame($writes, $this->writes(), 'Looking changes nothing');

        // An update that the plugin starts by itself sends only what is new in OJS, which is nothing here
        $this->perform(Operation::Update, $record);
        $this->assertSame($writes, $this->writes());
        $this->perform(Operation::Update, $record, ['replace' => true]);
        $this->assertSame([], $this->changes($record));

        Repo::publication()->edit($this->article($submission), ['abstract' => ['en' => '<p>Another   text.</p>']]);
        $this->assertSame(['Another text.'], $this->changes($record)['description']['next']);
    }

    public function testRorOnlyChangesAreVisibleInPreview(): void
    {
        $next = ['metadata' => [
            'creators' => [['person_or_org' => ['family_name' => 'Lee'], 'affiliations' => [['name' => 'Institute', 'id' => '01x7hvy53']]]],
            'funding' => [['funder' => ['name' => 'Institute', 'id' => '01x7hvy53']]],
        ]];
        $remote = $next;
        unset($remote['metadata']['creators'][0]['affiliations'][0]['id'], $remote['metadata']['funding'][0]['funder']['id']);
        $fields = array_column(app(MetadataSummary::class)->compare($next, $remote), null, 'name');
        foreach (['creators', 'funding'] as $field) {
            $this->assertTrue($fields[$field]['isChanged']);
            $this->assertStringContainsString('ROR: 01x7hvy53', $fields[$field]['next'][0]);
            $this->assertStringNotContainsString('ROR:', $fields[$field]['now'][0]);
            $this->assertNotSame($fields[$field]['now'], $fields[$field]['next']);
        }
    }

    public function testARecordThatIsGoneIsNotCompared(): void
    {
        [, $record] = $this->depositedArticle();
        $this->zenodo->state['records'][$record->zenodo_record_id]['deleted'] = true;
        $this->expectException(NeedsReview::class);
        app(RecordPreview::class)->of($record);
    }

    public function testOneMailTellsOfAllThatIsNew(): void
    {
        $this->routeToZenodo();
        $record = $this->record($submission = $this->createArticle(data: ['title' => ['en' => 'Rice & <b>water</b>']]));
        $transport = $this->catchMails();
        $admin = Repo::user()->getByUsername('admin', true);
        $send = fn () => app(Reminders::class)->send();
        app(ManualTasks::class)->open($record, ManualTasks::DOI_UNRESOLVED, ['doi' => '10.5072/zenodo.9']);
        SyncJob::create([
            'context_id' => $this->journal->getId(), 'record_id' => $record->getKey(), 'environment' => 'sandbox', 'operation' => Operation::Publish,
            'status' => 'dead', 'max_attempts' => 6, 'available_at' => now(), 'finished_at' => now(), 'last_error' => 'No answer from Zenodo',
        ]);
        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(0, $send(), 'Nobody was chosen');

        // Someone without a role in the journal is not written to, even if they were chosen once
        $this->settings()->set($this->journal->getId(), 'reminderUserIds', [$admin->getId(), 999999]);
        $this->assertSame(1, $send());
        $mail = $this->mail($transport, 0);
        $html = $mail->getHtmlBody();
        $this->assertSame([$admin->getEmail(), 'contact@example.org'], [$mail->getTo()[0]->getAddress(), $mail->getFrom()[0]->getAddress()]);
        $this->assertStringContainsString('2 to look at', $mail->getSubject());
        $this->assertStringContainsString('No answer from Zenodo', $html);
        $this->assertStringContainsString('10.5072/zenodo.9', $html);
        $this->assertStringContainsString("({$submission->getId()})", $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertMatchesRegularExpression("#/{$this->journal->getPath()}/(en/)?psgZenodo\"#", $html);

        // Not again for the same, and not twice within an hour
        app(ManualTasks::class)->open($record, ManualTasks::RETRACTION);
        Carbon::setTestNow(now()->addMinutes(30));
        $this->assertSame(0, $send());
        Carbon::setTestNow(now()->addMinutes(31));
        $this->assertSame(1, $send());
        $this->assertStringContainsString('1 to look at', $this->mail($transport, 1)->getSubject());
        Carbon::setTestNow(now()->addMinutes(120));
        $this->assertSame(0, $send());
        $this->assertSame(2, AuditEntry::where('context_id', $this->journal->getId())->where('action', 'reminder.send')->where('outcome', 'success')->count());
    }

    public function testTheMailIsInTheJournalsLanguage(): void
    {
        $this->routeToZenodo();
        app(ManualTasks::class)->open($this->record($this->createArticle()), ManualTasks::RETRACTION);
        $this->settings()->set($this->journal->getId(), 'reminderUserIds', [Repo::user()->getByUsername('admin', true)->getId()]);
        $this->journal = app()->get('context')->edit(
            $this->journal,
            ['primaryLocale' => 'ko', 'supportedLocales' => ['en', 'ko'], 'supportedFormLocales' => ['en', 'ko']],
            Application::get()->getRequest()
        );
        $transport = $this->catchMails();
        $before = Locale::getLocale();
        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(1, app(Reminders::class)->send());
        $mail = $this->mail($transport, 0);
        $this->assertStringContainsString('확인할 일 1건', $mail->getSubject());
        $this->assertStringNotContainsString('##', $mail->getSubject() . $mail->getHtmlBody());
        $this->assertSame($before, Locale::getLocale());
    }

    public function testAMailThatCanNotBeSentIsInTheAuditLog(): void
    {
        $this->routeToZenodo();
        app(ManualTasks::class)->open($this->record($this->createArticle()), ManualTasks::RETRACTION);
        $this->catchMails(fn () => throw new TransportException('Connection refused'));
        $this->settings()->set($this->journal->getId(), 'reminderUserIds', [Repo::user()->getByUsername('admin', true)->getId()]);
        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(0, app(Reminders::class)->send());
        $entry = AuditEntry::where('context_id', $this->journal->getId())->where('action', 'reminder.send')->sole();
        $this->assertSame('failure', $entry->outcome);
        $this->assertSame([0, 1], [$entry->detail['mails'], $entry->detail['notSent']]);
        $this->assertSame(1, ManualTask::where('context_id', $this->journal->getId())->where('status', 'open')->count());
    }
}
