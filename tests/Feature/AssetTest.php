<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssetTest extends TestCase
{
    use RefreshDatabase;

    private function createAsset(): object
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ]);
        $this->post(route('assets.store'), [
            'name' => 'Freezer 2 Pintu', 'category' => 'equipment', 'purchase_date' => now()->subMonths(12)->toDateString(),
            'purchase_cost' => 6000000, 'useful_life_months' => 60, 'salvage_value' => 0, 'maintenance_interval_days' => 90, 'funding' => 'none',
        ])->assertRedirect(route('assets.index'));

        return DB::table('business_assets')->first();
    }

    public function test_asset_gets_code_age_and_straight_line_book_value(): void
    {
        $asset = $this->createAsset();
        $this->assertSame('AST-0001', $asset->code);

        $this->get(route('assets.show', $asset->id))->assertOk()
            ->assertSee('Freezer 2 Pintu')->assertSee('Rp 4.800.000')->assertSee('Rp 1.200.000');
    }

    public function test_maintenance_record_moves_next_due_date(): void
    {
        $asset = $this->createAsset();
        $this->post(route('assets.maintenance.store', $asset->id), [
            'performed_at' => now()->toDateString(), 'description' => 'Ganti kompresor', 'cost' => 350000,
        ])->assertRedirect();

        $this->assertSame(1, DB::table('asset_maintenance_records')->count());
        $this->assertSame(now()->addDays(90)->toDateString(), DB::table('business_assets')->value('next_maintenance_due'));
    }

    public function test_disposed_asset_rejects_maintenance(): void
    {
        $asset = $this->createAsset();
        $this->post(route('assets.dispose', $asset->id), ['reason' => 'Dijual'])->assertRedirect();
        $this->assertSame('disposed', DB::table('business_assets')->value('status'));

        $this->post(route('assets.maintenance.store', $asset->id), ['performed_at' => now()->toDateString(), 'description' => 'Servis'])->assertNotFound();
    }

    private function createFundedAsset(): object
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ]);
        $this->post(route('assets.store'), [
            'name' => 'Freezer 2 Pintu', 'category' => 'equipment', 'purchase_date' => now()->subMonths(12)->startOfMonth()->toDateString(),
            'purchase_cost' => 6000000, 'useful_life_months' => 60, 'salvage_value' => 0, 'funding' => 'bank_transfer',
        ])->assertSessionHasNoErrors();

        return DB::table('business_assets')->first();
    }

    /** @return array{debit: float, credit: float} */
    private function journalTotals(string $entryId): array
    {
        return ['debit' => (float) DB::table('journal_lines')->where('journal_entry_id', $entryId)->sum('debit'), 'credit' => (float) DB::table('journal_lines')->where('journal_entry_id', $entryId)->sum('credit')];
    }

    private function lineAmount(string $entryId, string $code, string $side): float
    {
        return (float) DB::table('journal_lines')->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')->where('journal_entry_id', $entryId)->where('chart_of_accounts.code', $code)->sum($side);
    }

    public function test_maintenance_cost_is_journaled_to_expense_unless_opted_out(): void
    {
        $asset = $this->createAsset();
        $this->post(route('assets.maintenance.store', $asset->id), ['performed_at' => now()->toDateString(), 'description' => 'Ganti kompresor', 'cost' => 350000, 'paid_from' => 'cash'])->assertSessionHasNoErrors();
        $this->post(route('assets.maintenance.store', $asset->id), ['performed_at' => now()->toDateString(), 'description' => 'Bersihkan', 'cost' => 50000, 'paid_from' => 'none'])->assertSessionHasNoErrors();

        $records = DB::table('asset_maintenance_records')->orderBy('cost', 'desc')->get();
        $this->assertNotNull($records[0]->journal_entry_id);
        $this->assertNull($records[1]->journal_entry_id);
        $totals = $this->journalTotals($records[0]->journal_entry_id);
        $this->assertSame(350000.0, $totals['debit']);
        $this->assertSame($totals['debit'], $totals['credit']);
        $this->assertSame(350000.0, $this->lineAmount($records[0]->journal_entry_id, '6070', 'debit'));
        $this->assertSame(1, DB::table('journal_entries')->where('source_type', 'asset_maintenance')->count());
    }

    public function test_selling_asset_posts_gain_with_balanced_journal(): void
    {
        $asset = $this->createFundedAsset();
        $this->post(route('assets.depreciation.store'), ['period' => now()->format('Y-m')])->assertSessionHasNoErrors();

        $this->post(route('assets.dispose', $asset->id), ['reason' => 'Dijual ke tetangga', 'type' => 'sold', 'proceeds' => 5000000, 'proceeds_to' => 'bank_transfer'])->assertSessionHasNoErrors();

        $row = DB::table('business_assets')->first();
        $this->assertSame('disposed', $row->status);
        $entry = $row->disposal_journal_entry_id;
        $this->assertNotNull($entry);
        $totals = $this->journalTotals($entry);
        $this->assertSame($totals['debit'], $totals['credit']);
        $this->assertSame(6000000.0, $this->lineAmount($entry, '1500', 'credit'));
        $this->assertSame(1200000.0, $this->lineAmount($entry, '1590', 'debit'));
        $this->assertSame(200000.0, $this->lineAmount($entry, '4050', 'credit'));
    }

    public function test_selling_below_book_value_posts_loss(): void
    {
        $asset = $this->createFundedAsset();
        $this->post(route('assets.depreciation.store'), ['period' => now()->format('Y-m')]);

        $this->post(route('assets.dispose', $asset->id), ['reason' => 'Dijual murah', 'type' => 'sold', 'proceeds' => 4000000, 'proceeds_to' => 'cash'])->assertSessionHasNoErrors();

        $entry = DB::table('business_assets')->value('disposal_journal_entry_id');
        $totals = $this->journalTotals($entry);
        $this->assertSame($totals['debit'], $totals['credit']);
        $this->assertSame(800000.0, $this->lineAmount($entry, '6085', 'debit'));
        $this->assertSame(4000000.0, $this->lineAmount($entry, '1010', 'debit'));
    }

    public function test_losing_asset_writes_off_book_value(): void
    {
        $asset = $this->createFundedAsset();
        $this->post(route('assets.depreciation.store'), ['period' => now()->format('Y-m')]);

        $this->post(route('assets.dispose', $asset->id), ['reason' => 'Hilang', 'type' => 'lost'])->assertSessionHasNoErrors();

        $entry = DB::table('business_assets')->value('disposal_journal_entry_id');
        $this->assertSame(4800000.0, $this->lineAmount($entry, '6085', 'debit'));
        $this->assertSame(0.0, $this->lineAmount($entry, '4050', 'credit'));
    }

    public function test_disposal_requires_depreciation_posted_and_proceeds_only_when_sold(): void
    {
        $asset = $this->createFundedAsset();

        $this->post(route('assets.dispose', $asset->id), ['reason' => 'Rusak', 'type' => 'broken'])->assertSessionHasErrors('disposed_at');
        $this->assertSame('active', DB::table('business_assets')->value('status'));
        $this->assertSame(0, DB::table('journal_entries')->where('source_type', 'asset_disposal')->count());

        $this->post(route('assets.dispose', $asset->id), ['reason' => 'Rusak', 'type' => 'broken', 'proceeds' => 1000])->assertSessionHasErrors('proceeds');
    }

    public function test_reminders_and_replace_hint_show_on_asset_pages(): void
    {
        $asset = $this->createAsset();
        DB::table('business_assets')->update(['warranty_until' => now()->addDays(10)->toDateString(), 'vehicle_permit_due' => now()->subDays(3)->toDateString()]);
        foreach ([1, 2] as $i) {
            $this->post(route('assets.maintenance.store', $asset->id), ['performed_at' => now()->toDateString(), 'description' => "Servis $i", 'cost' => 2500000, 'paid_from' => 'none'])->assertSessionHasNoErrors();
        }

        $this->get(route('assets.show', $asset->id))->assertOk()->assertSee('Garansi pemasok habis segera')->assertSee('STNK/KIR sudah lewat')->assertSee('Pertimbangkan mengganti aset ini');
        $this->get(route('assets.index'))->assertOk()->assertSee('Pertimbangkan ganti');
    }
}
