<?php

namespace App\Services\Automation;

use App\Models\EmailTemplate;
use App\Models\PartnerApp;
use App\Models\Shop;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Fills {{placeholders}} in a template and makes the HTML and plain-text versions.
 * Templates written in the HTML editor are cleaned (no scripts, forms or event
 * handlers) when saved and again when read, and the text version is made from them.
 */
class TemplateRenderer
{
    /** Placeholder => what it becomes. Shown on the template page. */
    public const VARIABLES = [
        'shop_name' => 'The store’s name (or its .myshopify.com address)',
        'owner_name' => 'The owner’s name (or “there” if unknown)',
        'shop_domain' => 'The store’s .myshopify.com address',
        'app_name' => 'The app they installed',
        'unsubscribe_url' => 'A link that opens an email to us asking to stop these emails',
    ];

    public const SAMPLE = [
        'shop_name' => 'Rose & Co',
        'owner_name' => 'Priya',
        'shop_domain' => 'rose-and-co.myshopify.com',
        'app_name' => 'BRIX Convert',
        'unsubscribe_url' => 'mailto:hello@example.com?subject=Unsubscribe',
    ];

    /** @return array<string,string> */
    public static function valuesFor(Shop $shop, ?PartnerApp $app): array
    {
        return [
            'shop_name' => $shop->displayName(),
            'owner_name' => trim((string) $shop->owner_name) ?: 'there',
            'shop_domain' => (string) $shop->myshopify_domain,
            'app_name' => $app?->name ?? '',
            // There is no unsubscribe page: the link opens a reply to the sender asking to stop.
            'unsubscribe_url' => 'mailto:'.(config('automations.reply_to') ?: config('automations.from_address')).'?subject=Unsubscribe',
        ];
    }

    /** @param array<string,string> $values @return array{subject:string,text:string,html:string} */
    public static function render(EmailTemplate $template, array $values): array
    {
        $subject = self::fill($template->subject, $values);

        if (filled($template->body_html)) {
            $html = self::fillHtml(self::sanitize($template->body_html), $values);

            return ['subject' => $subject, 'text' => self::htmlToText($html), 'html' => self::wrap($html)];
        }

        $text = self::fill($template->body, $values);

        return ['subject' => $subject, 'text' => $text, 'html' => self::html($text)];
    }

    public static function fill(string $text, array $values): string
    {
        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => $values[$m[1]] ?? $m[0], $text);
    }

    /** Same, for HTML: the store's details are escaped so a store name can't break the email. */
    public static function fillHtml(string $html, array $values): string
    {
        // Cleaning the HTML turns {{name}} inside a link into %7B%7Bname%7D%7D; turn it back so links can use them.
        $html = preg_replace('/%7B%7B(\w+)%7D%7D/i', '{{$1}}', $html);

        return self::fill($html, array_map(fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'), $values));
    }

    /** Plain text to simple HTML: line breaks kept, web addresses made clickable. */
    public static function html(string $text): string
    {
        return self::wrap(self::textToHtml($text));
    }

    public static function textToHtml(string $text): string
    {
        $safe = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $linked = preg_replace('~(https?://[^\s<]+)~', '<a href="$1">$1</a>', $safe);

        return nl2br($linked, false);
    }

    public static function wrap(string $inner): string
    {
        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#1a1a1a">'.$inner.'</div>';
    }

    /** Keeps formatting, links and images; drops anything that can run code or send a form. */
    public static function sanitize(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($dom);
        foreach ($xpath->query('//script|//style|//iframe|//frame|//object|//embed|//form|//input|//button|//textarea|//select|//link|//meta|//base|//svg|//math|//video|//audio') as $node) {
            $node->parentNode?->removeChild($node);
        }

        foreach ($xpath->query('//*') as $el) {
            if (! $el instanceof DOMElement) {
                continue;
            }
            foreach (iterator_to_array($el->attributes) as $attr) {
                $name = strtolower($attr->name);
                $value = strtolower(preg_replace('/[\s\x00-\x1f]+/', '', $attr->value));
                $bad = str_starts_with($name, 'on')
                    || (in_array($name, ['href', 'src', 'action', 'formaction', 'xlink:href', 'background'], true)
                        && preg_match('/^(javascript|vbscript|data):/', $value))
                    || ($name === 'style' && preg_match('/expression\(|javascript:|behavior:|-moz-binding/', $value));
                if ($bad) {
                    $el->removeAttribute($attr->name);
                }
            }
        }

        $root = $dom->getElementsByTagName('div')->item(0);
        $out = '';
        foreach ($root?->childNodes ?? [] as $child) {
            $out .= $dom->saveHTML($child);
        }

        return trim($out);
    }

    /** The plain-text version that goes out with an HTML email. */
    public static function htmlToText(string $html): string
    {
        $text = preg_replace_callback('~<a\b[^>]*?href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>~is', function ($m) {
            $label = trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES, 'UTF-8'));
            $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');

            return ($label === '' || $label === $url) ? $url : "{$label} ({$url})";
        }, $html);

        $text = preg_replace(['~<br\s*/?>~i', '~<li\b[^>]*>~i', '~</(p|div|h[1-6]|ul|ol|tr|table)>~i', '~</li>~i'], ["\n", '- ', "\n\n", "\n"], $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
        $text = preg_replace(["/^[ \t]+/m", "/[ \t]+\n/", "/\n{3,}/"], ['', "\n", "\n\n"], str_replace("\xC2\xA0", ' ', $text));

        return trim($text);
    }
}
