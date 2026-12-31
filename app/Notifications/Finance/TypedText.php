<?php

declare(strict_types=1);

namespace App\Notifications\Finance;

use Illuminate\Support\HtmlString;

/** Text typed by people, inside a Markdown email. */
trait TypedText
{
    /** @return list<HtmlString|string> one per line typed: MailMessage would run them together */
    private function typed(?string $text, ?string $heading = null): array
    {
        $lines = array_filter(array_map(trim(...), preg_split('/\R/u', (string) $text) ?: []), fn (string $l) => $l !== '');

        return $lines === [] ? [] : [...($heading ? [$heading] : []), ...array_map($this->text(...), array_values($lines))];
    }

    /**
     * Typed text, shown exactly as typed. The template is Markdown, so escaping
     * HTML alone would still let "[Pay here](https://...)" become a link. As
     * character references, punctuation has no meaning to Markdown or HTML, and
     * the plain-text part decodes them.
     */
    private function text(string $text): HtmlString
    {
        return new HtmlString((string) preg_replace_callback('/[^\pL\pM\pN\s]/u', fn (array $m) => '&#'.mb_ord($m[0]).';', $text));
    }
}
