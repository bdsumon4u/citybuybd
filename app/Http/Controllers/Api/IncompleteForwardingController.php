<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IncompleteOrder;
use App\Services\IncompleteOrderForwardingService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class IncompleteForwardingController extends Controller
{
    public function receiveIncomplete(Request $request, IncompleteOrderForwardingService $forwarder): JsonResponse
    {
        if (! $forwarder->isValidSecret($request->header('X-Master-Secret'))) {
            Log::warning('Incomplete receive unauthorized', ['ip' => $request->ip()]);

            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'slave_order_id' => ['required', 'integer'],
            'slave_domain' => ['required', 'string'],
            'token' => ['nullable', 'string'],
            'user_id' => ['nullable', 'integer'],
            'ip_address' => ['nullable', 'string'],
            'name' => ['nullable', 'string'],
            'address' => ['nullable', 'string'],
            'phone' => ['nullable', 'string'],
            'utm_source' => ['nullable', 'string'],
            'utm_medium' => ['nullable', 'string'],
            'utm_campaign' => ['nullable', 'string'],
            'shipping_method_label' => ['nullable', 'string'],
            'shipping_amount' => ['nullable'],
            'sub_total' => ['nullable'],
            'total' => ['nullable'],
            'product_id' => ['nullable', 'integer'],
            'product_slug' => ['nullable', 'string'],
            'cart_snapshot' => ['nullable'],
            'status' => ['nullable', 'integer'],
            'completed_at' => ['nullable'],
            'cancellation_reason' => ['nullable', 'string'],
            'last_activity_at' => ['nullable'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $payload = $validator->validated();
        $rawDomain = trim((string) $payload['slave_domain']);
        $normalizedDomain = $this->normalizeDomain($rawDomain);
        $domainVariants = $this->domainVariants($rawDomain, $normalizedDomain);

        $settings = \App\Models\Settings::getSettings();
        $isMaster = $settings ? empty(trim((string) $settings->forwarding_master_domain)) : true;

        if (! $isMaster) {
            return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        $existing = IncompleteOrder::query()
            ->where('slave_id', $payload['slave_order_id'])
            ->whereIn('slave_domain', $domainVariants)
            ->first();

        $cartSnapshot = $payload['cart_snapshot'] ?? [];
        if (is_string($cartSnapshot)) {
            $decoded = json_decode($cartSnapshot, true);
            $cartSnapshot = is_array($decoded) ? $decoded : [];
        }

        $completedAt = $payload['completed_at'] ?? null;
        $lastActivityAt = $payload['last_activity_at'] ?? null;

        try {
            /** @var IncompleteOrder $incomplete */
            $incomplete = DB::transaction(function () use ($existing, $payload, $normalizedDomain, $cartSnapshot, $completedAt, $lastActivityAt) {
                $incomplete = $existing ?? new IncompleteOrder;

                $incomplete->token = $payload['token'] ?? $incomplete->token;
                $incomplete->user_id = $payload['user_id'] ?? $incomplete->user_id;
                $incomplete->ip_address = $payload['ip_address'] ?? $incomplete->ip_address;
                $incomplete->name = $payload['name'] ?? $incomplete->name;
                $incomplete->address = $payload['address'] ?? $incomplete->address;
                $incomplete->phone = $payload['phone'] ?? $incomplete->phone;
                $incomplete->utm_source = $payload['utm_source'] ?? $incomplete->utm_source;
                $incomplete->utm_medium = $payload['utm_medium'] ?? $incomplete->utm_medium;
                $incomplete->utm_campaign = $payload['utm_campaign'] ?? $incomplete->utm_campaign;
                $incomplete->shipping_method_label = $payload['shipping_method_label'] ?? $incomplete->shipping_method_label;
                $incomplete->shipping_amount = $payload['shipping_amount'] ?? $incomplete->shipping_amount;
                $incomplete->sub_total = $payload['sub_total'] ?? $incomplete->sub_total;
                $incomplete->total = $payload['total'] ?? $incomplete->total;
                $incomplete->product_id = $payload['product_id'] ?? $incomplete->product_id;
                $incomplete->product_slug = $payload['product_slug'] ?? $incomplete->product_slug;
                $incomplete->cart_snapshot = $cartSnapshot;
                $incomplete->status = $payload['status'] ?? $incomplete->status ?? 0;
                $incomplete->completed_at = $completedAt ? \Illuminate\Support\Carbon::parse($completedAt) : null;
                $incomplete->cancellation_reason = $payload['cancellation_reason'] ?? $incomplete->cancellation_reason;
                $incomplete->last_activity_at = $lastActivityAt ? \Illuminate\Support\Carbon::parse($lastActivityAt) : null;
                $incomplete->slave_id = $payload['slave_order_id'];
                $incomplete->slave_domain = $normalizedDomain;
                $incomplete->forwarding_status = IncompleteOrderForwardingService::STATUS_SUCCESS;
                $incomplete->forwarding_error = null;
                $incomplete->save();

                return $incomplete;
            });
        } catch (QueryException $e) {
            if ($this->isDuplicateKeyException($e)) {
                $existing = IncompleteOrder::query()
                    ->where('slave_id', $payload['slave_order_id'])
                    ->whereIn('slave_domain', $domainVariants)
                    ->first();

                if ($existing) {
                    return response()->json([
                        'success' => true,
                        'master_id' => $existing->id,
                    ], 200);
                }
            }

            throw $e;
        }

        return response()->json([
            'success' => true,
            'master_id' => $incomplete->id,
        ], $existing ? 200 : 201);
    }

    public function syncAction(Request $request, IncompleteOrderForwardingService $forwarder): JsonResponse
    {
        if (! $forwarder->isValidSecret($request->header('X-Master-Secret'))) {
            Log::warning('Incomplete sync unauthorized', ['ip' => $request->ip()]);

            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'action' => ['required', 'in:cancel,delete'],
            'master_id' => ['required', 'integer'],
            'slave_order_id' => ['required', 'integer'],
            'slave_domain' => ['nullable', 'string'],
            'cancellation_reason' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $payload = $validator->validated();
        $settings = \App\Models\Settings::getSettings();
        $isMaster = $settings ? empty(trim((string) $settings->forwarding_master_domain)) : true;

        if ($isMaster) {
            $order = IncompleteOrder::query()
                ->where('id', $payload['master_id'])
                ->where('slave_id', $payload['slave_order_id'])
                ->first();

            if ($order && ! empty($payload['slave_domain'])) {
                $incomingDomain = $this->normalizeDomain((string) $payload['slave_domain']);
                $storedDomain = $this->normalizeDomain((string) $order->slave_domain);
                if ($storedDomain !== $incomingDomain) {
                    $order = null;
                }
            }
        } else {
            $order = IncompleteOrder::query()
                ->where('id', $payload['slave_order_id'])
                ->where('master_id', $payload['master_id'])
                ->first();
        }

        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        if ($payload['action'] === 'delete') {
            $order->delete();

            return response()->json(['success' => true]);
        }

        $order->status = 1;
        $order->cancellation_reason = $payload['cancellation_reason'] ?? $order->cancellation_reason;
        $order->save();

        return response()->json(['success' => true]);
    }

    private function domainVariants(string $rawDomain, string $normalizedDomain): array
    {
        $rawTrimmed = rtrim(strtolower(trim($rawDomain)), '/');

        return array_values(array_unique(array_filter([
            $rawDomain,
            $rawTrimmed,
            $normalizedDomain,
            'www.'.$normalizedDomain,
            'https://'.$normalizedDomain,
            'http://'.$normalizedDomain,
            'https://www.'.$normalizedDomain,
            'http://www.'.$normalizedDomain,
        ])));
    }

    private function isDuplicateKeyException(QueryException $e): bool
    {
        $message = $e->getMessage();
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, 'UNIQUE constraint failed')
            || $driverCode === 1062;
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = trim($domain);
        $domain = preg_replace('~^https?://~i', '', $domain);
        $domain = explode('/', (string) $domain)[0];
        $domain = preg_replace('/:\d+$/', '', (string) $domain);
        $domain = preg_replace('/^www\./i', '', (string) $domain);

        return strtolower((string) $domain);
    }
}
