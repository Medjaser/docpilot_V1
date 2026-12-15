<?php

use App\Domain\Assistant\AssistantActionParser;

it('parse les jetons action et filtre les mutations pour un lecteur', function () {
    $parser = new AssistantActionParser;

    $raw = <<<'TXT'
❌ Non, Plomberie Martin ne peut pas intervenir.
[[action:reminder|subcontractor:12|Envoyer une relance]]
[[action:reject|document:45|reason:expired|Rejeter (document expiré)]]
[[action:open|subcontractor:12|Ouvrir la fiche]]
TXT;

    $managerResult = $parser->parse($raw, canMutate: true);
    expect($managerResult['actions'])->toHaveCount(3);
    expect($managerResult['actions'][0]['type'])->toBe('reminder');
    expect($managerResult['actions'][1]['reason'])->toBe('expired');
    expect($managerResult['text'])->not->toContain('[[action:');

    $viewerResult = $parser->parse($raw, canMutate: false);
    expect($viewerResult['actions'])->toHaveCount(1);
    expect($viewerResult['actions'][0]['type'])->toBe('open');
});
