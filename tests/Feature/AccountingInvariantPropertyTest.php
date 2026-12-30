<?php

namespace Tests\Feature;

use App\Http\Controllers\CustomerController;
use App\Support\SaleTax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

class AccountingInvariantPropertyTest extends TestCase
{
    use RefreshDatabase;

    private const COUNTED_STATUSES = ['posted', 'reversed'];

    /**
     * @return array<string, array{int}>
     */
    public static function endToEndSeedProvider(): array
    {
        return [
            'seed-101' => [101],
            'seed-202' => [202],
            'seed-303' => [303],
            'seed-404' => [404],
            'seed-505' => [505],
            'seed-606' => [606],
        ];
    }

    #[DataProvider('endToEndSeedProvider')]
    public function test_randomized_end_to_end_operations_preserve_accounting_invariants(int $seed): void
    {
        $rng = new Randomizer(new Mt19937($seed));
        $history = [];

        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji',
            'business_name' => 'Warung Properti '.$seed,
            'business_type' => 'grocery',
            'phone' => '081234567890',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));

        $tenantId = (string) DB::table('tenants')->value('id');
        $unitId = (string) DB::table('units')->value('id');

        $this->post(route('shifts.open'), ['opening_cash' => $rng->getInt(50000, 500000)])->assertRedirect(route('pos.index'));

        $productCount = $rng->getInt(2, 4);
        $variantIds = [];
        for ($i = 1; $i <= $productCount; $i++) {
            $price = $rng->getInt(5, 80) * 1000;
            $cost = (int) round($price * ($rng->getInt(35, 75) / 100));
            $trackStock = $i === 1 ? 1 : $rng->getInt(0, 1);
            $initialStock = $trackStock === 1 ? $rng->getInt(15, 60) : 0;

            $this->post(route('products.store'), [
                'name' => "Produk {$seed}-{$i}",
                'unit_id' => $unitId,
                'price' => $price,
                'cost_price' => $cost,
                'initial_stock' => $initialStock,
                'track_stock' => $trackStock,
            ])->assertSessionHasNoErrors();

            $variantIds[] = (string) DB::table('product_variants')->orderByDesc('created_at')->value('id');
        }
        $history[] = "setup products={$productCount}";
        $this->assertAllInvariants($tenantId, $seed, 0, $history);

        $this->post(route('customers.store'), ['name' => 'Pelanggan Limit', 'credit_limit' => 250000])->assertSessionHasNoErrors();
        $this->post(route('customers.store'), ['name' => 'Pelanggan Bebas', 'credit_limit' => null])->assertSessionHasNoErrors();
        $customerIds = DB::table('customers')->where('tenant_id', $tenantId)->pluck('id')->all();

        $this->post(route('purchasing.suppliers.store'), ['name' => 'Supplier Acak', 'payment_terms_days' => 14])->assertRedirect();
        $supplierId = (string) DB::table('suppliers')->where('tenant_id', $tenantId)->value('id');

        $this->post(route('employees.store'), [
            'name' => 'Karyawan Satu',
            'position' => 'Kasir',
            'base_salary' => $rng->getInt(20, 40) * 100000,
            'fixed_allowance' => $rng->getInt(1, 5) * 50000,
        ])->assertSessionHasNoErrors();

        $assetFunding = ['none', 'cash', 'bank_transfer', 'owner_equity'][$rng->getInt(0, 3)];
        $this->post(route('assets.store'), [
            'name' => 'Mesin Kasir',
            'category' => 'electronics',
            'purchase_date' => now()->startOfMonth()->subMonths($rng->getInt(1, 3))->toDateString(),
            'purchase_cost' => $rng->getInt(12, 60) * 100000,
            'useful_life_months' => 24,
            'salvage_value' => 0,
            'funding' => $assetFunding,
        ])->assertRedirect(route('assets.index'));
        $history[] = "setup asset funding={$assetFunding}";
        $this->assertAllInvariants($tenantId, $seed, 0, $history);

        $payrollPosted = false;
        $steps = 25;

        for ($step = 1; $step <= $steps; $step++) {
            $action = $rng->getInt(1, 13);
            $label = $this->executeRandomStep(
                $rng,
                $tenantId,
                $variantIds,
                $customerIds,
                $supplierId,
                $payrollPosted,
                $action,
            );
            $history[] = sprintf('#%d: %s', $step, $label);

            $this->assertJournalDebitEqualsCredit($tenantId, $seed, $step, $history);

            if ($step % 5 === 0) {
                $this->assertAllInvariants($tenantId, $seed, $step, $history);
            }
        }

        $this->assertAllInvariants($tenantId, $seed, $steps, $history);
    }

    public function test_random_multi_date_journal_batches_satisfy_all_accounting_invariants(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Properti',
            'business_name' => 'Usaha Batch Properti',
            'business_type' => 'grocery',
            'phone' => '081900000001',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));

        $tenantId = (string) DB::table('tenants')->value('id');
        $outletId = (string) DB::table('outlets')->where('tenant_id', $tenantId)->value('id');
        $userId = (string) DB::table('users')->orderByDesc('created_at')->value('id');

        $extraAccounts = [
            ['3010', 'Modal Pemilik', 'equity', 'credit'],
            ['3020', 'Prive Pemilik', 'equity', 'debit'],
            ['2030', 'Hutang PPN', 'liability', 'credit'],
            ['1510', 'Peralatan', 'asset', 'debit'],
            ['1590', 'Akumulasi Penyusutan', 'asset', 'credit'],
            ['6010', 'Gaji & upah', 'expense', 'debit'],
            ['6020', 'Sewa tempat', 'expense', 'debit'],
            ['6080', 'Beban penyusutan', 'expense', 'debit'],
        ];
        foreach ($extraAccounts as [$code, $name, $type, $normal]) {
            if (! DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', $code)->exists()) {
                DB::table('chart_of_accounts')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'code' => $code,
                    'name' => $name,
                    'account_type' => $type,
                    'normal_balance' => $normal,
                    'is_system' => true,
                    'allow_manual_posting' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $accountIds = DB::table('chart_of_accounts')
            ->where('tenant_id', $tenantId)
            ->pluck('id')
            ->all();

        $trials = 50;

        for ($trial = 1; $trial <= $trials; $trial++) {
            $seed = 1000 + $trial;
            $rng = new Randomizer(new Mt19937($seed));

            DB::beginTransaction();
            try {

                $today = Carbon::today('Asia/Jakarta');
                $minDate = $today->copy()->subDays(45);
                $entryCount = $rng->getInt(8, 22);
                $createdEntryIds = [];

                for ($e = 1; $e <= $entryCount; $e++) {
                    $entryDate = $minDate->copy()->addDays($rng->getInt(0, 45))->toDateString();
                    $entryId = (string) Str::uuid();
                    $debitCount = $rng->getInt(1, 3);
                    $creditCount = $rng->getInt(1, 3);

                    $debitAmounts = [];
                    $totalCents = 0;
                    for ($d = 0; $d < $debitCount; $d++) {
                        $cents = $rng->getInt(100, 5000000);
                        $debitAmounts[] = $cents;
                        $totalCents += $cents;
                    }

                    $creditAmounts = $this->splitCents($rng, $totalCents, $creditCount);

                    DB::table('journal_entries')->insert([
                        'id' => $entryId,
                        'tenant_id' => $tenantId,
                        'outlet_id' => $outletId,
                        'entry_number' => sprintf('PROP-%d-%03d', $trial, $e),
                        'entry_date' => $entryDate,
                        'status' => 'posted',
                        'description' => "Jurnal acak {$trial}-{$e}",
                        'source_type' => 'property_test',
                        'source_id' => $entryId,
                        'idempotency_key' => "prop:{$trial}:{$e}",
                        'posted_at' => now(),
                        'posted_by_user_id' => $userId,
                        'created_by_user_id' => $userId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    foreach ($debitAmounts as $cents) {
                        $accId = $accountIds[$rng->getInt(0, count($accountIds) - 1)];
                        DB::table('journal_lines')->insert([
                            'id' => (string) Str::uuid(),
                            'tenant_id' => $tenantId,
                            'journal_entry_id' => $entryId,
                            'account_id' => $accId,
                            'description' => 'Debit acak',
                            'debit' => round($cents / 100, 2),
                            'credit' => 0,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    foreach ($creditAmounts as $cents) {
                        $accId = $accountIds[$rng->getInt(0, count($accountIds) - 1)];
                        DB::table('journal_lines')->insert([
                            'id' => (string) Str::uuid(),
                            'tenant_id' => $tenantId,
                            'journal_entry_id' => $entryId,
                            'account_id' => $accId,
                            'description' => 'Kredit acak',
                            'debit' => 0,
                            'credit' => round($cents / 100, 2),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    $createdEntryIds[] = ['id' => $entryId, 'date' => $entryDate];
                }

                // Randomly reverse 0..3 entries with matching reversal entries, just like void flows.
                $reverseCount = min(count($createdEntryIds), $rng->getInt(0, 3));
                for ($r = 0; $r < $reverseCount; $r++) {
                    $target = $createdEntryIds[$rng->getInt(0, count($createdEntryIds) - 1)];
                    $orig = DB::table('journal_entries')->where('id', $target['id'])->first();
                    if (! $orig || $orig->status !== 'posted') {
                        continue;
                    }

                    DB::table('journal_entries')->where('id', $orig->id)->update(['status' => 'reversed', 'updated_at' => now()]);
                    $revId = (string) Str::uuid();
                    $revDate = $minDate->copy()->addDays($rng->getInt(0, 45))->toDateString();
                    if ($revDate < $orig->entry_date) {
                        $revDate = $orig->entry_date;
                    }

                    DB::table('journal_entries')->insert([
                        'id' => $revId,
                        'tenant_id' => $tenantId,
                        'outlet_id' => $outletId,
                        'entry_number' => 'RV-'.$orig->entry_number,
                        'entry_date' => $revDate,
                        'status' => 'posted',
                        'description' => 'Pembalik '.$orig->entry_number,
                        'source_type' => 'property_reversal',
                        'source_id' => $orig->id,
                        'reversal_of_entry_id' => $orig->id,
                        'idempotency_key' => "prop-rev:{$trial}:{$r}:{$orig->id}",
                        'posted_at' => now(),
                        'posted_by_user_id' => $userId,
                        'created_by_user_id' => $userId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $origLines = DB::table('journal_lines')->where('journal_entry_id', $orig->id)->get();
                    foreach ($origLines as $line) {
                        DB::table('journal_lines')->insert([
                            'id' => (string) Str::uuid(),
                            'tenant_id' => $tenantId,
                            'journal_entry_id' => $revId,
                            'account_id' => $line->account_id,
                            'description' => 'Pembalik: '.$line->description,
                            'debit' => $line->credit,
                            'credit' => $line->debit,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }

                $midDate = $minDate->copy()->addDays($rng->getInt(5, 40))->toDateString();
                $nextDay = Carbon::parse($midDate)->addDay()->toDateString();
                $todayStr = $today->toDateString();
                $minStr = $minDate->toDateString();

                $context = ["trial={$trial}", "seed={$seed}", "entries={$entryCount}", "mid={$midDate}"];
                $this->assertAllInvariants($tenantId, $seed, $trial, $context);

                // Point-in-time balance sheet at random intermediate date must also balance.
                $midBs = $this->get(route('reports.balance-sheet', ['as_of' => $midDate]))->assertOk();
                $midBs->assertDontSee('Neraca tidak seimbang');
                $this->assertEqualsWithDelta(
                    0.0,
                    (float) $midBs->viewData('difference'),
                    0.01,
                    "Neraca tengah periode tidak seimbang (trial={$trial}, seed={$seed}, as_of={$midDate})."
                );

                // Additive property of Profit & Loss across disjoint date intervals.
                $plFull = $this->get(route('reports.profit-loss', ['from' => $minStr, 'to' => $todayStr]))->assertOk();
                $plFirst = $this->get(route('reports.profit-loss', ['from' => $minStr, 'to' => $midDate]))->assertOk();
                $plSecond = $this->get(route('reports.profit-loss', ['from' => $nextDay, 'to' => $todayStr]))->assertOk();

                $this->assertEqualsWithDelta(
                    (float) $plFull->viewData('netProfit'),
                    (float) $plFirst->viewData('netProfit') + (float) $plSecond->viewData('netProfit'),
                    0.02,
                    "Laba rugi tidak aditif antar sub-periode (trial={$trial}, seed={$seed})."
                );
            } finally {
                DB::rollBack();
            }
        }
    }

    /**
     * @param  array<int, string>  $variantIds
     * @param  array<int, string>  $customerIds
     */
    private function executeRandomStep(
        Randomizer $rng,
        string $tenantId,
        array $variantIds,
        array $customerIds,
        string $supplierId,
        bool &$payrollPosted,
        int $action,
    ): string {
        $today = now()->toDateString();

        return match ($action) {
            1 => $this->stepEquity($rng, $today),
            2 => $this->stepToggleTax($rng, $tenantId),
            3, 4 => $this->stepPosCheckout($rng, $tenantId, $variantIds, $customerIds),
            5 => $this->stepCollectCreditPayment($rng, $tenantId),
            6 => $this->stepSaleReturn($rng, $tenantId),
            7 => $this->stepVoidOrReplaceSale($rng, $tenantId),
            8 => $this->stepExpense($rng, $tenantId),
            9 => $this->stepPurchasing($rng, $tenantId, $variantIds, $supplierId),
            10 => $this->stepStockCount($rng, $tenantId, $variantIds),
            11 => $this->stepAssetDepreciation($today),
            12 => $this->stepPayroll($rng, $payrollPosted),
            13 => $this->stepManualJournalOrVatPay($rng, $tenantId, $today),
            default => 'noop',
        };
    }

    private function stepEquity(Randomizer $rng, string $today): string
    {
        $kind = $rng->getInt(0, 1) === 0 ? 'capital' : 'draw';
        $method = $rng->getInt(0, 1) === 0 ? 'cash' : 'bank_transfer';
        $amount = round($rng->getInt(10000, 2000000) + ($rng->getInt(0, 99) / 100), 2);

        $this->post(route('reports.equity.store'), [
            'kind' => $kind,
            'method' => $method,
            'amount' => $amount,
            'entry_date' => $today,
        ])->assertRedirect();

        return "equity {$kind} {$method} {$amount}";
    }

    private function stepToggleTax(Randomizer $rng, string $tenantId): string
    {
        $modeChoice = $rng->getInt(0, 2);
        $settings = match ($modeChoice) {
            0 => ['ppn_enabled' => false],
            1 => ['ppn_enabled' => true, 'ppn_rate' => 11, 'ppn_mode' => 'exclusive'],
            default => ['ppn_enabled' => true, 'ppn_rate' => 12, 'ppn_mode' => 'inclusive'],
        };

        DB::table('tenants')->where('id', $tenantId)->update(['settings' => json_encode($settings)]);

        return 'tax mode='.(string) ($settings['ppn_mode'] ?? 'off');
    }

    /**
     * @param  array<int, string>  $variantIds
     * @param  array<int, string>  $customerIds
     */
    private function stepPosCheckout(Randomizer $rng, string $tenantId, array $variantIds, array $customerIds): string
    {
        $outletId = (string) DB::table('outlets')->where('tenant_id', $tenantId)->value('id');
        $picked = [];
        $itemCount = $rng->getInt(1, min(3, count($variantIds)));

        $shuffled = $variantIds;
        $rng->shuffleArray($shuffled);

        $subtotal = 0.0;
        foreach ($shuffled as $variantId) {
            if (count($picked) >= $itemCount) {
                break;
            }
            $variant = DB::table('product_variants')
                ->join('products', 'products.id', '=', 'product_variants.product_id')
                ->where('product_variants.id', $variantId)
                ->select('product_variants.id', 'products.track_stock', 'products.base_unit_id')
                ->first();
            if (! $variant) {
                continue;
            }
            $price = (float) DB::table('product_prices')
                ->where('tenant_id', $tenantId)
                ->where('product_variant_id', $variantId)
                ->where('unit_id', $variant->base_unit_id)
                ->value('price');
            if ($price <= 0) {
                continue;
            }

            $qty = $rng->getInt(1, 3);
            if ($variant->track_stock) {
                $onHand = (float) DB::table('stock_balances')
                    ->where('tenant_id', $tenantId)
                    ->where('outlet_id', $outletId)
                    ->where('product_variant_id', $variantId)
                    ->value('quantity_on_hand');
                if ($onHand < 1) {
                    continue;
                }
                $qty = min($qty, (int) floor($onHand));
                if ($qty < 1) {
                    continue;
                }
            }

            $picked[] = ['variant_id' => $variantId, 'quantity' => $qty];
            $subtotal += round($qty * $price, 2);
        }

        if ($picked === []) {
            return 'pos.checkout skipped (no stock)';
        }

        $subtotal = round($subtotal, 2);
        $discount = $rng->getInt(0, 1) === 1 && $subtotal > 2000
            ? round($subtotal * ($rng->getInt(5, 20) / 100), 2)
            : 0.0;

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        $tax = SaleTax::compute(SaleTax::settings($tenant), round($subtotal - $discount, 2));
        $grandTotal = $tax['total'];
        if ($grandTotal <= 0) {
            return 'pos.checkout skipped (zero total)';
        }

        $customerId = $rng->getInt(0, 1) === 1 ? $customerIds[$rng->getInt(0, count($customerIds) - 1)] : null;
        $methods = ['cash', 'bank_transfer', 'qris_external'];
        $useSplit = $grandTotal >= 2000 && $rng->getInt(0, 1) === 1;

        $payments = [];
        if ($useSplit) {
            $firstMethod = $methods[$rng->getInt(0, 2)];
            $secondMethod = $customerId && $rng->getInt(0, 1) === 1 ? 'credit' : $methods[$rng->getInt(0, 2)];
            if ($secondMethod === 'credit') {
                $customer = DB::table('customers')->where('id', $customerId)->first();
                $outstanding = CustomerController::outstandingFor($tenantId, $customerId);
                if ($customer->credit_limit !== null && $outstanding + round($grandTotal * 0.4, 2) > (float) $customer->credit_limit) {
                    $secondMethod = $methods[$rng->getInt(0, 2)];
                }
            }
            $firstAmount = round($grandTotal * ($rng->getInt(30, 70) / 100), 2);
            $secondAmount = round($grandTotal - $firstAmount, 2);
            if ($firstAmount > 0 && $secondAmount > 0) {
                $payments = [
                    ['method' => $firstMethod, 'amount' => $firstAmount],
                    ['method' => $secondMethod, 'amount' => $secondAmount],
                ];
            }
        }

        if ($payments === []) {
            $method = $methods[$rng->getInt(0, 2)];
            if ($customerId && $rng->getInt(0, 3) === 0) {
                $customer = DB::table('customers')->where('id', $customerId)->first();
                $outstanding = CustomerController::outstandingFor($tenantId, $customerId);
                if ($customer->credit_limit === null || $outstanding + $grandTotal <= (float) $customer->credit_limit) {
                    $method = 'credit';
                }
            }
            $payments = [['method' => $method, 'amount' => $grandTotal]];
        }

        $cashAmount = collect($payments)->where('method', 'cash')->sum('amount');

        $this->post(route('pos.checkout'), [
            'client_transaction_id' => (string) Str::uuid(),
            'customer_id' => $customerId,
            'discount' => $discount,
            'items' => $picked,
            'payments' => $payments,
            'cash_received' => $cashAmount > 0 ? $cashAmount + $rng->getInt(0, 10000) : 0,
        ])->assertSessionHasNoErrors();

        return "pos.checkout total={$grandTotal} discount={$discount}";
    }

    private function stepCollectCreditPayment(Randomizer $rng, string $tenantId): string
    {
        $creditSale = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['completed', 'partially_returned'])
            ->whereRaw('(grand_total - returned_total - paid_total) > 0.01')
            ->inRandomOrder()
            ->first();

        if (! $creditSale) {
            return 'collect_credit skipped (none)';
        }

        $due = round((float) $creditSale->grand_total - (float) $creditSale->returned_total - (float) $creditSale->paid_total, 2);
        $pay = $rng->getInt(0, 1) === 0 ? $due : max(1.0, round($due * ($rng->getInt(20, 80) / 100), 2));
        $pay = min($due, $pay);
        $method = ['cash', 'bank_transfer', 'qris_external'][$rng->getInt(0, 2)];

        $this->post(route('sales.payments.store', $creditSale->id), [
            'method' => $method,
            'amount' => $pay,
        ])->assertSessionHasNoErrors();

        return "collect_credit {$method} {$pay}";
    }

    private function stepSaleReturn(Randomizer $rng, string $tenantId): string
    {
        $sale = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->get()
            ->first();

        if (! $sale) {
            return 'sale_return skipped (no sale)';
        }

        $returnedByItem = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->where('sale_returns.tenant_id', $tenantId)
            ->where('sale_returns.sale_id', $sale->id)
            ->where('sale_returns.status', 'completed')
            ->groupBy('sale_return_items.sale_item_id')
            ->selectRaw('sale_return_items.sale_item_id, SUM(sale_return_items.quantity) as qty')
            ->pluck('qty', 'sale_item_id');

        $items = DB::table('sale_items')->where('sale_id', $sale->id)->get();
        $payloadItems = [];
        foreach ($items as $item) {
            $remaining = round((float) $item->quantity - (float) ($returnedByItem[$item->id] ?? 0), 4);
            if ($remaining < 1) {
                continue;
            }
            $returnQty = $rng->getInt(1, (int) floor($remaining));
            $payloadItems[$item->id] = [
                'quantity' => $returnQty,
                'condition' => $rng->getInt(0, 1) === 0 ? 'good' : 'damaged',
            ];
            break;
        }

        if ($payloadItems === []) {
            return 'sale_return skipped (nothing returnable)';
        }

        $method = ['cash', 'bank_transfer', 'qris_external'][$rng->getInt(0, 2)];
        $this->post(route('sales.return.store', $sale->id), [
            'reason' => 'Retur acak properti',
            'refund_method' => $method,
            'items' => $payloadItems,
        ])->assertSessionHasNoErrors();

        return "sale_return method={$method}";
    }

    private function stepVoidOrReplaceSale(Randomizer $rng, string $tenantId): string
    {
        $sale = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->where('returned_total', '<=', 0)
            ->first();

        if (! $sale) {
            return 'void_or_replace skipped (none)';
        }

        if ($rng->getInt(0, 1) === 0) {
            $this->post(route('sales.void', $sale->id), [
                'reason' => 'Pembatalan uji properti acak',
            ])->assertSessionHasNoErrors();

            return "sales.void {$sale->sale_number}";
        }

        $saleItems = DB::table('sale_items')->where('sale_id', $sale->id)->get();
        $outletId = (string) DB::table('outlets')->where('tenant_id', $tenantId)->value('id');
        $replaceItems = [];
        $subtotal = 0.0;
        foreach ($saleItems as $item) {
            $product = DB::table('products')->where('id', $item->product_id)->first();
            $newQty = (float) $item->quantity + 1;
            if ($product && $product->track_stock) {
                $onHand = (float) DB::table('stock_balances')
                    ->where('tenant_id', $tenantId)
                    ->where('outlet_id', $outletId)
                    ->where('product_variant_id', $item->product_variant_id)
                    ->value('quantity_on_hand');
                if ($onHand + (float) $item->quantity < $newQty) {
                    $newQty = (float) $item->quantity;
                }
            }
            $replaceItems[$item->id] = ['sale_item_id' => $item->id, 'quantity' => $newQty];
            $subtotal += round($newQty * (float) $item->unit_price, 2);
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        $total = SaleTax::compute(SaleTax::settings($tenant), round($subtotal - (float) $sale->discount_total, 2))['total'];
        $method = $rng->getInt(0, 1) === 0 ? 'cash' : 'bank_transfer';

        $this->from(route('sales.show', $sale->id))->put(route('sales.replace', $sale->id), [
            'items' => $replaceItems,
            'method' => $method,
            'cash_received' => $method === 'cash' ? $total + 5000 : 0,
        ])->assertSessionHasNoErrors();

        return "sales.replace {$sale->sale_number} {$method}";
    }

    private function stepExpense(Randomizer $rng, string $tenantId): string
    {
        if ($rng->getInt(0, 3) === 0) {
            $posted = DB::table('expenses')
                ->where('tenant_id', $tenantId)
                ->where('status', 'posted')
                ->first();
            if ($posted) {
                $this->post(route('expenses.void', $posted->id), ['reason' => 'Void beban acak'])->assertRedirect();

                return "expenses.void {$posted->expense_number}";
            }
        }

        $categories = ['6020', '6030', '6040', '6050', '6060'];
        $category = $categories[$rng->getInt(0, count($categories) - 1)];
        $method = $rng->getInt(0, 1) === 0 ? 'cash' : 'bank_transfer';
        $amount = round($rng->getInt(5000, 300000) + ($rng->getInt(0, 99) / 100), 2);
        $spentAt = now()->subDays($rng->getInt(0, 15))->toDateString();

        $this->post(route('expenses.store'), [
            'category' => $category,
            'amount' => $amount,
            'method' => $method,
            'spent_at' => $spentAt,
            'payee' => 'Vendor Acak',
        ])->assertRedirect();

        return "expenses.store {$category} {$method} {$amount}";
    }

    /**
     * @param  array<int, string>  $variantIds
     */
    private function stepPurchasing(Randomizer $rng, string $tenantId, array $variantIds, string $supplierId): string
    {
        $trackedVariantId = DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereIn('product_variants.id', $variantIds)
            ->where('products.track_stock', true)
            ->value('product_variants.id');

        if (! $trackedVariantId) {
            return 'purchasing skipped (no tracked variant)';
        }

        $qty = $rng->getInt(4, 15);
        $unitCost = $rng->getInt(3, 40) * 1000;

        $this->post(route('purchasing.store'), [
            'supplier_id' => $supplierId,
            'items' => [['variant_id' => $trackedVariantId, 'quantity' => $qty, 'unit_cost' => $unitCost]],
        ])->assertRedirect();

        $order = DB::table('purchase_orders')
            ->where('tenant_id', $tenantId)
            ->where('status', 'draft')
            ->orderByDesc('created_at')
            ->first();
        $this->assertNotNull($order, 'The just-created purchase order should remain a draft before approval.');
        $this->post(route('purchasing.approve', $order->id))->assertRedirect();

        $poItem = DB::table('purchase_order_items')->where('purchase_order_id', $order->id)->first();
        $receiveQty = $rng->getInt(2, $qty);
        $this->post(route('purchasing.receive', $order->id), [
            'quantities' => [$poItem->id => $receiveQty],
        ])->assertRedirect();

        $bill = DB::table('supplier_bills')->where('tenant_id', $tenantId)->orderByDesc('created_at')->first();
        $payMethod = $rng->getInt(0, 1) === 0 ? 'cash' : 'bank_transfer';
        $payAmount = $rng->getInt(0, 1) === 0
            ? (float) $bill->balance_due
            : round((float) $bill->balance_due * ($rng->getInt(30, 80) / 100), 2);

        if ($payAmount > 0) {
            $this->post(route('purchasing.pay', $bill->id), [
                'method' => $payMethod,
                'amount' => $payAmount,
            ])->assertRedirect();
        }

        // Occasionally return 1 unit from the received bill if stock allows.
        if ($receiveQty >= 2 && $rng->getInt(0, 1) === 1) {
            $billItem = DB::table('supplier_bill_items')->where('supplier_bill_id', $bill->id)->first();
            $this->post(route('purchasing.return.store', $bill->id), [
                'quantities' => [$billItem->id => 1],
                'reason' => 'Retur pembelian acak',
            ])->assertRedirect();

            $return = DB::table('purchase_returns')->where('tenant_id', $tenantId)->orderByDesc('created_at')->first();
            if ($return && (float) $return->refund_due > 0) {
                $this->post(route('purchasing.return.refund', $return->id), [
                    'method' => 'cash',
                    'amount' => (float) $return->refund_due,
                ])->assertRedirect();
            }
        }

        return "purchasing qty={$receiveQty} cost={$unitCost}";
    }

    /**
     * @param  array<int, string>  $variantIds
     */
    private function stepStockCount(Randomizer $rng, string $tenantId, array $variantIds): string
    {
        $outletId = (string) DB::table('outlets')->where('tenant_id', $tenantId)->value('id');
        $tracked = DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereIn('product_variants.id', $variantIds)
            ->where('products.track_stock', true)
            ->value('product_variants.id');

        if (! $tracked) {
            return 'stock_count skipped';
        }

        $onHand = (float) DB::table('stock_balances')
            ->where('tenant_id', $tenantId)
            ->where('outlet_id', $outletId)
            ->where('product_variant_id', $tracked)
            ->value('quantity_on_hand');

        $delta = $rng->getInt(-2, 3);
        $counted = max(0, (int) floor($onHand) + $delta);

        $this->post(route('stock-counts.store'), [
            'counted' => [$tracked => $counted],
        ])->assertSessionHasNoErrors();

        $countId = (string) DB::table('stock_counts')->where('tenant_id', $tenantId)->where('status', 'submitted')->value('id');
        if ($countId !== '') {
            $this->post(route('stock-counts.approve', $countId))->assertSessionHasNoErrors();
        }

        return "stock_count counted={$counted}";
    }

    private function stepAssetDepreciation(string $today): string
    {
        $period = Carbon::parse($today)->format('Y-m');
        $this->post(route('assets.depreciation.store'), ['period' => $period])->assertRedirect();

        return "depreciation {$period}";
    }

    private function stepPayroll(Randomizer $rng, bool &$payrollPosted): string
    {
        if ($payrollPosted) {
            return 'payroll skipped (already posted)';
        }

        $period = now()->format('Y-m');
        $this->post(route('payroll.store'), ['period' => $period])->assertSessionHasNoErrors();
        $run = DB::table('payroll_runs')->orderByDesc('created_at')->first();
        $items = DB::table('payroll_items')->where('payroll_run_id', $run->id)->get();

        $payload = [];
        foreach ($items as $item) {
            $payload[$item->id] = [
                'bonus' => $rng->getInt(0, 5) * 25000,
                'deduction' => $rng->getInt(0, 2) * 25000,
            ];
        }
        $this->put(route('payroll.items.update', $run->id), ['items' => $payload])->assertSessionHasNoErrors();
        $this->post(route('payroll.post', $run->id))->assertSessionHasNoErrors();
        $method = $rng->getInt(0, 1) === 0 ? 'cash' : 'bank_transfer';
        $this->post(route('payroll.pay', $run->id), ['method' => $method])->assertSessionHasNoErrors();

        $payrollPosted = true;

        return "payroll {$period} {$method}";
    }

    private function stepManualJournalOrVatPay(Randomizer $rng, string $tenantId, string $today): string
    {
        $vatAccountId = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', '2030')->value('id');
        if ($vatAccountId && $rng->getInt(0, 1) === 0) {
            $vatBalance = (float) DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_lines.tenant_id', $tenantId)
                ->where('journal_lines.account_id', $vatAccountId)
                ->whereIn('journal_entries.status', self::COUNTED_STATUSES)
                ->selectRaw('COALESCE(SUM(journal_lines.credit - journal_lines.debit), 0) as balance')
                ->value('balance');

            if ($vatBalance >= 100) {
                $pay = round($vatBalance * ($rng->getInt(25, 100) / 100), 2);
                $method = $rng->getInt(0, 1) === 0 ? 'cash' : 'bank_transfer';
                $this->post(route('reports.ppn.pay'), [
                    'amount' => $pay,
                    'method' => $method,
                    'paid_on' => $today,
                ])->assertSessionHasNoErrors();

                return "ppn.pay {$method} {$pay}";
            }
        }

        $postable = DB::table('chart_of_accounts')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereNotIn('code', ['1100', '1200', '2010'])
            ->pluck('id')
            ->all();

        if (count($postable) < 2) {
            return 'manual_journal skipped';
        }

        $totalCents = $rng->getInt(1000, 500000);
        $debitCents = $this->splitCents($rng, $totalCents, $rng->getInt(1, 2));
        $creditCents = $this->splitCents($rng, $totalCents, $rng->getInt(1, 2));

        $lines = [];
        foreach ($debitCents as $cents) {
            $lines[] = [
                'account_id' => $postable[$rng->getInt(0, count($postable) - 1)],
                'debit' => round($cents / 100, 2),
                'credit' => 0,
            ];
        }
        foreach ($creditCents as $cents) {
            $lines[] = [
                'account_id' => $postable[$rng->getInt(0, count($postable) - 1)],
                'debit' => 0,
                'credit' => round($cents / 100, 2),
            ];
        }

        $this->post(route('journals.store'), [
            'entry_date' => $today,
            'description' => 'Jurnal manual properti',
            'lines' => $lines,
        ])->assertSessionHasNoErrors();

        return 'manual_journal total='.round($totalCents / 100, 2);
    }

    /**
     * @param  array<int, string>  $context
     */
    private function assertAllInvariants(string $tenantId, int $seed, int $step, array $context): void
    {
        $this->assertJournalDebitEqualsCredit($tenantId, $seed, $step, $context);
        $this->assertBalanceSheetAndProfitLossInvariants($tenantId, $seed, $step, $context);
    }

    /**
     * @param  array<int, string>  $context
     */
    private function assertJournalDebitEqualsCredit(string $tenantId, int $seed, int $step, array $context): void
    {
        $trace = "seed={$seed}, step={$step}\nHistory:\n".implode("\n", $context);

        $negativeLines = DB::table('journal_lines')
            ->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->where('debit', '<', 0)->orWhere('credit', '<', 0))
            ->count();
        $this->assertSame(0, $negativeLines, "Ada baris jurnal dengan nilai negatif.\n{$trace}");

        $unbalancedEntries = DB::table('journal_entries')
            ->leftJoin('journal_lines', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.tenant_id', $tenantId)
            ->groupBy('journal_entries.id', 'journal_entries.entry_number', 'journal_entries.status')
            ->havingRaw('ABS(COALESCE(SUM(journal_lines.debit), 0) - COALESCE(SUM(journal_lines.credit), 0)) > 0.004')
            ->selectRaw('journal_entries.entry_number, journal_entries.status, COALESCE(SUM(journal_lines.debit), 0) as d, COALESCE(SUM(journal_lines.credit), 0) as c')
            ->get();

        $this->assertCount(
            0,
            $unbalancedEntries,
            'Ditemukan jurnal tidak seimbang: '.$unbalancedEntries->toJson()."\n{$trace}"
        );

        $totals = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.tenant_id', $tenantId)
            ->whereIn('journal_entries.status', self::COUNTED_STATUSES)
            ->selectRaw('COALESCE(SUM(journal_lines.debit), 0) as total_debit, COALESCE(SUM(journal_lines.credit), 0) as total_credit')
            ->first();

        $this->assertEqualsWithDelta(
            (float) $totals->total_debit,
            (float) $totals->total_credit,
            0.01,
            "Total debit seluruh jurnal ({$totals->total_debit}) tidak sama dengan total kredit ({$totals->total_credit}).\n{$trace}"
        );
    }

    /**
     * @param  array<int, string>  $context
     */
    private function assertBalanceSheetAndProfitLossInvariants(string $tenantId, int $seed, int $step, array $context): void
    {
        $trace = "seed={$seed}, step={$step}\nHistory:\n".implode("\n", $context);

        $minDate = DB::table('journal_entries')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', self::COUNTED_STATUSES)
            ->min('entry_date') ?: now()->toDateString();
        $maxDate = DB::table('journal_entries')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', self::COUNTED_STATUSES)
            ->max('entry_date') ?: now()->toDateString();
        $asOf = max($maxDate, now()->toDateString());

        $bs = $this->get(route('reports.balance-sheet', ['as_of' => $asOf]))->assertOk();
        $bs->assertDontSee('Neraca tidak seimbang');

        $totalAssets = (float) $bs->viewData('totalAssets');
        $totalLiabilities = (float) $bs->viewData('totalLiabilities');
        $totalEquity = (float) $bs->viewData('totalEquity');
        $bsEarnings = (float) $bs->viewData('earnings');
        $difference = (float) $bs->viewData('difference');

        $this->assertEqualsWithDelta(0.0, $difference, 0.01, "Neraca tidak seimbang (difference={$difference}).\n{$trace}");
        $this->assertEqualsWithDelta(
            $totalAssets,
            round($totalLiabilities + $totalEquity, 2),
            0.01,
            "Persamaan neraca Aset != Kewajiban + Ekuitas.\n{$trace}"
        );

        // Cross-check Balance Sheet totals directly from journal_lines + chart_of_accounts.
        $byType = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_lines.tenant_id', $tenantId)
            ->whereIn('journal_entries.status', self::COUNTED_STATUSES)
            ->where('journal_entries.entry_date', '<=', $asOf)
            ->groupBy('chart_of_accounts.account_type')
            ->selectRaw('chart_of_accounts.account_type as type, COALESCE(SUM(journal_lines.debit), 0) as d, COALESCE(SUM(journal_lines.credit), 0) as c')
            ->get()
            ->keyBy('type');

        $dbAssets = round((float) ($byType['asset']->d ?? 0) - (float) ($byType['asset']->c ?? 0), 2);
        $dbLiabilities = round((float) ($byType['liability']->c ?? 0) - (float) ($byType['liability']->d ?? 0), 2);
        $dbEquity = round((float) ($byType['equity']->c ?? 0) - (float) ($byType['equity']->d ?? 0), 2);
        $dbRevenueAll = (float) ($byType['revenue']->c ?? 0) - (float) ($byType['revenue']->d ?? 0);
        $dbExpenseAll = (float) ($byType['expense']->d ?? 0) - (float) ($byType['expense']->c ?? 0);
        $dbNetEarnings = round($dbRevenueAll - $dbExpenseAll, 2);

        $this->assertEqualsWithDelta($dbAssets, $totalAssets, 0.01, "Total aset view != DB.\n{$trace}");
        $this->assertEqualsWithDelta($dbLiabilities, $totalLiabilities, 0.01, "Total kewajiban view != DB.\n{$trace}");
        $this->assertEqualsWithDelta(round($dbEquity + $dbNetEarnings, 2), $totalEquity, 0.01, "Total ekuitas view != DB.\n{$trace}");
        $this->assertEqualsWithDelta(0.0, round($dbAssets - $dbLiabilities - ($dbEquity + $dbNetEarnings), 2), 0.01, "Neraca DB tidak seimbang.\n{$trace}");

        // Check Profit & Loss invariant across the full date span.
        $pl = $this->get(route('reports.profit-loss', ['from' => $minDate, 'to' => $asOf]))->assertOk();
        $totalRevenue = (float) $pl->viewData('totalRevenue');
        $totalCost = (float) $pl->viewData('totalCost');
        $totalOperating = (float) $pl->viewData('totalOperating');
        $grossProfit = (float) $pl->viewData('grossProfit');
        $netProfit = (float) $pl->viewData('netProfit');

        $this->assertEqualsWithDelta(
            $totalRevenue - $totalCost,
            $grossProfit,
            0.01,
            "Laba kotor != Pendapatan - HPP.\n{$trace}"
        );
        $this->assertEqualsWithDelta(
            $totalRevenue - ($totalCost + $totalOperating),
            $netProfit,
            0.01,
            "Laba rugi != selisih pendapatan dan beban.\n{$trace}"
        );
        $this->assertEqualsWithDelta(
            $dbRevenueAll,
            $totalRevenue,
            0.01,
            "Total pendapatan laporan != DB.\n{$trace}"
        );
        $this->assertEqualsWithDelta(
            $dbExpenseAll,
            $totalCost + $totalOperating,
            0.01,
            "Total beban laporan != DB.\n{$trace}"
        );
        $this->assertEqualsWithDelta(
            $dbNetEarnings,
            $netProfit,
            0.01,
            "Laba bersih P&L tidak sama dengan selisih pendapatan & beban di DB.\n{$trace}"
        );
        $this->assertEqualsWithDelta(
            $bsEarnings,
            $netProfit,
            0.01,
            "Laba berjalan di Neraca tidak konsisten dengan Laba Bersih di Laporan Laba Rugi.\n{$trace}"
        );
    }

    /**
     * Bagi total sen menjadi $parts bagian positif yang jumlahnya persis $totalCents.
     *
     * @return array<int, int>
     */
    private function splitCents(Randomizer $rng, int $totalCents, int $parts): array
    {
        if ($parts <= 1) {
            return [$totalCents];
        }

        $result = [];
        $remaining = $totalCents;
        for ($i = 0; $i < $parts - 1; $i++) {
            $maxForPart = $remaining - ($parts - 1 - $i);
            $piece = $maxForPart > 1 ? $rng->getInt(1, $maxForPart) : 1;
            $result[] = $piece;
            $remaining -= $piece;
        }
        $result[] = $remaining;

        return $result;
    }
}
