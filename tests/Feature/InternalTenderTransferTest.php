<?php

namespace Tests\Feature;

use App\Models\FinancialTransaction;
use App\Models\PaymentTender;
use App\Models\User;
use App\Services\DepositSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InternalTenderTransferTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/financial-transactions';

    private function setupTransfer(): array
    {
        $this->travelTo(now()->setDate(2026, 12, 18)->setTime(23, 40));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($user);
        $from = PaymentTender::create(['name' => 'GCash', 'is_active' => true]);
        $to = PaymentTender::create(['name' => 'Cash', 'is_active' => true]);
        $payload = [
            'type' => 'internal_transfer', 'amount' => '868.89', 'description' => 'Cash moved to lockbox',
            'transacted_at' => '2026-12-18T22:30', 'client_id' => (string) Str::uuid(),
            'payment_tender_id' => $from->id, 'destination_tender_id' => $to->id,
        ];

        return [$user, $from, $to, $payload];
    }

    public function test_transfer_updates_only_tender_balances_and_is_safe_to_retry(): void
    {
        [$user, $from, $to, $payload] = $this->setupTransfer();
        foreach ([[$from, '3880.31'], [$to, '2878.46']] as [$tender, $amount]) {
            FinancialTransaction::create([
                'type' => 'income_adjustment', 'description' => 'Previous funds', 'amount' => $amount,
                'payment_tender_id' => $tender->id, 'user_id' => $user->id, 'transacted_at' => now()->subDay(),
            ]);
        }

        $date = '?start_date=2026-12-18&end_date=2026-12-18';
        $endpoints = [
            self::PATH.'/periods'.$date, self::PATH.'/weekly-cash-flow'.$date, self::PATH.'/daily?days=2',
            '/api/v1/reports/daily-chart?days=2', '/api/v1/reports/ft-breakdown'.$date,
        ];
        $before = array_map(fn ($url) => $this->getJson($url)->assertOk()->json(), $endpoints);
        $response = $this->postJson(self::PATH, $payload)->assertCreated()
            ->assertJsonPath('entries.0.type', 'transfer_out')->assertJsonPath('entries.1.type', 'transfer_in');
        $this->postJson(self::PATH, $payload)->assertOk()->assertJsonPath('transfer_id', $payload['client_id']);
        $this->postJson(self::PATH, ['amount' => '1.00'] + $payload)->assertConflict();
        $this->assertDatabaseCount('financial_transactions', 4);

        $summary = $this->getJson(self::PATH.'/summary'.$date)->assertOk()->json();
        $this->assertEquals(6758.77, $summary['balance_as_of_end']);
        $this->assertEquals(0, $summary['net']);
        $this->assertEquals(0, $summary['income_adjustments']['total']);
        $this->assertEquals(0, $summary['expenses']['total']);
        $this->assertEquals(['Cash' => 3747.35, 'GCash' => 3011.42], array_column($summary['balance_by_tender'], 'balance', 'tender'));

        $ledger = $this->getJson(self::PATH.$date.'&type=internal_transfer')->assertOk()->assertJsonPath('total', 2)->json();
        foreach ($ledger['data'] as $entry) {
            $this->assertEquals(6758.77, $entry['financial_balance']);
        }

        foreach ($endpoints as $key => $url) {
            $this->assertSame($before[$key], $this->getJson($url)->assertOk()->json());
        }

        $snapshot = app(DepositSnapshot::class)->capture(now());
        $this->assertEquals(6758.77, $snapshot['running_balance']);
        $this->assertEquals(0, $snapshot['net_balance']);
        $this->assertEquals(3011.42, array_column($snapshot['balance_by_tender'], 'balance', 'id')[$from->id]);

        $outId = $response->json('entries.0.id');
        $this->patchJson(self::PATH.'/'.$outId, ['amount' => 10])->assertUnprocessable();
        $this->deleteJson(self::PATH.'/'.$outId)->assertUnprocessable();
        $this->deleteJson('/api/v1/payment-tenders/'.$from->id)->assertUnprocessable();
    }

    public function test_only_admins_can_transfer_between_two_distinct_active_tenders(): void
    {
        [, $from, $to, $payload] = $this->setupTransfer();
        $this->postJson(self::PATH, ['destination_tender_id' => $from->id] + $payload)->assertUnprocessable();
        $this->postJson(self::PATH, ['amount' => '1.001'] + $payload)->assertUnprocessable();
        $this->postJson(self::PATH, ['transacted_at' => '2026-12-19T00:01'] + $payload)->assertUnprocessable();
        $to->update(['is_active' => false]);
        $this->postJson(self::PATH, $payload)->assertUnprocessable();
        $auditor = User::factory()->create();
        $auditor->assignRole(Role::findOrCreate('auditor', 'web'));
        $this->actingAs($auditor)->postJson(self::PATH, $payload)->assertForbidden();
        $this->assertDatabaseCount('financial_transactions', 0);
    }
}
