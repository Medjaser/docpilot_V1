<?php

namespace App\Domain\Assistant\Rules;

use Carbon\CarbonImmutable;

final class DocumentDateChecker
{
    /**
     * @param  array{
     *     has_expiration_date?: bool,
     *     default_validity_months?: ?int,
     *     issue_date?: ?string,
     *     expiration_date?: ?string
     * }  $document
     * @return array{
     *     alerts: list<string>,
     *     warnings: list<string>,
     *     is_coherent: bool,
     *     suggested_reason: ?string
     * }
     */
    public function check(array $document, CarbonImmutable $today, int $expiringSoonDays = 30): array
    {
        $alerts = [];
        $warnings = [];
        $suggestedReason = null;

        $issueDate = ! empty($document['issue_date']) ? CarbonImmutable::parse($document['issue_date'])->startOfDay() : null;
        $expDate = ! empty($document['expiration_date']) ? CarbonImmutable::parse($document['expiration_date'])->startOfDay() : null;
        $today = $today->startOfDay();

        if ($issueDate && $issueDate->gt($today)) {
            $alerts[] = 'Date d\'émission dans le futur ('.$issueDate->format('d/m/Y').').';
            $suggestedReason ??= 'incorrect';
        }

        if ($expDate && $issueDate && $expDate->lt($issueDate)) {
            $alerts[] = 'Incohérence : date d\'expiration ('.$expDate->format('d/m/Y').') antérieure à l\'émission ('.$issueDate->format('d/m/Y').').';
            $suggestedReason ??= 'incorrect';
        }

        if ($expDate && $expDate->lt($today)) {
            $alerts[] = 'Document expiré le '.$expDate->format('d/m/Y').'.';
            $suggestedReason ??= 'expired';
        } elseif (! empty($document['has_expiration_date']) && $expDate === null) {
            $alerts[] = 'Date d\'expiration absente alors que cette catégorie en exige une.';
            $suggestedReason ??= 'missing_date';
        } elseif ($expDate && $expDate->lte($today->addDays($expiringSoonDays))) {
            $daysLeft = (int) $today->diffInDays($expDate, false);
            $warnings[] = 'Expire bientôt : le '.$expDate->format('d/m/Y')." (dans {$daysLeft} j).";
        }

        if ($issueDate && $expDate && ! empty($document['default_validity_months'])) {
            $defaultMonths = (int) $document['default_validity_months'];
            $actualMonths = max(0, (int) round($issueDate->diffInDays($expDate) / 30.4375));
            $diff = abs($actualMonths - $defaultMonths);

            if ($diff > 2 || ($defaultMonths > 0 && ($diff / $defaultMonths) > 0.30)) {
                $warnings[] = "Durée saisie : {$actualMonths} mois, durée habituelle : {$defaultMonths} mois.";
            }
        }

        return [
            'alerts' => $alerts,
            'warnings' => $warnings,
            'is_coherent' => $alerts === [] && $warnings === [],
            'suggested_reason' => $suggestedReason,
        ];
    }
}
