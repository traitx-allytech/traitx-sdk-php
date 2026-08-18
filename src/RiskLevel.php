<?php

declare(strict_types=1);

namespace TraitX;

/** Informational banding derived from the score. See SPEC.md §6.2. */
enum RiskLevel: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Critical = 'critical';

    /** Maps a score to a risk level. See SPEC.md §6.2. */
    public static function forScore(float $score): self
    {
        return match (true) {
            $score >= 80 => self::Critical,
            $score >= 60 => self::High,
            $score >= 30 => self::Medium,
            default => self::Low,
        };
    }
}
