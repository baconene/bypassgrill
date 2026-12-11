<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phone B asks for a print, phone A (connected to the printer) prints it.
 * Pusher drops messages sent while phone A is offline, so phone A also
 * catches up from the queue, and claims each job so it prints only once.
 */
class PrintStationQueueTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->token = Str::random(80);
        DB::table('mobile_pos_tokens')->insert(['user_id' => $user->id, 'token_hash' => hash('sha256', $this->token), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function pos(string $method, string $uri, array $data = [])
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)->json($method, '/api/v1/mobile-pos'.$uri, $data);
    }

    private function order(): Order
    {
        $category = Category::create(['name' => 'Grill', 'slug' => 'grill-'.Str::random(4)]);
        $product = Product::create(['name' => 'Liempo', 'category_id' => $category->id, 'price' => 150, 'is_active' => true]);
        $res = $this->pos('POST', '/sync', ['orders' => [[
            'client_id' => (string) Str::uuid(),
            'order_type' => 'dine_in',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ]]])->assertOk();

        return Order::findOrFail($res->json('orders.0.order_id'));
    }

    private function job(Order $order, string $status = 'sent', ?\DateTimeInterface $at = null): PrintJob
    {
        $job = PrintJob::create(['order_id' => $order->id, 'trigger' => 'new_order', 'status' => $status, 'receipt_data' => ['order' => ['number' => (string) $order->id]], 'attempts' => 1]);
        if ($at) {
            $job->forceFill(['created_at' => $at])->save();
        }

        return $job;
    }

    public function test_pending_lists_only_recent_unprinted_requests(): void
    {
        $order = $this->order();
        $fresh = $this->job($order);
        $this->job($order, 'printed');
        $this->job($order, 'sent', now()->subMinutes(30));

        $res = $this->pos('GET', '/print-jobs/pending')->assertOk();

        $this->assertSame([$fresh->id], collect($res->json())->pluck('id')->all());
        $this->assertSame((string) $order->id, $res->json('0.receipt.order.number'));
    }

    public function test_a_request_can_be_claimed_only_once(): void
    {
        $job = $this->job($this->order());

        $this->pos('POST', "/print-jobs/{$job->id}/claim")->assertOk()->assertJson(['status' => 'printed']);
        $this->pos('POST', "/print-jobs/{$job->id}/claim")->assertStatus(409);

        $this->assertSame('printed', $job->fresh()->status);
        $this->assertNotNull($job->fresh()->printed_at);
        $this->assertSame([], $this->pos('GET', '/print-jobs/pending')->json());
    }

    public function test_a_stale_request_cannot_be_claimed(): void
    {
        $job = $this->job($this->order(), 'sent', now()->subMinutes(30));

        $this->pos('POST', "/print-jobs/{$job->id}/claim")->assertStatus(409);
    }

    public function test_a_failed_print_records_the_reason(): void
    {
        $job = $this->job($this->order());
        $this->pos('POST', "/print-jobs/{$job->id}/claim")->assertOk();

        $this->pos('POST', "/print-jobs/{$job->id}/failed", ['reason' => 'Paper out'])->assertOk();

        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame('Paper out', $job->fresh()->failed_reason);
    }

    public function test_the_queue_requires_a_mobile_token(): void
    {
        $this->getJson('/api/v1/mobile-pos/print-jobs/pending')->assertUnauthorized();
        $this->postJson('/api/v1/mobile-pos/print-jobs/1/claim')->assertUnauthorized();
    }

    public function test_print_request_from_another_phone_is_saved_with_an_id(): void
    {
        config(['broadcasting.connections.pusher.key' => null, 'broadcasting.beams.instance_id' => null]);
        $order = $this->order();

        // No delivery channel configured here, so the request reports failure,
        // but the job row exists (with an id the printer phone could claim).
        $this->pos('POST', "/orders/{$order->id}/print")->assertStatus(422);

        $job = PrintJob::where('order_id', $order->id)->sole();
        $this->assertSame('failed', $job->status);
    }
}
