<?php

declare(strict_types=1);

namespace App\Services\Arena;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Domain\Arena\ArenaResult;
use App\Domain\Arena\ArenaRewards;
use App\Domain\Combat\BattleSimulator;
use App\Domain\Combat\FighterSetup;
use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\HealthRecovery;
use App\Models\ArenaRequest;
use App\Models\School;
use App\Repositories\ArenaRequestRepository;
use App\Repositories\BattleRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SchoolRepository;
use Random\Randomizer;

/**
 * Arena match requests (D-40) and the battle they end in.
 *
 * Locking: every change locks the request row first, then school rows in id order.
 * Nothing locks a school and then a request, so these transactions cannot deadlock.
 */
final class ArenaService
{
    private const int RECENT_BATTLES = 10;

    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly GladiatorRepository $gladiators,
        private readonly ArenaRequestRepository $requests,
        private readonly BattleRepository $battles,
        private readonly LedgerRepository $ledger,
        private readonly BattleSimulator $simulator,
        private readonly HealthRecovery $recovery,
        private readonly ArenaRewards $rewards,
        private readonly Randomizer $randomizer,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{joinable: list<ArenaRequest>, mine: list<ArenaRequestView>, battles: list<array<string, mixed>>}
     */
    public function overview(int $userId): array
    {
        $school = $this->school($userId);

        return [
            'joinable' => $this->requests->listJoinable($school->id),
            'mine' => array_map(
                fn (ArenaRequest $r): ArenaRequestView => $this->view($r, $school->id),
                $this->requests->listOpenFor($school->id),
            ),
            'battles' => $this->battles->recentForSchool($school->id, self::RECENT_BATTLES),
        ];
    }

    /**
     * @param list<GladiatorClass> $allowedClasses
     */
    public function create(int $userId, string $format, array $allowedClasses): ArenaRequestView
    {
        $school = $this->school($userId);
        $id = $this->requests->create($format, $allowedClasses, $school->id);

        return $this->get($userId, $id);
    }

    /**
     * Participants see their request in any state; others only while it waits for an opponent.
     */
    public function get(int $userId, int $requestId): ArenaRequestView
    {
        $school = $this->school($userId);
        $request = $this->requests->find($requestId) ?? throw new NotFoundException('Arena request not found.');
        $joinable = $request->isOpen() && $request->joinerSchoolId === null;
        if ($request->sideOf($school->id) === null && !$joinable) {
            throw new NotFoundException('Arena request not found.');
        }

        return $this->view($request, $school->id);
    }

    public function join(int $userId, int $requestId): ArenaRequestView
    {
        $this->db->transaction(function () use ($userId, $requestId): void {
            $school = $this->school($userId);
            $request = $this->lockOpen($requestId, $school->id, allowVisitor: true);
            if ($request->creatorSchoolId === $school->id) {
                throw new BusinessRuleException('own_request', 'You cannot join your own request.');
            }
            if ($request->joinerSchoolId === $school->id) {
                throw new BusinessRuleException('already_joined', 'You have already joined this request.');
            }
            if ($request->joinerSchoolId !== null) {
                // Taken requests are invisible to other schools, so they are reported as not found.
                throw new NotFoundException('Arena request not found.');
            }
            $this->requests->setJoiner($request->id, $school->id);
        });

        return $this->get($userId, $requestId);
    }

    /**
     * The joiner leaves before the battle; the request reopens for others (D-40).
     */
    public function leave(int $userId, int $requestId): void
    {
        $this->db->transaction(function () use ($userId, $requestId): void {
            $school = $this->school($userId);
            $request = $this->lockOpen($requestId, $school->id);
            if ($request->joinerSchoolId !== $school->id) {
                throw new BusinessRuleException('creator_cannot_leave', 'You created this request. Cancel it instead.');
            }
            $this->requests->deleteEntry($request->id, $school->id);
            $this->requests->setJoiner($request->id, null);
        });
    }

    /**
     * The creator cancels before the battle (D-40).
     */
    public function cancel(int $userId, int $requestId): void
    {
        $this->db->transaction(function () use ($userId, $requestId): void {
            $school = $this->school($userId);
            $request = $this->lockOpen($requestId, $school->id);
            if ($request->creatorSchoolId !== $school->id) {
                throw new BusinessRuleException('only_creator_can_cancel', 'Only the school that created this request can cancel it.');
            }
            $this->requests->close($request->id, ArenaRequest::CANCELLED, $this->clock->now());
        });
    }

    /**
     * Sets the school's gladiator and strategy. Clears both ready confirmations (D-40).
     */
    public function setLineup(int $userId, int $requestId, int $gladiatorId, Strategy $strategy): ArenaRequestView
    {
        $this->db->transaction(function () use ($userId, $requestId, $gladiatorId, $strategy): void {
            $school = $this->school($userId);
            $request = $this->lockOpen($requestId, $school->id);
            if ($request->joinerSchoolId === null) {
                throw new BusinessRuleException('waiting_for_opponent', 'Lineups are chosen once an opponent has joined.');
            }
            // Same lock as release and purchase: the gladiator cannot be released while being entered.
            $this->schools->findByIdsForUpdate([$school->id]);
            $gladiator = $this->gladiators->findActive($school->id, $gladiatorId)
                ?? throw new NotFoundException('Gladiator not found.');
            if (!$request->allows($gladiator->class)) {
                throw new BusinessRuleException('class_not_allowed', "{$gladiator->class->label()}s are not allowed in this request.");
            }
            $elsewhere = $this->requests->requestOfGladiator($gladiator->id);
            if ($elsewhere !== null && $elsewhere !== $request->id) {
                throw new BusinessRuleException('gladiator_busy', "{$gladiator->name} is already entered in another arena request.");
            }
            if ($gladiator->recoveredAt($this->recovery, $this->clock->now())->currentHealth < 1) {
                throw new BusinessRuleException('gladiator_exhausted', "{$gladiator->name} has no health left to fight.");
            }
            $this->requests->saveEntry($request->id, $school->id, $gladiator->id, $strategy);
        });

        return $this->get($userId, $requestId);
    }

    /**
     * Confirms the school is ready. The second confirmation runs the battle in the same transaction.
     *
     * @return int|null id of the battle, if this confirmation started it
     */
    public function ready(int $userId, int $requestId): ?int
    {
        return $this->db->transaction(function () use ($userId, $requestId): ?int {
            $school = $this->school($userId);
            $request = $this->lockOpen($requestId, $school->id);
            $entries = $this->requests->entries($request->id);
            if ($request->joinerSchoolId === null || count($entries) < 2) {
                throw new BusinessRuleException('lineups_incomplete', 'Both schools must choose a gladiator first.');
            }
            $this->requests->markReady($request->id, $school->id);
            foreach ($entries as $entry) {
                if ($entry->schoolId !== $school->id && !$entry->ready) {
                    return null;
                }
            }

            return $this->fight($request);
        });
    }

    /**
     * A fought battle with its event log. Only the two participating schools can see it.
     *
     * @return array{battle: array<string, mixed>, participants: list<array<string, mixed>>, viewerSide: int}
     */
    public function battle(int $userId, int $battleId): array
    {
        $school = $this->school($userId);
        $battle = $this->battles->find($battleId) ?? throw new NotFoundException('Battle not found.');
        $participants = $this->battles->participants($battleId);
        foreach ($participants as $participant) {
            if ((int) $participant['school_id'] === $school->id) {
                return ['battle' => $battle, 'participants' => $participants, 'viewerSide' => (int) $participant['side']];
            }
        }

        throw new NotFoundException('Battle not found.');
    }

    private function fight(ArenaRequest $request): int
    {
        $now = $this->clock->now();
        $entries = $this->requests->entries($request->id);
        $schools = $this->schools->findByIdsForUpdate([$request->creatorSchoolId, (int) $request->joinerSchoolId]);

        $setups = [];
        $gladiators = [];
        foreach ([0, 1] as $side) {
            $schoolId = (int) $request->schoolOnSide($side);
            $entry = $entries[$schoolId];
            $gladiator = $this->gladiators->findActiveForUpdate($schoolId, $entry->gladiatorId)
                ?? throw new BusinessRuleException('lineups_incomplete', 'A chosen gladiator is no longer available.');
            $gladiator = $gladiator->recoveredAt($this->recovery, $now);
            if ($gladiator->currentHealth < 1) {
                throw new BusinessRuleException('gladiator_exhausted', "{$gladiator->name} has no health left to fight.");
            }
            $gladiators[$side] = $gladiator;
            $setups[$side] = new FighterSetup(
                $side, $gladiator->id, $gladiator->name, $gladiator->class, $gladiator->traits,
                $gladiator->currentHealth, $gladiator->maxHealth(), $entry->strategy,
            );
        }

        $seed = $this->randomizer->getInt(0, PHP_INT_MAX);
        $result = $this->simulator->run($setups, $seed);

        $battleId = $this->battles->create(
            $request->id,
            $request->format,
            BattleSimulator::SCHEMA_VERSION,
            $seed,
            ['format' => $request->format, 'fighters' => array_map(static fn (FighterSetup $s): array => $s->toArray(), $setups)],
            $result->log,
            $result->outcome,
            $result->winnerSide,
            $result->ticks,
            $now,
        );

        foreach ([0, 1] as $side) {
            $gladiator = $gladiators[$side];
            $school = $schools[$gladiator->schoolId];
            $arenaResult = ArenaResult::forSide($result, $side);
            $reward = $this->rewards->for($arenaResult);

            $this->battles->addParticipant($battleId, [
                'side' => $side,
                'school_id' => $school->id,
                'gladiator_id' => $gladiator->id,
                'gladiator_name' => $gladiator->name,
                'gladiator_class' => $gladiator->class->value,
                'strategy' => $setups[$side]->strategy->value,
                'result' => $arenaResult->value,
                'reward' => $reward,
                'health_before' => $gladiator->currentHealth,
                'health_after' => $result->finalHealth[$side],
            ]);
            $this->gladiators->updateHealth($gladiator->id, $result->finalHealth[$side], $now);

            if ($reward > 0) {
                $balance = $school->balance + $reward;
                $this->schools->updateBalance($school->id, $balance);
                $this->ledger->record($school->id, LedgerRepository::ARENA_REWARD, $reward, $balance, 'battle', $battleId);
            }
        }

        $this->requests->close($request->id, ArenaRequest::FOUGHT, $now);

        return $battleId;
    }

    /**
     * Locks the request and checks it is open and (unless visitors are allowed) that the school takes part.
     */
    private function lockOpen(int $requestId, int $schoolId, bool $allowVisitor = false): ArenaRequest
    {
        $request = $this->requests->findForUpdate($requestId) ?? throw new NotFoundException('Arena request not found.');
        if (!$allowVisitor && $request->sideOf($schoolId) === null) {
            throw new NotFoundException('Arena request not found.');
        }
        if (!$request->isOpen()) {
            throw new BusinessRuleException('request_closed', 'This request is no longer open.');
        }

        return $request;
    }

    private function view(ArenaRequest $request, int $viewerSchoolId): ArenaRequestView
    {
        $now = $this->clock->now();
        $lineups = [];
        foreach ($this->requests->entries($request->id) as $entry) {
            $side = $request->sideOf($entry->schoolId);
            $gladiator = $this->gladiators->findActive($entry->schoolId, $entry->gladiatorId);
            if ($side !== null && $gladiator !== null) {
                $lineups[$side] = ['entry' => $entry, 'gladiator' => $gladiator->recoveredAt($this->recovery, $now)];
            }
        }

        return new ArenaRequestView(
            $request,
            $request->sideOf($viewerSchoolId),
            $lineups,
            $request->status === ArenaRequest::FOUGHT ? $this->battles->idForRequest($request->id) : null,
        );
    }

    private function school(int $userId): School
    {
        return $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');
    }
}
