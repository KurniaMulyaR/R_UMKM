<?php

namespace App\Http\Controllers;

use App\Support\DineIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Dine-in: pesanan per meja, tiket dapur per stasiun, gabung/pindah meja, dan pembayaran (satu tagihan atau dipisah).
 * Pembayaran memakai alur kasir yang sama (PosController::processCheckout), sehingga stok bahan dan jurnal terbentuk saat dibayar.
 */
class DineInController extends Controller
{
    public function tables(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $areas = DB::table('dining_areas')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
        $tables = DB::table('dining_tables')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('is_active', true)->orderBy('name')->get();
        $orders = DB::table('dine_orders')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('status', 'open')->get();
        $totals = DB::table('dine_order_items')->whereIn('dine_order_id', $orders->pluck('id'))->where('status', '!=', 'cancelled')->whereNull('sale_id')
            ->groupBy('dine_order_id')->selectRaw('dine_order_id, sum(quantity * unit_price) as total, count(*) as lines')->get()->keyBy('dine_order_id');
        $byTable = $orders->whereNotNull('dining_table_id')->keyBy('dining_table_id');

        return view('dinein.tables', [
            'areas' => $areas, 'tables' => $tables->groupBy('dining_area_id'), 'byTable' => $byTable, 'totals' => $totals,
            'loose' => $orders->whereNull('dining_table_id')->values(),
        ]);
    }

    public function open(Request $request, string $tableId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['guests' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $table = DB::table('dining_tables')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('is_active', true)->where('id', $tableId)->first();
        abort_unless($table !== null, 404);

        $orderId = DB::transaction(function () use ($tenant, $outlet, $table, $data) {
            $existing = DB::table('dine_orders')->where('tenant_id', $tenant->id)->where('dining_table_id', $table->id)->where('status', 'open')->lockForUpdate()->value('id');

            return $existing ?: $this->createOrder($tenant, $outlet, $table->id, (int) ($data['guests'] ?? 1));
        });

        return redirect()->route('dinein.order', $orderId);
    }

    public function openLoose(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;
        $orderId = DB::transaction(fn () => $this->createOrder($tenant, $outlet, null, 1, $note));

        return redirect()->route('dinein.order', $orderId);
    }

    public function order(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $order = $this->findOrder($request, $id);
        $table = $order->dining_table_id ? DB::table('dining_tables')->where('id', $order->dining_table_id)->first() : null;
        $items = DB::table('dine_order_items')->where('dine_order_id', $id)->orderBy('created_at')->get()->map(function ($item) {
            $item->modifier_list = json_decode((string) $item->modifiers, true) ?: [];

            return $item;
        });
        $active = $items->where('status', '!=', 'cancelled');
        $unpaid = $active->whereNull('sale_id');

        $menu = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->where('products.tenant_id', $tenant->id)->where('products.is_active', true)->where('product_variants.is_active', true)->whereNull('products.deleted_at')
            ->where('products.product_type', '!=', 'kit')->where('products.track_serial', false)
            ->orderBy('product_categories.name')->orderBy('products.name')
            ->get(['product_variants.id as variant_id', 'products.id as product_id', 'products.name', 'product_variants.name as variant_name', 'product_categories.name as category_name']);
        $groups = DB::table('product_modifier_groups')->join('modifier_groups', 'modifier_groups.id', '=', 'product_modifier_groups.modifier_group_id')
            ->where('product_modifier_groups.tenant_id', $tenant->id)->where('modifier_groups.is_active', true)->get(['product_modifier_groups.product_id', 'modifier_groups.id', 'modifier_groups.name', 'modifier_groups.min_select', 'modifier_groups.max_select']);
        $modifiers = DB::table('modifiers')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get()->groupBy('modifier_group_id');
        $freeTables = DB::table('dining_tables')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('is_active', true)
            ->whereNotIn('id', DB::table('dine_orders')->where('tenant_id', $tenant->id)->where('status', 'open')->whereNotNull('dining_table_id')->pluck('dining_table_id'))->orderBy('name')->get();
        $otherOrders = DB::table('dine_orders')->leftJoin('dining_tables', 'dining_tables.id', '=', 'dine_orders.dining_table_id')->where('dine_orders.tenant_id', $tenant->id)->where('dine_orders.outlet_id', $outlet->id)
            ->where('dine_orders.status', 'open')->where('dine_orders.id', '!=', $id)->get(['dine_orders.id', 'dine_orders.order_number', 'dining_tables.name as table_name']);

        return view('dinein.order', [
            'order' => $order, 'table' => $table, 'items' => $items, 'subtotal' => round((float) $unpaid->sum(fn ($item) => (float) $item->quantity * (float) $item->unit_price), 2),
            'hasDraft' => $items->contains('status', 'draft'), 'menu' => $menu->groupBy(fn ($row) => $row->category_name ?: 'Umum'), 'groups' => $groups->groupBy('product_id'), 'modifiers' => $modifiers,
            'freeTables' => $freeTables, 'otherOrders' => $otherOrders, 'billLabels' => $unpaid->pluck('bill_label')->filter()->unique()->values(),
            'clientTransactionId' => (string) Str::uuid(), 'customers' => DB::table('customers')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->limit(300)->get(['id', 'name']),
        ]);
    }

    public function addItem(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $order = $this->findOrder($request, $id, true);
        $data = $request->validate([
            'variant_id' => ['required', 'uuid'], 'quantity' => ['required', 'numeric', 'gt:0', 'max:999'], 'note' => ['nullable', 'string', 'max:255'],
            'modifier_ids' => ['nullable', 'array', 'max:30'], 'modifier_ids.*' => ['uuid'], 'bill_label' => ['nullable', 'string', 'max:40'],
        ]);
        $variant = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->where('product_variants.tenant_id', $tenant->id)->where('product_variants.id', $data['variant_id'])->where('products.is_active', true)->where('product_variants.is_active', true)
            ->where('products.product_type', '!=', 'kit')->where('products.track_serial', false)->whereNull('products.deleted_at')
            ->first(['product_variants.id', 'products.id as product_id', 'products.name', 'product_variants.name as variant_name', 'products.base_unit_id', 'product_categories.kitchen_station_id']);
        abort_unless($variant !== null, 404);
        $now = now($tenant->timezone);
        $base = DineIn::retailPrice($tenant->id, $outlet->id, $variant->id, $variant->base_unit_id, $now);
        if ($base === null) {
            throw ValidationException::withMessages(['variant_id' => 'Harga '.$variant->name.' belum tersedia.']);
        }
        $resolved = DineIn::resolveModifiers($tenant->id, $variant->product_id, (array) ($data['modifier_ids'] ?? []));
        $name = $variant->name.($variant->variant_name && $variant->variant_name !== 'Default' ? ' '.$variant->variant_name : '');
        $price = round($base + $resolved['delta'], 2);
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $signature = collect($resolved['modifiers'])->pluck('id')->sort()->implode(',');

        DB::transaction(function () use ($tenant, $order, $variant, $data, $resolved, $name, $price, $note, $signature, $now) {
            $same = DB::table('dine_order_items')->where('dine_order_id', $order->id)->where('status', 'draft')->where('product_variant_id', $variant->id)->where('unit_price', $price)
                ->where('note', $note)->where('bill_label', $data['bill_label'] ?? null)->get()->first(fn ($row) => collect(json_decode((string) $row->modifiers, true) ?: [])->pluck('id')->sort()->implode(',') === $signature);
            if ($same) {
                DB::table('dine_order_items')->where('id', $same->id)->update(['quantity' => round((float) $same->quantity + (float) $data['quantity'], 2), 'updated_at' => $now]);

                return;
            }
            DB::table('dine_order_items')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'dine_order_id' => $order->id, 'product_variant_id' => $variant->id, 'product_id' => $variant->product_id, 'name' => $name,
                'quantity' => $data['quantity'], 'unit_price' => $price, 'modifiers' => $resolved['modifiers'] ? json_encode($resolved['modifiers']) : null,
                'extra_usage' => $resolved['extra_usage'] ? json_encode($resolved['extra_usage']) : null, 'note' => $note, 'kitchen_station_id' => $variant->kitchen_station_id,
                'status' => 'draft', 'bill_label' => $data['bill_label'] ?? null, 'created_at' => $now, 'updated_at' => $now,
            ]);
        });

        return back();
    }

    public function updateItem(Request $request, string $id, string $itemId): RedirectResponse
    {
        $order = $this->findOrder($request, $id, true);
        $data = $request->validate(['quantity' => ['nullable', 'numeric', 'gt:0', 'max:999'], 'bill_label' => ['nullable', 'string', 'max:40']]);
        $item = DB::table('dine_order_items')->where('dine_order_id', $order->id)->where('id', $itemId)->first();
        abort_unless($item !== null, 404);
        $changes = ['updated_at' => now()];
        if (array_key_exists('bill_label', $data) || $request->has('bill_label')) {
            if ($item->sale_id || $item->status === 'cancelled') {
                throw ValidationException::withMessages(['bill_label' => 'Item ini sudah dibayar atau dibatalkan.']);
            }
            $changes['bill_label'] = trim((string) ($data['bill_label'] ?? '')) ?: null;
        }
        if (isset($data['quantity'])) {
            if ($item->status !== 'draft') {
                throw ValidationException::withMessages(['quantity' => 'Item yang sudah dikirim ke dapur tidak bisa diubah jumlahnya. Tambah item baru atau batalkan dengan alasan.']);
            }
            $changes['quantity'] = $data['quantity'];
        }
        DB::table('dine_order_items')->where('id', $itemId)->update($changes);

        return back();
    }

    public function removeDraft(Request $request, string $id, string $itemId): RedirectResponse
    {
        $order = $this->findOrder($request, $id, true);
        $deleted = DB::table('dine_order_items')->where('dine_order_id', $order->id)->where('id', $itemId)->where('status', 'draft')->delete();
        abort_unless($deleted > 0, 422, 'Hanya item yang belum dikirim yang bisa dihapus. Item terkirim dibatalkan dengan alasan.');

        return back();
    }

    public function send(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $order = $this->findOrder($request, $id, true);
        $tableName = $order->dining_table_id ? DB::table('dining_tables')->where('id', $order->dining_table_id)->value('name') : null;
        $ticketCount = 0;

        DB::transaction(function () use ($tenant, $outlet, $order, $tableName, &$ticketCount) {
            $now = now($tenant->timezone);
            $drafts = DB::table('dine_order_items')->where('dine_order_id', $order->id)->where('status', 'draft')->lockForUpdate()->get();
            if ($drafts->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Tidak ada item baru untuk dikirim ke dapur.']);
            }
            foreach ($drafts->groupBy(fn ($item) => $item->kitchen_station_id ?? '') as $stationId => $lines) {
                $ticketId = (string) Str::uuid();
                DB::table('kitchen_tickets')->insert([
                    'id' => $ticketId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'dine_order_id' => $order->id, 'kitchen_station_id' => $stationId ?: null,
                    'ticket_number' => DineIn::nextNumber($tenant->id, $outlet->id, 'kitchen_ticket', 'T', $now->format('Ymd'), $now, 3), 'table_label' => $tableName ?: 'Tanpa meja',
                    'status' => 'new', 'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('dine_order_items')->whereIn('id', $lines->pluck('id'))->update(['status' => 'sent', 'kitchen_ticket_id' => $ticketId, 'sent_at' => $now, 'updated_at' => $now]);
                $ticketCount++;
            }
        });

        return back()->with('success', 'Pesanan dikirim ke dapur ('.$ticketCount.' tiket).');
    }

    public function cancelItem(Request $request, string $id, string $itemId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $order = $this->findOrder($request, $id, true);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        DB::transaction(function () use ($tenant, $outlet, $order, $itemId, $data) {
            $now = now($tenant->timezone);
            $item = DB::table('dine_order_items')->where('dine_order_id', $order->id)->where('id', $itemId)->lockForUpdate()->first();
            abort_unless($item !== null, 404);
            if ($item->status === 'draft') {
                throw ValidationException::withMessages(['reason' => 'Item belum dikirim; cukup hapus dari daftar.']);
            }
            if ($item->status === 'cancelled' || $item->sale_id) {
                throw ValidationException::withMessages(['reason' => 'Item ini sudah dibatalkan atau dibayar.']);
            }
            DB::table('dine_order_items')->where('id', $item->id)->update(['status' => 'cancelled', 'cancel_reason' => $data['reason'], 'cancelled_by_user_id' => auth()->id(), 'updated_at' => $now]);
            if ($item->kitchen_ticket_id && ! DB::table('dine_order_items')->where('kitchen_ticket_id', $item->kitchen_ticket_id)->where('status', '!=', 'cancelled')->exists()) {
                DB::table('kitchen_tickets')->where('id', $item->kitchen_ticket_id)->update(['status' => 'cancelled', 'updated_at' => $now]);
            }
            DB::table('audit_logs')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'actor_user_id' => auth()->id(), 'action' => 'dine_item.cancelled', 'subject_type' => 'dine_order_item', 'subject_id' => $item->id,
                'after' => json_encode(['order' => $order->order_number, 'item' => $item->name, 'quantity' => (float) $item->quantity, 'status_before' => $item->status, 'reason' => $data['reason']]), 'ip_address' => request()->ip(), 'occurred_at' => $now,
            ]);
        });

        return back()->with('success', 'Item dibatalkan dan tercatat di audit log.');
    }

    public function requestBill(Request $request, string $id): RedirectResponse
    {
        $order = $this->findOrder($request, $id, true);
        DB::table('dine_orders')->where('id', $order->id)->update(['bill_requested_at' => $order->bill_requested_at ? null : now(), 'updated_at' => now()]);

        return back();
    }

    public function move(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $order = $this->findOrder($request, $id, true);
        $data = $request->validate(['table_id' => ['required', 'uuid']]);
        $target = DB::table('dining_tables')->where('tenant_id', $tenant->id)->where('is_active', true)->where('id', $data['table_id'])->first();
        abort_unless($target !== null, 404);
        DB::transaction(function () use ($tenant, $order, $target) {
            if (DB::table('dine_orders')->where('tenant_id', $tenant->id)->where('dining_table_id', $target->id)->where('status', 'open')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['table_id' => 'Meja '.$target->name.' sedang terisi. Gunakan gabung meja.']);
            }
            DB::table('dine_orders')->where('id', $order->id)->update(['dining_table_id' => $target->id, 'updated_at' => now()]);
            DB::table('kitchen_tickets')->where('dine_order_id', $order->id)->whereNotIn('status', ['done', 'cancelled'])->update(['table_label' => $target->name, 'updated_at' => now()]);
        });

        return back()->with('success', 'Pesanan dipindah ke meja '.$target->name.'.');
    }

    public function merge(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $order = $this->findOrder($request, $id, true);
        $data = $request->validate(['into_order_id' => ['required', 'uuid']]);
        $target = DB::table('dine_orders')->where('tenant_id', $tenant->id)->where('id', $data['into_order_id'])->where('status', 'open')->first();
        abort_unless($target !== null && $target->id !== $order->id, 404);

        DB::transaction(function () use ($order, $target) {
            $now = now();
            DB::table('dine_order_items')->where('dine_order_id', $order->id)->update(['dine_order_id' => $target->id, 'updated_at' => $now]);
            DB::table('kitchen_tickets')->where('dine_order_id', $order->id)->update(['dine_order_id' => $target->id, 'updated_at' => $now]);
            DB::table('dine_orders')->where('id', $order->id)->update(['status' => 'merged', 'closed_at' => $now, 'note' => trim(($order->note ? $order->note.' · ' : '').'Digabung ke '.$target->order_number), 'updated_at' => $now]);
        });

        return redirect()->route('dinein.order', $target->id)->with('success', 'Pesanan digabung ke '.$target->order_number.'.');
    }

    public function close(Request $request, string $id): RedirectResponse
    {
        $order = $this->findOrder($request, $id, true);
        if (DB::table('dine_order_items')->where('dine_order_id', $order->id)->where('status', '!=', 'cancelled')->exists()) {
            throw ValidationException::withMessages(['order' => 'Masih ada item aktif. Bayar atau batalkan dulu.']);
        }
        DB::table('dine_order_items')->where('dine_order_id', $order->id)->where('status', 'draft')->delete();
        DB::table('dine_orders')->where('id', $order->id)->update(['status' => 'cancelled', 'closed_at' => now(), 'updated_at' => now()]);

        return redirect()->route('dinein.tables')->with('success', 'Meja dikosongkan.');
    }

    public function pay(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'client_transaction_id' => ['required', 'uuid'], 'method' => ['required', 'in:cash,bank_transfer,qris_external'], 'cash_received' => ['nullable', 'numeric', 'min:0'],
            'bill_label' => ['nullable', 'string', 'max:40'], 'item_ids' => ['nullable', 'array'], 'item_ids.*' => ['uuid'], 'customer_id' => ['nullable', 'uuid'],
            'discount' => ['nullable', 'numeric', 'min:0'], 'approval_pin' => ['nullable', 'string', 'digits_between:4,8'],
        ]);
        $existing = DB::table('sales')->where('tenant_id', $tenant->id)->where('client_transaction_id', $data['client_transaction_id'])->value('id');
        if ($existing) {
            return redirect()->route('dinein.tables')->with('success', 'Pembayaran ini sudah tersimpan.')->with('paid_sale_id', $existing);
        }
        $order = $this->findOrder($request, $id, true);
        if (DB::table('dine_order_items')->where('dine_order_id', $order->id)->where('status', 'draft')->exists()) {
            throw ValidationException::withMessages(['order' => 'Ada item yang belum dikirim ke dapur. Kirim atau hapus dulu sebelum membayar.']);
        }
        $payable = DineIn::payableItems($order->id);
        if (! empty($data['item_ids'])) {
            $payable = $payable->whereIn('id', $data['item_ids']);
        } elseif (($data['bill_label'] ?? '') !== '') {
            $payable = $payable->where('bill_label', $data['bill_label']);
        }
        if ($payable->isEmpty()) {
            throw ValidationException::withMessages(['order' => 'Tidak ada item yang bisa dibayar.']);
        }
        if (! empty($data['customer_id'])) {
            abort_unless(DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $data['customer_id'])->where('is_active', true)->exists(), 404);
        }

        $saleId = DB::transaction(function () use ($tenant, $outlet, $order, $data, $payable) {
            $checkout = [
                'client_transaction_id' => $data['client_transaction_id'], 'items' => $this->checkoutLines($tenant->id, $payable), 'payments_follow_total' => true,
                'payments' => [['method' => $data['method'], 'amount' => 1]], 'cash_received' => $data['cash_received'] ?? 0, 'customer_id' => $data['customer_id'] ?? null,
                'discount' => $data['discount'] ?? 0, 'approval_pin' => $data['approval_pin'] ?? null,
                'notes' => 'Dine-in '.$order->order_number.($order->dining_table_id ? ' · Meja '.DB::table('dining_tables')->where('id', $order->dining_table_id)->value('name') : ''),
            ];
            $saleId = app(PosController::class)->processCheckout($tenant, $outlet, $checkout, 0.0, null, true);
            $sale = DB::table('sales')->where('id', $saleId)->first();
            if ($data['method'] === 'cash' && isset($data['cash_received']) && (float) $data['cash_received'] + 0.004 < (float) $sale->grand_total) {
                throw ValidationException::withMessages(['cash_received' => 'Uang diterima kurang dari total Rp '.number_format((float) $sale->grand_total, 0, ',', '.').'.']);
            }
            $now = now($tenant->timezone);
            DB::table('dine_order_items')->whereIn('id', $payable->pluck('id'))->whereNull('sale_id')->update(['sale_id' => $saleId, 'updated_at' => $now]);
            if (! DB::table('dine_order_items')->where('dine_order_id', $order->id)->where('status', '!=', 'cancelled')->whereNull('sale_id')->exists()) {
                DB::table('dine_orders')->where('id', $order->id)->update(['status' => 'paid', 'closed_at' => $now, 'updated_at' => $now]);
            }

            return $saleId;
        }, attempts: 3);

        $closed = DB::table('dine_orders')->where('id', $order->id)->value('status') === 'paid';

        return ($closed ? redirect()->route('dinein.tables') : redirect()->route('dinein.order', $id))->with('success', 'Pembayaran tersimpan.')->with('paid_sale_id', $saleId);
    }

    public function kitchen(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $stations = DB::table('kitchen_stations')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get();
        $stationId = (string) $request->query('station', '');
        $tickets = DB::table('kitchen_tickets')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->whereIn('status', ['new', 'preparing', 'ready'])
            ->when($stationId === 'none', fn ($q) => $q->whereNull('kitchen_station_id'))
            ->when($stationId !== '' && $stationId !== 'none', fn ($q) => $q->where('kitchen_station_id', $stationId))
            ->orderBy('sent_at')->get();
        $items = DB::table('dine_order_items')->whereIn('kitchen_ticket_id', $tickets->pluck('id'))->where('status', '!=', 'cancelled')->get()->groupBy('kitchen_ticket_id')
            ->map(fn ($group) => $group->map(function ($item) {
                $item->modifier_list = json_decode((string) $item->modifiers, true) ?: [];

                return $item;
            }));

        return view('dinein.kitchen', ['tickets' => $tickets, 'items' => $items, 'stations' => $stations->keyBy('id'), 'stationList' => $stations, 'stationId' => $stationId, 'tz' => $tenant->timezone]);
    }

    public function ticketStatus(Request $request, string $ticketId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['status' => ['required', 'in:preparing,ready,done']]);
        $flow = ['new' => 'preparing', 'preparing' => 'ready', 'ready' => 'done'];
        DB::transaction(function () use ($tenant, $ticketId, $data, $flow) {
            $ticket = DB::table('kitchen_tickets')->where('tenant_id', $tenant->id)->where('id', $ticketId)->lockForUpdate()->first();
            abort_unless($ticket !== null, 404);
            if (($flow[$ticket->status] ?? null) !== $data['status']) {
                throw ValidationException::withMessages(['status' => 'Urutan status tiket tidak valid.']);
            }
            $now = now($tenant->timezone);
            DB::table('kitchen_tickets')->where('id', $ticket->id)->update(['status' => $data['status'], 'ready_at' => $data['status'] === 'ready' ? $now : $ticket->ready_at, 'updated_at' => $now]);
            $itemStatus = ['preparing' => 'preparing', 'ready' => 'ready', 'done' => 'served'][$data['status']];
            DB::table('dine_order_items')->where('kitchen_ticket_id', $ticket->id)->where('status', '!=', 'cancelled')->update(['status' => $itemStatus, 'updated_at' => $now]);
        });

        return back();
    }

    public function ticketPrint(Request $request, string $ticketId): View
    {
        $tenant = $request->attributes->get('tenant');
        $ticket = DB::table('kitchen_tickets')->where('tenant_id', $tenant->id)->where('id', $ticketId)->first();
        abort_unless($ticket !== null, 404);
        $items = DB::table('dine_order_items')->where('kitchen_ticket_id', $ticket->id)->where('status', '!=', 'cancelled')->get()->map(function ($item) {
            $item->modifier_list = json_decode((string) $item->modifiers, true) ?: [];

            return $item;
        });

        return view('dinein.ticket', ['ticket' => $ticket, 'items' => $items, 'station' => $ticket->kitchen_station_id ? DB::table('kitchen_stations')->where('id', $ticket->kitchen_station_id)->value('name') : 'Dapur', 'tz' => $tenant->timezone]);
    }

    /**
     * Baris checkout dari item dine-in. Baris dengan menu, harga, dan bahan tambahan yang sama digabung. Produk berstok langsung
     * tidak boleh punya dua harga berbeda dalam satu tagihan karena saldo stok dihitung per baris.
     *
     * @return array<int, array<string, mixed>>
     */
    private function checkoutLines(string $tenantId, $payable): array
    {
        $tracked = DB::table('products')->where('tenant_id', $tenantId)->whereIn('id', $payable->pluck('product_id'))->where('track_stock', true)->pluck('id')->flip();
        $lines = [];
        $trackedPrices = [];
        foreach ($payable as $item) {
            $isTracked = $tracked->has($item->product_id);
            $key = $item->product_variant_id.'|'.number_format((float) $item->unit_price, 2, '.', '').($isTracked ? '' : '|'.md5((string) $item->extra_usage));
            if ($isTracked) {
                $trackedPrices[$item->product_variant_id][number_format((float) $item->unit_price, 2, '.', '')] = true;
                if (count($trackedPrices[$item->product_variant_id]) > 1) {
                    throw ValidationException::withMessages(['order' => $item->name.' berstok langsung tidak bisa memakai modifier berharga berbeda dalam satu tagihan. Pakai menu beresep untuk modifier berbayar.']);
                }
            }
            $labels = collect(json_decode((string) $item->modifiers, true) ?: [])->pluck('name')->implode(', ');
            $lines[$key] ??= ['variant_id' => $item->product_variant_id, 'unit_id' => null, 'quantity' => 0.0, 'unit_price' => (float) $item->unit_price, 'serials' => [], 'extra_usage' => json_decode((string) $item->extra_usage, true) ?: [], 'line_note' => ''];
            $lines[$key]['quantity'] += (float) $item->quantity;
            $lines[$key]['line_note'] = $labels ?: $lines[$key]['line_note'];
        }

        return array_map(function ($line) {
            // Jumlah modifier tambahan dihitung per porsi di PosController; baris gabungan berbagi daftar bahan yang sama.
            $line['quantity'] = round($line['quantity'], 2);

            return $line;
        }, array_values($lines));
    }

    private function createOrder(object $tenant, object $outlet, ?string $tableId, int $guests, ?string $note = null): string
    {
        $now = now($tenant->timezone);
        $id = (string) Str::uuid();
        DB::table('dine_orders')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'dining_table_id' => $tableId, 'order_number' => DineIn::nextNumber($tenant->id, $outlet->id, 'dine_order', 'DI', $now->format('Y'), $now),
            'status' => 'open', 'guests' => $guests, 'note' => $note, 'opened_by_user_id' => auth()->id(), 'opened_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $id;
    }

    private function findOrder(Request $request, string $id, bool $mustBeOpen = false): object
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $order = DB::table('dine_orders')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->first();
        abort_unless($order !== null, 404);
        if ($mustBeOpen && $order->status !== 'open') {
            throw ValidationException::withMessages(['order' => 'Pesanan ini sudah ditutup.']);
        }

        return $order;
    }
}
