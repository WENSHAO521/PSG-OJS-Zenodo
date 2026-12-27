<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/NoticeType.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Changes made to an article after publication.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum NoticeType: string
{
    case MetadataCorrection = 'metadata_correction';
    case MinorCorrection = 'minor_correction';
    case MajorCorrection = 'major_correction';
    case NewVersion = 'new_version';
    case CorrectionNotice = 'correction_notice';
    case RetractionNotice = 'retraction_notice';
    case ExpressionOfConcern = 'expression_of_concern';
    case Withdrawal = 'withdrawal';
    case Republication = 'republication';

    /**
     * The state the original article takes on, or null when the notice does not change it.
     */
    public function lifecycle(): ?LifecycleStatus
    {
        return match ($this) {
            self::MinorCorrection, self::MajorCorrection, self::CorrectionNotice => LifecycleStatus::Corrected,
            self::RetractionNotice => LifecycleStatus::Retracted,
            self::ExpressionOfConcern => LifecycleStatus::Concern,
            self::Withdrawal => LifecycleStatus::Withdrawn,
            self::MetadataCorrection, self::NewVersion, self::Republication => null,
        };
    }

    /**
     * Whether the notice has to say something to the reader on the Zenodo record.
     */
    public function needsStatement(): bool
    {
        return $this->lifecycle() !== null;
    }
}
