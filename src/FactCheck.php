<?php

declare(strict_types=1);

namespace IndianOpinion\WcProductCopy;

use IndianOpinion\WcProductCopy\Facts\FactList;

/**
 * Case 42: flags guide the editor; they never block a draft.
 */
final class FactCheck
{
    private const PRICE_WORDS = ['price', 'prices', 'priced', 'discount', 'discounts', 'discounted', 'sale', 'in stock', 'free delivery'];

    /**
     * Short forms that may sit right before an amount: "Rs500", "USD20",
     * "रु500". Matched case-insensitively and only at the start of a word.
     */
    private const CURRENCY_PREFIXES = [
        'RS', 'RE', 'TK', 'RP', 'INR', 'USD', 'EUR', 'GBP', 'AUD', 'CAD', 'NZD', 'SGD', 'AED', 'SAR', 'JPY', 'CNY', 'CHF', 'ZAR',
        'HKD', 'MYR', 'LKR', 'NPR', 'BDT', 'PKR', "\u{0930}\u{0941}", "\u{0930}\u{0942}",
    ];

    /**
     * Scripts written without spaces between words. A digit next to one of
     * their characters is a number, never part of a name.
     */
    private const NO_SPACE = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Bopomofo}'
        . '\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Tibetan}';

    /**
     * A fiscal or calendar period whose digits are a number: "FY" or "CY"
     * with two or four digits, "Q" with 1 to 4, "H" with 1 or 2, and a
     * quarter or half glued to a year ("Q3FY25"). Case-sensitive, whole
     * word only: "fy24", "XFY24", "Q7", "H5N1", "H1B", "H2O" and "Q3.5"
     * stay names. Each lookbehind branch has a fixed length.
     */
    private const PERIOD_END = '(?![\p{L}\p{M}\p{Nd}]|[.,]\p{Nd})';

    private const PERIOD = '(?<period>'
        . '(?:(?<=(?<![\p{L}\p{M}\p{Nd}])(?:FY|CY))|(?<=(?<![\p{L}\p{M}\p{Nd}])(?:Q[1-4]|H[12])(?:FY|CY)))'
        . '(?:[0-9]{4}|[0-9]{2})' . self::PERIOD_END
        . '|(?:(?<=(?<![\p{L}\p{M}\p{Nd}])Q)[1-4]|(?<=(?<![\p{L}\p{M}\p{Nd}])H)[12])'
        . '(?:(?=(?:FY|CY)(?:[0-9]{4}|[0-9]{2})' . self::PERIOD_END . ')|' . self::PERIOD_END . ')'
        . ')';

    private static ?string $numberPattern = null;

    /**
     * @param list<string> $removed Contact details the cleaner removed.
     *
     * @return list<array{code: string, field: string, detail: list<string>}>
     */
    public function field(string $field, string $html, FactList $facts, Settings $settings, array $removed, string $currency): array
    {
        $flags = [];
        $plain = Text::plain($html);

        $known = self::numbers($facts->title);
        foreach ($facts->facts as $fact) {
            $known = array_merge($known, self::numbers($fact->value), self::numbers($fact->label));
        }
        $known = array_flip(array_merge($known, array_map(static fn (string $n): string => str_replace(',', '', $n), $known)));
        $unverified = [];
        foreach (self::numbers($plain) as $number) {
            if (!isset($known[$number]) && !isset($known[str_replace(',', '', $number)]) && !in_array($number, $unverified, true)) {
                $unverified[] = $number;
            }
        }
        if ($unverified !== []) {
            $flags[] = ['code' => 'unverified_number', 'field' => $field, 'detail' => $unverified];
        }

        $hits = [];
        /** @var mixed $phrases */
        $phrases = apply_filters('product_copy_blocked_phrases', $settings->blockedPhrases());
        foreach (is_array($phrases) ? $phrases : [] as $phrase) {
            if (is_string($phrase) && self::matchesPhrase($plain, $phrase)) {
                $hits[] = $phrase;
            }
        }
        if ($hits !== []) {
            $flags[] = ['code' => 'blocked_phrase', 'field' => $field, 'detail' => $hits];
        }

        $prices = [];
        if (preg_match_all('/\p{Sc}/u', $plain, $m) > 0) {
            $prices = array_values(array_unique($m[0]));
        }
        if ($currency !== '' && self::matchesPhrase($plain, $currency, true)) {
            $prices[] = $currency;
        }
        foreach (self::PRICE_WORDS as $word) {
            if (self::matchesPhrase($plain, $word)) {
                $prices[] = $word;
            }
        }
        if ($prices !== []) {
            $flags[] = ['code' => 'price_mention', 'field' => $field, 'detail' => array_values(array_unique($prices))];
        }

        if ($removed !== []) {
            $flags[] = ['code' => 'contact_removed', 'field' => $field, 'detail' => $removed];
        }

        $limits = $settings->lengths($field);
        $length = Text::length($html, $settings->countsCharacters());
        if ($length > $limits['max']) {
            $flags[] = ['code' => 'too_long', 'field' => $field, 'detail' => [$length . ' ' . $limits['unit'] . ', maximum ' . $limits['max']]];
        } elseif ($length < $limits['min']) {
            $flags[] = ['code' => 'thin', 'field' => $field, 'detail' => [$length . ' ' . $limits['unit'] . ', minimum ' . $limits['min']]];
        }

        return $flags;
    }

    /**
     * @param list<string> $usedFacts
     *
     * @return list<array{code: string, field: string, detail: list<string>}>
     */
    public function references(array $usedFacts, FactList $facts): array
    {
        $bad = array_values(array_diff($usedFacts, $facts->ids()));

        return $bad === [] ? [] : [['code' => 'bad_fact_ref', 'field' => '', 'detail' => $bad]];
    }

    /**
     * Numbers: digits with an optional decimal point or comma.
     *
     * Digits glued to the end of a word ("iPhone16", "PS5", "M8", "PM2.5")
     * are part of a name and are skipped, decimal or comma part included,
     * so no tail of the name comes back as a number. A comma followed by
     * digits and a letter ends the name ("iPhone16,256GB" gives 256), and
     * so does any space. Only scripts that put spaces between words glue
     * digits to a name: next to Chinese, Japanese, Korean, Thai and similar
     * characters a digit run is a number ("容量256GB" gives 256).
     *
     * Still numbers: an amount after a currency short form that starts a
     * word ("Rs500", "USD20", "रु500"), an "x" between two numbers ("10x20"),
     * a fiscal or calendar period ("FY24", "FY2025", "CY25", "Q3", "H1",
     * "Q3FY25"; see PERIOD) and digits followed by letters ("10km", "5G").
     *
     * @return list<string>
     */
    public static function numbers(string $text): array
    {
        if (preg_match_all(self::numberPattern(), Text::decode($text), $m, PREG_SET_ORDER) === 0) {
            return [];
        }
        $out = [];
        foreach ($m as $match) {
            if (($match['period'] ?? '') !== '') {
                $out[] = $match['period'];
                continue;
            }
            if (isset($match['glued'])) {
                continue;
            }
            $out[] = $match['number'];
        }

        return array_values(array_unique($out));
    }

    /**
     * Three alternatives, all starting at a digit so the scan stays linear:
     * a number (nothing glued on its left, a character of a no-space script,
     * a currency short form that starts a word, or "<digit>x"), a period
     * (see PERIOD), or a glued run after a letter of a spaced script. Each lookbehind branch has a
     * fixed length, as PCRE2 before 10.43 requires.
     */
    private static function numberPattern(): string
    {
        if (self::$numberPattern !== null) {
            return self::$numberPattern;
        }
        $byLength = [];
        foreach (self::CURRENCY_PREFIXES as $code) {
            $byLength[mb_strlen($code, 'UTF-8')][] = preg_quote(mb_strtolower($code, 'UTF-8'), '/');
        }
        $currency = '';
        foreach ($byLength as $codes) {
            $currency .= '|(?<=(?<![\p{L}\p{M}])(?i:' . implode('|', $codes) . '))';
        }
        self::$numberPattern = '/(?:(?<!\d)(?:(?<![\p{L}\p{M}])|(?<=[' . self::NO_SPACE . ']))' . $currency . '|(?<=\d[xX]))'
            . '(?<number>\d+(?:[.,]\d+)*)'
            . '|' . self::PERIOD
            . '|(?<=[\p{L}\p{M}])(?<![' . self::NO_SPACE . '])'
            . '(?<glued>\d+(?:\.\d+|,\d+(?![\p{L}\p{M}\d]))*)/u';

        return self::$numberPattern;
    }

    public static function matchesPhrase(string $text, string $phrase, bool $caseSensitive = false): bool
    {
        $phrase = trim($phrase);
        if ($phrase === '') {
            return false;
        }
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u' . ($caseSensitive ? '' : 'i');

        return preg_match($pattern, $text) === 1;
    }
}
