<?php

namespace App\Services\AppStore;

use App\Support\LastGoodCache;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * BRIX's published apps and their launch dates, read from the public Shopify
 * App Store (the developer page, then each listing). The Partner API can't
 * list an organization's apps.
 *
 * Cached for hours (see LastGoodCache); `fetched_at` dates the figures.
 */
class AppStoreListings
{
    private const BASE = 'https://apps.shopify.com';

    /**
     * @return array{fetched_at: string, apps: list<array{handle: string, name: string, url: string, launched_on: string}>}|null
     */
    public function get(): ?array
    {
        return LastGoodCache::get('app-store-listings', 12 * 60, $this->fetch(...));
    }

    /** Reads everything live. Throws if any page fails, so a partial read is never reported as a total. */
    public function fetch(): array
    {
        $developerUrl = (string) config('partner.app_store_url');
        $cards = $this->xpath($this->pages(['developer' => $developerUrl])['developer'])->query('//*[@data-app-card-handle-value]');

        $handles = [];
        foreach ($cards as $card) {
            $handle = $card->getAttribute('data-app-card-handle-value');
            if (preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $handle) === 1) {
                $handles[$handle] = trim($card->getAttribute('data-app-card-name-value'));
            }
        }

        if ($handles === []) {
            throw new RuntimeException('App Store: no apps found on the developer page.');
        }

        $listings = $this->pages(array_map(fn ($handle) => self::BASE."/{$handle}", array_combine(array_keys($handles), array_keys($handles))));

        $apps = [];
        foreach ($handles as $handle => $name) {
            $apps[] = [
                'handle' => (string) $handle,
                'name' => $name,
                'url' => self::BASE."/{$handle}",
                'launched_on' => $this->launchedOn($this->xpath($listings[$handle]), (string) $handle),
            ];
        }

        return ['fetched_at' => now()->toIso8601String(), 'apps' => $apps];
    }

    /**
     * @param  array<string, string>  $urls
     * @return array<string, string>
     */
    private function pages(array $urls): array
    {
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (string $key, string $url) => $pool->as($key)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; ListingReader/1.0)', 'Accept-Language' => 'en'])
                ->connectTimeout(4)->timeout(12)->get($url),
            array_map(strval(...), array_keys($urls)),
            $urls,
        ));

        $pages = [];
        foreach ($urls as $key => $url) {
            $response = $responses[$key] ?? null;
            if (! $response instanceof Response || ! $response->successful()) {
                throw new RuntimeException("App Store: could not read {$url}.", 0, $response instanceof \Throwable ? $response : null);
            }
            $pages[$key] = $response->body();
        }

        return $pages;
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($dom);
    }

    private function launchedOn(DOMXPath $xpath, string $handle): string
    {
        $text = $xpath->evaluate('string(//p[normalize-space()="Launched"]/following-sibling::p[1])');

        if (preg_match('/[A-Z][a-z]+ \d{1,2}, \d{4}/', $text, $m) !== 1) {
            throw new RuntimeException("App Store: listing for {$handle} is missing its launch date.");
        }

        return Carbon::createFromFormat('!F j, Y', $m[0])->toDateString();
    }
}
