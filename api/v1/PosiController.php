<?php

/**
 * @file plugins/generic/psgZenodo/api/v1/PosiController.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief GET /{journal}/api/v1/psgZenodoPosi: the optional feed for POSI.
 */

namespace APP\plugins\generic\psgZenodo\api\v1;

use APP\plugins\generic\psgZenodo\classes\posi\PosiFeed;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use PKP\core\PKPBaseController;
use PKP\core\PKPRequest;
use PKP\security\authorization\ContextRequiredPolicy;
use Throwable;

class PosiController extends PKPBaseController
{
    private const PAGE_SIZE = 100;

    public function getHandlerPath(): string
    {
        return 'psgZenodoPosi';
    }

    public function getRouteGroupMiddleware(): array
    {
        return ['has.context'];
    }

    public function getGroupRoutes(): void
    {
        Route::get('', $this->getMany(...))->name('psgZenodoPosi.getMany');
    }

    public function authorize(PKPRequest $request, array &$args, array $roleAssignments): bool
    {
        $this->addPolicy(new ContextRequiredPolicy($request));
        return parent::authorize($request, $args, $roleAssignments);
    }

    /**
     * Looks the same whether the feed is off or the key is wrong.
     */
    public function getMany(Request $illuminateRequest): JsonResponse
    {
        $context = $this->getRequest()->getContext();
        $feed = app(PosiFeed::class);
        if (!$feed->isOpenTo($context, $illuminateRequest->header('X-Posi-Key'))) {
            return response()->json(['error' => __('api.404.resourceNotFound')], Response::HTTP_NOT_FOUND);
        }
        $since = null;
        if ($illuminateRequest->query('changedSince')) {
            try {
                $since = Carbon::parse((string) $illuminateRequest->query('changedSince'))->format('Y-m-d H:i:s');
            } catch (Throwable) {
                return response()->json(['error' => 'changedSince'], Response::HTTP_BAD_REQUEST);
            }
        }
        $offset = max(0, (int) $illuminateRequest->query('offset', '0'));
        $limit = min(self::PAGE_SIZE, max(1, (int) $illuminateRequest->query('count', (string) self::PAGE_SIZE)));
        return response()->json($feed->page($context, $limit, $offset, $since) + ['offset' => $offset, 'count' => $limit]);
    }
}
