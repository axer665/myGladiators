<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Core\Database;
use App\Core\Exceptions\ValidationException;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\School\SchoolService;
use App\Validators\RegistrationValidator;
use PDOException;

/**
 * Creates an account and the player's school in one transaction.
 */
final class RegistrationService
{
    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly SchoolService $schools,
        private readonly RegistrationValidator $validator,
    ) {
    }

    /**
     * @param array<string, mixed> $input username, email, password, password_confirmation
     * @throws ValidationException
     */
    public function register(array $input): User
    {
        $data = $this->validator->validate($input);
        $passwordHash = password_hash($data['password'], PASSWORD_DEFAULT);

        return $this->db->transaction(function () use ($data, $passwordHash): User {
            $errors = [];
            if ($this->users->usernameExists($data['username'])) {
                $errors['username'] = 'This username is already taken.';
            }
            if ($this->users->emailExists($data['email'])) {
                $errors['email'] = 'This email address is already registered.';
            }
            if ($errors !== []) {
                throw new ValidationException($errors);
            }

            try {
                $user = $this->users->create($data['username'], $data['email'], $passwordHash);
            } catch (PDOException $e) {
                // Another request registered the same name or email between the check and the insert.
                if (Database::isUniqueViolation($e)) {
                    throw new ValidationException([
                        'username' => 'This username or email address is already registered.',
                    ]);
                }
                throw $e;
            }

            $this->schools->found($user->id);

            return $user;
        });
    }
}
