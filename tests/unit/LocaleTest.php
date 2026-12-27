<?php

/**
 * @file plugins/generic/psgZenodo/tests/unit/LocaleTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Every text exists in all four languages, with the same parameters, and every text that the code asks for exists.
 */

namespace APP\plugins\generic\psgZenodo\tests\unit;

use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\state;
use APP\plugins\generic\psgZenodo\classes\sync\NeedsReview;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
class LocaleTest extends TestCase
{
    private const PREFIX = 'plugins.generic.psgZenodo.';

    /** @return array<string, string> */
    private static function texts(string $locale): array
    {
        preg_match_all('/^msgid "' . preg_quote(self::PREFIX, '/') . '(.+)"\nmsgstr "(.*)"$/m', file_get_contents(self::root() . "/locale/{$locale}/locale.po"), $matches);
        return array_combine($matches[1], $matches[2]);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function code(string $extension, string ...$folders): string
    {
        $code = '';
        foreach ($folders as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/' . $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $code .= $file->getExtension() === $extension ? file_get_contents($file->getPathname()) . "\n" : '';
            }
        }
        return $code;
    }

    public function testAllLanguagesHaveTheSameTexts(): void
    {
        $english = self::texts('en');
        $this->assertGreaterThan(400, count($english));
        foreach (['zh_Hans', 'zh_Hant', 'ko'] as $locale) {
            $texts = self::texts($locale);
            $this->assertSame(array_keys($english), array_keys($texts), $locale);
            foreach ($english as $key => $text) {
                $this->assertNotSame('', $texts[$key], "{$locale}: {$key}");
                $this->assertSame($this->parameters($text), $this->parameters($texts[$key]), "{$locale}: {$key}");
            }
        }
    }

    private function parameters(string $text): array
    {
        preg_match_all('/\{\$\w+\}/', $text, $matches);
        $names = array_unique($matches[0]);
        sort($names);
        return $names;
    }

    public function testEveryTextThatTheCodeAsksForExists(): void
    {
        $keys = array_keys(self::texts('en'));
        $asked = [];
        $php = self::code('php', 'classes', 'api', 'pages', 'jobs') . file_get_contents(self::root() . '/PsgZenodoPlugin.php') . self::code('tpl', 'templates');
        preg_match_all('/[\'"]' . preg_quote(self::PREFIX, '/') . '([\w.]*\w)[\'"]/', $php, $matches);
        array_push($asked, ...$matches[1]);
        preg_match_all('/new NeedsReview\(\s*\'(\w*[a-zA-Z])\'/', $php, $matches);
        array_push($asked, ...array_map(fn ($code) => "review.{$code}", $matches[1]));
        preg_match_all('/refuse\(\'([\w.]*\w)\'/', $php, $matches);
        array_push($asked, ...array_map(fn ($code) => "error.{$code}", $matches[1]));
        preg_match_all('/new FileProblem\(\'(\w+)\'/', $php, $matches);
        array_push($asked, ...array_map(fn ($code) => "file.{$code}", $matches[1]));
        preg_match_all('/\bt\(\s*\'([\w.]*\w)\'/', self::code('js', 'js'), $matches);
        array_push($asked, ...$matches[1]);
        $this->assertGreaterThan(200, count(array_unique($asked)));

        // Texts whose keys are put together from a state
        foreach ([
            'status' => state\WorkflowStatus::cases(), 'doiStatus' => state\DoiStatus::cases(), 'fileStatus' => state\FileStatus::cases(),
            'recordStatus' => state\RecordStatus::cases(), 'communityStatus' => state\CommunityStatus::cases(), 'jobStatus' => state\JobStatus::cases(),
            'operation' => state\Operation::cases(), 'route' => state\DoiRoute::cases(), 'mode' => state\AutomationMode::cases(),
            'lifecycle' => state\LifecycleStatus::cases(), 'notice' => state\NoticeType::cases(), 'notice.public' => state\NoticeType::cases(),
            'provider' => state\DoiProvider::cases(), 'environment' => state\Environment::cases(), 'ui.environmentBanner' => state\Environment::cases(),
        ] as $group => $cases) {
            array_push($asked, ...array_map(fn (\BackedEnum $case) => "{$group}.{$case->value}", $cases));
        }
        array_push($asked, ...array_map(fn (string $type) => "task.{$type}", array_values(array_filter((new \ReflectionClass(ManualTasks::class))->getConstants(), is_string(...)))));
        $this->assertSame([], array_values(array_diff(array_unique($asked), $keys)));
        $this->assertTrue(class_exists(NeedsReview::class));
    }

    public function testNoTextIsWrittenIntoTheScripts(): void
    {
        // Words between tags in a template would show in one language only
        preg_match_all('/>\s*([A-Z][a-z]+(?: [a-z]+)+)\s*</', self::code('js', 'js'), $matches);
        $this->assertSame([], $matches[1]);
    }
}
