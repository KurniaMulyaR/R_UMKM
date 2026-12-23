<?php

namespace App\Http\Controllers;

use App\Support\AiExpenseDrafter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ExpenseDraftController extends Controller
{
    /** Isi form pengeluaran dari teks atau foto nota. Tidak menyimpan apa pun; hasilnya jadi isian form yang diperiksa dulu. */
    public function draft(Request $request, ExpenseController $expenses): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['text' => ['nullable', 'string', 'max:600', 'required_without:receipt'], 'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096', 'required_without:text']]);
        $categories = $expenses->categoriesFor($tenant->id);
        try {
            $result = $request->hasFile('receipt')
                ? AiExpenseDrafter::fromReceipt($tenant, auth()->id(), $request->file('receipt'), $categories)
                : AiExpenseDrafter::fromText($tenant, auth()->id(), trim((string) $data['text']), $categories);
        } catch (RuntimeException $e) {
            return redirect()->route('expenses.index')->withErrors(['draft' => $e->getMessage()]);
        }

        return redirect()->route('expenses.index', isset($result['fields']['spent_at']) ? ['month' => substr((string) $result['fields']['spent_at'], 0, 7)] : [])->withInput($result['fields'])
            ->with('ai_notice', ['warnings' => $result['warnings']]);
    }
}
