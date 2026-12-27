<?php

/**
 * @file plugins/generic/psgZenodo/classes/security/TokenVault.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Keeps the Zenodo tokens. They can be set, replaced and removed, but no part of the interface can read them back.
 */


namespace APP\plugins\generic\psgZenodo\classes\security;

use APP\plugins\generic\psgZenodo\classes\models\Connection;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use Illuminate\Contracts\Encryption\DecryptException;
use PKP\config\Config;
use PKP\core\PKPAppKey;
use RuntimeException;

class TokenVault
{
    public const SOURCE_ENVIRONMENT = 'environment';
    public const SOURCE_CONFIG = 'config';
    public const SOURCE_DATABASE = 'database';

    /**
     * The token for a journal: its own, or else the group's.
     */
    public function token(int $contextId, Environment $environment): ?string
    {
        return $this->find($contextId, $environment)['token'] ?? null;
    }

    /**
     * Where the token in use comes from and which level it belongs to, without the token.
     *
     * @return ?array{source: string, contextId: int, fingerprint: string}
     */
    public function describe(int $contextId, Environment $environment): ?array
    {
        $found = $this->find($contextId, $environment);
        return $found
            ? ['source' => $found['source'], 'contextId' => $found['contextId'], 'fingerprint' => self::fingerprint($found['token'])]
            : null;
    }

    /**
     * Store a token, encrypted with the application key.
     */
    public function store(int $contextId, Environment $environment, #[\SensitiveParameter] string $token): Connection
    {
        $token = trim($token);
        if (!preg_match('/^[\x21-\x7E]{20,255}$/', $token)) {
            throw new \InvalidArgumentException('This does not look like a Zenodo token');
        }
        if (!PKPAppKey::hasKey()) {
            throw new RuntimeException('config.inc.php has no app_key, so the token could not be encrypted');
        }

        $connection = Connection::firstOrNew(['context_id' => $contextId, 'environment' => $environment->value]);
        $connection->fill([
            'token_ciphertext' => app('encrypter')->encryptString($token),
            'token_fingerprint' => self::fingerprint($token),
            'status' => 'untested',
            'capabilities' => null,
            'last_error' => null,
            'checked_at' => null,
            'rotated_at' => now(),
        ])->save();
        return $connection;
    }

    public function forget(int $contextId, Environment $environment): bool
    {
        return (bool) Connection::where('context_id', $contextId)
            ->where('environment', $environment->value)
            ->update(['token_ciphertext' => null, 'token_fingerprint' => null, 'status' => 'untested', 'capabilities' => null]);
    }

    /**
     * Enough to tell two tokens apart, and useless for anything else.
     */
    public static function fingerprint(#[\SensitiveParameter] string $token): string
    {
        return substr(hash('sha256', 'psg-zenodo|' . $token), 0, 12);
    }

    /**
     * A token given by the server's environment or config.inc.php comes before one in the database.
     */
    private function find(int $contextId, Environment $environment): ?array
    {
        foreach ($contextId ? [$contextId, 0] : [0] as $level) {
            $suffix = $level ? "_{$level}" : '';
            $variable = strtoupper("PSG_ZENODO_{$environment->value}_TOKEN{$suffix}");
            if ($token = getenv($variable)) {
                return ['token' => $token, 'source' => self::SOURCE_ENVIRONMENT, 'contextId' => $level];
            }
            if ($token = Config::getVar(Environment::CONFIG_SECTION, "{$environment->value}_token{$suffix}")) {
                return ['token' => (string) $token, 'source' => self::SOURCE_CONFIG, 'contextId' => $level];
            }
            $ciphertext = Connection::where('context_id', $level)
                ->where('environment', $environment->value)
                ->value('token_ciphertext');
            if ($ciphertext && ($token = $this->decrypt($ciphertext))) {
                return ['token' => $token, 'source' => self::SOURCE_DATABASE, 'contextId' => $level];
            }
        }
        return null;
    }

    private function decrypt(string $ciphertext): ?string
    {
        try {
            return app('encrypter')->decryptString($ciphertext);
        } catch (DecryptException) {
            // The application key was changed after the token was stored. It has to be entered again.
            return null;
        }
    }
}
