<?php
/**
 * Game shell for authenticated users. The JavaScript application renders into #app.
 *
 * @var string $csrfToken
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($csrfToken) ?>">
    <title>Gladiator School</title>
    <link rel="stylesheet" href="/static/src/styles/main.css">
    <script type="module" src="/static/src/app/bootstrap.js"></script>
</head>
<body class="game">
<div id="app">
    <p class="app-loading">Loading your school…</p>
</div>
<noscript>
    <p class="app-loading">The game needs JavaScript to run.</p>
</noscript>
</body>
</html>
