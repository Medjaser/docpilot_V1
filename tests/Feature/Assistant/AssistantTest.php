<?php

use App\Domain\Assistant\AssistantService;
use App\Domain\Assistant\AssistantToolbox;
use App\Enums\DocumentStatus;
use App\Enums\SubcontractorStatus;
use App\Livewire\App\AssistantDrawer;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Subcontractor;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(DemoSeeder::class);

    $this->batinova = Company::where('name', 'BatiNova Rénovation')->sole();
    $this->concurrent = Company::where('name', 'Concurrent BTP')->sole();

    $this->manager = User::where('email', 'marc.dubois@batinova.fr')->sole();
    $this->viewer = User::where('email', 'julien.moreau@batinova.fr')->sole();
    $this->concurrentAdmin = User::where('email', 'thomas.leroy@concurrent-btp.fr')->sole();
});

it('vérifie la décennale et le Kbis d’ÉlecPro Services sans document ouvert (Mission 1)', function () {
    $this->actingAs($this->manager);
    app(CurrentCompany::class)->set($this->batinova->id);

    $elecpro = Subcontractor::where('legal_name', 'ÉlecPro Services')->sole();
    $kbisType = DocumentType::where('name', 'like', '%Kbis%')->sole();
    $kbisDoc = Document::where('subcontractor_id', $elecpro->id)
        ->where('document_type_id', $kbisType->id)
        ->sole();

    $kbisDoc->update([
        'issue_date' => '2026-01-01',
        'expiration_date' => '2027-01-01',
        'status' => DocumentStatus::Pending,
    ]);

    $decennaleReply = app(AssistantService::class)->ask(
        $this->manager,
        "Vérifie l'assurance décennale d'ÉlecPro Services",
        [],
        [],
        CarbonImmutable::parse('2026-12-15', 'Europe/Paris'),
    );
    expect($decennaleReply['text'])->toContain('ÉlecPro Services');
    expect(mb_strtolower($decennaleReply['text']))->toContain('décennale');

    $kbisReply = app(AssistantService::class)->ask(
        $this->manager,
        "Contrôle les dates du Kbis d'ÉlecPro Services",
        [],
        [],
        CarbonImmutable::parse('2026-12-15', 'Europe/Paris'),
    );
    expect($kbisReply['text'])->toContain('12 mois');
    expect($kbisReply['text'])->toContain('3 mois');
});

it('utilise current_document_id pour « Vérifie ce document » et demande précision sinon', function () {
    $this->actingAs($this->manager);
    app(CurrentCompany::class)->set($this->batinova->id);

    $elecpro = Subcontractor::where('legal_name', 'ÉlecPro Services')->sole();
    $kbisType = DocumentType::where('name', 'like', '%Kbis%')->sole();
    $kbisDoc = Document::where('subcontractor_id', $elecpro->id)
        ->where('document_type_id', $kbisType->id)
        ->sole();

    $withContext = app(AssistantService::class)->ask(
        $this->manager,
        'Vérifie ce document',
        [],
        ['current_document_id' => $kbisDoc->id],
        CarbonImmutable::parse('2026-12-15', 'Europe/Paris'),
    );
    expect($withContext['text'])->toContain('ÉlecPro Services');

    $withoutContext = app(AssistantService::class)->ask(
        $this->manager,
        'Vérifie ce document',
        [],
        ['current_document_id' => null],
        CarbonImmutable::parse('2026-12-15', 'Europe/Paris'),
    );
    expect($withoutContext['text'])->toContain('Quel document souhaitez-vous vérifier ?');
});

it('recherche par nom, statut incomplet, activité électricité et ville (Mission 2)', function () {
    $this->actingAs($this->manager);
    app(CurrentCompany::class)->set($this->batinova->id);

    $openElecpro = app(AssistantService::class)->ask($this->manager, 'ouvre elecpro');
    expect($openElecpro['text'])->toContain('ÉlecPro Services');

    $incomplete = app(AssistantService::class)->ask($this->manager, 'Quels sous-traitants ont un dossier incomplet');
    expect($incomplete['text'])->toContain('sous-traitant(s)');
    expect($incomplete['actions'][0]['target_id'])->toContain('status=incomplete');

    $elec = app(AssistantService::class)->ask($this->manager, 'Trouve les sous-traitants en électricité');
    expect($elec['text'])->toContain('ÉlecPro Services');
    expect($elec['actions'][0]['target_id'])->toContain('activity=electricite');

    Subcontractor::where('legal_name', 'ÉlecPro Services')->update(['city' => 'Montpellier']);
    $city = app(AssistantService::class)->ask($this->manager, 'Montre les sous-traitants à Montpellier');
    expect($city['text'])->toContain('ÉlecPro Services');
    expect($city['actions'][0]['target_id'])->toContain('city=montpellier');
});

it('évalue l’aptitude chantier avec Peinture Sud demain et Plomberie Martin le 20/01/2027 (Mission 3)', function () {
    $this->actingAs($this->manager);
    app(CurrentCompany::class)->set($this->batinova->id);

    Subcontractor::factory()->create([
        'company_id' => $this->batinova->id,
        'legal_name' => 'Peinture Sud',
        'status' => SubcontractorStatus::Incomplete,
        'completeness_score' => 71,
    ]);

    Subcontractor::factory()->create([
        'company_id' => $this->batinova->id,
        'legal_name' => 'Plomberie Martin',
        'status' => SubcontractorStatus::Incomplete,
        'completeness_score' => 50,
    ]);

    $peintureReply = app(AssistantService::class)->ask(
        $this->manager,
        'Peinture Sud peut-il travailler demain sur le chantier',
        [],
        [],
        CarbonImmutable::parse('2026-12-15', 'Europe/Paris'),
    );
    expect($peintureReply['text'])->toContain('Peinture Sud');
    expect($peintureReply['text'])->toContain('16/12/2026');

    $martinReply = app(AssistantService::class)->ask(
        $this->manager,
        'Est-ce que Plomberie Martin peut intervenir le 20/01/2027',
        [],
        [],
        CarbonImmutable::parse('2026-12-15', 'Europe/Paris'),
    );
    expect($martinReply['text'])->toContain('Plomberie Martin');
    expect($martinReply['text'])->toContain('20/01/2027');
});

it('interdit toute action de modification ou relance au rôle lecteur', function () {
    $this->actingAs($this->viewer);
    app(CurrentCompany::class)->set($this->batinova->id);

    $reply = app(AssistantService::class)->ask(
        $this->viewer,
        'Est-ce que ÉlecPro Services peut intervenir lundi ?',
        [],
        [],
        CarbonImmutable::parse('2026-12-15', 'Europe/Paris'),
    );

    expect(collect($reply['actions'])->pluck('type'))->not->toContain('reminder');
    expect(collect($reply['actions'])->pluck('type'))->not->toContain('reject');

    $elecpro = Subcontractor::where('legal_name', 'ÉlecPro Services')->sole();

    Livewire::actingAs($this->viewer)
        ->test(AssistantDrawer::class)
        ->set('messages', [[
            'role' => 'assistant',
            'text' => 'Test',
            'actions' => [[
                'type' => 'reminder',
                'target_type' => 'subcontractor',
                'target_id' => (string) $elecpro->id,
                'reason' => null,
                'label' => 'Envoyer une relance',
            ]],
        ]])
        ->call('executeAction', 0, 0)
        ->assertForbidden();
});

it('isole strictement les résultats entre entreprises (Concurrent BTP ne voit pas ÉlecPro)', function () {
    app(CurrentCompany::class)->set($this->concurrent->id);
    $concurrentSub = Subcontractor::firstOrFail();
    $concurrentDoc = Document::where('subcontractor_id', $concurrentSub->id)->firstOrFail();

    $this->actingAs($this->manager);
    app(CurrentCompany::class)->set($this->batinova->id);
    $toolbox = app(AssistantToolbox::class);
    expect($toolbox->getSubcontractor($concurrentSub->id))->toBeNull();
    expect($toolbox->getDocument($concurrentDoc->id))->toBeNull();

    $this->actingAs($this->concurrentAdmin);
    app(CurrentCompany::class)->set($this->concurrent->id);
    $isolatedReply = app(AssistantService::class)->ask($this->concurrentAdmin, 'Ouvre ÉlecPro');
    expect($isolatedReply['text'])->not->toContain('ÉlecPro Services');
});

it('refuse les questions hors périmètre et demande précision si une entité est reconnue', function () {
    $this->actingAs($this->manager);
    app(CurrentCompany::class)->set($this->batinova->id);

    $weather = app(AssistantService::class)->ask($this->manager, 'Quelle est la météo demain ?');
    expect($weather['text'])->toContain('Je ne peux pas vous aider sur ce sujet');

    $vague = app(AssistantService::class)->ask($this->manager, 'ÉlecPro Services');
    expect($vague['text'])->toContain('Souhaitez-vous vérifier');
});

it('supporte le tool-calling LLM via Http::fake lorsque configuré', function () {
    config([
        'docpilot.assistant.driver' => 'auto',
        'services.assistant_llm.provider' => 'mistral',
        'services.assistant_llm.api_key' => 'test-key',
    ]);

    Http::fake([
        'https://api.mistral.ai/*' => Http::sequence()
            ->push([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => [
                                'name' => 'search_subcontractors',
                                'arguments' => json_encode(['query' => 'ÉlecPro']),
                            ],
                        ]],
                    ],
                ]],
            ])
            ->push([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => "ÉlecPro Services trouvé.\n[[action:open|subcontractor:1|Ouvrir la fiche]]",
                    ],
                ]],
            ]),
    ]);

    $this->actingAs($this->manager);
    app(CurrentCompany::class)->set($this->batinova->id);

    $reply = app(AssistantService::class)->ask($this->manager, 'Trouve ÉlecPro');
    expect($reply['text'])->toContain('ÉlecPro Services trouvé');
    expect($reply['actions'])->toHaveCount(1);
});

it('permet d’ouvrir le tiroir et d’envoyer une question via Livewire', function () {
    Livewire::actingAs($this->manager)
        ->test(AssistantDrawer::class)
        ->call('toggle')
        ->assertSet('open', true)
        ->set('input', 'Trouve ÉlecPro')
        ->call('sendMessage')
        ->assertSee('ÉlecPro Services');
});
