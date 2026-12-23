<?php

if (! defined('ABSPATH')) {
    exit;
}

// ============================================================
// ACCESS BRIDGE — Protecting or hiding a master covers its shadows
// ============================================================
//
// A shadow is its own post: without this, a master protected by a password or
// withdrawn from the catalog stays public, and purchasable, on every shadow
// domain. The state is copied rather than virtualized because core and
// WooCommerce read it in SQL (search, sitemap, shop grids).
//
// Only changes are copied, so a shadow protected or hidden on its own stays so.

const POLYGLOT_HIDDEN_TERMS = ['exclude-from-catalog', 'exclude-from-search'];

/** Terms a shadow received from its master, the only ones to lift with the master's. */
const POLYGLOT_INHERITED_HIDDEN_META = '_polyglot_inherited_hidden';

add_action('post_updated', 'polyglot_propagate_password', 10, 3);
add_action('set_object_terms', 'polyglot_propagate_visibility', 10, 6);
add_action('added_post_meta', 'polyglot_restrict_linked_shadow', 10, 3);
add_action('updated_post_meta', 'polyglot_restrict_linked_shadow', 10, 3);

function polyglot_propagate_password(int $post_id, WP_Post $after, WP_Post $before): void
{
    if ($after->post_password === $before->post_password) {
        return;
    }

    foreach (polyglot_all_shadow_ids($post_id) as $shadow_id) {
        $shadow = get_post($shadow_id);
        if ($shadow && $shadow->post_password === $before->post_password) {
            polyglot_set_password($shadow_id, $after->post_password);
        }
    }
}

/**
 * @param array<int|string> $terms
 * @param int[]             $tt_ids
 * @param int[]             $old_tt_ids
 */
function polyglot_propagate_visibility(int $object_id, array $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids): void
{
    if ('product_visibility' !== $taxonomy) {
        return;
    }

    $added = $removed = [];
    foreach (POLYGLOT_HIDDEN_TERMS as $slug) {
        $term = get_term_by('slug', $slug, 'product_visibility');
        if (! $term instanceof WP_Term) {
            continue;
        }
        // Loose comparison: core passes these IDs as strings or integers.
        $is_set = in_array($term->term_taxonomy_id, $tt_ids);
        $was_set = in_array($term->term_taxonomy_id, $old_tt_ids);
        if ($is_set && ! $was_set) {
            $added[] = $slug;
        } elseif ($was_set && ! $is_set) {
            $removed[] = $slug;
        }
    }
    if (! $added && ! $removed) {
        return;
    }

    foreach (polyglot_all_shadow_ids($object_id) as $shadow_id) {
        polyglot_hide_shadow($shadow_id, $added);
        polyglot_unhide_shadow($shadow_id, $removed);
    }
}

/** @param string[] $slugs */
function polyglot_hide_shadow(int $shadow_id, array $slugs): void
{
    $missing = array_filter($slugs, static fn (string $slug): bool => ! has_term($slug, 'product_visibility', $shadow_id));
    if ($missing) {
        wp_add_object_terms($shadow_id, $missing, 'product_visibility');
        update_post_meta($shadow_id, POLYGLOT_INHERITED_HIDDEN_META, [...polyglot_inherited_hidden_terms($shadow_id), ...$missing]);
    }
}

/** @param string[] $slugs */
function polyglot_unhide_shadow(int $shadow_id, array $slugs): void
{
    $inherited = polyglot_inherited_hidden_terms($shadow_id);
    $lifted = array_intersect($slugs, $inherited);
    if ($lifted) {
        wp_remove_object_terms($shadow_id, $lifted, 'product_visibility');
        update_post_meta($shadow_id, POLYGLOT_INHERITED_HIDDEN_META, array_values(array_diff($inherited, $lifted)));
    }
}

/** @return string[] */
function polyglot_inherited_hidden_terms(int $shadow_id): array
{
    $terms = get_post_meta($shadow_id, POLYGLOT_INHERITED_HIDDEN_META, true);

    return is_array($terms) ? array_filter($terms, 'is_string') : [];
}

/** Whatever creates the shadow (translate, write, import, admin), it receives this meta. */
function polyglot_restrict_linked_shadow(int $meta_id, int $post_id, string $meta_key): void
{
    if ('_master_id' === $meta_key) {
        polyglot_restrict_shadow($post_id);
    }
}

/** Give a shadow the restrictions of its master that it lacks. Never lifts one. */
function polyglot_restrict_shadow(int $shadow_id): void
{
    $master = polyglot_master_of($shadow_id);
    if (! $master) {
        return;
    }

    if (polyglot_lacks_password($shadow_id, $master)) {
        polyglot_set_password($shadow_id, $master->post_password);
    }
    polyglot_hide_shadow($shadow_id, polyglot_missing_hidden_terms($shadow_id, $master));
}

/** @return int[] Shadows more public than their master, e.g. after a database import */
function polyglot_exposed_shadow_ids(): array
{
    /** @var wpdb $wpdb */
    global $wpdb;
    /** @var list<string> $shadow_ids */
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Health check, must read the live state.
    $shadow_ids = $wpdb->get_col(
        "SELECT p.ID FROM $wpdb->posts p
         JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '_master_id'
         WHERE p.post_status NOT IN ('trash', 'auto-draft')"
    );

    return array_values(array_filter(array_map('intval', $shadow_ids), static function (int $shadow_id): bool {
        $master = polyglot_master_of($shadow_id);

        return $master
            && (polyglot_lacks_password($shadow_id, $master) || polyglot_missing_hidden_terms($shadow_id, $master));
    }));
}

function polyglot_lacks_password(int $shadow_id, WP_Post $master): bool
{
    return '' !== $master->post_password && '' === get_post_field('post_password', $shadow_id, 'raw');
}

/** @return string[] */
function polyglot_missing_hidden_terms(int $shadow_id, WP_Post $master): array
{
    if ('product' !== $master->post_type || ! taxonomy_exists('product_visibility')) {
        return [];
    }

    return array_values(array_filter(
        POLYGLOT_HIDDEN_TERMS,
        static fn (string $slug): bool => has_term($slug, 'product_visibility', $master)
            && ! has_term($slug, 'product_visibility', $shadow_id)
    ));
}

/** Not wp_update_post(): it would flag the shadow as edited by hand and filter its HTML. */
function polyglot_set_password(int $post_id, string $password): void
{
    /** @var wpdb $wpdb */
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The cache is cleaned below.
    $wpdb->update($wpdb->posts, ['post_password' => $password], ['ID' => $post_id]);
    clean_post_cache($post_id);
}

function polyglot_master_of(int $shadow_id): ?WP_Post
{
    $master_id = get_post_meta($shadow_id, '_master_id', true);

    // get_post(0) would return the current post.
    return is_numeric($master_id) && $master_id > 0 ? get_post((int) $master_id) : null;
}

/** @return int[] Shadows of a master, all locales */
function polyglot_all_shadow_ids(int $master_id): array
{
    /** @var wpdb $wpdb */
    global $wpdb;

    /** @var list<string> $shadow_ids */
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Runs on edits only.
    $shadow_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_master_id' AND meta_value = %d", // @phpstan-ignore argument.type (the table name is not a literal string)
        $master_id
    ));

    return array_map('intval', $shadow_ids);
}
