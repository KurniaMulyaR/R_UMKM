<?php

namespace App\Http\Controllers;

use App\Support\InboxSender;
use App\Support\InboxSettings;
use App\Support\PublicCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class InboxController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $setting = InboxSettings::find($tenant->id);
        $status = in_array($request->query('status'), ['open', 'resolved', 'all'], true) ? $request->query('status') : 'open';
        $label = array_key_exists((string) $request->query('label'), InboxSettings::LABELS) ? $request->query('label') : null;
        $mine = $request->boolean('mine');
        $channel = in_array($request->query('channel'), ['whatsapp', 'instagram', 'facebook', 'comments'], true) ? $request->query('channel') : null;

        $query = DB::table('inbox_conversations')->where('tenant_id', $tenant->id);
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        if ($label) {
            $query->where('label', $label);
        }
        if ($channel === 'comments') {
            $query->whereIn('channel', InboxSettings::COMMENT_CHANNELS);
        } elseif ($channel) {
            $query->where('channel', $channel);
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

        $mode = $selected ? InboxSettings::sendMode($selected) : 'closed';
        $snippets = [];
        if ($profile) {
            $first = explode(' ', trim($profile['customer']->name))[0];
            if ($profile['outstanding'] > 0) {
                $snippets['Tagihan'] = 'Halo '.$first.', tagihan berjalan Kakak di '.$tenant->name.' sebesar Rp '.number_format($profile['outstanding'], 0, ',', '.').'. Mohon konfirmasi jika sudah dibayar. Terima kasih.';
            }
            if ($last = $profile['sales']->first()) {
                $remaining = max(0, (float) $last->grand_total - (float) $last->paid_total);
                $snippets['Status pesanan'] = 'Pesanan '.$last->sale_number.' ('.Carbon::parse($last->sold_at)->format('d M Y').') total Rp '.number_format((float) $last->grand_total, 0, ',', '.')
                    .($remaining > 0 ? ', sudah dibayar Rp '.number_format((float) $last->paid_total, 0, ',', '.').', sisa Rp '.number_format($remaining, 0, ',', '.').'.' : ', sudah lunas.');
            }
        }

        return view('inbox.index', [
            'setting' => $setting, 'ready' => $selected ? InboxSettings::channelReady($setting, $selected->channel) : InboxSettings::isReady($setting), 'conversations' => $conversations,
            'customerNames' => $customerNames, 'selected' => $selected, 'messages' => $messages, 'profile' => $profile, 'status' => $status, 'label' => $label, 'mine' => $mine,
            'channel' => $channel, 'channels' => InboxSettings::CHANNELS, 'labels' => InboxSettings::LABELS, 'sendMode' => $mode, 'snippets' => $snippets,
            'aiReady' => InboxSettings::aiReady($setting), 'canPrivateReply' => $selected ? $this->canPrivateReply($selected) : false,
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
        if (! InboxSettings::channelReady($setting, $conversation->channel)) {
            return back()->withInput()->withErrors(['body' => 'Kanal ini belum aktif. Lengkapi pengaturannya dulu.']);
        }
        $mode = InboxSettings::sendMode($conversation);
        if ($mode === 'template') {
            return back()->withInput()->withErrors(['body' => 'Sudah lewat 24 jam sejak pesan terakhir pelanggan. Kirim template yang disetujui Meta lebih dulu.']);
        }
        if ($mode === 'closed') {
            return back()->withInput()->withErrors(['body' => 'Jendela balas 7 hari sudah tutup. Tunggu pelanggan menulis lagi.']);
        }
        try {
            $externalId = InboxSender::sendText($setting, $conversation, $data['body'], $mode);
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['body' => $exception->getMessage()]);
        }
        $this->recordOutbound($tenant->id, $conversation, 'text', $data['body'], $externalId, $request->user()->id);

        return redirect()->route('inbox.index', ['c' => $id]);
    }

    public function sendFile(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $conversation = $this->conversation($tenant->id, $id);
        $setting = InboxSettings::find($tenant->id);
        $data = $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,pdf,doc,docx,xls,xlsx'], 'caption' => ['nullable', 'string', 'max:1000']]);
        if ($conversation->channel !== 'whatsapp' || ! InboxSettings::isReady($setting)) {
            return back()->withErrors(['file' => 'Kirim gambar dan berkas baru tersedia untuk chat WhatsApp yang sudah aktif.']);
        }
        if (InboxSettings::sendMode($conversation) !== 'free') {
            return back()->withErrors(['file' => 'Sudah lewat 24 jam sejak pesan terakhir pelanggan. Kirim template dulu.']);
        }
        $file = $request->file('file');
        $mime = (string) $file->getMimeType();
        $kind = str_starts_with($mime, 'image/') ? 'image' : 'document';
        if ($kind === 'image' && $file->getSize() > 5 * 1024 * 1024) {
            return back()->withErrors(['file' => 'Gambar maksimal 5 MB.']);
        }
        $name = $file->getClientOriginalName();
        try {
            $client = InboxSettings::client($setting);
            $mediaId = $client->uploadMedia((string) file_get_contents($file->getRealPath()), $mime, $name);
            $externalId = $client->sendMedia($conversation->contact_id, $kind, $mediaId, $data['caption'] ?? null, $name);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['file' => $exception->getMessage()]);
        }
        $path = Storage::disk('local')->putFileAs('inbox/'.$tenant->id, $file, Str::uuid().'.'.$file->extension());
        $this->recordOutbound($tenant->id, $conversation, $kind, ($data['caption'] ?? '') !== '' ? $data['caption'] : ($kind === 'image' ? '[Gambar]' : '[Dokumen '.$name.']'),
            $externalId, $request->user()->id, ['media_path' => $path, 'media_mime' => $mime, 'media_name' => $name]);

        return redirect()->route('inbox.index', ['c' => $id]);
    }

    public function privateReply(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $conversation = $this->conversation($tenant->id, $id);
        $setting = InboxSettings::find($tenant->id);
        $data = $request->validate(['body' => ['required', 'string', 'max:1000']]);
        if (! $this->canPrivateReply($conversation) || ! InboxSettings::channelReady($setting, $conversation->channel)) {
            return back()->withInput()->withErrors(['body' => 'Private Reply hanya bisa sekali, dalam 7 hari sejak komentar, dan setelah Instagram/Facebook diaktifkan.']);
        }
        try {
            $asset = $conversation->channel === 'ig_comment' ? $setting->ig_account_id : $setting->fb_page_id;
            $externalId = InboxSettings::meta($setting)->privateReply((string) $asset, $conversation->contact_id, $data['body']);
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['body' => $exception->getMessage()]);
        }
        $this->recordOutbound($tenant->id, $conversation, 'private_reply', $data['body'], $externalId, $request->user()->id);

        return redirect()->route('inbox.index', ['c' => $id])->with('success', 'Pesan pribadi terkirim. Percakapan berlanjut setelah pelanggan membalas.');
    }

    /** Drafts a reply with Claude. The draft only fills the reply box; a person must read and send it. */
    public function suggest(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $conversation = $this->conversation($tenant->id, $id);
        $setting = InboxSettings::find($tenant->id);
        if (! InboxSettings::aiReady($setting)) {
            return back()->withErrors(['body' => 'Saran balasan AI belum diaktifkan di Pengaturan WhatsApp.']);
        }
        $history = DB::table('inbox_messages')->where('conversation_id', $id)->orderByDesc('created_at')->limit(12)->get()->reverse()
            ->map(fn ($message) => ($message->direction === 'in' ? 'Pelanggan' : 'Toko').': '.$message->body)->implode("\n");
        $system = 'Kamu admin chat toko "'.$tenant->name.'". Tulis satu balasan dalam bahasa Indonesia yang sopan, ramah, dan singkat (maksimal 3 kalimat). '
            .'Jangan mengarang harga, stok, jam buka, atau janji yang tidak ada di percakapan; kalau belum tahu, bilang akan dicek dulu. Tulis isi balasannya saja.';
        try {
            $draft = InboxSettings::claude($setting)->draft($system, "Percakapan terakhir:\n".$history."\n\nTulis balasan toko berikutnya.");
        } catch (RuntimeException $exception) {
            return back()->withErrors(['body' => $exception->getMessage()]);
        }

        return redirect()->route('inbox.index', ['c' => $id])->withInput(['body' => $draft])->with('success', 'Draf saran AI sudah diisi di kotak balasan. Baca dan ubah dulu sebelum dikirim.');
    }

    /** Streams an attachment (inbound from Meta, or an uploaded outbound file) to a signed-in staff member. */
    public function media(Request $request, string $messageId): Response
    {
        $tenant = $request->attributes->get('tenant');
        $message = DB::table('inbox_messages')->where('tenant_id', $tenant->id)->where('id', $messageId)->first();
        abort_unless($message !== null, 404);
        $mime = (string) $message->media_mime;
        try {
            if ($message->media_path) {
                abort_unless(Storage::disk('local')->exists($message->media_path), 404);
                $body = Storage::disk('local')->get($message->media_path);
            } elseif ($message->media_url && str_starts_with($message->media_url, 'https://')) {
                $remote = Http::timeout(20)->get($message->media_url)->throw();
                $body = $remote->body();
                $mime = $mime ?: (string) $remote->header('Content-Type');
            } elseif ($message->media_id) {
                $setting = InboxSettings::find($tenant->id);
                abort_unless(InboxSettings::isReady($setting), 404);
                $download = InboxSettings::client($setting)->downloadMedia($message->media_id);
                $body = $download['body'];
                $mime = $mime ?: $download['mime'];
            } else {
                abort(404);
            }
        } catch (\Illuminate\Http\Client\RequestException|RuntimeException) {
            abort(404);
        }
        $inline = (bool) preg_match('#^(image/(jpeg|png|gif|webp)|audio/[\w.+-]+|video/mp4|application/pdf)(;|$)#', $mime);

        return response($body, 200, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => 'sandbox',
            'Cache-Control' => 'private, max-age=3600', 'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.addcslashes($message->media_name ?: 'lampiran', '"\\').'"',
        ]);
    }

    /** Product search for the "sisipkan harga" quick action (products shown in the online catalog). */
    public function products(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $search = trim((string) $request->query('q', ''));
        if (mb_strlen($search) < 2) {
            return response()->json([]);
        }

        return response()->json(PublicCatalog::products($tenant, $search)->take(8)->map(fn ($product) => [
            'name' => $product->name,
            'text' => $product->name.' — '.($product->has_price_range ? 'mulai ' : '').'Rp '.number_format($product->price, 0, ',', '.').($product->unit_symbol ? '/'.$product->unit_symbol : '').($product->available ? ' (tersedia)' : ' (stok habis)'),
        ])->values());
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
        if ($conversation->channel !== 'whatsapp' || ! InboxSettings::isReady($setting)) {
            return back()->withErrors(['template_name' => 'Template hanya untuk chat WhatsApp yang sudah aktif.']);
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
            'hasCredentials' => $setting && $setting->access_token && $setting->app_secret, 'hasPageToken' => $setting && $setting->page_access_token,
            'hasAiKey' => $setting && $setting->ai_api_key, 'metaWebhookUrl' => route('webhooks.meta', $tenant->id), 'templateTexts' => \App\Support\WhatsAppReminder::TEMPLATE_TEXTS,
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
            'owner_notify_enabled' => ['nullable', 'boolean'], 'owner_notify_phone' => ['nullable', 'string', 'max:32', 'regex:/^[0-9+\-\s()]+$/'],
            'owner_notify_template' => ['nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'], 'owner_notify_language' => ['nullable', 'string', 'max:10', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'owner_notify_keywords' => ['nullable', 'string', 'max:255'], 'owner_notify_interval_minutes' => ['nullable', 'integer', 'between:1,1440'],
            'digest_enabled' => ['nullable', 'boolean'], 'digest_email' => ['nullable', 'email', 'max:190'],
            'ai_enabled' => ['nullable', 'boolean'], 'ai_api_key' => ['nullable', 'string', 'max:300'],
            'reminder_enabled' => ['nullable', 'boolean'], 'reminder_installment_template' => ['nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'reminder_rental_template' => ['nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'], 'reminder_asset_template' => ['nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'], 'reminder_asset_days_before' => ['nullable', 'integer', 'between:0,14'], 'reminder_asset_doc_template' => ['nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'], 'reminder_language' => ['nullable', 'string', 'max:10', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'reminder_installment_days_before' => ['nullable', 'integer', 'between:0,14'], 'reminder_rental_days_before' => ['nullable', 'integer', 'between:0,14'], 'reminder_send_hour' => ['nullable', 'integer', 'between:0,23'],
            'meta_enabled' => ['nullable', 'boolean'], 'page_access_token' => ['nullable', 'string', 'max:1000'],
            'fb_page_id' => ['nullable', 'string', 'max:64', 'regex:/^\d+$/'], 'ig_account_id' => ['nullable', 'string', 'max:64', 'regex:/^\d+$/'],
        ], [
            'phone_number_id.regex' => 'Phone number ID hanya berisi angka.', 'close_time.after' => 'Jam tutup harus setelah jam buka.',
            'reminder_installment_template.regex' => 'Nama template pengingat hanya huruf kecil, angka, dan garis bawah.', 'reminder_rental_template.regex' => 'Nama template pengingat hanya huruf kecil, angka, dan garis bawah.',
            'owner_notify_template.regex' => 'Nama template hanya huruf kecil, angka, dan garis bawah, persis seperti di Meta.',
            'fb_page_id.regex' => 'Page ID hanya berisi angka.', 'ig_account_id.regex' => 'Instagram account ID hanya berisi angka.',
        ]);
        $existing = InboxSettings::find($tenant->id);
        $keep = fn (string $field, ?string $plain) => $plain ? Crypt::encryptString($plain) : ($existing->{$field} ?? null);
        $token = $keep('access_token', $data['access_token'] ?? null);
        $secret = $keep('app_secret', $data['app_secret'] ?? null);
        $pageToken = $keep('page_access_token', $data['page_access_token'] ?? null);
        $aiKey = $keep('ai_api_key', $data['ai_api_key'] ?? null);
        $phoneNumberId = $data['phone_number_id'] ?? ($existing->phone_number_id ?? null);
        $fbPageId = $data['fb_page_id'] ?? null;
        $igAccountId = $data['ig_account_id'] ?? null;
        $ready = $phoneNumberId && $token && $secret;
        $metaReady = $pageToken && $secret && ($fbPageId || $igAccountId);
        $autoReply = ! empty($data['auto_reply_enabled']) && ! empty($data['auto_reply_text']);
        $now = now();

        DB::table('whatsapp_settings')->updateOrInsert(['tenant_id' => $tenant->id], [
            'id' => $existing->id ?? (string) Str::uuid(), 'phone_number_id' => $phoneNumberId, 'access_token' => $token, 'app_secret' => $secret,
            'verify_token' => $existing->verify_token ?? Str::random(32), 'is_active' => ! empty($data['is_active']) && $ready,
            'auto_reply_enabled' => $autoReply, 'auto_reply_text' => $data['auto_reply_text'] ?? null, 'open_time' => $data['open_time'], 'close_time' => $data['close_time'],
            'open_days' => implode(',', collect($data['open_days'] ?? [])->map(fn ($day) => (int) $day)->unique()->sort()->all()), 'sla_minutes' => (int) $data['sla_minutes'],
            'owner_notify_enabled' => ! empty($data['owner_notify_enabled']) && ! empty($data['owner_notify_phone']) && ! empty($data['owner_notify_template']),
            'owner_notify_phone' => $data['owner_notify_phone'] ?? null, 'owner_notify_template' => $data['owner_notify_template'] ?? null,
            'owner_notify_language' => ($data['owner_notify_language'] ?? null) ?: 'id', 'owner_notify_keywords' => $data['owner_notify_keywords'] ?? null,
            'owner_notify_interval_minutes' => (int) ($data['owner_notify_interval_minutes'] ?? 30) ?: 30,
            'digest_enabled' => ! empty($data['digest_enabled']) && ! empty($data['digest_email']), 'digest_email' => $data['digest_email'] ?? null,
            'ai_enabled' => ! empty($data['ai_enabled']) && $aiKey, 'ai_api_key' => $aiKey,
            'reminder_enabled' => ! empty($data['reminder_enabled']) && $ready, 'reminder_installment_template' => $data['reminder_installment_template'] ?? 'pengingat_cicilan',
            'reminder_rental_template' => $data['reminder_rental_template'] ?? 'pengingat_sewa', 'reminder_asset_template' => $data['reminder_asset_template'] ?? 'pengingat_servis_aset', 'reminder_asset_days_before' => (int) ($data['reminder_asset_days_before'] ?? 3), 'reminder_asset_doc_template' => $data['reminder_asset_doc_template'] ?? 'pengingat_dokumen_aset', 'reminder_language' => ($data['reminder_language'] ?? null) ?: 'id',
            'reminder_installment_days_before' => (int) ($data['reminder_installment_days_before'] ?? 2), 'reminder_rental_days_before' => (int) ($data['reminder_rental_days_before'] ?? 1),
            'reminder_send_hour' => (int) ($data['reminder_send_hour'] ?? 8),
            'meta_enabled' => ! empty($data['meta_enabled']) && $metaReady, 'page_access_token' => $pageToken, 'fb_page_id' => $fbPageId, 'ig_account_id' => $igAccountId,
            'created_at' => $existing->created_at ?? $now, 'updated_at' => $now,
        ]);

        $incomplete = (! empty($data['is_active']) && ! $ready) || (! empty($data['meta_enabled']) && ! $metaReady) || (! empty($data['ai_enabled']) && ! $aiKey);

        return back()->with('success', $incomplete ? 'Pengaturan disimpan, tapi ada kanal yang belum aktif karena kuncinya belum lengkap.' : 'Pengaturan kotak masuk disimpan.');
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

    private function canPrivateReply(object $conversation): bool
    {
        return in_array($conversation->channel, InboxSettings::COMMENT_CHANNELS, true)
            && $conversation->last_inbound_at && Carbon::parse($conversation->last_inbound_at)->addDays(InboxSettings::HUMAN_AGENT_DAYS)->greaterThan(now())
            && ! DB::table('inbox_messages')->where('conversation_id', $conversation->id)->where('type', 'private_reply')->exists();
    }

    private function conversation(string $tenantId, string $id): object
    {
        $conversation = DB::table('inbox_conversations')->where('tenant_id', $tenantId)->where('id', $id)->first();
        abort_unless($conversation !== null, 404);

        return $conversation;
    }

    /** @param  array<string, string>  $media */
    private function recordOutbound(string $tenantId, object $conversation, string $type, string $body, string $externalId, string $userId, array $media = []): void
    {
        DB::table('inbox_messages')->insert($media + [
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
            'sales' => DB::table('sales')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->orderByDesc('sold_at')->limit(5)->get(['id', 'sale_number', 'grand_total', 'paid_total', 'sold_at', 'status']),
            'outstanding' => CustomerController::outstandingFor($tenantId, $customerId),
            'installments' => DB::table('installment_contracts')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->whereIn('status', ['active', 'approved'])->get(['id', 'contract_number', 'status']),
        ];
    }
}
