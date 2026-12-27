# Modern Coverage Handoff & Compiled-IR Classification (Post-PR #608)

**Date**: 2026-12-27  
**Baseline Commit**: `6da3baa` (*Play cards from an opponent's hand and library (#608)*)  
**Modern Parser Recognition**: **22,965 / 23,129 Modern-legal cards read whole (99.3%)**  
**Remaining Unread Modern Cards**: **164 cards (0.7%)**

> [!NOTE]
> Per `docs/functional-coverage-ledger.md`, parser recognition (`CardDefinition::$unsupported === []`) is distinct from verified runtime gameplay certification. This document pairs the **10 fixed wrong readings** from the post-PR #608 handoff with an architectural triage of the remaining **164 unread Modern cards** into our **Compiled Card IR (`src/MTGPocket/Game/IR/` + `config/card-ir-overrides.php`)** roadmap — ending the era of fragile one-off regexes in `TextParser.php`.

---

## 1. Fixed Suspected Wrong Readings (10 / 10 Resolved in `WrongReadingsRegressionTest`)

| # | Card / Pattern | Root Cause | Fix & Runtime Verification |
|---|---|---|---|
| **1** | `Whenever you cast an instant or sorcery spell, exile it.` | `TriggerText.php` rewrote `exile it` to `exile CARDNAME` (`self: true`) for non-entering triggers, exiling the watcher instead of the cast spell. | Detect spell-cast triggers in `TriggerText.php` and bind `entering: true` so `ZoneEffects::effectDestroy()` exiles the cast spell from the stack. |
| **2** | `Each player discards ... Draw a card for each card you discarded this way.` | `ThisWayText::countOfDone()` lacked a `cards? (you\|your opponents\|...) <deed> this way` rule, counting all players' discards or leaving the clause unsupported. | Added player-scoped `did <deed>:you\|opp {<sel>}` emission in `ThisWayText.php`, matching `Quantities::done()`'s existing seat filter. |
| **3** | `An opponent chooses a creature they control. Gain control of it.` | `DoneByText::doneBy()` wrapped both sentences under `done_by (each: opponent)`, causing the opponent to gain control of their own creature. | Split into opponent `edict (do: choose)` + caster `each_done (did: 'did chosen {any}', control)` in `DoneByText.php`. |
| **4** | `Gain control of target creature. Sacrifice it unless you pay {2}.` | `CostText.php` treated `Sacrifice it unless you pay ...` as `sacrifice self: true` instead of targeting the previously targeted creature. | Intercepted post-target `Sacrifice (it\|that ...) unless you ...` in `TextParser::modifies()` to emit `optional_cost` + `else: sacrifice` with `sameTarget: true`. |
| **5** | `Create a token, then attach it to ...` & `Create a token. When you do, it fights ...` | `Attaching::effectAttach()` attached `$fx->self` (not the created token), and `TextParser::reflexive()` rewrote `it fights / it deals` to `CARDNAME`. | Recorded `$this->lastCreatedTokens` in `TokenEffects`, added `with: 'created'` in `Attaching`, and added `createdActor: true` binding in `PermanentEffects::effectReflexive()`. |
| **6** | `Target creature ... Turn it face up.` | `FaceDownText::turnedOver()` grouped `it\|CARDNAME` together as `self: true`. | Split `CARDNAME` (`self: true`) from `it\|that permanent` (`sameTarget: true`) in `FaceDownText.php`. |
| **7** | `When enchanted creature dies, you may return this card to its owner's hand.` | `TextParser.php` swallowed `(?:you may )?` and returned unconditional `bounce (self: true)`. | Emit zero-cost `optional_cost` when `you may` is present so the controller can legally decline (CR 603.5). |
| **8** | `For each creature you control with power greater than its base power, put a +1/+1 counter on it.` | Fronted `For each <group>, put a counter on it` failed the `for each` filter or bound `it` to self. | Rewrote fronted `For each <group>, put a <kind> counter on it` in `TextParser.php` to `Put a <kind> counter on each <group>` (`all: creature&grown&you`). |
| **9** | `Return a creature you control to its owner's hand.` | `ZoneEffects::effectReturnOwn()` silently auto-sorted and bounced `$own[0]` without prompting the controller. | Open explicit `pick` (`askForOne`) when `count($own) > 1` for creature returns; auto-bounce only when 1 legal choice exists. |
| **10** | Non-Modern edge cases: **Aether Burst**, **Windmill Slam**, **Fighting Chance** | • *Aether Burst*: `forEachKick()` returned `0` for non-kicker `targets` expressions (`1 + named all grave`).<br>• *Windmill Slam*: reflexive `it deals damage equal to its power` read the Sorcery's power (0) instead of the 4/4 Windmill token.<br>• *Fighting Chance*: flipped coins in batch and created one targetless `barrier`. | • Evaluated dynamic `targets` counts in `Game::forEachKick()` / `effectsCast()` / `OnStack::effectsOnStack()` and pinned cast-time `targetCount`.<br>• Fixed via `createdActor: true` in item (5).<br>• Parsed `For each <group>, flip a coin. If you win the flip, ...` into `flip (all: <sel>)` + `each_done (did: 'did heads {any}', ...)`. |

---

## 2. Classification of the Remaining 164 Unread Modern Cards

Rather than growing `TextParser.php` (already 6,500+ LOC and 3,500+ regexes) with bespoke single-card regexes, the remaining 164 unread Modern cards split cleanly into **three architectural buckets** aligned with our Wave 2/3 compiled-IR and CR-kernel architecture:

### Bucket A — Reusable Engine / IR Primitives (~55 cards)
These cards fail not because of wording quirks, but because they require **genuinely new engine/IR primitives** that unlock whole families of cards cleanly once built:

1. **Layer 3 Text- & Color-Word-Changing Effects (CR 613.1c)**:
   - *Swirl the Mists*, *Glamerdye*, *Crystal Spray*, *Mind Bend*, *Alter Reality*, *Spectral Shift*, *Trait Doctoring*.
   - **Primitive**: First-class `Layer::Text` transformation in `LayerEngine` replacing color/land-type tokens in rules text before Layers 4–6.
2. **Bidding & Iterative Multi-Player Auctions / Life-Payment Loops**:
   - *Pain's Reward*, *Plague of Vermin*, *Goblin Game*, *Illicit Auction*, *Menacing Ogre*, *Mage's Contest*.
   - **Primitive**: Generic `bid_loop` / `choose_number_secret` `PendingChoice` state machine (supports N-player turn order).
3. **Multi-Pile / Arbitrary Partitioning Choices**:
   - *Whims of the Fates*, *Truth or Tale*, *Liliana of the Veil* (3-pile/2-pile extensions), *Sphinx of Uthuun* variants.
   - **Primitive**: General `partition_piles` `PendingChoice` (`k` piles, custom destination per pile).
4. **Copy-With-Exceptions & Dynamic Characteristic Cloning (CR 707.9 / 708)**:
   - *Duplicant*, *Vesuvan Shapeshifter*, *Mystic Reflection*, *Niko, Light of Hope*, *Quicksilver Elemental*, *Kitesail Larcenist*, *Mechtitan Core*, *Helm of Kaldra*, *Hofri Ghostforge*.
   - **Primitive**: Structured `copy_spec` IR DTO in `Layer::Copy` (supporting `keep_abilities`, `set_types`, `set_pt_from_exiled`, `until_turn_end_transform`, `next_entering_becomes_copy`).
5. **Temporary Ability Borrowing / Static Attachment & Zone-Linked Permissions**:
   - *Havengul Lich*, *Quicksilver Elemental*, *Bludgeon Brawl*, *Spellweaver Volute*, *Bruna, Light of Alabaster*, *Storm Herald*, *Flickerform*, *The Aetherspark*.
   - **Primitive**: `Layer::Ability` dynamic ability-borrowing references + `attach_from_zones` (hand/graveyard/battlefield) + `phase_with_attachments` / `flicker_with_auras`.
6. **Special Casting Windows, Search-Time Actions & Pre-Game Replacement**:
   - *Panglacial Wurm* (cast while searching a library — requires transactional CR 601.2 + CR 734 rollback during `search` continuation), *Serum Powder* (mulligan replacement), *Asmoranomardicadaistinaculdacar* (no mana cost + alternate condition), *Leonin Arbiter* (pay `{2}` special action to ignore search prevention), *Strict Proctor* (pay `{2}` on ETB trigger replacement/counter), *Lightning Storm* (activated ability on the stack modifying a resolving spell's targets/counters).
7. **Spell / Stack Redirection & Multi-Target Copying**:
   - *Ink-Treader Nephilim*, *Perplexing Chimera*, *Guile*, *Unbound Flourishing*, *Taigam, Ojutai Master*, *Finale of Promise*, *Birthing Ritual*, *Ziatora's Envoy*.
   - **Primitive**: `copy_for_each_legal_target`, `exchange_control_with_stack_spell`, `cast_up_to_N_from_graveyard_by_mv`, and `on_counter_exile_and_cast_free` replacement hooks.

### Bucket B — High-Value Curated `config/card-ir-overrides.php` Modern Staples (~35 cards)
Competitive/iconic Modern staples whose rules text is unique enough that hand-authored, schema-validated IR entries in `config/card-ir-overrides.php` (paired with `CardIrCompiler` + `IrSchema`) are dramatically cleaner, faster, and more reliable than regexes:

- **Modern Tier / Playable Staples**:
  - *Asmoranomardicadaistinaculdacar* (Food / Underworld Cookbook decks)
  - *Birthing Ritual* (Yawgmoth / creature toolbox decks)
  - *Finale of Promise* (Izzet Phoenix / Prowess / Storm)
  - *Leonin Arbiter* (Death & Taxes / Hatebears)
  - *Karn Liberated* (Tron — note: `+4` and `-3` are trivial in IR; `-14` subgame restart maps to a clean `restart_game_with_exiled` primitive)
  - *Strict Proctor* (Lotus Field / Azorius Control)
  - *Kitesail Larcenist* (Humans / Tempo)
  - *Serum Powder* (Eldrazi / Dredge / Mulligan combo)
  - *Omnath, Locus of All* (5C / Niv-to-Light — unspent mana becomes black + reveal top card with 3+ pips)
  - *Unbound Flourishing* (X-spell / Hydra / Rosheen combo)
  - *Enduring Angel* (life-total-to-0 replacement + transform)
  - *The Aetherspark* (Equipment Planeswalker hybrid)
  - *Tyvar the Bellicose* (Elfball / mana-ability deathtouch + counters)
  - *Niko, Light of Hope* (Shard token copy-until-end-step)
  - *Mystic Reflection* (Foretell + next-ETB copy replacement)
  - *Lich's Mastery* (hexproof + life-loss exile/discard/sac replacement + draw on lifegain)
  - *Garth One-Eye* (create spell copy of named Alpha cards outside the game)
  - *Tom Bombadil* (Saga chapter final-resolution cascade)
  - *Lightning Storm* (Ad Nauseam Modern combo wincon!)
  - *Duplicant*, *Vesuvan Shapeshifter*, *Perplexing Chimera*, *Hofri Ghostforge*, *Havengul Lich*, *Bruna, Light of Alabaster*, *Storm Herald*, *Helm of Kaldra*, *Mechtitan Core*, *The Book of Vile Darkness*, *Tazri, Beacon of Unity / Stalwart Survivor*, *Uvilda, Dean of Perfection*, *Ziatora's Envoy*, *Taigam*.

### Bucket C — Low-Priority / Exotic Edge Cards (~74 cards)
Rarely played, bizarrely worded, or mechanically isolated Modern cards that should remain explicitly marked `unsupported` (or deferred to long-tail overrides) until Buckets A and B are complete:

- **Examples**: *Search the City* (5-card exile-matching mini-game), *Storage Matrix* (choose artifact/creature/land untap restriction per turn), *Bludgeon Brawl* (noncreature artifacts become Equipment with Equip = MV), *Spellweaver Volute* (Enchant instant card in a graveyard), *Guile* (counter-replacement exile-and-cast), *Flickerform* (exile permanent and all Auras attached to it, return attached), *Plague of Vermin*, *Pain's Reward*, *Whims of the Fates*, *Swirl the Mists*, *Panglacial Wurm* (wait for full CR 734 transactional rollback), plus ~60 remaining single-appearance Modern bulk rares/uncommons with unique one-off prose.

---

## 3. Recommended Execution Order

1. **Immediate (this PR)**: Ship all 10 wrong-reading fixes + `WrongReadingsRegressionTest` so existing 99.3% recognition is backed by higher runtime accuracy.
2. **Wave 3A (Compiled IR Overrides)**: Populate `config/card-ir-overrides.php` for the ~20 highest-playrate **Bucket B** Modern staples (*Asmoranomardicadaistinaculdacar*, *Birthing Ritual*, *Finale of Promise*, *Leonin Arbiter*, *Strict Proctor*, *Kitesail Larcenist*, *Lightning Storm*, *Serum Powder*, *Omnath, Locus of All*, *Karn Liberated*, *Mystic Reflection*, *Niko, Light of Hope*, *The Aetherspark*, etc.), pushing playable Modern staple coverage near **100%** with zero new regexes in `TextParser.php`.
3. **Wave 3B (Bucket A Primitives)**: Add the 7 reusable engine/IR primitives (`Layer::Text`, `copy_spec`, `bid_loop`, `partition_piles`, stack-activated abilities, search-time casting over `ActionTransaction` CR 734 rollback) so the remaining Modern cards compile declaratively.
