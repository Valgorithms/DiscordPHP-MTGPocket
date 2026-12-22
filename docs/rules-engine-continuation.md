# Rules-engine architecture and continuation

This is the short, current guide. Milestone-by-milestone history lives in [rules-engine-history.md](rules-engine-history.md); read it only when a past decision matters. Keep this file small: record a milestone in the history and the ledger, not here.

This is a continuation plan, not a claim of complete Magic rules support or authorization to deploy.

## Current state

- Counts of scoped names, explicit gaps, overlaps and whole-card certificates live only in [the functional coverage ledger](functional-coverage-ledger.md) and `config/coverage-evidence.json`. Do not copy them elsewhere.
- Recognition (a parser match) is separate from verified gameplay support. No whole-card certificates have been issued.
- Saved games carry `schemaVersion` (`Game::STATE_VERSION`). Older versions load through deliberate migration; newer or invalid versions are rejected.
- `config/coverage-evidence.json` pins the SHA-256 of evidence sources and tests. After changing a pinned file, run `composer pins`; `FunctionalCoverageLedgerTest` fails otherwise.

## Foundation to preserve

Keep the current engine rather than starting a broad rewrite. [CardDefinition](../src/MTGPocket/Game/CardDefinition.php) turns imported card data into engine definitions; [TextParser](../src/MTGPocket/Game/TextParser.php) recognizes supported text; [Game](../src/MTGPocket/Game/Game.php) owns authoritative state, priority, stack resolution and target revalidation. What each effect type does lives in [Effects](../src/MTGPocket/Game/Effects/EffectTable.php), one trait per family. Mana helpers and Discord presentation remain separate. Deterministic seeds, injected test data and save/load support are useful foundations.

Continue card functionality through coherent ability families. Small wording fixes are appropriate when they reuse verified mechanics.

## Rules for engine work

- Player decisions go through `pendingChoice`, `decision()` and the resolution resume path. The engine validates answers (responsible player, legal options, choice identity) and persists them; Discord panels and the practice bot use the same API. Automated selection belongs in bot policy, not in the engine.
- A "you may …" decision at resolution is an entry in [OptionalChoices](../src/MTGPocket/Game/OptionalChoices.php) plus the parser wording that emits it. The engine, save validator, panel and practice bot read that table; do not add per-card choose methods, panel actions or prompts. `You may <effect>` with nothing to pay is read by `TextParser::optionalSentence()` for every effect that is read on its own.
- Prefer a general mechanism over a card-specific one: a new wording should reuse an existing effect, choice or selector before adding a new string discriminator.
- A new effect type is a method in its family's trait under `Game/Effects/` plus one line in `EffectTable`; `EffectTableTest` fails when the parser writes a type the engine does not apply.
- "Which objects?" is a [Selector](../src/MTGPocket/Game/Selector.php), such as `creature&opp&tapped`: targets, filters, `each`, `all` and trigger watches all read the same terms. Write a composed selector in the parser instead of adding a kind; add a term only for a new property.
- A longer description of objects (`tapped creature or Vehicle with mana value 3 or less`) is read by [ObjectText](../src/MTGPocket/Game/ObjectText.php) wherever a wording can already name a type; [DescribedText](../src/MTGPocket/Game/DescribedText.php) puts the resulting selector in place as `{…}`. Teach a new qualifier there once, not in each wording. A number in it can be a count (`mv_le_#…`, see `Selector::counted()`), worked out when the engine looks.
- A condition (`if …`, `as long as …`, `unless …`, `Activate only if …`) is read by [ConditionText](../src/MTGPocket/Game/ConditionText.php) for every wording that can hold one, and judged by `Game::conditionMet()`. Teach a new condition there once; something that happened this turn is a fact written down by `Game::happens()`.
- An amount (`where X is …`, `equal to …`, `for each …`) is read by [AmountText](../src/MTGPocket/Game/AmountText.php) for every wording that can hold one, and worked out by [Quantities](../src/MTGPocket/Game/Quantities.php). Teach a new count there once, in both; never add an amount to a single effect.
- What is divided or distributed among targets is read by [DivideText](../src/MTGPocket/Game/DivideText.php) as effects `divided`, and each target's share is asked for by [Dividing](../src/MTGPocket/Game/Dividing.php) as it goes on the stack; never divide for the player.
- An X that was paid (`twice X`, `If X is 5 or more`, `X target creatures`) is read by [XText](../src/MTGPocket/Game/XText.php) as the count `x`, and as many targets by `Game::forX()`. What a spell or ability did itself (`discarded this way`, `the revealed card's mana value`) is the count `did DEED {…}`: teach a new deed in `AmountText::DEEDS_DONE` and one `happens()`.
- A cost besides mana (`sacrifice another creature`, `exile a card from your hand`) and what makes something cost more or less are read by [CostText](../src/MTGPocket/Game/CostText.php) for every wording that can hold one, and planned and paid by [Costs](../src/MTGPocket/Game/Costs.php). Teach a new cost there once, in both.
- An ability in quotes that one card gives another is read by [QuotedText](../src/MTGPocket/Game/QuotedText.php) wherever a wording can give a keyword, and written on the permanent by `Game::giveAbilities()`. Read such a wording's keywords with `keywordList()` and quotes come with it; never handle a quoted ability in one wording.
- What tokens a card makes is read by [TokenText](../src/MTGPocket/Game/TokenText.php) for every wording that creates them. Teach a new part of a description, or a token known by its name, there once.
- Where a card goes from a graveyard or a hand, and how it arrives, is read by [GraveyardText](../src/MTGPocket/Game/GraveyardText.php) for every wording that moves one. `When you do, …` is the effect `reflexive`, a trigger of its own that chooses its targets once what came before is done.
- Who gains control of what, and for how long, is read by [ControlText](../src/MTGPocket/Game/ControlText.php). Change control with `giveControl()` in [Control](../src/MTGPocket/Game/Control.php), never by setting `controller`: it goes back to the right player when the effect ends.
- Who can't, must or pays to attack or block is read by [CombatText](../src/MTGPocket/Game/CombatText.php) for every wording that can give a keyword, and worked out and paid by [Combat](../src/MTGPocket/Game/Combat.php). A bonus for a described group is read by `describedBonus()` and `describedPump()` in `DescribedText`; one that depends on a keyword or power carries `asks`. Ask many questions about one board inside `Game::asItIs()`.
- Which counters go on what is read by [CounterText](../src/MTGPocket/Game/CounterText.php) for every wording that puts, removes or enters with them. An effect on one object its controller chooses without targeting says `'among' => <selector>`; the engine asks for it whatever the effect does.
- Put counters on a permanent with `putCounters()` in [Counters](../src/MTGPocket/Game/Counters.php), never with `addCounters()`, which only takes them off or fills in a new object: doubling and triggers happen there.
- What is copied, and how the copy differs, is read by [CopyText](../src/MTGPocket/Game/CopyText.php) for every wording that copies a permanent or card, and made by [Copies](../src/MTGPocket/Game/Copies.php). A choice of one object as something resolves or enters goes through `Game::askForOne()`; add a reason to it, not a new kind of choice.
- A new trigger event is a row in [TriggerText](../src/MTGPocket/Game/TriggerText.php); the first row that fits wins. Another wording of an event that is read already goes in `REWORDINGS`. `TriggerTextTest` fails when a row waits for an event the engine never announces. Two events for one ability, and `during your turn` or `while …`, are taken apart by [EventText](../src/MTGPocket/Game/EventText.php): never write a row for a combination.
- A trigger no row reads is read by [HappeningText](../src/MTGPocket/Game/HappeningText.php): who does what to whom. A new verb is a row in `DEEDS` (an object) or `DOINGS` (a player) and one `tell()` of [Happenings](../src/MTGPocket/Game/Happenings.php) where it happens. A condition on what the event is about goes in `ConditionText::aboutIt()`.
- What is done later (`at the beginning of the next end step`, `whenever … this turn`) is read by [LaterText](../src/MTGPocket/Game/LaterText.php) around any effect that is read on its own, and kept by [Later](../src/MTGPocket/Game/Later.php). Teach a new time there once, in `TIMES` and one `nowIs()`; what moves an object while something resolves already says so through `touch()`.
- What a permanent becomes (types, colors, base power and toughness, losing its abilities), and how long an effect lasts that does not end this turn, is read by [BecomeText](../src/MTGPocket/Game/BecomeText.php) for every wording that can give a keyword, and written on the permanent by [Changes](../src/MTGPocket/Game/Changes.php). Ask `definition()` for what it is now and `printed()` for its card; teach a new duration in `lastsUntil()` and `stillLasts()`.
- What makes mana, what that mana can be spent on and what it does to a spell is read by [ManaText](../src/MTGPocket/Game/ManaText.php) for abilities and effects, and worked out and paid by [ManaSources](../src/MTGPocket/Game/ManaSources.php). Work out a payment for a spell or ability inside `spendingOn()`, so that limited mana counts. A choice of a color or another word while something resolves goes through `askForWord()` in [WordChoices](../src/MTGPocket/Game/WordChoices.php); add a reason to `WORDS`.
- What prevents damage, and what damage can't be prevented, is read by [PreventText](../src/MTGPocket/Game/PreventText.php) as one rule (`to`, `by`, `combat`, how much, what follows) and applied by [Prevention](../src/MTGPocket/Game/Prevention.php), which every damage passes through. Teach a new whom or by whom in `everyone()` and `isAbout()`; never check for prevention in an effect.
- Who searches which library, for what, and where it goes is read by [SearchText](../src/MTGPocket/Game/SearchText.php) as one effect, `find`, and carried out by [Searches](../src/MTGPocket/Game/Searches.php). Take the cards of any search from `searchable()` and end it with `searched()`; teach a new limit on what may be found together in `mayTake()`.
- What is done with the top cards of a library, looked at, revealed or exiled, is read by [TopText](../src/MTGPocket/Game/TopText.php) as one effect, `top`, a list of acts, and carried out act by act by [TopCards](../src/MTGPocket/Game/TopCards.php). Teach a new destination in `topPlace()` and `goesTo()`; anything else done about the card is an effect read on its own by `topDoes()`.
- Who may play which cards from exile, a graveyard or the top of a library, for how long and for what is read by [PlayText](../src/MTGPocket/Game/PlayText.php) as one rule, and asked and used by [Permissions](../src/MTGPocket/Game/Permissions.php). Teach a new time in `PLAY_WHILE` and `permissionHolds()`, a new price as a key of the rule; never add a way to cast to `castOptions()` for it.
- What a card does with cards it exiled (`exiled this way`, `exiled with CARDNAME`, `the exiled card`) is read by [ExileText](../src/MTGPocket/Game/ExileText.php) as `exile WHO {selector}` for counts, conditions and effects, and looked up by [Exiled](../src/MTGPocket/Game/Exiled.php). A copy of an exiled card is cast through `may_play` with `copy`.
- Which spells or abilities on the stack a card is about, and copies, new targets or countering of them, is read by [StackText](../src/MTGPocket/Game/StackText.php) as a target kind (`spell{…}`, `onstack{…}`), and done by [OnStack](../src/MTGPocket/Game/OnStack.php). Copy with `copyOnStack()`; teach a new property of a spell or ability in `onStack()` and `fitsOnStack()`. Tell events about one inside `whileCaused()`.
- What a card does to abilities of other objects (they trigger again or never, can't be activated, are lent, or cost mana of any color) is read by [AbilityText](../src/MTGPocket/Game/AbilityText.php) as a made-up keyword, and asked by [OtherAbilities](../src/MTGPocket/Game/OtherAbilities.php). Teach a new cause of a trigger in `CAUSES` and `isCausedBy()`; never put a second trigger on the stack anywhere but in `trigger()`.
- Which objects have a name (another's, one that is said, or a chosen one) is read by [NameText](../src/MTGPocket/Game/NameText.php) as part of any description. Have a player choose a card name with `askForName()` in [WordChoices](../src/MTGPocket/Game/WordChoices.php); never pick one for them.
- What a player chooses that is no object (a color, a type, a number, a word, one of several keywords or counters) is read by [ChoiceText](../src/MTGPocket/Game/ChoiceText.php), as something enters (`chooses`) or resolves (`choose_word`), and asked by `askToChoose()` in [WordChoices](../src/MTGPocket/Game/WordChoices.php). What follows is said with the terms `hued_is_chosen`, `kind_is_chosen` and `parity_is_chosen` in any selector; never choose for the player.
- Who can't cast, play, activate or put onto the battlefield what, from where and when is read by [CastText](../src/MTGPocket/Game/CastText.php) as one rule, and asked by `forbiddenBy()` in [CastLimits](../src/MTGPocket/Game/CastLimits.php). Teach a new limit as a key of the rule, there and in `isForbidden()`; never add a check to `whyNotCast()` for it.
- Who gets poison counters, wins or loses the game is read by [OutcomeText](../src/MTGPocket/Game/OutcomeText.php) wherever a player can lose life. End the game with the effect `lose_game` and ask `Game::cantLose()` first; never call `lose()` from an effect without it.
- Effects are associative arrays with string discriminators. Validate new kinds at the parser/engine boundary and extract cohesive families gradually behind existing behavior tests.
- For each family, use actual card wording plus engine tests for successful resolution and negative controls: targeting, controller restrictions, payment, timing, target changes before resolution, and save/resume where relevant.
- Unsupported text is shown to players by [MatchMessageBuilder](../src/MTGPocket/Builders/MatchMessageBuilder.php). An empty unsupported list measures recognition, not correctness.
- Never use live services in tests. Preserve the CLI/ReactPHP runtime and unrelated Composer wiring.

## Known engine heuristics

These substitute engine policy for a player decision and are candidates for explicit choices:

- `Game::weakest()` picks what is sacrificed as a cost: the weakest, or the one with the most power, toughness or mana value when the effect counts it.
- `Remove a counter` of no named kind takes what hurts from its controller's own permanents, and what helps from others'.
- `Counters::countersBecome()` adds what adds counters before it doubles, instead of asking for the order.
- `Costs::costCandidates()` picks what any other cost takes in the same way: the least worth first, the card itself last. Of two ways to pay, the first that can be paid is used.
- `Prevention::afterPrevention()` picks the order in which several rules prevent the same damage: everything first, then a part, then what is used up; after doubling.
- The devour entry path sacrifices the controller's other creature tokens automatically.

## Open milestones

1. **Explicit resumable choices** for the remaining heuristics above, including choosing none where permitted.
2. **Validated effect contracts** at the parser/engine boundary.
3. **Versioned persisted state**: test save/resume during choices, stack resolution and triggers.
4. **Honest support tiers**: unrecognized, recognized, behavior-tested, and supported within a documented mode or deck.

## Ownership and authorization

Use descriptive branches and open PRs, preserve unrelated local files, and check open PRs for overlapping families before starting one. This guide authorizes neither live bot startup, token-bearing builds, releases nor deployment. Follow the current human task authorization and repository workflow.
