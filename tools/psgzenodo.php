<?php

/**
 * @file plugins/generic/psgZenodo/tools/psgzenodo.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Command line tool: check the environment, export the plugin's data, and remove it. Run it in OJS's directory: php plugins/generic/psgZenodo/tools/psgzenodo.php
 */

use APP\plugins\generic\psgZenodo\classes\core\Diagnostics;
use APP\plugins\generic\psgZenodo\classes\history\CsvFile;
use APP\plugins\generic\psgZenodo\classes\migration\SchemaMigration;
use APP\plugins\generic\psgZenodo\PsgZenodoPlugin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PKP\cliTool\CommandLineTool;

$bootstrap = dirname(__DIR__, 4) . '/tools/bootstrap.php';
require is_file($bootstrap) ? $bootstrap : getcwd() . '/tools/bootstrap.php';

class PsgZenodoTool extends CommandLineTool
{
    /** Never exported: the tokens. They are encrypted, but a copy of them is of no use to anyone. */
    private const NOT_EXPORTED = ['psg_zenodo_connections'];

    public function usage()
    {
        echo "PSG Zenodo plugin\n"
            . "Usage: {$this->scriptName} command\n"
            . "  check             Check the environment. Can be used before the plugin is enabled.\n"
            . "  export DIRECTORY  Write the plugin's tables to CSV files, without tokens.\n"
            . "  uninstall DIRECTORY [--yes]\n"
            . "                    Export everything, then drop the plugin's tables and settings. Without --yes it\n"
            . "                    only says what would go. DOIs in OJS and records on Zenodo are never touched.\n";
    }

    public function execute()
    {
        (new PsgZenodoPlugin())->bindServices();
        [$command, $directory] = array_pad(array_values(array_filter($this->argv, fn ($argument) => !str_starts_with($argument, '--'))), 2, null);
        $status = match (true) {
            $command === 'check' => $this->check(),
            $command === 'export' && $directory !== null => $this->export($directory),
            $command === 'uninstall' && $directory !== null => $this->uninstall($directory, in_array('--yes', $this->argv, true)),
            default => null,
        };
        if ($status === null) {
            $this->usage();
        }
        exit($status ?? 1);
    }

    private function check(): int
    {
        $isGood = true;
        $isInstalled = SchemaMigration::currentVersion() > 0;
        // The other checks are about a journal, or need the plugin's tables
        $general = ['php', 'extensions', 'ojsVersion', 'schema', 'constraints', 'appKey', 'apiHost', 'maintenance', 'pdfText'];
        $beforeInstallation = ['php', 'extensions', 'ojsVersion', 'appKey', 'pdfText'];
        foreach (app(Diagnostics::class)->run(0, $isInstalled ? $general : $beforeInstallation) as $check) {
            printf("%-8s %-14s %s\n", strtoupper($check['result']), $check['check'], $check['value']);
            $isGood = $isGood && $check['result'] !== Diagnostics::ERROR;
        }
        if (!$isInstalled) {
            echo "The plugin's tables have not been created yet.\n";
        }
        return $isGood ? 0 : 1;
    }

    private function export(string $directory): int
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
            fwrite(STDERR, "The directory could not be made: {$directory}\n");
            return 1;
        }
        foreach ($this->tables() as $table) {
            if (in_array($table, self::NOT_EXPORTED, true)) {
                continue;
            }
            $columns = Schema::getColumnListing($table);
            $rows = (function () use ($table, $columns) {
                foreach (DB::table($table)->orderBy($columns[0])->cursor() as $row) {
                    yield (array) $row;
                }
            })();
            $path = rtrim($directory, '/') . "/{$table}.csv";
            if (file_put_contents($path, CsvFile::write($columns, $rows)) === false) {
                fwrite(STDERR, "The file could not be written: {$path}\n");
                return 1;
            }
            printf("%6d  %s\n", DB::table($table)->count(), $path);
        }
        return 0;
    }

    private function uninstall(string $directory, bool $isConfirmed): int
    {
        $tables = $this->tables();
        if (!$isConfirmed) {
            echo "These tables and the plugin's settings would be dropped, after an export to {$directory}:\n";
            foreach ($tables as $table) {
                printf("%6d  %s\n", DB::table($table)->count(), $table);
            }
            echo "Nothing has been changed. Add --yes to do it.\n";
            return 0;
        }
        if ($this->export($directory) !== 0) {
            fwrite(STDERR, "Nothing was dropped, because the export failed.\n");
            return 1;
        }
        foreach ([...$tables, SchemaMigration::VERSION_TABLE] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('plugin_settings')->where('plugin_name', 'psgzenodoplugin')->delete();
        echo "The plugin's tables and settings are gone. Its files can now be deleted.\n"
            . "Zenodo DOIs in OJS are no longer kept from Crossref: read the guide before the next deposit.\n";
        return 0;
    }

    /** @return string[] */
    private function tables(): array
    {
        return array_values(array_filter(SchemaMigration::TABLES, Schema::hasTable(...)));
    }
}

(new PsgZenodoTool($argv ?? []))->execute();
