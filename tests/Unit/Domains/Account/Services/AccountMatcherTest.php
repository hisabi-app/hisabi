<?php

namespace Tests\Unit\Domains\Account\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountMatcher;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Made-up card and account numbers.
 */
class AccountMatcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_last_run_of_digits_in_the_card_finds_its_account(): void
    {
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['9076']]);

        $this->assertTrue($this->matcher()->forSms(['card' => 'Credit Card XXX9076'])->is($card));
        $this->assertTrue($this->matcher()->forSms(['card' => 'Debit Card ending 1119076'])->is($card));
    }

    public function test_the_account_number_wins_over_the_card_when_they_point_at_different_accounts(): void
    {
        $current = Account::factory()->create(['numbers' => ['4567']]);
        Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['9076']]);

        $this->assertTrue($this->matcher()->forSms(['account' => 'A/C no. 1234567', 'card' => 'Card XX9076'])->is($current));
    }

    public function test_the_card_counts_when_no_account_has_the_account_number(): void
    {
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['9076']]);

        $this->assertTrue($this->matcher()->forSms(['account' => 'A/C 55501', 'card' => 'Card XX9076'])->is($card));
    }

    public function test_the_longest_number_the_digits_end_with_wins(): void
    {
        Account::factory()->create(['numbers' => ['076']]);
        $longer = Account::factory()->create(['numbers' => ['9076']]);

        $this->assertTrue($this->matcher()->forSms(['card' => 'XX9076'])->is($longer));
    }

    public function test_a_number_no_account_has_gives_no_account_and_is_reported(): void
    {
        Account::factory()->create(['numbers' => ['4821']]);
        $this->smsOnAccount(Account::factory()->create(), 'EmiratesNBD');

        $this->assertNull($this->matcher()->forSms(['card' => 'Debit Card ending 1234'], 'EmiratesNBD'));
        $this->assertSame('1234', $this->matcher()->unknownNumber(['card' => 'Debit Card ending 1234']));
        $this->assertNull($this->matcher()->unknownNumber(['card' => 'Debit Card ending 4821']));
    }

    public function test_without_a_number_the_senders_recent_messages_say_which_account(): void
    {
        $current = Account::factory()->create(['numbers' => ['4821']]);
        $this->smsOnAccount($current, 'EmiratesNBD');
        $this->smsOnAccount($current, 'EmiratesNBD');
        // One that made no account match doesn't count against it
        $this->smsOnAccount(null, 'EmiratesNBD');

        $this->assertTrue($this->matcher()->forSms(['brand' => 'Salary'], 'EmiratesNBD')->is($current));
        $this->assertNull($this->matcher()->forSms(['brand' => 'Salary'], 'OtherBank'));
        $this->assertNull($this->matcher()->forSms(['brand' => 'Salary']));
    }

    public function test_a_sender_whose_messages_landed_on_two_accounts_gives_none(): void
    {
        $this->smsOnAccount(Account::factory()->create(), 'EmiratesNBD');
        $this->smsOnAccount(Account::factory()->create(), 'EmiratesNBD');

        $this->assertNull($this->matcher()->forSms(['brand' => 'Salary'], 'EmiratesNBD'));
    }

    public function test_a_message_naming_a_number_no_account_has_rules_out_the_senders_fallback(): void
    {
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['1234']]);
        // Lands on the registered card
        $this->smsOnAccount($card, 'EmiratesNBD', null, ['card' => 'Card XX1234']);
        // An unregistered debit card from the same sender: the sender isn't reliably this one card
        $this->smsOnAccount(null, 'EmiratesNBD', null, ['card' => 'Debit Card ending 4821']);

        $this->assertNull($this->matcher()->forSms(['brand' => 'Salary'], 'EmiratesNBD'));
    }

    public function test_only_the_last_90_days_of_a_sender_count(): void
    {
        $this->travelTo('2026-12-20 10:00:00');
        $this->smsOnAccount(Account::factory()->create(), 'EmiratesNBD', '2026-08-01 10:00:00');
        $recent = Account::factory()->create();
        $this->smsOnAccount($recent, 'EmiratesNBD', '2026-12-01 10:00:00');

        $this->assertTrue($this->matcher()->forSms(['brand' => 'Salary'], 'EmiratesNBD')->is($recent));
    }

    public function test_a_shorter_trailing_run_is_skipped_for_the_real_number_before_it(): void
    {
        // Every DIB template ends {account} in a short channel suffix ("-02"); the real number is the run before it
        $account = Account::factory()->create(['numbers' => ['4567']]);

        $this->assertTrue($this->matcher()->forSms(['account' => 'A/C no. 002-100-4567***-02'])->is($account));
        $this->assertNull($this->matcher()->unknownNumber(['account' => 'A/C no. 002-100-4567***-02']));
    }

    public function test_a_run_masked_right_after_it_is_a_prefix_of_the_stored_number(): void
    {
        // DIB sometimes only reveals the first digits ("456XXXX"): that run is a prefix, not the whole number
        $account = Account::factory()->create(['numbers' => ['4567']]);

        $this->assertTrue($this->matcher()->forSms(['account' => 'A/C No. 002-100-456XXXX-02 as Finance Repayment'])->is($account));
    }

    public function test_an_unmasked_card_or_account_number_still_matches_by_suffix(): void
    {
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['9076']]);
        $this->assertTrue($this->matcher()->forSms(['card' => 'Credit Card XX9076'])->is($card));

        $debit = Account::factory()->create(['numbers' => ['4821']]);
        $this->assertTrue($this->matcher()->forSms(['card' => 'Debit Card ending 4821'])->is($debit));
    }

    public function test_a_run_of_fewer_than_three_digits_with_nothing_longer_before_it_is_still_no_number(): void
    {
        $this->assertNull(AccountMatcher::digitsOf('XXX99XXX'));

        // No number at all (not even a prefix), so the sender's own messages decide, like any other numberless message
        $current = Account::factory()->create();
        $this->smsOnAccount($current, 'DIB');
        $this->assertTrue($this->matcher()->forSms(['account' => 'XXX99XXX'], 'DIB')->is($current));
    }

    public function test_an_account_saved_later_is_matched_from_the_next_sms_on(): void
    {
        $matcher = $this->matcher();
        $this->assertNull($matcher->forSms(['card' => 'XX9076']));

        $card = Account::factory()->create(['numbers' => ['9076']]);

        $this->assertTrue($matcher->forSms(['card' => 'XX9076'])->is($card));
    }

    private function matcher(): AccountMatcher
    {
        return app(AccountMatcher::class);
    }

    /**
     * @param  array<string, mixed>  $data  the parsed template values (account/card/...) this message carried, if any
     */
    private function smsOnAccount(?Account $account, string $sender, ?string $receivedAt = null, array $data = []): void
    {
        $transaction = Transaction::factory()->create(['account_id' => $account?->id]);

        Sms::create([
            'body' => 'Purchase of AED ' . $transaction->id . ' at SAMPLE',
            'meta' => $data === [] ? null : ['data' => $data],
            'transaction_id' => $transaction->id,
            'sender' => $sender,
            'received_at' => $receivedAt ?? now()->subDays(3),
        ]);
    }
}
