<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\DraftHoldService;
use App\Services\FinalizationService;
use App\Services\ReturnService;
use App\Services\StockOperationService;
use App\Services\StockReceiptService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (app()->environment() !== 'testing.mysql' || DB::getDriverName() !== 'mysql') {
    fwrite(STDERR, "Refusing to run outside testing.mysql environment.\n");
    exit(2);
}

$dbName = DB::selectOne('SELECT DATABASE() as db')->db ?? null;
if ($dbName !== 'kelvin_toys_test') {
    fwrite(STDERR, "Refusing to run on database: {$dbName}\n");
    exit(2);
}

$rawInput = stream_get_contents(STDIN);
$job = json_decode((string) $rawInput, true, 512, JSON_THROW_ON_ERROR);

$readyFile = (string) $job['ready_file'];
$goFile = (string) $job['go_file'];
$scenario = (string) $job['scenario'];
$payload = (array) $job['payload'];

// Signal ready and wait on synchronized barrier (max 10s)
file_put_contents($readyFile, '1');
$deadline = microtime(true) + 10.0;
while (! file_exists($goFile)) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "Barrier timeout waiting for go signal.\n");
        exit(3);
    }
    usleep(500);
}

$actor = User::query()->findOrFail((int) $payload['actor_id']);

try {
    $result = match ($scenario) {
        'hold_line' => app(DraftHoldService::class)->setHoldLine(
            orderId: (int) $payload['order_id'],
            idempotencyKey: (string) $payload['idempotency_key'],
            data: [
                'version' => (int) $payload['expected_version'],
                'product_id' => (int) $payload['product_id'],
                'input_quantity' => (int) $payload['input_quantity'],
                'input_unit' => (string) $payload['input_unit'],
            ],
            actor: $actor,
        ),
        'finalize' => app(FinalizationService::class)->finalize(
            orderId: (int) $payload['order_id'],
            idempotencyKey: (string) $payload['idempotency_key'],
            data: [
                'expected_version' => (int) $payload['expected_version'],
                'preview_fingerprint' => (string) $payload['preview_fingerprint'],
                'discounts' => (array) ($payload['discounts'] ?? []),
                'payment' => (array) $payload['payment'],
                'acknowledge_below_cost' => (bool) ($payload['acknowledge_below_cost'] ?? false),
            ],
            actor: $actor,
        ),
        'restock' => app(StockReceiptService::class)->post(
            type: 'restock',
            idempotencyKey: (string) $payload['idempotency_key'],
            items: (array) $payload['items'],
            notes: 'Parallel restock',
            acknowledgeZeroCost: false,
            acknowledgeBelowCost: false,
            actor: $actor,
        ),
        'post_return' => app(ReturnService::class)->postReturn(
            saleId: (int) $payload['sale_id'],
            idempotencyKey: (string) $payload['idempotency_key'],
            previewFingerprint: (string) $payload['preview_fingerprint'],
            reason: 'Parallel return',
            notes: null,
            requestedItems: (array) $payload['items'],
            actor: $actor,
        ),
        'record_refund' => app(ReturnService::class)->recordRefund(
            returnId: (int) $payload['return_id'],
            idempotencyKey: (string) $payload['idempotency_key'],
            expectedVersion: (int) $payload['expected_version'],
            cashAmount: (string) $payload['cash_amount'],
            transferAmount: (string) $payload['transfer_amount'],
            transferReference: null,
            notes: 'Parallel refund',
            actor: $actor,
        ),
        'mark_unsellable' => app(StockOperationService::class)->executeConditionOperation(
            operationType: 'mark_unsellable',
            idempotencyKey: (string) $payload['idempotency_key'],
            data: (array) $payload['data'],
            actor: $actor,
        ),
        default => ['error' => ['code' => 'UNKNOWN_SCENARIO', 'status' => 400]],
    };

    $out = [
        'ok' => ! isset($result['error']),
        'error_code' => $result['error']['code'] ?? null,
        'error_status' => $result['error']['status'] ?? null,
        'idempotent_replay' => $result['idempotent_replay'] ?? false,
        'sale_id' => isset($result['sale']) ? $result['sale']->id : null,
        'return_id' => isset($result['sales_return']) ? $result['sales_return']->id : null,
        'receipt_id' => isset($result['receipt']) ? $result['receipt']->id : null,
    ];
    echo json_encode($out, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode([
        'ok' => false,
        'exception' => get_class($e),
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    exit(1);
}
