<?php

namespace App\Http\Controllers;

use App\Support\InboxSettings;
use App\Support\PublicCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class InboxController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $setting = InboxSettings::find($tenant->id);
        $status = in_array($request->query('status'), ['open', 'resolved', 'all'], true) ? $request->query('status') : 'open';
        $label = array_key_exists((string) $request->query('label'), InboxSettings::LABELS) ? $request->query('label') : null;
        $mine = $request->boolean('mine');

        $query = DB::table('inbox_conversations')->where('tenant_id', $tenant->id);
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        if ($label) {
            $query->where('label', $label);
        }
        if ($mine) {
            $query->where('assigned_user_id', $request->user()->id);
        }
        $slaCutoff = now()->subMinutes((int) ($setting->sla_minutes ?? 15));
        $conversations = $query->orderByDesc('last_message_at')->limit(100)->get()->map(function ($conversation) use ($slaCutoff) {
            $conversation->overdue = $conversation->status === 'open' && $conversation->awaiting_reply_since && $conversation->awaiting_reply_since <= $slaCutoff->toDateTimeString();

            return $conversation;
        })->sortByDesc('overdue')->values();
        $customerNames = DB::table('customers')->whereIn('id', $conversations->pluck('customer_id')->filter()->all())->pluck('name', 'id');

        $selected = null;
        $messages = collect();
        $profile = null;
        if ($request->query('c')) {
            $selected = DB::table('inbox_conversations')->where('tenant_id', $tenant->id)->where('id', $request->query('c'))->first();
            abort_unless($selected !== null, 404);
            if ($selected->unread_count > 0) {
                DB::table('inbox_conversations')->where('id', $selected->id)->update(['unread_count' => 0]);
                $selected->unread_count = 0;
            }
            $messages = DB::table('inbox_messages')->where('conversation_id', $selected->id)->orderByDesc('created_at')->limit(200)->get()->reverse()->values();
            $profile = $this->profile($tenant->id, $selected->customer_id);
        }

        return view('inbox.index', [
            'setting' => $setting, 'ready' => InboxSettings::isReady($setting), 'conversations' => $conversations, 'customerNames' => $customerNames,
            'selected' => $selected, 'messages' => $messages, 'profile' => $profile, 'status' => $status, 'label' => $label, 'mine' => $mine,
            'labels' => InboxSettings::LABELS, 'windowOpen' => $selected ? InboxSettings::windowOpen($selected->last_inbound_at) : false,
            'staff' => $this->staff($tenant->id), 'quickReplies' => DB::table('inbox_quick_replies')->where('tenant_id', $tenant->id)->orderBy('title')->get(),
            'catalogUrl' => $tenant->slug && PublicCatalog::settings($tenant)['enabled'] ? route('catalog.public', $tenant->slug) : null,
        ]);
    }

    /** Lightweight counter used by the page to refresh itself and show a badge. */
    public function poll(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $counts = InboxSettings::attentionCounts($tenant->id);
        $latest = $request->query('c')
            ? DB::table('inbox_conversations')->where('tenant_id', $tenant->id)->where('id', $request->query('c'))->value('last_message_at')
            : DB::table('inbox_conversations')->where('tenant_id', $tenant->id)->max('last_message_at');

        return response()->json($counts + ['latest' => $latest]);
    }

    public function send(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $conversation = $this->conversation($tenant->id, $id);
        $setting = InboxSettings::find($tenant->id);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        if (! InboxSettings::isReady($setting)) {
            return back()->withInput()->withErrors(['body' => 'WhatsApp belum aktif. Lengkapi pengaturan dulu.']);
        }
        if (! InboxSettings::windowOpen($conversation->last_inbound_at)) {
            return back()->withInput()->withErrors(['body' => 'Sudah lewat 24 jam sejak pesan terakhir pelanggan. Kirim template yang disetujui Meta lebih dulu.']);
        }
        try {
            $externalId = InboxSettings::client($setting)->sendText($conversation->contact_id, $data['body']);
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['body' => $exception->getMessage()]);
        }
        $this->recordOutbound($tenant->id, $conversation, 'text', $data['body'], $externalId, $request->user()->id);

        return redirect()->route('inbox.index', ['c' => $id]);
    }

    public function sendTemplate(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $conversation = $this->conversation($tenant->id, $id);
        $setting = InboxSettings::find($tenant->id);
        $data = $request->validate([
            'template_name' => ['required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'], 'language' => ['required', 'string', 'max:10', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'parameters' => ['nullable', 'string', 'max:1000'],
        ], ['template_name.regex' => 'Nama template hanya huruf kecil, angka, dan garis bawah, persis seperti di Meta.']);
        if (! InboxSettings::isReady($setting)) {
            return back()->withErrors(['template_name' => 'WhatsApp belum aktif. Lengkapi pengaturan dulu.']);
        }
        $parameters = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($data['parameters'] ?? '')) ?: []), fn (string $line) => $line !== ''));
        try {
            $externalId = InboxSettings::client($setting)->sendTemplate($conversation->contact_id, $data['template_name'], $data['language'], $parameters);
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['template_name' => $exception->getMessage()]);
        }
        $this->recordOutbound($tenant->id, $conversation, 'template', '[Template '.$data['template_name'].'] '.implode(' | ', $parameters), $externalId, $request->user()->id);

        return redirect()->route('inbox.index', ['c' => $id])->with('success', 'Template terkirim.');
    }

    public function assign(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $this->conversation($tenant->id, $id);
        $data = $request->validate(['assigned_user_id' => ['nullable', 'uuid']]);
        $userId = $data['assigned_user_id'] ?? null;
        abort_unless($userId === null || $this->staff($tenant->id)->contains('id', $userId), 422);
        DB::table('inbox_conversations')->where('id', $id)->update(['assigned_user_id' => $userId, 'updated_at' => now()]);

        return redirect()->route('inbox.index', ['c' => $id])->with('success', 'Penugasan chat diperbarui.');
    }

    public function label(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $this->conversation($tenant->id, $id);
        $data = $request->validate(['label' => ['nullable', Rule::in(array_keys(InboxSettings::LABELS))]]);
        DB::table('inbox_conversations')->where('id', $id)->update(['label' => $data['label'] ?? null, 'updated_at' => now()]);

        return redirect()->route('inbox.index', ['c' => $id]);
    }

    public function resolve(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $this->conversation($tenant->id, $id);
        DB::table('inbox_conversations')->where('id', $id)->update(['status' => 'resolved', 'awaiting_reply_since' => null, 'unread_count' => 0, 'updated_at' => now()]);

        return redirect()->route('inbox.index')->with('success', 'Chat ditandai selesai.');
    }

    public function reopen(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $this->conversation($tenant->id, $id);
        DB::table('inbox_conversations')->where('id', $id)->update(['status' => 'open', 'updated_at' => now()]);

        return redirect()->route('inbox.index', ['c' => $id]);
    }

    public function settings(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $setting = InboxSettings::find($tenant->id);

        return view('inbox.settings', [
            'setting' => $setting, 'verifyToken' => $setting->verify_token ?? null, 'webhookUrl' => route('webhooks.whatsapp', $tenant->id),
            'hasCredentials' => $setting && $setting->access_token && $setting->app_secret,
            'quickReplies' => DB::table('inbox_quick_replies')->where('tenant_id', $tenant->id)->orderBy('title')->get(),
        ]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'phone_number_id' => ['nullable', 'string', 'max:64', 'regex:/^\d+$/'], 'access_token' => ['nullable', 'string', 'max:1000'], 'app_secret' => ['nullable', 'string', 'max:200'],
            'is_active' => ['nullable', 'boolean'], 'auto_reply_enabled' => ['nullable', 'boolean'], 'auto_reply_text' => ['nullable', 'string', 'max:1000'],
            'open_time' => ['required', 'date_format:H:i'], 'close_time' => ['required', 'date_format:H:i', 'after:open_time'],
            'open_days' => ['nullable', 'array'], 'open_days.*' => ['integer', 'between:1,7'], 'sla_minutes' => ['required', 'integer', 'between:1,1440'],
        ], ['phone_number_id.regex' => 'Phone number ID hanya berisi angka.', 'close_time.after' => 'Jam tutup harus setelah jam buka.']);
        $existing = InboxSettings::find($tenant->id);
        $token = ! empty($data['access_token']) ? Crypt::encryptString($data['access_token']) : ($existing->access_token ?? null);
        $secret = ! empty($data['app_secret']) ? Crypt::encryptString($data['app_secret']) : ($existing->app_secret ?? null);
        $phoneNumberId = $data['phone_number_id'] ?? ($existing->phone_number_id ?? null);
        $ready = $phoneNumberId && $token && $secret;
        $autoReply = ! empty($data['auto_reply_enabled']) && ! empty($data['auto_reply_text']);
        $now = now();

        DB::table('whatsapp_settings')->updateOrInsert(['tenant_id' => $tenant->id], [
            'id' => $existing->id ?? (string) Str::uuid(), 'phone_number_id' => $phoneNumberId, 'access_token' => $token, 'app_secret' => $secret,
            'verify_token' => $existing->verify_token ?? Str::random(32), 'is_active' => ! empty($data['is_active']) && $ready,
            'auto_reply_enabled' => $autoReply, 'auto_reply_text' => $data['auto_reply_text'] ?? null, 'open_time' => $data['open_time'], 'close_time' => $data['close_time'],
            'open_days' => implode(',', collect($data['open_days'] ?? [])->map(fn ($day) => (int) $day)->unique()->sort()->all()), 'sla_minutes' => (int) $data['sla_minutes'],
            'created_at' => $existing->created_at ?? $now, 'updated_at' => $now,
        ]);

        return back()->with('success', ! empty($data['is_active']) && ! $ready ? 'Pengaturan disimpan. WhatsApp belum aktif: lengkapi Phone number ID, access token, dan app secret.' : 'Pengaturan WhatsApp disimpan.');
    }

    public function storeQuickReply(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['title' => ['required', 'string', 'max:80'], 'body' => ['required', 'string', 'max:1000']]);
        DB::table('inbox_quick_replies')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'title' => $data['title'], 'body' => $data['body'], 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Balasan cepat ditambahkan.');
    }

    public function destroyQuickReply(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        DB::table('inbox_quick_replies')->where('tenant_id', $tenant->id)->where('id', $id)->delete();

        return back()->with('success', 'Balasan cepat dihapus.');
    }

    private function conversation(string $tenantId, string $id): object
    {
        $conversation = DB::table('inbox_conversations')->where('tenant_id', $tenantId)->where('id', $id)->first();
        abort_unless($conversation !== null, 404);

        return $conversation;
    }

    private function recordOutbound(string $tenantId, object $conversation, string $type, string $body, string $externalId, string $userId): void
    {
        DB::table('inbox_messages')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'conversation_id' => $conversation->id, 'direction' => 'out', 'type' => $type, 'body' => $body,
            'external_id' => $externalId, 'status' => 'sent', 'sent_by_user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inbox_conversations')->where('id', $conversation->id)->update([
            'last_message_at' => now(), 'last_message_preview' => Str::limit('Anda: '.$body, 150, '…'), 'awaiting_reply_since' => null, 'unread_count' => 0,
            'assigned_user_id' => $conversation->assigned_user_id ?? $userId, 'updated_at' => now(),
        ]);
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function staff(string $tenantId)
    {
        return DB::table('tenant_user')->join('users', 'users.id', '=', 'tenant_user.user_id')->where('tenant_user.tenant_id', $tenantId)->where('tenant_user.status', 'active')
            ->select('users.id', 'users.name')->orderBy('users.name')->get();
    }

    /** @return array<string, mixed>|null */
    private function profile(string $tenantId, ?string $customerId): ?array
    {
        if (! $customerId) {
            return null;
        }
        $customer = DB::table('customers')->where('tenant_id', $tenantId)->where('id', $customerId)->first();
        if (! $customer) {
            return null;
        }

        return [
            'customer' => $customer,
            'sales' => DB::table('sales')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->orderByDesc('sold_at')->limit(5)->get(['id', 'sale_number', 'grand_total', 'sold_at', 'status']),
            'outstanding' => CustomerController::outstandingFor($tenantId, $customerId),
            'installments' => DB::table('installment_contracts')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->whereIn('status', ['active', 'approved'])->get(['id', 'contract_number', 'status']),
        ];
    }
}
