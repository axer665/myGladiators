<?php

declare(strict_types=1);

namespace Tests\Unit\Validators;

use App\Core\Exceptions\ValidationException;
use App\Validators\RegistrationValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegistrationValidatorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function valid(array $overrides = []): array
    {
        return $overrides + [
            'username' => 'Spartacus_73',
            'email' => 'spartacus@example.com',
            'password' => 'correct horse',
            'password_confirmation' => 'correct horse',
        ];
    }

    public function testAcceptsValidInputAndNormalizes(): void
    {
        $result = (new RegistrationValidator())->validate(self::valid([
            'username' => '  Spartacus_73 ',
            'email' => ' Spartacus@Example.COM ',
        ]));

        self::assertSame('Spartacus_73', $result['username']);
        self::assertSame('spartacus@example.com', $result['email']);
        self::assertSame('correct horse', $result['password']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidInputs(): array
    {
        return [
            'missing username' => [['username' => ''], 'username'],
            'username too short' => [['username' => 'ab'], 'username'],
            'username too long' => [['username' => str_repeat('a', 25)], 'username'],
            'username bad characters' => [['username' => 'max power'], 'username'],
            'username non-ascii' => [['username' => 'Максим'], 'username'],
            'username not a string' => [['username' => ['x']], 'username'],
            'missing email' => [['email' => ''], 'email'],
            'invalid email' => [['email' => 'not-an-email'], 'email'],
            'email too long' => [['email' => str_repeat('a', 250) . '@example.com'], 'email'],
            'missing password' => [['password' => '', 'password_confirmation' => ''], 'password'],
            'password too short' => [['password' => 'short', 'password_confirmation' => 'short'], 'password'],
            'password over 72 bytes' => [['password' => str_repeat('p', 73), 'password_confirmation' => str_repeat('p', 73)], 'password'],
            'confirmation mismatch' => [['password_confirmation' => 'different'], 'password_confirmation'],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidInput(array $overrides, string $field): void
    {
        try {
            (new RegistrationValidator())->validate(self::valid($overrides));
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->errors());
        }
    }

    public function testReportsAllFieldErrorsAtOnce(): void
    {
        try {
            (new RegistrationValidator())->validate([]);
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertSame(['username', 'email', 'password'], array_keys($e->errors()));
        }
    }

    public function testErrorMessagesNeverContainThePassword(): void
    {
        try {
            (new RegistrationValidator())->validate(self::valid(['password' => 'secret-pass-1', 'password_confirmation' => 'other']));
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertStringNotContainsString('secret-pass-1', implode(' ', $e->errors()));
        }
    }
}
