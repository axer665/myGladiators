<?php

declare(strict_types=1);

namespace App\Domain\Combat;

/**
 * Mutable state of one fighter during a simulation. Internal to BattleSimulator.
 *
 * @internal
 */
final class Fighter
{
    public int $health;
    public int $energy;
    public int $fromX;
    public int $fromY;
    public int $toX;
    public int $toY;
    public int $moveStart = 0;
    public int $moveEnd = 0;
    /** No decision before this tick (moving, attacking, recovering, holding). */
    public int $busyUntil = 0;
    /** Energy does not recover before this tick (attack windup and recovery). */
    public int $attackBusyUntil = 0;
    /** Id of the attack this fighter is winding up; 0 = none. Changing it cancels the attack. */
    public int $pendingAttack = 0;
    /** Reach and resolution tick of the melee attack being wound up. */
    public int $pendingReach = 0;
    public int $pendingResolveAt = 0;
    public int $offBalanceUntil = 0;
    public int $immobilizedUntil = 0;
    public bool $resting = false;
    public bool $inStance = false;
    public bool $enteringStance = false;
    public int $stanceCooldownUntil = 0;
    public int $spears;
    public bool $hasNet;
    public bool $defeated = false;
    /** Small personal offset from the opponent's depth that this fighter aims for. */
    public int $depthOffset = 0;
    /** Current movement intent: approach, observe, retreat, or null (pick a new one). */
    public ?string $intent = null;
    public int $intentUntil = 0;
    public ?string $lastIntent = null;
    public int $retreatCooldownUntil = 0;
    /** Index of the enemy this fighter currently goes after (D-49); null before the first decision. */
    public ?int $target = null;
    /** Shield cover in progress (D-51): threat id, ally index, cover spot. */
    public ?array $covering = null;
    public int $coverCooldownUntil = 0;
    /** @var array<int, true> ids of threats this fighter has already decided about */
    public array $consideredThreats = [];

    /**
     * @param array<string, mixed> $kit
     * @param array<string, int> $strategy
     */
    public function __construct(
        public readonly int $index,
        public readonly FighterSetup $setup,
        public readonly array $kit,
        public readonly array $strategy,
        public readonly int $maxEnergy,
        int $x,
        int $y,
        /** Position in the team's lineup (0 = first). */
        public readonly int $slot = 0,
    ) {
        $this->health = $setup->health;
        $this->energy = $maxEnergy;
        $this->fromX = $this->toX = $x;
        $this->fromY = $this->toY = $y;
        $this->spears = (int) ($kit['spears'] ?? 0);
        $this->hasNet = (bool) ($kit['net'] ?? false);
    }

    /** @return array{int, int} */
    public function positionAt(int $tick): array
    {
        if ($tick >= $this->moveEnd || $this->moveEnd === $this->moveStart) {
            return [$this->toX, $this->toY];
        }
        if ($tick <= $this->moveStart) {
            return [$this->fromX, $this->fromY];
        }
        $done = $tick - $this->moveStart;
        $total = $this->moveEnd - $this->moveStart;
        return [
            $this->fromX + intdiv(($this->toX - $this->fromX) * $done, $total),
            $this->fromY + intdiv(($this->toY - $this->fromY) * $done, $total),
        ];
    }

    public function stopAt(int $tick): void
    {
        [$x, $y] = $this->positionAt($tick);
        $this->placeAt($tick, $x, $y);
    }

    public function placeAt(int $tick, int $x, int $y): void
    {
        $this->fromX = $this->toX = $x;
        $this->fromY = $this->toY = $y;
        $this->moveStart = $this->moveEnd = $tick;
    }

    /** Team = side (0 or 1). */
    public function team(): int
    {
        return $this->setup->side;
    }

    public function isAttacking(): bool
    {
        return $this->pendingAttack !== 0;
    }

    public function isImmobilized(int $tick): bool
    {
        return $tick < $this->immobilizedUntil;
    }

    public function spend(int $energy): void
    {
        $this->energy = max(0, $this->energy - $energy);
    }
}
