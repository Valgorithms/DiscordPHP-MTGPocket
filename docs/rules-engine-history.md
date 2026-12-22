# Rules-engine milestone history

This is the dated log of rules-engine milestones, kept for reference. It is not loaded into agent sessions. Counts in each paragraph are those of that milestone; the current state is in [the continuation guide](rules-engine-continuation.md) and [the coverage ledger](functional-coverage-ledger.md).

The amounts reader (2026-12-22) reads what `where X is …`, `equal to …` and `for each …` count once, in `AmountText`, and `Quantities` works it out as the effect is applied: how many permanents, cards or counters there are, the greatest or how many different ones, the power, toughness or mana value of one object, what happened this turn, and sums of these. A sentence with an amount is read with a number in place of X, so every wording that takes a number takes a count. It serves effects, lasting bonuses (its own, a team's, what Equipment and Auras give), power and toughness that count, entering counters, cost reductions and mana. The power of what died, was sacrificed or was the target before is as it last was on the battlefield (rule 608.2h), which also corrects Swords to Plowshares for a creature with counters. On the MTGJSON list of the conditions reader, Modern cards read whole went from 11,399 to 11,898 of 23,129 (49.3% to 51.4%); this is recognition, not verified play. No card reads less than before. Two older faults were corrected on the way: `Put a +1/+1 counter on it` after a created token went on the card that made it, and a Treasure could pay for a spell whose additional cost then had no artifact left to sacrifice. Two optional fields were added to saves (a spell's times kicked and what was sacrificed for it); older saves load without them, so the schema version is unchanged. Still unread: an X chosen for the cost inside a description (`target creature with mana value X or less`), `this way`, and amounts of life lost this turn.

The conditions reader (2026-12-22) reads what `if`, `as long as`, `unless` and `Activate only if` ask for once, in `ConditionText`, wherever a card can hold a condition: intervening ifs, static bonuses, `can't attack or block unless`, what Equipment and Auras give, how a permanent enters, costs, activation limits and mana abilities. `Game::$happened` keeps what happened this turn (entered, left, died, was sacrificed, discarded, cast or left a graveyard) and `Game::$startingLife` the starting life; both are saved, and older saves load without them, so the schema version is unchanged. On the MTGJSON list of the object-description reader, Modern cards read whole went from 11,005 to 11,399 of 23,129 (47.6% to 49.3%); this is recognition, not verified play. No card reads less than before. An intervening if about the game is now asked again as its ability resolves (rule 603.4); one about its source is still asked only as it triggers. A static bonus does not read a condition about power or keywords, which it could change itself.

Reading and measuring were made cheaper (2026-12-22) before coverage resumed. `TextParser` remembers what a sentence reads as, `CardDefinition::of()` reads a card once however many copies are played or however often its match is loaded, and `Game::anthems()` skips permanents without a static bonus. All 33,523 cards read exactly as before. `composer card-diff` and `composer unit-parallel` replace scripts that lived outside the repository.

The object-description reader (2026-12-21) reads descriptions such as `nonartifact, nonblack creature` or `artifact or enchantment with mana value 3 or less` once, in `ObjectText`, for every wording that can name a type: targets, spells, graveyard cards, `all` and `each`, team bonuses, triggers, conditions, costs, counts and searches. On the MTGJSON list of that day, Modern cards read whole went from 9,990 to 11,005 of 23,129 (43.2% to 47.6%); this is recognition, not verified play. No card reads less than before, and among those already read whole only three change: Gather the White Lotus, Landbind Ritual and Razor Golem counted no Plains. It also stops an activated ability from choosing its own source as `another target`. The save schema is unchanged.

The [Madness resolution slice](madness-resolution-contract-private.md) offers the Madness cast only while its trigger resolves, instead of while the trigger waits. It is save schema 22; see the [released review hold](madness-schema22-review-hold.md).

The [draft Garza half-life Recover slice](garza-half-life-recover.md) adds exact resolution-time life payment after a reproduced paid baseline. Current draft ledger:39scoped names,3explicit-gap names,2overlaps and zero whole-card certificates; recognition remains historical. Schema21 preserves older ordinary mana-Recover/fixed-Ward saves and the schema17/18 already-paid-action rollout prerequisite. Public #444–449 remain unchanged.

The [Pure Flame damage-ordering slice](quest-pure-flame-damage-ordering.md) adds bounded persisted replacement/prevention choices and explicit caller/payment continuations. Its current scoped evidence is separate from historical recognition: 38 scoped names, three explicit-gap names, two overlaps and zero whole-card certificates. The [stacked Recover follow-up](recover-damage-ordering-private.md) covers optional mana-cost graveyard triggers and bounded payment ordering; general zone movement and life-cost Recover remain outside. Historical and integrated verification are separated in the manifest.

The [Dog Walker slice](disguise-token-copy.md) corrects copied face-down characteristics with copiable ward. It is prepared independently of #444/#445, and does not certify Ward timing or whole-card support. Historical recognition is unchanged; current ledger has 38 scoped names, three gap names, two overlaps and zero whole-card certificates.

The [Quest for the Gemblades slice](quest-gemblades-combat-counters.md) fixes reproduced optional creature-to-creature combat counters and one-counter sacrifice activation. Current ledger: 37 scoped names, two Partner-gap names, one overlap and zero whole-card certificates; recognition remains historical.

The [Quest for Ancient Secrets slice](quest-ancient-secrets-graveyard-shuffle.md) fixes reproduced missing per-card optional burial counters, five-counter activation and target-player whole-graveyard shuffle. Current ledger: 36 scoped names, two Partner-gap names, one overlap and zero whole-card certificates; aggregate recognition remains historical.

The [Expedition draw/life evidence batch](expedition-draw-life-evidence.md) verifies paid Ior Ruin and Sunspring gameplay against an already passing engine, including cost/negative/queued replay controls. No runtime correction is claimed. Current ledger: 35 scoped names, two Partner-gap names, one overlap and zero whole-card certificates; recognition remains historical.

The [local Zektar Shrine milestone](zektar-shrine-expedition.md) routes explicit next-end-step exile through the ordinary trigger queue with original effect context and a pinned affected incarnation. Actual paid gameplay and response controls replace assumptions about recognition. Current scoped ledger: 33 names, two Partner gaps, one overlap and zero whole-card certificates; recognition stays historical.

The [Quest for the Gravelord slice](quest-gravelord-death-counters.md) reuses existing optional quest-counter choices and creature-death events. Its evidence has been reconciled with merged Soul Stair: 32 scoped names, two Partner-gap names, one overlap and zero whole-card certificates. Recognition remains historical. Publication awaits main review of this local integrated patch; the refreshed next cached candidate remains unexecuted.

The [Soul Stair Expedition milestone](soul-stair-expedition-returns.md) verifies paid quest-counter graveyard returns and fixes repeated selections within one target clause before costs are spent. Separate clauses may still select the same object. Current ledger: 31 scoped names, two Partner-gap names, one overlap and zero whole-card certificates; recognition remains historical.

The [Khalni Heart Expedition milestone](khalni-expedition-quest-search.md) adds optional quest-counter landfall and paid three-counter/self-sacrifice searches for up to two tapped basics. Schema 16 records named optional counters and migrates legacy +1/+1 choices. Current scoped ledger: 30 names, two Partner-gap names, one overlap and zero whole-card certificates; recognition remains historical.

The [Harrow land-cost milestone](harrow-land-cost-search.md) pays a controlled land before resolution and offers zero, one or two untapped basics followed by one shuffle. Land-cost payment follows the existing automatic policy. The ledger now has 29 scoped names, 2 Partner-gap names, 1 overlap and zero whole-card certificates; recognition and earlier counts remain historical.

The [Burnished Hart search milestone](burnished-hart-land-search.md) adds explicit selection of zero, one or two basics after a paid cast and paid self-sacrifice, with tapped entry and one final shuffle. The ledger now has 28 scoped names, 2 Partner-gap names, 1 overlap and zero whole-card certificates. Recognition and earlier milestone counts remain historical.

The [Diabolic Tutor reveal-policy milestone](diabolic-tutor-unrestricted-search.md) verifies paid unrestricted searches and keeps an unrevealed find off the public board while preserving explicit reveal controls. The ledger now has 27 scoped names, 2 Partner-gap names, 1 overlap and zero whole-card certificates. Recognition remains historical; pending legacy choices without the optional flag retain their old logging policy.

The [Cultivate split-search milestone](cultivate-split-search.md) adds paid selection of up to two basics, reveal, a destination choice for two, tapped battlefield/hand split and one final shuffle. Schema15 validates both split stages while ordinary13/14 look saves remain readable; optional legacy wording is unchanged. Current ledger: 26 scoped names, two explicit-gap names, one overlap and zero whole-card certificates. Recognition and earlier milestone counts remain historical.

The [Evolving Wilds search-choice milestone](evolving-wilds-search-choice.md) adds explicit selection or failure to find after actual land play and tap/self-sacrifice activation, including tapped entry, shuffle, save/load and persisted panels. Only mandatory put-it/put-that-card wording changes; optional legacy wording remains unchanged. Current ledger: 25 scoped names, two explicit-gap names, one overlap and zero whole-card certificates. Aggregate recognition and earlier milestone counts remain historical.

The [Farseek subtype-search milestone](farseek-subtype-search.md) records paid evidence for existing explicit normal/snow/nonbasic-dual subtype selection, tapped entry, failure to find and shuffle. It changes tests, not runtime. Current ledger: 24 scoped names, two explicit-gap names, one overlap and zero whole-card certificates. Aggregate recognition remains historical; earlier counts below are historical.

The [Rampant Growth mandatory-search milestone](rampant-growth-basic-search.md) adds paid explicit basic-land selection, tapped entry and shuffle, including failure to find, using the existing tutor. Current ledger: 23 scoped names, two explicit-gap names, one overlap and zero whole-card certificates. Aggregate recognition remains historical; earlier milestone counts below are historical.

The [Viridian Emissary death-search milestone](viridian-optional-death-search.md) adds an explicit original-controller search/decline decision after a paid cast and Shock, reusing schema 14 optional-search continuations. Current ledger: 22 scoped names, two explicit-gap names, one overlap and zero whole-card certificates. Aggregate recognition remains historical; earlier milestone counts below are historical.

The [Solemn Simulacrum entry-search milestone](solemn-optional-entry-search.md) adds an explicit search/decline decision, basic-land eligibility, tapped entry and original-controller continuation. Declining does not search or shuffle; accepting and failing to find shuffles. Version 14 preserves version 13 death choices. Current ledger: 21 scoped names, two explicit-gap names, one overlap and zero whole-card certificates. Aggregate recognition remains historical. Earlier milestone counts below are historical.

The [Solemn Simulacrum death-draw milestone](solemn-optional-death-draw.md) adds explicit accept/decline, original-controller continuation, version13 save validation, persisted panels and practice empty-library policy. Its entry basic-land search remains unread. The ledger has21scoped names,3explicit-gap names,2overlaps and zero whole-card certificates; aggregate recognition remains historical.

The [Clay-Fired Bricks entry milestone](clay-fired-bricks-search-entry.md) removes its explicit unread search gap and adds paid front search/reveal/shuffle/gain, negative choices, JSON and front-to-craft evidence. The ledger remains20unique scoped names, with2explicit-gap names,1overlap and zero whole-card certificates. Historical aggregate recognition is unchanged; the selected complete LCI record now parses without unread clauses.

The [Den Protector combat milestone](den-protector-combat-power.md) adds test-only evidence for paid current-power blocking boundaries, response timing, damage and JSON replay. Existing production behavior passed; no engine defect or runtime change is claimed. The ledger remains20scoped names,3explicit-gap names,2overlaps and zero whole-card certificates. Historical recognition is unchanged.

The [megamorph copy milestone](megamorph-token-copy.md) adds the paid Den Protector face-down copy and original turn-up/counter/targeted-return path. The ledger has20scoped names,3explicit-gap names,2overlaps and zero whole-card certificates. Historical recognition remains unchanged; disguise/ward and broader copying remain separate.

The [plain-morph copy milestone](plain-morph-token-copy.md) selects a nameless, colorless2/2 with no hidden turn-up action for the paid Woolly Loxodon morph/copy path. The ledger has19scoped names,3explicit-gap names,2overlaps and zero whole-card certificates. Historical recognition remains unchanged; megamorph/disguise and broader copy layers remain separate.

The [transforming-token copy milestone](transforming-token-copy-face.md) selects the active face before entry for unmerged transforming copies. Converter Beast remains scoped evidence: 18 names, 3 explicit-gap names, 2 overlaps and zero whole-card certificates. A separately selected Woolly Loxodon face-down-copy lead is unreproduced.

The [Incubator token-identity milestone](incubator-token-identity.md) preserves token identity across transformation on the paid Converter Beast path. Current evidence covers 18 scoped names, 3 explicit-gap names, 2 overlaps and zero whole-card certificates. Recognition remains historical; active-face token copying is the next separate, unreproduced lead.

The [transformed-artifact burial milestone](transformed-artifact-burial-mana-value.md) freezes the selected crafted back face's front mana value before departure. The ledger now has17scoped names,3explicit-gap names,2overlaps and zero whole-card certificates; Clay's search ETB and broader copy/transforming-token lifecycle remain explicit. Historical recognition is unchanged.

The [Joven temporary artifact-control milestone](joven-temporary-artifact-control.md) adds scoped paid activation, identity, cleanup/restoration, JSON, persisted panel and existing practice-resolution evidence. It removes Joven's explicit unread activation gap: the ledger now has 16 unique scoped names, 2 Partner-gap names, 1 overlap and zero whole-card certificates. Historical aggregate recognition remains unchanged; a bounded eight-record scan is measured separately. Next is a regression-first transformed-artifact burial mana-value investigation, retaining broader model and Partner/commander limits.

Reviewed 2026-10-13 against merge `1b81558adaabae16a54cf865cd87c37019aa1461` (PR #125). This is a source review and continuation plan, not a claim of complete Magic rules support or authorization to deploy.

## Foundation to preserve

Keep the current engine rather than starting a broad rewrite. [CardDefinition](../src/MTGPocket/Game/CardDefinition.php) turns imported card data into engine definitions; [TextParser](../src/MTGPocket/Game/TextParser.php) recognizes supported text; [Game](../src/MTGPocket/Game/Game.php) owns authoritative state, priority, stack resolution and target revalidation. Mana helpers and Discord presentation remain separate. Deterministic seeds, injected test data and save/load support are useful foundations.

Continue the original card-functionality scope through coherent ability families. Small wording fixes are appropriate when they reuse verified mechanics. A parser match alone does not establish functional support.

## Observed limits

- At the reviewed revision, Game.php is about 8,900 lines and TextParser.php about 3,600. Effects use associative arrays and string discriminators, including `Game::applyEffect()` (line 3907). Expanding these contracts across parsing, targeting, costs and resolution increases coupling.
- `Game::choiceFor()` (line 7524), called when a permanent enters (line 7442), selects a creature type or color from owned cards rather than asking its player.
- The devour entry path (around line 7449) automatically sacrifices the controller's other creature tokens. It is a heuristic, not an explicit player selection.
- `Game::entersUntapped()` (line 7560) automatically pays the optional life cost on the controller's turn when life exceeds 10. This substitutes engine policy for a player decision.
- `pendingChoice`, `decision()`, and the resolution resume path already exist. Use them as the starting point for explicit decisions rather than creating a separate UI-owned rules system.
- `Game::toArray()` (line 8746) and `fromArray()` (line 8797) persist game state, but the returned top-level record has no explicit schema version. [The existing round-trip test](../tests/Game/TurnsAndSpellsTest.php) checks a saved spell on the stack; it does not prove every new pending decision survives restart.
- Unsupported text is exposed to players by [MatchMessageBuilder](../src/MTGPocket/Builders/MatchMessageBuilder.php). An empty unsupported list measures recognition, not comprehensive correctness.

Line numbers are revision-specific; locate the named methods again before editing.

## Proposed next milestones

These are recommendations, not completed implementation:

1. **Explicit resumable choices:** represent legal options, responsible player, selection bounds and continuation state. Cover type/color choices, optional life payment and devour selection, including choosing none where permitted. Validate choices in the engine; persist and resume them. Put automated selection in bot policy, using the same legal-choice API available to humans.
2. **Validated effect contracts:** define and validate effect kinds, required fields and target/cost semantics at the parser/engine boundary. Extract cohesive families gradually behind existing behavior tests; avoid one large rewrite or broad framework replacement.
3. **Versioned persisted state:** introduce a schema version and deliberate migration/rejection behavior. Test save/resume during choices, stack resolution and triggers, including changed object incarnations and invalid selections.
4. **Honest support tiers:** distinguish unrecognized, recognized, behavior-tested, and supported within a documented mode/deck. Use curated supported decks for reliable play. Avoid marking a whole card playable merely because one phrase became readable.

For each family, use actual card wording plus engine tests for successful resolution and negative controls: targeting, controller restrictions, payment, timing, target changes before resolution, and save/resume where relevant. Reuse repository CI and temporary/injected test fixtures; never use live services in tests. Preserve the CLI/ReactPHP runtime and unrelated Composer wiring.

## Implemented first choice milestone

Optional land-entry life payments now use an explicit engine decision before the land enters. The decision records the responsible player, legal options, selection bounds and a monotonic choice identity; the saved entry queue and remaining resolution steps resume after restart. Invalid, wrong-player, repeated and stale answers are rejected without a saved mutation. Forced-tapped entries remain tapped even if the player pays; payment is offered on either player's turn whenever the controller has enough life.

Discord panels route these answers through the engine and persisted match transaction. The practice bot makes its own conservative selection using the same API, rather than embedding policy in the rules engine. Entry triggers wait for the answer, and later spell effects wait for the entry.

Saved games now carry `schemaVersion: 2`. Unversioned/version-1 games load with defaults for the new entry queue and choice counter; newer or invalid versions are rejected. Older bot builds cannot safely resume version-2 pending entry choices: keep the upgraded code when resuming them.

[EntryLifeChoiceTest](../tests/Game/EntryLifeChoiceTest.php) covers acceptance/decline, low/insufficient/equal life, other-turn resolution, save/resume, forced tapping, batched selected entries, stale/repeated/wrong-player actions, trigger ordering, nested paid continuations, reanimation/unearth entry instructions, practice-bot decisions and legacy/future state versions. [MatchesTest](../tests/MatchesTest.php) exercises serialized controls and persisted interaction routing using temporary storage. This milestone does not change recognition coverage, type/color/devour policies or deck eligibility; those remain separate follow-up families. No configuration contract changed, so `env.example` needs no new variables.

## Coverage evidence

Measurements used the same existing imported pools and shared local MTGJSON SQLite at `D:/GitHub/DiscordPHP-MTG/var/mtgjson/AllPrintings.sqlite`; no download or reimport occurred. Baseline parser: `3c5840e`. Final parser: `604e12662560d14c9002477f1181b8fe08a8f7ea`, merged by PR #125. The baseline parser was loaded separately without reverting the checkout.

| Scope | Baseline read whole | Final read whole |
| --- | --- | --- |
| Modern | 7,764 / 22,399 (34.7%) | 7,764 / 22,399 (34.7%) |
| All | 9,204 / 28,658 (32.1%) | 9,204 / 28,658 (32.1%) |

PR #125 adds **zero whole-card coverage**. It accepts the uncontracted two-sentence chosen-creature fight wording through existing mechanics. [ChooseFightTest](../tests/Game/ChooseFightTest.php) verifies mutual damage without a bonus, controller restrictions, payment, and removal of the opposing target in response. Four focused tests/16 assertions passed; the existing pumped-fight regression also passed. Exact-head CI run `38458441620` passed full Pint and PHPUnit on PHP 8.3, 8.4 and 8.5. This is offline/CI evidence, not live Discord acceptance. No measured model-efficiency or cost savings are claimed.

## Ownership and continuation boundaries

[PR #124](https://github.com/Valgorithms/DiscordPHP-MTGPocket/pull/124), branch `claude/card-coverage-gaps-sc84tj`, head `6ba030f8a6844f4a11b52b677d142c34399a4853`, covers chosen creature types and typed team pumps. Claude ownership was unresolved at review time: preserve its branch and treat it as potentially owned. Refresh ownership and upstream before touching that family; do not assume Claude was stopped or its parent session migrated.

Use descriptive branches and open PRs, preserve unrelated local files, and distinguish recognized text from functional gameplay. This continuation plan authorizes neither runtime refactoring by itself nor live bot startup, token-bearing builds, releases or deployment. Follow the current human task authorization and repository workflow.

## Current coverage continuation

The [resumable creature-sacrifice milestone](resumable-edict-choices.md) adds validated, persisted each-player choices and Discord/practice companions. New saves now use schema version 7 after the [Fabricate choice milestone](fabricate-resolution-choices.md); earlier version notes retain their historical migration context.

The [functional coverage ledger](functional-coverage-ledger.md) pins the October 22 corpus at 28,729 names and separates recognition, explicit gaps, scoped behavior evidence and whole-card review backlog. It supplies the measurable continuation baseline; historical recognition tables below retain their original dates and scopes.

The [2026-10-20 coverage checkpoint](card-coverage-progress.md) records a fresh, hashed public corpus, the current recognition baseline, tested graveyard-cast behavior, and remaining scope. It also refreshes the older ownership status above: #124 is merged, while #327 covers enchanted/equipped conditional bonuses and keywords. Recognition percentages remain separate from gameplay support.

The next [delayed-upkeep-draw milestone](delayed-upkeep-draw.md) adds an exact one-card delayed-draw family through the ordinary trigger queue. It advances saved-state format to version 3, with legacy migration and rejection of missing delayed state. See that note for the tested behavior, compatibility boundary, recognition delta, and remaining limits.

The [2026-10-23 controller-damage checkpoint](controller-damage-coverage.md) refreshes current main and open-PR ownership, adds an offline JSON recognition audit, and separates its fixed-controller damage contract from whole-card certification. It records exact corpus fingerprints, bounded gameplay checks, unresolved validation limits, and the full-corpus completion definition.

The [fading milestone](fading-coverage.md) adds numbered fade counters and the distinct upkeep sacrifice timing, with source/control-change and save/resume tests. It reuses the existing persisted counters and trigger records without changing the state schema introduced by delayed draws.

## Sacrifice-specific observer follow-up (2026-10-23)

The [Mayhem Devil milestone](sacrifice-observer-lookback.md) now preserves selected-group sacrifice callbacks and ordinary single-sacrifice source context, distinct from actual creature deaths. Its pinned WAR printing has scoped evidence only: recognition remains 11,282/28,729 and whole-card certificates remain zero. The next source-backed seed is Disciple of the Vault: determine all-player artifact-graveyard recognition and observer visibility before claiming runtime coverage. Broader replacement/continuous-condition/choice/APNAP limits remain explicit.

The [artifact-graveyard observer milestone](artifact-graveyard-observer-lookback.md) extends selected-group lookback to same-controller artifact/permanent burial callbacks, with exact Marionette Master tests at printed power. The complete Disciple ability remains unread and is tracked separately. Next, explicitly test modified source power after departure and reincarnation; the printed-power fallback is not a last-known-power certificate. Fabricate decisions, all-player optional callbacks and whole-card certification remain outside this slice.

The [departed-source statistics milestone](departed-source-statistics.md) now reproduces and fixes modified Marionette power, per-incarnation last-known statistics and surviving-source current power. Legacy saves cannot reconstruct missing departed statistics; this remains explicit. Next, implement the separately unread Disciple optional/all-player artifact ability with real resolution choices and negative controls, without changing recognition claims before measurement.

The [Fabricate choice milestone](fabricate-resolution-choices.md) follows the same exact Marionette through paid entry, counters/Servos, departed-source fallback, persisted resolution and Discord/practice decisions. Admission is unchanged; earlier automatic-counter saves retain their encoded effects. Disciple remains a separate unread candidate; scoped Marionette evidence does not certify its newest printing or every interaction.

The [Disciple optional-burial milestone](disciple-optional-artifact-burial.md) adds all-player artifact burial and explicit target-opponent accept/decline at resolution, persisted schema 8, Discord/practice routes and a targeted eight-name candidate superset. The original overall recognition report remains historical; Fangren Marauder is the next separately measured optional controller-life-gain candidate.

The [Fangren optional-life-gain milestone](fangren-optional-artifact-burial.md) follows the same all-player burial event with a separate untargeted controller decision, persisted schema 9 and Discord/practice controls. It verifies ordinary gain prevention, modifiers and life-gain observers without changing Disciple targets. Ten names now have scoped evidence; whole-card certificates remain zero and aggregate recognition remains historical. The next measured unread seed is Molder Beast's temporary source buff, requiring incarnation and turn-expiry proof before support claims.

The [Molder Beast milestone](molder-beast-artifact-burial.md) proves the exact all-player burial +2/+0 boost through existing source-incarnation, persistence and cleanup behavior. It changes no engine state schema or optional decision. Eleven names now have scoped evidence; aggregate recognition stays historical and whole-card certificates stay zero. Next is the separately unread complete 5DN Moriok Rigger optional +1/+1-counter ability, requiring explicit resolution choices, persistence, source identity and Discord/practice controls.

The [Moriok Rigger milestone](moriok-rigger-optional-counter.md) implements the exact optional permanent source counter with original-controller decisions, persisted schema 10, old-incarnation isolation and Discord/practice routes. It retains older optional life choices and Molder cleanup behavior. Twelve names now have scoped evidence, no whole-card certificates are issued, and aggregate recognition stays historical. Next is the measured unread Summoning Station optional source-untap clause; its complete tap-token activation also needs paid runtime evidence.

The [Summoning Station milestone](summoning-station-optional-untap.md) verifies paid tap-token activation, optional original-source untap and another activation, schema11 choices/legacy migration and Discord/practice routes. Its new stun control fixes the shared single-permanent untap path; mass untap and untap costs remain outside that evidence. Thirteen scoped names still confer no whole-card certificates. Next is complete Krenko's separately unread optional red-payment/temporary-haste token clause.

The [Krenko milestone](krenko-optional-red-goblin.md) adds explicit original-controller red payment, temporary-haste Goblin creation, schema 12 and Discord/practice routes. It verifies complete paid cast and activation, colored mana/decline controls, departure/save/cleanup and simultaneous Damnation callbacks. Fourteen scoped names confer no whole-card certificates; aggregate recognition remains historical. Next is Ich-Tekik source/Golem counters, retaining its unread Partner clause.

The [Ich-Tekik milestone](ich-tekik-artifact-burial-counters.md) verifies exact source/Golem counters through existing effects and fixes subtype counters excluding noncreature Kindred. Paid entry/Smelt/Damnation/Shatterstorm, source identity, original controller, current Golems, persistence and cleanup are scoped evidence. Partner remains explicitly unread; no schema or choice route changes. Fifteen scoped names/two gaps/one overlap still issue zero whole-card certificates. Next: Joven and Chandler artifact-mana-value counters, retaining its unread temporary-control activation.
