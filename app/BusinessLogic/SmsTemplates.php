<?php

namespace App\BusinessLogic;

use Illuminate\Support\Collection;

/**
 * The SMS templates in config/hisabi.php, each read the same way. A template is a plain string (money out,
 * as always), or an array with the string first and its options:
 *
 *     ['{brand} of AED {amount} has been credited to your {account} on {date} {time}.', 'direction' => 'in']
 *
 * - direction: 'in' or 'out' (the default), which way the money moved on the account.
 * - transfer: 'in' or 'out', a move between two of the owner's accounts: the message makes a transfer leg (no
 *   brand, so it needs no {brand}) going that way, which also sets its direction. {to} (money out) or {from}
 *   (money in) names the other account's number, so its side is linked or made too (TransferService::legFromSms).
 */
class SmsTemplates
{
    public const IN = 'in';
    public const OUT = 'out';

    /**
     * Every template in the config's order.
     *
     * @return Collection<int, array{body: string, direction: string, transfer: ?string}>
     */
    public static function all(): Collection
    {
        return collect(config('hisabi.sms_templates', []))
            ->map(fn ($template) => self::normalise($template))
            ->filter(fn (array $template) => $template['body'] !== '')
            ->values();
    }

    /**
     * @return array{body: string, direction: string, transfer: ?string}
     */
    public static function normalise(string|array $template): array
    {
        if (is_string($template)) {
            return ['body' => $template, 'direction' => self::OUT, 'transfer' => null];
        }

        $transfer = $template['transfer'] ?? null;
        $transfer = in_array($transfer, [self::IN, self::OUT], true) ? $transfer : null;
        // A transfer's own way is its direction
        $direction = $transfer ?? $template['direction'] ?? self::OUT;

        return [
            'body' => (string) ($template[0] ?? $template['body'] ?? ''),
            'direction' => in_array($direction, [self::IN, self::OUT], true) ? $direction : self::OUT,
            'transfer' => $transfer,
        ];
    }

    /**
     * How many lines a template's body spans.
     */
    public static function lines(string $body): int
    {
        return substr_count($body, "\n") + 1;
    }

    /**
     * The direction of the template whose body (with its placeholders, as stored in an Sms's meta at parse time)
     * is exactly $body; null when no configured template reads that way any more (it was edited or removed since).
     */
    public static function directionOf(string $body): ?string
    {
        return self::all()->first(fn (array $template) => $template['body'] === $body)['direction'] ?? null;
    }
}
