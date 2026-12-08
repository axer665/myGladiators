<?php
/**
 * @var int $status
 * @var string $message
 */
?>
<section class="auth">
    <div class="auth__card">
        <h1><?= $status === 404 ? 'Page not found' : 'Something went wrong' ?></h1>
        <p><?= e($message) ?></p>
        <p><a href="/">Back to the home page</a></p>
    </div>
</section>
