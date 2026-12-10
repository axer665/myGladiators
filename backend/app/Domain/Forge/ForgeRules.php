<?php

declare(strict_types=1);

namespace App\Domain\Forge;

use App\Domain\Gladiators\GladiatorClass;
use InvalidArgumentException;

/**
 * Forge numbers (D-66): offers and quality odds per level, bonus ranges, prices, storage capacity, set contents and
 * which bonuses each class's set can carry. Values from balance.php `forge`; the storage formula is the owner's.
 */
final readonly class ForgeRules
{
    public const int MAX_LEVEL = 10;

    /**
     * @param array<string, mixed> $forge balance.php `forge`
     * @param array<string, mixed> $combat balance.php `combat` (class kits and injury protection)
     */
    public function __construct(private array $forge, private array $combat)
    {
        if (($forge['offers_by_level'][1] ?? null) !== 2) {
            throw new InvalidArgumentException('The forge offers 2 sets at level 1.');
        }
    }

    /** Owner's rule: 4 sets at level 1, 2 more per level, 22 at level 10. */
    public static function storageCapacity(int $level): int
    {
        if ($level < 1 || $level > self::MAX_LEVEL) {
            throw new InvalidArgumentException("Unknown forge level {$level}.");
        }

        return 4 + ($level - 1) * 2;
    }

    public function offerCount(int $level): int
    {
        return (int) $this->byLevel($this->forge['offers_by_level'], $level);
    }

    /** @return array<string, int> quality => weight */
    public function qualityWeights(int $level): array
    {
        return $this->byLevel($this->forge['quality_weights_by_level'], $level);
    }

    /** @return array{int, int} inclusive bonus range in percent */
    public function bonusRange(Quality $quality): array
    {
        [$min, $max] = $this->forge['bonus_ranges'][$quality->value];

        return [(int) $min, (int) $max];
    }

    public function price(Quality $quality): int
    {
        return (int) $this->forge['prices'][$quality->value];
    }

    /** @return list<GladiatorClass> */
    public function classes(): array
    {
        return array_map(GladiatorClass::from(...), array_values($this->forge['classes']));
    }

    /** @return list<string> */
    public function components(GladiatorClass $class): array
    {
        return $this->forge['components'][$class->value];
    }

    /**
     * The configured attributes that apply to this class's equipment.
     *
     * @return list<EquipmentAttribute>
     */
    public function attributesFor(GladiatorClass $class): array
    {
        $kit = $this->combat['classes'][$class->value];
        $protection = $this->combat['injuries']['protection'][$class->value] ?? [];

        return array_values(array_filter(
            array_map(EquipmentAttribute::from(...), $this->forge['attributes']),
            static fn (EquipmentAttribute $a): bool => $a->appliesTo($kit, $protection),
        ));
    }

    /**
     * Value for the highest configured level not above $level.
     *
     * @param array<int, mixed> $table
     */
    private function byLevel(array $table, int $level): mixed
    {
        if ($level < 1 || $level > self::MAX_LEVEL) {
            throw new InvalidArgumentException("Unknown forge level {$level}.");
        }
        ksort($table);
        $value = $table[1];
        foreach ($table as $configured => $entry) {
            if ($configured <= $level) {
                $value = $entry;
            }
        }

        return $value;
    }
}
