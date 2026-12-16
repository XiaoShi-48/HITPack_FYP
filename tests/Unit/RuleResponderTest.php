<?php

namespace Tests\Unit;

use App\Services\Chat\RuleResponder;
use PHPUnit\Framework\TestCase;

class RuleResponderTest extends TestCase
{
    protected RuleResponder $responder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->responder = new RuleResponder();
    }

    public function test_singular_discount_question_is_answered_deterministically(): void
    {
        $reply = $this->responder->respond('do you have any discount?', 'en');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('no bulk discount', $reply);
    }

    /**
     * Regression test for the plural "discounts" bug found during 2026-08-09 testing:
     * \bdiscount\b never matched inside "discounts", so this fell through to the full
     * AI pipeline instead of returning the deterministic no-negotiation answer.
     */
    public function test_plural_discounts_question_is_answered_deterministically(): void
    {
        $reply = $this->responder->respond('do you offer bulk discounts?', 'en');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('no bulk discount', $reply);
    }

    public function test_discount_question_with_product_code_falls_through_to_ai(): void
    {
        $reply = $this->responder->respond('any discount for HIT-CUP-001?', 'en');

        $this->assertNull($reply);
    }

    public function test_greeting_is_answered_deterministically(): void
    {
        $reply = $this->responder->respond('hi', 'en');

        $this->assertSame('Hello. I can help with biodegradable packaging.', $reply);
    }

    public function test_delivery_question_covers_east_malaysia(): void
    {
        $reply = $this->responder->respond('got delivery to Sarawak?', 'en');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('RM20', $reply);
    }

    public function test_unrelated_message_returns_null(): void
    {
        $reply = $this->responder->respond('show me cups', 'en');

        $this->assertNull($reply);
    }

    public function test_thanks_is_answered_deterministically(): void
    {
        $reply = $this->responder->respond('thank you', 'en');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('welcome', $reply);
    }

    public function test_payment_question_does_not_invent_a_payment_method(): void
    {
        $reply = $this->responder->respond('how do I pay for my order?', 'en');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('confirmed directly through checkout', $reply);
        $this->assertStringNotContainsString('credit card', strtolower($reply));
        $this->assertStringNotContainsString('fpx', strtolower($reply));
    }

    public function test_payment_question_with_product_code_falls_through_to_ai(): void
    {
        $reply = $this->responder->respond('how to pay for HIT-CUP-001?', 'en');

        $this->assertNull($reply);
    }

    public function test_uncarried_item_is_answered_deterministically(): void
    {
        $reply = $this->responder->respond('do you sell straws?', 'en');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('carry that item', $reply);
    }

    public function test_napkins_are_also_treated_as_uncarried(): void
    {
        $reply = $this->responder->respond('do you have napkins?', 'en');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('carry that item', $reply);
    }

    public function test_delivery_question_with_product_code_falls_through_to_ai(): void
    {
        $reply = $this->responder->respond('delivery for HIT-CUP-001?', 'en');

        $this->assertNull($reply);
    }

    public function test_greeting_reply_follows_the_requested_language(): void
    {
        $this->assertStringContainsString(
            'Waalaikumsalam',
            $this->responder->respond('salam', 'ms')
        );
        $this->assertSame(
            '你好。我可以协助环保包装。',
            $this->responder->respond('hello', 'zh')
        );
    }

    public function test_malay_thanks_is_answered_in_malay(): void
    {
        $reply = $this->responder->respond('terima kasih', 'ms');

        $this->assertStringContainsString('Sama-sama', $reply);
    }

    public function test_malay_discount_question_is_answered_in_malay(): void
    {
        $reply = $this->responder->respond('ada diskaun tak?', 'ms');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('tiada diskaun', $reply);
    }

    public function test_chinese_discount_question_is_answered_in_chinese(): void
    {
        $reply = $this->responder->respond('有折扣吗', 'zh');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('没有批量折扣', $reply);
    }

    public function test_malay_delivery_question_mentions_east_malaysia_fee(): void
    {
        $reply = $this->responder->respond('ada penghantaran ke Sabah?', 'ms');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('RM20', $reply);
    }

    public function test_chinese_delivery_question_mentions_east_malaysia_fee(): void
    {
        $reply = $this->responder->respond('可以送货到沙巴吗', 'zh');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('RM20', $reply);
    }

    public function test_chinese_uncarried_item_is_answered_in_chinese(): void
    {
        $reply = $this->responder->respond('有吸管吗', 'zh');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('不销售', $reply);
    }

     public function test_greeting_followed_by_a_product_question_reaches_product_search(): void
    {
        $reply = $this->responder->respond('Hi, what is your cheapest cup?', 'en');

        $this->assertNull($reply);
    }

    public function test_thanks_followed_by_a_product_question_reaches_product_search(): void
    {
        $reply = $this->responder->respond('Thanks! Can you show me the cheapest container?', 'en');

        $this->assertNull($reply);
    }

    public function test_greeting_with_a_short_request_still_reaches_product_search(): void
    {
        // Only 4 words, so a word-count limit would wrongly treat this as a greeting.
        $this->assertNull($this->responder->respond('Hi, I need cups', 'en'));
    }

    public function test_chinese_thanks_followed_by_a_question_reaches_product_search(): void
    {
        $this->assertNull($this->responder->respond('谢谢，有杯子吗', 'zh'));
    }

    public function test_short_polite_greetings_are_still_answered(): void
    {
        $this->assertNotNull($this->responder->respond('hello there', 'en'));
        $this->assertNotNull($this->responder->respond('thank you very much', 'en'));
    }
}