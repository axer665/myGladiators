<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Core\Csrf;
use App\Core\Session\Session;
use App\Models\User;
use App\Repositories\UserRepository;

/**
 * Login, logout, and "who is the current user" for session-based authentication.
 */
final class AuthService
{
    public const string SESSION_KEY = 'user_id';

    public function __construct(
        private readonly UserRepository $users,
        private readonly Session $session,
        private readonly Csrf $csrf,
    ) {
    }

    /**
     * Checks credentials. $login is a username, or an email address when it contains "@".
     * Returns null for an unknown user or a wrong password (callers must not tell them apart).
     */
    public function attempt(string $login, string $password): ?User
    {
        $login = trim($login);
        if ($login === '' || $password === '') {
            return null;
        }

        $user = str_contains($login, '@')
            ? $this->users->findByEmail($login)
            : $this->users->findByUsername($login);

        if ($user === null) {
            // Spend comparable time to a real check so response timing does not reveal which accounts exist.
            password_verify($password, self::dummyHash());

            return null;
        }

        if (!password_verify($password, $user->passwordHash)) {
            return null;
        }

        if (password_needs_rehash($user->passwordHash, PASSWORD_DEFAULT)) {
            $this->users->updatePasswordHash($user->id, password_hash($password, PASSWORD_DEFAULT));
        }

        return $user;
    }

    /**
     * Starts an authenticated session. The session id and CSRF token are
     * regenerated to prevent session fixation.
     */
    public function login(User $user): void
    {
        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, $user->id);
        $this->csrf->regenerate();
    }

    public function logout(): void
    {
        $this->session->destroy();
    }

    public function user(): ?User
    {
        $id = $this->session->get(self::SESSION_KEY);
        if (!is_int($id)) {
            return null;
        }

        $user = $this->users->findById($id);
        if ($user === null) {
            // The account no longer exists; drop the stale session state.
            $this->session->remove(self::SESSION_KEY);
        }

        return $user;
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= password_hash('dummy-password-for-timing', PASSWORD_DEFAULT);
    }
}
