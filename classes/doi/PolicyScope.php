<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/PolicyScope.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The levels a DOI policy can be set for, nearest to the article first.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

enum PolicyScope: string
{
    /** Set for one article by someone allowed to, with a reason */
    case Article = 'article';
    /** What applied when the article was published. Later changes of the policies do not reach it. */
    case Published = 'published';
    case Section = 'section';
    case Journal = 'journal';
    case Group = 'group';
}
