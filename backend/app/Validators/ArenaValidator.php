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
     * @param array<string, mixed> $input
     * @return array{gladiatorId: int, strategy: Strategy}
     */
    public function lineup(array $input): array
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
