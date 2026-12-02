<?php

namespace Database\Seeders;

use App\Models\Bill;
use App\Models\BillInstallment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Shopee SPayLater installment bills (imported 2026-12-02).
 *
 * Each item is a 3-month installment; the source list shows the installment that is currently billed
 * (1/3 or 2/3) and its amount. We create one Bill per item (is_installment, installment_count = 3) plus a
 * BillInstallment for each amount we actually have. Idempotent: safe to run again, and it runs automatically
 * from the matching migration so `php artisan migrate` loads it on deploy (no need to open Forge).
 *
 * Due dates are not in the Shopee export, so they are assumed: installment 1 on FIRST_DUE, then monthly.
 * Adjust FIRST_DUE below (or edit the dates per bill in the app) to match your real Shopee due date.
 */
class ShopeeBillsSeeder extends Seeder
{
    /** First installment due date; installment N falls on FIRST_DUE + (N-1) months. Edit to your real due day. */
    private const FIRST_DUE = '2026-12-15';

    private const CATEGORY = 'Shopee';

    public function run(): void
    {
        $firstDue = CarbonImmutable::parse(self::FIRST_DUE);
        $ownerId = User::query()->orderBy('id')->value('id'); // attach to an existing user if any, else null

        foreach ($this->data() as $row) {
            $dueFor = fn (int $n) => $firstDue->addMonths($n - 1)->toDateString();
            $numbers = array_column($row['installments'], 0);
            $billDue = $dueFor(min($numbers));

            $bill = Bill::updateOrCreate(
                ['name' => $row['name'], 'category' => self::CATEGORY],
                [
                    'description'       => 'Shopee SPayLater installment (imported).',
                    'amount'            => $row['monthly'],
                    'frequency'         => 'monthly',
                    'due_date'          => $billDue,
                    'is_active'         => true,
                    'is_installment'    => true,
                    'installment_count' => $row['count'],
                    'user_id'           => $ownerId,
                ],
            );

            foreach ($row['installments'] as [$number, $amount]) {
                BillInstallment::updateOrCreate(
                    ['bill_id' => $bill->id, 'installment_number' => $number],
                    ['amount' => $amount, 'due_date' => $dueFor($number)],
                );
            }
        }
    }

    /** @return list<array{name: string, count: int, monthly: float, installments: list<array{0:int,1:float}>}> */
    private function data(): array
    {
        return [
            ['name' => 'JF Yellow Gas Griller Portable BBQ Grill & Roaster Stainless Steel Heavy Duty Outdoor Cooking Grill', 'count' => 3, 'monthly' => 1285.33, 'installments' => [[1, 1285.33]]],
            ['name' => 'Extra Long 600-2000 LED Christmas Lights Firecracker String Lights for Christmas Tree Decoration 31V Plug in Waterproof with Remote 8 Modes for Indoor Outdoor', 'count' => 3, 'monthly' => 273.92, 'installments' => [[1, 273.92]]],
            ['name' => 'PITSBIKE SNIPER 155/R15v3 /XSR155 OLD 48PINS V4 ECU(software USB)', 'count' => 3, 'monthly' => 1260.59, 'installments' => [[1, 1260.59]]],
            ['name' => 'Christmas Tree Topper Five-Pointed Glod Star Topper With Led Light Hollow Glittering Xmas Decor', 'count' => 3, 'monthly' => 76.58, 'installments' => [[1, 76.58]]],
            ['name' => 'blk cosmetics pocket minis full set', 'count' => 3, 'monthly' => 467.19, 'installments' => [[1, 467.19]]],
            ['name' => '100PCS Nitrile Vinyl Blend Disposable Gloves | Blue & Black Variants | Durable, Comfortable & Latex-Free for Home & Professional Use', 'count' => 3, 'monthly' => 116.92, 'installments' => [[1, 116.92]]],
            ['name' => 'Rice Wrapper Paper Greaseproof Paper 1000pcs Food Wrapper Food Liner Non Stick for wings', 'count' => 3, 'monthly' => 144.38, 'installments' => [[1, 144.38]]],
            ['name' => '[FDA Approved] SKIN1004 Madagascar Centella Light Cleansing Oil 30ml (Cruelty-Free)', 'count' => 3, 'monthly' => 76.59, 'installments' => [[1, 76.59]]],
            ['name' => 'Native Rattan Wall Decor Set Stylish Nordic | Boho | Minimalist | SET', 'count' => 3, 'monthly' => 183.39, 'installments' => [[1, 183.39]]],
            ['name' => 'NEW! Garnier Super UV Cooling Gel SPF 50+ (30ML) with Vitamin C', 'count' => 3, 'monthly' => 216.53, 'installments' => [[1, 216.53]]],
            ['name' => 'Kusinamate Hickory BBQ Sauce 1.5kg', 'count' => 3, 'monthly' => 711.45, 'installments' => [[1, 711.45]]],
            ['name' => 'Foldable Outdoor Camping Table & 2-8 People Portable Folding Chairs Set with Storage Bag for BBQ', 'count' => 3, 'monthly' => 2108.92, 'installments' => [[1, 2108.92]]],
            ['name' => 'JAMAICAN JERK SEASONING 100GRAMS', 'count' => 3, 'monthly' => 169.41, 'installments' => [[1, 169.41], [2, 145.03]]],
            ['name' => '100Pcs Clear PE Plastic Thickened Zipper Sealing Bags/Storage Bag for Food Candy Jewelry Packing', 'count' => 3, 'monthly' => 89.94, 'installments' => [[1, 89.94]]],
            ['name' => 'Dermorepubliq Exfoliating Glass Skin Set 2pcs Original (Serum + Toner) 5% Niacinamide + 7% Glycolic', 'count' => 3, 'monthly' => 171.41, 'installments' => [[1, 171.41]]],
            ['name' => 'Glade Automatic Spray Refill - Lavender & Vanilla Twin (252ml x 2)', 'count' => 3, 'monthly' => 203.23, 'installments' => [[1, 203.23]]],
            ['name' => '[Bundle of 2] Dove Glow Recharge Serum Body Wash', 'count' => 3, 'monthly' => 300.70, 'installments' => [[1, 300.70]]],
            ['name' => 'SnowCaps Gold L-Glutathione 500mg 30 Capsules', 'count' => 3, 'monthly' => 425.36, 'installments' => [[2, 425.36]]],
            ['name' => 'Trash Bin Big Outdoor Sanitation Impact Resistant Garbage Can with Solid Wheel 30/50/100/120L', 'count' => 3, 'monthly' => 292.17, 'installments' => [[2, 292.17]]],
            ['name' => 'GranGuard Isopropyl Alcohol Solution Antiseptics & Disinfectant Only', 'count' => 3, 'monthly' => 79.88, 'installments' => [[2, 79.88]]],
            ['name' => 'Dr Shiba Healthy Wild Premium Salmon Oil for Dogs & Cats|Rich in Omega-3, EPA Fatty Acids & DHA', 'count' => 3, 'monthly' => 90.88, 'installments' => [[2, 90.88]]],
            ['name' => '500ml Refillable Alcohol Spray Bottle Hairdressing Spray Bottles High Pressure Empty Spray Bottle', 'count' => 3, 'monthly' => 32.43, 'installments' => [[2, 32.43]]],
            ['name' => '160L , 90L , 65L HEAVY DUTY STORAGE BOX PEARLWAVE WITH HANDLE AND WHEELS', 'count' => 3, 'monthly' => 127.88, 'installments' => [[2, 127.88]]],
            ['name' => 'Native Water Gallon Cover Slim Type Container', 'count' => 3, 'monthly' => 126.88, 'installments' => [[2, 126.88]]],
            ['name' => '1 Piece Jesus Last Supper Canvas Wall Art, Leonardo da Vinci Print, Christian Home Decor for Living Room & Dining Room', 'count' => 3, 'monthly' => 339.33, 'installments' => [[2, 339.33]]],
            ['name' => 'ANGHEL 10 Liters Gallon Faucet Mineral Water Container Jug - 3 Colors Available', 'count' => 3, 'monthly' => 100.23, 'installments' => [[2, 100.23]]],
            ['name' => 'HELE Bedsheet | Plain Cotton | Full Garter Fitted Sheet + 2 Overlap Pillowcase - Brown Colors', 'count' => 3, 'monthly' => 196.02, 'installments' => [[2, 196.02]]],
            ['name' => '12pcs Male Pet Diaper Pack Belly Wrap for Dogs and Cats', 'count' => 3, 'monthly' => 92.23, 'installments' => [[2, 92.23]]],
            ['name' => '8pcs bottles wooden rack condiment sauce glass jar oil bottle kitchen organizer nordic', 'count' => 3, 'monthly' => 167.02, 'installments' => [[2, 167.02]]],
            ['name' => '【100pcs】Teppo Skewer BBQ Sticks Burger Skewers Kebab Stick Skewer Barbeque Disposable Fruit Kabob', 'count' => 3, 'monthly' => 125.23, 'installments' => [[2, 125.23]]],
            ['name' => '[Buy 1 Take 2 Expanded Pillow] Joyce & Diana Buy 1 take 2 US fiber Expanded Pillow', 'count' => 3, 'monthly' => 282.58, 'installments' => [[2, 282.58]]],
            ['name' => 'Seaways Bathroom Disinfect& Deodorize Cleaner 480g Toilet Bowl Cleaner Glass Watermark Remover', 'count' => 3, 'monthly' => 83.23, 'installments' => [[2, 83.23]]],
            ['name' => 'ALICE Onion And Garlic Organizer Rack Kitchen Vegetable Fruit Rack Multi-Funcational Storage Rack', 'count' => 3, 'monthly' => 161.35, 'installments' => [[2, 161.35]]],
            ['name' => 'GAS STOVE STAND for Single Burner Stove (668)', 'count' => 3, 'monthly' => 273.91, 'installments' => [[2, 273.91]]],
            ['name' => 'H&L Thick Trash Bag Biodegradable Trash bags Garbage bag white plastic bags Clear', 'count' => 3, 'monthly' => 120.23, 'installments' => [[2, 120.23]]],
            ['name' => '【Wooden Wall-Mounted Key Hanger Rack】6-Hook Design – Hanging Organizer Rack with Storage Basket, Wooden Shelf', 'count' => 3, 'monthly' => 121.56, 'installments' => [[2, 121.56]]],
            ['name' => '[B1T2 Throw Pillow] Joyce & Diana Buy 1 Take 2 US Fiber Premium Throw Pillow - 16x16', 'count' => 3, 'monthly' => 176.02, 'installments' => [[2, 176.02]]],
            ['name' => '【New】Gaabor Multi Wind Setting Table Fan. Fast Speed Fan With 5 Blades And Freely Adjustable Tilt.', 'count' => 3, 'monthly' => 338.37, 'installments' => [[2, 338.37]]],
            ['name' => 'SJ Black Dish Drainer With Holder Kitchen Plate Organizer Next to Sink Stainless Dish Drying Rack', 'count' => 3, 'monthly' => 216.80, 'installments' => [[2, 216.80]]],
            ['name' => 'Display Rack Book Shelf Metal Shelf Multifunction Organizer Rack Living Room/Bedroom/Kitchen/Office', 'count' => 3, 'monthly' => 250.80, 'installments' => [[2, 250.80]]],
            ['name' => 'Slim Drawer Organizer Plastic Storage Cabinet Drawer Bathroom Movable Narrow Floor Stand Plastic Box', 'count' => 3, 'monthly' => 309.59, 'installments' => [[2, 309.59]]],
            ['name' => '【All Metal】Metal Storage Rack 3-6 Tier Adjustable Steel Shelves for Garage Warehouse Kitchen Storage', 'count' => 3, 'monthly' => 208.14, 'installments' => [[2, 208.14]]],
            ['name' => 'Curtainkevin striples plain rectangle new design pillow case 16*16 inches for home decoration', 'count' => 3, 'monthly' => 126.57, 'installments' => [[2, 126.57]]],
            ['name' => 'Halloween Decoration Pumpkin Wizard Horror Atmosphere Lantern Role Playing Ghost Festival Decoration', 'count' => 3, 'monthly' => 84.91, 'installments' => [[2, 84.91]]],
            ['name' => 'CHIT 12L Shake Lid Trash Can Plastic Odor-Proof Garbage Can Saving Space for Kitchen Bathroom', 'count' => 3, 'monthly' => 79.24, 'installments' => [[2, 79.24]]],
            ['name' => 'Rotatable Toothbrush Holder Tableware Storage Rack Box Straws Spoon Knife Fork Storage Wall Mounted', 'count' => 3, 'monthly' => 53.12, 'installments' => [[2, 53.12]]],
            ['name' => 'Quick Dry Non Slip Bathroom Mat Absorbent Floor Rug Soft Comfortable Washable Bath Mat Free Shipping', 'count' => 3, 'monthly' => 70.57, 'installments' => [[2, 70.57]]],
            ['name' => '2026 New Model Sisal Pineapple Ring Rug waterproof Carpet living room Sisal Pineapple Ring Rug', 'count' => 3, 'monthly' => 468.67, 'installments' => [[2, 468.67]]],
            ['name' => 'Bathroom Foldable Walnut wood+Non-rust Aluminum Towel Rack Triangle Rack Tissue Box Toilet Holder', 'count' => 3, 'monthly' => 323.62, 'installments' => [[2, 323.62]]],
        ];
    }
}
