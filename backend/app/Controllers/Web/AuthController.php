<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Csrf;
use App\Core\Exceptions\ValidationException;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Auth\AuthService;
use App\Services\Auth\RegistrationService;

/**
 * Registration, login and logout pages (server-rendered forms).
 */
final class AuthController
{
    public function __construct(
        private readonly View $view,
        private readonly AuthService $auth,
        private readonly RegistrationService $registration,
        private readonly Csrf $csrf,
    ) {
    }

    public function showRegister(Request $request): Response
    {
        return $this->registerForm();
    }

    public function register(Request $request): Response
    {
        try {
            $user = $this->registration->register($request->body());
        } catch (ValidationException $e) {
            return $this->registerForm(
                ['username' => $request->string('username'), 'email' => $request->string('email')],
                $e->errors(),
                422,
            );
        }

        $this->auth->login($user);

        return Response::redirect('/school');
    }

    public function showLogin(Request $request): Response
    {
        return $this->loginForm();
    }

    public function login(Request $request): Response
    {
        $login = $request->string('login');
        $user = $this->auth->attempt($login, $request->string('password'));

        if ($user === null) {
            return $this->loginForm($login, 'Invalid username/email or password.', 422);
        }

        $this->auth->login($user);

        return Response::redirect('/school');
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout();

        return Response::redirect('/');
    }

    /**
     * Passwords are never echoed back into the form.
     *
     * @param array{username?: string, email?: string} $old
     * @param array<string, string> $errors
     */
    private function registerForm(array $old = [], array $errors = [], int $status = 200): Response
    {
        return Response::html($this->view->render('auth/register', [
            'title' => 'Register',
            'user' => null,
            'csrfToken' => $this->csrf->token(),
            'old' => $old,
            'errors' => $errors,
        ]), $status);
    }

    private function loginForm(string $login = '', ?string $error = null, int $status = 200): Response
    {
        return Response::html($this->view->render('auth/login', [
            'title' => 'Log in',
            'user' => null,
            'csrfToken' => $this->csrf->token(),
            'login' => $login,
            'error' => $error,
        ]), $status);
    }
}
