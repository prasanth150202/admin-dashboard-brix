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
 * BRIX's published apps and their reviews, read from the public Shopify
 * App Store (the developer page, each listing, each review page). Neither
 * is stored in any BRIX database, and Shopify has no reviews API.
 *
 * Cached for hours (see LastGoodCache); `fetched_at` dates the figures.
 */
class AppStoreListings
{
    private const BASE = 'https://apps.shopify.com';

    private const MAX_REVIEW_PAGES = 50;

    /**
     * @return array{fetched_at: string, apps: list<array{handle: string, name: string, url: string, launched_on: string, rating: ?float, review_count: int, reviews: list<array{id: string, date: string, rating: int}>}>}|null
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
        $reviews = array_fill_keys(array_keys($handles), []);
        $pending = array_keys($handles);

        for ($page = 1; $pending !== [] && $page <= self::MAX_REVIEW_PAGES; $page++) {
            $urls = [];
            foreach ($pending as $handle) {
                $urls[$handle] = self::BASE."/{$handle}/reviews?sort_by=newest&page={$page}";
            }

            $pending = [];
            foreach ($this->pages($urls) as $handle => $html) {
                $xpath = $this->xpath($html);
                $reviews[$handle] += $this->parseReviews($xpath);

                if ($xpath->query('//a[@rel="next"]')->length > 0) {
                    $pending[] = $handle;
                }
            }
        }

        $apps = [];
        foreach ($handles as $handle => $name) {
            $apps[] = [
                'handle' => (string) $handle,
                'name' => $name,
                'url' => self::BASE."/{$handle}",
                ...$this->parseListing($this->xpath($listings[$handle]), (string) $handle),
                'reviews' => array_values($reviews[$handle]),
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

    /** @return array{launched_on: string, rating: ?float, review_count: int} */
    private function parseListing(DOMXPath $xpath, string $handle): array
    {
        $launched = $this->date($xpath->evaluate('string(//p[normalize-space()="Launched"]/following-sibling::p[1])'));

        $schema = null;
        foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
            $json = json_decode($script->textContent, true);
            if (($json['@type'] ?? null) === 'SoftwareApplication') {
                $schema = $json;
            }
        }

        if ($launched === null || $schema === null) {
            throw new RuntimeException("App Store: listing for {$handle} is missing its launch date or app data.");
        }

        // Shopify leaves aggregateRating out entirely until the first review.
        $count = (int) ($schema['aggregateRating']['ratingCount'] ?? 0);

        return [
            'launched_on' => $launched,
            'rating' => $count > 0 ? (float) $schema['aggregateRating']['ratingValue'] : null,
            'review_count' => $count,
        ];
    }

    /** @return array<string, array{id: string, date: string, rating: int}> keyed so a review repeated across pages counts once */
    private function parseReviews(DOMXPath $xpath): array
    {
        $reviews = [];

        foreach ($xpath->query('//*[@data-merchant-review]') as $node) {
            $stars = $xpath->query('.//*[contains(@aria-label, "out of 5 stars")]', $node)->item(0);
            $id = $node->getAttribute('data-review-content-id');
            // The date sits beside the stars. The developer's reply has its own, later date.
            $date = $stars ? $this->date($xpath->evaluate('string(following-sibling::div[1])', $stars)) : null;

            if ($id === '' || $date === null) {
                throw new RuntimeException('App Store: a review is missing its id or date.');
            }

            $reviews['r'.$id] = ['id' => $id, 'date' => $date, 'rating' => (int) $stars->getAttribute('aria-label')];
        }

        return $reviews;
    }

    private function date(string $text): ?string
    {
        return preg_match('/[A-Z][a-z]+ \d{1,2}, \d{4}/', $text, $m) === 1
            ? Carbon::createFromFormat('!F j, Y', $m[0])->toDateString()
            : null;
    }
}
