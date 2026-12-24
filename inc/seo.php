<?php

if (! defined('ABSPATH')) {
    exit;
}

// ============================================================
// SEO — Automatic hreflang tags (all locales)
// ============================================================

/**
 * Resolve translated paths for the current page context.
 *
 * @return array<string, string> Map of authority => path
 */
function polyglot_get_locale_paths(): array
{
    if (is_front_page()) {
        $context = 'front';
    } elseif (is_singular()) {
        $context = 'post_'.get_queried_object_id();
    } elseif (is_category() || is_tag() || is_tax()) {
        $context = 'term_'.get_queried_object_id();
    } else {
        $context = 'none';
    }

    if ('none' !== $context) {
        $wp_cached = wp_cache_get("hreflang|{$context}", 'polyglot');
        if (is_array($wp_cached)) {
            $cached_paths = [];
            foreach ($wp_cached as $authority => $path) {
                if (! is_string($authority) || ! is_string($path)) {
                    break;
                }
                $cached_paths[$authority] = $path;
            }
            if (count($cached_paths) === count($wp_cached)) {
                return $cached_paths;
            }
        }
    }

    $paths = [];

    // --- HOMEPAGE ---
    if (is_front_page()) {
        foreach (POLYGLOT_LOCALES as $authority => $cfg) {
            $paths[$authority] = '/';
        }

        wp_cache_set("hreflang|{$context}", $paths, 'polyglot', 3600);

        return $paths;
    }

    // Pre-build locale-to-authority map
    $locale_to_authority = [];
    foreach (POLYGLOT_LOCALES as $authority => $cfg) {
        $locale_to_authority[$cfg['locale']] = $authority;
    }

    // --- SINGLE POSTS / PAGES / PRODUCTS ---
    if (is_singular()) {
        global $post, $wpdb;
        $master_id = get_post_meta($post->ID, '_master_id', true);
        $real_master_id = $master_id ? (int) $master_id : $post->ID;

        // Master path
        $master_authority = polyglot_get_master_authority();
        $paths[$master_authority] = wp_parse_url(get_permalink($real_master_id), \PHP_URL_PATH);

        // All shadows for this master
        /** @var list<object{post_id: string, locale: string}> $shadows */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Result contributes to the cached hreflang map below.
        $shadows = $wpdb->get_results($wpdb->prepare(
            "SELECT pm1.post_id, pm2.meta_value AS locale
             FROM $wpdb->postmeta pm1
             JOIN $wpdb->postmeta pm2 ON pm1.post_id = pm2.post_id AND pm2.meta_key = '_locale'
             WHERE pm1.meta_key = '_master_id' AND pm1.meta_value = %d",
            $real_master_id
        ));

        _prime_post_caches(array_map(static fn (object $shadow): int => (int) $shadow->post_id, $shadows), false, true);

        foreach ($shadows as $shadow) {
            $authority = $locale_to_authority[$shadow->locale] ?? null;
            if ($authority) {
                $paths[$authority] = wp_parse_url(get_permalink((int) $shadow->post_id), \PHP_URL_PATH);
            }
        }

        wp_cache_set("hreflang|{$context}", $paths, 'polyglot', 3600);

        return $paths;
    }

    // --- CATEGORIES / TAGS ---
    if (is_category() || is_tag() || is_tax()) {
        global $wpdb;
        $term = get_queried_object();
        $term_id = $term->term_id;
        $master_term_id = get_term_meta($term_id, '_master_term_id', true);
        $real_master_term_id = $master_term_id ? (int) $master_term_id : $term_id;

        // Master path
        $master_authority = polyglot_get_master_authority();
        $master_link = get_term_link($real_master_term_id);
        if (! is_wp_error($master_link)) {
            $paths[$master_authority] = wp_parse_url($master_link, \PHP_URL_PATH);
        }

        // All shadow terms
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Result contributes to the cached hreflang map below.
        $shadow_terms = $wpdb->get_results($wpdb->prepare(
            "SELECT tm1.term_id, tm2.meta_value AS locale
             FROM $wpdb->termmeta tm1
             JOIN $wpdb->termmeta tm2 ON tm1.term_id = tm2.term_id AND tm2.meta_key = '_locale'
             WHERE tm1.meta_key = '_master_term_id' AND tm1.meta_value = %d",
            $real_master_term_id
        ));

        foreach ($shadow_terms as $st) {
            $authority = $locale_to_authority[$st->locale] ?? null;
            if ($authority) {
                $link = get_term_link((int) $st->term_id);
                if (! is_wp_error($link)) {
                    $paths[$authority] = wp_parse_url($link, \PHP_URL_PATH);
                }
            }
        }

        wp_cache_set("hreflang|{$context}", $paths, 'polyglot', 3600);

        return $paths;
    }

    wp_cache_set("hreflang|{$context}", [], 'polyglot', 3600);

    return [];
}

add_action('wp_head', 'polyglot_inject_hreflang');

function polyglot_inject_hreflang(): void
{
    $paths = polyglot_get_locale_paths();

    if (count($paths) < 2) {
        return;
    }

    echo "\n<!-- WP-AI-Polyglot Hreflang -->\n";
    foreach ($paths as $authority => $path) {
        $cfg = POLYGLOT_LOCALES[$authority];
        $url = polyglot_authority_to_url($authority).$path;
        echo '<link rel="alternate" hreflang="'.esc_attr($cfg['hreflang']).'" href="'.esc_url($url).'" />'."\n";
    }
    echo "<!-- /WP-AI-Polyglot Hreflang -->\n";
}

// SITEMAP — Locale filtering
// ============================================================

add_filter('pre_handle_404', 'polyglot_sitemap_pre_handle_404', 10, 2);

function polyglot_sitemap_pre_handle_404(mixed $preempt, WP_Query $query): mixed
{
    if (false !== $preempt) {
        return $preempt;
    }

    $sitemap = $query->get('sitemap');
    if (! is_string($sitemap) || '' === $sitemap) {
        return false;
    }

    $server = wp_sitemaps_get_server();
    if (! $server->sitemaps_enabled()) {
        return false;
    }

    // Core renders valid sitemaps later; it will still issue a 404 for empty pages.
    return 'index' === $sitemap || (bool) $server->registry->get_provider($sitemap);
}

add_filter('wp_sitemaps_posts_query_args', 'polyglot_sitemap_posts_filter', 20);

function polyglot_sitemap_posts_filter(array $args): array
{
    // Core's sitemap filter exposes only meta_query for locale restrictions.
    // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
    $locale = polyglot_get_current_locale();
    $is_master = polyglot_is_master();
    $meta_query = $args['meta_query'] ?? [];

    if ($is_master) {
        $meta_query[] = [
            'key' => '_master_id',
            'compare' => 'NOT EXISTS',
        ];
    } else {
        $meta_query[] = [
            'key' => '_locale',
            'value' => $locale,
        ];
    }

    $args['meta_query'] = $meta_query;
    // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query

    return $args;
}

add_filter('wp_sitemaps_taxonomies_query_args', 'polyglot_sitemap_taxonomies_filter', 20);

function polyglot_sitemap_taxonomies_filter(array $args): array
{
    // Core's sitemap filter exposes only meta_query for locale restrictions.
    // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
    $locale = polyglot_get_current_locale();
    $is_master = polyglot_is_master();
    $meta_query = $args['meta_query'] ?? [];

    if ($is_master) {
        $meta_query[] = [
            'relation' => 'OR',
            [
                'key' => '_master_term_id',
                'compare' => 'NOT EXISTS',
            ],
        ];
    } else {
        $meta_query[] = [
            'key' => '_locale',
            'value' => $locale,
        ];
    }

    $args['meta_query'] = $meta_query;
    // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query

    return $args;
}

// ============================================================
// SITEMAP — Hreflang injection via output buffering
// ============================================================

add_action('template_redirect', 'polyglot_sitemap_hreflang_ob_start', 0);

function polyglot_sitemap_hreflang_ob_start(): void
{
    if (! get_query_var('sitemap')) {
        return;
    }

    ob_start('polyglot_sitemap_hreflang_ob_callback');

    // Explicitly close the buffer at shutdown so it never leaks past this request.
    add_action('shutdown', 'polyglot_sitemap_hreflang_ob_end', 0);
}

function polyglot_sitemap_hreflang_ob_end(): void
{
    if (ob_get_level() > 0) {
        ob_end_flush();
    }
}

add_filter('wp_sitemaps_posts_entry', 'polyglot_sitemap_track_entry', 10, 3);

function polyglot_sitemap_track_entry(array $entry, $post, string $post_type): array
{
    global $polyglot_sitemap_url_map;
    if (! isset($polyglot_sitemap_url_map)) {
        $polyglot_sitemap_url_map = [];
    }

    $polyglot_sitemap_url_map[$entry['loc']] = $post->ID;

    return $entry;
}

function polyglot_sitemap_hreflang_ob_callback(string $output): string
{
    global $polyglot_sitemap_url_map;

    $post_ids = is_array($polyglot_sitemap_url_map) ? array_values(array_filter($polyglot_sitemap_url_map, 'is_int')) : [];
    if (! $post_ids || ! str_contains($output, '<urlset')) {
        return $output;
    }

    // Batch-load all translations for tracked post IDs
    global $wpdb;
    $is_master = polyglot_is_master();

    // Determine master IDs
    $master_ids = [];
    // These request-local batch queries avoid N+1 lookups. Placeholder lists are
    // generated internally, all values are prepared, and the maps live for the
    // duration of this sitemap response, so persistent caching is not useful.
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
    if ($is_master) {
        // Posts in the sitemap ARE masters
        $master_ids = $post_ids;
    } else {
        // Posts are shadows — get their master IDs
        $placeholders = implode(',', array_fill(0, count($post_ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_value AS master_id FROM $wpdb->postmeta
             WHERE meta_key = '_master_id' AND post_id IN ($placeholders)",
            ...$post_ids
        ));
        foreach ($rows as $row) {
            $master_ids[(int) $row->post_id] = (int) $row->master_id;
        }
    }

    if (empty($master_ids)) {
        return $output;
    }

    // Get all master IDs as a flat list
    $all_master_ids = $is_master ? $master_ids : array_values($master_ids);
    $all_master_ids = array_unique($all_master_ids);
    $placeholders = implode(',', array_fill(0, count($all_master_ids), '%d'));

    // Fetch all shadows for these masters
    $shadows = $wpdb->get_results($wpdb->prepare(
        "SELECT pm1.post_id, pm1.meta_value AS master_id, pm2.meta_value AS locale
         FROM $wpdb->postmeta pm1
         JOIN $wpdb->postmeta pm2 ON pm1.post_id = pm2.post_id AND pm2.meta_key = '_locale'
         WHERE pm1.meta_key = '_master_id' AND pm1.meta_value IN ($placeholders)",
        ...$all_master_ids
    ));

    // Build map: master_id => [ locale => shadow_post_id ]
    $shadow_map = [];
    foreach ($shadows as $s) {
        $shadow_map[(int) $s->master_id][$s->locale] = (int) $s->post_id;
    }

    // Batch-load custom_permalink + post_name for all involved post IDs
    $all_post_ids = $all_master_ids;
    foreach ($shadow_map as $shadow_locales) {
        foreach ($shadow_locales as $sid) {
            $all_post_ids[] = $sid;
        }
    }
    $all_post_ids = array_unique($all_post_ids);

    $cp_placeholders = implode(',', array_fill(0, count($all_post_ids), '%d'));
    $cp_rows = $wpdb->get_results($wpdb->prepare(
        "SELECT post_id, meta_value FROM $wpdb->postmeta
         WHERE meta_key = 'custom_permalink' AND post_id IN ($cp_placeholders)",
        ...$all_post_ids
    ));
    $cp_map = [];
    foreach ($cp_rows as $row) {
        $cp_map[(int) $row->post_id] = trim($row->meta_value, '/');
    }

    // Also batch-load post_name as fallback
    $pn_rows = $wpdb->get_results($wpdb->prepare(
        "SELECT ID, post_name FROM $wpdb->posts WHERE ID IN ($cp_placeholders)",
        ...$all_post_ids
    ));
    $pn_map = [];
    foreach ($pn_rows as $row) {
        $pn_map[(int) $row->ID] = $row->post_name;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

    // Pre-build locale-to-authority map
    $locale_to_authority = [];
    foreach (POLYGLOT_LOCALES as $authority => $cfg) {
        $locale_to_authority[$cfg['locale']] = $authority;
    }

    // Build hreflang entries per URL
    $hreflang_map = []; // url => [ [hreflang, href], ... ]
    $master_authority = polyglot_get_master_authority();

    foreach ($polyglot_sitemap_url_map as $url => $post_id) {
        $real_master_id = $is_master ? $post_id : ($master_ids[$post_id] ?? null);
        if (! $real_master_id) {
            continue;
        }

        $links = [];

        // Master link — use batch-loaded slug instead of get_permalink()
        $master_slug = $cp_map[$real_master_id] ?? $pn_map[$real_master_id] ?? null;
        if ($master_slug) {
            $master_path = '/'.$master_slug;
            $master_cfg = POLYGLOT_LOCALES[$master_authority];
            $links[] = [
                'hreflang' => $master_cfg['hreflang'],
                'href' => polyglot_authority_to_url($master_authority).$master_path,
            ];
        }

        // Shadow links
        if (isset($shadow_map[$real_master_id])) {
            foreach ($shadow_map[$real_master_id] as $locale => $shadow_id) {
                $authority = $locale_to_authority[$locale] ?? null;
                if (! $authority) {
                    continue;
                }
                $shadow_slug = $cp_map[$shadow_id] ?? $pn_map[$shadow_id] ?? null;
                if ($shadow_slug) {
                    $links[] = [
                        'hreflang' => POLYGLOT_LOCALES[$authority]['hreflang'],
                        'href' => polyglot_authority_to_url($authority).'/'.$shadow_slug,
                    ];
                }
            }
        }

        // Only add hreflang if there are at least 2 locales (master + 1 shadow)
        if (count($links) > 1) {
            $hreflang_map[$url] = $links;
        }
    }

    if (empty($hreflang_map)) {
        return $output;
    }

    // Add xmlns:xhtml to <urlset>
    $output = str_replace(
        '<urlset',
        '<urlset xmlns:xhtml="http://www.w3.org/1999/xhtml"',
        $output
    );

    // Inject <xhtml:link> elements after each <loc>
    foreach ($hreflang_map as $url => $links) {
        $xhtml_links = '';
        foreach ($links as $link) {
            $xhtml_links .= "\t\t".'<xhtml:link rel="alternate" hreflang="'
                .esc_attr($link['hreflang']).'" href="'
                .esc_url($link['href']).'" />'."\n";
        }

        $output = str_replace(
            '<loc>'.$url.'</loc>',
            '<loc>'.$url.'</loc>'."\n".$xhtml_links,
            $output
        );
    }

    // Reset the global map
    $polyglot_sitemap_url_map = [];

    return $output;
}
