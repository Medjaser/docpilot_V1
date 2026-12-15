<?php

namespace App\Domain\Assistant;

use App\Enums\RejectionReason;

/**
 * Parse les jetons [[action:...]] renvoyés par l'Assistant et filtre selon le rôle utilisateur.
 */
final class AssistantActionParser
{
    private const PATTERN = '/\[\[action:([^\]\n]+)\]\]/';

    /**
     * @return array{
     *     text: string,
     *     actions: list<array{type: string, target_type: string, target_id: string, reason: ?string, label: string}>
     * }
     */
    public function parse(string $rawContent, bool $canMutate): array
    {
        $actions = [];

        $cleanText = (string) preg_replace_callback(self::PATTERN, function (array $matches) use (&$actions, $canMutate): string {
            $parsed = $this->parseToken($matches[1]);
            if ($parsed === null) {
                return '';
            }

            // Règle absolue n°4 : un lecteur ne reçoit aucune action de modification ou d'envoi
            if (! $canMutate && in_array($parsed['type'], ['reminder', 'reject'], true)) {
                return '';
            }

            $actions[] = $parsed;

            return '';
        }, $rawContent);

        $cleanText = trim((string) preg_replace("/\n{3,}/", "\n\n", $cleanText));

        return [
            'text' => $cleanText,
            'actions' => $actions,
        ];
    }

    /**
     * @return array{type: string, target_type: string, target_id: string, reason: ?string, label: string}|null
     */
    private function parseToken(string $payload): ?array
    {
        $parts = array_map('trim', explode('|', $payload));
        if (count($parts) < 3) {
            return null;
        }

        $type = $parts[0];
        if (! in_array($type, ['open', 'reminder', 'reject'], true)) {
            return null;
        }

        if (! str_contains($parts[1], ':')) {
            return null;
        }

        [$targetType, $targetId] = explode(':', $parts[1], 2);
        if (! in_array($targetType, ['subcontractor', 'document', 'subcontractor_list'], true)) {
            return null;
        }

        if ($targetType !== 'subcontractor_list' && ! ctype_digit($targetId)) {
            return null;
        }

        $reason = null;
        if (count($parts) >= 4 && str_starts_with($parts[2], 'reason:')) {
            $rawReason = substr($parts[2], 7);
            $reason = RejectionReason::tryFrom($rawReason)?->value ?? RejectionReason::Other->value;
            $label = $parts[3];
        } else {
            $label = $parts[2];
        }

        if ($label === '') {
            return null;
        }

        return [
            'type' => $type,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'reason' => $reason,
            'label' => $label,
        ];
    }
}
