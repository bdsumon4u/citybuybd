<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class MultiSlaveForwardingTest extends TestCase
{
    use DatabaseTransactions;

    private string $secret = 'test-master-secret-123';

    protected function setUp(): void
    {
        parent::setUp();

        $settings = Settings::getSettings();
        if (! $settings) {
            $settings = new Settings;
        }
        $settings->forwarding_master_domain = null;
        $settings->forwarding_master_secret = $this->secret;
        $settings->save();
    }

    public function test_multiple_slaves_can_forward_same_slave_order_id_including_substring_domains(): void
    {
        $payloadA = [
            'slave_order_id' => 6602,
            'slave_domain' => 'eco-shopbd.com',
            'customer' => [
                'name' => 'Customer A',
                'phone' => '01871117650',
                'address' => 'Cumilla',
            ],
            'total' => 290,
            'items' => [
                [
                    'product_name' => '1 ps Jue Fish Oil Stain Cleaner',
                    'quantity' => 1,
                    'price' => 290,
                ],
            ],
        ];

        $responseA = $this->withHeader('X-Master-Secret', $this->secret)
            ->postJson('/api/forwarding/orders', $payloadA);

        $responseA->assertStatus(201)->assertJson(['success' => true]);
        $masterIdA = $responseA->json('master_id');

        // Substring-similar domain (shopbd.com is a substring of eco-shopbd.com)
        // with the exact same slave_order_id must create a separate master order.
        $payloadB = [
            'slave_order_id' => 6602,
            'slave_domain' => 'shopbd.com',
            'customer' => [
                'name' => 'Customer B',
                'phone' => '01761868606',
                'address' => 'Faridpur',
            ],
            'total' => 290,
            'items' => [
                [
                    'product_name' => '1 ps Jue Fish Oil Stain Cleaner',
                    'quantity' => 1,
                    'price' => 290,
                ],
            ],
        ];

        $responseB = $this->withHeader('X-Master-Secret', $this->secret)
            ->postJson('/api/forwarding/orders', $payloadB);

        $responseB->assertStatus(201)->assertJson(['success' => true]);
        $masterIdB = $responseB->json('master_id');

        $this->assertNotEquals($masterIdA, $masterIdB);

        // Re-forwarding from www.shopbd.com with same slave_order_id deduplicates to masterIdB
        $payloadBRetry = $payloadB;
        $payloadBRetry['slave_domain'] = 'https://www.shopbd.com/';

        $responseBRetry = $this->withHeader('X-Master-Secret', $this->secret)
            ->postJson('/api/forwarding/orders', $payloadBRetry);

        $responseBRetry->assertStatus(200)->assertJson([
            'success' => true,
            'master_id' => $masterIdB,
        ]);
    }

    public function test_receive_status_verifies_slave_domain_when_provided(): void
    {
        $order = new Order;
        $order->name = 'Test Customer';
        $order->phone = '01700000000';
        $order->status = Order::STATUS_PROCESSING;
        $order->slave_id = 6602;
        $order->slave_domain = 'cosmubd.com';
        $order->save();

        // Mismatched slave_domain must be rejected
        $badResponse = $this->withHeader('X-Master-Secret', $this->secret)
            ->postJson('/api/forwarding/status', [
                'master_id' => $order->id,
                'slave_order_id' => 6602,
                'slave_domain' => 'other-slave.com',
                'status' => 'cancel',
            ]);

        $badResponse->assertStatus(404);

        // Matching slave_domain succeeds
        $goodResponse = $this->withHeader('X-Master-Secret', $this->secret)
            ->postJson('/api/forwarding/status', [
                'master_id' => $order->id,
                'slave_order_id' => 6602,
                'slave_domain' => 'www.cosmubd.com',
                'status' => 'cancel',
            ]);

        $goodResponse->assertStatus(200)->assertJson(['success' => true]);
    }
}
