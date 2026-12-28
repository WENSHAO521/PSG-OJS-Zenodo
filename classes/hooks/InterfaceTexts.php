<?php

/**
 * @file plugins/generic/psgZenodo/classes/hooks/InterfaceTexts.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The texts that the plugin's scripts show, in the language of the page. They all come from the locale files.
 */

namespace APP\plugins\generic\psgZenodo\classes\hooks;

class InterfaceTexts
{
    private const PREFIX = 'plugins.generic.psgZenodo.';

    /** The groups of keys that scripts use */
    private const GROUPS = [
        'ui', 'status', 'doiStatus', 'fileStatus', 'recordStatus', 'communityStatus', 'ojsStatus', 'lifecycle', 'provider', 'route',
        'mode', 'scope', 'operation', 'jobStatus', 'conflict', 'gate', 'setup', 'notice', 'task', 'metadata', 'file', 'plan', 'action', 'setting',
        'check', 'connection', 'environment', 'outcome', 'doiCheck', 'purpose', 'field',
    ];

    /**
     * @return array<string, string> By key without the plugin's prefix
     */
    public static function all(): array
    {
        $texts = [];
        foreach (self::keys() as $key) {
            $texts[$key] = __(self::PREFIX . $key);
        }
        return $texts;
    }

    /**
     * The keys come from the English file, which has all of them.
     *
     * @return string[]
     */
    private static function keys(): array
    {
        $pattern = '/^msgid "' . preg_quote(self::PREFIX, '/') . '((?:' . implode('|', self::GROUPS) . ')\.[^"]+)"$/m';
        preg_match_all($pattern, (string) file_get_contents(dirname(__DIR__, 2) . '/locale/en/locale.po'), $matches);
        return $matches[1];
    }
}
