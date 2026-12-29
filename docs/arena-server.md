# Arena server: what a screen sends and gets

`bin/mtgpocket-server.php` runs the games of Civ13's card tables, its browser page and its Discord page. It listens on the loopback address only; a gateway in front of it says who is asking. The engine owns every rule, so a screen only shows what it is told and sends back what was picked.

## Who is asking

Requests without `X-Sidecar-Token` may list tables and watch. With it, `X-Civ13-User` is the player's id (a ckey, or a Discord id, which becomes `d:<id>`) and `X-Civ13-Name` their name, percent-encoded. A game world may say `playerId` in the request instead. A seat is never taken from a request: whoever has no seat in a game sees no hand and can move nothing.

`X-Status-In-Body: 1` answers a refusal as HTTP 200 with `ok: false` and `status`, for clients that lose the body of an error (rust_g).

## Requests

| Request | What it does |
| --- | --- |
| `GET /api/v1/matches` | Tables: `matchId`, `stage`, `practice`, `players`, `yourSeat`, `joinable` |
| `POST /api/v1/matches/create` | `practice` true: against the practice bot. False: a table that waits (`stage` `waiting`). `battle` with an id: that solo battle |
| `POST /api/v1/pocket` | Everything between games, see below |
| `POST /api/v1/matches/{id}/join` | Takes the free seat, or returns to one's own |
| `GET /api/v1/matches/{id}/view` | The game as this player may see it |
| `POST /api/v1/matches/{id}/command` | One move |
| `GET /api/v1/assets/cards/{size}/{face}/{id}.webp` | Cached, chunk-streamed card art (`RAM` -> `DISK` -> async Scryfall fetch; supports `HEAD` and `If-None-Match` / `304`) |
| `POST /api/v1/assets/warm` | Enqueues background pre-warming for `specs` or `cards` |
| `WS /ws/v1/matches/{id}` | Sends `snapshot`, `update`, `error` and `closed`; takes the same moves, `sync` and `ping` |

## Between games

`POST /api/v1/pocket` with `request` (and `playerId` and `name` from a game world) does one thing and always answers with `home`: points, packs, decks, missions, goals, starter decks to pick from and the solo battles.

| `request.do` | With | Also answers |
| --- | --- | --- |
| `home` | | |
| `starter` | `starter`: one of `home.starters`, once | |
| `open_pack` | `with`: `free` (one a day), `won` or `points`; `set`, `color` | `pack` |
| `cards` | `page`, `size` (40 at most), `set`, `color`, `rarity`, `name`; `all` for cards that are not owned too | `cards` |
| `deck`, `use_deck`, `delete_deck` | `deck` | `deck` for the first |
| `save_deck` | `name`, `cards` (key => copies), `deck` to change one | `deck` |
| `auto_deck` | `colors`: a deck of the player's best cards, not saved | `deck` |
| `deck_help` | `words` (what the player wants or asks, 500 bytes at most) and `cards` (key => copies of the deck they look at, if any), then `id` to look again | `help`, see below |
| `buy`, `sell` | `card`, `count` | `bought`, `sold` |
| `sell_extras` | | `sold` |
| `looks` | | `looks`, see below |
| `use_back` | `back`: one the player has unlocked | `looks` |
| `use_lands` | `lands`: pictures the player has unlocked; `land` (`Plains`, `Island`, `Swamp`, `Mountain`, `Forest`) to change only that one | `looks` |
| `buy_look` | `look`: `back:<id>` or `lands:<id>` of one with a `price` | `looks` |

With `show`, what `cards` takes, any of them answers with that page of cards as well, as it is afterwards.

What starter decks hold, what battles there are and what everything pays is in `config/arena.php`; card backs and lands are in `config/looks.php`. The first set, Foundations, comes with the server (`resources/pools`); `php bin/import-cards.php` adds more.

A game is played with the deck its player uses, or a ready-made one when they have none. When it ends, `view.result` says what it paid this player: `points`, `packs`, `first` (a battle won for the first time), `done` (missions and goals) and `unlocked` (card backs and lands). A practice game that is no solo battle pays nothing. `view.battle` is the solo battle's `id` and `name`, and `view.prompt.tip` helps beginners in practice games and battles.

Points, cards and decks are the Discord bot's own records, kept in `--data` (or `MTGPOCKET_DATA`, or `var/data`), so a player has the same ones in both. A ckey that is linked to a Discord account uses that account's record; one that is not has its own, `b.<ckey>`, which is added to the account's when they are linked. Guests keep nothing.

## Card backs and lands

Players unlock card backs and pictures for their basic lands by playing, or buy them with points; `config/looks.php` lists them all and says how. They change how cards look and nothing else. Whatever a request reaches is unlocked at once, also what a player had reached before it was there: `unlocked` in the answer, and in `view.result` after a game, lists what is new (`kind`, `id`, `name`). Each of `home.chapters` lists the same of what winning all its battles unlocks, as `unlocks`. `home.newLooks` counts what the player has unlocked and not looked at yet, and `home.back` is the picture of the back they use.

`looks` answers with `back`, the one in use, `lands`, land name => the id of its pictures, and `looks`, all there are:

- `kind`: `back` or `lands`. `id`, `name`.
- `owned`, and `isNew` for what the player sees for the first time.
- `how`: how to unlock it, in a sentence, with `progress` and `goal`; `price` for what is bought.
- `picture`: for a `back`, its picture. `cards`: for `lands`, the five lands with these pictures.

In a game, the lands of each player have the pictures they chose, for everyone who looks. `view.players[].back` is the picture of each player's back, null for a guest or the practice bot, whose cards have the back of every Magic card; opponents of solo battles have their own (`back` and `lands` in `config/arena.php`).

All of these are pictures of real cards. The one of a back is named by its Scryfall id: `https://backs.scryfall.io/{size}/{first letter}/{second letter}/{id}.jpg`, with `small`, `normal` or `large` as the size. A new back needs only its line in `config/looks.php`.

## What just happened

`view.recentEvents` lists what the last few moves did, in order, so that a screen can show it: it plays those whose `seq` is above that of the view it had before. It is empty after the server was restarted.

| `type` | With |
| --- | --- |
| `cast` | `id`, `seat`, `targets` (`p:<seat>`, `o:<id>` or `s:<id>` on the stack), `card`: the spell as everyone saw it, null when it was cast face down |
| `ability` | `id` of what has the ability, `seat`, `targets` |
| `move` | `id`, `from`, `to` (zones; a token comes from `gone`), `seat` of its owner, `token`. No `id` when a card goes from one hidden zone to another and is not this player's |
| `damage` | `id` of what dealt it, `target` (`p:<seat>` or `o:<id>`), `amount`, `combat` |
| `life` | `seat`, `amount`: negative for life lost |

A permanent also says whether it is a `token`, whether it stays tapped in the next untap step (`frozen`), and its `printedPower` and `printedToughness`. Tokens have a `scryfallId` as cards do, from `resources/token-pictures.json`; `php bin/token-pictures.php` writes that list again for new sets.

## What is asked

`view.prompt` is the one question this player has to answer now, or `wait`:

- `id`: sent back with the answer, so that an answer to an old question is refused.
- `kind`: `wait`, `mulligan`, `priority`, `attack`, `block`, `damage` or `choose`.
- `text`: the question in words.
- `options`: `value`, `label`, and `objectId`, `seat` or `stackId` for what is on the table. `card` shows a card that is not in sight.
- `min`, `max`, `ordered`: how many to pick, and whether their order counts.
- `buttons`: answers that are no pick, such as `Decline`. `freeText`: an answer can be typed. `cancel`: a spell being cast can be taken back.

Whatever a move costs besides mana is asked for in the same way, after its targets: which creature to sacrifice, which cards to discard or exile, who crews, and which of two ways to pay. Nothing is asked when there is only one way, or when it makes no difference, as with two tokens that are the same. The game does not change until all of it is answered. A command that goes to the engine directly can say it at once in `gives`, a list of object ids and `way:…` values.

## Moves

| Move | When |
| --- | --- |
| `play {cardId, how}`, `use {objectId, index}`, `pass` | `priority`, from `view.legalActions` |
| `pass_until` | `priority` with `legalActions.canPassUntil`: passes until something happens, see below |
| `stop_passing` | While the player's own entry in `view.players` has `passing` |
| `answer {promptId, values}` | `mulligan`, `choose`; `damage` with `values` as option => amount |
| `declare_attackers {attackerIds, targets}`, `declare_blockers {blocks}` | `attack`, `block` |
| `cancel`, `set_auto_pass {autoPass}`, `concede` | A move begun, any time, any time. Conceding closes a waiting table |

`expectedSeq` (the `seq` of the view that was looked at) refuses a move made on an older state with 409; the screen then shows the newest one. A move the rules do not allow is a 400 whose `error` is written for the player.

`pass_until` goes on passing for a player who could do something but does not want to. It ends when an opponent casts or triggers something this player could respond to, when they are attacked, when their own spell is done in their main phase, in their next main phase, and with any move of their own. Questions are asked as always.

## Help with decks

`deck_help` takes a wish or a question in the player's own words. `help` has an `id`, and either `waiting`, the seconds after which to ask again with that `id`, or the answer:

- `task`: `build`, `improve` or `question`.
- `lines`: what to say. Card names are in `**bold**`.
- `deck`: a proposed deck like that of `auto_deck`, not saved. A question has none, nor does a wish the player has too few cards for.
- `changes`: for `improve`, what goes out and in: `out`, `in`, `count`, `why`.

The game picks every card itself (`src/MTGPocket/Decks/`), out of cards the player owns, so a proposed deck can be played. The AI only reads the words into a form: what the player wants, or what a question is about. The game words every answer itself from what it counts, because the AI got rules wrong and praised cards for what they don't do when it was asked to answer.

The AI is Civ13's Ask for Help service. `--help-spool` (or `MTGPOCKET_HELP_SPOOL`) names the folder it answers in; Civ13's host scripts set both sides up. Without it, or while the service is away, the words are read without the AI.

`php tests/Decks/eval/run.php` scores how well wishes are understood, with `--ollama` and `--model` for the AI.
