<?php

namespace Tests\Unit;

use App\Services\Chat\CartonCalculator;
use App\Services\Chat\CartonQueryResponder;
use App\Services\Chat\ProductRecommender;
use App\Services\SupabaseService;
use PHPUnit\Framework\TestCase;

class CartonQueryResponderTest extends TestCase
{
    private function responder(): CartonQueryResponder
    {
        return new class(
            $this->createStub(SupabaseService::class),
            new CartonCalculator(),
            $this->createStub(ProductRecommender::class),
        ) extends CartonQueryResponder {
            protected function calculateForCode(string $code, int $qty, string $lang): array
            {
                return ['resolved' => ['code' => $code, 'qty' => $qty]];
            }
        };
    }

    public function test_calculate_button_does_not_treat_product_code_as_quantity(): void
    {
        $result = $this->responder()->respond(
            'How many cartons of HIT-CTR-002 do I need?',
            'en',
            [['code' => 'HIT-CTR-002']],
        );

        $this->assertNull($result['resolved']);
        $this->assertStringContainsString('how many pieces', $result['text']);
    }

    public function test_explicit_quantity_still_uses_the_named_product(): void
    {
        $result = $this->responder()->respond(
            'How many cartons of HIT-CTR-002 for 2000 pcs?',
            'en',
            [['code' => 'HIT-CTR-011']],
        );

        $this->assertSame(['code' => 'HIT-CTR-002', 'qty' => 2000], $result['resolved']);
    }

    public function test_quantity_without_code_still_uses_context(): void
    {
        $result = $this->responder()->respond(
            'How many cartons for 2000 pcs?',
            'en',
            [['code' => 'HIT-CTR-002']],
        );

        $this->assertSame(['code' => 'HIT-CTR-002', 'qty' => 2000], $result['resolved']);
    }
}
