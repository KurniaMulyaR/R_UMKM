<?php

namespace App\Http\Controllers;

use App\Support\AiAssistant;
use App\Support\AnomalyDetector;
use App\Support\PriceAdvisor;
use App\Support\AiSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

class AiAssistantController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $history = DB::table('ai_requests')->where('tenant_id', $tenant->id)->where('feature', 'assistant')->where('status', 'ok')->when(! $this->isOwner($request), fn ($query) => $query->where('user_id', auth()->id()))
            ->orderByDesc('created_at')->limit(10)->get()->map(function ($row) {
                $row->sources = json_decode((string) $row->sources, true) ?: [];

                return $row;
            });

        return view('ai.index', ['history' => $history, 'ready' => AiSettings::isReady($tenant->id), 'quota' => AiSettings::quota($tenant), 'used' => AiSettings::used($tenant), 'isOwner' => $this->isOwner($request)]);
    }

    public function ask(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['question' => ['required', 'string', 'min:3', 'max:500']]);
        try {
            AiAssistant::ask($tenant, $outlet, auth()->id(), trim($data['question']));
        } catch (RuntimeException $e) {
            return redirect()->route('ai.index')->withInput()->withErrors(['question' => $e->getMessage()]);
        }

        return redirect()->route('ai.index');
    }

    public function summaries(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $summaries = DB::table('ai_summaries')->where('tenant_id', $tenant->id)->orderByDesc('period_from')->orderByDesc('created_at')->limit(30)->get()->map(function ($row) {
            $row->figures = json_decode((string) $row->figures, true) ?: [];

            return $row;
        });

        return view('ai.summaries', ['summaries' => $summaries]);
    }

    public function insights(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $today = now($tenant->timezone);
        $valid = fn (?string $value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
        $from = $valid($request->query('from')) ? $request->query('from') : $today->copy()->subDays(29)->toDateString();
        $to = $valid($request->query('to')) ? $request->query('to') : $today->toDateString();
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $discount = max(5, min((int) $request->query('discount', AnomalyDetector::DEFAULTS['discount_percent']), 100));
        $margin = max(1, min((int) $request->query('margin', 20), 80));
        $findings = AnomalyDetector::detect($tenant, $outlet->id, $from, $to, ['discount_percent' => $discount]);
        $prices = PriceAdvisor::suggestions($tenant, $outlet->id, $margin);

        return view('ai.insights', compact('findings', 'prices', 'from', 'to', 'discount', 'margin'));
    }

    public function settings(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $setting = AiSettings::find($tenant->id);
        $monthly = DB::table('ai_requests')->where('tenant_id', $tenant->id)->where('created_at', '>=', now($tenant->timezone)->startOfMonth()->utc())
            ->selectRaw("COUNT(CASE WHEN status = 'ok' THEN 1 END) as ok, COUNT(CASE WHEN status <> 'ok' THEN 1 END) as failed, COALESCE(SUM(input_tokens),0) as input_tokens, COALESCE(SUM(output_tokens),0) as output_tokens")->first();

        return view('ai.settings', ['setting' => $setting, 'models' => AiSettings::MODELS, 'quota' => AiSettings::quota($tenant), 'used' => AiSettings::used($tenant), 'monthly' => $monthly]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['model' => ['required', 'in:'.implode(',', array_keys(AiSettings::MODELS))], 'api_key' => ['nullable', 'string', 'min:20', 'max:300'], 'summary_email' => ['nullable', 'email', 'max:190']]);
        $existing = AiSettings::find($tenant->id);
        $values = ['enabled' => $request->boolean('enabled'), 'model' => $data['model'], 'summary_daily' => $request->boolean('summary_daily'), 'summary_weekly' => $request->boolean('summary_weekly'), 'summary_email' => filled($data['summary_email'] ?? null) ? $data['summary_email'] : null, 'updated_at' => now()];
        if (filled($data['api_key'] ?? null)) {
            $key = trim($data['api_key']);
            $values['api_key'] = Crypt::encryptString($key);
            $values['key_hint'] = substr($key, -4);
        }
        if ($existing === null) {
            DB::table('ai_settings')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'created_at' => now()]);
        } else {
            DB::table('ai_settings')->where('id', $existing->id)->update($values);
        }
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(), 'action' => 'ai.settings_saved',
            'subject_type' => 'ai_settings', 'subject_id' => $existing->id ?? $tenant->id, 'after' => json_encode(['enabled' => $values['enabled'], 'model' => $values['model'], 'key_changed' => isset($values['api_key']), 'summary_daily' => $values['summary_daily'], 'summary_weekly' => $values['summary_weekly']]), 'occurred_at' => now()]);

        return redirect()->route('ai.settings')->with('success', 'Pengaturan Asisten AI disimpan.');
    }

    private function isOwner(Request $request): bool
    {
        return $request->attributes->get('role_key') === 'owner';
    }
}
