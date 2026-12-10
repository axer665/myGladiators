<?php

declare(strict_types=1);

namespace App\Validators;

use App\Core\Exceptions\ValidationException;
use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\GladiatorClass;

/**
 * Input of arena requests and lineups. Game rules (ownership, health, ...) are checked by ArenaService.
 */
final readonly class ArenaValidator
{
    /**
     * @param list<string> $formats formats that can be played now (D-37)
     */
    public function __construct(private array $formats)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @return array{format: string, allowedClasses: list<GladiatorClass>}
     */
    public function request(array $input): array
    {
        $errors = [];
        $format = $input['format'] ?? null;
        if (!is_string($format) || !in_array($format, $this->formats, true)) {
            $errors['format'] = 'Choose an available format.';
        }

        $classes = [];
        $raw = $input['allowedClasses'] ?? null;
        if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
            $errors['allowedClasses'] = 'Allow at least one class.';
        } else {
            foreach ($raw as $value) {
                $class = is_string($value) ? GladiatorClass::tryFrom($value) : null;
                if ($class === null) {
                    $errors['allowedClasses'] = 'Unknown gladiator class.';
                    break;
                }
                $classes[$class->value] = $class;
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return ['format' => (string) $format, 'allowedClasses' => array_values($classes)];
    }

    /**
     * A lineup: `{"fighters": [{"gladiatorId": 1, "strategy": "balanced"}, …]}` in lineup order, or the single
     * `{"gladiatorId": 1, "strategy": "balanced"}` of a 1x1 lineup. Whether the size fits the format is checked by
     * the arena service.
     *
     * @param array<string, mixed> $input
     * @return list<array{gladiatorId: int, strategy: Strategy}>
     */
    public function lineup(array $input): array
    {
        if (!array_key_exists('fighters', $input)) {
            return [$this->member($input)];
        }
        $fighters = $input['fighters'];
        if (!is_array($fighters) || $fighters === [] || !array_is_list($fighters) || count($fighters) > 5) {
            throw new ValidationException(['fighters' => 'Choose your gladiators.']);
        }
        $lineup = [];
        $ids = [];
        foreach ($fighters as $i => $fighter) {
            try {
                $member = $this->member(is_array($fighter) ? $fighter : []);
            } catch (ValidationException $e) {
                throw new ValidationException(array_combine(
                    array_map(static fn (string $k): string => "fighters.{$i}.{$k}", array_keys($e->errors())),
                    array_values($e->errors()),
                ));
            }
            if (isset($ids[$member['gladiatorId']])) {
                throw new ValidationException(["fighters.{$i}.gladiatorId" => 'Each gladiator can stand in the lineup only once.']);
            }
            $ids[$member['gladiatorId']] = true;
            $lineup[] = $member;
        }

        return $lineup;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{gladiatorId: int, strategy: Strategy}
     */
    private function member(array $input): array
    {
        $errors = [];
        $id = $input['gladiatorId'] ?? null;
        if (!is_int($id) || $id < 1) {
            $errors['gladiatorId'] = 'Choose a gladiator.';
        }
        $strategy = is_string($input['strategy'] ?? null) ? Strategy::tryFrom($input['strategy']) : null;
        if ($strategy === null) {
            $errors['strategy'] = 'Choose a strategy.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return ['gladiatorId' => (int) $id, 'strategy' => $strategy];
    }
}
