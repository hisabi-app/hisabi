<?php

namespace App\Http\Controllers;

use App\Domains\Account\Models\Account;
use Inertia\Inertia;

class AccountController extends Controller
{
    public function index()
    {
        return Inertia::render('Account/Index');
    }

    public function show(int $account)
    {
        abort_unless(Account::query()->whereKey($account)->exists(), 404);

        return Inertia::render('Account/Show', [
            'accountId' => $account,
        ]);
    }
}
