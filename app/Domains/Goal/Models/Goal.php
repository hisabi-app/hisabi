<?php

namespace App\Domains\Goal\Models;

use App\Domains\Account\Models\Account;
use App\Domains\Category\Models\Category;
use Carbon\Carbon;
use Database\Factories\GoalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use LogicException;

/**
 * A total to reach in some categories by a day: "50,000 in Savings by 31 Mar", "20,000 paid toward the car loan by June".
 * What the categories held before the goal started counts too, so progress is their all-time total, and the pace runs
 * from what they held on the first day to the goal's amount on its last.
 *
 * Or in some accounts instead (never both): "50,000 in Rainy day by 31 Mar". Progress is then what they hold now, in
 * the main currency (a debt counts as its negative, so paying it down is progress), and the pace runs from what they
 * held at the end of the first day.
 */
class Goal extends Model
{
    use HasFactory;

    const REACHED = 'reached';
    const ON_TRACK = 'on_track';
    const BEHIND = 'behind';
    const ENDED = 'ended';

    // Behind the pace by less than this share of what the goal has to add still counts as on track,
    // as a budget a few points ahead of the month is (Budget::PACE_TOLERANCE)
    const PACE_TOLERANCE = 0.03;

    protected $fillable = ['name', 'amount', 'starts_on', 'due_on'];

    protected $casts = [
        // A decimal column comes back from MySQL as a string; JSON and arithmetic want a number
        'amount' => 'float',
        'starts_on' => 'date',
        'due_on' => 'date',
    ];

    // Set by GoalService, which adds up every goal's categories (or accounts) at once
    private ?float $progress = null;
    private ?float $startBalance = null;

    protected static function newFactory(): GoalFactory
    {
        return GoalFactory::new();
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'goal_category')->withTimestamps();
    }

    public function accounts(): BelongsToMany
    {
        return $this->belongsToMany(Account::class, 'goal_account')->withTimestamps();
    }

    // Whether it tracks accounts rather than categories (load accounts first)
    public function tracksAccounts(): bool
    {
        return $this->accounts->isNotEmpty();
    }

    public function setProgress(float $progress, float $startBalance): void
    {
        $this->progress = $progress;
        $this->startBalance = $startBalance;
    }

    /**
     * What the goal's categories hold now, all time (or its accounts now, in the main currency).
     */
    public function progress(): float
    {
        return $this->progress ?? throw new LogicException('Load goals through GoalService, which works out their progress.');
    }

    /**
     * What they held before the goal's first day (accounts: at the end of it).
     */
    public function startBalance(): float
    {
        return $this->startBalance ?? throw new LogicException('Load goals through GoalService, which works out their progress.');
    }

    /**
     * Where a steady pace would have the goal by the end of yesterday, so it starts its first day on track.
     */
    public function expected(?Carbon $today = null): float
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $days = (int) round($this->starts_on->diffInDays($this->due_on)) + 1;
        $passed = min($days, max(0, (int) floor($this->starts_on->diffInDays($today))));

        return $this->startBalance() + ($this->amount - $this->startBalance()) * $passed / $days;
    }

    /**
     * reached, ended (its last day passed short of the amount), behind (the pace) or on_track.
     */
    public function status(?Carbon $today = null): string
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();

        // Rounded like the amounts on screen (whole units), so a goal that shows its amount saved is reached
        if (round($this->progress()) >= round($this->amount)) {
            return self::REACHED;
        }

        if ($today->gt($this->due_on)) {
            return self::ENDED;
        }

        $tolerance = max(0, $this->amount - $this->startBalance()) * self::PACE_TOLERANCE;
        $gap = $this->expected($today) - $this->progress();

        // Rounded like the amounts on screen too, so a goal that shows no gap isn't called behind
        return $gap > $tolerance && round($gap) >= 1 ? self::BEHIND : self::ON_TRACK;
    }

    /**
     * How far behind the pace a goal that's behind is ("Behind by 900"), 0 otherwise.
     */
    public function behindBy(?Carbon $today = null): float
    {
        return $this->status($today) === self::BEHIND ? round($this->expected($today) - $this->progress(), 2) : 0.0;
    }

    /**
     * How far short of its amount a goal that ended is ("Ended 1,800 short"), 0 otherwise.
     */
    public function shortBy(?Carbon $today = null): float
    {
        return $this->status($today) === self::ENDED ? round($this->amount - $this->progress(), 2) : 0.0;
    }
}
