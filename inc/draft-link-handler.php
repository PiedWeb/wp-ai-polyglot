<?php

if (! defined('ABSPATH')) {
    exit;
}

// ============================================================
// DRAFT LINK HANDLER
// ============================================================
//
// Resolves internal links in post content at render time:
// if the target post is not in 'publish' status, the <a> is
// replaced with <span data-draft="title">text</span> for public
// visitors. Editors keep the active link so they can navigate.
//
// When the target is published later, no content rewrite is
// needed — resolution happens on every render.
//

/**
 * Split an internal URL into what identifies its target, or null when the URL is
 * external or points to a homepage. The locale comes from the URL host (or from
 * the current domain for relative URLs).
 *
 * @return array{locale: string, master: bool, path: string, slug: string}|null
 */
function polyglot_parse_internal_url(string $url): ?array
{
    $parts = wp_parse_url($url);
    if (! $parts || ! empty($parts['scheme']) && ! in_array($parts['scheme'], ['http', 'https'], true)) {
        return null;
    }

    $host = $parts['host'] ?? '';
    if ($host && ! isset(POLYGLOT_LOCALES[$host])) {
        return null; // External link
    }

    $entry = $host ? POLYGLOT_LOCALES[$host] : polyglot_get_current_entry();
    $path = trim($parts['path'] ?? '', '/');
    if (! $entry || '' === $path) {
        return null;
    }

    // Flat URLs: products and most pages use custom_permalink
    $segments = explode('/', $path);

    return ['locale' => is_string($entry['locale'] ?? null) ? $entry['locale'] : '', 'master' => ! empty($entry['master']), 'path' => $path, 'slug' => end($segments)];
}

/**
 * Resolve internal URLs to post IDs, ignoring post_status, in a fixed number of
 * queries whatever the number of links.
 *
 * @param string[] $urls
 *
 * @return array<string, int> URL => post ID, without the external and unknown URLs
 */
function polyglot_resolve_urls_any_status(array $urls): array
{
    $found = [];
    $pending = [];
    foreach (array_unique($urls) as $url) {
        $target = polyglot_parse_internal_url($url);
        if (! $target) {
            continue;
        }
        $cached = wp_cache_get("draft_resolve|{$target['locale']}|{$target['path']}", 'polyglot');
        if (false === $cached) {
            $pending[$url] = $target;
        } elseif (is_numeric($cached) && $cached > 0) {
            $found[$url] = (int) $cached;
        }
    }
    if (! $pending) {
        return $found;
    }

    $slugs = array_column($pending, 'slug');
    $permalinks = array_unique([...array_column($pending, 'path'), ...$slugs]);
    $candidates = polyglot_find_url_candidates($permalinks, array_unique($slugs));

    foreach ($pending as $url => $target) {
        $post_id = polyglot_match_url_target($target, $candidates);
        wp_cache_set("draft_resolve|{$target['locale']}|{$target['path']}", $post_id, 'polyglot', 300);
        if ($post_id) {
            $found[$url] = $post_id;
        }
    }

    return $found;
}

/**
 * Posts whose custom permalink or, failing that, slug matches one of the values.
 *
 * @param string[] $permalinks
 * @param string[] $slugs
 *
 * @return list<array{id: int, locale: string, master: bool, permalink: string, slug: string}>
 */
function polyglot_find_url_candidates(array $permalinks, array $slugs): array
{
    /** @var wpdb $wpdb */
    global $wpdb;

    $values = [];
    foreach ($permalinks as $permalink) {
        array_push($values, $permalink, $permalink.'/');
    }
    $in = static fn (array $items): string => implode(',', array_fill(0, count($items), '%s'));

    // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only placeholders are interpolated, and the caller caches the result.
    $ids = $wpdb->get_col($wpdb->prepare(
        // @phpstan-ignore argument.type (placeholder lists cannot be a literal string)
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'custom_permalink' AND meta_value IN (".$in($values).')
         UNION '."SELECT ID FROM {$wpdb->posts} WHERE post_name IN (".$in($slugs).") AND post_type IN ('page', 'product', 'post')",
        [...$values, ...$slugs]
    ));
    // phpcs:enable

    $ids = array_map(static fn ($id): int => (int) $id, $ids);
    sort($ids);
    _prime_post_caches($ids, false, true);

    $candidates = [];
    foreach ($ids as $id) {
        $post = get_post($id);
        if (! $post || ! in_array($post->post_type, ['page', 'product', 'post'], true) || in_array($post->post_status, ['auto-draft', 'inherit'], true)) {
            continue;
        }
        $locale = get_post_meta($id, '_locale', true);
        $permalink = get_post_meta($id, 'custom_permalink', true);
        $candidates[] = [
            'id' => $id,
            'locale' => is_string($locale) ? $locale : '',
            'master' => ! metadata_exists('post', $id, '_master_id'),
            'permalink' => is_string($permalink) ? rtrim($permalink, '/') : '',
            'slug' => metadata_exists('post', $id, 'custom_permalink') ? '' : $post->post_name,
        ];
    }

    return $candidates;
}

/**
 * @param array{locale: string, master: bool, path: string, slug: string}                     $target
 * @param list<array{id: int, locale: string, master: bool, permalink: string, slug: string}> $candidates
 */
function polyglot_match_url_target(array $target, array $candidates): int
{
    foreach ($candidates as $candidate) {
        $same_language = $target['master'] ? $candidate['master'] : $candidate['locale'] === $target['locale'];
        if ($same_language && (in_array($candidate['permalink'], [$target['path'], $target['slug']], true) || $candidate['slug'] === $target['slug'])) {
            return $candidate['id'];
        }
    }

    return 0;
}

/**
 * Resolve a URL to a post ID, ignoring post_status.
 *
 * Returns null if the URL is not internal or matches no post.
 */
function polyglot_resolve_url_any_status(string $url): ?int
{
    return polyglot_resolve_urls_any_status([$url])[$url] ?? null;
}

/**
 * Filter post content: hide links to non-published targets from public visitors.
 */
function polyglot_handle_draft_links(string $content): string
{
    if (false === stripos($content, '<a ')) {
        return $content;
    }

    if (is_user_logged_in() && current_user_can('edit_posts')) {
        return $content;
    }

    $hrefs = [];
    $tags = new WP_HTML_Tag_Processor($content);
    while ($tags->next_tag(['tag_name' => 'A'])) {
        $href = $tags->get_attribute('href');
        if (is_string($href) && '' !== $href && ! preg_match('/^(#|mailto:|tel:)/', $href)) {
            $hrefs[] = $href;
        }
    }

    // Rewriting needs a full DOM; most pages have nothing to rewrite.
    $drafts = array_filter(
        polyglot_resolve_urls_any_status($hrefs),
        static fn (int $post_id): bool => 'publish' !== get_post_status($post_id)
    );
    if (! $drafts) {
        return $content;
    }

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML(
        '<?xml encoding="UTF-8"?><div id="polyglot-wrap">'.$content.'</div>',
        \LIBXML_HTML_NOIMPLIED | \LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();

    foreach (iterator_to_array($dom->getElementsByTagName('a')) as $link) {
        $post_id = $drafts[$link->getAttribute('href')] ?? null;
        if (! $post_id || ! $link->parentNode) {
            continue;
        }

        // Replace <a> with <span data-draft="{title}">{children}</span>
        $span = $dom->createElement('span');
        $span->setAttribute('data-draft', get_the_title($post_id));
        $span->setAttribute('data-status', (string) get_post_status($post_id));
        while ($link->firstChild) {
            $span->appendChild($link->firstChild);
        }
        $link->parentNode->replaceChild($span, $link);
    }

    $wrap = $dom->getElementById('polyglot-wrap');
    if (! $wrap) {
        return $content;
    }
    $out = '';
    foreach ($wrap->childNodes as $child) {
        $out .= $dom->saveHTML($child);
    }

    return $out;
}
add_filter('the_content', 'polyglot_handle_draft_links', 20);
