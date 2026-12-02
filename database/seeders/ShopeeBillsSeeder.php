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
 * Each row is one purchase on a 3-month installment. `total` is the item price; `paid` is how many of the 3
 * installments are already paid (the Shopee "x/3" label). We create one Bill per row (amount = total, three
 * equal monthly installments = total/3) and mark the first `paid` installments as paid, so the app shows the
 * right "x/3 paid" and the next due date.
 *
 * Idempotent (keyed on name + category + amount, so the two same-named purchases stay separate), and run from
 * the matching migration so `php artisan migrate` loads it on deploy — no need to open Forge.
 *
 * NEXT_DUE is the next *unpaid* installment's due date (Shopee shows "Due Dec 15"). Paid installments fall on the
 * months before it, the rest after. Edit NEXT_DUE, or the dates per bill in the app, to match your real schedule.
 */
class ShopeeBillsSeeder extends Seeder
{
    private const NEXT_DUE = '2026-12-15';

    private const CATEGORY = 'Shopee';

    public function run(): void
    {
        $nextDue = CarbonImmutable::parse(self::NEXT_DUE);
        $ownerId = User::query()->orderBy('id')->value('id');

        foreach ($this->data() as $row) {
            $count = $row['count'];
            $paid = min($row['paid'], $count);

            // Equal monthly splits; the last installment absorbs the rounding remainder so they sum to the total.
            $each = round($row['total'] / $count, 2);
            $amounts = array_fill(0, $count, $each);
            $amounts[$count - 1] = round($row['total'] - $each * ($count - 1), 2);

            // Installment number (paid + 1) is the next one due on NEXT_DUE; earlier ones are past, later ones future.
            $dueFor = fn (int $n) => $nextDue->addMonths($n - ($paid + 1));
            $lastPaidDue = $paid > 0 ? $dueFor($paid) : null;

            $bill = Bill::updateOrCreate(
                ['name' => $row['name'], 'category' => self::CATEGORY, 'amount' => $row['total']],
                [
                    'description'       => 'Shopee SPayLater installment (imported).',
                    'frequency'         => 'monthly',
                    'due_date'          => $paid < $count ? $dueFor($paid + 1)->toDateString() : $dueFor($count)->toDateString(),
                    'is_active'         => $paid < $count,
                    'is_installment'    => true,
                    'installment_count' => $count,
                    'last_paid_at'      => $lastPaidDue?->toDateTimeString(),
                    'user_id'           => $ownerId,
                ],
            );

            for ($n = 1; $n <= $count; $n++) {
                $due = $dueFor($n);
                BillInstallment::updateOrCreate(
                    ['bill_id' => $bill->id, 'installment_number' => $n],
                    [
                        'amount'  => $amounts[$n - 1],
                        'due_date' => $due->toDateString(),
                        'paid_at' => $n <= $paid ? $due->toDateTimeString() : null,
                    ],
                );
            }
        }
    }

    /** @return list<array{name: string, total: float, count: int, paid: int}> */
    private function data(): array
    {
        return [
            ['name' => 'JF Yellow Gas Griller Portable BBQ Grill & Roaster Stainless Steel Heavy Duty Outdoor Cooking Grill', 'total' => 1285.33, 'count' => 3, 'paid' => 1],
            ['name' => 'Extra Long 600-2000 LED Christmas Lights Firecracker String Lights for Christmas Tree Decoration 31V Plug in Waterproof with Remote 8 Modes for Indoor Outdoor', 'total' => 273.92, 'count' => 3, 'paid' => 1],
            ['name' => 'PITSBIKE SNIPER 155/R15v3 /XSR155 OLD 48PINS V4 ECU(software USB)', 'total' => 1260.59, 'count' => 3, 'paid' => 1],
            ['name' => 'Christmas Tree Topper Five-Pointed Glod Star Topper With Led Light Hollow Glittering Xmas Decor', 'total' => 76.58, 'count' => 3, 'paid' => 1],
            ['name' => 'blk cosmetics pocket minis full set', 'total' => 467.19, 'count' => 3, 'paid' => 1],
            ['name' => '100PCS Nitrile Vinyl Blend Disposable Gloves | Blue & Black Variants | Durable, Comfortable & Latex-Free for Home & Professional Use', 'total' => 116.92, 'count' => 3, 'paid' => 1],
            ['name' => 'Rice Wrapper Paper Greaseproof Paper 1000pcs Food Wrapper Food Liner Non Stick for wings', 'total' => 144.38, 'count' => 3, 'paid' => 1],
            ['name' => '[FDA Approved] SKIN1004 Madagascar Centella Light Cleansing Oil 30ml (Cruelty-Free)', 'total' => 76.59, 'count' => 3, 'paid' => 1],
            ['name' => 'Native Rattan Wall Decor Set Stylish Nordic | Boho | Minimalist | SET', 'total' => 183.39, 'count' => 3, 'paid' => 1],
            ['name' => 'NEW! Garnier Super UV Cooling Gel SPF 50+ (30ML) with Vitamin C', 'total' => 216.53, 'count' => 3, 'paid' => 1],
            ['name' => 'Kusinamate Hickory BBQ Sauce 1.5kg', 'total' => 711.45, 'count' => 3, 'paid' => 1],
            ['name' => 'Foldable Outdoor Camping Table & 2-8 People Portable Folding Chairs Set with Storage Bag for BBQ', 'total' => 2108.92, 'count' => 3, 'paid' => 1],
            ['name' => 'JAMAICAN JERK SEASONING 100GRAMS', 'total' => 169.41, 'count' => 3, 'paid' => 1],
            ['name' => '100Pcs Clear PE Plastic Thickened Zipper Sealing Bags/Storage Bag for Food Candy Jewelry Packing', 'total' => 89.94, 'count' => 3, 'paid' => 1],
            ['name' => 'Dermorepubliq Exfoliating Glass Skin Set 2pcs Original (Serum + Toner) 5% Niacinamide + 7% Glycolic', 'total' => 171.41, 'count' => 3, 'paid' => 1],
            ['name' => 'Glade Automatic Spray Refill - Lavender & Vanilla Twin (252ml x 2)', 'total' => 203.23, 'count' => 3, 'paid' => 1],
            ['name' => '[Bundle of 2] Dove Glow Recharge Serum Body Wash', 'total' => 300.70, 'count' => 3, 'paid' => 1],
            ['name' => 'SnowCaps Gold L-Glutathione 500mg 30 Capsules', 'total' => 425.36, 'count' => 3, 'paid' => 2],
            ['name' => 'Trash Bin Big Outdoor Sanitation Impact Resistant Garbage Can with Solid Wheel 30/50/100/120L', 'total' => 292.17, 'count' => 3, 'paid' => 2],
            ['name' => 'GranGuard Isopropyl Alcohol Solution Antiseptics & Disinfectant Only', 'total' => 79.88, 'count' => 3, 'paid' => 2],
            ['name' => 'Dr Shiba Healthy Wild Premium Salmon Oil for Dogs & Cats|Rich in Omega-3, EPA Fatty Acids & DHA', 'total' => 90.88, 'count' => 3, 'paid' => 2],
            ['name' => '500ml Refillable Alcohol Spray Bottle Hairdressing Spray Bottles High Pressure Empty Spray Bottle', 'total' => 32.43, 'count' => 3, 'paid' => 2],
            ['name' => '160L , 90L , 65L HEAVY DUTY STORAGE BOX PEARLWAVE WITH HANDLE AND WHEELS', 'total' => 127.88, 'count' => 3, 'paid' => 2],
            ['name' => 'Native Water Gallon Cover Slim Type Container', 'total' => 126.88, 'count' => 3, 'paid' => 2],
            ['name' => '1 Piece Jesus Last Supper Canvas Wall Art, Leonardo da Vinci Print, Christian Home Decor for Living Room & Dining Room', 'total' => 339.33, 'count' => 3, 'paid' => 2],
            ['name' => 'ANGHEL 10 Liters Gallon Faucet Mineral Water Container Jug - 3 Colors Available', 'total' => 100.23, 'count' => 3, 'paid' => 2],
            ['name' => 'HELE Bedsheet | Plain Cotton | Full Garter Fitted Sheet + 2 Overlap Pillowcase - Brown Colors', 'total' => 196.02, 'count' => 3, 'paid' => 2],
            ['name' => '12pcs Male Pet Diaper Pack Belly Wrap for Dogs and Cats', 'total' => 92.23, 'count' => 3, 'paid' => 2],
            ['name' => '8pcs bottles wooden rack condiment sauce glass jar oil bottle kitchen organizer nordic', 'total' => 167.02, 'count' => 3, 'paid' => 2],
            ['name' => '【100pcs】Teppo Skewer BBQ Sticks Burger Skewers Kebab Stick Skewer Barbeque Disposable Fruit Kabob', 'total' => 125.23, 'count' => 3, 'paid' => 2],
            ['name' => '[Buy 1 Take 2 Expanded Pillow] Joyce & Diana Buy 1 take 2 US fiber Expanded Pillow', 'total' => 282.58, 'count' => 3, 'paid' => 2],
            ['name' => 'Seaways Bathroom Disinfect& Deodorize Cleaner 480g Toilet Bowl Cleaner Glass Watermark Remover', 'total' => 83.23, 'count' => 3, 'paid' => 2],
            ['name' => 'ALICE Onion And Garlic Organizer Rack Kitchen Vegetable Fruit Rack Multi-Funcational Storage Rack', 'total' => 161.35, 'count' => 3, 'paid' => 2],
            ['name' => 'GAS STOVE STAND for Single Burner Stove (668)', 'total' => 273.91, 'count' => 3, 'paid' => 2],
            ['name' => 'H&L Thick Trash Bag Biodegradable Trash bags Garbage bag white plastic bags Clear', 'total' => 120.23, 'count' => 3, 'paid' => 2],
            ['name' => '【Wooden Wall-Mounted Key Hanger Rack】6-Hook Design – Hanging Organizer Rack with Storage Basket, Wooden Shelf', 'total' => 121.56, 'count' => 3, 'paid' => 2],
            ['name' => '[B1T2 Throw Pillow] Joyce & Diana Buy 1 Take 2 US Fiber Premium Throw Pillow - 16x16', 'total' => 176.02, 'count' => 3, 'paid' => 2],
            ['name' => '【New】Gaabor Multi Wind Setting Table Fan. Fast Speed Fan With 5 Blades And Freely Adjustable Tilt.', 'total' => 338.37, 'count' => 3, 'paid' => 2],
            ['name' => 'SJ Black Dish Drainer With Holder Kitchen Plate Organizer Next to Sink Stainless Dish Drying Rack', 'total' => 216.80, 'count' => 3, 'paid' => 2],
            ['name' => 'Display Rack Book Shelf Metal Shelf Multifunction Organizer Rack Living Room/Bedroom/Kitchen/Office', 'total' => 250.80, 'count' => 3, 'paid' => 2],
            ['name' => 'Slim Drawer Organizer Plastic Storage Cabinet Drawer Bathroom Movable Narrow Floor Stand Plastic Box', 'total' => 309.59, 'count' => 3, 'paid' => 2],
            ['name' => '【All Metal】Metal Storage Rack 3-6 Tier Adjustable Steel Shelves for Garage Warehouse Kitchen Storage', 'total' => 208.14, 'count' => 3, 'paid' => 2],
            ['name' => 'Curtainkevin striples plain rectangle new design pillow case 16*16 inches for home decoration', 'total' => 126.57, 'count' => 3, 'paid' => 2],
            ['name' => 'JAMAICAN JERK SEASONING 100GRAMS', 'total' => 145.03, 'count' => 3, 'paid' => 2],
            ['name' => 'Halloween Decoration Pumpkin Wizard Horror Atmosphere Lantern Role Playing Ghost Festival Decoration', 'total' => 84.91, 'count' => 3, 'paid' => 2],
            ['name' => 'CHIT 12L Shake Lid Trash Can Plastic Odor-Proof Garbage Can Saving Space for Kitchen Bathroom', 'total' => 79.24, 'count' => 3, 'paid' => 2],
            ['name' => 'Rotatable Toothbrush Holder Tableware Storage Rack Box Straws Spoon Knife Fork Storage Wall Mounted', 'total' => 53.12, 'count' => 3, 'paid' => 2],
            ['name' => 'Quick Dry Non Slip Bathroom Mat Absorbent Floor Rug Soft Comfortable Washable Bath Mat Free Shipping', 'total' => 70.57, 'count' => 3, 'paid' => 2],
            ['name' => '2026 New Model Sisal Pineapple Ring Rug waterproof Carpet living room Sisal Pineapple Ring Rug', 'total' => 468.67, 'count' => 3, 'paid' => 2],
            ['name' => 'Bathroom Foldable Walnut wood+Non-rust Aluminum Towel Rack Triangle Rack Tissue Box Toilet Holder', 'total' => 323.62, 'count' => 3, 'paid' => 2],
        ];
    }
}
