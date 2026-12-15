<?php

namespace App\Domain\Assistant;

use App\Models\User;
use Carbon\CarbonImmutable;

final class AssistantService
{
    public function __construct(
        private readonly AssistantPromptBuilder $promptBuilder,
        private readonly LlmAssistantClient $llmClient,
        private readonly LocalAssistantEngine $localEngine,
        private readonly AssistantActionParser $actionParser,
    ) {}

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @param  array{
     *     current_document_id?: ?int,
     *     current_subcontractor_id?: ?int,
     *     context_document_id?: ?int,
     *     context_subcontractor_id?: ?int
     * }  $context
     * @return array{
     *     text: string,
     *     actions: list<array{type: string, target_type: string, target_id: string, reason: ?string, label: string}>
     * }
     */
    public function ask(User $user, string $message, array $history = [], array $context = [], ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today('Europe/Paris');
        $canMutate = $user->role?->canManage() === true;
        $driver = (string) config('docpilot.assistant.driver', 'auto');

        $rawReply = null;
        if ($driver !== 'local' && $this->llmClient->isConfigured()) {
            $systemPrompt = $this->promptBuilder->build($user, $today);
            $userPrompt = $this->enrichUserMessage($message, $context);
            $rawReply = $this->llmClient->chat($systemPrompt, $userPrompt, $history);
        }

        if ($rawReply === null || trim($rawReply) === '') {
            $rawReply = $this->localEngine->respond($message, $today, $canMutate, $context + [
                'company_name' => $user->company?->trade_name ?: ($user->company?->name ?? ''),
            ]);
        }

        return $this->actionParser->parse($rawReply, $canMutate);
    }

    /**
     * @param  array{
     *     current_document_id?: ?int,
     *     current_subcontractor_id?: ?int,
     *     context_document_id?: ?int,
     *     context_subcontractor_id?: ?int
     * }  $context
     */
    private function enrichUserMessage(string $message, array $context): string
    {
        $docId = $context['current_document_id'] ?? $context['context_document_id'] ?? null;
        $subId = $context['current_subcontractor_id'] ?? $context['context_subcontractor_id'] ?? null;

        $hints = [];
        if (! empty($docId)) {
            $hints[] = "Document consulté : ID {$docId}";
        }
        if (! empty($subId)) {
            $hints[] = "Sous-traitant consulté : ID {$subId}";
        }

        return $hints === [] ? $message : $message."\n[Contexte page : ".implode(', ', $hints).']';
    }
}
