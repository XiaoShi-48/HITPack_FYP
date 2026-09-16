<?php

namespace Tests\Feature;

use App\Http\Controllers\ChatController;
use App\Models\ChatConversation;
use App\Services\Chat\{AlternativeProductFinder, AvailabilityResponder, CartonQueryResponder, ChatChips, IntentClassifier, ProductRecommender, PurchaseResponder, QuickReplyResponder};
use App\Services\{CartService, OpenRouterService, SupabaseService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChatLoginResumeTest extends TestCase
{
    public function test_confirmation_preserves_five_cartons_for_login_in_all_chip_languages(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['0001_01_01_000000_create_users_table.php', '2026_07_13_000350_create_chat_conversations_table.php', '2026_07_13_000425_create_chat_messages_table.php', '2026_07_21_155334_add_cart_action_to_chat_messages_table.php', '2026_07_29_180000_add_user_id_to_chat_conversations_table.php'] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
        $supabase = $this->createMock(SupabaseService::class);
        $supabase->expects($this->never())->method('getProductByCode');
        $cart = $this->createStub(CartService::class);
        $purchase = new PurchaseResponder($supabase, $cart, $this->createStub(ProductRecommender::class));
        $classifier = new IntentClassifier();

        foreach (ChatChips::variants('yes_add_to_cart') as $index => $message) {
            $conversation = ChatConversation::create(['session_id' => 'resume-test-' . $index]);
            $conversation->messages()->create([
                'role' => 'assistant',
                'content' => '5 cartons contain 1500 pcs. Would you like me to add them?',
                'products' => [['code' => 'HIT-CTR-011', 'name' => 'Lunch Box']],
                'cart_action' => ['type' => 'add_to_cart', 'product_code' => 'HIT-CTR-011', 'cartons' => 5, 'out_of_stock' => false],
            ]);
            $request = Request::create('/chat', 'POST', ['message' => $message, 'session_id' => $conversation->session_id]);
            $response = (new ChatController())->handle(
                $request, $this->createStub(OpenRouterService::class), $this->createStub(CartonQueryResponder::class),
                $purchase, $this->createStub(AvailabilityResponder::class), $classifier,
                $this->createStub(AlternativeProductFinder::class), $this->createStub(QuickReplyResponder::class), $supabase
            )->getData(true);
            $this->assertSame('login_required', $response['cart_action']['type']);
            $this->assertSame([['code' => 'HIT-CTR-011', 'cartons' => 5]], $response['cart_action']['pending_items'], $message);
        }
        $this->assertFalse($classifier->classify('yes I like that one')->isAffirmation);
    }
}
