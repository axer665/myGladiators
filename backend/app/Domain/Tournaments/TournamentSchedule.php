<?php

declare(strict_types=1);

namespace App\Domain\Tournaments;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The fixed tournament timetable (D-54). Cycles start every `cycle_hours` hours, aligned to midnight UTC. Relative to
 * a cycle start: registration until `registration_minutes`, then per round a preparation window (selection) from
 * `prepare_at` until `fight_at`, when the round is fought.
 */
final readonly class TournamentSchedule
{
    public const string REGISTRATION = 'registration';
    public const string PREPARATION = 'preparation';
    public const string FIGHTING = 'fighting';
    public const string FINISHED = 'finished';

    private int $cycleSeconds;

    /**
     * @param array<int, array{name: string, prepare_at: int, fight_at: int}> $rounds keyed 1..3
     */
    public function __construct(int $cycleHours, private int $registrationMinutes, private array $rounds)
    {
        if ($cycleHours < 1 || 24 % $cycleHours !== 0) {
            throw new InvalidArgumentException('cycle_hours must divide 24.');
        }
        $this->cycleSeconds = $cycleHours * 3600;
        $previous = $registrationMinutes;
        foreach ([1, 2, 3] as $round) {
            $r = $rounds[$round] ?? throw new InvalidArgumentException("Round {$round} is not configured.");
            if ($r['prepare_at'] < $previous || $r['fight_at'] <= $r['prepare_at']) {
                throw new InvalidArgumentException('Tournament rounds must follow registration and each other.');
            }
            $previous = $r['fight_at'];
        }
        if ($previous * 60 >= $this->cycleSeconds) {
            throw new InvalidArgumentException('A tournament must end before the next cycle starts.');
        }
    }

    /** Start of the cycle that contains $now (the latest registration start at or before $now). */
    public function cycleStart(DateTimeImmutable $now): DateTimeImmutable
    {
        $start = intdiv($now->getTimestamp(), $this->cycleSeconds) * $this->cycleSeconds;

        return self::utc($start);
    }

    public function nextCycleStart(DateTimeImmutable $now): DateTimeImmutable
    {
        return self::utc($this->cycleStart($now)->getTimestamp() + $this->cycleSeconds);
    }

    public function registrationCloses(DateTimeImmutable $cycle): DateTimeImmutable
    {
        return $this->at($cycle, $this->registrationMinutes);
    }

    public function prepareAt(DateTimeImmutable $cycle, int $round): DateTimeImmutable
    {
        return $this->at($cycle, $this->rounds[$round]['prepare_at']);
    }

    public function fightAt(DateTimeImmutable $cycle, int $round): DateTimeImmutable
    {
        return $this->at($cycle, $this->rounds[$round]['fight_at']);
    }

    public function roundName(int $round): string
    {
        return $this->rounds[$round]['name'];
    }

    public function isRegistrationOpen(DateTimeImmutable $cycle, DateTimeImmutable $now): bool
    {
        return $now >= $cycle && $now < $this->registrationCloses($cycle);
    }

    /** Whether players may choose their gladiator for $round right now. */
    public function isPreparing(DateTimeImmutable $cycle, int $round, DateTimeImmutable $now): bool
    {
        return $now >= $this->prepareAt($cycle, $round) && $now < $this->fightAt($cycle, $round);
    }

    /**
     * Where the timetable of $cycle stands at $now: the stage, the round it concerns (null for registration and
     * after the final) and the next scheduled time (null after the final).
     *
     * @return array{stage: string, round: int|null, until: DateTimeImmutable|null}
     */
    public function stageAt(DateTimeImmutable $cycle, DateTimeImmutable $now): array
    {
        if ($now < $this->registrationCloses($cycle)) {
            return ['stage' => self::REGISTRATION, 'round' => null, 'until' => $this->registrationCloses($cycle)];
        }
        foreach ([1, 2, 3] as $round) {
            if ($now < $this->prepareAt($cycle, $round)) {
                // Results of the previous round are shown until preparation for this one opens.
                return ['stage' => self::FIGHTING, 'round' => $round - 1, 'until' => $this->prepareAt($cycle, $round)];
            }
            if ($now < $this->fightAt($cycle, $round)) {
                return ['stage' => self::PREPARATION, 'round' => $round, 'until' => $this->fightAt($cycle, $round)];
            }
        }

        return ['stage' => self::FINISHED, 'round' => 3, 'until' => null];
    }

    /**
     * The daily registration start times, e.g. ["00:00", "04:00", …].
     *
     * @return list<string>
     */
    public function dailyStarts(): array
    {
        $times = [];
        for ($s = 0; $s < 86400; $s += $this->cycleSeconds) {
            $times[] = sprintf('%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60));
        }

        return $times;
    }

    private function at(DateTimeImmutable $cycle, int $minutes): DateTimeImmutable
    {
        return self::utc($cycle->getTimestamp() + $minutes * 60);
    }

    private static function utc(int $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));
    }
}
