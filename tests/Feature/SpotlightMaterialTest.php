<?php

namespace Tests\Feature;

use App\Support\Spotlight;
use App\Support\SpotlightAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SpotlightMaterialTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId = '';

    private string $period = '';

    private function prepare(bool $consent = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Sorotan', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        $this->period = Spotlight::defaultPeriod();
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
        if ($consent) {
            $this->post(route('spotlight.consent'), ['agree' => 1, 'allow_name' => 1, 'allow_story' => 1, 'allow_growth' => 1, 'story' => 'Mulai dari gerobak kecil di depan rumah.'])->assertSessionHasNoErrors();
        }
    }

    private function seedAssessment(string $status = 'candidate', ?float $growth = 12.5): string
    {
        $id = (string) Str::uuid();
        DB::table('spotlight_assessments')->insert(['id' => $id, 'tenant_id' => $this->tenantId, 'period' => $this->period, 'niche' => 'grocery', 'size_class' => 'mikro', 'status' => $status, 'score' => 55, 'growth_percent' => $growth,
            'net_revenue' => 5000000, 'sales_count' => 25, 'repeat_customers' => 3, 'consistency' => 0.5, 'tidiness' => 0.5, 'flags' => '[]', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function campaign(string $assessmentId): string
    {
        $this->post(route('platform.spotlight.campaigns.store'), ['title' => 'Pilihan Desember', 'theme' => 'Toko Pilihan Bulan Ini', 'period' => $this->period, 'assessments' => [$assessmentId]])->assertSessionHasNoErrors();

        return (string) DB::table('spotlight_entries')->value('id');
    }

    /** @param  array<string, mixed>  $input */
    private function fakeAi(array $input): void
    {
        config(['rkasir.platform_ai_key' => 'sk-ant-platform-test-key']);
        Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 100, 'output_tokens' => 80],
            'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'susun', 'input' => $input]]])]);
    }

    public function test_ai_material_is_used_only_when_it_adds_no_new_numbers_or_claims(): void
    {
        $this->prepare();
        $this->fakeAi(['caption' => 'Warung Sorotan tumbuh pelan tapi pasti. <b>Omzet bersih naik 12,5 persen</b> dari bulan lalu.', 'cerita' => 'Mulai dari gerobak kecil di depan rumah.', 'judul_poster' => 'Tumbuh dari gerobak']);
        $entryId = $this->campaign($this->seedAssessment());
        $entry = DB::table('spotlight_entries')->where('id', $entryId)->first();
        $this->assertSame('ai', $entry->material_source);
        $this->assertStringContainsString('#RKasir #UMKM #TokoPilihan', $entry->caption);
        $this->assertStringNotContainsString('<b>', $entry->caption);
        $this->assertSame('Tumbuh dari gerobak', $entry->poster_headline);
        $sent = Http::recorded()[0][0]->data();
        $this->assertStringContainsString('Mulai dari gerobak kecil', $sent['messages'][0]['content']);
        $this->assertStringNotContainsString('5000000', $sent['messages'][0]['content']);
    }

    public function test_ai_material_with_invented_numbers_falls_back_to_template(): void
    {
        $this->prepare();
        $this->fakeAi(['caption' => 'Warung Sorotan omzetnya naik 300 persen!', 'cerita' => 'Hebat.', 'judul_poster' => 'Juara']);
        $entry = DB::table('spotlight_entries')->where('id', $this->campaign($this->seedAssessment()))->first();
        $this->assertSame('template', $entry->material_source);
        $this->assertStringNotContainsString('300', $entry->caption);
        $this->assertStringContainsString('Omzet bersih naik 12,5 persen', $entry->caption);
    }

    public function test_without_platform_key_no_ai_call_is_made(): void
    {
        $this->prepare();
        config(['rkasir.platform_ai_key' => null]);
        Http::fake();
        $entry = DB::table('spotlight_entries')->where('id', $this->campaign($this->seedAssessment()))->first();
        $this->assertSame('template', $entry->material_source);
        $this->assertNotNull($entry->notified_at);
        Http::assertNothingSent();
    }

    public function test_ai_validation_rules(): void
    {
        $facts = 'Warung X terpilih. Omzet bersih naik 12,5 persen pada Desember 2026.';
        $this->assertNotNull(SpotlightAi::validated(['caption' => 'Warung X naik 12.5 persen di Desember 2026.', 'cerita' => '', 'judul_poster' => 'Naik'], 'Warung X', $facts));
        $this->assertNull(SpotlightAi::validated(['caption' => 'Warung X naik 13 persen.', 'cerita' => '', 'judul_poster' => 'Naik'], 'Warung X', $facts));
        $this->assertNull(SpotlightAi::validated(['caption' => 'Toko hebat sekali.', 'cerita' => '', 'judul_poster' => 'Naik'], 'Warung X', $facts));
        $this->assertNull(SpotlightAi::validated(['caption' => 'Warung X hebat.', 'cerita' => 'Peringkat 1 nasional', 'judul_poster' => 'Naik'], 'Warung X', $facts));
        $this->assertNull(SpotlightAi::validated(['caption' => 'Warung X hebat.', 'cerita' => '', 'judul_poster' => ''], 'Warung X', $facts));
    }

    public function test_objection_triggers_automatic_recheck_but_not_for_final_decisions(): void
    {
        $this->prepare();
        $assessment = $this->seedAssessment('flagged');
        $this->post(route('spotlight.objection'), ['message' => 'Void bulan ini karena salah input kasir.'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $objection = DB::table('spotlight_objections')->first();
        $this->assertNotNull($objection->rechecked_at);
        $this->assertStringContainsString('Dihitung ulang otomatis', $objection->recheck_result);
        $this->assertSame('ineligible', DB::table('spotlight_assessments')->where('id', $assessment)->value('status'));
        $this->get(route('platform.spotlight', ['period' => $this->period]))->assertOk()->assertSee('Dihitung ulang otomatis');

        DB::table('spotlight_assessments')->where('id', $assessment)->update(['status' => 'approved']);
        $this->post(route('spotlight.objection'), ['message' => 'Keberatan kedua untuk uji final.'])->assertSessionHasNoErrors();
        $this->assertSame('approved', DB::table('spotlight_assessments')->where('id', $assessment)->value('status'));
        $this->assertStringContainsString('final', DB::table('spotlight_objections')->orderByDesc('created_at')->value('recheck_result'));
    }

    public function test_poster_shows_growth_only_when_allowed_and_only_for_the_right_entries(): void
    {
        $this->prepare();
        $entryId = $this->campaign($this->seedAssessment());
        $this->get(route('spotlight.poster', $entryId))->assertNotFound();
        $this->get(route('platform.spotlight.poster', $entryId))->assertOk()->assertSee('Warung Sorotan')->assertSee('Omzet bersih naik');
        DB::table('spotlight_entries')->where('id', $entryId)->update(['status' => 'approved']);
        $this->get(route('spotlight.poster', $entryId))->assertOk()->assertSee('Cetak atau simpan sebagai PDF');
        DB::table('spotlight_entries')->where('id', $entryId)->update(['shows_growth' => false]);
        $this->get(route('spotlight.poster', $entryId))->assertOk()->assertDontSee('Omzet bersih naik');
        $this->get(route('spotlight.poster', (string) Str::uuid()))->assertNotFound();
        DB::table('spotlight_entries')->where('id', $entryId)->update(['status' => 'declined']);
        $this->get(route('platform.spotlight.poster', $entryId))->assertNotFound();
    }

    public function test_rewards_need_cost_and_an_approved_entry(): void
    {
        $this->prepare();
        $entryId = $this->campaign($this->seedAssessment());
        $reward = ['kind' => 'domain_discount', 'description' => 'Potongan domain .my.id setahun', 'cost_idr' => 150000];
        $this->post(route('platform.spotlight.rewards.store', $entryId), $reward)->assertNotFound();
        DB::table('spotlight_entries')->where('id', $entryId)->update(['status' => 'approved']);
        $this->post(route('platform.spotlight.rewards.store', $entryId), array_diff_key($reward, ['cost_idr' => 1]))->assertSessionHasErrors('cost_idr');
        $this->post(route('platform.spotlight.rewards.store', $entryId), ['kind' => 'uang_tunai'] + $reward)->assertSessionHasErrors('kind');
        $this->post(route('platform.spotlight.rewards.store', $entryId), $reward)->assertSessionHasNoErrors();
        $campaignId = (string) DB::table('spotlight_campaigns')->value('id');
        $this->get(route('platform.spotlight.campaign', $campaignId))->assertOk()->assertSee('Rp 150.000');
        $this->get(route('spotlight.index'))->assertOk()->assertSee('Potongan domain .my.id setahun');

        $rewardId = (string) DB::table('spotlight_rewards')->value('id');
        $this->post(route('platform.spotlight.rewards.update', $rewardId), ['status' => 'cancelled'])->assertSessionHasNoErrors();
        $this->post(route('platform.spotlight.rewards.update', $rewardId), ['status' => 'redeemed'])->assertNotFound();
        $this->get(route('platform.spotlight.campaign', $campaignId))->assertOk()->assertDontSee('Rp 150.000</b>', false);
    }

    public function test_newsletter_goes_out_once_and_respects_name_consent(): void
    {
        $this->prepare();
        $entryId = $this->campaign($this->seedAssessment());
        $campaignId = (string) DB::table('spotlight_campaigns')->value('id');
        $this->post(route('platform.spotlight.campaigns.announce', $campaignId))->assertNotFound();

        DB::table('spotlight_entries')->where('id', $entryId)->update(['status' => 'approved', 'story_text' => 'Mulai dari gerobak kecil.']);
        $this->post(route('platform.spotlight.campaigns.publish', $campaignId))->assertSessionHasNoErrors();
        $this->post(route('platform.spotlight.campaigns.announce', $campaignId))->assertSessionHasNoErrors();
        $note = DB::table('community_announcements')->where('title', 'like', 'Toko Pilihan:%')->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('Warung Sorotan', $note->body);
        $this->assertStringContainsString('Mulai dari gerobak kecil.', $note->body);
        $this->post(route('platform.spotlight.campaigns.announce', $campaignId))->assertNotFound();
        $this->assertSame(1, DB::table('community_announcements')->count());
    }

    public function test_newsletter_refuses_when_no_published_store_allows_its_name(): void
    {
        $this->prepare();
        $entryId = $this->campaign($this->seedAssessment());
        $campaignId = (string) DB::table('spotlight_campaigns')->value('id');
        DB::table('spotlight_entries')->where('id', $entryId)->update(['status' => 'approved']);
        $this->post(route('platform.spotlight.campaigns.publish', $campaignId))->assertSessionHasNoErrors();
        DB::table('spotlight_consents')->update(['allow_name' => false]);
        $this->post(route('platform.spotlight.campaigns.announce', $campaignId))->assertSessionHasErrors('announce');
        $this->assertSame(0, DB::table('community_announcements')->count());
        $this->assertNull(DB::table('spotlight_campaigns')->value('announced_at'));
    }
}
