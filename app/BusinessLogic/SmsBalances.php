<?php

namespace App\BusinessLogic;

/**
 * The balance phrases in config/hisabi.php (sms_balances), read from a whole message apart from the templates:
 *
 *     'Avl Balance is AED {balance}'       what the account holds (or owes) after the message
 *     'Available Limit: AED {available}'   a card's available limit
 *
 * A phrase is a raw regex fragment like a template, with one placeholder. A space in it matches any run of spaces
 * or line breaks (banks double them, and some messages span lines), letters match either case, and the amount reads
 * like {amount}: thousands separators and decimals, with a currency code before it or not. The first phrase that
 * matches wins; one that isn't valid regex is skipped, so it never stops a message being read.
 */
class SmsBalances
{
    public const BALANCE = 'balance';
    public const AVAILABLE = 'available';

    // An optional currency code (capitals, whatever the phrase's case), then the amount: "AED 3,210.40", "AED8400.00", "23,870.00"
    private const AMOUNT = '\s*(?:(?-i:[A-Z]{3})\s*)?(-?\d[\d,]*(?:\.\d+)?)';

    /**
     * What a message says its account holds: the kind (balance or available) and the amount, or null when no phrase matches.
     *
     * @return ?array{kind: string, amount: float}
     */
    public static function read(string $body): ?array
    {
        foreach (self::phrases() as [$kind, $pattern]) {
            if (@preg_match($pattern, $body, $match) === 1) {
                return ['kind' => $kind, 'amount' => (float) str_replace(',', '', $match[1])];
            }
        }

        return null;
    }

    /**
     * Every phrase in the config's order, as [kind, pattern].
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private static function phrases(): array
    {
        $phrases = [];

        foreach (config('hisabi.sms_balances', []) as $phrase) {
            if (! is_string($phrase) || ! preg_match('/\{(' . self::BALANCE . '|' . self::AVAILABLE . ')\}/', $phrase, $placeholder)) {
                continue;
            }

            [$before, $after] = explode($placeholder[0], $phrase, 2);

            // The amount takes the spaces before it itself, so "AED{available}" and "AED {available}" read the same
            $phrases[] = [$placeholder[1], '/' . self::spaces(rtrim($before)) . self::AMOUNT . self::spaces($after) . '/i'];
        }

        return $phrases;
    }

    private static function spaces(string $text): string
    {
        return preg_replace('/\s+/', '\s+', $text) ?? $text;
    }
}
