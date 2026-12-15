<?php

namespace App\Domain\Assistant\Rules;

use Carbon\CarbonImmutable;

final class FrenchDateParser
{
    private const TIMEZONE = 'Europe/Paris';

    private const WEEKDAYS = [
        'lundi' => 1,
        'mardi' => 2,
        'mercredi' => 3,
        'jeudi' => 4,
        'vendredi' => 5,
        'samedi' => 6,
        'dimanche' => 7,
    ];

    /**
     * @return array{date: CarbonImmutable, is_past: bool}
     */
    public function parse(string $rawMessage, ?CarbonImmutable $today = null): array
    {
        $reference = ($today ?? CarbonImmutable::today(self::TIMEZONE))->setTimezone(self::TIMEZONE)->startOfDay();
        $normalized = TextNormalizer::normalize($rawMessage);

        $target = $this->resolveDate($rawMessage, $normalized, $reference);

        return [
            'date' => $target,
            'is_past' => $target->lt($reference),
        ];
    }

    private function resolveDate(string $rawMessage, string $normalized, CarbonImmutable $reference): CarbonImmutable
    {
        if (preg_match('/\b(\d{2})\/(\d{2})\/(\d{4})\b/', $rawMessage, $m)) {
            return CarbonImmutable::createFromDate((int) $m[3], (int) $m[2], (int) $m[1], self::TIMEZONE)->startOfDay();
        }

        if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})\b/', $rawMessage, $m)) {
            return CarbonImmutable::createFromDate((int) $m[1], (int) $m[2], (int) $m[3], self::TIMEZONE)->startOfDay();
        }

        if (preg_match('/\bdans\s+(\d+)\s+semaines?\b/', $normalized, $m)) {
            return $reference->addWeeks((int) $m[1]);
        }

        if (preg_match('/\bdans\s+(\d+)\s+jours?\b/', $normalized, $m)) {
            return $reference->addDays((int) $m[1]);
        }

        if (str_contains($normalized, 'demain')) {
            return $reference->addDay();
        }

        if (str_contains($normalized, 'aujourd hui') || str_contains($normalized, 'aujourdhui')) {
            return $reference;
        }

        foreach (self::WEEKDAYS as $dayName => $isoDay) {
            if (preg_match('/\b'.$dayName.'(\s+prochain)?\b/', $normalized, $m)) {
                $currentIso = $reference->dayOfWeekIso;
                $daysToAdd = ($isoDay - $currentIso + 7) % 7;
                if ($daysToAdd === 0) {
                    $daysToAdd = 7;
                }

                return $reference->addDays($daysToAdd);
            }
        }

        return $reference;
    }
}
