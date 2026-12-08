<?php
/**
 * @var string $csrfToken
 * @var array{username?: string, email?: string} $old
 * @var array<string, string> $errors
 */
$field = static fn (string $name): string => isset($errors[$name])
    ? '<p class="field__error" id="' . e($name) . '-error">' . e($errors[$name]) . '</p>'
    : '';
$invalid = static fn (string $name): string => isset($errors[$name])
    ? ' aria-invalid="true" aria-describedby="' . e($name) . '-error"'
    : '';
?>
<section class="auth">
    <div class="auth__card">
        <h1>Create an account</h1>

        <?php if ($errors !== []): ?>
            <div class="alert alert--error" role="alert">Please correct the errors below.</div>
        <?php endif; ?>

        <form method="post" action="/register" class="form" novalidate>
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

            <div class="field">
                <label for="username">Username</label>
                <input id="username" name="username" type="text" autocomplete="username" required
                       minlength="3" maxlength="24" pattern="[A-Za-z0-9_]+"
                       value="<?= e($old['username'] ?? '') ?>"<?= $invalid('username') ?>>
                <p class="field__hint">3–24 characters: letters, digits, and underscores.</p>
                <?= $field('username') ?>
            </div>

            <div class="field">
                <label for="email">Email address</label>
                <input id="email" name="email" type="email" autocomplete="email" required maxlength="254"
                       value="<?= e($old['email'] ?? '') ?>"<?= $invalid('email') ?>>
                <?= $field('email') ?>
            </div>

            <div class="field">
                <label for="password">Password</label>
                <input id="password" name="password" type="password" autocomplete="new-password" required
                       minlength="8"<?= $invalid('password') ?>>
                <p class="field__hint">At least 8 characters.</p>
                <?= $field('password') ?>
            </div>

            <div class="field">
                <label for="password_confirmation">Confirm password</label>
                <input id="password_confirmation" name="password_confirmation" type="password"
                       autocomplete="new-password" required<?= $invalid('password_confirmation') ?>>
                <?= $field('password_confirmation') ?>
            </div>

            <button type="submit" class="button button--primary button--block">Create account</button>
        </form>

        <p class="auth__switch">Already have an account? <a href="/login">Log in</a></p>
    </div>
</section>
