<?php

namespace App\Http\Controllers;

use App\Support\AdPlanner;
use App\Support\DineIn;
use App\Support\SocialPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SocialPostController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? Carbon::createFromFormat('Y-m-d', $request->query('month').'-01', $tenant->timezone)->startOfDay() : Carbon::now($tenant->timezone)->startOfMonth();
        $posts = DB::table('social_posts')->where('tenant_id', $tenant->id)->orderByRaw('scheduled_at IS NULL')->orderBy('scheduled_at')->orderByDesc('created_at')->limit(300)->get();
        $targets = DB::table('social_post_targets')->where('tenant_id', $tenant->id)->whereIn('post_id', $posts->pluck('id'))->get()->groupBy('post_id');
        $posts = $posts->map(function ($post) use ($targets, $tenant) {
            $post->targets = $targets->get($post->id, collect());
            $post->scheduledLocal = $post->scheduled_at ? Carbon::parse($post->scheduled_at)->timezone($tenant->timezone) : null;
            $post->engagement = (int) $post->targets->sum(fn ($t) => $t->likes + $t->comments + $t->clicks);

            return $post;
        });
        $now = Carbon::now($tenant->timezone);
        $due = $posts->filter(fn ($post) => $post->status !== 'done' && $post->scheduledLocal && $post->scheduledLocal->lessThanOrEqualTo($now));
        $byDay = $posts->filter(fn ($post) => $post->scheduledLocal && $post->scheduledLocal->isSameMonth($month))->groupBy(fn ($post) => $post->scheduledLocal->day);

        $top = DB::table('social_posts')->join('social_post_targets', 'social_post_targets.post_id', '=', 'social_posts.id')->join('product_variants', 'product_variants.id', '=', 'social_posts.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')->where('social_posts.tenant_id', $tenant->id)->where('social_post_targets.status', 'published')
            ->groupBy('products.id', 'products.name')->selectRaw('products.name, SUM(social_post_targets.likes + social_post_targets.comments + social_post_targets.clicks) as engagement')
            ->orderByDesc('engagement')->limit(5)->get();

        return view('social.index', ['posts' => $posts, 'due' => $due, 'byDay' => $byDay, 'month' => $month, 'top' => $top]);
    }

    public function create(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $products = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('product_variants.tenant_id', $tenant->id)
            ->where('product_variants.is_active', true)->where('products.is_active', true)->whereNull('products.deleted_at')->orderBy('products.name')
            ->get(['product_variants.id', 'products.name', 'product_variants.name as variant_name']);

        return view('social.create', ['products' => $products]);
    }

    public function compose(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['product_variant_id' => ['nullable', 'uuid'], 'template' => ['required', 'in:'.implode(',', array_keys(SocialPlanner::TEMPLATES))], 'voucher_code' => ['nullable', 'string', 'max:40']]);

        return response()->json($this->composeFor($request, $data['product_variant_id'] ?? null, $data['template'], $this->voucher($tenant->id, $data['voucher_code'] ?? null)));
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'], 'product_variant_id' => ['nullable', 'uuid'], 'template' => ['required', 'in:'.implode(',', array_keys(SocialPlanner::TEMPLATES))],
            'caption' => ['nullable', 'string', 'max:2200'], 'hashtags' => ['nullable', 'string', 'max:400'], 'voucher_code' => ['nullable', 'string', 'max:40'],
            'platforms' => ['required', 'array', 'min:1'], 'platforms.*' => ['in:'.implode(',', array_keys(SocialPlanner::PLATFORMS))],
            'scheduled_at' => ['nullable', 'date'], 'media' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:6144'],
        ]);
        $voucher = $this->voucher($tenant->id, $data['voucher_code'] ?? null);
        $composed = $this->composeFor($request, $data['product_variant_id'] ?? null, $data['template'], $voucher);
        $id = (string) Str::uuid();
        $mediaPath = $request->file('media') ? $request->file('media')->storeAs('social/'.$tenant->id, $id.'.'.$request->file('media')->extension(), 'local') : null;
        $scheduled = ! empty($data['scheduled_at']) ? Carbon::parse($data['scheduled_at'], $tenant->timezone)->setTimezone(config('app.timezone')) : null;

        DB::transaction(function () use ($id, $tenant, $data, $composed, $voucher, $mediaPath, $scheduled) {
            DB::table('social_posts')->insert([
                'id' => $id, 'tenant_id' => $tenant->id, 'product_variant_id' => $data['product_variant_id'] ?? null, 'created_by_user_id' => auth()->id(), 'title' => $data['title'],
                'caption' => trim((string) ($data['caption'] ?? '')) !== '' ? $data['caption'] : $composed['caption'],
                'hashtags' => trim((string) ($data['hashtags'] ?? '')) !== '' ? $data['hashtags'] : $composed['hashtags'], 'media_path' => $mediaPath, 'link_url' => $composed['link'],
                'tracking_code' => $this->uniqueCode($tenant->id), 'voucher_code' => $voucher, 'scheduled_at' => $scheduled, 'status' => $scheduled ? 'scheduled' : 'draft',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (array_unique($data['platforms']) as $platform) {
                DB::table('social_post_targets')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'post_id' => $id, 'platform' => $platform, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        return redirect()->route('social.show', $id)->with('success', 'Konten disiapkan. Salin caption dan unggah di tiap platform.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $post = $this->post($request, $id);
        $targets = DB::table('social_post_targets')->where('post_id', $post->id)->get()->keyBy('platform');
        $cards = [];
        foreach ($targets as $platform => $target) {
            $text = SocialPlanner::textFor($platform, $post);
            $cards[] = ['platform' => $platform, 'rule' => SocialPlanner::PLATFORMS[$platform], 'target' => $target, 'text' => $text, 'composer' => SocialPlanner::composerUrl($platform, $text, $post->link_url)];
        }
        $from = Carbon::parse($post->created_at, $tenant->timezone)->startOfDay();
        $attributed = $post->voucher_code ? (float) DB::table('sales')->where('tenant_id', $tenant->id)->where('voucher_code', $post->voucher_code)->whereIn('status', ['completed', 'partially_returned'])
            ->where('sold_at', '>=', $from)->sum(DB::raw('grand_total - returned_total')) : 0.0;
        $chats = (int) DB::table('inbox_messages')->where('tenant_id', $tenant->id)->where('direction', 'in')->where('body', 'like', '%'.$post->tracking_code.'%')->distinct()->count('conversation_id');
        $whatsapp = AdPlanner::whatsappLink($tenant->phone, 'Halo, saya lihat: '.$post->title.'. Kode: '.$post->tracking_code);

        return view('social.show', ['post' => $post, 'cards' => $cards, 'attributed' => $attributed, 'chats' => $chats, 'whatsappLink' => $whatsapp,
            'scheduledLocal' => $post->scheduled_at ? Carbon::parse($post->scheduled_at)->timezone($tenant->timezone) : null]);
    }

    public function markTarget(Request $request, string $id, string $platform): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $post = $this->post($request, $id);
        $data = $request->validate([
            'action' => ['required', 'in:posted,failed,skipped,reset'], 'external_url' => ['nullable', 'url', 'max:400'], 'failure_reason' => ['nullable', 'string', 'max:255'],
        ]);
        $target = DB::table('social_post_targets')->where('post_id', $post->id)->where('platform', $platform)->first();
        abort_unless($target, 404);
        $values = match ($data['action']) {
            'posted' => ['status' => 'published', 'published_at' => Carbon::now(), 'external_url' => $data['external_url'] ?? null, 'failure_reason' => null],
            'failed' => ['status' => 'failed', 'failure_reason' => $data['failure_reason'] ?: 'Gagal diposting.', 'published_at' => null],
            'skipped' => ['status' => 'skipped', 'published_at' => null, 'failure_reason' => null],
            default => ['status' => 'pending', 'published_at' => null, 'external_url' => null, 'failure_reason' => null],
        };
        DB::table('social_post_targets')->where('id', $target->id)->update($values + ['updated_at' => now()]);
        $open = DB::table('social_post_targets')->where('post_id', $post->id)->whereIn('status', ['pending', 'failed'])->count();
        DB::table('social_posts')->where('id', $post->id)->update(['status' => $open === 0 ? 'done' : ($post->scheduled_at ? 'scheduled' : 'draft'), 'updated_at' => now()]);
        $this->audit($request, 'social_post.'.$data['action'], $post->id, ['platform' => $platform]);

        return back()->with('success', 'Status '.SocialPlanner::PLATFORMS[$platform]['label'].' diperbarui.');
    }

    public function updateMetrics(Request $request, string $id, string $platform): RedirectResponse
    {
        $post = $this->post($request, $id);
        $data = $request->validate(['reach' => ['nullable', 'integer', 'min:0'], 'likes' => ['nullable', 'integer', 'min:0'], 'comments' => ['nullable', 'integer', 'min:0'], 'clicks' => ['nullable', 'integer', 'min:0']]);
        $updated = DB::table('social_post_targets')->where('post_id', $post->id)->where('platform', $platform)->update([
            'reach' => (int) ($data['reach'] ?? 0), 'likes' => (int) ($data['likes'] ?? 0), 'comments' => (int) ($data['comments'] ?? 0), 'clicks' => (int) ($data['clicks'] ?? 0), 'updated_at' => now(),
        ]);
        abort_unless($updated, 404);

        return back()->with('success', 'Insight disimpan.');
    }

    public function media(Request $request, string $id): StreamedResponse
    {
        $post = $this->post($request, $id);
        abort_unless($post->media_path && Storage::disk('local')->exists($post->media_path), 404);

        return Storage::disk('local')->response($post->media_path, null, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $post = $this->post($request, $id);
        if ($post->media_path) {
            Storage::disk('local')->delete($post->media_path);
        }
        DB::table('social_posts')->where('id', $post->id)->delete();
        $this->audit($request, 'social_post.deleted', $post->id, ['title' => $post->title]);

        return redirect()->route('social.index')->with('success', 'Konten dihapus.');
    }

    /** @return array{caption: string, hashtags: string, link: ?string} */
    private function composeFor(Request $request, ?string $variantId, string $template, ?string $voucher): array
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $product = null;
        $price = null;
        $stock = null;
        $link = null;
        if ($variantId) {
            $product = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('product_variants.tenant_id', $tenant->id)->where('product_variants.id', $variantId)
                ->first(['product_variants.id', 'products.id as product_id', 'products.name', 'products.base_unit_id', 'products.track_stock']);
            abort_unless($product, 404);
            $price = DineIn::retailPrice($tenant->id, $outlet->id, $product->id, $product->base_unit_id, now($tenant->timezone));
            $stock = $product->track_stock ? (float) DB::table('stock_balances')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('product_variant_id', $product->id)->value('quantity_on_hand') : null;
            $catalog = json_decode((string) $tenant->settings, true)['catalog_enabled'] ?? false;
            $link = $catalog && $tenant->slug ? route('catalog.product', [$tenant->slug, $product->product_id]) : null;
        }
        $composed = SocialPlanner::compose(['product' => $product->name ?? null, 'price' => $price, 'stock' => $stock, 'store' => $tenant->name, 'template' => $template, 'voucher' => $voucher]);

        return $composed + ['link' => $link];
    }

    private function voucher(string $tenantId, ?string $code): ?string
    {
        if ($code === null || trim($code) === '') {
            return null;
        }
        $code = strtoupper(trim($code));
        if (! DB::table('loyalty_vouchers')->where('tenant_id', $tenantId)->where('code', $code)->exists()) {
            throw ValidationException::withMessages(['voucher_code' => 'Kode voucher belum ada. Buat dulu di menu Loyalitas atau kosongkan.']);
        }

        return $code;
    }

    private function uniqueCode(string $tenantId): string
    {
        do {
            $code = SocialPlanner::trackingCode();
        } while (DB::table('social_posts')->where('tenant_id', $tenantId)->where('tracking_code', $code)->exists());

        return $code;
    }

    private function post(Request $request, string $id): object
    {
        $post = DB::table('social_posts')->where('tenant_id', $request->attributes->get('tenant')->id)->where('id', $id)->first();
        abort_unless($post, 404);

        return $post;
    }

    /** @param array<string, mixed> $after */
    private function audit(Request $request, string $action, string $subjectId, array $after): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $request->attributes->get('tenant')->id, 'outlet_id' => $request->attributes->get('outlet')->id, 'actor_user_id' => auth()->id(),
            'action' => $action, 'subject_type' => 'social_post', 'subject_id' => $subjectId, 'after' => json_encode($after), 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
