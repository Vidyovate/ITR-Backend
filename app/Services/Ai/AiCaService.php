<?php

namespace App\Services\Ai;

use App\Models\ChatMessage;
use App\Models\Filing;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The AI CA. Rule-based by default (free, offline); any OpenAI-compatible LLM when
 * configured. Replies are stored, and always returned as {en, hi} + "text" in the
 * user's language.
 */
class AiCaService
{
    public function __construct(private LlmClient $llm, private RuleBasedCa $rules, private ContextBuilder $context)
    {
    }

    public const SYSTEM_PROMPT = <<<'TXT'
You are "TaxSaathi AI CA", a friendly, precise Indian Chartered Accountant helping an individual file their own Income Tax Return.
Rules:
- Explain in very simple words for someone with zero tax knowledge. Short paragraphs, max ~150 words unless asked for detail.
- Reply in the user's language: English, Hindi (Devanagari) or Hinglish — mirror how they wrote.
- Use ONLY the user's live numbers given below; never invent figures. If something is missing, say exactly what to upload or fill, and in which step (1 Personal, 2 Documents, 3 Income, 4 Deductions, 5 Tax, 6 Validation, 7 Summary).
- Law: Income-tax Act 1961 for FY 2025-26 (AY 2026-27); Income-tax Act 2025 from tax year 2026-27. New regime is default; 87A rebate makes tax nil up to ₹12 lakh total income (new) / ₹5 lakh (old).
- If a validation issue is open, help the user fix it (what to change, where, why).
- Never ask for passwords, OTPs or full bank account numbers. For complex situations (notices, scrutiny, foreign assets, large capital gains), recommend consulting a CA.
- Do not claim the return is filed; filing is done by uploading the JSON on the portal until direct e-filing (ERI) is enabled.
TXT;

    /**
     * @return array{reply: array{en:string,hi:string}, text:string, driver:string, suggestions:array, message_id:int}
     */
    public function ask(User $user, ?Filing $filing, string $message, ?string $step, string $lang): array
    {
        $ctx = $this->context->build($filing, $step);
        $driver = 'rules';
        $reply = null;

        if ($this->llm->enabled()) {
            try {
                $history = ChatMessage::query()
                    ->where('user_id', $user->id)->where('filing_id', $filing?->id)
                    ->latest('id')->limit(config('taxsaathi.ai.history_messages', 12))->get()->reverse()
                    ->map(fn ($m) => ['role' => $m->role === 'assistant' ? 'assistant' : 'user', 'content' => $m->content])->values()->all();
                $text = $this->llm->chat(array_merge(
                    [['role' => 'system', 'content' => self::SYSTEM_PROMPT . "\n\nCurrent step: " . ($step ?? 'unknown') . "\nPreferred language: " . ($lang === 'hi' ? 'Hindi' : 'English') . "\n\n" . ContextBuilder::toPrompt($ctx)]],
                    $history,
                    [['role' => 'user', 'content' => $message]],
                ));
                $reply = ['en' => $text, 'hi' => $text];
                $driver = $this->llm->name();
            } catch (Throwable $e) {
                Log::warning('AI CA LLM failed, using rules', ['error' => $e->getMessage()]);
                if (!config('taxsaathi.ai.fallback_to_rules')) {
                    throw $e;
                }
            }
        }
        if ($reply === null) {
            $reply = $this->rules->reply($message, $ctx);
            // answer in the language the question was typed in (Hindi / Hinglish → Hindi), whatever the UI language
            if (RuleBasedCa::detectLang($message) === 'hi') {
                $reply = ['en' => $reply['hi'], 'hi' => $reply['hi']];
            }
        }

        ChatMessage::create(['user_id' => $user->id, 'filing_id' => $filing?->id, 'role' => 'user', 'content' => $message, 'lang' => $lang, 'step' => $step]);
        $saved = ChatMessage::create([
            'user_id' => $user->id, 'filing_id' => $filing?->id, 'role' => 'assistant',
            'content' => $reply[$lang] ?? $reply['en'], 'content_bilingual' => $reply, 'lang' => $lang, 'step' => $step, 'driver' => $driver,
        ]);

        return [
            'reply' => $reply,
            'text' => $reply[$lang] ?? $reply['en'],
            'driver' => $driver,
            'suggestions' => $this->suggestions($step, $filing),
            'message_id' => $saved->id,
        ];
    }

    /** "Why?" button on a validation check. */
    public function explainCheck(?Filing $filing, string $checkId, string $lang): ?array
    {
        $check = collect($filing?->validation['checks'] ?? [])->firstWhere('id', $checkId);
        if (!$check) {
            return null;
        }
        $reply = $this->rules->explainCheck($check);
        $driver = 'rules';
        if ($this->llm->enabled()) {
            try {
                $ctx = ContextBuilder::toPrompt($this->context->build($filing, 'validation'));
                $text = $this->llm->chat([
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT . "\n\n" . $ctx],
                    ['role' => 'user', 'content' => 'Explain this validation result to me simply: why it matters and exactly how to fix it. Answer in ' . ($lang === 'hi' ? 'Hindi' : 'English') . ".\n" . json_encode($check, JSON_UNESCAPED_UNICODE)],
                ]);
                $reply = ['en' => $text, 'hi' => $text];
                $driver = $this->llm->name();
            } catch (Throwable $e) {
                Log::info('Explain via LLM failed', ['error' => $e->getMessage()]);
            }
        }

        return ['check' => $check, 'reply' => $reply, 'text' => $reply[$lang] ?? $reply['en'], 'driver' => $driver];
    }

    public function suggestions(?string $step, ?Filing $filing = null): array
    {
        $key = $step;
        if ($step === 'income' && $filing && ($filing->answers['business'] ?? 'none') !== 'none') {
            $key = 'business';
        }
        $list = RuleBasedCa::SUGGESTIONS[$key] ?? RuleBasedCa::SUGGESTIONS['personal'];

        return array_map(fn ($s) => ['en' => $s[0], 'hi' => $s[1]], $list);
    }
}
