<?php

namespace App\Support;

use Illuminate\Mail\Events\MessageSending;

/**
 * Every email goes out with a plain-text part: an HTML-only email scores worse with spam filters. The customer
 * emails have their own text views; this covers the rest (staff notices, Verity's alerts) by deriving one from
 * the HTML just before sending.
 */
class PlainTextPart
{
    public function handle(MessageSending $event): void
    {
        $message = $event->message;
        if ($message->getTextBody() !== null) {
            return;
        }
        $html = $message->getHtmlBody();
        if (is_string($html) && $html !== '') {
            $message->text(self::fromHtml($html), 'utf-8');
        }
    }

    public static function fromHtml(string $html): string
    {
        $html = preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        // Links keep their address; block ends and <br> become line breaks.
        $html = preg_replace('#<a\b[^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', '$2 ($1)', $html) ?? $html;
        $html = preg_replace('#<br\s*/?>\r?\n?|</(div|tr|li|table)>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</(p|h[1-6])>#i', "\n\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */', "\n", $text) ?? $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text)."\n";
    }
}
