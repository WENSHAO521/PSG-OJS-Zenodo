<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/RemoteState.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief What Zenodo has for a record right now. Every operation looks first and acts on what it sees.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use APP\plugins\generic\psgZenodo\classes\api\ApiException;
use APP\plugins\generic\psgZenodo\classes\api\ErrorKind;
use APP\plugins\generic\psgZenodo\classes\api\ZenodoClient;
use APP\plugins\generic\psgZenodo\classes\state\RecordStatus;

final class RemoteState
{
    private function __construct(
        public readonly RecordStatus $status,
        /** The draft or published record as the API gave it */
        public readonly array $data = []
    ) {
    }

    public static function none(): self
    {
        return new self(RecordStatus::None);
    }

    public static function draft(array $data): self
    {
        return new self(RecordStatus::Draft, $data);
    }

    public static function published(array $data): self
    {
        return new self(RecordStatus::Published, $data);
    }

    /**
     * A published record is looked for first, because a published record can have an open draft too.
     */
    public static function observe(ZenodoClient $client, string $id): self
    {
        try {
            return self::published($client->getRecord($id));
        } catch (ApiException $exception) {
            if ($exception->kind === ErrorKind::Gone) {
                return new self(RecordStatus::Deleted);
            }
            // A draft that was never published is "not found", or "forbidden" on some versions
            if (!in_array($exception->kind, [ErrorKind::NotFound, ErrorKind::Forbidden], true)) {
                throw $exception;
            }
        }
        try {
            return self::draft($client->getDraft($id));
        } catch (ApiException $exception) {
            return match ($exception->kind) {
                ErrorKind::NotFound => new self(RecordStatus::Missing),
                ErrorKind::Gone => new self(RecordStatus::Deleted),
                default => throw $exception,
            };
        }
    }

    public function isPublished(): bool
    {
        return $this->status === RecordStatus::Published;
    }

    public function isDraft(): bool
    {
        return $this->status === RecordStatus::Draft;
    }

    public function id(): ?string
    {
        return isset($this->data['id']) ? (string) $this->data['id'] : null;
    }

    public function doi(): ?string
    {
        return $this->data['pids']['doi']['identifier'] ?? null;
    }

    public function conceptId(): ?string
    {
        return isset($this->data['parent']['id']) ? (string) $this->data['parent']['id'] : null;
    }

    public function conceptDoi(): ?string
    {
        return $this->data['parent']['pids']['doi']['identifier'] ?? null;
    }

    public function url(): ?string
    {
        return $this->data['links']['self_html'] ?? null;
    }

    /**
     * What Zenodo found wrong with a draft, as "field: message".
     *
     * @return string[]
     */
    public function errors(): array
    {
        return array_values(array_map(
            fn (array $error) => trim(($error['field'] ?? '') . ': ' . implode(' ', (array) ($error['messages'] ?? [])), ': '),
            array_filter($this->data['errors'] ?? [], is_array(...))
        ));
    }
}
