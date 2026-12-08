<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Models\User;
use App\Presenters\GladiatorPresenter;
use App\Services\Trader\TraderService;

final class TraderController
{
    public function __construct(
        private readonly TraderService $trader,
        private readonly GladiatorPresenter $presenter,
    ) {
    }

    public function offers(Request $request): Response
    {
        $batch = $this->trader->currentBatch(self::userId($request));

        return Response::json(['data' => [
            'batchStartedAt' => $batch->startsAt->format(DATE_ATOM),
            'nextBatchAt' => $batch->nextBatchAt->format(DATE_ATOM),
            'offers' => array_map($this->presenter->offer(...), $batch->offers),
        ]]);
    }

    public function purchase(Request $request): Response
    {
        $gladiator = $this->trader->purchase(self::userId($request), (int) $request->param('id'));

        return Response::json(['data' => ['gladiator' => $this->presenter->gladiator($gladiator)]]);
    }

    private static function userId(Request $request): int
    {
        /** @var User $user */
        $user = $request->attribute('user');

        return $user->id;
    }
}
