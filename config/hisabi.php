<?php

return [
    // The main currency: every total, budget and chart is in it. An account can be in another (its balance and its
    // transactions stay in that one), converted at the day's rate (App\Domains\Currency\Services\ExchangeRates).
    'currency' => 'AED',
    'exchange_rates' => [
        // Free and keyless; asked in one series call per US dollar for every day a response finds missing, after it,
        // never while a page waits
        'url' => env('HISABI_EXCHANGE_RATES_URL', 'https://api.frankfurter.dev/v1'),
        // What Frankfurter has (the European Central Bank's list). A currency pegged to the dollar (ExchangeRates::PEGS)
        // needs no rate against a main currency that's pegged too; any other needs one typed in Settings.
        'fetched' => [
            'AUD', 'BGN', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'IDR', 'ILS', 'INR', 'ISK',
            'JPY', 'KRW', 'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'RON', 'SEK', 'SGD', 'THB', 'TRY', 'USD', 'ZAR',
        ],
        // Offered for an account too, with a rate typed in Settings
        'typed' => ['KWD', 'EGP', 'PKR', 'LKR', 'MAD'],
    ],
    // "Ask Claude" on the kiosk. The API keys live in config/ai.php (ANTHROPIC_API_KEY, OPENAI_API_KEY).
    'assistant' => [
        'model' => env('HISABI_ASSISTANT_MODEL', 'claude-opus-5'),
        // How much Claude thinks before answering; low keeps the wall quick. Empty for models without effort.
        'effort' => env('HISABI_ASSISTANT_EFFORT', 'low'),
        // OpenAI's voices: alloy, ash, ballad, coral, echo, fable, nova, onyx, sage, shimmer, verse, marin, cedar
        // (marin and cedar sound best). Hear them at https://www.openai.fm
        'voice' => env('HISABI_ASSISTANT_VOICE', 'marin'),
        // How it speaks: tone, pace, accent ("with a Levantine Arabic accent")
        'voice_style' => env('HISABI_ASSISTANT_VOICE_STYLE', 'Warm and clear, speaking up a little, like someone at home reading a number out across the kitchen.'),
    ],
    // The first template that matches wins. A template without {brand} recognises a message
    // without creating a transaction. Templates can span several lines ("\n") for banks that
    // send multi-line messages; the lines of a pasted message are then read together.
    // A plain string is money out of the account; money in is written as an array:
    // ['... credited to your {account} ...', 'direction' => 'in'] (see App\BusinessLogic\SmsTemplates).
    // Money moving between your own accounts is ['...', 'transfer' => 'out'] (or 'in'): a transfer leg, which needs
    // no {brand}; {to} (or {from}) names the other account's number, whose side is then linked or made too.
    // 'merchant' => 'Cash Withdrawal' is the merchant of a template without {brand}, matched to a brand like any
    // other; 'refund' => true (with 'direction' => 'in') is money a merchant gave back, which lowers its spending.
    'sms_templates' => [
        'Purchase of AED {amount} with {card} at {brand},',
        'Payment of AED {amount} to {brand} with {card}.',
        ['{brand} of AED {amount} has been credited into ', 'direction' => 'in'],
        'AED {amount} has been debited from {account} using {card} at {brand} on {date} {time}.',
        // FAB account credits (profit, transfers in) don't say where the money came from: a transfer leg waiting
        // for its other side (linked when one fits), which also keeps them from reaching the next template as a
        // brand called "An amount". The account number when the message gives one, else just the money
        ['An amount of AED {amount} has been credited to your FAB account {account} on', 'transfer' => 'in'],
        ['An amount of AED {amount} has been credited to your FAB account', 'transfer' => 'in'],
        ['{brand} of AED {amount} has been credited to your {account} on {date} {time}.', 'direction' => 'in'],
        ['Your {brand} of AED {amount} has been credited to your {account} on {date} {time}.', 'direction' => 'in'],
        'Outward {brand} of AED {amount} is debited from your {account}. Your {card} as of {date} {time}.',
        'An ATM cash {brand} of AED{amount} has been debited from your {account} on {date} {time}.',
        // Paying a credit card from the app: a transfer into the card {to} names
        ['CREDIT CARD PAYMENT for {to} via MOBAPP of AED {amount} was debited from {date} {time}.', 'transfer' => 'out'],
        // Any other MOBAPP payment (a bill, a biller, a utility) is still spending at its brand, not a transfer
        '{brand} PAYMENT for {card} via MOBAPP of AED {amount} was debited from {date} {time}.',
        'Your Cr.Card {card} was used for AED{amount} on {date} {time} at {brand},{ignore}. {ignore}',
        // Emirates NBD
        'Funds Transfer of AED {amount} has been made using your {card} at {brand}. Your current balance',
        // Money into an NBD account doesn't say where it came from: a transfer leg, linked when its other side fits,
        // else waiting in Needs you ("Where did it come from?") to be settled to an account, untracked or a brand
        ['AED {amount} has been credited to your account {account} towards instant transfer', 'transfer' => 'in'],
        ['AED {amount} has been credited to account {account}. Current balance is', 'transfer' => 'in'],
        ['AED {amount} has been transferred to your account {account}. The available balance', 'transfer' => 'in'],
        // A telegraphic transfer out (often paying a card)
        ['AED {amount} has been deducted from your account {account} for issuance of Telegraphic Transfer', 'transfer' => 'out'],
        // A direct debit: its mandate reference ("DDR-...") is the merchant, which an alias on the loan's brand catches
        'AED {amount} has been debited from your account no{ignore} {account} {brand}. The available balance',
        // A cash withdrawal names the ATM, not what the cash was for: always the merchant "Cash Withdrawal", which an
        // alias puts on your cash brand. Never "{brand} of AED", which would read NBD's purchases ("Purchase of AED")
        ['Cash Withdrawal of AED {amount} with {card} at ', 'merchant' => 'Cash Withdrawal'],
        // ADCB credit cards (AED only: foreign-currency messages don't give the amount in AED)
        'Credit Card {card} was used for AED{amount} on {date} {time} at {brand},',
        'Credit Card {card} used for AED{amount} {ignore} foreign txn fee{ignore} on {date} {time} at {brand},',
        // Emirates Islamic credit cards
        "Credit Card Purchase\nCard Ending: {card}\nAt: {brand}, {ignore}\nAmount: AED {amount}\nDate: {date}, {time}\nAvailable Limit",
        // A merchant's refund to the card: it lowers what was spent at that brand
        ['Amount of AED {amount} from {brand} has been credited to your {card}. Available Limit', 'direction' => 'in', 'refund' => true],
        // Dubai Islamic Bank
        'Online Purchase of AED {amount} from {account} on {date} {time} from {brand},',
        ['{brand} amount of AED {amount} credited to your {account} on {date}. Available balance', 'direction' => 'in'],
        // Moving money between your own accounts isn't spending: a transfer leg, linked when its other side fits
        ['AED {amount} has been drawn from {account} as OWN ACCOUNT', 'transfer' => 'out'],
        'AED {amount} has been drawn from {account} as {brand}. Available balance',
        // Money in from another bank ("INWARD UAE FUNDS TRANSFER IPI"): a transfer leg, like NBD's credits
        ['AED {amount} has been credited to your {account} as INWARD', 'transfer' => 'in'],
    ],
    // What banks say an account holds after a message, read from the whole message once a template has made its
    // transaction (the templates above stay as they are), as a balance check on that transaction's account:
    // {balance} is what the account holds (or owes), {available} a card's available limit (what's owed is then the
    // card's limit less it, so the card needs its limit). Raw regex fragments like the templates (keep / ( ) + * ?
    // out); a space matches any run of spaces or line breaks, letters match either case, and the amount reads like
    // {amount}: thousands separators, with a currency before it or not. The first that matches wins.
    'sms_balances' => [
        // Emirates NBD debit cards and transfers
        'Avl Balance is AED {balance}',
        'Avl Bal is AED {balance}',
        // ("Your current balance is", and the credits' "Current balance is")
        'Current balance is AED {balance}',
        // Emirates NBD credit cards
        'Avl Cr. Limit is AED {available}',
        // ADCB credit cards
        'Avl. Cr.limit is AED{available}',
        'Avl. Cr.limit AED{available}',
        'Available limit is AED {available}',
        'Available limit AED{available}',
        // Emirates Islamic credit cards (the last line of the purchase; a refund's "Available Limit is" reads above)
        'Available Limit: AED {available}',
        // Dubai Islamic Bank ("Available balance is  23,870.00", with or without AED) and others
        'Available balance is {balance}',
        // FAB
        'Your balance is AED {balance}',
        'Balance AED {balance}',
    ],
];
