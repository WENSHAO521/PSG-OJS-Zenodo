<?php

/**
 * @file plugins/generic/psgZenodo/tests/mock/server.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Serves FakeZenodo over HTTP, for tests with a running OJS: PSG_FAKE_STATE=/tmp/fake.json php -S 127.0.0.1:8099 tests/mock/server.php
 */

use APP\plugins\generic\psgZenodo\tests\mock\FakeZenodo;

require_once __DIR__ . '/FakeZenodo.php';

$stateFile = getenv('PSG_FAKE_STATE') ?: sys_get_temp_dir() . '/psg-fake-zenodo.json';
$lock = fopen($stateFile . '.lock', 'c');
flock($lock, LOCK_EX);

$fake = new FakeZenodo();
if (is_file($stateFile)) {
    [$fake->state, $fake->faults] = json_decode(file_get_contents($stateFile), true);
} else {
    $fake->addCommunity('psg-group', 'open', true);
    $fake->addCommunity('psg-journal');
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = file_get_contents('php://input');
if ($path === '/__fault') {
    $fake->faults[] = json_decode($body, true);
    [$status, $headers, $answer] = [204, [], ''];
} else {
    [$status, $headers, $answer] = $fake->handle(
        $_SERVER['REQUEST_METHOD'],
        preg_replace('#^/api/#', '', $path),
        $_GET,
        $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        $body,
        $_SERVER['HTTP_ACCEPT'] ?? ''
    );
}
file_put_contents($stateFile, json_encode([$fake->state, array_values($fake->faults)]));
flock($lock, LOCK_UN);

// Status 0 stands for a lost answer, which a proxy reports as a gateway timeout
http_response_code($status ?: 504);
foreach ($headers as $name => $value) {
    header("{$name}: {$value}");
}
echo $answer;
