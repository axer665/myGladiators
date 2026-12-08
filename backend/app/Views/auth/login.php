<?php
/**
 * @var string $csrfToken
 * @var string $login
 * @var string|null $error
 */
?>
<section class="auth">
    <div class="auth__card">
        <h1>Log in</h1>

        <?php if ($error !== null): ?>
            <div class="alert alert--error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="/login" class="form" novalidate>
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

            <div class="field">
                <label for="login">Username or email</label>
                <input id="login" name="login" type="text" autocomplete="username" required
                       value="<?= e($login) ?>">
            </div>

            <div class="field">
                <label for="password">Password</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
            </div>

            <button type="submit" class="button button--primary button--block">Log in</button>
        </form>

        <p class="auth__switch">New here? <a href="/register">Create an account</a></p>
    </div>
</section>
