<?php

use App\Domain\Assistant\Rules\DocumentDateChecker;
use App\Domain\Assistant\Rules\FrenchDateParser;
use App\Domain\Assistant\Rules\SiteReadinessEvaluator;
use App\Domain\Assistant\Rules\TextNormalizer;
use Carbon\CarbonImmutable;

it('normalise le texte en minuscules sans accents ni ponctuation', function () {
    expect(TextNormalizer::normalize("Vérifie l'ÉlecPro Services !"))
        ->toBe('verifie l elecpro services');
});

it('interprète les dates françaises en Europe/Paris et signale les dates passées', function () {
    $parser = new FrenchDateParser;
    $today = CarbonImmutable::parse('2026-12-15', 'Europe/Paris'); // Mardi

    expect($parser->parse("aujourd'hui", $today)['date']->toDateString())->toBe('2026-12-15');
    expect($parser->parse('demain', $today)['date']->toDateString())->toBe('2026-12-16');
    expect($parser->parse('lundi', $today)['date']->toDateString())->toBe('2026-12-21');
    expect($parser->parse('vendredi prochain', $today)['date']->toDateString())->toBe('2026-12-18');
    expect($parser->parse('dans 2 semaines', $today)['date']->toDateString())->toBe('2026-12-29');
    expect($parser->parse('le 20/01/2027', $today)['date']->toDateString())->toBe('2027-01-20');

    $past = $parser->parse('le 01/12/2026', $today);
    expect($past['is_past'])->toBeTrue();
});

it('détecte les anomalies de dates et écarts de validité sur un document', function () {
    $checker = new DocumentDateChecker;
    $today = CarbonImmutable::parse('2026-12-15');

    $expired = $checker->check([
        'has_expiration_date' => true,
        'default_validity_months' => 3,
        'issue_date' => '2026-01-01',
        'expiration_date' => '2026-04-01',
    ], $today);

    expect($expired['is_coherent'])->toBeFalse();
    expect($expired['suggested_reason'])->toBe('expired');

    $mismatch = $checker->check([
        'has_expiration_date' => true,
        'default_validity_months' => 3,
        'issue_date' => '2026-12-01',
        'expiration_date' => '2027-12-01',
    ], $today);

    expect($mismatch['is_coherent'])->toBeFalse();
    expect($mismatch['warnings'][0])->toContain('12 mois');
});

it('évalue le verdict chantier oui / avec réserve / non', function () {
    $evaluator = new SiteReadinessEvaluator;
    $target = CarbonImmutable::parse('2027-01-20');

    $yes = $evaluator->evaluate([[
        'type_name' => 'Kbis',
        'is_mandatory' => true,
        'status' => 'valid',
        'status_label' => 'Valide',
        'expiration_date' => '2027-06-01',
    ]], $target, 30);
    expect($yes['verdict'])->toBe('yes');

    $reserve = $evaluator->evaluate([[
        'type_name' => 'Kbis',
        'is_mandatory' => true,
        'status' => 'valid',
        'status_label' => 'Valide',
        'expiration_date' => '2027-02-01',
    ]], $target, 30);
    expect($reserve['verdict'])->toBe('yes_with_reserve');

    $no = $evaluator->evaluate([[
        'type_name' => 'URSSAF',
        'is_mandatory' => true,
        'status' => 'missing',
        'status_label' => 'Manquant',
        'expiration_date' => null,
    ]], $target, 30);
    expect($no['verdict'])->toBe('no');
});
