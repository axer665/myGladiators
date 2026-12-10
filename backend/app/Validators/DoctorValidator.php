<?php

declare(strict_types=1);

namespace App\Validators;

use App\Core\Exceptions\ValidationException;

/**
 * Shape of doctor requests. Whether the treatment is allowed is decided by DoctorService.
 */
final readonly class DoctorValidator
{
    /**
     * `{"injuryId": id}`.
     *
     * @param array<string, mixed> $input
     */
    public function treatment(array $input): int
    {
        $id = $input['injuryId'] ?? null;
        if (!is_int($id) || $id < 1) {
            throw new ValidationException(['injuryId' => 'Choose an injury to treat.']);
        }

        return $id;
    }
}
