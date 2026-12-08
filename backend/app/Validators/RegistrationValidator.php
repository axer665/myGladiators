<?php

declare(strict_types=1);

namespace App\Validators;

use App\Core\Exceptions\ValidationException;

/**
 * Format rules for registration (uniqueness is checked by the service).
 *
 * Rules (decision log D-03):
 *  - username: 3–24 characters, letters, digits, underscore; unique case-insensitively
 *  - email: valid address, max 254 characters, stored lower-case
 *  - password: 8–72 bytes (72 is bcrypt's input limit), must match confirmation
 */
final class RegistrationValidator
{
    public const int USERNAME_MIN = 3;
    public const int USERNAME_MAX = 24;
    public const int EMAIL_MAX = 254;
    public const int PASSWORD_MIN = 8;
    public const int PASSWORD_MAX_BYTES = 72;

    /**
     * @param array<string, mixed> $input
     * @return array{username: string, email: string, password: string}
     * @throws ValidationException
     */
    public function validate(array $input): array
    {
        $username = trim(self::stringValue($input, 'username'));
        $email = strtolower(trim(self::stringValue($input, 'email')));
        $password = self::stringValue($input, 'password');
        $confirmation = self::stringValue($input, 'password_confirmation');

        $errors = [];

        if ($username === '') {
            $errors['username'] = 'Enter a username.';
        } elseif (preg_match('/^[A-Za-z0-9_]+$/', $username) !== 1) {
            $errors['username'] = 'Use only letters, digits, and underscores.';
        } elseif (strlen($username) < self::USERNAME_MIN || strlen($username) > self::USERNAME_MAX) {
            $errors['username'] = sprintf(
                'The username must be %d to %d characters long.',
                self::USERNAME_MIN,
                self::USERNAME_MAX,
            );
        }

        if ($email === '') {
            $errors['email'] = 'Enter an email address.';
        } elseif (strlen($email) > self::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Enter a valid email address.';
        }

        if ($password === '') {
            $errors['password'] = 'Enter a password.';
        } elseif (mb_strlen($password, 'UTF-8') < self::PASSWORD_MIN) {
            $errors['password'] = sprintf('The password must be at least %d characters long.', self::PASSWORD_MIN);
        } elseif (strlen($password) > self::PASSWORD_MAX_BYTES) {
            $errors['password'] = 'The password is too long.';
        }

        if (!isset($errors['password']) && !hash_equals($password, $confirmation)) {
            $errors['password_confirmation'] = 'The passwords do not match.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return ['username' => $username, 'email' => $email, 'password' => $password];
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function stringValue(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}
