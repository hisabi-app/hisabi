<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class GlassesTokenCommand extends Command
{
    protected $signature = 'hisabi:glasses-token
        {name=glasses : A name for the glasses that will read the month}
        {--revoke : Remove the glasses\' token instead of creating one}';

    protected $description = 'Create a read-only token Even G2 glasses can use for /api/v1/glasses';

    public function handle(): int
    {
        $user = User::query()->orderBy('id')->first();

        if (! $user) {
            $this->error('There is no user yet. Run php artisan hisabi:install first.');

            return self::FAILURE;
        }

        $name = $this->argument('name');

        // One token per pair of glasses: a new one replaces the old
        $removed = $user->tokens()->where('name', $name)->delete();

        if ($this->option('revoke')) {
            $this->line($removed ? 'The token for "' . $name . '" no longer works.' : 'There was no token for "' . $name . '".');

            return self::SUCCESS;
        }

        $token = $user->createToken($name, ['glasses:read'])->plainTextToken;

        $this->line('Token for "' . $name . '" (shown once, keep it somewhere safe):');
        $this->newLine();
        $this->line($token);
        $this->newLine();

        if ($removed) {
            $this->line('The earlier token for "' . $name . '" no longer works.');
        }

        $this->line('In the Even Realities app: open Hisabi\'s settings and paste it there');

        return self::SUCCESS;
    }
}
