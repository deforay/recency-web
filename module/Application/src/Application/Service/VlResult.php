<?php

declare(strict_types=1);

namespace Application\Service;

/** What a viral load result means for a sample with the assay outcome "Assay Recent". */
final class VlResult
{
    private const FAILED = ['fail', 'failed'];
    private const NOT_DETECTED = ['target not detected', 'below detection line', 'tnd', 'bdl'];

    /**
     * Above 1000 copies is a recent infection. Returns null if the text does not
     * say on which side of 1000 the result is, such as "< 5000" or "pending".
     */
    public static function finalOutcome(?string $result): ?string
    {
        // Some results are stored as "&lt; 20"
        $text = strtolower(trim(html_entity_decode((string) $result, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (in_array($text, self::FAILED, true)) {
            return 'Inconclusive';
        }
        if (in_array($text, self::NOT_DETECTED, true)) {
            return 'Long Term';
        }
        if (!preg_match('/^([<>]?)\s*(\d+(?:\.\d+)?(?:e\+?\d{1,2})?)$/D', $text, $parts)) {
            return null;
        }
        $copies = (float) $parts[2];
        return match ($parts[1]) {
            '<' => $copies <= 1000 ? 'Long Term' : null,
            '>' => $copies >= 1000 ? 'RITA Recent' : null,
            default => $copies > 1000 ? 'RITA Recent' : 'Long Term',
        };
    }
}
