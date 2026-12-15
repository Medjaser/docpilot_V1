<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Rules\DocumentDateChecker;
use App\Domain\Assistant\Rules\FrenchDateParser;
use App\Domain\Assistant\Rules\SiteReadinessEvaluator;
use App\Domain\Assistant\Rules\TextNormalizer;
use Carbon\CarbonImmutable;

/**
 * Moteur déterministe local de l'Assistant DocPilot.
 *
 * Exécute les 3 missions à partir des outils AssistantToolbox et des règles pures (Rules/).
 */
final class LocalAssistantEngine
{
    private const VALIDATION_KEYWORDS = ['verifie', 'verifier', 'controle', 'controler', 'coherent', 'dates', 'valide ce'];

    private const CHANTIER_KEYWORDS = ['intervenir', 'travailler', 'chantier', 'peut il', 'peut elle', 'disponible'];

    private const SEARCH_KEYWORDS = ['ouvre', 'montre', 'trouve', 'cherche', 'quels', 'quel', 'liste', 'affiche'];

    private const CATEGORY_SYNONYMS = [
        'rc pro' => ['responsabilite civile', 'rc pro'],
        'rc' => ['responsabilite civile', 'rc pro'],
        'kbis' => ['kbis', 'immatriculation'],
        'decennale' => ['decennale'],
        'vigilance' => ['vigilance', 'urssaf'],
        'urssaf' => ['vigilance', 'urssaf'],
        'fiscale' => ['fiscale', 'regularite fiscale'],
        'salaries' => ['salaries etrangers'],
        'rib' => ['rib'],
        'habilitation' => ['habilitation'],
    ];

    public function __construct(
        private readonly AssistantToolbox $toolbox,
        private readonly FrenchDateParser $dateParser = new FrenchDateParser,
        private readonly DocumentDateChecker $dateChecker = new DocumentDateChecker,
        private readonly SiteReadinessEvaluator $readinessEvaluator = new SiteReadinessEvaluator,
    ) {}

    /**
     * @param  array{
     *     current_document_id?: ?int,
     *     current_subcontractor_id?: ?int,
     *     context_document_id?: ?int,
     *     context_subcontractor_id?: ?int,
     *     company_name?: string
     * }  $context
     */
    public function respond(string $message, CarbonImmutable $today, bool $canMutate, array $context = []): string
    {
        $normalized = TextNormalizer::normalize($message);
        $currentDocId = $context['current_document_id'] ?? $context['context_document_id'] ?? null;
        $currentSubId = $context['current_subcontractor_id'] ?? $context['context_subcontractor_id'] ?? null;

        if ($this->isOtherCompanyRequest($normalized, $context['company_name'] ?? '')) {
            return 'Je n\'ai accès qu\'aux données de votre entreprise et je ne peux consulter aucune autre entreprise.';
        }

        $intent = $this->detectIntent($normalized);

        if ($intent === 'validation') {
            return $this->handleValidation($normalized, $today, $canMutate, $currentDocId, $currentSubId);
        }

        if ($intent === 'chantier') {
            return $this->handleSiteReadiness($message, $normalized, $today, $canMutate, $currentSubId);
        }

        if ($intent === 'recherche') {
            return $this->handleSearch($normalized, $currentSubId);
        }

        // G. Hors périmètre : uniquement si AUCUN mot-clé de mission, AUCUN sous-traitant et AUCUNE catégorie n'est reconnu
        $subMatch = $this->toolbox->matchSubcontractorInText($normalized);
        if ($subMatch['match'] !== null) {
            return "Souhaitez-vous vérifier un document de {$subMatch['match']['legal_name']} ou contrôler son aptitude pour un chantier ?";
        }

        if ($this->hasCategoryKeyword($normalized)) {
            return 'Quel sous-traitant ou quel document souhaitez-vous vérifier ? (ex. Kbis d\'ÉlecPro Services)';
        }

        return 'Je ne peux pas vous aider sur ce sujet : je suis uniquement dédié au contrôle de documents, à la recherche de sous-traitants et à la vérification d\'intervention sur chantier.';
    }

    private function detectIntent(string $normalized): ?string
    {
        if ($this->containsAnyKeyword($normalized, self::VALIDATION_KEYWORDS)) {
            return 'validation';
        }

        if ($this->containsAnyKeyword($normalized, self::CHANTIER_KEYWORDS)) {
            return 'chantier';
        }

        if ($this->containsAnyKeyword($normalized, self::SEARCH_KEYWORDS)) {
            return 'recherche';
        }

        return null;
    }

    private function handleValidation(
        string $normalized,
        CarbonImmutable $today,
        bool $canMutate,
        ?int $currentDocId,
        ?int $currentSubId,
    ): string {
        $explicitDocId = $this->extractId($normalized, 'document');
        if ($explicitDocId !== null) {
            return $this->formatSingleDocumentCheck($explicitDocId, $today, $canMutate);
        }

        $subMatch = $this->toolbox->matchSubcontractorInText($normalized);

        if ($subMatch['match'] === null && str_contains($normalized, 'ce document')) {
            if ($currentDocId !== null) {
                return $this->formatSingleDocumentCheck($currentDocId, $today, $canMutate);
            }

            return 'Quel document souhaitez-vous vérifier ? (ex. Kbis d\'ÉlecPro Services)';
        }

        if ($subMatch['match'] === null && ! $this->hasCategoryKeyword($normalized)) {
            if ($currentDocId !== null) {
                return $this->formatSingleDocumentCheck($currentDocId, $today, $canMutate);
            }

            if ($currentSubId !== null && str_contains($normalized, 'ce sous traitant')) {
                return $this->checkSubcontractorDocuments($currentSubId, $normalized, $today, $canMutate);
            }

            if ($subMatch['suggestions'] !== []) {
                $sug = collect($subMatch['suggestions'])->pluck('name')->implode(', ');

                return "Sous-traitant non trouvé avec certitude. Vouliez-vous dire : {$sug} ?";
            }

            return 'Quel document souhaitez-vous vérifier ? (ex. Kbis d\'ÉlecPro Services)';
        }

        if ($subMatch['match'] === null) {
            if ($currentSubId !== null) {
                return $this->checkSubcontractorDocuments($currentSubId, $normalized, $today, $canMutate);
            }

            return 'Quel document souhaitez-vous vérifier ? (ex. Kbis d\'ÉlecPro Services)';
        }

        return $this->checkSubcontractorDocuments((int) $subMatch['match']['id'], $normalized, $today, $canMutate);
    }

    private function checkSubcontractorDocuments(int $subcontractorId, string $normalized, CarbonImmutable $today, bool $canMutate): string
    {
        $sub = $this->toolbox->getSubcontractor($subcontractorId);
        if ($sub === null) {
            return 'Sous-traitant introuvable dans votre entreprise.';
        }

        $matchedDoc = $this->matchDocumentInSubcontractor($sub['documents'], $normalized);
        if ($matchedDoc !== null) {
            return $this->formatSingleDocumentCheck((int) $matchedDoc['id'], $today, $canMutate);
        }

        // Si le sous-traitant est trouvé mais pas de document précis : vérifier tous ses documents
        $expiringSoonDays = (int) config('docpilot.documents.expiring_soon_days', 30);
        $issues = [];
        foreach ($sub['documents'] as $doc) {
            $check = $this->dateChecker->check($doc, $today, $expiringSoonDays);
            $all = array_merge($check['alerts'], $check['warnings']);
            if ($all !== []) {
                $issues[] = "- {$doc['type_name']} : {$all[0]}";
            }
        }

        if ($issues === []) {
            return "✅ Tous les documents de {$sub['legal_name']} ont des dates cohérentes.\n"
                ."[[action:open|subcontractor:{$sub['id']}|Ouvrir la fiche]]";
        }

        $lines = ["⚠️ Contrôle des documents de {$sub['legal_name']} :"];
        foreach (array_slice($issues, 0, 5) as $line) {
            $lines[] = $line;
        }
        $lines[] = "[[action:open|subcontractor:{$sub['id']}|Ouvrir la fiche]]";

        return implode("\n", $lines);
    }

    private function formatSingleDocumentCheck(int $documentId, CarbonImmutable $today, bool $canMutate): string
    {
        $doc = $this->toolbox->getDocument($documentId);
        if ($doc === null) {
            return "Document #{$documentId} introuvable dans votre entreprise.";
        }

        $expiringSoonDays = (int) config('docpilot.documents.expiring_soon_days', 30);
        $check = $this->dateChecker->check($doc, $today, $expiringSoonDays);
        $title = "{$doc['category_name']} de {$doc['subcontractor_name']}";

        if ($check['is_coherent']) {
            $expLabel = ! empty($doc['expiration_date'])
                ? 'expire le '.CarbonImmutable::parse($doc['expiration_date'])->format('d/m/Y')
                : 'sans date d\'expiration';

            return "✅ Les dates du document {$title} sont cohérentes ({$expLabel}).\n"
                ."Suggestion : vous pouvez valider ce document si le contenu visuel est conforme.\n"
                ."[[action:open|document:{$documentId}|Ouvrir le document]]";
        }

        $points = array_merge($check['alerts'], $check['warnings']);
        $count = count($points);
        $header = $check['alerts'] !== []
            ? "⚠️ {$count} point(s) à vérifier sur {$title} :"
            : "⚠️ {$count} point(s) d'attention sur {$title} :";

        $lines = [$header];
        foreach (array_slice($points, 0, 4) as $point) {
            $lines[] = "- {$point}";
        }

        if ($check['suggested_reason'] !== null && $canMutate) {
            $reason = $check['suggested_reason'];
            $reasonLabel = match ($reason) {
                'expired' => 'Rejeter (document expiré)',
                'missing_date' => 'Rejeter (date absente)',
                default => 'Rejeter (document incorrect)',
            };
            $lines[] = 'Suggestion : rejeter ce document avec le motif adapté.';
            $lines[] = "[[action:reject|document:{$documentId}|reason:{$reason}|{$reasonLabel}]]";
        } else {
            $lines[] = 'Suggestion : vérifiez la pièce avant toute décision.';
        }

        return implode("\n", $lines);
    }

    private function handleSiteReadiness(
        string $rawMessage,
        string $normalized,
        CarbonImmutable $today,
        bool $canMutate,
        ?int $currentSubId,
    ): string {
        $parsedDate = $this->dateParser->parse($rawMessage, $today);
        $targetDate = $parsedDate['date'];
        $subcontractorId = null;

        if (str_contains($normalized, 'ce sous traitant') && $currentSubId !== null) {
            $subcontractorId = $currentSubId;
        } else {
            $subMatch = $this->toolbox->matchSubcontractorInText($normalized);
            if ($subMatch['match'] !== null) {
                $subcontractorId = (int) $subMatch['match']['id'];
            } elseif ($subMatch['suggestions'] !== []) {
                $names = implode(', ', array_column($subMatch['suggestions'], 'name'));

                return "Sous-traitant non trouvé. Vouliez-vous dire : {$names} ?";
            } elseif ($currentSubId !== null && ! preg_match('/\b(de|pour)\s+[a-z0-9]{3,}/', $normalized)) {
                $subcontractorId = $currentSubId;
            }
        }

        if ($subcontractorId === null) {
            return 'Quel sous-traitant souhaitez-vous vérifier pour ce chantier ?';
        }

        $sub = $this->toolbox->getSubcontractor($subcontractorId);
        if ($sub === null) {
            return 'Sous-traitant introuvable dans votre entreprise.';
        }

        $expiringSoonDays = (int) config('docpilot.documents.expiring_soon_days', 30);
        $eval = $this->readinessEvaluator->evaluate($sub['documents'], $targetDate, $expiringSoonDays);
        $dateFr = $targetDate->format('d/m/Y');
        $name = $sub['legal_name'];
        $pastNotice = $parsedDate['is_past'] ? "⚠️ Attention : la date demandée ({$dateFr}) est déjà passée.\n" : '';

        if ($eval['verdict'] === 'no') {
            $lines = ["{$pastNotice}❌ Non, {$name} ne peut pas intervenir le {$dateFr}."];
            foreach (array_slice($eval['blocking'], 0, 4) as $item) {
                $lines[] = "- {$item}";
            }
            $lines[] = "Score de complétude : {$sub['completeness_score']} %.";

            if ($canMutate) {
                $lines[] = "[[action:reminder|subcontractor:{$sub['id']}|Envoyer une relance]]";
            }
            $lines[] = "[[action:open|subcontractor:{$sub['id']}|Ouvrir la fiche]]";

            return implode("\n", $lines);
        }

        if ($eval['verdict'] === 'yes_with_reserve') {
            $lines = ["{$pastNotice}⚠️ Oui avec réserve, {$name} peut intervenir le {$dateFr}."];
            foreach (array_slice($eval['watch'], 0, 4) as $item) {
                $lines[] = "- {$item}";
            }
            $lines[] = "Score de complétude : {$sub['completeness_score']} %.";
            $lines[] = "[[action:open|subcontractor:{$sub['id']}|Ouvrir la fiche]]";

            return implode("\n", $lines);
        }

        return "{$pastNotice}✅ Oui, {$name} peut intervenir le {$dateFr} : tous les documents obligatoires sont conformes.\n"
            ."Score de complétude : {$sub['completeness_score']} %.\n"
            ."[[action:open|subcontractor:{$sub['id']}|Ouvrir la fiche]]";
    }

    private function handleSearch(string $normalized, ?int $currentSubId): string
    {
        $filters = [];

        if (str_contains($normalized, 'incomplet')) {
            $filters['status'] = 'incomplete';
        } elseif (str_contains($normalized, 'complet')) {
            $filters['status'] = 'complete';
        } elseif (str_contains($normalized, 'critique') || str_contains($normalized, '50')) {
            $filters['status'] = 'critique';
        } elseif (str_contains($normalized, 'expire')) {
            $filters['status'] = 'expired_documents';
        }

        if (preg_match('/\ba\s+([a-z0-9\-]+(?:\s+[a-z0-9\-]+)?)$/', $normalized, $m)) {
            $filters['city'] = trim($m[1]);
        }

        if (preg_match('/\ben\s+([a-z0-9\-]+(?:\s+[a-z0-9\-]+)?)/', $normalized, $m)) {
            $filters['activity'] = trim($m[1]);
        } else {
            $matchedActivity = $this->matchActivityWord($normalized);
            if ($matchedActivity !== null) {
                $filters['activity'] = $matchedActivity;
            }
        }

        // Recherche directe d'un sous-traitant nommé dans la phrase s'il n'y a pas de filtre collectif
        if ($filters === []) {
            if (str_contains($normalized, 'ce sous traitant') && $currentSubId !== null) {
                $sub = $this->toolbox->getSubcontractor($currentSubId);
                if ($sub !== null) {
                    return "{$sub['legal_name']} — {$sub['status_label']} ({$sub['completeness_score']} %).\n"
                        ."[[action:open|subcontractor:{$sub['id']}|Ouvrir la fiche]]";
                }
            }

            $subMatch = $this->toolbox->matchSubcontractorInText($normalized);
            if ($subMatch['match'] !== null) {
                $sub = $this->toolbox->getSubcontractor((int) $subMatch['match']['id']);
                if ($sub !== null) {
                    return "{$sub['legal_name']} — {$sub['status_label']} ({$sub['completeness_score']} %).\n"
                        ."[[action:open|subcontractor:{$sub['id']}|Ouvrir la fiche]]";
                }
            }

            $cleaned = preg_replace('/\b(ouvre|montre|trouve|cherche|affiche|liste|quels|quel|moi|les|le|la|des|du|un|une|ont|avec|sous|traitants?|dossier|fiche)\b/', ' ', $normalized);
            $cleaned = trim((string) preg_replace('/\s+/', ' ', (string) $cleaned));
            if ($cleaned !== '') {
                $filters['query'] = $cleaned;
            }
        }

        $search = $this->toolbox->searchSubcontractors($filters);
        $results = $search['results'];

        if ($results === []) {
            if ($search['suggestions'] !== []) {
                $sug = collect($search['suggestions'])->map(fn ($s) => "{$s['name']}".($s['city'] ? " ({$s['city']})" : ''))->implode(', ');

                return "Aucun sous-traitant trouvé. Orthographe proche : {$sug}.";
            }

            return 'Aucun sous-traitant ne correspond à votre recherche.';
        }

        if (count($results) === 1 && ! isset($filters['city']) && ! isset($filters['activity']) && ! isset($filters['status'])) {
            $sub = $results[0];

            return "{$sub['legal_name']} — {$sub['status_label']} ({$sub['completeness_score']} %).\n"
                ."[[action:open|subcontractor:{$sub['id']}|Ouvrir la fiche]]";
        }

        $total = count($results);
        $top = array_slice($results, 0, 5);
        $header = isset($filters['city'])
            ? "{$total} sous-traitant(s) à {$filters['city']} :"
            : "{$total} sous-traitant(s) trouvé(s) :";

        $lines = [$header];
        foreach ($top as $sub) {
            $cityPart = $sub['city'] ? " ({$sub['city']})" : '';
            $lines[] = "- {$sub['legal_name']}{$cityPart} — ".mb_strtolower($sub['status_label'])." ({$sub['completeness_score']} %)";
        }

        $filterParam = http_build_query(array_filter($filters));
        $lines[] = "[[action:open|subcontractor_list:{$filterParam}|Voir la liste filtrée]]";

        return implode("\n", $lines);
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @return array<string, mixed>|null
     */
    private function matchDocumentInSubcontractor(array $documents, string $normalized): ?array
    {
        $best = null;
        $bestScore = 0;

        foreach ($documents as $doc) {
            $normCat = TextNormalizer::normalize((string) ($doc['type_name'] ?? ''));
            if ($normCat === '') {
                continue;
            }

            if (str_contains($normalized, $normCat)) {
                $score = mb_strlen($normCat);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $doc;
                }

                continue;
            }

            foreach (self::CATEGORY_SYNONYMS as $keyword => $targets) {
                if (preg_match('/\b'.preg_quote($keyword, '/').'\b/', $normalized) !== 1) {
                    continue;
                }

                foreach ($targets as $target) {
                    if (str_contains($normCat, $target)) {
                        $score = mb_strlen($keyword) + 10;
                        if ($score > $bestScore) {
                            $bestScore = $score;
                            $best = $doc;
                        }
                    }
                }
            }

            // Correspondance sur mots significatifs de la catégorie (ex. "decennale", "vigilance", "habilitation")
            foreach (explode(' ', $normCat) as $word) {
                if (mb_strlen($word) >= 5 && preg_match('/\b'.preg_quote($word, '/').'\b/', $normalized) === 1) {
                    $score = mb_strlen($word);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $best = $doc;
                    }
                }
            }
        }

        return $best;
    }

    private function matchActivityWord(string $normalized): ?string
    {
        $activities = $this->toolbox->distinctActivities();
        $questionTokens = array_values(array_filter(explode(' ', $normalized), fn ($t) => mb_strlen($t) >= 4));

        foreach ($activities as $activity) {
            $normActivity = TextNormalizer::normalize($activity);
            foreach ($questionTokens as $token) {
                if (str_contains($normActivity, $token)) {
                    return $token;
                }
            }
        }

        return null;
    }

    private function hasCategoryKeyword(string $normalized): bool
    {
        foreach (array_keys(self::CATEGORY_SYNONYMS) as $kw) {
            if (preg_match('/\b'.preg_quote($kw, '/').'\b/', $normalized) === 1) {
                return true;
            }
        }

        return preg_match('/\b(document|attestation|assurance)\b/', $normalized) === 1;
    }

    /**
     * @param  list<string>  $keywords
     */
    private function containsAnyKeyword(string $normalized, array $keywords): bool
    {
        foreach ($keywords as $kw) {
            if (preg_match('/\b'.preg_quote($kw, '/').'\b/', $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isOtherCompanyRequest(string $normalized, string $companyName): bool
    {
        if (str_contains($normalized, 'concurrent') || str_contains($normalized, 'autre entreprise')) {
            return $companyName === '' || ! str_contains(TextNormalizer::normalize($companyName), 'concurrent');
        }

        return false;
    }

    private function extractId(string $normalized, string $prefix): ?int
    {
        if (preg_match('/'.$prefix.'\s+(\d+)/', $normalized, $m)) {
            return (int) $m[1];
        }

        return null;
    }
}
