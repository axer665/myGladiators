<?php
/**
 * Public landing page. Must never show private player data.
 *
 * @var \App\Models\User|null $user
 */
$primaryHref = $user !== null ? '/school' : '/register';
$primaryLabel = $user !== null ? 'Go to your school' : 'Play now';
?>
<section class="hero">
    <div class="container hero__inner">
        <div class="hero__text">
            <h1>Gladiator School</h1>
            <p class="hero__tagline">Train them. Equip them. Send them into the arena.</p>
            <p>
                Run your own school of gladiators. Recruit fighters, choose their weapons and armour,
                and enter them into arena battles that are fought out on the server.
                Then watch the replay and see how your strategy held up.
            </p>
            <div class="hero__actions">
                <a class="button button--primary button--large" href="<?= e($primaryHref) ?>"><?= e($primaryLabel) ?></a>
                <?php if ($user === null): ?>
                    <a href="/login">Already have an account? Log in</a>
                <?php endif; ?>
            </div>
        </div>
        <img class="hero__image" src="/static/assets/arena.svg" alt="Two gladiators facing each other in an arena" width="480" height="320">
    </div>
</section>

<section class="section">
    <div class="container">
        <h2>Your gladiator school</h2>
        <p>Every player owns a school. Recruit fighters, build up your roster, and look after them between fights.</p>
        <ul class="feature-grid">
            <li class="feature"><h3>Barracks</h3><p>Houses your fighters. A bigger barracks holds a bigger roster.</p></li>
            <li class="feature"><h3>Massage room</h3><p>The masseur restores the health your gladiators lose in battle.</p></li>
            <li class="feature"><h3>Healer</h3><p>Treats the injuries that wear down a fighter's maximum health.</p></li>
            <li class="feature"><h3>Forge</h3><p>Offers new weapon and armour sets, each made for a particular class.</p></li>
            <li class="feature"><h3>Slave trader</h3><p>Brings new fighters to buy, each with their own natural traits.</p></li>
        </ul>
    </div>
</section>

<section class="section section--alt">
    <div class="container">
        <h2>Gladiators and equipment</h2>
        <p>
            Each class fights in its own way. The Murmillo shelters behind a tower shield, the Retiarius
            casts a net, the Hoplomachus throws spears from range, and the Dimachaerus strikes with two blades.
            No two fighters are alike: strength, agility, accuracy and endurance vary from one gladiator to the next.
        </p>
        <p>Buy class equipment sets at the forge and equip the fighters who can use them.</p>
    </div>
</section>

<section class="section">
    <div class="container">
        <h2>The arena</h2>
        <p>
            Fight one-on-one or two-on-two. Create a match request or join someone else's, choose your
            fighters, and confirm you are ready. When both players are ready, the server fights the battle
            and both of you watch the same replay.
        </p>
    </div>
</section>

<section class="section section--cta">
    <div class="container cta">
        <h2>Open your school</h2>
        <?php if ($user !== null): ?>
            <a class="button button--primary button--large" href="/school">Go to your school</a>
        <?php else: ?>
            <a class="button button--primary button--large" href="/register">Register</a>
            <p><a href="/login">Already have an account? Log in</a></p>
        <?php endif; ?>
    </div>
</section>
