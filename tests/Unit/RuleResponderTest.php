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
}
