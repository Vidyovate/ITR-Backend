<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\Filing;
use App\Services\Ai\AiCaService;
use App\Support\Bi;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** AI CA chat — available on every step. */
class ChatController extends Controller
{
    private const STEPS = ['personal', 'documents', 'income', 'deductions', 'tax', 'validation', 'summary', 'business', 'dashboard'];

    public function __construct(private AiCaService $ai)
    {
    }

    public function index(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $msgs = ChatMessage::where('user_id', $request->user()->id)->where('filing_id', $filing->id)->orderBy('id')->limit(500)->get(['id', 'role', 'content', 'content_bilingual', 'lang', 'step', 'driver', 'created_at']);

        return $this->ok(['messages' => $msgs, 'suggestions' => $this->ai->suggestions($request->query('step'), $filing)]);
    }

    /** Body: { message, step?, lang? } */
    public function store(Request $request, Filing $filing)
    {
        $this->own($request, $filing);

        return $this->ok($this->ask($request, $filing));
    }

    /** Chat without a filing (landing page / general questions). */
    public function general(Request $request)
    {
        return $this->ok($this->ask($request, null));
    }

    public function destroy(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        ChatMessage::where('user_id', $request->user()->id)->where('filing_id', $filing->id)->delete();

        return $this->ok(null, Bi::t('Chat cleared.', 'चैट साफ़ हो गई।'));
    }

    public function suggestions(Request $request)
    {
        return $this->ok($this->ai->suggestions($request->query('step')));
    }

    private function ask(Request $request, ?Filing $filing): array
    {
        $v = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'step' => ['nullable', Rule::in(self::STEPS)],
            'lang' => ['nullable', Rule::in(['en', 'hi'])],
        ]);
        $lang = $v['lang'] ?? app()->getLocale();
        if (!isset($v['lang']) && preg_match('/\p{Devanagari}/u', $v['message'])) {
            $lang = 'hi';
        }

        return $this->ai->ask($request->user(), $filing, $v['message'], $v['step'] ?? null, $lang);
    }
}
