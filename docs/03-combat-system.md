# Combat System

## 1. Core Principle

Combat is fully calculated on the server before visual playback. Players select their lineups and pre-battle settings, confirm readiness, and then the server simulates the fight and generates an event log. The client only visualizes that log.

## 2. Formats

The MVP supports:
- `1x1` — one gladiator versus one gladiator;
- `2x2` — two gladiators versus two gladiators.

One player creates a match request, another joins it, and both confirm readiness.

## 3. Arena Space

Side view, similar to a classic beat 'em up, with movement along the depth axis:
- `X` — horizontal position;
- `Y` — arena depth.

Fighters approach and move away from one another. An attack requires a valid distance and approximately the same depth lane. Exact arena dimensions and distances have not yet been defined.

A hit, block, or kick may cause knockback and change the distance between fighters. After that, fighters may approach again, retreat, or change their position along the depth axis.

## 4. General Actions

The system must support:
- movement and distance changes;
- normal and heavy attacks;
- blocking;
- dodging;
- counterattacks;
- kicks;
- knockback and loss of balance;
- energy consumption and recovery;
- damage and injuries;
- class-specific special actions.

Attack directions, timing windows, and exact algorithms have not yet been defined.

## 5. Health and Energy

### Health

- decreases when attacks hit;
- does not regenerate after a battle, or regenerates very slowly;
- current health is restored in the massage room;
- injuries may reduce maximum health;
- the healer treats injuries and restores maximum health according to the treatment rules.

### Energy

- is consumed by attacks, blocks, dodges, and other physical actions;
- gradually recovers during combat;
- a heavy attack requires more energy;
- when energy is too low, a gladiator rests: stops, tries to catch their breath, and cannot attack, but can defend with limitations;
- defending while resting also consumes energy and becomes restricted when energy is critically low.

Energy is not a substitute for health.

## 6. Defense

- an attack can be blocked if its direction and the fighter's equipment allow it;
- an attack can be dodged;
- blocking a heavy attack may tire the defender and push them back;
- dodging a heavy attack causes the attacker to lose a significant amount of energy;
- a kick cannot be blocked in the normal way, but can be dodged;
- a kick deals minor damage, but knocks the opponent back and may disrupt their position.

## 7. Gladiator Classes

A class defines a combat specialization, characteristic techniques, weapons, and armor. Two fighters of the same class may have different natural traits.

### 7.1. Murmillo

**Role:** defensive specialist.
- Weapon: short sword — gladius.
- Protection: large rectangular tower shield, helmet, and a greave on one leg.
- Unique ability: defensive stance behind the tower shield.
- Ordinary attacks are ineffective against a Murmillo in this stance.
- A kick is an exception and can affect a Murmillo.

Do not add the ability to attack automatically from the fully defensive stance without approval.

Undecided: movement restrictions, energy cost, and conditions for leaving the stance. Do not make the stance free and unlimited without a separate decision.

### 7.2. Secutor

**Role:** offensive fighter resistant to nets.
- Weapon: sword and shield.
- The shield is slightly smaller than the Murmillo's shield and has rounded edges.
- Smooth armor.
- A Retiarius's net slips off a Secutor almost immediately.
- The Secutor does not have the Murmillo's defensive stance.

Net resistance does not mean immunity to every other crowd-control effect.

### 7.3. Dimachaerus

**Role:** aggressive dual-wielding fighter.
- Weapons: two short swords.
- Protection: light or medium.
- Unique ability: a double attack — immediately after the first strike, a second strike follows with the other hand.

The double attack is a linked sequence, not two independent commands. It requires sufficient energy and allows the opponent's defense to react.

### 7.4. Thraex

**Role:** fast attacking fighter.
- Weapon: curved sica dagger.
- Shield: small, almost square.
- Protection: helmet and high greaves.
- After a weapon strike, the Thraex can deliver a second strike with the shield.
- The shield strike is powerful and consumes additional energy.

The shield strike differs from the Dimachaerus's second strike: it is a forceful blow capable of knocking the opponent back and disrupting their balance.

### 7.5. Hoplomachus

**Role:** fighter with two throwing spears.
- The two spears are intended exclusively for throwing.
- Spears are not used in close combat.
- After throwing the spears, the Hoplomachus switches to a dagger.
- If the opponent closes in before the Hoplomachus has thrown the spears, the Hoplomachus still uses the dagger.
- Unused spears do not become melee weapons.

Sequence:
1. At long range, the Hoplomachus may throw the first spear.
2. The Hoplomachus may then throw the second spear if distance and circumstances allow.
3. Once in close combat, the Hoplomachus uses the dagger regardless of how many spears remain.

### 7.6. Retiarius

**Role:** controlling the opponent with a net and attacking with a trident.
- Weapons: trident, net, and dagger.
- Protection: almost none, apart from a shoulder guard.
- Carries only one net.
- The net is thrown from a much shorter distance than the Hoplomachus's spears.
- On a hit, the net immobilizes most gladiators for 5 seconds.
- An immobilized gladiator cannot move, attack, or defend.
- Exception — the Secutor: the net slips off almost immediately.
- After throwing the net, the Retiarius continues fighting with the trident and dagger.
- If the throw misses, there is no second net throw during that battle.

Do not confuse the net's throwing range with the Hoplomachus's spear range.

### 7.7. Provocator

**Role:** duelist.
- Weapons: sword and medium rectangular shield.
- Protection: chest plate and helmet.
- Possible specialization: reading the opponent's actions and counterattacking.

The Provocator's unique mechanic has not yet been approved. Do not invent one without approval.

## 8. Class Interactions

- The Murmillo can shelter behind the tower shield; a kick is a way to affect this defense.
- The Secutor is almost unaffected by the Retiarius's net, but does not have the Murmillo's defensive stance.
- The Retiarius is dangerous to most classes because the net immobilizes them for 5 seconds.
- The Hoplomachus attacks with spears from a greater distance than the Retiarius uses the net.
- The Dimachaerus can immediately continue an attack with the second sword after the first strike.
- The Thraex can follow a sica strike with a powerful blow from the small shield.

All interactions must be implemented on the server and covered by automated tests.

## 9. Pre-Battle Settings

The player selects each gladiator's strategy before the battle. The player makes no decisions during the fight.

The set of strategies, target priorities, behavior in `2x2`, and distance settings have not yet been approved. Do not create a complex behavior editor without approval.

## 10. Battle Event Log and Replay

The server returns an event log sufficient to replay the entire battle. It must include:
- battle start and lineups;
- starting positions;
- movement and distance changes;
- attack preparation and execution;
- spear and net throws;
- blocks and dodges;
- hits and misses;
- knockback and loss of balance;
- class abilities;
- energy consumption and health changes;
- timed states, such as immobilization;
- battle end and winner.

These are event categories, not a finalized JSON schema. The schema must be designed separately before implementing the replay player.

The client receives the saved event log and sequentially displays events, movement, strikes, blocks, dodges, and states, along with health and energy. The client does not recalculate hits, blocks, damage, or the winner. Both players receive the same result. Playback speed does not change the battle outcome.

## 11. Undecided

- numeric values for damage, energy, and recovery;
- ranges for attacks, spears, and the net;
- animation durations and timing windows;
- the simulator's action-selection algorithm;
- victory and draw conditions;
- injury rules and their probabilities;
- the Provocator's unique mechanic;
- exact pre-battle strategies;
- gladiator behavior in `2x2`;
- the final battle event-log schema.
