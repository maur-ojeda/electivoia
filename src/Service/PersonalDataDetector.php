<?php

namespace App\Service;

/**
 * Best-effort guard that stops obvious personal data before it is sent to the
 * AI provider. It cannot recognise every name or address: it complements the
 * user's consent, it does not replace it.
 */
class PersonalDataDetector
{
    private const PATTERNS = [
        '/\b\d{1,2}\.?\d{3}\.?\d{3}\s?-\s?[\dk]\b/iu', // RUT
        '/[\w.+-]+@[\w-]+\.[\w.-]+/u', // email
        '/(?<!\d)(?:\+?56[\s-]?)?9[\s-]?\d{4}[\s-]?\d{4}(?!\d)/u', // Chilean mobile
        '/\b(me llamo|mi nombre es|mi rut|mi run|mi direcci[oó]n|mi tel[eé]fono|mi celular|mi correo|vivo en)\b/iu',
    ];

    private const NAME_PARTICLES = ['de', 'del', 'la', 'las', 'los', 'san', 'santa', 'y'];

    public function detect(string $message, ?string $fullName = null): bool
    {
        foreach (self::PATTERNS as $pattern) {
            if (1 === preg_match($pattern, $message)) {
                return true;
            }
        }

        return [] !== array_intersect($this->words($fullName ?? ''), $this->words($message));
    }

    /** @return string[] lowercase words without accents, name particles removed */
    private function words(string $text): array
    {
        $plain = strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $words = preg_split('/[^\p{L}]+/u', $plain, -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return array_diff($words, self::NAME_PARTICLES);
    }
}
