# Application and Gameplay

## 1. Concept

An online gladiator-school management game set in a fictional world inspired by ancient civilizations. It is not a historical reconstruction of Rome. The player owns a school, recruits fighters, acquires equipment, restores gladiators, and enters them in arena matches.

Core gameplay loop:
1. Obtain or purchase gladiators.
2. Prepare them and select their equipment.
3. Create a match request or join an existing one.
4. Wait until both players are ready.
5. The server calculates the battle.
6. Players watch the visual replay.
7. Gladiators receive the consequences of the battle and recover.
8. The player continues developing the school and its roster.

## 2. Player's School

Each player owns a school. The MVP includes five buildings.

### 2.1. Massage Room

Purpose — restore current health after a battle.
- Damage reduces current health.
- Health does not regenerate after a battle, or regenerates very slowly.
- The masseur restores current health.
- The masseur's work consumes the masseur's own energy.
- The masseur's energy recovers faster than a gladiator's health.
- Upgrading the massage room increases the masseur's energy capacity and energy recovery rate.

The masseur does not treat injuries that reduce maximum health.

Undecided: exact energy values, recovery rate, number of gladiators treated simultaneously, and service cost.

### 2.2. Barracks

Determines the maximum number of gladiators:
- level 1 — capacity of 4 gladiators;
- each subsequent level adds 2 places;
- level 10 — capacity of 22 gladiators.

### 2.3. Healer

Treats injuries sustained during battles.

The consequences are divided into two categories:
- damage reduces current health and is restored by the masseur;
- an injury reduces maximum health and is treated by the healer.

Example:
- before the injury: 100/100;
- after the injury, maximum health is reduced to 80 and current health is 45/80;
- the masseur restores health to 80/80;
- the healer treats the injury, after which maximum health may return to 100.

Undecided: treatment duration, cost, medical supplies, number of fighters treated simultaneously, and the MVP injury list.

### 2.4. Forge

Purpose — offer armor and weapon sets.
- A new batch is generated every 3 hours.
- The default offer contains 2 random sets.
- Each set is intended for a specific gladiator class.
- Quality ranges from basic to excellent.
- A higher building level increases the number of sets available at the same time.
- A higher level increases the probability of high-quality equipment appearing.

Undecided:
- exact quality categories;
- how quality affects defense, durability, weight, and other parameters;
- prices;
- what happens to unsold offers when the stock refreshes;
- whether stock can be refreshed early;
- item sales and repairs.

A higher level increases the chance of better equipment appearing, but does not have to eliminate basic sets.

### 2.5. Slave Trader

Purpose — offer new gladiators for purchase.
- A new batch appears every 3 hours.
- The default offer contains 2 random gladiators.
- Class and natural traits/attributes are random.
- The player can purchase a gladiator.
- A higher building level increases the number of offers available at the same time.

A higher level expands the selection but must not automatically guarantee stronger fighters.

Undecided: prices, exact trait-generation rules, age and lifespan, offer expiration, and early stock refresh.

## 3. Gladiators and School Roster

The player can:
- view owned gladiators;
- purchase new gladiators from the slave trader;
- release gladiators;
- view each gladiator's class, natural traits, skills, health, and injuries;
- purchase equipment sets;
- equip and unequip gladiators;
- select fighters for battles.

The number of owned gladiators is limited by barracks capacity.

### Natural Traits and Skills

Do not use a conventional attribute-point allocation system or ordinary fighter levels.

The main qualitative attributes are:
- strength;
- agility;
- accuracy;
- endurance.

They describe individual capabilities and interact with one another. Strength must not guarantee an instant victory, and agility must not guarantee a successful dodge.

Weapon proficiency, defense, and combat techniques may develop separately. The specific training system has not been defined and is not part of the confirmed MVP building list.

## 4. Equipment

Equipment sets are purchased from the forge and are intended for specific classes.

The player can:
- view available offers;
- purchase a set;
- view the school's owned equipment;
- equip a suitable gladiator;
- remove equipment;
- view a fighter's current equipment.

The system must prevent an item from being equipped by an incompatible class when the item is class-specific.

It has not been decided whether individual pieces of a set can be changed independently. Do not assume that a set is indivisible or, conversely, that all its pieces are fully independent without a separate decision.

## 5. Arena and Match Requests

### Creating a Match Request

The player creates a match request and specifies:
- format: `1x1` or `2x2`;
- which gladiator classes are allowed to participate in that match.

The request must communicate which classes are permitted. The exact class-selection UI can be refined during design, but this requirement must not be silently replaced with a different rule.

### Joining

The second player selects an open request and joins it.

The server verifies that:
- the request is still open;
- the format and restrictions are satisfied;
- the player owns the selected gladiators;
- the gladiators are not already committed to another battle;
- the lineup matches the format.

### Readiness

After the lineups have been assembled, both players confirm that they are ready. The battle starts only after both confirmations.

Preferred behavior: any lineup change after confirmation resets that player's ready status.

### Calculation and Replay

1. The server freezes the lineups, attributes, equipment, and pre-battle settings.
2. The server calculates the battle.
3. The server saves the result and event log.
4. The event log is sent to both players.
5. Both clients replay the same event sequence on Canvas.

Players do not control fighters during the battle and cannot change an outcome that has already been calculated.

## 6. MVP Interface Sections

- school;
- gladiator list and gladiator details;
- massage room;
- healer;
- barracks;
- forge and its offers;
- slave trader and its offers;
- arena: match list, creation, joining, lineups, and readiness;
- Canvas battle replay.

Currency, prices, registration, monetization, and final visual design have not yet been defined.
