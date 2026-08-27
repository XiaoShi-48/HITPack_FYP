<?php

namespace App\Services\Chat;

class LanguageService
{
    // reference vocab to guess messages' language
    protected array $keywords = [
        'ms' => [
            'saya', 'nak', 'berapa', 'bungkusan', 'makanan', 'untuk',
            'air', 'sup', 'berkuah', 'panas', 'kering', 'orang',
            'kotak', 'murah', 'sesuai', 'cadang',
            // Question/function words — plain Malay questions with no domain term scored 0-0 and defaulted to English.
            'apa', 'itu', 'ini', 'kenapa', 'bagaimana', 'boleh',
            'yang', 'tak', 'tidak', 'ialah', 'adakah', 'mana', 'dengan',
            // Pronouns/possessives/verbs — "saya ada kedai kopi" had no domain word and tied 0-0 against English.
            'ada', 'kami', 'kita', 'mereka', 'dia', 'anda', 'awak',
            'punya', 'jual', 'buka', 'jalankan',
            'sebuah', 'satu', 'juga', 'lagi', 'sudah', 'akan', 'sedang',
            // Connector words missing — a fully-Malay sentence scored 0-0 without them.
            'atau', 'sahaja', 'rumah', 'industri', 'komersial', 'kompos',
        ],
        'en' => [
            'how', 'many', 'packaging', 'food', 'hot', 'dry',
            'soup', 'price', 'recommend', 'cheap', 'suitable',
            // Function/structure words — "show me 25oz cups" scored 0-0 against Malay without them.
            'show', 'me', 'the', 'is', 'are', 'you', 'do', 'does',
            'have', 'has', 'want', 'need', 'please', 'can', 'could',
            'would', 'will', 'this', 'that', 'with', 'and', 'for',
            'of', 'what', 'where', 'when', 'why', 'which', 'give',
            'get', 'buy', 'order', 'add', 'cart', 'available', 'cup',
            'cups', 'container', 'containers', 'bag', 'bags', 'tray',
            'trays',
            // Pronouns/articles/basic verbs — "I run a cafe" scored 0-0 against Malay despite reading as English.
            'i', 'we', 'they', 'he', 'she', 'it', 'my', 'our', 'your',
            'their', 'a', 'an', 'am', 'was', 'were', 'run', 'own',
            'sell', 'operate', 'manage', 'from', 'in', 'on', 'at', 'to',
        ]
    ];

    // Detects the message's language, using $fallback (previous turn's language) when this message alone has no signal.
    public function detect(string $text, ?string $fallback = null): string
    {
        $text = strtolower($text);

        if ($this->containsChinese($text)) {
            return 'zh';
        }

        $msScore = $this->scoreLanguage($text, 'ms');
        $enScore = $this->scoreLanguage($text, 'en');

        // Tied score (including 0-0) falls back to the previous turn's language, or English.
        if ($msScore === $enScore) {
            return $fallback ?? 'en';
        }

        return $msScore > $enScore ? 'ms' : 'en';
    }

    // checks score of a text to compare score between languages
    protected function scoreLanguage(string $text, string $lang): int
    {
        $score = 0;

        foreach ($this->keywords[$lang] as $word) {
            // Long Malay roots (>4 letters) use substring matching
            $matches = ($lang === 'ms' && mb_strlen($word) > 4)
                ? str_contains($text, $word)
                // Short words <=4 letters use \b boundaries instead, to avoid false matches
                // stricter, detect only the word stand alone, not part of another word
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