<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Models\User;
use App\Presenters\ForgePresenter;
use App\Services\Forge\EquipmentService;
use App\Services\Forge\ForgeService;
use App\Validators\EquipmentValidator;

/**
 * The forge screen and purchases, and each gladiator's equipment. Every action answers with the refreshed screen.
 */
final class ForgeController
{
    public function __construct(
        private readonly ForgeService $forge,
        private readonly EquipmentService $equipment,
        private readonly EquipmentValidator $validator,
        private readonly ForgePresenter $presenter,
    ) {
    }

    public function show(Request $request): Response
    {
        return Response::json(['data' => $this->presenter->overview($this->forge->overview(self::userId($request)))]);
    }

    public function purchase(Request $request): Response
    {
        $data = $this->forge->purchase(self::userId($request), (int) $request->param('id'));

        return Response::json(['data' => $this->presenter->overview($data)]);
    }

    public function gladiatorEquipment(Request $request): Response
    {
        $data = $this->equipment->view(self::userId($request), (int) $request->param('id'));

        return Response::json(['data' => $this->presenter->gladiatorEquipment($data)]);
    }

    public function equip(Request $request): Response
    {
        $setId = $this->validator->setId($request->body());
        $data = $this->equipment->equip(self::userId($request), (int) $request->param('id'), $setId);

        return Response::json(['data' => $this->presenter->gladiatorEquipment($data)]);
    }

    public function unequip(Request $request): Response
    {
        $data = $this->equipment->unequip(self::userId($request), (int) $request->param('id'));

        return Response::json(['data' => $this->presenter->gladiatorEquipment($data)]);
    }

    private static function userId(Request $request): int
    {
        /** @var User $user */
        $user = $request->attribute('user');

        return $user->id;
    }
}
