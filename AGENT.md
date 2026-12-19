# AGENT.md

This file provides guidance to AI coding agents when working with code in this repository.

## Project

Hisabi is a self-hosted, single-user personal finance tracker: Laravel 12 (PHP 8.2+) backend, React 19 + Inertia 2 + TypeScript + Tailwind 4 frontend (shadcn/Radix UI components in `resources/js/components/ui`). It parses bank SMS messages into transactions and shows what needs attention and where the money went.

Design context lives in `PRODUCT.md` (who it's for, tone, principles) and `DESIGN.md` (the "Wallet" visual system: tokens, type, components, motion). Read both before UI work.

## Commands

```bash
composer dev                 # server + queue + pail logs + vite, concurrently
npm run build                # production frontend build (feature tests that render Inertia pages need the Vite manifest)

php artisan test                                   # all PHP tests (sqlite :memory:, see phpunit.xml)
php artisan test --filter=TransactionControllerTest
php artisan test tests/Feature/Api/V1/TransactionControllerTest.php

npm run test                                       # Jest (jsdom) — tests in resources/js/**/__tests__ or *.test.*
npx jest resources/js/Utils/__tests__/<file>
npm run types                                      # tsc --noEmit
npm run lint                                       # eslint --fix
npm run format                                     # prettier on resources/ (4-space indent, single quotes, width 150)

php artisan hisabi:install   # interactive: create the user, optionally seed default brands/categories
```

Server install: `install.sh` (Ubuntu 22.04+ / Debian 12+, as root; `--domain` for HTTPS, `--import dump.sql` to start from an existing database). It sets up PHP 8.4, MySQL (MariaDB on Debian), Node 22 and Caddy; the app lives in `/var/www/hisabi` and runs as the `hisabi` user in its own php-fpm pool. The `.env` is written once (random DB password, socket connection) and kept; running the script again upgrades (down, pull, composer, `npm ci && npm run build`, migrate). After migrating it makes Passport's signing keys once (`passport:keys`, `storage/oauth-*.key`, gitignored); a server set up another way (Forge) needs `php artisan passport:keys` run once, and the test suite makes them when they're missing (`tests/TestCase.php`). There's no `config:cache`, so edits to `.env` and `config/hisabi.php` apply at once; routes are cached (`route:cache`).

CI (`.github/workflows/run-tests.yml`) runs on PHP 8.4 / Node 22: `npm run build`, `php artisan test`, `npm run test`.

UI preview (screenshots come only from here, never from the live app): a throwaway SQLite database seeded with `DemoAccountSeeder` keeps the owner's data out of it.

```bash
touch /tmp/demo.sqlite
DB_CONNECTION=sqlite DB_DATABASE=/tmp/demo.sqlite php artisan migrate --force
DB_CONNECTION=sqlite DB_DATABASE=/tmp/demo.sqlite php artisan db:seed --class=DemoAccountSeeder --force
# add a user with php artisan tinker, then serve from public/ (artisan serve drops DB_* variables):
cd public && DB_CONNECTION=sqlite DB_DATABASE=/tmp/demo.sqlite DEBUGBAR_ENABLED=false php -S 127.0.0.1:8123 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
```

## Review before every push

IMPORTANT: Before any `git push` or `gh pr create`, run the pre-push review in `.claude/skills/ship/SKILL.md`. In Claude Code, invoke the `ship` skill; any other agent reads that file and follows it. This applies every time: when asked to "push" or "open a PR", and for commits going to an existing PR branch. Skip it only when the user explicitly says so for that push.

The review reports blockers only, has subagents fix them, and reviews again. Small clean changes may go straight to main (a push to main can deploy); anything touching migrations, dependencies, config, routes, auth, deletes, SMS sync, paid AI calls, the install script, CI or agent config opens a PR.

## Architecture

### Request flow
- `routes/web.php` holds nearly everything. Inertia page routes (`/` home, `/insights`, `/transactions`, `/brands`, `/categories`, `/budgets`, `/settings`) render thin shells; the pages then fetch data from JSON endpoints under `/api/v1/*`, which are **also in `web.php`** behind session `auth` (not Sanctum). `routes/api.php` has only the SMS sync endpoint (below), and `routes/ai.php` the MCP server (below). Sanctum is for device tokens only (`sanctum.guard` is empty, so a session never stands in for a token), and tokens are made with artisan, never from a password over HTTP.
- The home (`/`, `pages/Home.tsx`) reads `/api/v1/home` (`GetHomeQuery` → `App\Domains\Home\Services\HomeService`): the stage, Needs you (brands without a category, budgets over or ahead of pace, unread SMS, transactions without a brand), the month against the same point last month with daily running totals, insights, budgets, recent transactions and a budget suggestion ("Not now" is stored in `users.preferences` until next month).
- The app unfolds with the data: `HomeService::getStage()` is `new` (no transactions), `early` (less than a month) or `full`. It's shared with every page as the Inertia prop `nav` (with the sidebar counts); Budgets and Insights appear in the navigation as they unlock.
- `/kiosk` is a standalone full-screen page for a wall-mounted tablet (no app layout): light by day, neutral dark from 22:00 to 06:00. It reads `/api/v1/kiosk` (this month's spending vs. the same time last month with daily running totals, spending by category, current budgets, the latest transaction), refreshes itself hourly and reloads daily at 4am. It has two pages that take turns every 20 seconds (a tap turns the page; dots in the footer show which is up): the overview (spending with the month chart, budgets) and every expense category with spending this month, down two columns (three past 14), with rows scaled to fill the page (`categoryLayout()` in `Utils/kiosk.ts`). Both stay laid out on top of each other, so turning is a fade; with nothing spent yet this month the overview stays up. The latest transaction sits in the footer of both.
- "Ask Claude" on the kiosk (the Ask pill in its footer), on the Laravel AI SDK (`laravel/ai`, keys in `config/ai.php`; model, effort, voice and how it speaks in `config/hisabi.php` `assistant`):
  - Flow: tap Ask → listening (a ring that follows the voice, stops after ~0.9s of quiet; `hooks/useVoiceRecorder.ts`, the pure silence logic `listenStep()` in `Utils/kiosk.ts`) or tap one of the suggested questions → `POST /api/v1/kiosk/transcribe` (OpenAI) → `POST /api/v1/kiosk/ask` → the answer page → `GET /api/v1/kiosk/speech/{id}` reads the sentence out (OpenAI TTS; skipped at night; played on its own AudioContext through a compressor and `SPEECH_GAIN`, since TTS comes out soft and iOS plays quieter where the mic was heard). Done or a minute alone goes back to the overview; "Ask again" continues the conversation (kept 3 minutes in the cache, no SDK conversation tables).
  - `ANTHROPIC_API_KEY` shows the Ask pill; without `OPENAI_API_KEY` questions are tapped, not spoken. The microphone needs HTTPS (`install.sh --domain`); on an iPad, allow the microphone for the site in Settings so the 4am reload doesn't ask again.
  - `App\Domains\AI\Agents\FinanceAssistant` only reads. Its tools (`app/Domains/AI/Tools`, over `App\Domains\AI\Services\LookupService`) work out the figures, comparisons included, and stage cards in `App\Domains\AI\AnswerCards`; Claude answers `{title, say, cards}` and only picks cards by id, so every number on screen comes from the data. Spending (a period's total), Breakdown, Budgets and Transactions; Balance (what there is now, all time: net worth = income − spending, cash = also − savings − investment, savings, investments, or a category/brand, with the change this month and the last 12 month ends); Trend (totals per day, week or month, at most 36 points). Balance and Trend draw a line (`components/Kiosk/TrendChart.tsx`). This month's spending, categories and budgets, and the savings and investment balances, are staged before the question, so common questions need no tool call. Tool results carry names and amounts only, never notes or SMS text.
  - `AskKioskQuestionCommandHandler` doesn't wrap the call in `DB::transaction` on purpose (it would hold the database while Claude answers); a cache lock keeps it to one question at a time, and the `kiosk-ask` rate limiter caps spending.
- MCP server for AI apps (Claude, ChatGPT, any app that speaks MCP): `POST /mcp` (`laravel/mcp`, `routes/ai.php`, `App\Domains\AI\Mcp\HisabiServer`), behind `auth:api`, one of Hisabi's scopes and the `mcp` rate limiter (120 a minute per connection). The owner pastes the address as a custom connector, signs in and approves.
  - Sign-in is OAuth 2.1 through `laravel/passport`; `Mcp::oauthRoutes()` adds discovery and dynamic client registration (`POST /oauth/register`). Tokens belong to `App\Domains\AI\Models\McpUser`, a sibling of `App\Models\User` on the same `users` table (guard `api`, provider `mcp_users`), because Passport's and Sanctum's `HasApiTokens` can't share one class; signing in and approving stay on the web guard. Access tokens last a day, refresh tokens a year; there's no device-code grant.
  - Scopes `mcp:read` and `mcp:write` (laravel/mcp's own `mcp:use` alone is refused with a 403). `App\Domains\AI\Mcp\Registrar` advertises them in discovery; it registers the `.well-known` routes again itself because a cached route closure runs in the class it was written in, and laravel/mcp's would advertise `mcp:use`. The approval screen (`pages/OAuth/Authorize.tsx`, Passport's authorization view, standalone like the login page) names the app and the host it returns to (the name is self-declared), and offers "See and change" (both scopes) or "See only" (`mcp:read`); `App\Http\Controllers\OAuth\ApproveAuthorizationController` grants what was chosen and never more than the app asked for, and nothing chosen is a no. Allow and Cancel are native form posts, since both redirect to the app; for the same reason, signing in on the way to the screen answers Inertia with a full page load (`Inertia::location`).
  - Ask tools (`app/Domains/AI/Mcp/Tools`, `mcp:read`, `IsReadOnly`, on a shared `AskTool`): `spending`, `breakdown`, `trend`, `balance`, `budgets` (with ids and categories) and `transactions`, over `LookupService` like the kiosk's, with the currency on every answer and notes on transactions; `find_transactions` (text, brand, category, type, amount, days; ids to change one), `list_categories` (id, name, type, brand count; one query) and `list_changes`. Bad input (dates, names) is a `ValidationException`, which the app gets as an error with the closest names. `HisabiServer` lists up to 50 tools per `tools/list` page (laravel/mcp's default is 15), since not every app asks for the next page.
  - Record tools (`mcp:write`, on a shared `WriteTool`, whose `shouldRegister` also guards `tools/call`): `add_transaction`, `update_transaction`, `add_sms` and `undo_change`. They call the app's services (`TransactionService`, `BrandMatcher::matchOrCreate()` for a brand in plain words, `SmsService::create()` with its duplicate check), never their own SQL. Every write runs in `ChangeLog::run()`, recording each row it wrote, so it's listed under the app's (OAuth client's) name in Settings → Changes made by AI apps and can be undone there or with `undo_change`. A day in the future is refused, "today" being the latest date anywhere (UTC+14), since the owner's days are local.
  - Plan tools (`mcp:write`, on `BudgetTool`): `create_budget`, `update_budget` and `delete_budget`, through `BudgetService` (whose `update()` takes every field, categories replaced with `sync`). They follow the app's budget form: monthly, weekly, yearly or custom; expense categories only, by name; never a saving goal; an amount with two decimals at most (`budgets.amount` is `decimal(8,2)`). `start` is required, since the form takes it from the owner's own calendar, and a new period needs one too; `end` is a custom budget's last day, stored as the day after, like the app. A budget is named in plain words (several with one name need the id) or by id.
  - Deletes take two steps, confirmed in the AI app, never in Hisabi: `delete_transaction` and `delete_budget` delete nothing and return what would go with a confirmation id (`PendingDeletes`, in the cache by kind and id, for the same user and OAuth client, 10 minutes, usable once); `confirm_delete` (`IsDestructive`) deletes it, unless it changed since. Each delete tool implements `Contracts\ConfirmsDelete` (its `KIND` and `confirm()`), and `ConfirmDelete::KINDS` maps a kind to its tool; Tidy's deletes add theirs there.
  - `app/Exceptions/Handler.php` answers `/mcp` and the OAuth endpoints in JSON whatever the `Accept`, so an app gets the 401 with its `WWW-Authenticate` header instead of a redirect to the login page.
  - Settings → AI apps (`components/Settings/AiApps.tsx`): the address (`url('/mcp')`, the `mcpUrl` prop) with Copy, and the connected apps (`GET /api/v1/ai/apps`, `App\Domains\AI\Services\AiAppService`). An app is connected while its client isn't revoked and it holds a token for the owner that isn't revoked and hasn't expired or can still be refreshed; it can "See and change" when one of those tokens has `mcp:write`. Revoke (`DELETE /api/v1/ai/apps/{id}`, no confirmation) revokes the client and every token, refresh token and code it holds, so its next `/mcp` call gets a 401 and it has to register and be approved again.
  - Last used is the newest `updated_at` among the app's tokens (no table): `TouchAccessToken`, last on the `/mcp` route, touches the current token at most once every 5 minutes, and a refresh (which revokes the old token) counts too. A token never touched since it was made reads as "not used yet".
  - Changes made by AI apps: `App\Domains\AI\Services\ChangeLog` records each write as one change in the `mcp` activity log, undoable as a whole. Rows of tables with no model (`budget_category`) are recorded whole, ids included, with `ChangeRecorder::rowsCreated()`/`rowsDeleted()` (read them before a delete, which cascades); undo removes created ones if unchanged (children first, `REMOVAL_ORDER`) and re-inserts deleted ones with their ids after the models, refusing when a parent in `PARENTS` is gone. Settings shows the latest 5 once there's one (`components/Settings/AiChanges.tsx`, `GET /api/v1/ai/changes?limit=`, up to 100 in the "See all changes" sheet), each with Undo (`POST /api/v1/ai/changes/{group}/undo`). An undo that would overwrite a later edit is refused with a 422 and `CannotUndoChange`'s reason, written under the row; one that works refreshes open pages through `notifyDataChanged()`.
- Frontend API clients live in `resources/js/Api/*.js` (fetch + CSRF token from the meta tag). Inertia pages resolve from `resources/js/pages/<Name>.tsx`.
- Components: `components/Wallet` (design-system pieces: `PageHeader`, `Panel`, `Tile`, `Ring`, `CountUp`, `EmptyState`, `format.ts`), `components/Shell` (floating sidebar, phone dock, navigation config), `components/Home` and `components/Insights` (page sections), `components/Kiosk` (the kiosk's cards, shared by its pages and Claude's answers, and the ask screens), `components/Domain` (older metric charts, budgets list).
- `Layouts/Authenticated.tsx` owns the Add dialogs (paste an SMS, add by hand). Pages open them with `requestAdd()` (Home and Transactions put `Shell/AddButton` in their header; phones use the dock's +) and refresh on `useDataChanged()` (`hooks/useDataChanged.ts`).

### Backend layering (CQRS-style)
API controllers in `app/Http/Controllers/Api/V1` are thin: they build a command/query DTO and call its handler. Each operation is a folder with three classes:

```
app/Http/Commands/<Domain>/<Name>Command/{<Name>Command, <Name>CommandHandler, <Name>CommandResponse}.php
app/Http/Queries/<Domain>/<Name>Query/{<Name>Query, <Name>QueryHandler, <Name>QueryResponse}.php
```

Handlers call domain services (command handlers wrap writes in `DB::transaction`); the Response object's `toResponse()` builds the `JsonResponse`. Follow this pattern when adding endpoints.

Domain code lives in `app/Domains/<Domain>/{Models,Services}` (Transaction, Brand, Category, Sms, Budget, User, Metrics, Home).

### Data model
Category (type: `INCOME` | `EXPENSES` | `SAVINGS` | `INVESTMENT`) → hasMany Brand → hasMany Transaction. A transaction's category is always derived through its brand. Sms optionally belongsTo Transaction. Budget belongsToMany Category. Models are global — there is no per-user scoping.

Deletes never cascade. `CategoryService::delete()` leaves the category's brands without a category and takes it off its budgets; `BrandService::delete()` leaves the brand's transactions without a brand (`transactions.brand_id` is nullable). Both show in Needs you until the user picks one, and both return what they changed so a caller can log or undo it. A transaction without a brand counts in no category's total; the API still sends it a brand, `{id: null, name: "No brand", category: null}`, so screens that read `brand.name` keep working.

### Totals and metrics
Every total comes from `App\Domains\Transaction\Services\Ledger`: by category type (only `EXPENSES` is spending), net worth (income − expenses), cash (also − savings − investment), and totals per day, month, brand or category, with the month's running totals. A transaction's type comes from its brand's category, so a brand without one counts in no type's total. New code reads totals from the Ledger instead of summing `transactions.amount` itself; that includes Ask on the kiosk (`LookupService`), whose balances add up what `Ledger::BALANCES` lists. `transactions.amount` is `decimal(15,3)`, cast to float on the model; MySQL returns a decimal (and any SUM or MAX over it) as a string, so raw reads outside the Ledger cast to float before JSON or arithmetic. Tests run on SQLite and won't catch a missing cast. A budget period runs from its start up to, not including, the start of the next (`Ledger::inPeriod()`) on every screen, so an SMS without a time (stored at 00:00) on the 1st counts in the new month only.

Insights metrics are `App\Domains\Metrics\Metrics\*` (extend `App\Domains\Metrics\Metric`, constructed with `from`/`to`, implement `calculate(): array`), one route per metric under `/api/v1/metrics/*` (`MetricsController`). The Insights page uses `income-allocation`, `category-breakdown`, `top-brands`, `spending-over-time`, `net-worth` and `net-worth-trend`; the rest feed the older charts under "More charts". Every metric reads `from`/`to` as whole days (`getDayRange()`, and `getPreviousRange()` for the same number of days just before), so the last day counts in full. The frontend sends local calendar dates (`toLocalDate()` in `Utils/dates.ts`), never `toISOString()`, which gives the day before east of UTC.

### SMS parsing pipeline
Bound via contracts in `AppServiceProvider` (`app/Contracts` → `app/BusinessLogic`):
1. `SmsTransactionProcessor::process()` splits input into lines (any line ending, blank lines dropped); consecutive lines that match a multi-line template together (e.g. Emirates Islamic's card purchases) stay one message.
2. `SmsTemplateDetector` matches each message against templates in `config/hisabi.php` (`sms_templates`, placeholders like `{amount}`, `{brand}`, `{date}`, `{time}`, `{card}`, `{ignore}`) and extracts values. Multi-line templates are tried first, then the rest in order; the first match wins. Templates are raw regex fragments (not escaped), so keep `/`, `(`, `)`, `+`, `*` out of them and cover that text with a placeholder. A template without `{brand}` recognises a message without creating a transaction (used to keep FAB account credits and DIB own-account transfers out).
3. `SmsParser` builds the `Sms` model; `Transaction::tryCreateFromSms()` creates the transaction, picking the brand via `BrandMatcher::matchOrCreate()` (`App\Domains\Brand\Services`): the brand whose name, or one of its `aliases` (JSON column, edited as "Also matches in SMS" in the brand dialog; `*` stands for any text), appears in the SMS merchant. The longest match wins, ties go to the oldest brand; with no match a new brand is created (no category until the user assigns one). The matcher is a scoped binding that reads the brand list once per request or queue job, and drops it when a brand is saved or deleted or a transaction rolls back.

Supporting a new bank SMS format usually means only adding a template to `config/hisabi.php`. Currency is also set there (`hisabi.currency`).

SMS sync (`tools/mac-sms-sync`, a Swift tool that reads new bank SMS from Messages on a Mac):
- `POST /api/v1/sms/sync` in `routes/api.php`, `auth:sanctum` with a token made for it: `SyncSmsRequest` wants `sms:sync` in the token's own abilities, so an unscoped (`*`) token is refused (`php artisan hisabi:sms-sync-token {name} [--revoke]`). Body `{messages: [{guid, sender, received_at, text}]}`, up to 100; each comes back `created` (with `transaction_id`, null when the message isn't a transaction) or `duplicate`. `SyncSmsCommand` → `SmsService::sync()`, which reads each message whole (`SmsTransactionProcessor::processMessage()`, no line splitting) and stores `external_id` (the Messages GUID), `sender` and `received_at` on the `sms` row.
- Duplicates: `sms.external_id` is unique (checked first; a unique violation from a racing request is caught per message inside a savepoint and reported `duplicate`). `sms.fingerprint` (sha256 of the body with whitespace collapsed, set on every save, not unique) catches the same text pasted and synced in either order, or sent twice by the bank: `SmsService::create()` (paste) returns already-stored messages with `already_added: true` instead of storing them again; a stored message that made no transaction is first read again in place (a template may have been added since).
- A message without its own `{date}` is dated by `received_at` in the phone's local time (the offset the Mac sends, not converted to the app timezone), matching the local dates banks write in their messages; a message with a date keeps it. `sms.received_at` stores that local time too.
- Statement imports must match statement lines to SMS-created transactions (`sms.transaction_id`) instead of inserting them again.

### Brand names
SMS brand strings are ALL CAPS, truncated (~20 chars) and carry branch noise. When cleaning brands up, or creating/naming brands:
- **One brand per merchant, not per branch.** Strip branch/site/store numbers and locations (`EPPCO SITE 1063`, `KFC WARQAA DUBAI`, `1462 LIFE 135 PHY` → `Eppco`, `KFC`, `Life Pharmacy`), legal suffixes (`LLC`, `L.L.C`, `FZC`, `PJSC`, `CO`) and complete truncated words (`SUPERMA` → `Supermarket`).
- **Title Case**, keeping official stylings: McDonald's, KFC, IKEA, ADNOC, AWS, noon, eToro, DigitalOcean, 1Password.
- **Use the consumer-facing brand**, not the operator or payment rail: `GALADARI ICE CREAM` → `Baskin Robbins`, `CRAVIA INC CINNABON` → `Cinnabon`, `CHATGPT SUBSCRIPTION` → `OpenAI`, `SDG*DubaiPay` → `DubaiPay`.
- **Avoid very short or generic names and aliases.** `BrandMatcher` matches when an incoming SMS merchant *contains* a brand's name or alias (longest match wins), so `du` or `Max` would swallow unrelated merchants; use `du Telecom`, `Max Fashion`. The same behaviour is why clean base names (`Eppco`) catch future branch variants. When the SMS text doesn't contain the clean name (`AMAZONUFR` for Amazon Now, `1485 LIFE 138 PHY` for Life Pharmacy), add an alias (`AMAZONUFR`, `LIFE * PHY`) instead of renaming the brand.
- **Leave owner-created brands alone** (Salary, House Rent, Family Support, OLDTLB, trips, loans…) and never merge the per-category `Others` brands.
- **Merging:** keep the brand with the most transactions and use `BrandService::merge($keepId, $otherIds)`. In one database transaction it moves the others' transactions to the kept brand, adds their names and aliases to its aliases (skipping what it already matches, so their SMS keep landing on it), and removes them; it returns what it changed. It refuses to merge the "Others" brands, an alias over 100 characters, or a merge that would leave the kept brand with more than 50 aliases (give it a covering wildcard alias first), and turns a comma in a removed name or alias into a `*` wildcard instead of letting the brand dialog split it into two. Merge rather than delete a duplicate: deleting it would leave its transactions without a brand.
- **When unsure** (guessed truncations, franchise groups, merges across categories), write the proposed changes to a CSV for the owner to review before touching the DB.

### Other
- Settings → Export downloads every transaction as a CSV (`GET /api/v1/transactions/export`, `ExportTransactionsQuery`): oldest first, streamed a chunk at a time, with a UTF-8 BOM for Excel; text that starts like a formula (`=`, `+`, `-`, `@`) gets a leading quote.
- Tests: mostly PHPUnit-style classes extending `Tests\TestCase` with `RefreshDatabase`; Pest is installed and bound to `tests/Feature`.
- `tasks.md` and `IMPLEMENTATION_PROMPT.md` are task backlogs/prompts for agents (e.g. the planned multi-account system), not documentation of the current behavior.

## UI guidelines

- Follow `DESIGN.md`: white or off-white canvas only (never tint page or panel backgrounds), white rounded cards, the system font with `font-rounded` for amounts, color only from categories and status. The logo's green stays in the logo. The app is light only; the kiosk's night mode is the one dark surface.
- Navigation is the floating sidebar on laptops and the bottom dock on phones; don't add a top navbar.
- Easy first, detail on demand: summaries on the page, detail in a side `Sheet` (see `components/Home/DetailSheet.tsx`).
- No empty charts or "AED 0" cards: a section shows up once it has something real to say (see the stages above).
- Motion uses the utilities in `app.css` (`rise` with `--i`, `ring-draw`, `grow-x/y`, `line-draw`, `shimmer`) and one curve (`ease-out-quint`); every animation explains a change and falls back to a fade with reduced motion.
- Status is always written out ("Over by 310", "Ahead of pace"), never shown by color alone.

- Only show information the user will act on or asked for. Don't add derived numbers, summary cards, per-day rates, "x days left" hints, projections or stats just because the data allows them; when unsure, leave it out and suggest it instead. The owner has removed these from the budgets page as clutter.
- Every number or label must make sense at a glance without explanation. If it needs a sentence to understand, it doesn't belong.
- Prefer fewer, clearer elements over dense dashboards.
