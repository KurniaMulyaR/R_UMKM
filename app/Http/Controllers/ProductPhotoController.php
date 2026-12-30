<?php

namespace App\Http\Controllers;

use App\Support\SiteImages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductPhotoController extends Controller
{
    public function store(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $product = $this->product($tenant->id, $id);
        $request->validate(['photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096']]);
        $path = SiteImages::store($tenant->id, $request->file('photo'), 'produk', 900);
        SiteImages::delete($tenant->id, $product->image_path);
        DB::table('products')->where('id', $id)->update(['image_path' => $path, 'updated_at' => now()]);

        return back()->with('success', 'Foto produk disimpan. Tampil di toko online bila produk ditampilkan di katalog.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $product = $this->product($tenant->id, $id);
        SiteImages::delete($tenant->id, $product->image_path);
        DB::table('products')->where('id', $id)->update(['image_path' => null, 'updated_at' => now()]);

        return back()->with('success', 'Foto produk dihapus.');
    }

    /** Pratinjau foto untuk pemilik di halaman edit produk (tidak bergantung pada status katalog). */
    public function show(Request $request, string $id): StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $product = $this->product($tenant->id, $id);
        abort_unless($product->image_path && Storage::disk('local')->exists($product->image_path), 404);

        return Storage::disk('local')->response($product->image_path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function product(string $tenantId, string $id): object
    {
        $product = DB::table('products')->where('tenant_id', $tenantId)->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($product !== null, 404);

        return $product;
    }
}
