<?php

/**
 * @file plugins/generic/psgZenodo/classes/lifecycle/Reminders.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Mails to the people a journal has chosen, when a job has failed or something waits for a person.
 *
 * One mail tells of everything new, and there is at most one an hour.
 */

namespace APP\plugins\generic\psgZenodo\classes\lifecycle;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\audit\AuditLogger;
use APP\plugins\generic\psgZenodo\classes\core\Presenter;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\security\Redactor;
use APP\plugins\generic\psgZenodo\classes\state\JobStatus;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use PKP\context\Context;
use PKP\facades\Locale;
use PKP\mail\Mailable;
use PKP\security\Role;
use PKP\user\User;
use Throwable;

class Reminders
{
    private const PAUSE_MINUTES = 60;

    /** The rest is on the plugin's page */
    private const MAX_LINES = 20;

    public function __construct(
        private readonly Settings $settings,
        private readonly Presenter $presenter,
        private readonly AuditLogger $audit
    ) {
    }

    /**
     * Who can be chosen: those who can do something about it.
     *
     * @return User[]
     */
    public function candidates(Context $context): array
    {
        $people = [];
        foreach ([[$context->getId(), Role::ROLE_ID_MANAGER], [Application::SITE_CONTEXT_ID, Role::ROLE_ID_SITE_ADMIN]] as [$contextId, $roleId]) {
            foreach (Repo::user()->getCollector()->filterByContextIds([$contextId])->filterByRoleIds([$roleId])->getMany() as $user) {
                $people[$user->getId()] = $user;
            }
        }
        return array_values($people);
    }

    /**
     * Send what is new in all journals.
     *
     * @return int How many mails went out
     */
    public function send(): int
    {
        $sent = 0;
        foreach (Application::getContextDAO()->getAll(true)->toIterator() as $context) { /** @var Context $context */
            $chosen = array_map(intval(...), $this->settings->get($context->getId(), 'reminderUserIds'));
            if (!$chosen || !$this->settings->isActive($context->getId())) {
                continue;
            }
            // Someone who has lost their role gets nothing any more
            $people = array_filter($this->candidates($context), fn (User $user) => in_array($user->getId(), $chosen, true));
            $last = $this->settings->get($context->getId(), 'remindedAt');
            $from = $last ? Carbon::parse($last) : now()->subMinutes(self::PAUSE_MINUTES);
            $until = now();
            if (!$people || $from->diffInMinutes($until) < self::PAUSE_MINUTES) {
                continue;
            }
            // The scheduled task has no reader whose language it could take
            $locale = Locale::getLocale();
            Locale::setLocale($context->getPrimaryLocale());
            try {
                $lines = $this->news($context, $from, $until);
                if ($lines) {
                    $sent += $this->mail($context, $people, $lines);
                    $this->settings->set($context->getId(), 'remindedAt', $until->toIso8601String());
                }
            } finally {
                Locale::setLocale($locale);
            }
        }
        return $sent;
    }

    /**
     * @return string[]
     */
    private function news(Context $context, CarbonInterface $from, CarbonInterface $until): array
    {
        $environment = $this->settings->environment($context->getId());
        $jobs = SyncJob::where('context_id', $context->getId())
            ->where('environment', $environment->value)
            ->whereIn('status', [JobStatus::Failed->value, JobStatus::Dead->value])
            ->where('finished_at', '>=', $from)
            ->where('finished_at', '<', $until)
            ->orderBy('job_id')
            ->get()
            ->map(fn (SyncJob $job) => $this->presenter->job($job))
            ->map(fn (array $job) => "{$job['title']} ({$job['submissionId']}): " . __("plugins.generic.psgZenodo.operation.{$job['operation']}") . ". {$job['error']}");
        $tasks = ManualTask::where('context_id', $context->getId())
            ->where('status', 'open')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until)
            ->orderBy('task_id')
            ->get()
            ->map(fn (ManualTask $task) => $this->presenter->task($task))
            ->map(fn (array $task) => "{$task['title']} ({$task['submissionId']}): {$task['text']}");
        return [...$jobs, ...$tasks];
    }

    /**
     * @param User[] $people
     * @param string[] $lines
     */
    private function mail(Context $context, array $people, array $lines): int
    {
        $request = Application::get()->getRequest();
        $url = $request->getDispatcher()->url($request, Application::ROUTE_PAGE, $context->getPath(), 'psgZenodo');
        $escape = fn (string $text) => htmlspecialchars($text, ENT_QUOTES);
        $text = fn (string $key, array $params = []) => __("plugins.generic.psgZenodo.reminder.{$key}", $params);
        $params = ['journal' => $context->getLocalizedName(), 'count' => count($lines)];
        $more = count($lines) - self::MAX_LINES;
        $body = '<p>' . $escape($text('intro', $params)) . '</p><ul>'
            . implode('', array_map(fn (string $line) => '<li>' . $escape($line) . '</li>', array_slice($lines, 0, self::MAX_LINES)))
            . '</ul>' . ($more > 0 ? '<p>' . $escape($text('more', ['count' => $more])) . '</p>' : '')
            . '<p><a href="' . $escape($url) . '">' . $escape($text('open')) . '</a></p>'
            . '<p>' . $escape($text('why')) . '</p>';

        $sent = 0;
        // OJS's mailer writes a failure to the server's log and says nothing, so what did go out is counted
        Event::listen(MessageSent::class, function () use (&$sent) {
            $sent++;
        });
        $errors = [];
        foreach ($people as $user) {
            $mailable = (new Mailable([$context]))
                ->from($context->getContactEmail(), $context->getContactName())
                ->to($user->getEmail(), $user->getFullName())
                ->subject($text('subject', $params))
                ->body($body);
            try {
                Mail::send($mailable);
            } catch (Throwable $exception) {
                $errors[] = Redactor::clean($exception->getMessage(), 300);
            }
        }
        // Without this, a site that can not send mail would seem to have nothing to tell
        $this->audit->log(
            $context->getId(),
            'reminder.send',
            'journal',
            $context->getId(),
            ['about' => count($lines), 'mails' => $sent, 'notSent' => count($people) - $sent] + array_filter(['errors' => $errors]),
            $sent < count($people) ? AuditLogger::FAILURE : AuditLogger::SUCCESS
        );
        return $sent;
    }
}
