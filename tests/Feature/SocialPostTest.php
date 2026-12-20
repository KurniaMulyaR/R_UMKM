<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SocialPostTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Sosial', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), ['name' => 'Beras Premium', 'sku' => 'BERAS', 'unit_id' => DB::table('units')->value('id'), 'price' => 75000, 'cost_price' => 60000, 'initial_stock' => 5])->assertRedirect(route('products.index'));
        $this->variantId = (string) DB::table('product_variants')->value('id');
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + ['title' => 'Promo beras', 'product_variant_id' => $this->variantId, 'template' => 'promo', 'platforms' => ['instagram', 'threads']];
    }

    private function post1(array $overrides = []): string
    {
        $this->post(route('social.store'), $this->payload($overrides))->assertSessionHasNoErrors();

        return (string) DB::table('social_posts')->orderByDesc('created_at')->value('id');
    }

    public function test_caption_is_composed_from_catalog_data_and_targets_created(): void
    {
        $this->prepare();
        $id = $this->post1();
        $post = DB::table('social_posts')->where('id', $id)->first();

        $this->assertStringContainsString('Beras Premium', $post->caption);
        $this->assertStringContainsString('Rp 75.000', $post->caption);
        $this->assertStringContainsString('Stok tinggal 5', $post->caption);
        $this->assertMatchesRegularExpression('/^SOS-[A-Z0-9]{5}$/', $post->tracking_code);
        $this->assertSame('draft', $post->status);
        $this->assertSame(2, DB::table('social_post_targets')->where('post_id', $id)->count());
        $this->get(route('social.show', $id))->assertOk()->assertSee('Instagram')->assertSee('Threads')->assertSee('wa.me/6281234567890', false);
    }

    public function test_compose_endpoint_returns_caption(): void
    {
        $this->prepare();
        $this->postJson(route('social.compose'), ['product_variant_id' => $this->variantId, 'template' => 'baru'])->assertOk()->assertJsonPath('hashtags', fn ($tags) => str_contains($tags, '#umkm'))->assertJsonFragment(['link' => null]);
    }

    public function test_threads_text_respects_platform_limit_and_hashtag_count(): void
    {
        $this->prepare();
        $id = $this->post1(['caption' => str_repeat('a', 700), 'hashtags' => '#a1 #b2 #c3 #d4 #e5']);
        $post = DB::table('social_posts')->where('id', $id)->first();
        $text = \App\Support\SocialPlanner::textFor('threads', $post);
        $this->assertLessThanOrEqual(500, mb_strlen($text));
        $instagram = \App\Support\SocialPlanner::textFor('instagram', DB::table('social_posts')->where('id', $id)->first());
        $this->assertStringContainsString('#e5', $instagram);
    }

    public function test_unknown_voucher_is_rejected(): void
    {
        $this->prepare();
        $this->post(route('social.store'), $this->payload(['voucher_code' => 'NOPE']))->assertSessionHasErrors('voucher_code');
        $this->assertSame(0, DB::table('social_posts')->count());
    }

    public function test_marking_all_platforms_completes_the_post_and_failure_keeps_it_open(): void
    {
        $this->prepare();
        $id = $this->post1(['scheduled_at' => now()->addDay()->format('Y-m-d\TH:i')]);
        $this->assertSame('scheduled', DB::table('social_posts')->where('id', $id)->value('status'));

        $this->patch(route('social.target', [$id, 'instagram']), ['action' => 'posted', 'external_url' => 'https://instagram.com/p/abc'])->assertSessionHasNoErrors();
        $this->patch(route('social.target', [$id, 'threads']), ['action' => 'failed', 'failure_reason' => 'Akun terkunci'])->assertSessionHasNoErrors();
        $this->assertSame('scheduled', DB::table('social_posts')->where('id', $id)->value('status'));
        $this->get(route('social.show', $id))->assertSee('Akun terkunci');

        $this->patch(route('social.target', [$id, 'threads']), ['action' => 'skipped']);
        $this->assertSame('done', DB::table('social_posts')->where('id', $id)->value('status'));
        $this->patch(route('social.target', [$id, 'tiktok']), ['action' => 'posted'])->assertNotFound();
    }

    public function test_metrics_feed_top_products_report(): void
    {
        $this->prepare();
        $id = $this->post1();
        $this->patch(route('social.target', [$id, 'instagram']), ['action' => 'posted']);
        $this->patch(route('social.metrics', [$id, 'instagram']), ['reach' => 900, 'likes' => 40, 'comments' => 5, 'clicks' => 10])->assertSessionHasNoErrors();
        $this->get(route('social.index'))->assertOk()->assertSee('Produk paling ditanggapi')->assertSee('55');
    }

    public function test_due_posts_are_highlighted_and_calendar_lists_scheduled_posts(): void
    {
        $this->prepare();
        $id = $this->post1(['scheduled_at' => now()->subHour()->format('Y-m-d\TH:i')]);
        $this->get(route('social.index'))->assertOk()->assertSee('Waktunya posting')->assertSee('Promo beras');
        $this->assertNotNull($id);
    }

    public function test_media_is_stored_privately_and_removed_with_the_post(): void
    {
        Storage::fake('local');
        $this->prepare();
        $this->post(route('social.store'), $this->payload() + ['media' => UploadedFile::fake()->image('foto.jpg', 400, 400)])->assertSessionHasNoErrors();
        $post = DB::table('social_posts')->first();
        Storage::disk('local')->assertExists($post->media_path);
        $this->get(route('social.media', $post->id))->assertOk();
        $this->delete(route('social.destroy', $post->id))->assertRedirect(route('social.index'));
        Storage::disk('local')->assertMissing($post->media_path);
    }

    public function test_other_tenants_posts_are_not_reachable_and_cashier_is_blocked(): void
    {
        $this->prepare();
        $this->get(route('social.show', (string) Str::uuid()))->assertNotFound();
        $this->post(route('staff.store'), ['name' => 'Kasir Uji', 'phone' => '081234567892', 'role' => 'cashier', 'password' => 'kasir12345', 'password_confirmation' => 'kasir12345'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->post('/login', ['identity' => '081234567892', 'password' => 'kasir12345']);
        $this->get(route('social.index'))->assertForbidden();
    }
}
