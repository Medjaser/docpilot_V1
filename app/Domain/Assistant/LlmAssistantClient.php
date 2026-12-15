<?php

namespace App\Domain\Assistant;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client HTTP léger pour appels LLM avec tool-calling (Mistral / OpenAI-compatible ou Gemini).
 */
final class LlmAssistantClient
{
    public function __construct(private readonly AssistantToolbox $toolbox) {}

    public function isConfigured(): bool
    {
        $apiKey = (string) config('services.assistant_llm.api_key', '');
        $provider = (string) config('services.assistant_llm.provider', 'local');

        return $apiKey !== '' && $provider !== 'local';
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    public function chat(string $systemPrompt, string $userMessage, array $history = []): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $provider = strtolower((string) config('services.assistant_llm.provider', 'mistral'));

        try {
            return match ($provider) {
                'gemini' => $this->chatGemini($systemPrompt, $userMessage, $history),
                default => $this->chatOpenAiCompatible($provider, $systemPrompt, $userMessage, $history),
            };
        } catch (\Throwable $e) {
            Log::warning('Assistant DocPilot LLM fallback', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    private function chatOpenAiCompatible(string $provider, string $systemPrompt, string $userMessage, array $history): ?string
    {
        $baseUrl = rtrim((string) (config('services.assistant_llm.base_url') ?: match ($provider) {
            'openai' => 'https://api.openai.com/v1',
            default => 'https://api.mistral.ai/v1',
        }), '/');
        $model = (string) (config('services.assistant_llm.model') ?: match ($provider) {
            'openai' => 'gpt-4o-mini',
            default => 'mistral-small-latest',
        });
        $apiKey = (string) config('services.assistant_llm.api_key');
        $timeout = (int) config('services.assistant_llm.timeout', 15);

        $messages = [['role' => 'system', 'content' => $systemPrompt]];
        foreach (array_slice($history, -6) as $turn) {
            $messages[] = ['role' => $turn['role'], 'content' => $turn['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $userMessage];

        for ($step = 0; $step < 4; $step++) {
            $response = Http::timeout($timeout)
                ->withToken($apiKey)
                ->post("{$baseUrl}/chat/completions", [
                    'model' => $model,
                    'messages' => $messages,
                    'tools' => $this->openAiToolDefinitions(),
                    'temperature' => 0.1,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $choice = $response->json('choices.0.message');
            if (! is_array($choice)) {
                return null;
            }

            $toolCalls = $choice['tool_calls'] ?? [];
            if ($toolCalls === []) {
                return is_string($choice['content'] ?? null) ? trim($choice['content']) : null;
            }

            $messages[] = $choice;

            foreach ($toolCalls as $call) {
                $name = (string) ($call['function']['name'] ?? '');
                $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
                $result = $this->executeTool($name, is_array($args) ? $args : []);

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'] ?? $name,
                    'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                ];
            }
        }

        return null;
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    private function chatGemini(string $systemPrompt, string $userMessage, array $history): ?string
    {
        $model = (string) (config('services.assistant_llm.model') ?: 'gemini-2.5-flash');
        $apiKey = (string) config('services.assistant_llm.api_key');
        $timeout = (int) config('services.assistant_llm.timeout', 15);
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

        $contents = [];
        foreach (array_slice($history, -6) as $turn) {
            $contents[] = [
                'role' => $turn['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => $turn['content']]],
            ];
        }
        $contents[] = ['role' => 'user', 'parts' => [['text' => $userMessage]]];

        for ($step = 0; $step < 4; $step++) {
            $response = Http::timeout($timeout)
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->post($url, [
                    'system_instruction' => ['parts' => [['text' => $systemPrompt]]],
                    'contents' => $contents,
                    'tools' => [['function_declarations' => $this->geminiToolDefinitions()]],
                    'generationConfig' => ['temperature' => 0.1],
                ]);

            if (! $response->successful()) {
                return null;
            }

            $parts = $response->json('candidates.0.content.parts');
            if (! is_array($parts)) {
                return null;
            }

            $functionCalls = array_values(array_filter($parts, fn ($p) => isset($p['functionCall'])));
            if ($functionCalls === []) {
                $texts = array_map(fn ($p) => (string) ($p['text'] ?? ''), $parts);

                return trim(implode("\n", array_filter($texts))) ?: null;
            }

            $contents[] = ['role' => 'model', 'parts' => $parts];

            $responseParts = [];
            foreach ($functionCalls as $part) {
                $name = (string) ($part['functionCall']['name'] ?? '');
                $args = $part['functionCall']['args'] ?? [];
                $result = $this->executeTool($name, is_array($args) ? $args : []);

                $responseParts[] = [
                    'functionResponse' => [
                        'name' => $name,
                        'response' => ['result' => $result],
                    ],
                ];
            }

            $contents[] = ['role' => 'user', 'parts' => $responseParts];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function executeTool(string $name, array $args): mixed
    {
        return match ($name) {
            'search_subcontractors' => $this->toolbox->searchSubcontractors($args),
            'get_subcontractor' => $this->toolbox->getSubcontractor((int) ($args['id'] ?? 0)),
            'get_document' => $this->toolbox->getDocument((int) ($args['id'] ?? 0)),
            'get_page_url' => $this->toolbox->getPageUrl((string) ($args['type'] ?? ''), $args['id'] ?? null),
            default => ['error' => 'Outil inconnu'],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openAiToolDefinitions(): array
    {
        return array_map(fn (array $decl): array => [
            'type' => 'function',
            'function' => $decl,
        ], $this->geminiToolDefinitions());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function geminiToolDefinitions(): array
    {
        return [
            [
                'name' => 'search_subcontractors',
                'description' => 'Recherche des sous-traitants de l\'entreprise courante (max 20).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string'],
                        'city' => ['type' => 'string'],
                        'activity' => ['type' => 'string'],
                        'status' => ['type' => 'string'],
                        'tag' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'get_subcontractor',
                'description' => 'Retourne la fiche d\'un sous-traitant et ses documents attendus.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer']],
                    'required' => ['id'],
                ],
            ],
            [
                'name' => 'get_document',
                'description' => 'Retourne les métadonnées, dates, validité habituelle et commentaire d\'un document.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer']],
                    'required' => ['id'],
                ],
            ],
            [
                'name' => 'get_page_url',
                'description' => 'Construit l\'URL interne vers subcontractor, document ou subcontractor_list.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string'],
                        'id' => ['type' => 'string'],
                    ],
                    'required' => ['type'],
                ],
            ],
        ];
    }
}
