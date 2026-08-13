<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Product;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;

class ProductSeeder extends Seeder
{
    public function run(): void
    {
        // ================= Supabase Storage Config =================
        $projectId = 'cmhttwvlswgwfzmfsonp';
        $baseUrl   = "https://{$projectId}.supabase.co/storage/v1/object/public/products/";
        $apiUrl    = "https://{$projectId}.supabase.co/storage/v1/object/list/products";

        // ================= Fetch images from Supabase =================
        $files = [];

        try {
            $response = Http::withoutVerifying()
                ->withHeaders([
                    'Authorization' => 'Bearer ' . env('SUPABASE_SERVICE_KEY'),
                    'Content-Type'  => 'application/json',
                ])
                ->post($apiUrl, [
                    'prefix' => '',
                    'limit'  => 1000,
                    'offset' => 0,
                ]);

            $files = $response->json();

            if (!is_array($files) || isset($files['statusCode'])) {
                $this->command->error('Supabase error: ' . json_encode($files));
                $files = []; // allow seeder to continue
            }

        } catch (\Throwable $e) {
            $this->command->warn('Could not fetch images from Supabase Storage.');
        }

        // Map images by product code
        $imageMap = collect($files)->mapWithKeys(function ($file) use ($baseUrl) {
            $code = strtoupper(pathinfo($file['name'], PATHINFO_FILENAME));
            return [$code => $baseUrl . $file['name']];
        });

        // ================= Original Product Data =================
        $products = [
            // ==================== CUPS ====================
            [
                'code' => 'HIT-CUP-001',
                'name' => '16oz Corn Starch Cup',
                'category' => 'Cups',
                'price' => 320.00,
                'pcs_per_ctn' => 1000,
                'description' => 'Eco-friendly 16oz cup made from corn starch material, suitable for cold beverages and takeaway use. Sturdy and compostable, ideal for cafes and events.',
            ],
            [
                'code' => 'HIT-CUP-002',
                'name' => '16oz Cornstarch Cold Cup Lid',
                'category' => 'Cups',
                'price' => 150.00,
                'pcs_per_ctn' => 1000,
                'description' => 'Matching cornstarch lid designed for 16oz cold cups. Provides a secure fit to prevent spills while maintaining an eco-friendly profile.',
            ],
            [
                'code' => 'HIT-CUP-003',
                'name' => '90mm Paper Lid White',
                'category' => 'Cups',
                'price' => 235.00,
                'pcs_per_ctn' => 2000,
                'description' => 'White paper lid with 90mm diameter, compatible with standard paper cups. Suitable for hot beverages and takeaway service.',
            ],
            [
                'code' => 'HIT-CUP-004',
                'name' => '90mm PLA Lid',
                'category' => 'Cups',
                'price' => 270.00,
                'pcs_per_ctn' => 1000,
                'description' => 'PLA biodegradable lid designed for 90mm cups. Heat-resistant and compostable, ideal for environmentally conscious businesses.',
            ],
            [
                'code' => 'HIT-CUP-005',
                'name' => '80mm Paper Based Lid White',
                'category' => 'Cups',
                'price' => 225.00,
                'pcs_per_ctn' => 1000,
                'description' => 'White paper-based lid with 80mm diameter, suitable for smaller paper cups. Designed for secure closure and spill prevention.',
            ],
            [
                'code' => 'HIT-CUP-006',
                'name' => '12oz Bio Bagasse Cup Without Lid',
                'category' => 'Cups',
                'price' => 605.00,
                'pcs_per_ctn' => 1000,
                'description' => '12oz cup made from sugarcane bagasse fiber. Durable, biodegradable, and suitable for hot or cold beverages. Lid sold separately.',
            ],
            [
                'code' => 'HIT-CUP-007',
                'name' => '12oz Ripple Wrap Paper Cup',
                'category' => 'Cups',
                'price' => 195.00,
                'pcs_per_ctn' => 500,
                'description' => 'Double-wall ripple wrap paper cup providing excellent heat insulation. Ideal for hot drinks such as coffee and tea.',
            ],
            [
                'code' => 'HIT-CUP-008',
                'name' => '8oz Ripple Wrap Paper Cup',
                'category' => 'Cups',
                'price' => 145.00,
                'pcs_per_ctn' => 1000,
                'description' => '8oz ripple wrap paper cup designed for hot beverages. Offers comfortable grip and reduces the need for sleeves.',
            ],
            [
                'code' => 'HIT-CUP-009',
                'name' => '16oz Paper Cup',
                'category' => 'Cups',
                'price' => 230.00,
                'pcs_per_ctn' => 500,
                'description' => 'Standard 16oz paper cup suitable for both hot and cold drinks. Ideal for cafes, food courts, and takeaway operations.',
            ],

            // ==================== CONTAINERS ====================
            [
                'code' => 'HIT-CTR-001',
                'name' => 'Corn Starch 2 Compartment Lunch Box 600ml',
                'category' => 'Containers',
                'price' => 285.00,
                'pcs_per_ctn' => 400,
                'description' => '600ml lunch box made from cornstarch with two compartments. Suitable for separating rice and side dishes in takeaway meals.',
            ],
            [
                'code' => 'HIT-CTR-002',
                'name' => '4oz Corn Starch Sauce Cup',
                'category' => 'Containers',
                'price' => 225.00,
                'pcs_per_ctn' => 1000,
                'description' => '4oz cornstarch sauce cup ideal for dips, sauces, and condiments. Compostable and suitable for takeaway packaging.',
            ],
            [
                'code' => 'HIT-CTR-003',
                'name' => '2oz Corn Starch Sauce Cup',
                'category' => 'Containers',
                'price' => 205.00,
                'pcs_per_ctn' => 1000,
                'description' => '2oz cornstarch sauce cup designed for small portions of sauces and dressings. Eco-friendly and leak-resistant.',
            ],
            [
                'code' => 'HIT-CTR-004',
                'name' => 'Corn Starch 800ml Bowl',
                'category' => 'Containers',
                'price' => 265.00,
                'pcs_per_ctn' => 300,
                'description' => '800ml cornstarch bowl suitable for noodles, soups, and rice dishes. Sturdy construction for takeaway use.',
            ],
            [
                'code' => 'HIT-CTR-005',
                'name' => 'Corn Starch 400ml Bowl',
                'category' => 'Containers',
                'price' => 195.00,
                'pcs_per_ctn' => 300,
                'description' => '400ml cornstarch bowl ideal for small meal portions, side dishes, or desserts. Biodegradable and food-safe.',
            ],
            [
                'code' => 'HIT-CTR-006',
                'name' => 'Corn Starch 450ml Bowl',
                'category' => 'Containers',
                'price' => 205.00,
                'pcs_per_ctn' => 300,
                'description' => '450ml cornstarch bowl designed for hot or cold food items. Suitable for takeaway and delivery services.',
            ],
            [
                'code' => 'HIT-CTR-007',
                'name' => 'Corn Starch 280ml Bowl',
                'category' => 'Containers',
                'price' => 170.00,
                'pcs_per_ctn' => 300,
                'description' => '280ml cornstarch bowl suitable for soups, snacks, or side portions. Lightweight yet durable for takeaway use.',
            ],
            [
                'code' => 'HIT-CTR-008',
                'name' => 'Cornstarch 4 Compartment Lunch Box',
                'category' => 'Containers',
                'price' => 257.00,
                'pcs_per_ctn' => 200,
                'description' => 'Four-compartment lunch box made from cornstarch material. Ideal for meals requiring separation of multiple food items.',
            ],
            [
                'code' => 'HIT-CTR-009',
                'name' => 'Cornstarch 3 Compartment Lunch Box',
                'category' => 'Containers',
                'price' => 250.00,
                'pcs_per_ctn' => 200,
                'description' => 'Three-compartment cornstarch lunch box designed for takeaway meals with separate portions.',
            ],
            [
                'code' => 'HIT-CTR-010',
                'name' => 'Corn Starch Sauce Container with Lid',
                'category' => 'Containers',
                'price' => 345.00,
                'pcs_per_ctn' => 3000,
                'description' => 'Cornstarch sauce container supplied with matching lid. Suitable for sauces, gravies, and condiments.',
            ],
            [
                'code' => 'HIT-CTR-011',
                'name' => 'Cornstarch 500ml Lunch Box',
                'category' => 'Containers',
                'price' => 255.00,
                'pcs_per_ctn' => 300,
                'description' => '500ml lunch box made from cornstarch material, suitable for single-portion takeaway meals.',
            ],
            [
                'code' => 'HIT-CTR-012',
                'name' => 'Oval Bio Bagasse Box with Bio Lid 1000ml',
                'category' => 'Containers',
                'price' => 420.00,
                'pcs_per_ctn' => 500,
                'description' => '1000ml oval food box made from sugarcane bagasse with matching biodegradable lid. Ideal for main course takeaway meals.',
            ],
            [
                'code' => 'HIT-CTR-013',
                'name' => 'Brown Paper Bowl 8oz with Paper Lid',
                'category' => 'Containers',
                'price' => 390.00,
                'pcs_per_ctn' => 500,
                'description' => '8oz brown paper bowl with matching paper lid. Suitable for soups, desserts, and side dishes.',
            ],
            [
                'code' => 'HIT-CTR-014',
                'name' => 'Brown Paper Bowl 26oz with Paper Lid',
                'category' => 'Containers',
                'price' => 460.00,
                'pcs_per_ctn' => 500,
                'description' => '26oz brown paper bowl with paper lid, ideal for larger food portions such as noodles and rice dishes.',
            ],

            // ==================== UTENSILS ====================
            [
                'code' => 'HIT-UTS-001',
                'name' => 'Wooden Stirrer',
                'category' => 'Utensils',
                'price' => 125.00,
                'pcs_per_ctn' => 10000,
                'description' => 'Disposable wooden stirrer suitable for hot and cold beverages. Ideal for cafes and takeaway counters.',
            ],
            [
                'code' => 'HIT-UTS-002',
                'name' => 'Corn Starch Spoon',
                'category' => 'Utensils',
                'price' => 180.00,
                'pcs_per_ctn' => 1000,
                'description' => 'Eco-friendly spoon made from cornstarch material. Suitable for takeaway meals and desserts.',
            ],
            [
                'code' => 'HIT-UTS-003',
                'name' => 'Corn Starch Fork',
                'category' => 'Utensils',
                'price' => 180.00,
                'pcs_per_ctn' => 1000,
                'description' => 'Cornstarch fork designed for disposable food service. Compostable and durable for various meal types.',
            ],
            [
                'code' => 'HIT-UTS-004',
                'name' => 'Wooden Spoon',
                'category' => 'Utensils',
                'price' => 320.00,
                'pcs_per_ctn' => 2500,
                'description' => 'Disposable wooden spoon suitable for soups, rice, and takeaway meals. Smooth finish for comfortable use.',
            ],
            [
                'code' => 'HIT-UTS-005',
                'name' => 'Wooden Fork',
                'category' => 'Utensils',
                'price' => 320.00,
                'pcs_per_ctn' => 2500,
                'description' => 'Wooden fork designed for disposable food service. Strong and suitable for hot and cold meals.',
            ],
            [
                'code' => 'HIT-UTS-006',
                'name' => '3-in-1 Cutlery Set',
                'category' => 'Utensils',
                'price' => 225.00,
                'pcs_per_ctn' => 500,
                'description' => 'Convenient 3-in-1 disposable cutlery set including spoon, fork, and knife. Ideal for takeaway and delivery orders.',
            ],

            // ==================== CARRY BAGS ====================
            [
                'code' => 'HIT-CB-001',
                'name' => 'E20 Bio Singlet Bag 12x12"',
                'category' => 'Carry Bags',
                'price' => 7.50,
                'pcs_per_ctn' => 50,
                'description' => 'E20 biodegradable singlet bag sized 12x12 inches. Suitable for light takeaway items and retail use.',
            ],
            [
                'code' => 'HIT-CB-002',
                'name' => 'E30 Bio Singlet Bag 15x15"',
                'category' => 'Carry Bags',
                'price' => 11.50,
                'pcs_per_ctn' => 50,
                'description' => 'E30 bio singlet bag measuring 15x15 inches. Suitable for medium-weight takeaway packaging.',
            ],
            [
                'code' => 'HIT-CB-003',
                'name' => 'E40 Bio Singlet Bag 17x19"',
                'category' => 'Carry Bags',
                'price' => 13.00,
                'pcs_per_ctn' => 40,
                'description' => 'E40 biodegradable singlet bag sized 17x19 inches, suitable for heavier takeaway items.',
            ],
            [
                'code' => 'HIT-CB-004',
                'name' => 'E48 Bio Singlet Bag 18x22"',
                'category' => 'Carry Bags',
                'price' => 15.50,
                'pcs_per_ctn' => 40,
                'description' => 'E48 bio singlet bag measuring 18x22 inches. Designed for bulky or heavy takeaway packaging.',
            ],
            [
                'code' => 'HIT-CB-005',
                'name' => 'E55 Bio Singlet Bag 22x24"',
                'category' => 'Carry Bags',
                'price' => 23.50,
                'pcs_per_ctn' => 40,
                'description' => 'E55 biodegradable singlet bag sized 22x24 inches, suitable for large takeaway orders.',
            ],
            [
                'code' => 'HIT-CB-006',
                'name' => 'E60 Bio Singlet Bag 24x30"',
                'category' => 'Carry Bags',
                'price' => 35.00,
                'pcs_per_ctn' => 40,
                'description' => 'E60 extra-large bio singlet bag measuring 24x30 inches. Designed for heavy-duty packaging needs.',
            ],
            [
                'code' => 'HIT-CB-007',
                'name' => 'Paper Bag SOS No.4 127x240x77mm',
                'category' => 'Carry Bags',
                'price' => 130.00,
                'pcs_per_ctn' => 1200,
                'description' => 'SOS paper bag No.4 size, suitable for bakery items, snacks, and light takeaway packaging.',
            ],
            [
                'code' => 'HIT-CB-008',
                'name' => 'Paper Bag SOS No.6 127x240x77mm',
                'category' => 'Carry Bags',
                'price' => 320.00,
                'pcs_per_ctn' => 2000,
                'description' => 'SOS paper bag No.6 size designed for food takeaway and retail use.',
            ],
            [
                'code' => 'HIT-CB-009',
                'name' => 'Paper Bag SOS No.8 154x314x100mm',
                'category' => 'Carry Bags',
                'price' => 205.00,
                'pcs_per_ctn' => 1000,
                'description' => 'SOS paper bag No.8 size suitable for larger takeaway items and food containers.',
            ],
            [
                'code' => 'HIT-CB-010',
                'name' => 'Paper Bag SOS No.8 154x314x100mm (RM205)',
                'category' => 'Carry Bags',
                'price' => 205.00,
                'pcs_per_ctn' => 1000,
                'description' => 'SOS paper bag No.8 with specified pricing. Ideal for takeaway food and retail packaging.',
            ],
            [
                'code' => 'HIT-CB-011',
                'name' => 'Brown Paper Bag Medium with PP Cord Handle',
                'category' => 'Carry Bags',
                'price' => 60.00,
                'pcs_per_ctn' => 50,
                'description' => 'Medium-sized brown paper bag with PP cord handle. Suitable for retail and takeaway use.',
            ],
            [
                'code' => 'HIT-CB-012',
                'name' => 'Paper Bag with Die Cut Handle 280x280x150mm',
                'category' => 'Carry Bags',
                'price' => 285.00,
                'pcs_per_ctn' => 500,
                'description' => 'Paper bag with die-cut handle measuring 280x280x150mm. Suitable for food and retail packaging.',
            ],

            // ==================== TRAYS ====================
            [
                'code' => 'HIT-TR-001',
                'name' => 'Moulded Pulp Cup Tray',
                'category' => 'Trays',
                'price' => 140.00,
                'pcs_per_ctn' => 300,
                'description' => 'Moulded pulp cup tray designed to securely hold multiple cups during transport and takeaway service.',
            ],
            [
                'code' => 'HIT-TR-002',
                'name' => 'Moulded Pulp Cup Tray',
                'category' => 'Trays',
                'price' => 140.00,
                'pcs_per_ctn' => 600,
                'description' => 'High-capacity moulded pulp cup tray suitable for bulk takeaway and beverage transport.',
            ],
            [
                'code' => 'HIT-TR-003',
                'name' => 'Paper Tray Big Tree',
                'category' => 'Trays',
                'price' => 135.00,
                'pcs_per_ctn' => 900,
                'description' => 'Large paper tray suitable for serving food items at events, food courts, and takeaway counters.',
            ],

        ];

        // ================= Insert / Update =================
        foreach ($products as $product) {
            Product::updateOrCreate(
                ['code' => $product['code']],
                [
                    ...$product,
                    'slug'        => Str::slug($product['code']),
                    'image' => $imageMap[$product['code']] ?? asset('images/products/default.png'),
                    'description' => $this->generateDescription($product),
                ]
            );
        }

        $this->command->info('Products seeded with images and descriptions.');
    }

    private function generateDescription(array $product): string
    {
        return "{$product['name']} is an eco-friendly {$product['category']} product designed for food and beverage use. "
            . "It is suitable for commercial and takeaway operations, offering durability and convenience. "
            . "Packing: {$product['pcs_per_ctn']} pcs per carton.";
    }
}