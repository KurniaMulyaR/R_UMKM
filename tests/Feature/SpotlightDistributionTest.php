<?php

namespace Tests\Feature;

use App\Mail\SpotlightNewsletterMail;
use App\Support\Spotlight;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class SpotlightDistributionTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId = '';

    private string $campaignId = '';

    private function prepare(bool $allowName = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Sebar', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true, 'email' => 'owner@example.test', 'community_email_optin' => true]);
        $this->post(route('spotlight.consent'), ['agree' => 1, 'allow_name' => $allowName ? 1 : 0, 'allow_story' => 1, 'allow_growth' => 0])->assertSessionHasNoErrors();
        $assessmentId = (string) Str::uuid();
        DB::table('spotlight_assessments')->insert(['id' => $assessmentId, 'tenant_id' => $this->tenantId, 'period' => Spotlight::defaultPeriod(), 'niche' => 'grocery', 'size_class' => 'mikro', 'status' => 'candidate', 'score' => 55,
            'growth_percent' => 5, 'net_revenue' => 1000000, 'sales_count' => 20, 'repeat_customers' => 3, 'consistency' => 0.5, 'tidiness' => 0.5, 'flags' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        config(['rkasir.platform_ai_key' => null]);
        $this->post(route('platform.spotlight.campaigns.store'), ['title' => 'Pilihan', 'theme' => 'Toko Pilihan', 'period' => Spotlight::defaultPeriod(), 'assessments' => [$assessmentId]])->assertSessionHasNoErrors();
        $this->campaignId = (string) DB::table('spotlight_campaigns')->value('id');
        DB::table('spotlight_entries')->update(['status' => 'approved']);
        $this->post(route('platform.spotlight.campaigns.publish', $this->campaignId))->assertSessionHasNoErrors();
    }

    private function platformTenant(): string
    {
        $id = (string) Str::uuid();
        DB::table('tenants')->insert(array_merge((array) DB::table('tenants')->first(), ['id' => $id, 'name' => 'R Tech Sosmed', 'slug' => 'rtech-'.Str::random(5)]));
        DB::table('outlets')->insert(array_merge((array) DB::table('outlets')->first(), ['id' => (string) Str::uuid(), 'tenant_id' => $id]));

        return $id;
    }

    public function test_newsletter_emails_opted_in_owner_once(): void
    {
        $this->prepare();
        Mail::fake();
        $this->post(route('platform.spotlight.campaigns.newsletter', $this->campaignId))->assertSessionHasNoErrors()->assertSessionHas('success');
        Mail::assertSent(SpotlightNewsletterMail::class, 1);
        $this->assertNotNull(DB::table('spotlight_campaigns')->value('newsletter_sent_at'));
        $this->post(route('platform.spotlight.campaigns.newsletter', $this->campaignId))->assertNotFound();
        Mail::assertSent(SpotlightNewsletterMail::class, 1);
    }

    public function test_newsletter_skips_email_without_opt_in_and_withdrawn_consent(): void
    {
        $this->prepare();
        Mail::fake();
        DB::table('users')->update(['community_email_optin' => false]);
        $this->post(route('platform.spotlight.campaigns.newsletter', $this->campaignId))->assertSessionHasNoErrors();
        Mail::assertNothingSent();
    }

    public function test_newsletter_refuses_when_no_store_allows_its_name(): void
    {
        $this->prepare(false);
        Mail::fake();
        $this->post(route('platform.spotlight.campaigns.newsletter', $this->campaignId))->assertSessionHasErrors('newsletter');
        $this->assertNull(DB::table('spotlight_campaigns')->value('newsletter_sent_at'));
        Mail::assertNothingSent();
    }

    public function test_distribute_creates_drafts_in_configured_social_tenant_without_duplicates(): void
    {
        $this->prepare();
        $socialTenant = $this->platformTenant();
        config(['rkasir.spotlight_social_tenant_id' => $socialTenant]);
        $this->post(route('platform.spotlight.campaigns.distribute', $this->campaignId))->assertSessionHasNoErrors()->assertSessionHas('success');
        $post = DB::table('social_posts')->where('tenant_id', $socialTenant)->first();
        $this->assertNotNull($post);
        $this->assertSame('draft', $post->status);
        $this->assertStringContainsString('Warung Sebar', $post->title);
        $this->assertSame(3, DB::table('social_post_targets')->where('post_id', $post->id)->count());
        $this->post(route('platform.spotlight.campaigns.distribute', $this->campaignId))->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('social_posts')->where('tenant_id', $socialTenant)->count());
    }

    public function test_distribute_without_configured_tenant_falls_back_to_manual(): void
    {
        $this->prepare();
        config(['rkasir.spotlight_social_tenant_id' => null]);
        $this->post(route('platform.spotlight.campaigns.distribute', $this->campaignId))->assertSessionHasErrors('distribute');
        $this->assertSame(0, DB::table('social_posts')->count());
    }

    public function test_sponsor_ad_is_a_capped_draft_and_only_once(): void
    {
        $this->prepare();
        $adTenant = $this->platformTenant();
        config(['rkasir.spotlight_ad_tenant_id' => $adTenant, 'rkasir.spotlight_ad_daily_cap' => 50000]);
        $this->post(route('platform.spotlight.campaigns.sponsor', $this->campaignId), ['daily_budget' => 90000])->assertSessionHasErrors('daily_budget');
        $this->assertSame(0, DB::table('ad_campaigns')->count());
        $this->post(route('platform.spotlight.campaigns.sponsor', $this->campaignId), ['daily_budget' => 30000])->assertSessionHasNoErrors()->assertSessionHas('success');
        $ad = DB::table('ad_campaigns')->first();
        $this->assertSame('draft', $ad->status);
        $this->assertSame($adTenant, $ad->tenant_id);
        $this->assertEquals(30000, (float) $ad->daily_budget);
        $this->assertStringContainsString('Warung Sebar', (string) $ad->creative_text);
        $this->post(route('platform.spotlight.campaigns.sponsor', $this->campaignId), ['daily_budget' => 30000])->assertNotFound();
    }

    public function test_sponsor_ad_requires_configured_ad_tenant(): void
    {
        $this->prepare();
        config(['rkasir.spotlight_ad_tenant_id' => null]);
        $this->post(route('platform.spotlight.campaigns.sponsor', $this->campaignId), ['daily_budget' => 20000])->assertSessionHasErrors('sponsor');
        $this->assertSame(0, DB::table('ad_campaigns')->count());
    }
}
