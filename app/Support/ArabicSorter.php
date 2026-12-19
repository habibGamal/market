<?php

namespace App\Support;

use Illuminate\Support\Collection;

class ArabicSorter
{
    private static ?\Collator $collator = null;

    private static bool $collatorInitialized = false;

    /**
     * Normalize Arabic text so variant alef/taa/yaa forms and diacritics sort consistently.
     */
    public static function normalize(string $value): string
    {
        $normalized = mb_strtolower(trim($value), 'UTF-8');

        // Strip Arabic diacritics (tashkeel) and tatweel (kashida)
        $withoutMarks = preg_replace(
            '/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u',
            '',
            $normalized
        );
        if ($withoutMarks !== null) {
            $normalized = $withoutMarks;
        }

        // Map alef variants, taa marbuta, and alef maqsura to canonical forms
        $normalized = strtr($normalized, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);

        // Collapse repeated whitespace so sorting is unaffected by extra spaces
        $collapsed = preg_replace('/\s+/u', ' ', $normalized);

        return $collapsed ?? $normalized;
    }

    /**
     * Compare two strings using Arabic ICU collation with natural numeric sorting,
     * falling back to strnatcmp when ext-intl is unavailable.
     */
    public static function compare(string $a, string $b): int
    {
        $normalizedA = static::normalize($a);
        $normalizedB = static::normalize($b);

        $collator = static::getCollator();
        if ($collator !== null) {
            $result = $collator->compare($normalizedA, $normalizedB);
            if ($result !== false) {
                return $result;
            }
        }

        return strnatcmp($normalizedA, $normalizedB);
    }

    /**
     * Return a new re-indexed Collection sorted by the extracted Arabic key.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param  Collection<TKey, TValue>  $items
     * @param  callable(TValue): (string|null)  $keyExtractor
     * @param  (callable(TValue): mixed)|null  $tieBreaker
     * @return Collection<int, TValue>
     */
    public static function sortCollection(
        Collection $items,
        callable $keyExtractor,
        ?callable $tieBreaker = null
    ): Collection {
        return $items
            ->sort(function ($a, $b) use ($keyExtractor, $tieBreaker): int {
                $comparison = static::compare(
                    (string) ($keyExtractor($a) ?? ''),
                    (string) ($keyExtractor($b) ?? '')
                );

                if ($comparison !== 0 || $tieBreaker === null) {
                    return $comparison;
                }

                return $tieBreaker($a) <=> $tieBreaker($b);
            })
            ->values();
    }

    private static function getCollator(): ?\Collator
    {
        if (! static::$collatorInitialized) {
            static::$collatorInitialized = true;

            if (class_exists(\Collator::class)) {
                $collator = new \Collator('ar');
                $collator->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
                static::$collator = $collator;
            }
        }

        return static::$collator;
    }
}
