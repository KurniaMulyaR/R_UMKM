<?php

namespace App\Http\Controllers;

use App\Support\PromoEngine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PromoController extends Controller
{
    public const TYPES = ['discount' => 'Diskon', 'tier' => 'Harga bertingkat', 'bogo' => 'Beli X gratis Y', 'bundle' => 'Paket (bundle)'];

    public const SCOPES = ['all' => 'Semua produk', 'category' => 'Satu kategori', 'product' => 'Satu produk'];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $today = now($tenant->timezone)->toDateString();
        $promos = DB::table('promotions')->where('tenant_id', $tenant->id)->orderByDesc('is_active')->orderByDesc('created_at')->get()->map(function ($promo) use ($today) {
            $promo->state = ! $promo->is_active ? 'Nonaktif' : ($promo->ends_on && $promo->ends_on < $today ? 'Berakhir' : ($promo->starts_on && $promo->starts_on > $today ? 'Terjadwal' : 'Berlaku'));
            $promo->summary = $this->summary($promo);

            return $promo;
        });

        return view('promos.index', ['promos' => $promos] + $this->formOptions($tenant->id) + ['promo' => null]);
    }

    public function edit(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $promo = DB::table('promotions')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($promo, 404);
        $promo->tiers_text = collect(json_decode((string) $promo->tiers, true) ?: [])->map(fn ($t) => rtrim(rtrim((string) $t['min_quantity'], '0'), '.').'='.rtrim(rtrim((string) $t['price'], '0'), '.'))->implode("\n");

        $promo->bundle_rows = array_pad(json_decode((string) $promo->bundle_items, true) ?: [], 4, ['product_id' => '', 'quantity' => 1]);

        return view('promos.edit', ['promo' => $promo] + $this->formOptions($tenant->id));
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $values = $this->validated($request, $tenant->id);
        $id = (string) Str::uuid();
        DB::table('promotions')->insert($values + ['id' => $id, 'tenant_id' => $tenant->id, 'is_active' => true, 'created_by_user_id' => auth()->id(), 'updated_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($request, 'promo.created', $id, [], ['name' => $values['name'], 'type' => $values['type']]);

        return redirect()->route('pricing.index', ['tab' => 'promos'])->with('success', 'Promo dibuat.'.$this->costWarning($tenant->id, $values));
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $promo = DB::table('promotions')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($promo, 404);
        $values = $this->validated($request, $tenant->id);
        DB::table('promotions')->where('id', $id)->update($values + ['updated_by_user_id' => auth()->id(), 'updated_at' => now()]);
        $this->audit($request, 'promo.updated', $id, ['name' => $promo->name, 'type' => $promo->type], ['name' => $values['name'], 'type' => $values['type']]);

        return redirect()->route('pricing.index', ['tab' => 'promos'])->with('success', 'Promo diperbarui.'.$this->costWarning($tenant->id, $values));
    }

    public function toggle(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $promo = DB::table('promotions')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($promo, 404);
        DB::table('promotions')->where('id', $id)->update(['is_active' => ! $promo->is_active, 'updated_by_user_id' => auth()->id(), 'updated_at' => now()]);
        $this->audit($request, 'promo.toggled', $id, ['is_active' => (bool) $promo->is_active], ['is_active' => ! $promo->is_active]);

        return redirect()->route('pricing.index', ['tab' => 'promos'])->with('success', $promo->is_active ? 'Promo dinonaktifkan.' : 'Promo diaktifkan.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, string $tenantId): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'], 'type' => ['required', 'in:'.implode(',', array_keys(self::TYPES))],
            'scope_type' => ['required', 'in:'.implode(',', array_keys(self::SCOPES))], 'scope_id' => ['nullable', 'uuid'],
            'discount_kind' => ['nullable', 'in:percent,amount'], 'discount_value' => ['nullable', 'numeric', 'gt:0', 'max:99999999999'],
            'buy_quantity' => ['nullable', 'integer', 'min:1', 'max:1000'], 'free_quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'tiers_text' => ['nullable', 'string', 'max:2000'], 'starts_on' => ['nullable', 'date'], 'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'is_stackable' => ['nullable', 'boolean'],
            'bundle' => ['nullable', 'array', 'max:8'], 'bundle.*.product_id' => ['nullable', 'uuid'], 'bundle.*.quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'bundle_price' => ['nullable', 'numeric', 'gt:0', 'max:99999999999'],
        ]);
        if ($data['type'] === 'bundle') {
            $data['scope_type'] = 'all';
            $data['scope_id'] = null;
        }
        if ($data['scope_type'] !== 'all') {
            $table = $data['scope_type'] === 'product' ? 'products' : 'product_categories';
            if (empty($data['scope_id']) || ! DB::table($table)->where('tenant_id', $tenantId)->where('id', $data['scope_id'])->exists()) {
                throw ValidationException::withMessages(['scope_id' => 'Pilih produk atau kategori yang berlaku.']);
            }
        }
        $values = [
            'name' => $data['name'], 'type' => $data['type'], 'scope_type' => $data['scope_type'], 'scope_id' => $data['scope_type'] === 'all' ? null : $data['scope_id'],
            'discount_kind' => null, 'discount_value' => null, 'buy_quantity' => null, 'free_quantity' => null, 'tiers' => null, 'bundle_items' => null, 'bundle_price' => null,
            'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null, 'is_stackable' => $request->boolean('is_stackable'),
        ];
        if ($data['type'] === 'discount') {
            if (empty($data['discount_kind']) || empty($data['discount_value'])) {
                throw ValidationException::withMessages(['discount_value' => 'Isi jenis dan besar diskon.']);
            }
            if ($data['discount_kind'] === 'percent' && (float) $data['discount_value'] > 100) {
                throw ValidationException::withMessages(['discount_value' => 'Diskon persen maksimal 100.']);
            }
            $values['discount_kind'] = $data['discount_kind'];
            $values['discount_value'] = $data['discount_value'];
        } elseif ($data['type'] === 'bundle') {
            $rows = collect($data['bundle'] ?? [])->filter(fn ($row) => ! empty($row['product_id']))->map(fn ($row) => ['product_id' => $row['product_id'], 'quantity' => (int) ($row['quantity'] ?? 1) ?: 1])
                ->groupBy('product_id')->map(fn ($group, $productId) => ['product_id' => $productId, 'quantity' => $group->sum('quantity')])->values();
            if ($rows->count() < 2) {
                throw ValidationException::withMessages(['bundle' => 'Paket butuh minimal dua produk berbeda.']);
            }
            if (empty($data['bundle_price'])) {
                throw ValidationException::withMessages(['bundle_price' => 'Isi harga paket.']);
            }
            if (DB::table('products')->where('tenant_id', $tenantId)->whereIn('id', $rows->pluck('product_id'))->count() !== $rows->count()) {
                throw ValidationException::withMessages(['bundle' => 'Ada produk paket yang tidak ditemukan.']);
            }
            $values['bundle_items'] = json_encode($rows->all());
            $values['bundle_price'] = (float) $data['bundle_price'];
        } elseif ($data['type'] === 'bogo') {
            if (empty($data['buy_quantity']) || empty($data['free_quantity'])) {
                throw ValidationException::withMessages(['buy_quantity' => 'Isi jumlah beli dan jumlah gratis.']);
            }
            $values['buy_quantity'] = (int) $data['buy_quantity'];
            $values['free_quantity'] = (int) $data['free_quantity'];
        } else {
            $values['tiers'] = json_encode($this->parseTiers((string) ($data['tiers_text'] ?? '')));
        }

        return $values;
    }

    /**
     * @return list<array{min_quantity: float, price: float}>
     */
    private function parseTiers(string $text): array
    {
        $tiers = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! preg_match('/^(\d+(?:[.,]\d+)?)\s*[=:\s]\s*(\d+(?:[.,]\d+)?)$/', $line, $match)) {
                throw ValidationException::withMessages(['tiers_text' => 'Format tingkat tidak valid: "'.$line.'". Tulis seperti 3=9000.']);
            }
            $min = (float) str_replace(',', '.', $match[1]);
            $price = (float) str_replace(',', '.', $match[2]);
            if ($min <= 0) {
                throw ValidationException::withMessages(['tiers_text' => 'Jumlah minimal harus lebih dari nol.']);
            }
            $tiers[(string) $min] = ['min_quantity' => $min, 'price' => $price];
        }
        if (! $tiers) {
            throw ValidationException::withMessages(['tiers_text' => 'Isi minimal satu tingkat harga, satu per baris: jumlah=harga.']);
        }

        return array_values($tiers);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function costWarning(string $tenantId, array $values): string
    {
        if (($values['type'] ?? '') === 'bundle') {
            return PromoEngine::bundleBelowCost($tenantId, json_decode((string) $values['bundle_items'], true) ?: [], (float) $values['bundle_price']) ? ' Peringatan: harga paket di bawah total HPP komponen.' : '';
        }
        $count = PromoEngine::belowCostCount($tenantId, ['tiers' => json_decode((string) $values['tiers'], true)] + $values);

        return $count > 0 ? " Peringatan: $count produk akan terjual di bawah HPP dengan promo ini." : '';
    }

    public function summary(object $promo): string
    {
        $scope = match ($promo->scope_type) {
            'product' => 'produk: '.(DB::table('products')->where('id', $promo->scope_id)->value('name') ?? '-'),
            'category' => 'kategori: '.(DB::table('product_categories')->where('id', $promo->scope_id)->value('name') ?? '-'),
            default => 'semua produk',
        };
        if ($promo->type === 'bundle') {
            $scope = 'paket';
        }
        $rule = match ($promo->type) {
            'discount' => $promo->discount_kind === 'percent' ? rtrim(rtrim(number_format((float) $promo->discount_value, 2, ',', '.'), '0'), ',').'%' : 'Rp '.number_format((float) $promo->discount_value, 0, ',', '.').' per satuan',
            'bogo' => 'Beli '.$promo->buy_quantity.' gratis '.$promo->free_quantity,
            'bundle' => collect(json_decode((string) $promo->bundle_items, true) ?: [])->map(fn ($item) => $item['quantity'].'× '.(DB::table('products')->where('id', $item['product_id'])->value('name') ?? '-'))->implode(' + ').' = Rp '.number_format((float) $promo->bundle_price, 0, ',', '.'),
            default => collect(json_decode((string) $promo->tiers, true) ?: [])->map(fn ($t) => 'min '.rtrim(rtrim((string) $t['min_quantity'], '0'), '.').' = Rp '.number_format((float) $t['price'], 0, ',', '.'))->implode('; '),
        };

        return $rule.' · '.$scope;
    }

    /**
     * @return array{products: \Illuminate\Support\Collection, categories: \Illuminate\Support\Collection, types: array<string, string>, scopes: array<string, string>}
     */
    public function formOptions(string $tenantId): array
    {
        return [
            'products' => DB::table('products')->where('tenant_id', $tenantId)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']),
            'categories' => DB::table('product_categories')->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']),
            'types' => self::TYPES, 'scopes' => self::SCOPES,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, string $action, string $id, array $before, array $after): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $request->attributes->get('tenant')->id, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(),
            'action' => $action, 'subject_type' => 'promotion', 'subject_id' => $id, 'before' => json_encode($before), 'after' => json_encode($after), 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
