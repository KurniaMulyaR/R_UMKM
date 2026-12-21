<?php

namespace Tests\Feature;

use App\Support\Spotlight;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SpotlightTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId = '';

    private string $period = '';

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Sorotan', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), ['name' => 'Beras', 'sku' => 'BERAS', 'unit_id' => DB::table('units')->value('id'), 'price' => 10000, 'cost_price' => 6000, 'initial_stock' => 500])->assertRedirect(route('products.index'));
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->variantId = (string) DB::table('product_variants')->value('id');
        $this->period = Spotlight::defaultPeriod();
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
    }

    /** Membuat penjualan lewat kasir lalu memindahkan tanggalnya ke bulan tertentu. */
    private function sales(int $count, string $month): array
    {
        $before = DB::table('sales')->pluck('id')->all();
        for ($i = 0; $i < $count; $i++) {
            $this->post(route('pos.checkout'), ['items' => [['variant_id' => $this->variantId, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 10000]], 'cash_received' => 10000])->assertSessionHasNoErrors();
        }
        $ids = DB::table('sales')->whereNotIn('id', $before)->pluck('id')->all();
        foreach ($ids as $index => $id) {
            $day = Carbon::createFromFormat('Y-m', $month)->startOfMonth()->addDays($index % 20)->setTime(10, 0)->toDateTimeString();
            DB::table('sales')->where('id', $id)->update(['sold_at' => $day, 'completed_at' => $day]);
        }

        return $ids;
    }

    private function previousMonth(): string
    {
        return Carbon::createFromFormat('Y-m', $this->period)->subMonthNoOverflow()->format('Y-m');
    }

    private function consent(array $extra = []): void
    {
        $this->post(route('spotlight.consent'), ['agree' => 1, 'allow_name' => 1] + $extra)->assertSessionHasNoErrors();
    }

    public function test_consent_must_be_explicit_and_can_be_withdrawn(): void
    {
        $this->prepare();
        $this->post(route('spotlight.consent'), ['allow_name' => 1])->assertSessionHasErrors('agree');
        $this->assertSame(0, DB::table('spotlight_consents')->count());
        $this->consent(['allow_growth' => 1, 'allow_story' => 1, 'story' => 'Mulai dari gerobak kecil.']);
        $this->assertNotNull(Spotlight::consent((string) DB::table('tenants')->value('id')));
        $this->post(route('spotlight.withdraw'))->assertSessionHasNoErrors();
        $this->assertNull(Spotlight::consent((string) DB::table('tenants')->value('id')));
    }

    public function test_only_consenting_stores_are_assessed_and_thin_data_is_ineligible(): void
    {
        $this->prepare();
        $this->sales(3, $this->period);
        $this->assertSame(0, Spotlight::run($this->period));
        $this->consent();
        $this->assertSame(1, Spotlight::run($this->period));
        $this->assertSame('ineligible', DB::table('spotlight_assessments')->value('status'));
    }

    public function test_growing_consistent_store_becomes_ranked_candidate(): void
    {
        $this->prepare();
        $this->sales(6, $this->previousMonth());
        $this->sales(22, $this->period);
        $this->consent();
        Spotlight::run($this->period);

        $row = DB::table('spotlight_assessments')->first();
        $this->assertSame('candidate', $row->status);
        $this->assertSame('warung', $row->niche);
        $this->assertSame('mikro', $row->size_class);
        $this->assertGreaterThan(0, (float) $row->score);
        $this->assertSame(1, (int) $row->rank_in_group);
        $this->assertSame(220000.0, (float) $row->net_revenue);
    }

    public function test_excessive_voids_flag_store_and_flagged_cannot_be_invited_until_approved(): void
    {
        $this->prepare();
        $this->sales(6, $this->previousMonth());
        $ids = $this->sales(30, $this->period);
        DB::table('sales')->whereIn('id', array_slice($ids, 0, 6))->update(['status' => 'voided']);
        $this->consent();
        Spotlight::run($this->period);
        $assessment = DB::table('spotlight_assessments')->first();
        $this->assertSame('flagged', $assessment->status);
        $this->assertContains('void_berlebihan', json_decode($assessment->flags, true));

        $campaign = ['title' => 'Pilihan Desember', 'theme' => 'Toko Pilihan Bulan Ini', 'period' => $this->period, 'assessments' => [$assessment->id]];
        $this->post(route('platform.spotlight.campaigns.store'), $campaign)->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('spotlight_entries')->count());

        $this->post(route('platform.spotlight.review', $assessment->id), ['decision' => 'approved', 'note' => 'Void wajar, dicek manual.'])->assertSessionHasNoErrors();
        $this->post(route('platform.spotlight.campaigns.store'), $campaign)->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('spotlight_entries')->count());
    }

    public function test_campaign_flow_publishes_only_approved_material_with_verifiable_numbers(): void
    {
        $this->prepare();
        $this->sales(6, $this->previousMonth());
        $this->sales(22, $this->period);
        $this->consent(['allow_growth' => 1, 'allow_story' => 1, 'story' => 'Mulai dari gerobak kecil di depan rumah.']);
        Spotlight::run($this->period);
        $assessment = DB::table('spotlight_assessments')->first();

        $this->post(route('platform.spotlight.campaigns.store'), ['title' => 'Pilihan Desember', 'theme' => 'Toko Pilihan Bulan Ini', 'period' => $this->period, 'assessments' => [$assessment->id]])->assertSessionHasNoErrors();
        $entry = DB::table('spotlight_entries')->first();
        $campaignId = (string) DB::table('spotlight_campaigns')->value('id');
        $this->assertSame('invited', $entry->status);
        $this->assertStringContainsString('Mulai dari gerobak kecil', $entry->caption);
        $this->assertStringContainsString('Omzet bersih naik', $entry->caption);
        $this->assertStringNotContainsString('220.000', $entry->caption);

        $this->post(route('platform.spotlight.campaigns.publish', $campaignId));
        $this->get(route('spotlight.public'))->assertOk()->assertDontSee('Warung Sorotan');
        $this->assertFalse(Spotlight::hasBadge($entry->tenant_id));

        $this->post(route('spotlight.respond', $entry->id), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->post(route('platform.spotlight.campaigns.publish', $campaignId))->assertSessionHasNoErrors();
        $this->get(route('spotlight.public'))->assertOk()->assertSee('Warung Sorotan')->assertSee('Mulai dari gerobak kecil');
        $this->assertTrue(Spotlight::hasBadge($entry->tenant_id));

        $this->post(route('spotlight.withdraw'));
        $this->get(route('spotlight.public'))->assertDontSee('Warung Sorotan');
        $this->assertFalse(Spotlight::hasBadge($entry->tenant_id));
        $this->assertSame('withdrawn', DB::table('spotlight_entries')->value('status'));
    }

    public function test_growth_and_story_are_left_out_when_not_allowed(): void
    {
        $this->prepare();
        $this->sales(6, $this->previousMonth());
        $this->sales(22, $this->period);
        $this->consent(['story' => 'Cerita rahasia toko.']);
        Spotlight::run($this->period);
        $assessment = DB::table('spotlight_assessments')->first();
        $this->post(route('platform.spotlight.campaigns.store'), ['title' => 'Pilihan', 'theme' => 'Toko Pilihan', 'period' => $this->period, 'assessments' => [$assessment->id]])->assertSessionHasNoErrors();
        $entry = DB::table('spotlight_entries')->first();
        $this->assertStringNotContainsString('Cerita rahasia', $entry->caption);
        $this->assertStringNotContainsString('Omzet', $entry->caption);
        $this->assertSame(0, (int) $entry->shows_growth);
    }

    public function test_objection_is_recorded_and_answered_and_non_admin_is_blocked(): void
    {
        $this->prepare();
        $this->sales(3, $this->period);
        $this->consent();
        Spotlight::run($this->period);
        $this->post(route('spotlight.objection'), ['message' => 'Data bulan lalu belum lengkap, mohon dinilai ulang.'])->assertSessionHasNoErrors();
        $objection = DB::table('spotlight_objections')->first();
        $this->get(route('platform.spotlight'))->assertOk()->assertSee('Keberatan terbuka');
        $this->post(route('platform.spotlight.objection', $objection->id), ['response' => 'Sudah kami periksa, silakan dinilai bulan depan.'])->assertSessionHasNoErrors();
        $this->assertSame('resolved', DB::table('spotlight_objections')->value('status'));

        DB::table('users')->update(['is_platform_admin' => false]);
        $this->get(route('platform.spotlight'))->assertForbidden();
    }
}
