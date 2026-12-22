<?php

namespace Tests\Unit\Models\Sms;

use App\BusinessLogic\SmsTemplateDetector;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class SmsTemplateDetectorTest extends TestCase
{
    public function test_it_returns_null_if_no_template_match()
    {
        $sut = new SmsTemplateDetector;

        $this->assertNull(
            $sut->detect("some unknown sms format")
        );
    }

    public function test_it_matches_multi_line_templates_before_single_line_ones()
    {
        $multiLineTemplate = "Card Purchase\nAt: {brand}, {ignore}\nAmount: AED {amount}\nDate: {date}, {time}\nAvailable";

        Config::set('hisabi.sms_templates', [
            'Amount: AED {amount}',
            $multiLineTemplate,
        ]);

        $smsTemplate = (new SmsTemplateDetector)->detect("Card Purchase\nAt: Example Store, Dubai\nAmount: AED 11.35\nDate: 01/02/2026, 09:30\nAvailable Limit: AED 88.65");

        $this->assertEquals($multiLineTemplate, $smsTemplate->body());
        $this->assertEquals('Example Store', $smsTemplate->data()['brand']);
        $this->assertEquals('11.35', $smsTemplate->data()['amount']);
        $this->assertEquals('01-02-2026', $smsTemplate->data()['datetime']);
    }

    public function test_a_template_with_a_fixed_merchant_reads_it_as_its_brand()
    {
        Config::set('hisabi.sms_templates', [
            ['Cash Withdrawal of AED {amount} with {card} at ', 'merchant' => 'Cash Withdrawal'],
            ['Refund of AED {amount} from {brand} to {card}.', 'merchant' => 'Some Refund'],
        ]);

        $sut = new SmsTemplateDetector;

        $withdrawal = $sut->detect('Cash Withdrawal of AED 200.00 with Debit Card ending 4821 at EXAMPLE BANK ATM, DUBAI.');
        $this->assertEquals('Cash Withdrawal', $withdrawal->data()['brand']);
        $this->assertEquals('Debit Card ending 4821', $withdrawal->data()['card']);
        $this->assertFalse($withdrawal->refund());

        // A template that names its merchant keeps the one it read
        $this->assertEquals('Example Store', $sut->detect('Refund of AED 10.00 from Example Store to Card 4821.')->data()['brand']);
    }

    public function test_only_a_template_marked_as_a_refund_is_one()
    {
        Config::set('hisabi.sms_templates', [
            ['Refund of AED {amount} from {brand} to {card}.', 'direction' => 'in', 'refund' => true],
            ['Credit of AED {amount} from {brand} to {card}.', 'direction' => 'in'],
            // A leg has no brand to be refunded at
            ['Transfer of AED {amount} to {card}.', 'transfer' => 'in', 'refund' => true],
        ]);

        $sut = new SmsTemplateDetector;

        $refund = $sut->detect('Refund of AED 10.00 from Example Store to Card 4821.');
        $this->assertTrue($refund->refund());
        $this->assertSame('in', $refund->direction());

        $this->assertFalse($sut->detect('Credit of AED 10.00 from Example Store to Card 4821.')->refund());
        $this->assertFalse($sut->detect('Transfer of AED 10.00 to Card 4821.')->refund());
    }

    public function test_it_returns_correct_matched_template_with_extracted_data()
    {
        $templates = [
            'Purchase of AED {amount} with {card} at {brand},' => [
                'message' => 'Purchase of AED 500 with Visa at ElectronicsStore,',
                'expectedData' => [
                    'amount' => '500',
                    'brand' => 'ElectronicsStore'
                ]
            ],
            'Payment of AED {amount} to {brand} with {card}.' => [
                'message' => 'Payment of AED 200 to InternetProvider with MasterCard.',
                'expectedData' => [
                    'amount' => '200',
                    'brand' => 'InternetProvider',
                ]
            ],
            'AED {amount} has been debited from {account} using {card} at {brand} on {date} {time}.' => [
                'message' => 'AED 100 has been debited from SavingsAccount using DebitCard at Supermarket on 25-12-2023 14:00.',
                'expectedData' => [
                    'amount' => '100',
                    'brand' => 'Supermarket',
                    'datetime' => '25-12-2023'
                ]
            ],
        ];

        Config::set('hisabi.sms_templates', array_keys($templates));

        $sut = new SmsTemplateDetector;

        foreach ($templates as $template => $data) {
            $smsTemplate = $sut->detect($data['message']);

            $this->assertEquals($template, $smsTemplate->body());
            foreach ($data['expectedData'] as $key => $value) {
                $this->assertEquals($value, $smsTemplate->data()[$key]);
            }
        }
    }
}
