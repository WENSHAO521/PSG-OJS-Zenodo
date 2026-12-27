<?php

/**
 * @file plugins/generic/psgZenodo/classes/metadata/RelatedNotice.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A correction, retraction or other notice, as the metadata mapping needs it.
 */

namespace APP\plugins\generic\psgZenodo\classes\metadata;

use APP\plugins\generic\psgZenodo\classes\state\NoticeType;

final class RelatedNotice
{
    public function __construct(
        public readonly NoticeType $type,
        public readonly string $date,
        public readonly string $statement,
        public readonly ?string $doi,
        /** True on the corrected or retracted article, false on the record of the notice itself */
        public readonly bool $isAboutThisArticle = true
    ) {
    }

    /**
     * What a reader of the Zenodo record sees.
     */
    public function text(string $locale): string
    {
        $label = __('plugins.generic.psgZenodo.notice.public.' . $this->type->value, ['date' => $this->date], $locale);
        $text = '<p><strong>' . htmlspecialchars($label) . '</strong></p>';
        if ($this->statement !== '') {
            $text .= '<p>' . nl2br(htmlspecialchars($this->statement)) . '</p>';
        }
        if ($this->doi) {
            $text .= '<p>https://doi.org/' . htmlspecialchars($this->doi) . '</p>';
        }
        return $text;
    }
}
