<?php

namespace App\Livewire\App;

use App\Domain\Assistant\AssistantService;
use App\Domain\Assistant\AssistantToolbox;
use App\Domain\Audit\AuditLogger;
use App\Domain\Notifications\CompanyNotificationDispatcher;
use App\Models\Document;
use App\Models\Subcontractor;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

class AssistantDrawer extends Component
{
    public bool $open = false;

    public string $input = '';

    /** @var list<array{role: string, text: string, actions: list<array<string, mixed>>}> */
    public array $messages = [];

    #[Locked]
    public ?int $contextDocumentId = null;

    #[Locked]
    public ?int $contextSubcontractorId = null;

    public function boot(CurrentCompany $current): void
    {
        $user = Auth::user();
        if ($user && ! $user->isPlatformAdmin() && $user->company_id && ! $current->has()) {
            $current->set($user->company_id);
        }
    }

    public function mount(): void
    {
        if (request()->routeIs('documents.review')) {
            $id = request()->route('id');
            $this->contextDocumentId = is_numeric($id) ? (int) $id : null;
        } elseif (request()->routeIs('subcontractors.show')) {
            $id = request()->route('id');
            $this->contextSubcontractorId = is_numeric($id) ? (int) $id : null;
        }
    }

    public function toggle(): void
    {
        $this->open = ! $this->open;
    }

    public function sendQuickPrompt(string $prompt, AssistantService $assistant): void
    {
        $this->input = $prompt;
        $this->sendMessage($assistant);
    }

    public function sendMessage(AssistantService $assistant): void
    {
        $user = Auth::user();
        if (! $user || $user->isPlatformAdmin() || ! $user->company_id) {
            abort(403);
        }

        $this->authorize('viewAny', Subcontractor::class);

        $this->validate([
            'input' => ['required', 'string', 'max:500'],
        ], [
            'input.required' => 'Saisissez une question pour l\'assistant.',
            'input.max' => 'Votre message ne doit pas dépasser 500 caractères.',
        ]);

        $question = trim($this->input);
        $this->input = '';

        $history = collect($this->messages)
            ->map(fn (array $m): array => ['role' => $m['role'], 'content' => $m['text']])
            ->values()
            ->all();

        $this->messages[] = [
            'role' => 'user',
            'text' => $question,
            'actions' => [],
        ];

        $reply = $assistant->ask($user, $question, $history, [
            'current_document_id' => $this->contextDocumentId,
            'current_subcontractor_id' => $this->contextSubcontractorId,
        ]);

        $this->messages[] = [
            'role' => 'assistant',
            'text' => $reply['text'],
            'actions' => $reply['actions'],
        ];
    }

    public function executeAction(
        int $messageIndex,
        int $actionIndex,
        AssistantToolbox $toolbox,
        AuditLogger $audit,
        CompanyNotificationDispatcher $notifications,
    ) {
        $action = $this->messages[$messageIndex]['actions'][$actionIndex] ?? null;
        if (! is_array($action)) {
            return null;
        }

        $type = (string) ($action['type'] ?? '');
        $targetType = (string) ($action['target_type'] ?? '');
        $targetId = $action['target_id'] ?? null;

        if ($type === 'open') {
            $url = $toolbox->getPageUrl($targetType, $targetId);
            if ($url) {
                return $this->redirect($url, navigate: false);
            }

            return null;
        }

        if ($type === 'reminder' && $targetType === 'subcontractor' && is_numeric($targetId)) {
            $subcontractor = Subcontractor::findOrFail((int) $targetId);
            $this->authorize('remind', $subcontractor);

            $notifications->sendEmailToSubcontractor(
                company: Auth::user()->company,
                subcontractor: $subcontractor,
                type: 'subcontractor.manual_reminder',
                variables: ['sous_traitant' => $subcontractor->legal_name],
            );
            $audit->log('subcontractor.reminder_sent', $subcontractor, ['via' => 'assistant']);

            $this->messages[] = [
                'role' => 'assistant',
                'text' => "✅ Relance enregistrée pour {$subcontractor->legal_name}.",
                'actions' => [],
            ];

            return null;
        }

        if ($type === 'reject' && $targetType === 'document' && is_numeric($targetId)) {
            $document = Document::findOrFail((int) $targetId);
            $this->authorize('reject', $document);

            $url = route('documents.review', ['id' => $document->id], false);
            if (! empty($action['reason'])) {
                $url .= '?reason='.urlencode((string) $action['reason']);
            }

            return $this->redirect($url, navigate: false);
        }

        return null;
    }

    public function clearConversation(): void
    {
        $this->messages = [];
        $this->resetValidation();
    }

    public function render()
    {
        return view('livewire.app.assistant-drawer', [
            'canMutate' => Auth::user()?->role?->canManage() === true,
        ]);
    }
}
