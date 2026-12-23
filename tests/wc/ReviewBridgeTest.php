<?php

/** @group wc */
class ReviewBridgeTest extends WP_UnitTestCase
{
    private int $master;

    private int $shadow;

    public function set_up(): void
    {
        parent::set_up();
        $_SERVER['HTTP_HOST'] = 'master.test';
        $product = new WC_Product_Simple();
        $product->set_name('Poutre');
        $this->master = $product->save();
        $translation = new WC_Product_Simple();
        $translation->set_name('Hangboard');
        $translation->update_meta_data('_master_id', $this->master);
        $translation->update_meta_data('_locale', 'en_IE');
        $this->shadow = $translation->save();
    }

    public function tear_down(): void
    {
        $_SERVER['HTTP_HOST'] = 'master.test';
        parent::tear_down();
    }

    private function review(string $locale, int $rating, int $original = 0): int
    {
        $id = self::factory()->comment->create([
            'comment_post_ID' => $this->master,
            'comment_type' => 'review',
            'comment_approved' => 1,
        ]);
        if ($original) {
            update_comment_meta($id, '_master_comment_id', $original);
            update_comment_meta($id, '_locale', $locale);
        } else {
            update_comment_meta($id, '_source_locale', $locale);
        }
        update_comment_meta($id, 'rating', $rating ?: '');

        return $id;
    }

    public function testStoreFiltersBeforePaginationAndLinksToTheLocalProduct(): void
    {
        $fr = $this->review('fr_FR', 5);
        $en = $this->review('en_IE', 5, $fr);
        $args = [
            'type' => 'review',
            'status' => 'approve',
            'cache_domain' => 'wc_store_api_product_reviews_',
            'post_status' => 'publish',
            'number' => 1,
            'no_found_rows' => false,
        ];

        $query = new WP_Comment_Query();
        $reviews = $query->query($args);
        $this->assertSame(1, (int) $query->found_comments);
        $this->assertSame($fr, (int) $reviews[0]->comment_ID);
        $this->assertSame($this->master, (int) $reviews[0]->comment_post_ID);

        $_SERVER['HTTP_HOST'] = 'en.test';
        foreach ([$args, $args + ['post__in' => [$this->shadow]]] as $request) {
            $reviews = get_comments($request);
            $this->assertCount(1, $reviews);
            $this->assertSame($en, (int) $reviews[0]->comment_ID);
            $this->assertSame($this->shadow, (int) $reviews[0]->comment_post_ID);
        }
        $this->assertSame($this->master, (int) get_comment($en)->comment_post_ID);
        $this->assertSame(2, (int) get_comments(['type' => 'review', 'count' => true]));
    }

    public function testProductReviewCacheFollowsTheLocaleAndModeration(): void
    {
        $fr = $this->review('fr_FR', 5);
        $en = $this->review('en_IE', 5, $fr);
        $args = ['post_id' => $this->master, 'status' => 'approve', 'fields' => 'ids'];
        $this->assertEquals([$fr], get_comments($args));
        $_SERVER['HTTP_HOST'] = 'en.test';
        $this->assertEquals([$en], get_comments($args));
        $product = wc_get_product($this->shadow);
        $this->assertSame(1, $product->get_review_count());
        wp_set_comment_status($en, 'hold');
        $this->assertSame(0, $product->get_review_count());
    }

    public function testRecountUsesEachOriginalOnceAndIgnoresMissingRatingsInTheAverage(): void
    {
        $original = $this->review('fr_FR', 5);
        $this->review('en_IE', 5, $original);
        $this->review('en_IE', 3);
        $this->review('fr_FR', 0);
        WC_Comments::clear_transients($this->master);

        $product = wc_get_product($this->master);
        $this->assertSame(3, (int) $product->get_review_count('edit'));
        $this->assertSame(4.0, (float) $product->get_average_rating('edit'));
        $this->assertEquals([3 => 1, 5 => 1], $product->get_rating_counts('edit'));
        $this->assertSame(2, $product->get_review_count());
        $this->assertSame(5.0, (float) $product->get_average_rating());
        $this->assertSame(1, $product->get_rating_count());
    }

    public function testAddingATranslationDoesNotIncreaseTheStoredCount(): void
    {
        $original = $this->review('fr_FR', 5);
        WC_Comments::clear_transients($this->master);
        $this->review('en_IE', 5, $original);

        $product = wc_get_product($this->master);
        $this->assertSame(1, (int) $product->get_review_count('edit'));
        $this->assertSame(5.0, (float) $product->get_average_rating('edit'));
    }

    public function testRecountAfterRemovingTheLastRatingKeepsTheUnratedReview(): void
    {
        $rated = $this->review('fr_FR', 4);
        $this->review('fr_FR', 0);
        wp_set_comment_status($rated, 'hold');

        $product = wc_get_product($this->master);
        $this->assertSame(1, $product->get_review_count());
        $this->assertSame(0, $product->get_rating_count());
        $this->assertSame(0.0, (float) $product->get_average_rating('edit'));
    }

    public function testPrimedHistogramsMatchTheLocaleAndCacheProductsWithoutReviews(): void
    {
        global $wpdb;
        $empty = (new WC_Product_Simple())->save();
        $fr = $this->review('fr_FR', 5);
        $this->review('fr_FR', 3);
        $this->review('en_IE', 4, $fr);
        $expected = ['fr_FR' => [3 => 1, 5 => 1], 'en_IE' => [4 => 1]];

        foreach ($expected as $locale => $counts) {
            wp_cache_flush();
            polyglot_prime_review_histograms([$this->master, $empty], $locale);
            $queries = $wpdb->num_queries;
            $this->assertEquals($counts, polyglot_review_histogram($this->master, $locale), $locale);
            $this->assertSame([], polyglot_review_histogram($empty, $locale));
            $this->assertSame($queries, $wpdb->num_queries, 'Both products must come from the cache.');
        }
    }
}
