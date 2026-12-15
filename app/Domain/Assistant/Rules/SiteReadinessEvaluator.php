<?php

namespace App\Domain\Assistant\Rules;

use App\Enums\DocumentStatus;
use Carbon\CarbonImmutable;

final class SiteReadinessEvaluator
{
    /**
     * @param  list<array{
     *     type_name: string,
     *     is_mandatory: bool,
     *     status: string,
     *     status_label: string,
     *     expiration_date: ?string
     * }>  $documents
     * @return array{
     *     verdict: 'yes'|'yes_with_reserve'|'no',
     *     blocking: list<string>,
     *     watch: list<string>
     * }
     */
    public function evaluate(array $documents, CarbonImmutable $targetDate, int $expiringSoonDays = 30): array
    {
        $targetDate = $targetDate->startOfDay();
        $blocking = [];
        $watch = [];

        foreach ($documents as $doc) {
            if (empty($doc['is_mandatory'])) {
                continue;
            }

            $status = (string) $doc['status'];
            $isCompliantStatus = in_array($status, [DocumentStatus::Valid->value, DocumentStatus::ExpiringSoon->value], true);
            $expDate = ! empty($doc['expiration_date']) ? CarbonImmutable::parse($doc['expiration_date'])->startOfDay() : null;

            if (! $isCompliantStatus) {
                $detail = $expDate ? "{$doc['status_label']} ({$expDate->format('d/m/Y')})" : mb_strtolower((string) $doc['status_label']);
                $blocking[] = "{$doc['type_name']} : {$detail}";

                continue;
            }

            if ($expDate !== null && $expDate->lt($targetDate)) {
                $blocking[] = "{$doc['type_name']} : expiré le {$expDate->format('d/m/Y')}";

                continue;
            }

            if ($expDate !== null && $expDate->lte($targetDate->addDays($expiringSoonDays))) {
                $watch[] = "{$doc['type_name']} : expire le {$expDate->format('d/m/Y')}";
            }
        }

        $verdict = match (true) {
            $blocking !== [] => 'no',
            $watch !== [] => 'yes_with_reserve',
            default => 'yes',
        };

        return [
            'verdict' => $verdict,
            'blocking' => $blocking,
            'watch' => $watch,
        ];
    }
}
