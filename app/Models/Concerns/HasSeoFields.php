<?php

declare(strict_types=1);

namespace App\Models\Concerns;

/**
 * Columns added by the SEO fields migration (docs/ARCHITECTURE.md §12):
 * seo_title, seo_description, canonical_url, noindex, og_title,
 * og_description, og_image. Helpers resolve them with the given fallbacks
 * so views stay one-liners.
 */
trait HasSeoFields
{
    /** Generated meta descriptions stop at the last whole word within this length; stored ones are emitted as written. */
    public const SEO_DESCRIPTION_LENGTH = 160;

    /**
     * Page <title> text: the stored seo_title, or the fallback (usually the name).
     * Never truncated: an ellipsis in a title is worse than letting the search engine cut it.
     */
    public function resolvedSeoTitle(string $fallback): string
    {
        $stored = self::plainText((string) ($this->seo_title ?? ''));

        return $stored !== '' ? $stored : self::plainText($fallback);
    }

    /** A generated description shorter than this says too little on its own: $thinSuffix is appended. */
    public const SEO_DESCRIPTION_MIN_LENGTH = 70;

    /**
     * Meta description: the stored seo_description as written; otherwise $text
     * (usually the model description) as plain text cut at a word boundary,
     * without an ellipsis; otherwise $fallback.
     *
     * When the generated text is thin (shorter than SEO_DESCRIPTION_MIN_LENGTH,
     * or the same as $name, i.e. the page title) and a $thinSuffix is given,
     * the suffix is appended as its own sentence.
     */
    public function resolvedSeoDescription(?string $text, string $fallback = '', string $thinSuffix = '', string $name = ''): string
    {
        $stored = self::plainText((string) ($this->seo_description ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        $generated = self::plainText((string) $text);
        if ($generated === '') {
            return self::plainText($fallback);
        }

        $suffix = self::plainText($thinSuffix);
        $isName = $name !== '' && self::comparable($generated) === self::comparable(self::plainText($name));
        if ($suffix !== '' && ($isName || mb_strlen($generated) < self::SEO_DESCRIPTION_MIN_LENGTH)) {
            $generated = rtrim($generated, ' ').(preg_match('/[.!?…]$/u', $generated) ? ' ' : '. ').$suffix;
        }

        return self::cutAtWord($generated, self::SEO_DESCRIPTION_LENGTH);
    }

    private static function comparable(string $text): string
    {
        return mb_strtolower(trim($text, " \t.!?…"));
    }

    private static function plainText(string $html): string
    {
        // Tags become spaces so "<li>a</li><li>b</li>" does not read "ab".
        $text = html_entity_decode(strip_tags(preg_replace('/<[^>]*>/', ' $0 ', $html) ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private static function cutAtWord(string $text, int $length): string
    {
        if (mb_strlen($text) <= $length) {
            return $text;
        }
        $cut = mb_substr($text, 0, $length + 1);
        $space = mb_strrpos($cut, ' ');
        $cut = $space !== false && $space > 0 ? mb_substr($cut, 0, $space) : mb_substr($text, 0, $length);

        return preg_replace('/[\s,;:\-–—]+$/u', '', $cut) ?? $cut;
    }

    public function resolvedCanonicalUrl(string $default): string
    {
        $stored = trim((string) ($this->canonical_url ?? ''));

        return $stored !== '' ? $stored : $default;
    }

    public function isNoindex(): bool
    {
        return (bool) ($this->noindex ?? false);
    }

    public function resolvedOgTitle(string $default): string
    {
        $stored = trim((string) ($this->og_title ?? ''));

        return $stored !== '' ? $stored : $default;
    }

    public function resolvedOgDescription(string $default): string
    {
        $stored = trim((string) ($this->og_description ?? ''));

        return $stored !== '' ? $stored : $default;
    }

    public function resolvedOgImage(?string $default): ?string
    {
        $stored = trim((string) ($this->og_image ?? ''));

        return $stored !== '' ? $stored : $default;
    }
}
