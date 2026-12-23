<?php

namespace App\Domains\AI\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountService;
use App\Domains\AI\Agents\FinanceAssistant;
use App\Domains\AI\AnswerCards;
use App\Domains\AI\Tools\Balance;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Goal\Models\Goal;
use App\Domains\Goal\Services\GoalService;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Services\Ledger;
use App\Http\Resources\BudgetResource;
use App\Http\Resources\GoalResource;
use App\Domains\Category\Models\Category;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Ai\Audio;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Transcription;

/**
 * "Ask Claude" on the kiosk: a spoken question becomes text, Claude answers from the lookups,
 * and the answer's sentence can be read out. Follow-ups are remembered for a few minutes only.
 */
class AssistantService
{
    // How long "Ask again" still continues the conversation
    private const FOLLOW_UP_MINUTES = 3;
    private const FOLLOW_UP_TURNS = 3;
    // How long the answer's sentence waits to be read out
    private const SPEECH_MINUTES = 10;
    private const MAX_SPOKEN_CHARACTERS = 300;

    // The category icons an account's bar takes on the kiosk, by kind
    private const ACCOUNT_ICONS = [
        Account::CURRENT => 'bank',
        Account::SAVINGS => 'coins',
        Account::CASH => 'wallet',
        Account::CREDIT_CARD => 'credit-card',
        Account::INVESTMENT => 'trend-up',
        Account::PROPERTY => 'house',
        // Not a category icon: Utils/categoryIcons.tsx maps it for the kiosk only, the app's own kind icon
        Account::OTHER => 'hand-coins',
        Account::LOAN => 'currency-dollar',
    ];

    public function __construct(
        private readonly LookupService $lookup,
        private readonly HomeService $homeService,
        private readonly Ledger $ledger,
        private readonly GoalService $goalService,
        private readonly AccountService $accountService
    ) {}

    /**
     * Whether Claude can answer at all (an Anthropic key is set).
     */
    public function enabled(): bool
    {
        return filled(config('ai.providers.anthropic.key'));
    }

    /**
     * Whether questions can be spoken and answers read out (an OpenAI key is set).
     */
    public function hasVoice(): bool
    {
        return filled(config('ai.providers.openai.key'));
    }

    /**
     * The words of a recorded question. The audio itself is never stored.
     */
    public function transcribe(UploadedFile $audio): string
    {
        // Browsers send "audio/webm;codecs=opus"; the provider wants the bare type to name the file
        $mimeType = Str::of($audio->getClientMimeType())->before(';')->trim()->replace('video/', 'audio/')->toString();

        $transcript = Transcription::fromBase64(base64_encode($audio->getContent()), $mimeType)
            // The names it should expect, so merchants and categories come out spelled the way they're stored
            ->withProviderOptions(['prompt' => $this->vocabulary()])
            ->timeout(20)
            ->generate();

        return trim((string) $transcript);
    }

    /**
     * Claude's answer: a short title, the sentence to say, and the cards to show (built from the data).
     *
     * @return array{question: string, title: string, say: string, cards: array<int, array>, conversation_id: string, speech_id: ?string}
     */
    public function ask(string $question, ?string $conversationId = null): array
    {
        $turns = $conversationId ? Cache::get($this->conversationKey($conversationId), []) : [];
        $conversationId = $turns ? $conversationId : (string) Str::uuid();

        $cards = new AnswerCards;
        $glance = $this->prepareGlance($cards);
        $cards->prepared();

        $agent = (new FinanceAssistant($this->lookup, $cards, $glance))->withMessages(
            collect($turns)->flatMap(fn (array $turn) => [
                new UserMessage($turn['question']),
                new AssistantMessage(json_encode(['title' => $turn['title'], 'say' => $turn['say'], 'cards' => []])),
            ])->all()
        );

        $answer = $agent->prompt($question)->toArray();
        $title = trim((string) ($answer['title'] ?? ''));
        $say = trim((string) ($answer['say'] ?? ''));

        // Out of steps without an answer: show what was looked up last, and say nothing
        if ($title === '' || $say === '') {
            $lastLookedUp = $cards->lastLookedUp();

            return [
                'question' => $question,
                'title' => 'Not sure',
                'say' => 'I couldn’t work that out. Try asking another way.',
                'cards' => [$lastLookedUp ?? ['type' => AnswerCards::SENTENCE, 'text' => 'I couldn’t work that out. Try asking another way.']],
                'conversation_id' => $conversationId,
                'speech_id' => null,
            ];
        }

        $shown = $cards->pick((array) ($answer['cards'] ?? []));

        Cache::put(
            $this->conversationKey($conversationId),
            array_slice([...$turns, compact('question', 'title', 'say')], -self::FOLLOW_UP_TURNS),
            now()->addMinutes(self::FOLLOW_UP_MINUTES)
        );

        $speechId = (string) Str::uuid();
        Cache::put($this->speechKey($speechId), Str::limit($say, self::MAX_SPOKEN_CHARACTERS), now()->addMinutes(self::SPEECH_MINUTES));

        return [
            'question' => $question,
            'title' => $title,
            'say' => $say,
            'cards' => $shown ?: [['type' => AnswerCards::SENTENCE, 'text' => $say]],
            'conversation_id' => $conversationId,
            'speech_id' => $speechId,
        ];
    }

    /**
     * The answer's sentence read out, as mp3, or null once it's gone.
     */
    public function speech(string $speechId): ?string
    {
        $say = Cache::get($this->speechKey($speechId));

        if (! is_string($say)) {
            return null;
        }

        $style = config('hisabi.assistant.voice_style');

        return (string) Audio::of($say)
            ->voice(config('hisabi.assistant.voice'))
            ->when(filled($style), fn ($audio) => $audio->instructions($style))
            ->timeout(20)
            ->generate();
    }

    /**
     * Up to four questions worth one tap, from this month's numbers.
     *
     * @return array<int, string>
     */
    public function suggestions(): array
    {
        $now = now();
        // The day-to-day category people keep coming back to, rather than rent
        $topCategory = $this->lookup->breakdown($now->copy()->startOfMonth(), $now, 'category', 'expenses', null, 50)->sortByDesc('count')->first();
        [$lastMonthStart] = $this->homeService->sameTimeLastMonth($now);
        $lastMonthSpent = $this->ledger->spending([$lastMonthStart, $lastMonthStart->copy()->endOfMonth()]);

        return array_slice(array_values(array_filter([
            Budget::query()->exists() ? 'How are the budgets?' : null,
            // Not when every goal has ended, which would offer a question with nothing current to answer
            Goal::query()->whereDate('due_on', '>=', Carbon::today())->exists() ? 'How are my goals?' : null,
            $topCategory ? "{$topCategory['name']} so far" : null,
            $topCategory ? 'Biggest spends this week' : null,
            $lastMonthSpent > 0 ? 'What’s different from ' . $lastMonthStart->format('F') . '?' : null,
        ])), 0, 4);
    }

    /**
     * Stage this month's cards (spending, categories, budgets: what the wall already shows), the savings and
     * investment balances, the accounts' balances and the goals before Claude starts, and describe them for its
     * instructions, so most questions need no lookup at all.
     *
     * @return array<int, string>
     */
    private function prepareGlance(AnswerCards $cards): array
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth();
        $lines = [];

        $month = $this->lookup->total($monthStart, $now, 'expenses');

        if ($month['total'] > 0) {
            $id = $cards->add(AnswerCards::AMOUNT, [
                'label' => 'Spent so far',
                'total' => $month['total'],
                'comparison' => $month['comparison'],
                'daily' => $month['daily'],
                'previous_daily' => $month['previous_daily'],
            ]);
            $comparison = $month['comparison'] ? " ({$this->lookup->describe($month['comparison'])})" : '';
            $lines[] = "{$id}: spent so far this month {$this->number($month['total'])}{$comparison}";
        }

        $categories = $this->lookup->breakdown($monthStart, $now, 'category', 'expenses', null, 50);

        if ($categories->isNotEmpty()) {
            $id = $cards->add(AnswerCards::BARS, [
                'label' => 'By category',
                'rows' => $categories->take(8)->map(fn (array $row) => collect($row)->except('count')->all())->values()->all(),
            ]);
            $lines[] = "{$id}: spending by category this month: "
                . $categories->map(fn (array $row) => "{$row['name']} {$this->number($row['total'])}")->implode(', ');
        }

        $budgets = $this->lookup->budgets();

        if ($budgets->isNotEmpty()) {
            $id = $cards->add(AnswerCards::BUDGETS, ['budgets' => BudgetResource::collection($budgets)->resolve()]);
            $lines[] = "{$id}: budgets: " . $budgets->map(fn (Budget $budget) => sprintf(
                '%s %s of %s, %s left (%s)',
                $budget->name,
                $this->number($budget->total_transactions_amount),
                $this->number($budget->amount),
                $this->number($budget->remaining_to_spend),
                str_replace('_', ' ', $budget->status())
            ))->implode('; ');
        }

        // What's put aside, which people ask about as often as what's spent
        foreach (['savings', 'investment'] as $kind) {
            $balance = Balance::stage($this->lookup, $cards, $kind);

            if ($balance['card'] !== null) {
                $change = $balance['change_this_month'] ? " ({$balance['change_this_month']})" : '';
                $lines[] = "{$balance['card']}: " . Str::lower(Balance::LABELS[$kind]) . " balance now {$this->number($balance['balance'])}{$change}";
            }
        }

        // The open accounts once one counts toward net worth: names and what each holds or owes, never their numbers.
        // The card draws them in the main currency at today's rate (one with no rate at all left off it); the line
        // says an account in another currency in that one too
        if ($this->ledger->hasAccounts()) {
            $accounts = collect($this->accountService->navigation());
            $id = $cards->add(AnswerCards::BARS, [
                'label' => 'Accounts',
                // Biggest first, as the card draws its bars against the first
                'rows' => $accounts->filter(fn (array $account) => $account['balance_main'] !== null)->map(fn (array $account) => [
                    'name' => $account['is_debt'] ? "{$account['name']} (owed)" : $account['name'],
                    'total' => round($account['balance_main'], 2),
                    'color' => 'gray',
                    'icon' => self::ACCOUNT_ICONS[$account['kind']] ?? 'wallet',
                ])->sortByDesc('total')->values()->all(),
            ]);
            $main = ExchangeRates::main();
            $lines[] = "{$id}: accounts now (what each holds, or what's owed on a card or loan): " . $accounts
                ->map(fn (array $account) => "{$account['name']} " . match (true) {
                    strtoupper((string) $account['currency']) === $main => $this->number($account['shown']),
                    $account['balance_main'] === null => "{$this->number($account['shown'])} {$account['currency']} (no rate yet)",
                    default => "{$this->number($account['shown'])} {$account['currency']} ({$this->number($account['balance_main'])} in {$main})",
                } . ($account['is_debt'] ? ' owed' : ''))
                ->implode(', ');
        }

        // Last, so the cards before keep their ids; names and amounts only, like every other card.
        // Claude can still answer about past goals, but running ones lead so they fill the six rings first
        $goals = $this->goalService->getAll()
            ->sortBy(fn (Goal $goal) => $goal->due_on->lt(Carbon::today()) ? 1 : 0)
            ->values();

        if ($goals->isNotEmpty()) {
            $id = $cards->add(AnswerCards::GOALS, ['goals' => GoalResource::collection($goals)->resolve()]);
            $lines[] = "{$id}: goals (what their categories hold now, all time, or their accounts now, against the amount to reach by the day): "
                . $goals->map(fn (Goal $goal) => sprintf(
                    '%s %s of %s by %s, %s',
                    $goal->name,
                    $this->number($goal->progress()),
                    $this->number($goal->amount),
                    $goal->due_on->format('j M Y'),
                    $this->goalStatus($goal)
                ))->implode('; ');
        }

        return $lines;
    }

    /**
     * Category names and the most used brands, as a hint for transcription.
     */
    private function vocabulary(): string
    {
        $names = Category::query()->pluck('name')
            ->merge(Brand::query()->withCount('transactions')->orderByDesc('transactions_count')->limit(60)->pluck('name'));

        return Str::limit('Household money: ' . $names->unique()->implode(', '), 800, '');
    }

    // "on track", "behind by 900", "reached", "ended 1,800 short": the words the Budgets page uses
    private function goalStatus(Goal $goal): string
    {
        return match ($goal->status()) {
            Goal::BEHIND => 'behind by ' . $this->number($goal->behindBy()),
            Goal::ENDED => 'ended ' . $this->number($goal->shortBy()) . ' short',
            Goal::REACHED => 'reached',
            default => 'on track',
        };
    }

    private function number(mixed $value): string
    {
        return number_format((float) $value);
    }

    private function conversationKey(string $id): string
    {
        return "kiosk-ask:conversation:{$id}";
    }

    private function speechKey(string $id): string
    {
        return "kiosk-ask:speech:{$id}";
    }
}
