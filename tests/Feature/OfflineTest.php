<?php

namespace Tests\Feature;

use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineTest extends TestCase
{
    use RefreshDatabase;

    public function test_replaying_worker_operations_does_not_duplicate_work(): void
    {
        $worker = User::factory()->create(['role' => 'worker', 'is_active' => true]);
        Sanctum::actingAs($worker);
        $at = now()->subDay()->startOfSecond();
        $headers = fn () => ['X-Operation-Id' => (string) Str::uuid(), 'X-Operator-Id' => (string) $worker->id, 'X-Recorded-At' => $at->toISOString()];
        $key = $headers();
        $input = ['name' => 'Test', 'email' => 'test@example.org', 'phone' => '0700123456', 'shoe' => ['shoe_type' => 'Boots']];
        $client = $this->postJson('/api/clients', $input, $key)->assertCreated()->json();
        $this->postJson('/api/clients', $input, $key)->assertOk()->assertJsonPath('shoes.0.id', $client['shoes'][0]['id']);
        $key = $headers();
        $input = ['client_id' => $client['id'], 'sessions' => [[
            'tag_id' => Tag::first()->id, 'shoe_id' => $client['shoes'][0]['id'], 'unit_price' => 30000, 'service' => 'Wash',
        ]], 'deposit' => 5000];
        $order = $this->postJson('/api/orders', $input, $key)->assertCreated()->json();
        $session = $order['cleaning_sessions'][0]['id'];
        $this->postJson('/api/orders', $input, $key)->assertOk()->assertJsonPath('cleaning_sessions.0.id', $session);
        $reference = 'POS-'.strtoupper(substr($key['X-Operation-Id'], 0, 8));
        $this->getJson('/api/orders?search='.$reference)->assertOk()->assertJsonPath('data.0.id', $order['id']);
        $key = $headers();
        $url = '/api/orders/'.$order['id'].'/payments';
        $payment = ['amount' => 5000, 'method' => 'cash'];
        $this->postJson($url, $payment, $key)->assertCreated();
        $this->postJson($url, $payment, $key)->assertOk();
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseHas('payments', ['paid_at' => $at->toDateTimeString()]);
        $this->getJson('/api/offline')->assertOk()->assertJsonPath('orders.0.balance', 20000)->assertJsonPath('operator', $worker->id);
        $move = ['status' => 'cleaning', 'expected_status' => 'received'];
        $key = $headers();
        $url = "/api/cleaning-sessions/$session/status";
        $this->patchJson($url, $move, $key)->assertOk();
        $this->patchJson($url, $move, $key)->assertOk();
        $this->patchJson($url, $move, $headers())->assertConflict();
        Sanctum::actingAs(User::factory()->create(['is_active' => true]));
        $this->patchJson($url, $move, $key)->assertForbidden();
    }
}
