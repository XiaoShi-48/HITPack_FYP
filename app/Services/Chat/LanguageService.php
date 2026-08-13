<?php

namespace App\Services\Chat;

class LanguageService
{
    protected array $keywords = [
        'ms' => [
            'saya', 'nak', 'berapa', 'bungkusan', 'makanan', 'untuk',
            'air', 'sup', 'berkuah', 'panas', 'kering', 'orang',
            'kotak', 'murah', 'sesuai', 'cadang',
            // Common Malay question/function words — without these, plain everyday Malay questions with no domain-specific term (e.g. "apa itu PLA") score 0-0 and silently default to English.
            'apa', 'itu', 'ini', 'kenapa', 'bagaimana', 'boleh',
            'yang', 'tak', 'tidak', 'ialah', 'adakah', 'mana', 'dengan',
            // Common Malay pronouns/possessives/verbs — same reasoning as the English pronoun/article
            // additions below: a plain descriptive statement like "saya ada kedai kopi" has no
            // domain-specific word above and previously tied 0-0 against English.
            'ada', 'kami', 'kita', 'mereka', 'dia', 'anda', 'awak',
            'punya', 'jual', 'buka', 'jalankan',
            'sebuah', 'satu', 'juga', 'lagi', 'sudah', 'akan', 'sedang',
            // More common connector/question words missing from the list — found via "bolehkah bagasse
            // dikomposkan di rumah atau industri sahaja", which scored 0-0 despite being fully Malay.
            'atau', 'sahaja', 'rumah', 'industri', 'komersial', 'kompos',
        ],
        'en' => [
            'how', 'many', 'packaging', 'food', 'hot', 'dry',
            'soup', 'price', 'recommend', 'cheap', 'suitable',
            // Common English function/structure words — the list above is domain-specific vocabulary
            // only, so an entirely ordinary English sentence like "show me 25oz cups" scored 0-0 against
            // Malay and silently fell back to whatever language the previous turn happened to be in.
            'show', 'me', 'the', 'is', 'are', 'you', 'do', 'does',
            'have', 'has', 'want', 'need', 'please', 'can', 'could',
            'would', 'will', 'this', 'that', 'with', 'and', 'for',
            'of', 'what', 'where', 'when', 'why', 'which', 'give',
            'get', 'buy', 'order', 'add', 'cart', 'available', 'cup',
            'cups', 'container', 'containers', 'bag', 'bags', 'tray',
            'trays',
            // Common English pronouns/articles/basic verbs — still missing from the list above, so a
            // grammatically-ordinary but domain-word-free sentence like "I run a cafe" scored 0-0
            // against Malay and silently kept whatever language the previous turn happened to be in,
            // even though its grammar (pronoun + article + verb) unambiguously reads as English.
            'i', 'we', 'they', 'he', 'she', 'it', 'my', 'our', 'your',
            'their', 'a', 'an', 'am', 'was', 'were', 'run', 'own',
            'sell', 'operate', 'manage', 'from', 'in', 'on', 'at', 'to',
        ]
    ];

    // $fallback — the conversation's established language (e.g. from the previous turn). Used when
    // this message alone has no language signal (a bare "16oz" mid-Chinese-conversation, for example),
    // instead of silently defaulting to English and breaking the language chain.
    public function detect(string $text, ?string $fallback = null): string
    {
        $text = strtolower($text);

        // Chinese character detection
        if ($this->containsChinese($text)) {
            return 'zh';
        }

        $msScore = $this->scoreLanguage($text, 'ms');
        $enScore = $this->scoreLanguage($text, 'en');

        // No signal either way (including the 0-0 case) — carry forward the established
        // conversation language rather than defaulting to English.
        if ($msScore === $enScore) {
            return $fallback ?? 'en';
        }

        return $msScore > $enScore ? 'ms' : 'en';
    }

    protected function scoreLanguage(string $text, string $lang): int
    {
        $score = 0;

        foreach ($this->keywords[$lang] as $word) {
            // Malay is agglutinative — prefixes and suffixes attach directly onto the root with no
            // space ("boleh" -> "bolehkah", "kompos" -> "dikomposkan"), so a \b-bounded match only ever
            // catches the bare, uninflected root and silently misses every inflected form actually used
            // in real sentences. Plain substring matching catches the root wherever it appears instead.
            // English keeps strict \b boundaries below since its list includes very short words ("a",
            // "i", "to", "in") that would false-match inside unrelated words otherwise.
            //
            // Found this session: short Malay roots (<=4 letters, e.g. "apa") have the exact same
            // false-match risk as English's short words — "any capacity" scored as Malay purely because
            // "capacity" contains the substring "apa". Those short/common roots are rarely inflected in
            // practice anyway, so they use \b boundaries too; only the longer, more distinctive roots
            // that genuinely need affix support (boleh, kompos, ...) keep plain substring matching.
            $matches = ($lang === 'ms' && mb_strlen($word) > 4)
                ? str_contains($text, $word)
                : (bool) preg_match('/\b' . preg_quote($word, '/') . '\b/i', $text);

            if ($matches) {
                $score++;
            }
        }

        return $score;
    }

    protected function containsChinese(string $text): bool
    {
        return preg_match('/[\x{4e00}-\x{9fff}]/u', $text) === 1;
    }
}