<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal OpenAI-compatible chat client. Works with free tiers / local models:
 * Google Gemini (OpenAI endpoint), Groq, OpenRouter free models, Ollama, LM Studio.
 */
class LlmClient
{
    public function __construct(private array $cfg)
    {
    }

    public function enabled(): bool
    {
        return ($this->cfg['driver'] ?? 'rules') === 'openai' && !empty($this->cfg['base_url']) && !empty($this->cfg['model']);
    }

    public function name(): string
    {
        return $this->enabled() ? 'llm:' . $this->cfg['model'] : 'rules';
    }

    /**
     * @param array<int,array{role:string,content:string}> $messages
     */
    public function chat(array $messages, bool $json = false, ?int $maxTokens = null, float $temperature = 0.3): string
    {
        if (!$this->enabled()) {
            throw new RuntimeException('LLM is not configured (set AI_DRIVER=openai, AI_BASE_URL, AI_MODEL).');
        }
        $payload = [
            'model' => $this->cfg['model'],
            'messages' => $messages,
            'temperature' => $temperature,
            'max_tokens' => $maxTokens ?? ($this->cfg['max_tokens'] ?? 700),
        ];
        if ($json) {
            $payload['response_format'] = ['type' => 'json_object'];
        }
        $req = Http::timeout($this->cfg['timeout'] ?? 45)->acceptJson();
        if (!empty($this->cfg['api_key'])) {
            $req = $req->withToken($this->cfg['api_key']);
        }
        $res = $req->post($this->cfg['base_url'] . '/chat/completions', $payload);
        if ($res->failed() && $json) {
            // some providers do not support response_format — retry without it
            unset($payload['response_format']);
            $res = $req->post($this->cfg['base_url'] . '/chat/completions', $payload);
        }
        if ($res->failed()) {
            throw new RuntimeException('LLM request failed: HTTP ' . $res->status() . ' ' . mb_substr($res->body(), 0, 300));
        }
        $text = (string) data_get($res->json(), 'choices.0.message.content', '');
        if ($text === '') {
            throw new RuntimeException('LLM returned an empty answer.');
        }

        return $text;
    }

    /** Ask for JSON and decode it (tolerates ```json fences). */
    public function json(array $messages, ?int $maxTokens = null): array
    {
        $text = $this->chat($messages, true, $maxTokens, 0.0);
        $text = trim(preg_replace('/^```(json)?|```$/m', '', trim($text)));
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $text = $m[0];
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new RuntimeException('LLM did not return valid JSON.');
        }

        return $data;
    }
}
