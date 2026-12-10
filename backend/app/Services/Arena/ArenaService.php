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
use App\Models\Gladiator;
use App\Services\Gladiators\BattleAftermath;
use App\Models\School;
use App\Repositories\ArenaRequestRepository;
use App\Repositories\BattleRepository;
use App\Repositories\EquipmentRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\TournamentRepository;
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
        private readonly TournamentRepository $tournaments,
        private readonly BattleAftermath $aftermath,
        private readonly EquipmentRepository $equipment,
        /** @var array<string, int> gladiators per school, by format (D-53) */
        private readonly array $teamSizes = ['1x1' => 1],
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
     * Sets the school's whole lineup: one gladiator and strategy per slot, as many as the format needs (D-53).
     * Clears both ready confirmations (D-40).
     *
     * @param list<array{gladiatorId: int, strategy: Strategy}> $lineup in lineup order, distinct gladiators
     */
    public function setLineup(int $userId, int $requestId, array $lineup): ArenaRequestView
    {
        $this->db->transaction(function () use ($userId, $requestId, $lineup): void {
            $school = $this->school($userId);
            $request = $this->lockOpen($requestId, $school->id);
            if ($request->joinerSchoolId === null) {
                throw new BusinessRuleException('waiting_for_opponent', 'Lineups are chosen once an opponent has joined.');
            }
            $size = $this->teamSize($request);
            if (count($lineup) !== $size) {
                throw new BusinessRuleException('lineup_size', "A {$request->format} lineup needs exactly {$size} " . ($size === 1 ? 'gladiator.' : 'gladiators.'));
            }
            // Same lock as release and purchase: the gladiators cannot be released while being entered.
            $this->schools->findByIdsForUpdate([$school->id]);
            foreach ($lineup as $member) {
                $this->checkEntrant($school->id, $request, $member['gladiatorId']);
            }
            $this->requests->saveLineup($request->id, $school->id, $lineup);
        });

        return $this->get($userId, $requestId);
    }

    private function checkEntrant(int $schoolId, ArenaRequest $request, int $gladiatorId): void
    {
        // Row lock: a tournament registration of the same gladiator waits for this transaction (and vice versa).
        $gladiator = $this->gladiators->findActiveForUpdate($schoolId, $gladiatorId)
            ?? throw new NotFoundException('Gladiator not found.');
        if ($this->tournaments->lockingRegistration($gladiator->id) !== null) {
            // D-56: gladiators registered for a tournament take no part in ordinary battles until it is over.
            throw new BusinessRuleException('gladiator_in_tournament', "{$gladiator->name} is registered for a tournament.");
        }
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
    }

    private function teamSize(ArenaRequest $request): int
    {
        return $this->teamSizes[$request->format] ?? 1;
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
            $size = $this->teamSize($request);
            if ($request->joinerSchoolId === null
                || count($entries[$request->creatorSchoolId] ?? []) !== $size
                || count($entries[$request->joinerSchoolId] ?? []) !== $size) {
                throw new BusinessRuleException('lineups_incomplete', 'Both schools must choose their lineup first.');
            }
            $this->requests->markReady($request->id, $school->id);
            foreach ($entries as $schoolId => $lineup) {
                if ($schoolId !== $school->id && !$lineup[0]->ready) {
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

        // Lineup order: side 0 then side 1, each in slot order (the simulator interleaves them itself).
        $setups = [];
        $members = [];
        foreach ([0, 1] as $side) {
            $schoolId = (int) $request->schoolOnSide($side);
            foreach ($entries[$schoolId] as $entry) {
                $gladiator = $this->gladiators->findActiveForUpdate($schoolId, $entry->gladiatorId)
                    ?? throw new BusinessRuleException('lineups_incomplete', 'A chosen gladiator is no longer available.');
                $gladiator = $gladiator->recoveredAt($this->recovery, $now);
                if ($gladiator->currentHealth < 1) {
                    throw new BusinessRuleException('gladiator_exhausted', "{$gladiator->name} has no health left to fight.");
                }
                $setup = new FighterSetup(
                    $side, $gladiator->id, $gladiator->name, $gladiator->class, $gladiator->traits,
                    $gladiator->currentHealth, $gladiator->maxHealth(), $entry->strategy,
                    // The set worn now (read under the gladiator lock) is frozen into the battle inputs (D-69).
                    $this->equipment->equippedBy($gladiator->id)?->combatData(),
                );
                $setups[] = $setup;
                $members[] = ['side' => $side, 'slot' => $entry->slot, 'gladiator' => $gladiator, 'setup' => $setup];
            }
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

        $healthAfter = $result->healthByGladiator();
        // Injuries, lower maximum health and capped current health (D-63).
        $this->aftermath->apply($result, $battleId, array_map(static fn (array $m): Gladiator => $m['gladiator'], $members), $now);
        foreach ($members as ['side' => $side, 'slot' => $slot, 'gladiator' => $gladiator, 'setup' => $setup]) {
            $school = $schools[$gladiator->schoolId];
            $arenaResult = ArenaResult::forSide($result, $side);
            // The reward is per school, paid once (recorded on the slot 0 row).
            $reward = $slot === 0 ? $this->rewards->for($arenaResult) : 0;

            $this->battles->addParticipant($battleId, [
                'side' => $side,
                'slot' => $slot,
                'school_id' => $school->id,
                'gladiator_id' => $gladiator->id,
                'gladiator_name' => $gladiator->name,
                'gladiator_class' => $gladiator->class->value,
                'strategy' => $setup->strategy->value,
                'result' => $arenaResult->value,
                'reward' => $reward,
                'health_before' => $gladiator->currentHealth,
                'health_after' => $healthAfter[$gladiator->id],
            ]);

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
        foreach ($this->requests->entries($request->id) as $schoolId => $lineup) {
            $side = $request->sideOf($schoolId);
            foreach ($lineup as $entry) {
                $gladiator = $this->gladiators->findActive($entry->schoolId, $entry->gladiatorId);
                if ($side !== null && $gladiator !== null) {
                    $lineups[$side][] = ['entry' => $entry, 'gladiator' => $gladiator->recoveredAt($this->recovery, $now)];
                }
            }
        }

        return new ArenaRequestView(
            $request,
            $request->sideOf($viewerSchoolId),
            $this->teamSize($request),
            $lineups,
            $request->status === ArenaRequest::FOUGHT ? $this->battles->idForRequest($request->id) : null,
        );
    }

    private function school(int $userId): School
    {
        return $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');
    }
}
