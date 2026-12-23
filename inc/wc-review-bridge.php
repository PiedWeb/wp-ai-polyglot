<?php

if (! defined('ABSPATH')) {
    exit;
}

// ============================================================
// REVIEW BRIDGE — Shadow delegates reviews to Master
// ============================================================

add_filter('woocommerce_product_get_review_count', 'polyglot_virtual_review_count', 10, 2);
add_filter('woocommerce_product_get_average_rating', 'polyglot_virtual_average_rating', 10, 2);
add_filter('woocommerce_product_get_rating_counts', 'polyglot_virtual_rating_counts', 10, 2);

add_action('woocommerce_before_product_object_save', 'polyglot_save_original_review_totals');

function polyglot_save_original_review_totals(WC_Product $product): void
{
    // WooCommerce sums every translated rating but divides by the filtered,
    // single-language count. Persist one vote per original across all languages.
    if (! $product->get_id() || ! array_intersect(['rating_counts', 'average_rating', 'review_count'], array_keys($product->get_changes()))) {
        return;
    }

    $counts = polyglot_review_histogram($product->get_id(), null);
    $product->set_review_count(array_sum($counts));
    unset($counts[0]);
    $product->set_rating_counts($counts);
    $product->set_average_rating(polyglot_average_rating($counts));
}

// During wp_insert_comment(), WordPress recounts before the translation
// metadata is attached. Refresh the totals once it is marked as a translation.
add_action('added_comment_meta', static function (int $meta_id, int $comment_id, string $key): void {
    if ('_master_comment_id' !== $key || ! class_exists('WC_Comments')) {
        return;
    }

    $comment = get_comment($comment_id);
    if ($comment && '1' === $comment->comment_approved && 'product' === get_post_type((int) $comment->comment_post_ID)) {
        WC_Comments::clear_transients((int) $comment->comment_post_ID);
    }
}, 10, 3);

function polyglot_virtual_review_count(mixed $value, WC_Product $product): int
{
    $master = polyglot_get_master($product);

    return polyglot_count_locale_reviews($master instanceof WC_Product ? $master->get_id() : $product->get_id());
}

function polyglot_count_locale_reviews(int $post_id): int
{
    return array_sum(polyglot_review_histogram($post_id, polyglot_get_current_locale()));
}

function polyglot_virtual_average_rating(mixed $value, WC_Product $product): float
{
    return polyglot_average_rating(polyglot_virtual_rating_counts(null, $product));
}

/** @param array<int, int> $counts */
function polyglot_average_rating(array $counts): float
{
    $sum = 0;
    foreach ($counts as $star => $count) {
        $sum += $star * $count;
    }

    return $counts ? round($sum / array_sum($counts), 2) : 0.0;
}

/** @return array<int, int> */
function polyglot_virtual_rating_counts(mixed $value, WC_Product $product): array
{
    $master = polyglot_get_master($product);

    return polyglot_locale_rating_counts($master instanceof WC_Product ? $master->get_id() : $product->get_id());
}

/** @return array<int, int> */
function polyglot_locale_rating_counts(int $post_id): array
{
    $counts = polyglot_review_histogram($post_id, polyglot_get_current_locale());
    unset($counts[0]);

    return $counts;
}

/**
 * Bucket zero counts reviews without a rating. A null locale selects originals
 * for WooCommerce storage, including reviews not yet tagged with a locale.
 *
 * @return array<int, int>
 */
function polyglot_review_histogram(int $post_id, ?string $locale): array
{
    if (null === $locale) {
        return polyglot_query_review_histograms([$post_id], null)[$post_id];
    }

    $cached = wp_cache_get(polyglot_review_histogram_key($post_id, $locale), 'polyglot');
    if (! is_array($cached)) {
        polyglot_prime_review_histograms([$post_id], $locale);
        $cached = wp_cache_get(polyglot_review_histogram_key($post_id, $locale), 'polyglot');
    }

    $counts = [];
    foreach (is_array($cached) ? $cached : [] as $star => $count) {
        if (is_int($star) && is_int($count) && $count > 0) {
            $counts[$star] = $count;
        }
    }

    return $counts;
}

/**
 * Load the ratings of a whole product list in one query.
 *
 * @param int[] $post_ids Master product IDs
 */
function polyglot_prime_review_histograms(array $post_ids, string $locale): void
{
    $missing = array_filter(
        array_unique($post_ids),
        static fn (int $post_id): bool => ! is_array(wp_cache_get(polyglot_review_histogram_key($post_id, $locale), 'polyglot'))
    );
    foreach (polyglot_query_review_histograms($missing, $locale) as $post_id => $counts) {
        wp_cache_set(polyglot_review_histogram_key($post_id, $locale), $counts, 'polyglot', 1800);
    }
}

function polyglot_review_histogram_key(int $post_id, string $locale): string
{
    return "ratings|{$post_id}|{$locale}|".md5(wp_cache_get_last_changed('comment'));
}

/**
 * @param int[] $post_ids
 *
 * @return array<int, array<int, int>> Post ID => star => count, with an entry for every requested post
 */
function polyglot_query_review_histograms(array $post_ids, ?string $locale): array
{
    /** @var wpdb $wpdb */
    global $wpdb;

    if (! $post_ids) {
        return [];
    }

    $histograms = array_fill_keys($post_ids, []);
    $scope = null === $locale ? 'pcm_master.comment_id IS NULL' : polyglot_review_locale_condition($locale);
    $targets = implode(',', array_map('intval', $post_ids));

    /** @var list<object{post_id: int|string, rating: int|string|null, cnt: int|string}> $rows */
    $rows = $wpdb->get_results(
        "SELECT c.comment_post_ID AS post_id, cm_rating.meta_value AS rating, COUNT(*) AS cnt
         FROM {$wpdb->comments} c
         LEFT JOIN {$wpdb->commentmeta} cm_rating ON (c.comment_ID = cm_rating.comment_id AND cm_rating.meta_key = 'rating')
         LEFT JOIN {$wpdb->commentmeta} pcm_source ON (c.comment_ID = pcm_source.comment_id AND pcm_source.meta_key = '_source_locale')
         LEFT JOIN {$wpdb->commentmeta} pcm_master ON (c.comment_ID = pcm_master.comment_id AND pcm_master.meta_key = '_master_comment_id')
         LEFT JOIN {$wpdb->commentmeta} pcm_locale ON (c.comment_ID = pcm_locale.comment_id AND pcm_locale.meta_key = '_locale')
         WHERE c.comment_post_ID IN ({$targets})
           AND c.comment_parent = 0
           AND c.comment_approved = '1'
           AND c.comment_type IN ('review', '', 'comment')
           AND {$scope}
         GROUP BY c.comment_post_ID, cm_rating.meta_value"
    );

    foreach ($rows as $row) {
        $star = (int) $row->rating;
        if ($star < 1 || $star > 5) {
            $star = 0;
        }
        $histograms[(int) $row->post_id][$star] = ($histograms[(int) $row->post_id][$star] ?? 0) + (int) $row->cnt;
    }

    return $histograms;
}

function polyglot_review_product_id(mixed $id): int
{
    $id = filter_var($id, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    return $id && 'product' === get_post_type($id) ? $id : 0;
}

function polyglot_review_master_id(int $id): int
{
    $master_id = get_post_meta($id, '_master_id', true);

    return is_numeric($master_id) && $master_id > 0 ? (int) $master_id : $id;
}

add_filter('preprocess_comment', 'polyglot_redirect_review_submission');

/**
 * @param array<string, mixed> $commentdata
 *
 * @return array<string, mixed>
 */
function polyglot_redirect_review_submission(array $commentdata): array
{
    $post_id = polyglot_review_product_id($commentdata['comment_post_ID'] ?? 0);
    if ($post_id) {
        $commentdata['comment_post_ID'] = polyglot_review_master_id($post_id);
    }

    return $commentdata;
}

add_action('comment_post', 'polyglot_tag_review_source_locale', 10, 2);

function polyglot_tag_review_source_locale(int $comment_id, mixed $comment_approved): void
{
    $comment = get_comment($comment_id);
    if (! $comment || 'product' !== get_post_type((int) $comment->comment_post_ID)) {
        return;
    }

    // Only tag original reviews (not shadow translations)
    if (get_comment_meta($comment_id, '_master_comment_id', true)) {
        return;
    }

    update_comment_meta($comment_id, '_source_locale', polyglot_get_current_locale());
}

function polyglot_is_store_review_query(WP_Comment_Query $query): bool
{
    $domain = $query->query_vars['cache_domain'] ?? '';

    return is_string($domain) && str_starts_with($domain, 'wc_store_api_product_reviews_');
}

add_action('pre_get_comments', 'polyglot_scope_review_query');

function polyglot_scope_review_query(WP_Comment_Query $query): void
{
    $args = &$query->query_vars;
    $store = polyglot_is_store_review_query($query);
    if (! $store && ! polyglot_review_product_id($args['post_id'] ?? 0)) {
        return;
    }

    // WP_Comment_Query looks up its cached IDs before comments_clauses runs.
    $domain = $args['cache_domain'] ?? 'core';
    $args['cache_domain'] = (is_string($domain) ? $domain : 'core').'|'.polyglot_get_current_locale();
    $requested = $args['post__in'] ?? [];
    if ($store && $requested && (is_array($requested) || is_string($requested))) {
        $args['post__in'] = array_unique(array_map('polyglot_review_master_id', wp_parse_id_list($requested)));
    }
}

// WooCommerce builds each Store API link and title from comment_post_ID.
// Project onto the localized product only for the response, never in the cache.
add_filter('the_comments', 'polyglot_store_review_products', 10, 2);

/**
 * @param WP_Comment[] $comments
 *
 * @return WP_Comment[]
 */
function polyglot_store_review_products(array $comments, WP_Comment_Query $query): array
{
    if (! $comments || polyglot_is_master() || ! polyglot_is_store_review_query($query)) {
        return $comments;
    }

    $ids = wp_parse_id_list(wp_list_pluck($comments, 'comment_post_ID'));
    $shadows = polyglot_find_shadow_ids($ids, polyglot_get_current_locale());
    foreach ($comments as $index => $comment) {
        $shadow_id = $shadows[$comment->comment_post_ID] ?? null;
        if ($shadow_id && 'publish' === get_post_status($shadow_id)) {
            $comments[$index] = clone $comment;
            $comments[$index]->comment_post_ID = (string) $shadow_id;
        }
    }

    return $comments;
}

add_filter('comments_clauses', 'polyglot_virtual_review_comments_clauses', 10, 2);

/**
 * @param array<string, string> $clauses
 *
 * @return array<string, string>
 */
function polyglot_virtual_review_comments_clauses(array $clauses, WP_Comment_Query $query): array
{
    $post_id = polyglot_review_product_id($query->query_vars['post_id'] ?? 0);
    if ($post_id) {
        $master_id = polyglot_review_master_id($post_id);
        if ($master_id !== $post_id) {
            $clauses['where'] = (string) preg_replace('/comment_post_ID\s*=\s*\d+/', 'comment_post_ID = '.$master_id, $clauses['where']);
        }
    } elseif (! polyglot_is_store_review_query($query)) {
        return $clauses;
    }

    /** @var wpdb $wpdb */
    global $wpdb;
    $clauses['join'] .= " LEFT JOIN {$wpdb->commentmeta} AS pcm_source ON ({$wpdb->comments}.comment_ID = pcm_source.comment_id AND pcm_source.meta_key = '_source_locale')";
    $clauses['join'] .= " LEFT JOIN {$wpdb->commentmeta} AS pcm_master ON ({$wpdb->comments}.comment_ID = pcm_master.comment_id AND pcm_master.meta_key = '_master_comment_id')";
    $clauses['join'] .= " LEFT JOIN {$wpdb->commentmeta} AS pcm_locale ON ({$wpdb->comments}.comment_ID = pcm_locale.comment_id AND pcm_locale.meta_key = '_locale')";
    $clauses['where'] .= ' AND '.polyglot_review_locale_condition(polyglot_get_current_locale());

    return $clauses;
}

function polyglot_review_locale_condition(string $locale): string
{
    /** @var wpdb $wpdb */
    global $wpdb;

    return $wpdb->prepare(
        '((pcm_source.meta_value = %s AND pcm_master.comment_id IS NULL)
        OR (pcm_locale.meta_value = %s AND pcm_master.comment_id IS NOT NULL))',
        $locale,
        $locale
    ) ?? '1=0';
}
