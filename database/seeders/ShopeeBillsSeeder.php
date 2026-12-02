<?php

namespace Database\Seeders;

use App\Models\Bill;
use App\Models\BillInstallment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Shopee SPayLater installment bills (imported 2026-12-02 from the structured export).
 *
 * One Bill per product (amount = the plan total = sum of its installments), with a BillInstallment per row
 * carrying its real due date and paid/unpaid status from the export. The bill is inactive once every installment
 * is paid. Full refresh: deletes category "Shopee" bills first, then re-inserts, so re-running matches the source
 * exactly. Runs from the matching migration, so `php artisan migrate` loads it on deploy — no Forge console.
 */
class ShopeeBillsSeeder extends Seeder
{
    private const CATEGORY = 'Shopee';

    public function run(): void
    {
        $ownerId = User::query()->orderBy('id')->value('id');

        DB::transaction(function () use ($ownerId) {
            // Clean refresh so the import mirrors the source and leaves no stale rows behind.
            Bill::where('category', self::CATEGORY)->delete();

            foreach ($this->data() as $row) {
                $installments = $row['installments'];
                $paidDues = array_values(array_filter(array_map(
                    fn ($i) => $i[3] ? $i[2] : null,
                    $installments,
                )));
                $unpaidDues = array_values(array_filter(array_map(
                    fn ($i) => $i[3] ? null : $i[2],
                    $installments,
                )));
                $allPaid = $unpaidDues === [];

                $bill = Bill::create([
                    'name'              => $row['name'],
                    'description'       => 'Shopee SPayLater installment (imported).',
                    'amount'            => $row['total'],
                    'frequency'         => 'monthly',
                    'due_date'          => $allPaid ? end($paidDues) : $unpaidDues[0],
                    'category'          => self::CATEGORY,
                    'is_active'         => !$allPaid,
                    'is_installment'    => true,
                    'installment_count' => $row['count'],
                    'last_paid_at'      => $paidDues === [] ? null : CarbonImmutable::parse(max($paidDues))->toDateTimeString(),
                    'user_id'           => $ownerId,
                ]);

                foreach ($installments as [$number, $amount, $due, $paid]) {
                    BillInstallment::create([
                        'bill_id'            => $bill->id,
                        'installment_number' => $number,
                        'amount'             => $amount,
                        'due_date'           => $due,
                        'paid_at'            => $paid ? CarbonImmutable::parse($due)->toDateTimeString() : null,
                    ]);
                }
            }
        });
    }

    /** @return list<array{name: string, count: int, total: float, installments: list<array{0:int,1:float,2:string,3:bool}>}> */
    private function data(): array
    {
        return [
            ['name' => 'JF Yellow Gas Griller Portable BBQ Grill & Roaster Stainless Steel Heavy Duty Outdoor Cooking Grill', 'count' => 3, 'total' => 3855.99, 'installments' => [[1, 1285.33, '2026-12-15', false], [2, 1285.33, '2027-01-15', false], [3, 1285.33, '2027-02-15', false]]],
            ['name' => 'Extra Long 600-2000 LED Christmas Lights Firecracker String Lights for Christmas Tree Decoration 31V Plug in Waterproof with Remote 8 Modes for Indoor Outdoor', 'count' => 3, 'total' => 821.76, 'installments' => [[1, 273.92, '2026-12-15', false], [2, 273.92, '2027-01-15', false], [3, 273.92, '2027-02-15', false]]],
            ['name' => 'PITSBIKE SNIPER 155/R15v3 /XSR155 OLD 48PINS V4 ECU(software USB)', 'count' => 3, 'total' => 3781.77, 'installments' => [[1, 1260.59, '2026-12-15', false], [2, 1260.59, '2027-01-15', false], [3, 1260.59, '2027-02-15', false]]],
            ['name' => 'Christmas Tree Topper Five-Pointed Glod Star Topper With Led Light Hollow Glittering Xmas Decor', 'count' => 3, 'total' => 229.74, 'installments' => [[1, 76.58, '2026-12-15', false], [2, 76.58, '2027-01-15', false], [3, 76.58, '2027-02-15', false]]],
            ['name' => 'blk cosmetics pocket minis full set', 'count' => 3, 'total' => 1401.57, 'installments' => [[1, 467.19, '2026-12-15', false], [2, 467.19, '2027-01-15', false], [3, 467.19, '2027-02-15', false]]],
            ['name' => '100PCS Nitrile Vinyl Blend Disposable Gloves | Blue & Black Variants | Durable, Comfortable & Latex-Free for Home & Professional Use', 'count' => 3, 'total' => 350.76, 'installments' => [[1, 116.92, '2026-12-15', false], [2, 116.92, '2027-01-15', false], [3, 116.92, '2027-02-15', false]]],
            ['name' => 'Rice Wrapper Paper Greaseproof Paper 1000pcs Food Wrapper Food Liner Non Stick for wings', 'count' => 3, 'total' => 433.14, 'installments' => [[1, 144.38, '2026-12-15', false], [2, 144.38, '2027-01-15', false], [3, 144.38, '2027-02-15', false]]],
            ['name' => '[FDA Approved] SKIN1004 Madagascar Centella Light Cleansing Oil 30ml (Cruelty-Free)', 'count' => 3, 'total' => 229.77, 'installments' => [[1, 76.59, '2026-12-15', false], [2, 76.59, '2027-01-15', false], [3, 76.59, '2027-02-15', false]]],
            ['name' => 'Native Rattan Wall Decor Set Stylish Nordic | Boho | Minimalist | SET', 'count' => 3, 'total' => 550.17, 'installments' => [[1, 183.39, '2026-12-15', false], [2, 183.39, '2027-01-15', false], [3, 183.39, '2027-02-15', false]]],
            ['name' => 'NEW! Garnier Super UV Cooling Gel SPF 50+ (30ML) with Vitamin C', 'count' => 3, 'total' => 649.59, 'installments' => [[1, 216.53, '2026-12-15', false], [2, 216.53, '2027-01-15', false], [3, 216.53, '2027-02-15', false]]],
            ['name' => 'Kusinamate Hickory BBQ Sauce 1.5kg', 'count' => 3, 'total' => 2134.35, 'installments' => [[1, 711.45, '2026-12-15', false], [2, 711.45, '2027-01-15', false], [3, 711.45, '2027-02-15', false]]],
            ['name' => 'Foldable Outdoor Camping Table & 2-8 People Portable Folding Chairs Set with Storage Bag for BBQ', 'count' => 3, 'total' => 6326.76, 'installments' => [[1, 2108.92, '2026-12-15', false], [2, 2108.92, '2027-01-15', false], [3, 2108.92, '2027-02-15', false]]],
            ['name' => 'JAMAICAN JERK SEASONING 100GRAMS', 'count' => 3, 'total' => 508.23, 'installments' => [[1, 169.41, '2026-12-15', false], [2, 169.41, '2027-01-15', false], [3, 169.41, '2027-02-15', false]]],
            ['name' => '100Pcs Clear PE Plastic Thickened Zipper Sealing Bags/Storage Bag for Food Candy Jewelry Packing', 'count' => 3, 'total' => 269.82, 'installments' => [[1, 89.94, '2026-12-15', false], [2, 89.94, '2027-01-15', false], [3, 89.94, '2027-02-15', false]]],
            ['name' => 'Dermorepubliq Exfoliating Glass Skin Set 2pcs Original (Serum + Toner) 5% Niacinamide + 7% Glycolic', 'count' => 3, 'total' => 514.23, 'installments' => [[1, 171.41, '2026-12-15', false], [2, 171.41, '2027-01-15', false], [3, 171.41, '2027-02-15', false]]],
            ['name' => 'Glade Automatic Spray Refill - Lavender & Vanilla Twin (252ml x 2)', 'count' => 3, 'total' => 609.69, 'installments' => [[1, 203.23, '2026-12-15', false], [2, 203.23, '2027-01-15', false], [3, 203.23, '2027-02-15', false]]],
            ['name' => '[Bundle of 2] Dove Glow Recharge Serum Body Wash', 'count' => 3, 'total' => 902.10, 'installments' => [[1, 300.70, '2026-12-15', false], [2, 300.70, '2027-01-15', false], [3, 300.70, '2027-02-15', false]]],
            ['name' => 'SnowCaps Gold L-Glutathione 500mg 30 Capsules', 'count' => 3, 'total' => 1276.08, 'installments' => [[1, 425.36, '2026-11-15', true], [2, 425.36, '2026-12-15', false], [3, 425.36, '2027-01-15', false]]],
            ['name' => 'Trash Bin Big Outdoor Sanitation Impact Resistant Garbage Can with Solid Wheel 30/50/100/120L', 'count' => 3, 'total' => 876.51, 'installments' => [[1, 292.17, '2026-11-15', true], [2, 292.17, '2026-12-15', false], [3, 292.17, '2027-01-15', false]]],
            ['name' => 'GranGuard Isopropyl Alcohol Solution Antiseptics & Disinfectant Only', 'count' => 3, 'total' => 239.64, 'installments' => [[1, 79.88, '2026-11-15', true], [2, 79.88, '2026-12-15', false], [3, 79.88, '2027-01-15', false]]],
            ['name' => 'Dr Shiba Healthy Wild Premium Salmon Oil for Dogs & Cats|Rich in Omega-3, EPA Fatty Acids & DHA', 'count' => 3, 'total' => 272.64, 'installments' => [[1, 90.88, '2026-11-15', true], [2, 90.88, '2026-12-15', false], [3, 90.88, '2027-01-15', false]]],
            ['name' => '500ml Refillable Alcohol Spray Bottle Hairdressing Spray Bottles High Pressure Empty Spray Bottle', 'count' => 3, 'total' => 97.29, 'installments' => [[1, 32.43, '2026-11-15', true], [2, 32.43, '2026-12-15', false], [3, 32.43, '2027-01-15', false]]],
            ['name' => '160L , 90L , 65L HEAVY DUTY STORAGE BOX PEARLWAVE WITH HANDLE AND WHEELS', 'count' => 3, 'total' => 383.64, 'installments' => [[1, 127.88, '2026-11-15', true], [2, 127.88, '2026-12-15', false], [3, 127.88, '2027-01-15', false]]],
            ['name' => 'Native Water Gallon Cover Slim Type Container', 'count' => 3, 'total' => 380.64, 'installments' => [[1, 126.88, '2026-11-15', true], [2, 126.88, '2026-12-15', false], [3, 126.88, '2027-01-15', false]]],
            ['name' => '1 Piece Jesus Last Supper Canvas Wall Art, Leonardo da Vinci Print, Christian Home Decor for Living Room & Dining Room', 'count' => 3, 'total' => 1017.99, 'installments' => [[1, 339.33, '2026-11-15', true], [2, 339.33, '2026-12-15', false], [3, 339.33, '2027-01-15', false]]],
            ['name' => 'ANGHEL 10 Liters Gallon Faucet Mineral Water Container Jug - 3 Colors Available', 'count' => 3, 'total' => 300.69, 'installments' => [[1, 100.23, '2026-11-15', true], [2, 100.23, '2026-12-15', false], [3, 100.23, '2027-01-15', false]]],
            ['name' => 'HELE Bedsheet | Plain Cotton | Full Garter Fitted Sheet + 2 Overlap Pillowcase - Brown Colors', 'count' => 3, 'total' => 588.06, 'installments' => [[1, 196.02, '2026-11-15', true], [2, 196.02, '2026-12-15', false], [3, 196.02, '2027-01-15', false]]],
            ['name' => '12pcs Male Pet Diaper Pack Belly Wrap for Dogs and Cats', 'count' => 3, 'total' => 276.69, 'installments' => [[1, 92.23, '2026-11-15', true], [2, 92.23, '2026-12-15', false], [3, 92.23, '2027-01-15', false]]],
            ['name' => '8pcs bottles wooden rack condiment sauce glass jar oil bottle kitchen organizer nordic', 'count' => 3, 'total' => 501.06, 'installments' => [[1, 167.02, '2026-11-15', true], [2, 167.02, '2026-12-15', false], [3, 167.02, '2027-01-15', false]]],
            ['name' => '【100pcs】Teppo Skewer BBQ Sticks Burger Skewers Kebab Stick Skewer Barbeque Disposable Fruit Kabob', 'count' => 3, 'total' => 375.69, 'installments' => [[1, 125.23, '2026-11-15', true], [2, 125.23, '2026-12-15', false], [3, 125.23, '2027-01-15', false]]],
            ['name' => '[Buy 1 Take 2 Expanded Pillow] Joyce & Diana Buy 1 take 2 US fiber Expanded Pillow', 'count' => 3, 'total' => 847.74, 'installments' => [[1, 282.58, '2026-11-15', true], [2, 282.58, '2026-12-15', false], [3, 282.58, '2027-01-15', false]]],
            ['name' => 'Seaways Bathroom Disinfect& Deodorize Cleaner 480g Toilet Bowl Cleaner Glass Watermark Remover', 'count' => 3, 'total' => 249.69, 'installments' => [[1, 83.23, '2026-11-15', true], [2, 83.23, '2026-12-15', false], [3, 83.23, '2027-01-15', false]]],
            ['name' => 'ALICE Onion And Garlic Organizer Rack Kitchen Vegetable Fruit Rack Multi-Funcational Storage Rack', 'count' => 3, 'total' => 484.05, 'installments' => [[1, 161.35, '2026-11-15', true], [2, 161.35, '2026-12-15', false], [3, 161.35, '2027-01-15', false]]],
            ['name' => 'GAS STOVE STAND for Single Burner Stove (668)', 'count' => 3, 'total' => 821.73, 'installments' => [[1, 273.91, '2026-11-15', true], [2, 273.91, '2026-12-15', false], [3, 273.91, '2027-01-15', false]]],
            ['name' => 'H&L Thick Trash Bag Biodegradable Trash bags Garbage bag white plastic bags Clear', 'count' => 3, 'total' => 360.69, 'installments' => [[1, 120.23, '2026-11-15', true], [2, 120.23, '2026-12-15', false], [3, 120.23, '2027-01-15', false]]],
            ['name' => '【Wooden Wall-Mounted Key Hanger Rack】6-Hook Design – Hanging Organizer Rack with Storage Basket, Wooden Shelf', 'count' => 3, 'total' => 364.68, 'installments' => [[1, 121.56, '2026-11-15', true], [2, 121.56, '2026-12-15', false], [3, 121.56, '2027-01-15', false]]],
            ['name' => '[B1T2 Throw Pillow] Joyce & Diana Buy 1 Take 2 US Fiber Premium Throw Pillow - 16x16', 'count' => 3, 'total' => 528.06, 'installments' => [[1, 176.02, '2026-11-15', true], [2, 176.02, '2026-12-15', false], [3, 176.02, '2027-01-15', false]]],
            ['name' => '【New】Gaabor Multi Wind Setting Table Fan. Fast Speed Fan With 5 Blades And Freely Adjustable Tilt.', 'count' => 3, 'total' => 1015.11, 'installments' => [[1, 338.37, '2026-11-15', true], [2, 338.37, '2026-12-15', false], [3, 338.37, '2027-01-15', false]]],
            ['name' => 'SJ Black Dish Drainer With Holder Kitchen Plate Organizer Next to Sink Stainless Dish Drying Rack', 'count' => 3, 'total' => 650.40, 'installments' => [[1, 216.80, '2026-11-15', true], [2, 216.80, '2026-12-15', false], [3, 216.80, '2027-01-15', false]]],
            ['name' => 'Display Rack Book Shelf Metal Shelf Multifunction Organizer Rack Living Room/Bedroom/Kitchen/Office', 'count' => 3, 'total' => 752.40, 'installments' => [[1, 250.80, '2026-11-15', true], [2, 250.80, '2026-12-15', false], [3, 250.80, '2027-01-15', false]]],
            ['name' => 'Slim Drawer Organizer Plastic Storage Cabinet Drawer Bathroom Movable Narrow Floor Stand Plastic Box', 'count' => 3, 'total' => 928.77, 'installments' => [[1, 309.59, '2026-11-15', true], [2, 309.59, '2026-12-15', false], [3, 309.59, '2027-01-15', false]]],
            ['name' => '【All Metal】Metal Storage Rack 3-6 Tier Adjustable Steel Shelves for Garage Warehouse Kitchen Storage', 'count' => 3, 'total' => 624.42, 'installments' => [[1, 208.14, '2026-11-15', true], [2, 208.14, '2026-12-15', false], [3, 208.14, '2027-01-15', false]]],
            ['name' => 'Curtainkevin striples plain rectangle new design pillow case 16*16 inches for home decoration', 'count' => 3, 'total' => 379.71, 'installments' => [[1, 126.57, '2026-11-15', true], [2, 126.57, '2026-12-15', false], [3, 126.57, '2027-01-15', false]]],
            ['name' => 'JAMAICAN JERK SEASONING 100GRAMS', 'count' => 3, 'total' => 435.09, 'installments' => [[1, 145.03, '2026-11-15', true], [2, 145.03, '2026-12-15', false], [3, 145.03, '2027-01-15', false]]],
            ['name' => 'Halloween Decoration Pumpkin Wizard Horror Atmosphere Lantern Role Playing Ghost Festival Decoration', 'count' => 3, 'total' => 254.73, 'installments' => [[1, 84.91, '2026-11-15', true], [2, 84.91, '2026-12-15', false], [3, 84.91, '2027-01-15', false]]],
            ['name' => 'CHIT 12L Shake Lid Trash Can Plastic Odor-Proof Garbage Can Saving Space for Kitchen Bathroom', 'count' => 3, 'total' => 237.72, 'installments' => [[1, 79.24, '2026-11-15', true], [2, 79.24, '2026-12-15', false], [3, 79.24, '2027-01-15', false]]],
            ['name' => 'Rotatable Toothbrush Holder Tableware Storage Rack Box Straws Spoon Knife Fork Storage Wall Mounted', 'count' => 3, 'total' => 159.36, 'installments' => [[1, 53.12, '2026-11-15', true], [2, 53.12, '2026-12-15', false], [3, 53.12, '2027-01-15', false]]],
            ['name' => 'Quick Dry Non Slip Bathroom Mat Absorbent Floor Rug Soft Comfortable Washable Bath Mat Free Shipping', 'count' => 3, 'total' => 211.71, 'installments' => [[1, 70.57, '2026-11-15', true], [2, 70.57, '2026-12-15', false], [3, 70.57, '2027-01-15', false]]],
            ['name' => '2026 New Model Sisal Pineapple Ring Rug waterproof Carpet living room Sisal Pineapple Ring Rug', 'count' => 3, 'total' => 1406.01, 'installments' => [[1, 468.67, '2026-11-15', true], [2, 468.67, '2026-12-15', false], [3, 468.67, '2027-01-15', false]]],
            ['name' => 'Bathroom Foldable Walnut wood+Non-rust Aluminum Towel Rack Triangle Rack Tissue Box Toilet Holder', 'count' => 3, 'total' => 970.86, 'installments' => [[1, 323.62, '2026-11-15', true], [2, 323.62, '2026-12-15', false], [3, 323.62, '2027-01-15', false]]],
            ['name' => '【2026 new style】Artificial Olive Tree Plant 4/5/6FT Big Size Fake Plants Indoor Home Decoration', 'count' => 3, 'total' => 1357.62, 'installments' => [[1, 452.54, '2026-11-15', true], [2, 452.54, '2026-12-15', false], [3, 452.54, '2027-01-15', false]]],
            ['name' => '(300 PCS) Chicken Box 1300cc Large Meal Box Big Box Brown Foil Coated', 'count' => 3, 'total' => 1198.38, 'installments' => [[1, 399.46, '2026-11-15', true], [2, 399.46, '2026-12-15', false], [3, 399.46, '2027-01-15', false]]],
            ['name' => '50pcs Hard Cups 90mm 16oz 22oz with optional Lid Cover', 'count' => 3, 'total' => 834.99, 'installments' => [[1, 278.33, '2026-11-15', true], [2, 278.33, '2026-12-15', false], [3, 278.33, '2027-01-15', false]]],
            ['name' => '(50 PCS) LB1 Lunch Box Take Out Inasal Box Ulam Box Silog Box Brown Foil Coated', 'count' => 3, 'total' => 996.99, 'installments' => [[1, 332.33, '2026-11-15', true], [2, 332.33, '2026-12-15', false], [3, 332.33, '2027-01-15', false]]],
            ['name' => 'Kusinamate Hickory BBQ Sauce 1.5kg', 'count' => 3, 'total' => 2462.25, 'installments' => [[1, 820.75, '2026-11-15', true], [2, 820.75, '2026-12-15', false], [3, 820.75, '2027-01-15', false]]],
            ['name' => '50pcs Kraft Paper Salad Bowl With Plastic Lid Biodegradable Disposable Paper Bowl Bento Lunch Box', 'count' => 3, 'total' => 1302.81, 'installments' => [[1, 434.27, '2026-11-15', true], [2, 434.27, '2026-12-15', false], [3, 434.27, '2027-01-15', false]]],
            ['name' => 'HB Jewelry AMORI Oval Bangle Watch For Women\'s Fashion Accessories W00027', 'count' => 3, 'total' => 975.03, 'installments' => [[1, 325.01, '2026-11-15', true], [2, 325.01, '2026-12-15', false], [3, 325.01, '2027-01-15', false]]],
            ['name' => '100PCS Gloves Disposable Vinyl Nitrile Blend Gloves Powder Free surgical gloves (FDA Approved)', 'count' => 3, 'total' => 245.82, 'installments' => [[1, 81.94, '2026-11-15', true], [2, 81.94, '2026-12-15', false], [3, 81.94, '2027-01-15', false]]],
            ['name' => 'Desk Mat Beige Extended Mouse Pad Keyboard Table Cover Waterproof for Gaming & Office', 'count' => 3, 'total' => 363.84, 'installments' => [[1, 121.28, '2026-11-15', true], [2, 121.28, '2026-12-15', false], [3, 121.28, '2027-01-15', false]]],
            ['name' => 'Aesthetic Wood Shoe Rack Entryway Bench TV Stand Rattan Cabinet Team Kahoy Minimalist Home Furniture', 'count' => 3, 'total' => 3556.29, 'installments' => [[1, 1185.43, '2026-10-15', true], [2, 1185.43, '2026-11-15', true], [3, 1185.43, '2026-12-15', false]]],
            ['name' => 'JAMAICAN JERK SEASONING 100GRAMS', 'count' => 3, 'total' => 757.20, 'installments' => [[1, 252.40, '2026-10-15', true], [2, 252.40, '2026-11-15', true], [3, 252.40, '2026-12-15', false]]],
            ['name' => 'SuperCandy Women\'s High-Waisted Fitted Bodycon Shorts Set with Inner Strap Tank Top and Long Sleeve', 'count' => 3, 'total' => 351.60, 'installments' => [[1, 117.20, '2026-10-15', true], [2, 117.20, '2026-11-15', true], [3, 117.20, '2026-12-15', false]]],
            ['name' => 'HODEKT Ceiling Fan With Light 42cm/52cm Remote Control 3 Color 3 Speed Smart Timer Detachable Blades', 'count' => 3, 'total' => 1016.85, 'installments' => [[1, 338.95, '2026-10-15', true], [2, 338.95, '2026-11-15', true], [3, 338.95, '2026-12-15', false]]],
            ['name' => 'Skizin Softgel Capsules 30 pcs', 'count' => 3, 'total' => 851.58, 'installments' => [[1, 283.86, '2026-10-15', true], [2, 283.86, '2026-11-15', true], [3, 283.86, '2026-12-15', false]]],
            ['name' => 'Heavy Duty BBQ Grill Cast Iron Barbeque for Grill Grates Parilya Rack Charcoal Fueled', 'count' => 3, 'total' => 1131.90, 'installments' => [[1, 377.30, '2026-10-15', true], [2, 377.30, '2026-11-15', true], [3, 377.30, '2026-12-15', false]]],
            ['name' => 'Under Desk Organizer Cable Socket Holder Cable Management File Folder Bunk Bed Organizer', 'count' => 3, 'total' => 286.68, 'installments' => [[1, 95.56, '2026-10-15', true], [2, 95.56, '2026-11-15', true], [3, 95.56, '2026-12-15', false]]],
            ['name' => 'MEYOU Gap Storage Cabinet Slim Drawer Organizer Storage Drawer Cabinet For Kitchen Cabinet Organizer', 'count' => 3, 'total' => 604.32, 'installments' => [[1, 201.44, '2026-10-15', true], [2, 201.44, '2026-11-15', true], [3, 201.44, '2026-12-15', false]]],
            ['name' => 'KEVE Stainless Bathroom Rack Organizer Corner Shelf Toilet Rack Cr Organizer Bathroom Decor and Accessories', 'count' => 3, 'total' => 378.63, 'installments' => [[1, 126.21, '2026-10-15', true], [2, 126.21, '2026-11-15', true], [3, 126.21, '2026-12-15', false]]],
            ['name' => '【BUY 1 TAKE 1】White Sheer Curtain 8ft for Window Elegant Lace Ring Curtain Aesthetic Living Room', 'count' => 3, 'total' => 963.60, 'installments' => [[1, 321.20, '2026-10-15', true], [2, 321.20, '2026-11-15', true], [3, 321.20, '2026-12-15', false]]],
            ['name' => 'Pendant Light Bohemian Rattan Chandelier ceiling light Dining Room Bar Counter Adjustable Drop Light', 'count' => 3, 'total' => 329.61, 'installments' => [[1, 109.87, '2026-10-15', true], [2, 109.87, '2026-11-15', true], [3, 109.87, '2026-12-15', false]]],
            ['name' => 'HOT DEALS Nordic Plastic Dining Chair Rattan Chair Home Stackable Chair Thickened Backrest PP Chair', 'count' => 3, 'total' => 2124.57, 'installments' => [[1, 708.19, '2026-10-15', true], [2, 708.19, '2026-11-15', true], [3, 708.19, '2026-12-15', false]]],
            ['name' => 'COD⚡Matibay na Wood Dining Table Classical Restaurant Table Home Furniture Heavy Duty Solid Wood', 'count' => 3, 'total' => 3211.50, 'installments' => [[1, 1070.50, '2026-10-15', true], [2, 1070.50, '2026-11-15', true], [3, 1070.50, '2026-12-15', false]]],
            ['name' => 'Computer Table Wooden Study Office Table Desk White Gaming Table UPSEN Dining Table COD', 'count' => 3, 'total' => 1295.25, 'installments' => [[1, 431.75, '2026-10-15', true], [2, 431.75, '2026-11-15', true], [3, 431.75, '2026-12-15', false]]],
            ['name' => 'Paradoxical Denim Mini Skort', 'count' => 3, 'total' => 650.34, 'installments' => [[1, 216.78, '2026-10-15', true], [2, 216.78, '2026-11-15', true], [3, 216.78, '2026-12-15', false]]],
            ['name' => '100/200PCS Sugarcane Paper Plate Disposable Heavy Duty Microwave Safe 7 9 10 Inch Party Plate', 'count' => 3, 'total' => 2491.29, 'installments' => [[1, 830.43, '2026-10-15', true], [2, 830.43, '2026-11-15', true], [3, 830.43, '2026-12-15', false]]],
            ['name' => 'Dove Hydration Boost Serum Body Wash', 'count' => 3, 'total' => 360.66, 'installments' => [[1, 120.22, '2026-10-15', true], [2, 120.22, '2026-11-15', true], [3, 120.22, '2026-12-15', false]]],
            ['name' => '(50 PCS) LB1 Lunch Box Take Out Inasal Box Ulam Box Silog Box Brown Foil Coated', 'count' => 3, 'total' => 978.60, 'installments' => [[1, 326.20, '2026-10-15', true], [2, 326.20, '2026-11-15', true], [3, 326.20, '2026-12-15', false]]],
            ['name' => '(300 PCS) Chicken Box 1300cc Large Meal Box Big Box Brown Foil Coated', 'count' => 3, 'total' => 1227.30, 'installments' => [[1, 409.10, '2026-10-15', true], [2, 409.10, '2026-11-15', true], [3, 409.10, '2026-12-15', false]]],
            ['name' => 'Paper Sauce Cup w/ Lid Mini Paper Bowl 1oz 50pcs', 'count' => 3, 'total' => 591.00, 'installments' => [[1, 197.00, '2026-10-15', true], [2, 197.00, '2026-11-15', true], [3, 197.00, '2026-12-15', false]]],
            ['name' => 'JAMAICAN JERK SEASONING 100GRAMS', 'count' => 3, 'total' => 855.75, 'installments' => [[1, 285.25, '2026-10-15', true], [2, 285.25, '2026-11-15', true], [3, 285.25, '2026-12-15', false]]],
            ['name' => '[BUNDLE OF 2] Vitasoy Plus Unsweetened Almond 1L', 'count' => 3, 'total' => 268.74, 'installments' => [[1, 89.58, '2026-10-15', true], [2, 89.58, '2026-11-15', true], [3, 89.58, '2026-12-15', false]]],
            ['name' => '100rolls 57mm x 40mm POS Thermal Paper for Thermal Printer local factory big stock wholesale price', 'count' => 3, 'total' => 650.52, 'installments' => [[1, 216.84, '2026-10-15', true], [2, 216.84, '2026-11-15', true], [3, 216.84, '2026-12-15', false]]],
            ['name' => 'Top Chef Instant Mashed Potato Mix 1kg', 'count' => 3, 'total' => 350.76, 'installments' => [[1, 116.92, '2026-10-15', true], [2, 116.92, '2026-11-15', true], [3, 116.92, '2026-12-15', false]]],
            ['name' => 'JAMAICAN JERK SEASONING 100GRAMS', 'count' => 3, 'total' => 284.76, 'installments' => [[1, 94.92, '2026-10-15', true], [2, 94.92, '2026-11-15', true], [3, 94.92, '2026-12-15', false]]],
            ['name' => 'Kusinamate Hickory BBQ Sauce 1.5kg', 'count' => 3, 'total' => 2164.23, 'installments' => [[1, 721.41, '2026-10-15', true], [2, 721.41, '2026-11-15', true], [3, 721.41, '2026-12-15', false]]],
            ['name' => 'Skizin Softgel Capsules 30 pcs', 'count' => 3, 'total' => 799.59, 'installments' => [[1, 266.53, '2026-10-15', true], [2, 266.53, '2026-11-15', true], [3, 266.53, '2026-12-15', false]]],
            ['name' => '100pcs / box disposable gloves Black vinyl nitrile Sterile Healthcare Food Grade Protection Waterpro', 'count' => 3, 'total' => 254.79, 'installments' => [[1, 84.93, '2026-10-15', true], [2, 84.93, '2026-11-15', true], [3, 84.93, '2026-12-15', false]]],
            ['name' => '(50 PCS) LB1 Lunch Box Take Out Inasal Box Ulam Box Silog Box Brown Foil Coated', 'count' => 3, 'total' => 929.07, 'installments' => [[1, 309.69, '2026-10-15', true], [2, 309.69, '2026-11-15', true], [3, 309.69, '2026-12-15', false]]],
            ['name' => '(300 PCS) Chicken Box 1300cc Large Meal Box Big Box Brown Foil Coated', 'count' => 3, 'total' => 1269.90, 'installments' => [[1, 423.30, '2026-10-15', true], [2, 423.30, '2026-11-15', true], [3, 423.30, '2026-12-15', false]]],
            ['name' => 'Benzac Benzoyl Peroxide Spots Treatment Gel 5% 15gm (Anti-Acne / Pimple Gel Cream)', 'count' => 3, 'total' => 433.23, 'installments' => [[1, 144.41, '2026-10-15', true], [2, 144.41, '2026-11-15', true], [3, 144.41, '2026-12-15', false]]],
            ['name' => 'Fujidenzo 6.5 cu.ft. HD Inverter 2-door No Frost INR-65HS (Dark Titanium)', 'count' => 12, 'total' => 19257.12, 'installments' => [[1, 1604.76, '2026-05-15', true], [2, 1604.76, '2026-06-15', true], [3, 1604.76, '2026-07-15', true], [4, 1604.76, '2026-08-15', true], [5, 1604.76, '2026-09-15', true], [6, 1604.76, '2026-10-15', true], [7, 1604.76, '2026-11-15', true], [8, 1604.76, '2026-12-15', false], [9, 1604.76, '2027-01-15', false], [10, 1604.76, '2027-02-15', false], [11, 1604.76, '2027-03-15', false], [12, 1604.76, '2027-04-15', false]]],
        ];
    }
}
