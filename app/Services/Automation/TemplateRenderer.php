<?php

namespace App\Services\Automation;

use App\Models\EmailTemplate;
use App\Models\PartnerApp;
use App\Models\Shop;

/** Fills {{placeholders}} in a template and makes the plain-text and HTML versions. */
class TemplateRenderer
{
    /** Placeholder => what it becomes. Shown on the template page. */
    public const VARIABLES = [
        'shop_name' => 'The store’s name (or its .myshopify.com address)',
        'owner_name' => 'The owner’s name (or “there” if unknown)',
        'shop_domain' => 'The store’s .myshopify.com address',
        'app_name' => 'The app they installed',
    ];

    public const SAMPLE = [
        'shop_name' => 'Rose & Co',
        'owner_name' => 'Priya',
        'shop_domain' => 'rose-and-co.myshopify.com',
        'app_name' => 'BRIX Convert',
    ];

    /** @return array<string,string> */
    public static function valuesFor(Shop $shop, ?PartnerApp $app): array
    {
        return [
            'shop_name' => $shop->displayName(),
            'owner_name' => trim((string) $shop->owner_name) ?: 'there',
            'shop_domain' => (string) $shop->myshopify_domain,
            'app_name' => $app?->name ?? '',
        ];
    }

    /** @param array<string,string> $values @return array{subject:string,text:string,html:string} */
    public static function render(EmailTemplate $template, array $values): array
    {
        $subject = self::fill($template->subject, $values);
        $text = self::fill($template->body, $values);

        return ['subject' => $subject, 'text' => $text, 'html' => self::html($text)];
    }

    public static function fill(string $text, array $values): string
    {
        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => $values[$m[1]] ?? $m[0], $text);
    }

    /** Plain text to simple HTML: line breaks kept, web addresses made clickable. */
    public static function html(string $text): string
    {
        $safe = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $linked = preg_replace('~(https?://[^\s<]+)~', '<a href="$1">$1</a>', $safe);

        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#1a1a1a">'
            .nl2br($linked, false).'</div>';
    }
}
