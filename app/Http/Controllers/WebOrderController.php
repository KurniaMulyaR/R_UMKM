<?php

namespace App\Http\Controllers;

use App\Support\WebOrders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class WebOrderController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $status = (string) $request->query('status', 'active');
        $orders = DB::table('web_orders')->where('tenant_id', $tenant->id)
            ->when($status === 'active', fn ($q) => $q->whereIn('status', ['new', 'confirmed', 'ready']))
            ->when(array_key_exists($status, WebOrders::STATUSES), fn ($q) => $q->where('status', $status))
            ->orderByRaw("case status when 'new' then 0 else 1 end")->orderByDesc('created_at')->paginate(20)->withQueryString();
        $items = DB::table('web_order_items')->whereIn('web_order_id', $orders->pluck('id'))->get()->groupBy('web_order_id');

        return view('weborders.index', ['orders' => $orders, 'items' => $items, 'status' => $status, 'statuses' => WebOrders::STATUSES, 'next' => WebOrders::NEXT,
            'newCount' => DB::table('web_orders')->where('tenant_id', $tenant->id)->where('status', 'new')->count()]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $order = DB::table('web_orders')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($order !== null, 404);
        $data = $request->validate(['status' => ['required', 'in:'.implode(',', array_keys(WebOrders::STATUSES))], 'owner_note' => ['nullable', 'string', 'max:300']]);
        if ($data['status'] !== $order->status && ! in_array($data['status'], WebOrders::NEXT[$order->status] ?? [], true)) {
            return back()->withErrors(['status' => 'Status tidak bisa diubah dari '.WebOrders::STATUSES[$order->status].' ke '.WebOrders::STATUSES[$data['status']].'.']);
        }
        $changed = $data['status'] !== $order->status;
        DB::table('web_orders')->where('id', $id)->update([
            'status' => $data['status'], 'owner_note' => $data['owner_note'] ?? $order->owner_note, 'handled_by_user_id' => $changed ? auth()->id() : $order->handled_by_user_id,
            'confirmed_at' => $data['status'] === 'confirmed' ? now() : $order->confirmed_at, 'completed_at' => in_array($data['status'], ['done', 'cancelled'], true) ? now() : $order->completed_at, 'updated_at' => now(),
        ]);

        return back()->with('success', 'Pesanan '.$order->number.' diperbarui.');
    }
}
