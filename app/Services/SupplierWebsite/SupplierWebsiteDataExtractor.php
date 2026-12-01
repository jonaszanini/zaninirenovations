<?php

namespace App\Services\SupplierWebsite;

class SupplierWebsiteDataExtractor
{
    public const MAX_ADDRESSES = 5;
    /**
     * @param  list<array{url: string, html: string}>  $pages
     * @return array{
     *     name: ?string,
     *     phones: list<string>,
     *     emails: list<string>,
     *     addresses: list<string>,
     *     hours: ?string,
     *     social_links: list<string>,
     *     logo_url: ?string,
     *     description: ?string,
     *     tags: list<string>,
     *     website_url: ?string
     * }
     */
    public function extract(array $pages): array
    {
        $phones = [];
        $emails = [];
        $addresses = [];
        $social = [];
        $tagCandidates = [];
        $name = null;
        $hours = null;
        $logoCandidates = [];
        $description = null;
        $websiteUrl = $pages[0]['url'] ?? null;

        foreach ($pages as $page) {
            $html = $page['html'];
            $pageUrl = (string) ($page['url'] ?? '');
            $this->collectJsonLd($html, $pageUrl, $phones, $emails, $addresses, $name, $hours, $logoCandidates, $description, $tagCandidates);
            $this->collectMeta($html, $pageUrl, $name, $description, $logoCandidates, $tagCandidates);
            $this->collectTelMailto($html, $phones, $emails);
            $this->collectSocial($html, $social);
            $this->collectStructuredAddresses($html, $addresses);
            $this->collectAddressRegex($html, $addresses);
            $this->collectHeaderLogo($html, $pageUrl, $logoCandidates);
            $this->collectIconLogo($html, $pageUrl, $logoCandidates);
            $this->collectContentTags($html, $tagCandidates, $name);
        }

        $addresses = array_slice($this->finalizeAddresses($addresses), 0, self::MAX_ADDRESSES);

        return [
            'name' => $name,
            'phones' => $this->uniqueList($phones),
            'emails' => $this->uniqueList($emails),
            'addresses' => $addresses,
            'hours' => $hours,
            'social_links' => $this->uniqueList($social),
            'logo_url' => $this->chooseLogo($logoCandidates),
            'description' => $description,
            'tags' => $this->finalizeTags($tagCandidates, $name),
            'website_url' => $websiteUrl,
        ];
    }

    /**
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     * @param  list<string>  $addresses
     */
    private function collectJsonLd(
        string $html,
        string $pageUrl,
        array &$phones,
        array &$emails,
        array &$addresses,
        ?string &$name,
        ?string &$hours,
        array &$logoCandidates,
        ?string &$description,
        array &$tagCandidates
    ): void {
        if (! preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $blocks)) {
            return;
        }

        foreach ($blocks[1] as $jsonText) {
            $decoded = json_decode(html_entity_decode(trim($jsonText), ENT_QUOTES | ENT_HTML5), true);
            if (! is_array($decoded)) {
                continue;
            }
            $nodes = isset($decoded['@graph']) && is_array($decoded['@graph'])
                ? $decoded['@graph']
                : [$decoded];
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }
                $this->walkSchemaNode($node, $pageUrl, $phones, $emails, $addresses, $name, $hours, $logoCandidates, $description, $tagCandidates);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     * @param  list<string>  $addresses
     */
    private function walkSchemaNode(
        array $node,
        string $pageUrl,
        array &$phones,
        array &$emails,
        array &$addresses,
        ?string &$name,
        ?string &$hours,
        array &$logoCandidates,
        ?string &$description,
        array &$tagCandidates
    ): void {
        $type = $this->schemaType($node);
        $isBusiness = $type !== null && (
            str_contains($type, 'LocalBusiness')
            || str_contains($type, 'Store')
            || str_contains($type, 'Organization')
        );

        if ($isBusiness && $name === null && isset($node['name']) && is_string($node['name'])) {
            $name = trim($node['name']);
        }

        if ($isBusiness && $description === null && isset($node['description']) && is_string($node['description'])) {
            $description = trim($node['description']);
        }

        if (isset($node['telephone']) && is_string($node['telephone'])) {
            $phones[] = $this->normalizePhoneDigits($node['telephone']);
        }

        if (isset($node['email']) && is_string($node['email'])) {
            $emails[] = strtolower(trim($node['email']));
        }

        if (isset($node['address'])) {
            $rawAddress = $node['address'];
            if (is_array($rawAddress) && array_is_list($rawAddress)) {
                foreach ($rawAddress as $item) {
                    $formatted = $this->formatPostalAddress($item);
                    if ($formatted !== null) {
                        $addresses[] = $formatted;
                    }
                }
            } else {
                $formatted = $this->formatPostalAddress($rawAddress);
                if ($formatted !== null) {
                    $addresses[] = $formatted;
                }
            }
        }

        if ($hours === null && isset($node['openingHoursSpecification'])) {
            $hours = $this->formatOpeningHours($node['openingHoursSpecification']);
        }
        if ($hours === null && isset($node['openingHours']) && is_string($node['openingHours'])) {
            $hours = trim($node['openingHours']);
        }

        if (isset($node['logo']) && is_string($node['logo'])) {
            $this->considerLogo($logoCandidates, $node['logo'], $pageUrl, 100);
        } elseif (isset($node['logo']) && is_array($node['logo']) && isset($node['logo']['url']) && is_string($node['logo']['url'])) {
            $this->considerLogo($logoCandidates, $node['logo']['url'], $pageUrl, 100);
        } elseif (isset($node['image']) && is_string($node['image'])) {
            $this->considerLogo($logoCandidates, $node['image'], $pageUrl, 10);
        }

        foreach (['serviceType', 'knowsAbout'] as $tagKey) {
            if (! isset($node[$tagKey])) {
                continue;
            }
            $raw = $node[$tagKey];
            if (is_string($raw)) {
                $this->pushTagCandidate($tagCandidates, $raw, 3);
            } elseif (is_array($raw)) {
                foreach ($raw as $item) {
                    if (is_string($item)) {
                        $this->pushTagCandidate($tagCandidates, $item, 3);
                    }
                }
            }
        }

        if (isset($node['hasOfferCatalog']['itemListElement']) && is_array($node['hasOfferCatalog']['itemListElement'])) {
            foreach ($node['hasOfferCatalog']['itemListElement'] as $item) {
                if (is_array($item) && isset($item['name']) && is_string($item['name'])) {
                    $this->pushTagCandidate($tagCandidates, $item['name'], 3);
                }
            }
        }
    }

    /** @param  array<string, mixed>  $node */
    private function schemaType(array $node): ?string
    {
        $type = $node['@type'] ?? null;
        if (is_string($type)) {
            return $type;
        }
        if (is_array($type)) {
            return implode(',', array_map('strval', $type));
        }

        return null;
    }

    /** @param  mixed  $address */
    private function formatPostalAddress($address): ?string
    {
        if (is_string($address)) {
            $trimmed = trim($address);

            return $trimmed !== '' ? $trimmed : null;
        }
        if (! is_array($address)) {
            return null;
        }

        $parts = [];
        foreach (['streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry'] as $key) {
            if (! empty($address[$key]) && is_string($address[$key])) {
                $parts[] = trim($address[$key]);
            }
        }

        if ($parts === []) {
            return null;
        }

        return implode(', ', $parts);
    }

    /** @param  mixed  $spec */
    private function formatOpeningHours($spec): ?string
    {
        if (is_string($spec)) {
            return trim($spec) !== '' ? trim($spec) : null;
        }
        if (! is_array($spec)) {
            return null;
        }

        $lines = [];
        $items = isset($spec['dayOfWeek']) ? [$spec] : $spec;
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $days = $item['dayOfWeek'] ?? '';
            if (is_array($days)) {
                $days = implode(', ', $days);
            }
            $opens = (string) ($item['opens'] ?? '');
            $closes = (string) ($item['closes'] ?? '');
            if ($days !== '' && ($opens !== '' || $closes !== '')) {
                $lines[] = trim($days.' '.$opens.'–'.$closes);
            }
        }

        return $lines !== [] ? implode('; ', $lines) : null;
    }

    private function collectMeta(string $html, string $pageUrl, ?string &$name, ?string &$description, array &$logoCandidates, array &$tagCandidates): void
    {
        if ($name === null && preg_match('/<meta[^>]+property=["\']og:site_name["\'][^>]+content=["\']([^"\']+)/i', $html, $m)) {
            $name = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
        }
        if ($description === null && preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']+)/i', $html, $m)) {
            $description = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
        }
        if ($description === null && preg_match('/<meta[^>]+property=["\']og:description["\'][^>]+content=["\']([^"\']+)/i', $html, $m)) {
            $description = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
        }
        if (preg_match('/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)/i', $html, $m)
            || preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\']/i', $html, $m)) {
            $this->considerLogo($logoCandidates, $m[1], $pageUrl, 15);
        }
        if ($name === null && preg_match('/<title[^>]*>([^<]+)<\/title>/i', $html, $m)) {
            $title = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
            $name = trim(preg_replace('/\s*[|\-–—].*$/', '', $title) ?? $title);
        }

        if (preg_match('/<meta[^>]+name=["\']keywords["\'][^>]+content=["\']([^"\']+)/i', $html, $m)) {
            foreach (preg_split('/\s*,\s*/', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5)) ?: [] as $kw) {
                $this->pushTagCandidate($tagCandidates, trim($kw), 3);
            }
        }
    }

    /** @param  list<string>  $phones @param  list<string>  $emails */
    private function collectTelMailto(string $html, array &$phones, array &$emails): void
    {
        if (preg_match_all('/href=["\']tel:([^"\']+)/i', $html, $matches)) {
            foreach ($matches[1] as $raw) {
                $phones[] = $this->normalizePhoneDigits(urldecode($raw));
            }
        }
        if (preg_match_all('/href=["\']mailto:([^"\'?]+)/i', $html, $matches)) {
            foreach ($matches[1] as $raw) {
                $emails[] = strtolower(trim(urldecode($raw)));
            }
        }

        if (preg_match_all('/\b(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]?)\d{3}[\s.\-]?\d{4}\b/', $html, $phoneMatches)) {
            foreach ($phoneMatches[0] as $raw) {
                $digits = $this->normalizePhoneDigits($raw);
                if (strlen($digits) === 10) {
                    $phones[] = $digits;
                }
            }
        }

        if (preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $html, $emailMatches)) {
            foreach ($emailMatches[0] as $raw) {
                if (! str_contains(strtolower($raw), 'example.com')) {
                    $emails[] = strtolower($raw);
                }
            }
        }
    }

    /** @param  list<string>  $social */
    private function collectSocial(string $html, array &$social): void
    {
        if (! preg_match_all('/href=["\'](https?:\/\/[^"\']+)["\']/i', $html, $matches)) {
            return;
        }
        foreach ($matches[1] as $url) {
            $lower = strtolower($url);
            if (str_contains($lower, 'facebook.com/')
                || str_contains($lower, 'instagram.com/')
                || str_contains($lower, 'linkedin.com/')
                || str_contains($lower, 'twitter.com/')
                || str_contains($lower, 'x.com/')
                || str_contains($lower, 'youtube.com/')
                || str_contains($lower, 'tiktok.com/')) {
                $social[] = $url;
            }
        }
    }

    /** @param  list<string>  $addresses */
    private function collectStructuredAddresses(string $html, array &$addresses): void
    {
        $html = $this->htmlBodyForAddressExtraction($html);

        if (preg_match_all('/<address\b[^>]*>(.*?)<\/address>/is', $html, $blocks)) {
            foreach ($blocks[1] as $inner) {
                $text = $this->collapseWhitespace(strip_tags($inner));
                if ($text !== '') {
                    $addresses[] = $text;
                }
            }
        }

        if (preg_match_all(
            '/<(?:p|div|li|span|td|th|h[1-6])\b[^>]*>(?:(?!<\/(?:p|div|li|span|td|th|h[1-6])>).)*<a\s[^>]*href\s*=\s*["\'][^"\']*google\.[^"\']*\/maps[^"\']*["\'][^>]*>(.*?)<\/a>(?:(?!<\/(?:p|div|li|span|td|th|h[1-6])>).)*<\/(?:p|div|li|span|td|th|h[1-6])>/is',
            $html,
            $containers
        )) {
            foreach ($containers[0] as $block) {
                if (! preg_match_all('/<a\s[^>]*href\s*=\s*["\'][^"\']*google\.[^"\']*\/maps[^"\']*["\'][^>]*>(.*?)<\/a>/is', $block, $linkMatches)) {
                    continue;
                }
                $parts = [];
                foreach ($linkMatches[1] as $anchorHtml) {
                    $part = $this->collapseWhitespace(strip_tags($anchorHtml));
                    if ($part !== '' && ! $this->isMapsLinkLabelNoise($part)) {
                        $parts[] = $part;
                    }
                }
                if ($parts !== []) {
                    $addresses[] = $this->joinAddressParts($parts);
                }
            }
        } elseif (preg_match_all('/<a\s[^>]*href\s*=\s*["\'][^"\']*google\.[^"\']*\/maps[^"\']*["\'][^>]*>(.*?)<\/a>/is', $html, $mapLinks)) {
            $parts = [];
            foreach ($mapLinks[1] as $anchorHtml) {
                $part = $this->collapseWhitespace(strip_tags($anchorHtml));
                if ($part !== '' && ! $this->isMapsLinkLabelNoise($part)) {
                    $parts[] = $part;
                }
            }
            if ($parts !== []) {
                $addresses[] = $this->joinAddressParts($parts);
            }
        }

        if (preg_match_all('/\bdata-address\s*=\s*["\']([^"\']+)["\']/i', $html, $dataAttrs)) {
            foreach ($dataAttrs[1] as $raw) {
                $text = $this->collapseWhitespace(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5));
                if ($text !== '') {
                    $addresses[] = $text;
                }
            }
        }

        $this->collectCanadianPostalAddresses($html, $addresses);
    }

    /** @param  list<string>  $addresses */
    private function collectCanadianPostalAddresses(string $html, array &$addresses): void
    {
        $html = $this->htmlBodyForAddressExtraction($html);
        $chunks = preg_split('/<\/?(?:p|div|li|address|td|th|h[1-6])\b[^>]*>/i', $html) ?: [$html];
        foreach ($chunks as $chunk) {
            $plain = $this->collapseWhitespace(strip_tags($chunk));
            if ($plain === '') {
                continue;
            }
            if (preg_match_all(
                '/(\d{1,6}[\w\s\.\-\',#]{3,80}?)\s*,?\s*([A-Za-z][\w\s\-]{2,40})\s*,?\s*(ON|QC|BC|AB|MB|SK|NS|NB|NL|PE|YT|NT|NU)\s+([A-Z]\d[A-Z])\s*(\d[A-Z]\d)/i',
                $plain,
                $matches,
                PREG_SET_ORDER
            )) {
                foreach ($matches as $m) {
                    $street = trim($m[1], " \t\n\r\0\x0B,");
                    if ($this->looksLikePhoneOrOrderFragment($street)) {
                        continue;
                    }
                    $city = trim($m[2]);
                    $region = strtoupper($m[3]);
                    $postal = strtoupper($m[4].' '.$m[5]);
                    $addresses[] = $street.', '.$city.', '.$region.' '.$postal;
                }
            } elseif (preg_match_all(
                '/(\d{1,6}[\w\s\.\-\',#]{3,80}?)\s+([A-Z]\d[A-Z])\s*(\d[A-Z]\d)/i',
                $plain,
                $shortMatches,
                PREG_SET_ORDER
            )) {
                foreach ($shortMatches as $m) {
                    $line = trim($m[1]);
                    $postal = strtoupper($m[2].' '.$m[3]);
                    if ($this->looksLikePhoneOrOrderFragment($line)) {
                        continue;
                    }
                    $addresses[] = $line.' '.$postal;
                }
            }
        }
    }

    /** @param  list<string>  $addresses */
    private function collectAddressRegex(string $html, array &$addresses): void
    {
        $plain = $this->collapseWhitespace(strip_tags($this->htmlBodyForAddressExtraction($html)));
        if (preg_match_all('/\d{1,6}\s+[A-Za-z0-9][\w\s\.\-\']{2,60},\s*[A-Za-z][\w\s\-]{2,40},\s*[A-Z]{2}\s*[A-Z0-9][A-Z0-9\s]{2,7}/', $plain, $matches)) {
            foreach ($matches[0] as $line) {
                $addresses[] = trim($line);
            }
        }
    }

    /**
     * Header and site-logo images. A colored mark outranks a white-line variant.
     *
     * @param  list<array{url: string, score: int}>  $logoCandidates
     */
    private function collectHeaderLogo(string $html, string $pageUrl, array &$logoCandidates): void
    {
        $headerHtml = $html;
        if (preg_match('/<header\b[^>]*>(.*?)<\/header>/is', $html, $header)) {
            $headerHtml = $header[1];
        }
        if (! preg_match_all('/<img\b[^>]*>/i', $headerHtml, $tags)) {
            return;
        }
        foreach ($tags[0] as $tag) {
            $blob = strtolower($tag);
            $inSiteLogo = str_contains($blob, 'custom-logo')
                || str_contains($blob, 'site-logo')
                || str_contains($blob, 'logo');
            if (! $inSiteLogo) {
                continue;
            }
            if (preg_match('/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $tag, $m)) {
                $this->considerLogo($logoCandidates, $m[1], $pageUrl, 90);
            }
        }
    }

    /**
     * Favicon and apple-touch icons whose filename is a logo, often the colored mark
     * when the header image is a white knockout.
     *
     * @param  list<array{url: string, score: int}>  $logoCandidates
     */
    private function collectIconLogo(string $html, string $pageUrl, array &$logoCandidates): void
    {
        if (! preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html, $head)) {
            return;
        }
        if (! preg_match_all('/<link\b[^>]*>/i', $head[1], $tags)) {
            return;
        }
        foreach ($tags[0] as $tag) {
            if (! preg_match('/\brel\s*=\s*["\']([^"\']+)["\']/i', $tag, $relMatch)) {
                continue;
            }
            $rel = strtolower($relMatch[1]);
            if (! preg_match('/\b(?:apple-touch-icon|shortcut icon|icon)\b/', $rel)) {
                continue;
            }
            if (! preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $tag, $hrefMatch)) {
                continue;
            }
            if (! str_contains(strtolower($hrefMatch[1]), 'logo')) {
                continue;
            }
            $this->considerLogo($logoCandidates, $hrefMatch[1], $pageUrl, 70);
        }
    }

    /** @param  list<array{text: string, rank: int}>  $tagCandidates */
    private function collectContentTags(string $html, array &$tagCandidates, ?string $storeName): void
    {
        if (! preg_match_all('/<nav\b[^>]*>(.*?)<\/nav>/is', $html, $navs)) {
            return;
        }

        $best = null;
        $bestScore = -1;
        foreach ($navs[1] as $navHtml) {
            $headingCount = preg_match_all('/<h[2-4]\b/i', $navHtml);
            $linkCount = preg_match_all('/<a\b/i', $navHtml);
            $score = ($headingCount * 100) + $linkCount;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $navHtml;
            }
        }
        if (! is_string($best) || $bestScore <= 0) {
            return;
        }

        $parsed = $this->parseNavCategories($best);
        $this->emitNavTags($parsed, $tagCandidates, $storeName);
    }

    /** @param  list<string>  $parts */
    private function joinAddressParts(array $parts): string
    {
        return $this->normalizeAddressFormatting(implode(', ', $parts));
    }

    private function normalizeAddressFormatting(string $addr): string
    {
        $addr = preg_replace(
            '/,\s*((?:ON|QC|BC|AB|MB|SK|NS|NB|NL|PE|YT|NT|NU))\s*,\s*((?:[A-Z]\d[A-Z])\s*(?:\d[A-Z]\d))/i',
            ', $1 $2',
            $addr
        ) ?? $addr;
        $addr = preg_replace('/,\s*((?:[A-Z]\d[A-Z])\s*(?:\d[A-Z]\d))/i', ' $1', $addr) ?? $addr;

        return trim($addr);
    }

    private function htmlBodyForAddressExtraction(string $html): string
    {
        if (preg_match('/<body\b[^>]*>(.*)<\/body>/is', $html, $match)) {
            return $match[1];
        }

        return preg_replace('/<head\b[^>]*>.*?<\/head>/is', '', $html) ?? $html;
    }

    private function collapseWhitespace(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function cleanAddress(string $addr): string
    {
        $addr = $this->collapseWhitespace($addr);
        $addr = preg_replace('/\s*,\s*/', ', ', $addr) ?? $addr;
        $addr = $this->normalizeAddressFormatting($addr);

        $label = '(?:address|phone|telephone|tel|e-?mail|location|directions|map|our\s+location|visit\s+us|find\s+us)';
        $phone = '(?:\+?1[\s.\-]?)?(?:\(\d{3}\)|\d{3})[\s.\-]?\d{3}[\s.\-]?\d{4}';
        for ($guard = 0; $guard < 5; $guard++) {
            $next = preg_replace(
                '/^(?:'.$phone.'|\d{3,7})\s*(?:'.$label.')?\s+(?=\d{1,6}\s+\p{L})/iu',
                '',
                $addr,
                1
            ) ?? $addr;
            $next = preg_replace(
                '/^'.$label.'\s+(?=\d{1,6}\s+\p{L})/iu',
                '',
                $next,
                1
            ) ?? $next;
            if ($next === $addr) {
                break;
            }
            $addr = $next;
        }

        return trim($addr, " \t,");
    }

    /**
     * @return array{groups: list<array{heading: string, items: list<string>}>, misc: list<string>}
     */
    private function parseNavCategories(string $navHtml): array
    {
        $navHtml = preg_replace('/<(?:script|style)\b[^>]*>.*?<\/(?:script|style)>/is', '', $navHtml) ?? $navHtml;
        $navHtml = preg_replace('/<(span|div)\b[^>]*class="[^"]*elementor-screen-only[^"]*"[^>]*>.*?<\/\1>/is', '', $navHtml) ?? $navHtml;

        $groups = [];
        $misc = [];
        if (preg_match_all('/<h[2-4]\b[^>]*>(.*?)<\/h[2-4]>/is', $navHtml, $headings, PREG_OFFSET_CAPTURE)) {
            $items = [];
            if (preg_match_all('/<span\b[^>]*\belementor-icon-list-text\b[^>]*>(.*?)<\/span>/is', $navHtml, $itemMatches, PREG_OFFSET_CAPTURE)) {
                foreach ($itemMatches[1] as $itemMatch) {
                    $items[] = ['offset' => $itemMatch[1], 'text' => $this->plainTagText($itemMatch[0])];
                }
            }
            $headingCount = count($headings[1]);
            for ($i = 0; $i < $headingCount; $i++) {
                $start = $headings[0][$i][1];
                $end = $headings[0][$i + 1][1] ?? PHP_INT_MAX;
                $headingText = $this->plainTagText($headings[1][$i][0]);
                $children = [];
                foreach ($items as $item) {
                    if ($item['offset'] > $start && $item['offset'] < $end && $item['text'] !== '') {
                        foreach ($this->tagPieces($item['text']) as $piece) {
                            $children[] = $piece;
                        }
                    }
                }
                if ($headingText === '') {
                    continue;
                }
                if ($children !== []) {
                    $groups[] = ['heading' => $headingText, 'items' => $children];
                } else {
                    $misc[] = $headingText;
                }
            }
        }

        if ($groups === [] && preg_match_all(
            '/<li\b[^>]*\bmenu-item-has-children\b[^>]*>\s*<a\b[^>]*>(.*?)<\/a>\s*<ul\b[^>]*>(.*?)<\/ul>/is',
            $navHtml,
            $menus,
            PREG_SET_ORDER
        )) {
            foreach ($menus as $menu) {
                $headingText = $this->plainTagText($menu[1]);
                $children = [];
                if (preg_match_all('/<a\b[^>]*>(.*?)<\/a>/is', $menu[2], $anchors)) {
                    foreach ($anchors[1] as $anchor) {
                        foreach ($this->tagPieces($this->plainTagText($anchor)) as $piece) {
                            $children[] = $piece;
                        }
                    }
                }
                if ($headingText !== '' && $children !== []) {
                    $groups[] = ['heading' => $headingText, 'items' => $children];
                }
            }
        }

        if (preg_match_all('/<span\b[^>]*\be-n-menu-title-text\b[^>]*>(.*?)<\/span>/is', $navHtml, $titles)) {
            foreach ($titles[1] as $title) {
                $text = $this->plainTagText($title);
                if ($text !== '') {
                    $misc[] = $text;
                }
            }
        }

        if ($groups === [] && $misc === []) {
            if (preg_match_all('/<a\b[^>]*>(.*?)<\/a>/is', $navHtml, $anchors)) {
                foreach ($anchors[1] as $anchor) {
                    $text = $this->plainTagText($anchor);
                    if ($text !== '') {
                        $misc[] = $text;
                    }
                }
            }
        }

        return ['groups' => $groups, 'misc' => $misc];
    }

    /**
     * @param  array{groups: list<array{heading: string, items: list<string>}>, misc: list<string>}  $parsed
     * @param  list<array{text: string, rank: int}>  $tagCandidates
     */
    private function emitNavTags(array $parsed, array &$tagCandidates, ?string $storeName): void
    {
        $selectedHeadings = [];
        foreach ($parsed['groups'] as $group) {
            if ($this->isRejectedTag($group['heading'], $storeName)) {
                continue;
            }
            $this->pushTagCandidate($tagCandidates, $group['heading'], 0);
            $selectedHeadings[] = $group['heading'];
            if ($this->countRankedTags($tagCandidates, 1) >= 10) {
                return;
            }
        }

        $cursors = array_fill(0, count($parsed['groups']), 0);
        $added = true;
        while ($added && $this->countRankedTags($tagCandidates, 1) < 10) {
            $added = false;
            foreach ($parsed['groups'] as $index => $group) {
                if ($this->countRankedTags($tagCandidates, 1) >= 10) {
                    break;
                }
                $items = $group['items'];
                while (isset($items[$cursors[$index]])) {
                    $item = $items[$cursors[$index]];
                    $cursors[$index]++;
                    if ($this->isRejectedTag($item, $storeName) || $this->repeatsSelectedCategory($item, $selectedHeadings)) {
                        continue;
                    }
                    $this->pushTagCandidate($tagCandidates, $item, 1);
                    $added = true;
                    break;
                }
            }
        }

        if ($this->countRankedTags($tagCandidates, 2) >= 10) {
            return;
        }
        foreach ($parsed['misc'] as $text) {
            if ($this->countRankedTags($tagCandidates, 2) >= 10) {
                break;
            }
            if ($this->isRejectedTag($text, $storeName) || $this->repeatsSelectedCategory($text, $selectedHeadings)) {
                continue;
            }
            $this->pushTagCandidate($tagCandidates, $text, 2);
        }
    }

    /** @param  list<array{text: string, rank: int}>  $tagCandidates */
    private function countRankedTags(array $tagCandidates, int $maxRank): int
    {
        $count = 0;
        foreach ($tagCandidates as $candidate) {
            if ((int) ($candidate['rank'] ?? 99) <= $maxRank) {
                $count++;
            }
        }

        return $count;
    }

    /** @param  list<string>  $headings */
    private function repeatsSelectedCategory(string $item, array $headings): bool
    {
        $itemLower = mb_strtolower($item);
        foreach ($headings as $heading) {
            $headingLower = mb_strtolower($heading);
            if (mb_strlen($headingLower) >= 4 && str_contains($itemLower, $headingLower)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<array{text: string, rank: int}>  $tagCandidates */
    private function pushTagCandidate(array &$tagCandidates, string $raw, int $rank): void
    {
        foreach ($this->tagPieces($raw) as $piece) {
            $tagCandidates[] = ['text' => $piece, 'rank' => $rank];
        }
    }

    /** @return list<string> */
    private function tagPieces(string $raw): array
    {
        $raw = $this->normalizeTagCandidate($raw);
        if ($raw === '') {
            return [];
        }
        $parts = preg_split('/\s*[|,;\/]\s*/u', $raw) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }

    private function plainTagText(string $html): string
    {
        return $this->collapseWhitespace(strip_tags(html_entity_decode($html, ENT_QUOTES | ENT_HTML5)));
    }

    private function isRejectedTag(string $text, ?string $storeName): bool
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) < 3 || mb_strlen($text) > 40) {
            return true;
        }
        if ($this->tagWordCount($text) > 3) {
            return true;
        }
        if (preg_match('/^https?:\/\//i', $text) || str_contains($text, '@')) {
            return true;
        }
        if (preg_match('/(?:\+?1[\s.\-]?)?(?:\(\d{3}\)|\d{3})[\s.\-]?\d{3}[\s.\-]?\d{4}/', $text)) {
            return true;
        }
        if (preg_match('/^[\d\s().+\-]+$/', $text)) {
            return true;
        }
        if (preg_match('/^(?:open|close)\b/i', $text)) {
            return true;
        }

        $lower = mb_strtolower($text);
        $stop = [
            'home', 'about', 'about us', 'about our team', 'our team', 'contact', 'contact us',
            'blog', 'news', 'menu', 'search', 'careers', 'career', 'jobs', 'privacy', 'privacy policy',
            'terms', 'faq', 'faqs', 'login', 'cart', 'shop', 'shop now', 'products', 'services',
            'our products', 'our services', 'all products', 'specialized products',
            'facebook', 'instagram', 'linkedin', 'twitter', 'youtube', 'tiktok', 'pinterest',
            'yelp', 'houzz', 'google', 'x',
            'read more', 'learn more', 'get a quote', 'quote', 'click here', 'sign up', 'subscribe',
            'view all', 'see all', 'book', 'call',
        ];
        if (in_array($lower, $stop, true)) {
            return true;
        }
        if (preg_match('/^welcome to\b/u', $lower)) {
            return true;
        }
        if (preg_match('/\b(?:book|appointment|learn more|get a quote|shop now|click here|contact us|read more|call us)\b/u', $lower)) {
            return true;
        }
        if ($this->isStoreName($text, $storeName)) {
            return true;
        }

        return false;
    }

    private function tagWordCount(string $text): int
    {
        $text = preg_replace('/\s+[-–—]\s+[A-Z0-9]{2,6}$/u', '', $text) ?? $text;
        $text = preg_replace('/[()]/', ' ', $text) ?? $text;
        $parts = preg_split('/\s+/u', trim($text)) ?: [];

        return count(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    private function isStoreName(string $tag, ?string $storeName): bool
    {
        if ($storeName === null || trim($storeName) === '') {
            return false;
        }
        $tagLower = mb_strtolower(trim($tag));
        $nameLower = mb_strtolower(trim($storeName));
        if ($tagLower === $nameLower) {
            return true;
        }
        $stripped = preg_replace('/\b(?:ltd|limited|inc|llc|corp|co)\b\.?/i', '', $nameLower) ?? $nameLower;
        $stripped = trim(preg_replace('/\s+/', ' ', $stripped) ?? $stripped);

        return $stripped !== '' && $tagLower === $stripped;
    }

    /**
     * @param  list<array{text: string, rank: int}>  $tagCandidates
     * @return list<string>
     */
    private function finalizeTags(array $tagCandidates, ?string $storeName): array
    {
        $ranked = [];
        $index = 0;
        foreach ($tagCandidates as $candidate) {
            $text = is_array($candidate) ? (string) ($candidate['text'] ?? '') : (string) $candidate;
            $rank = is_array($candidate) ? (int) ($candidate['rank'] ?? 3) : 3;
            foreach ($this->tagPieces($text) as $piece) {
                if ($this->isRejectedTag($piece, $storeName)) {
                    continue;
                }
                $ranked[] = [
                    'text' => $this->titleCaseTag($piece),
                    'rank' => $rank,
                    'index' => $index,
                ];
                $index++;
            }
        }

        usort($ranked, function (array $a, array $b): int {
            if ($a['rank'] !== $b['rank']) {
                return $a['rank'] <=> $b['rank'];
            }

            return $a['index'] <=> $b['index'];
        });

        $out = [];
        foreach ($ranked as $row) {
            $key = mb_strtolower($row['text']);
            if (isset($out[$key])) {
                continue;
            }
            $out[$key] = $row['text'];
            if (count($out) >= 10) {
                break;
            }
        }

        return array_values($out);
    }

    private function titleCaseTag(string $text): string
    {
        if (str_contains($text, '-') || preg_match('/[A-Z]/', $text)) {
            return $text;
        }

        return mb_convert_case($text, MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * @param  list<array{url: string, score: int}>  $logoCandidates
     */
    private function considerLogo(array &$logoCandidates, string $candidate, string $pageUrl, int $score): void
    {
        $resolved = $this->resolveHttpUrl($candidate, $pageUrl);
        if ($resolved === null) {
            return;
        }
        if ($this->isWhiteLogoVariant($resolved)) {
            $score -= 80;
        }
        if (preg_match('/-\d{2,4}x\d{2,4}(?=\.)/', $resolved)) {
            $score -= 30;
        }
        $logoCandidates[] = ['url' => $resolved, 'score' => $score];
    }

    /** @param  list<array{url: string, score: int}>  $logoCandidates */
    private function chooseLogo(array $logoCandidates): ?string
    {
        $bestUrl = null;
        $bestScore = null;
        foreach ($logoCandidates as $candidate) {
            $score = (int) $candidate['score'];
            if ($bestScore === null || $score > $bestScore) {
                $bestScore = $score;
                $bestUrl = $candidate['url'];
            }
        }

        return $bestUrl;
    }

    private function isWhiteLogoVariant(string $url): bool
    {
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? $url));

        return (bool) preg_match('/(?:^|[_\-\/])white(?:[_\-\.]|$)|white-line|white-letter|all-white/', $path);
    }

    private function normalizeTagCandidate(string $raw): string
    {
        return $this->collapseWhitespace(strip_tags(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5)));
    }

    public function resolveHttpUrl(?string $raw, string $baseUrl): ?string
    {
        if ($raw === null) {
            return null;
        }
        $raw = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5));
        if ($raw === '') {
            return null;
        }
        $lower = strtolower($raw);
        if (str_starts_with($lower, 'data:')
            || str_starts_with($lower, 'javascript:')
            || str_starts_with($lower, 'blob:')) {
            return null;
        }
        if (preg_match('#^https?://#i', $raw)) {
            return $this->normalizeHttpUrl($raw);
        }
        if ($baseUrl === '') {
            return null;
        }
        if (str_starts_with($raw, '//')) {
            $parts = parse_url($baseUrl);
            $scheme = (string) ($parts['scheme'] ?? 'https');

            return $this->normalizeHttpUrl($scheme.':'.$raw);
        }
        $parts = parse_url($baseUrl);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        if (str_starts_with($raw, '/')) {
            return $this->normalizeHttpUrl($scheme.'://'.$host.$port.$raw);
        }
        $basePath = (string) ($parts['path'] ?? '/');
        $dir = rtrim(str_replace('\\', '/', dirname($basePath)), '/');
        if ($dir === '' || $dir === '.') {
            $dir = '';
        }

        return $this->normalizeHttpUrl($scheme.'://'.$host.$port.$dir.'/'.$raw);
    }

    private function normalizeHttpUrl(string $url): ?string
    {
        if (! preg_match('#^https?://#i', $url)) {
            return null;
        }

        return $url;
    }

    private function isMapsLinkLabelNoise(string $part): bool
    {
        $lower = mb_strtolower(trim($part));

        return in_array($lower, [
            'directions',
            'get directions',
            'view map',
            'view on map',
            'map',
            'open in maps',
            'google maps',
            'see map',
        ], true);
    }

    private function looksLikePhoneOrOrderFragment(string $text): bool
    {
        if (preg_match('/\b(?:\+?1[\s.\-]?)?(?:\(?\d{3}\)?[\s.\-]?)\d{3}[\s.\-]?\d{4}\b/', $text)) {
            return true;
        }
        if (preg_match('/\border\s*#?\s*\d+/i', $text)) {
            return true;
        }
        $digits = preg_replace('/\D/', '', $text) ?? '';
        if (strlen($digits) >= 10 && ! preg_match('/\b(?:st|street|ave|avenue|rd|road|blvd|drive|dr|unit|suite|industrial)\b/i', $text)) {
            return true;
        }

        return false;
    }

    /** @param  list<string>  $addresses @return list<string> */
    private function finalizeAddresses(array $addresses): array
    {
        $candidates = [];
        foreach ($addresses as $addr) {
            $addr = $this->cleanAddress($addr);
            if ($addr === '' || $this->isSpuriousAddress($addr)) {
                continue;
            }
            $candidates[] = $addr;
        }

        usort($candidates, fn (string $a, string $b) => $this->addressScore($b) <=> $this->addressScore($a));

        $unique = [];
        foreach ($candidates as $addr) {
            $key = $this->normalizeAddressKey($addr);
            if (! isset($unique[$key])) {
                $unique[$key] = $addr;
            }
        }

        $list = array_values($unique);
        $result = [];
        foreach ($list as $addr) {
            $norm = $this->normalizeAddressKey($addr);
            $drop = false;
            foreach ($list as $other) {
                if ($addr === $other) {
                    continue;
                }
                $otherNorm = $this->normalizeAddressKey($other);
                if ($norm !== $otherNorm && str_contains($otherNorm, $norm)) {
                    $drop = true;
                    break;
                }
            }
            if (! $drop) {
                $result[] = $addr;
            }
        }

        return $result;
    }

    private function isSpuriousAddress(string $addr): bool
    {
        if ($this->isMapsLinkLabelNoise($addr)) {
            return true;
        }
        if ($this->looksLikePhoneOrOrderFragment($addr)) {
            return true;
        }
        if (preg_match('/\bdirections\b/i', $addr)) {
            return true;
        }

        return false;
    }

    private function addressScore(string $addr): int
    {
        $score = strlen($addr);
        if (preg_match('/\b[A-Z]\d[A-Z]\s*\d[A-Z]\d\b/i', $addr)) {
            $score += 200;
        }
        if (preg_match('/\b(?:ON|QC|BC|AB|MB|SK|NS|NB|NL|PE|YT|NT|NU)\b/i', $addr)) {
            $score += 50;
        }

        return $score;
    }

    private function normalizeAddressKey(string $addr): string
    {
        $key = mb_strtolower($addr);
        $key = preg_replace('/\s+/', ' ', $key) ?? $key;
        $key = preg_replace('/[.,]/', '', $key) ?? $key;

        return trim($key);
    }

    private function normalizePhoneDigits(string $raw): string
    {
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            $digits = substr($digits, 1);
        }

        return $digits;
    }

    /** @param  list<string>  $items @return list<string> */
    private function uniqueList(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            $key = mb_strtolower($item);
            if (! isset($out[$key])) {
                $out[$key] = $item;
            }
        }

        return array_values($out);
    }
}
