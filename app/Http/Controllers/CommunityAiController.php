<?php

namespace App\Http\Controllers;

use App\Support\Community;
use App\Support\CommunityAiAnswerer;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class CommunityAiController extends Controller
{
    public function show(): View
    {
        return view('community.ask', ['result' => null, 'question' => '']);
    }

    public function ask(Request $request): View
    {
        $data = $request->validate(['question' => ['required', 'string', 'min:8', 'max:300']]);
        $problem = Community::screen($data['question']);
        if ($problem !== null) {
            throw ValidationException::withMessages(['question' => $problem]);
        }
        try {
            $result = CommunityAiAnswerer::answer($request->attributes->get('tenant'), auth()->id(), $data['question']);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['ai' => $exception->getMessage()]);
        }

        return view('community.ask', ['result' => $result, 'question' => $data['question']]);
    }
}
