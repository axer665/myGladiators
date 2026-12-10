<?php

declare(strict_types=1);

namespace App\Validators;

use App\Core\Exceptions\ValidationException;
use App\Domain\Combat\Strategy;

/**
 * Shape of tournament requests. Whether the gladiators may enter is decided by TournamentService.
 */
final readonly class TournamentValidator
{
    public function __construct(private int $rosterSize)
    {
    }

    /**
     * `{"gladiatorIds": [id, id, id, id]}`: exactly `rosterSize` different gladiators.
     *
     * @param array<string, mixed> $input
     * @return list<int>
     */
    public function registration(array $input): array
    {
        $ids = $input['gladiatorIds'] ?? null;
        if (!is_array($ids) || !array_is_list($ids)) {
            throw new ValidationException(['gladiatorIds' => "Choose {$this->rosterSize} gladiators."]);
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new ValidationException(['gladiatorIds' => 'Unknown gladiator.']);
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new ValidationException(['gladiatorIds' => 'Each gladiator can be chosen only once.']);
        }
        if (count($ids) !== $this->rosterSize) {
            throw new ValidationException(['gladiatorIds' => "Choose exactly {$this->rosterSize} gladiators."]);
        }

        return $ids;
    }

    /**
     * `{"gladiatorId": id, "strategy": "balanced"}`.
     *
     * @param array<string, mixed> $input
     * @return array{gladiatorId: int, strategy: Strategy}
     */
    public function selection(array $input): array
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
