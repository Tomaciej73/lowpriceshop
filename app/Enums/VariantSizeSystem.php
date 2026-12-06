<?php

namespace App\Enums;

enum VariantSizeSystem: string
{
    case European = 'EU';
    case American = 'US';
    case British = 'UK';

    public const string AUTOMATIC = 'auto';

    public static function options(): array
    {
        $options = [self::AUTOMATIC => __('Based on search country')];
        foreach (self::cases() as $system) {
            $options[$system->value] = $system->value;
        }

        return $options;
    }

    /** @return array{system: self, number: string}|null */
    public static function parse(string $value): ?array
    {
        $codes = implode('|', array_column(self::cases(), 'value'));
        $number = '\d+(?:[.,]\d+)?';
        if (preg_match("~^(?:($codes)\s*($number)|($number)\s*($codes))$~iD", trim($value), $matches, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        return [
            'system' => self::from(strtoupper($matches[1] ?? $matches[4])),
            'number' => str_replace(',', '.', $matches[2] ?? $matches[3]),
        ];
    }

    /** @return list<string> */
    public static function labelParts(string $label): array
    {
        return preg_split('~\s*(?:\||/(?=\D)|(?<!\d)/|(?<!\d),|,(?!\d))\s*~u', $label) ?: [];
    }

    /** Labels the store gives for this variant in different size systems. */
    public static function labels(string $value): array
    {
        $labels = [];
        foreach (self::labelParts($value) as $part) {
            $size = self::parse($part);
            if ($size === null) {
                continue;
            }
            $code = $size['system']->value;
            if (isset($labels[$code])) {
                return [];
            }
            $labels[$code] = $part;
        }

        return count($labels) > 1 ? $labels : [];
    }

    public function preferIn(string $label): string
    {
        $preferred = self::labels($label)[$this->value] ?? null;
        if ($preferred === null) {
            return $label;
        }

        $parts = self::labelParts($label);
        if ($parts[0] === $preferred) {
            return $label;
        }

        return implode(' / ', [$preferred, ...array_filter($parts, fn (string $part): bool => $part !== $preferred)]);
    }
}
