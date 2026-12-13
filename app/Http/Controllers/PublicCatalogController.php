<?php

namespace App\Http\Controllers;

use App\Support\InstallmentMath;
use App\Support\PublicCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PublicCatalogController extends Controller
{
    public function show(Request $request, string $slug): View
    {
        $tenant = $this->tenant($slug);
        $settings = PublicCatalog::settings($tenant);
        $search = trim((string) $request->query('q', ''));
        $categoryId = (string) $request->query('kategori', '');
        $products = PublicCatalog::products($tenant, $search !== '' ? $search : null, $categoryId !== '' ? $categoryId : null);
        $categories = DB::table('product_categories')->where('tenant_id', $tenant->id)
            ->whereIn('id', DB::table('products')->where('tenant_id', $tenant->id)->where('is_active', true)->where('show_in_catalog', true)->whereNull('deleted_at')->whereNotNull('category_id')->select('category_id'))
            ->orderBy('name')->get(['id', 'name']);

        return view('catalog.show', ['tenant' => $tenant, 'settings' => $settings, 'products' => $products, 'categories' => $categories, 'search' => $search, 'categoryId' => $categoryId]);
    }

    public function product(string $slug, string $productId): View
    {
        $tenant = $this->tenant($slug);
        $product = PublicCatalog::products($tenant, null, null, $productId)->first();
        abort_unless($product, 404);

        $installment = InstallmentMath::settings($tenant);
        $simulation = [];
        if ($installment['show_in_catalog'] && $installment['schemes'] !== [] && $product->price > 0) {
            $downPayment = round($product->price * $installment['min_dp_percent'] / 100, 2);
            $financed = round($product->price - $downPayment, 2);
            foreach ($installment['schemes'] as $months => $rate) {
                $margin = InstallmentMath::margin($financed, $rate, $months);
                $simulation[] = ['months' => $months, 'monthly' => round(($financed + $margin) / $months, 2), 'total' => round($financed + $margin, 2)];
            }
        }

        return view('catalog.product', ['tenant' => $tenant, 'settings' => PublicCatalog::settings($tenant), 'product' => $product, 'simulation' => $simulation, 'downPayment' => $downPayment ?? 0]);
    }

    private function tenant(string $slug): object
    {
        $tenant = DB::table('tenants')->where('slug', $slug)->where('status', 'active')->whereNull('deleted_at')->first();
        abort_unless($tenant && PublicCatalog::settings($tenant)['enabled'], 404);

        return $tenant;
    }
}
