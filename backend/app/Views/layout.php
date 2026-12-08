<?php
/**
 * Layout for server-rendered public pages.
 *
 * @var string $content
 * @var string $title
 * @var \App\Models\User|null $user
 * @var string|null $csrfToken
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
    <link rel="stylesheet" href="/static/src/styles/main.css">
</head>
<body class="public">
<header class="site-header">
    <div class="container site-header__inner">
        <a class="brand" href="/">Gladiator School</a>
        <nav class="site-nav" aria-label="Account">
            <?php if ($user !== null): ?>
                <a class="button button--primary" href="/school">Go to your school</a>
                <form method="post" action="/logout" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="link-button">Log out</button>
                </form>
            <?php else: ?>
                <a href="/login">Log in</a>
                <a class="button button--primary" href="/register">Register</a>
            <?php endif; ?>
        </nav>
    </div>
</header>
<main>
<?= $content ?>
</main>
<footer class="site-footer">
    <div class="container">A browser game about running a gladiator school. Work in progress.</div>
</footer>
</body>
</html>
