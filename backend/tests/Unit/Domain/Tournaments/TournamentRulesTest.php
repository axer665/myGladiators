<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Tournaments;

use App\Domain\Tournaments\AutomaticSelection;
use App\Domain\Tournaments\Bracket;
use App\Domain\Tournaments\GroupFormation;
use App\Domain\Tournaments\MatchDecision;
use App\Domain\Tournaments\TournamentSchedule;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TournamentRulesTest extends TestCase
{
    private static function schedule(): TournamentSchedule
    {
        $t = (require dirname(__DIR__, 4) . '/config/balance.php')['tournaments'];

        return new TournamentSchedule($t['cycle_hours'], $t['registration_minutes'], $t['rounds']);
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public function testCyclesStartEveryFourHoursFromMidnightUtc(): void
    {
        $s = self::schedule();
        self::assertSame(['00:00', '04:00', '08:00', '12:00', '16:00', '20:00'], $s->dailyStarts());
        self::assertEquals(self::at('2026-12-10 12:00'), $s->cycleStart(self::at('2026-12-10 12:17:45')));
        self::assertEquals(self::at('2026-12-10 12:00'), $s->cycleStart(self::at('2026-12-10 15:59:59')));
        self::assertEquals(self::at('2026-12-11 00:00'), $s->nextCycleStart(self::at('2026-12-10 23:00')));
    }

    public function testTheTimetableOfOneCycle(): void
    {
        $s = self::schedule();
        $cycle = self::at('2026-12-10 12:00');
        self::assertEquals(self::at('2026-12-10 12:30'), $s->registrationCloses($cycle));
        self::assertEquals(self::at('2026-12-10 12:30'), $s->prepareAt($cycle, 1));
        self::assertEquals(self::at('2026-12-10 12:45'), $s->fightAt($cycle, 1));
        self::assertEquals(self::at('2026-12-10 12:55'), $s->prepareAt($cycle, 2));
        self::assertEquals(self::at('2026-12-10 13:10'), $s->fightAt($cycle, 2));
        self::assertEquals(self::at('2026-12-10 13:20'), $s->prepareAt($cycle, 3));
        self::assertEquals(self::at('2026-12-10 13:30'), $s->fightAt($cycle, 3));

        $stages = [
            '12:00' => ['registration', null], '12:29:59' => ['registration', null],
            '12:30' => ['preparation', 1], '12:44:59' => ['preparation', 1],
            '12:45' => ['fighting', 1], '12:54' => ['fighting', 1],
            '12:55' => ['preparation', 2], '13:10' => ['fighting', 2],
            '13:20' => ['preparation', 3], '13:30' => ['finished', 3], '15:59' => ['finished', 3],
        ];
        foreach ($stages as $time => [$stage, $round]) {
            $at = $s->stageAt($cycle, self::at("2026-12-10 {$time}"));
            self::assertSame([$stage, $round], [$at['stage'], $at['round']], $time);
        }
        self::assertTrue($s->isRegistrationOpen($cycle, self::at('2026-12-10 12:29:59')));
        self::assertFalse($s->isRegistrationOpen($cycle, self::at('2026-12-10 12:30')));
        self::assertTrue($s->isPreparing($cycle, 2, self::at('2026-12-10 13:09:59')));
        self::assertFalse($s->isPreparing($cycle, 2, self::at('2026-12-10 13:10')));
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function distributions(): array
    {
        return [
            '8 players' => [8, 1, 0],
            '16 players' => [16, 2, 0],
            '200 players' => [200, 25, 0],
            '205 players' => [205, 25, 5],
            '5 players' => [5, 0, 5],
            'nobody' => [0, 0, 0],
        ];
    }

    #[DataProvider('distributions')]
    public function testPlayersAreSplitIntoCompleteGroupsOfEightInRegistrationOrder(int $players, int $tournaments, int $excluded): void
    {
        $split = (new GroupFormation(8))->form($players === 0 ? [] : range(1, $players));
        self::assertCount($tournaments, $split['groups']);
        self::assertCount($excluded, $split['excluded']);
        foreach ($split['groups'] as $n => $group) {
            self::assertSame(range($n * 8 + 1, $n * 8 + 8), $group, 'consecutive registrations, in order');
        }
        // The last ones to register are the ones left out.
        self::assertSame($excluded === 0 ? [] : range($players - $excluded + 1, $players), $split['excluded']);
        self::assertSame(['tournaments' => $tournaments, 'remaining' => $excluded], (new GroupFormation(8))->preview($players));
    }

    public function testTheBracketHasFourTwoAndOneMatches(): void
    {
        self::assertSame([4, 2, 1], [Bracket::matchesIn(1), Bracket::matchesIn(2), Bracket::matchesIn(3)]);
        self::assertSame([[1, 2], [3, 4], [5, 6], [7, 8]], Bracket::quarterfinals(range(1, 8)));
        self::assertSame([[2, 3], [6, 8]], Bracket::nextRound([2, 3, 6, 8]));
        self::assertSame([[3, 8]], Bracket::nextRound([3, 8]));
        $this->expectException(\InvalidArgumentException::class);
        Bracket::quarterfinals(range(1, 7));
    }

    public function testWhoAdvances(): void
    {
        $won = MatchDecision::fromBattle(1, [0, 40], [100, 100], 0);
        self::assertSame([1, 'fight'], [$won->winnerSide, $won->decidedBy]);

        // Draw at the time limit: more health in percent of the maximum, not in points.
        $draw = MatchDecision::fromBattle(null, [50, 45], [100, 80], 0);
        self::assertSame([1, 'health'], [$draw->winnerSide, $draw->decidedBy], '45/80 > 50/100');
        $equal = MatchDecision::fromBattle(null, [40, 32], [100, 80], 1);
        self::assertSame([1, 'tiebreak'], [$equal->winnerSide, $equal->decidedBy], 'equal percentage: earlier registrant');

        $technical = MatchDecision::forfeit(false, true, 0);
        self::assertSame([1, 'technical'], [$technical->winnerSide, $technical->decidedBy]);
        $double = MatchDecision::forfeit(false, false, 1);
        self::assertSame([1, 'double_technical'], [$double->winnerSide, $double->decidedBy]);
    }

    public function testTheAutomaticChoiceIsTheHealthiestThenTheEarliestRegistered(): void
    {
        $roster = [
            ['gladiatorId' => 10, 'position' => 0, 'health' => 40],
            ['gladiatorId' => 11, 'position' => 1, 'health' => 90],
            ['gladiatorId' => 12, 'position' => 2, 'health' => 90],
            ['gladiatorId' => 13, 'position' => 3, 'health' => 0],
        ];
        self::assertSame(11, AutomaticSelection::choose($roster));
        self::assertSame(11, AutomaticSelection::choose(array_reverse($roster)), 'independent of list order');
        self::assertNull(AutomaticSelection::choose(array_map(static fn (array $m): array => [...$m, 'health' => 0], $roster)));
    }
}
