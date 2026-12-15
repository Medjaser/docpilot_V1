<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Rules\TextNormalizer;
use App\Enums\SubcontractorStatus;
use App\Models\Document;
use App\Models\Subcontractor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Boîte à outils en lecture seule de l'Assistant DocPilot.
 *
 * Toutes les requêtes passent par les modèles BelongsToCompany (CompanyScope)
 * et vérifient explicitement les Policies (Gate::authorize).
 */
final class AssistantToolbox
{
    public const MAX_SEARCH_RESULTS = 20;

    /**
     * @param  array{query?: ?string, city?: ?string, activity?: ?string, status?: ?string, tag?: ?string}  $filters
     * @return array{results: list<array<string, mixed>>, suggestions: list<array{id: int, name: string, city: ?string}>}
     */
    public function searchSubcontractors(array $filters = []): array
    {
        Gate::authorize('viewAny', Subcontractor::class);

        $search = TextNormalizer::normalize((string) ($filters['query'] ?? ''));
        $city = TextNormalizer::normalize((string) ($filters['city'] ?? ''));
        $activity = TextNormalizer::normalize((string) ($filters['activity'] ?? ''));
        $status = TextNormalizer::normalize((string) ($filters['status'] ?? ''));
        $tag = trim((string) ($filters['tag'] ?? ''));

        $candidates = Subcontractor::query()
            ->whereNull('archived_at')
            ->orderBy('legal_name')
            ->get(['id', 'legal_name', 'trade_name', 'city', 'activity', 'status', 'tags', 'completeness_score']);

        $statusEnum = $status !== '' ? $this->resolveStatus($status) : null;
        $isCriticalFilter = in_array($status, ['critique', 'critical'], true);

        $items = $candidates->filter(function (Subcontractor $sub) use ($search, $city, $activity, $statusEnum, $isCriticalFilter, $tag): bool {
            if ($city !== '' && ! str_contains(TextNormalizer::normalize((string) $sub->city), $city)) {
                return false;
            }

            if ($activity !== '' && ! str_contains(TextNormalizer::normalize((string) $sub->activity), $activity)) {
                return false;
            }

            if ($isCriticalFilter) {
                if ($sub->completeness_score >= 50 && $sub->status !== SubcontractorStatus::ExpiredDocuments) {
                    return false;
                }
            } elseif ($statusEnum !== null && $sub->status !== $statusEnum) {
                return false;
            }

            if ($tag !== '' && ! in_array($tag, $sub->tags ?? [], true)) {
                return false;
            }

            if ($search !== '') {
                $haystack = TextNormalizer::normalize(implode(' ', array_filter([
                    $sub->legal_name,
                    $sub->trade_name,
                    $sub->city,
                    $sub->activity,
                ])));

                return str_contains($haystack, $search);
            }

            return true;
        })->take(self::MAX_SEARCH_RESULTS)->values();

        $suggestions = [];
        if ($items->isEmpty() && $search !== '') {
            $suggestions = $this->closestSubcontractors($candidates, $search);
        }

        return [
            'results' => $items->map(fn (Subcontractor $sub): array => [
                'id' => $sub->id,
                'legal_name' => $sub->legal_name,
                'trade_name' => $sub->trade_name,
                'city' => $sub->city,
                'activity' => $sub->activity,
                'status' => $sub->status->value,
                'status_label' => $sub->status->label(),
                'completeness_score' => $sub->completeness_score,
            ])->all(),
            'suggestions' => $suggestions,
        ];
    }

    /**
     * Identifie le sous-traitant dont le legal_name ou trade_name normalisé est contenu dans la question.
     *
     * @return array{
     *     match: ?array{id: int, legal_name: string, trade_name: ?string},
     *     suggestions: list<array{id: int, name: string, city: ?string}>
     * }
     */
    public function matchSubcontractorInText(string $normalizedQuestion): array
    {
        Gate::authorize('viewAny', Subcontractor::class);

        $candidates = Subcontractor::query()
            ->whereNull('archived_at')
            ->get(['id', 'legal_name', 'trade_name', 'city']);

        $bestMatch = null;
        $bestLength = 0;

        foreach ($candidates as $sub) {
            foreach (array_filter([$sub->legal_name, $sub->trade_name]) as $name) {
                $normName = TextNormalizer::normalize((string) $name);
                if ($normName === '' || mb_strlen($normName) < 3) {
                    continue;
                }

                if (preg_match('/\b'.preg_quote($normName, '/').'\b/', $normalizedQuestion) === 1 || str_contains($normalizedQuestion, $normName)) {
                    $len = mb_strlen($normName);
                    if ($len > $bestLength) {
                        $bestLength = $len;
                        $bestMatch = [
                            'id' => $sub->id,
                            'legal_name' => $sub->legal_name,
                            'trade_name' => $sub->trade_name,
                        ];
                    }
                }
            }
        }

        if ($bestMatch !== null) {
            return ['match' => $bestMatch, 'suggestions' => []];
        }

        return [
            'match' => null,
            'suggestions' => $this->closestSubcontractors($candidates, $normalizedQuestion),
        ];
    }

    /**
     * @return list<string>
     */
    public function distinctActivities(): array
    {
        Gate::authorize('viewAny', Subcontractor::class);

        return Subcontractor::query()
            ->whereNull('archived_at')
            ->whereNotNull('activity')
            ->distinct()
            ->pluck('activity')
            ->filter(fn ($a) => is_string($a) && trim($a) !== '')
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSubcontractor(int $id): ?array
    {
        $subcontractor = Subcontractor::query()
            ->with([
                'documents' => fn ($q) => $q->whereNull('archived_at')->with('documentType'),
            ])
            ->find($id);

        if (! $subcontractor) {
            return null;
        }

        Gate::authorize('view', $subcontractor);

        return [
            'id' => $subcontractor->id,
            'legal_name' => $subcontractor->legal_name,
            'trade_name' => $subcontractor->trade_name,
            'city' => $subcontractor->city,
            'activity' => $subcontractor->activity,
            'status' => $subcontractor->status->value,
            'status_label' => $subcontractor->status->label(),
            'completeness_score' => $subcontractor->completeness_score,
            'documents' => $subcontractor->documents
                ->filter(fn (Document $doc) => $doc->documentType !== null && $doc->documentType->archived_at === null)
                ->map(fn (Document $doc): array => [
                    'id' => $doc->id,
                    'type_name' => $doc->documentType->name,
                    'is_mandatory' => (bool) $doc->documentType->is_mandatory,
                    'has_expiration_date' => (bool) $doc->documentType->has_expiration_date,
                    'default_validity_months' => $doc->documentType->default_validity_months,
                    'status' => $doc->status->value,
                    'status_label' => $doc->status->label(),
                    'issue_date' => $doc->issue_date?->toDateString(),
                    'expiration_date' => $doc->expiration_date?->toDateString(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDocument(int $id): ?array
    {
        $document = Document::query()
            ->with(['subcontractor', 'documentType', 'currentVersion', 'comments'])
            ->find($id);

        if (! $document) {
            return null;
        }

        Gate::authorize('view', $document);

        $latestExternalComment = $document->comments
            ->first(fn ($c) => $c->author_type === 'subcontractor');

        return [
            'id' => $document->id,
            'subcontractor_id' => $document->subcontractor_id,
            'subcontractor_name' => $document->subcontractor?->legal_name,
            'category_name' => $document->documentType?->name,
            'is_mandatory' => (bool) ($document->documentType?->is_mandatory ?? false),
            'has_expiration_date' => (bool) ($document->documentType?->has_expiration_date ?? true),
            'default_validity_months' => $document->documentType?->default_validity_months,
            'issue_date' => $document->issue_date?->toDateString(),
            'expiration_date' => $document->expiration_date?->toDateString(),
            'status' => $document->status->value,
            'status_label' => $document->status->label(),
            'version_number' => $document->currentVersion?->version_number,
            'depositor_comment' => $latestExternalComment?->body,
        ];
    }

    public function getPageUrl(string $type, mixed $id = null): ?string
    {
        return match ($type) {
            'subcontractor' => is_numeric($id)
                ? route('subcontractors.show', ['id' => (int) $id], false)
                : null,
            'document' => is_numeric($id)
                ? route('documents.review', ['id' => (int) $id], false)
                : null,
            'subcontractor_list' => $this->buildSubcontractorListUrl($id),
            default => null,
        };
    }

    /**
     * @param  Collection<int, Subcontractor>  $candidates
     * @return list<array{id: int, name: string, city: ?string}>
     */
    private function closestSubcontractors($candidates, string $normalizedTerm): array
    {
        $tokens = array_values(array_filter(explode(' ', $normalizedTerm), fn ($t) => mb_strlen($t) >= 3));

        return $candidates
            ->map(function (Subcontractor $sub) use ($normalizedTerm, $tokens): array {
                $legal = TextNormalizer::normalize($sub->legal_name);
                similar_text($normalizedTerm, $legal, $bestPercent);

                foreach ($tokens as $token) {
                    foreach (explode(' ', $legal) as $word) {
                        if (mb_strlen($word) < 3) {
                            continue;
                        }
                        similar_text($token, $word, $wordPct);
                        if ($wordPct > $bestPercent) {
                            $bestPercent = $wordPct;
                        }
                        if (levenshtein($token, $word) <= 2 && mb_strlen($token) >= 5) {
                            $bestPercent = max($bestPercent, 75.0);
                        }
                    }
                }

                return [
                    'id' => $sub->id,
                    'name' => $sub->legal_name,
                    'city' => $sub->city,
                    'score' => $bestPercent,
                ];
            })
            ->filter(fn (array $row) => $row['score'] >= 55.0)
            ->sortByDesc('score')
            ->take(3)
            ->map(fn (array $row) => [
                'id' => $row['id'],
                'name' => $row['name'],
                'city' => $row['city'],
            ])
            ->values()
            ->all();
    }

    private function buildSubcontractorListUrl(mixed $queryOrFilter): string
    {
        $base = route('subcontractors.index', [], false);

        if (is_string($queryOrFilter) && str_contains($queryOrFilter, '=')) {
            parse_str($queryOrFilter, $params);
            $allowed = array_intersect_key($params, array_flip(['search', 'city', 'activity', 'status', 'tag']));

            return $allowed !== [] ? $base.'?'.http_build_query($allowed) : $base;
        }

        if (is_array($queryOrFilter)) {
            $allowed = array_intersect_key($queryOrFilter, array_flip(['search', 'city', 'activity', 'status', 'tag']));

            return $allowed !== [] ? $base.'?'.http_build_query($allowed) : $base;
        }

        return $base;
    }

    private function resolveStatus(string $input): ?SubcontractorStatus
    {
        return match ($input) {
            'complete', 'complet', 'dossier complet' => SubcontractorStatus::Complete,
            'incomplete', 'incomplet', 'dossier incomplet' => SubcontractorStatus::Incomplete,
            'waiting_documents', 'en attente', 'attente' => SubcontractorStatus::WaitingDocuments,
            'expired_documents', 'expire', 'expires', 'documents expires' => SubcontractorStatus::ExpiredDocuments,
            'draft', 'brouillon' => SubcontractorStatus::Draft,
            'suspended', 'suspendu' => SubcontractorStatus::Suspended,
            default => SubcontractorStatus::tryFrom($input),
        };
    }
}
