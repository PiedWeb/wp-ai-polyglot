<?php

/**
 * Withdrawing or protecting a master product covers its translations
 * (inc/access-bridge.php): on the shadow domains it stayed visible and
 * purchasable without any password.
 *
 * @group wc
 */
class AccessBridgeWcTest extends WP_UnitTestCase
{
    private WC_Product_Simple $master;

    private int $shadow_id;

    public function set_up(): void
    {
        parent::set_up();
        $this->master = new WC_Product_Simple();
        $this->master->set_name('Varappe');
        $this->master->set_regular_price('144');
        $this->master->save();
        $this->shadow_id = $this->makeShadow('en_IE');
    }

    public function tear_down(): void
    {
        wc_clear_notices();
        parent::tear_down();
    }

    /** Same path as `wp polyglot translate`: outside WooCommerce's CRUD. */
    private function makeShadow(string $locale): int
    {
        $id = wp_insert_post(['post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Varappe '.$locale]);
        update_post_meta($id, '_master_id', $this->master->get_id());
        update_post_meta($id, '_locale', $locale);

        return $id;
    }

    private function setMasterVisibility(string $visibility): void
    {
        $this->master->set_catalog_visibility($visibility);
        $this->master->save();
    }

    private function shadowVisibility(): string
    {
        return wc_get_product($this->shadow_id)->get_catalog_visibility();
    }

    public function testHidingTheMasterHidesItsShadowsAndBack(): void
    {
        $this->setMasterVisibility('hidden');
        $this->assertSame('hidden', $this->shadowVisibility());

        $this->setMasterVisibility('search');
        $this->assertSame('search', $this->shadowVisibility());

        $this->setMasterVisibility('visible');
        $this->assertSame('visible', $this->shadowVisibility());
    }

    public function testShadowCreatedFromAHiddenMasterIsHidden(): void
    {
        $this->setMasterVisibility('hidden');

        $this->assertSame('hidden', wc_get_product($this->makeShadow('de_DE'))->get_catalog_visibility());
    }

    public function testShadowHiddenOnItsOwnSurvivesAStockChangeOnTheMaster(): void
    {
        $shadow = wc_get_product($this->shadow_id);
        $shadow->set_catalog_visibility('hidden');
        $shadow->save();

        $this->master->set_stock_status('outofstock');
        $this->master->save();

        $this->assertSame('hidden', $this->shadowVisibility());
        $this->assertSame('visible', wc_get_product($this->master->get_id())->get_catalog_visibility());
    }

    public function testShadowHiddenOnItsOwnSurvivesTheMasterComingBack(): void
    {
        $shadow = wc_get_product($this->shadow_id);
        $shadow->set_catalog_visibility('search');
        $shadow->save();

        $this->setMasterVisibility('hidden');
        $this->assertSame('hidden', $this->shadowVisibility());

        $this->setMasterVisibility('visible');
        $this->assertSame('search', $this->shadowVisibility());
    }

    public function testShadowMovedToAHiddenMasterIsHidden(): void
    {
        $hidden = new WC_Product_Simple();
        $hidden->set_catalog_visibility('hidden');
        $hidden->save();

        update_post_meta($this->shadow_id, '_master_id', $hidden->get_id());

        $this->assertSame('hidden', $this->shadowVisibility());
    }

    public function testShadowOfAProtectedMasterCannotBeAddedToTheCart(): void
    {
        $add = fn (): bool => (bool) apply_filters('woocommerce_add_to_cart_validation', true, $this->shadow_id, 1);
        $this->assertTrue($add());

        wp_update_post(['ID' => $this->master->get_id(), 'post_password' => 'secret']);

        $this->assertFalse($add());
    }

    public function testRestrictingAnExistingShadowRepairsIt(): void
    {
        $this->setMasterVisibility('hidden');
        wp_remove_object_terms($this->shadow_id, POLYGLOT_HIDDEN_TERMS, 'product_visibility');
        $this->assertSame([$this->shadow_id], polyglot_exposed_shadow_ids());

        polyglot_restrict_shadow($this->shadow_id);

        $this->assertSame('hidden', $this->shadowVisibility());
        $this->assertSame([], polyglot_exposed_shadow_ids());
    }

    public function testShadowCreatedFromAHiddenMasterComesBackWithIt(): void
    {
        $this->setMasterVisibility('hidden');
        $this->shadow_id = $this->makeShadow('de_DE');

        $this->setMasterVisibility('search');
        $this->assertSame('search', $this->shadowVisibility());

        $this->setMasterVisibility('visible');
        $this->assertSame('visible', $this->shadowVisibility());
    }

    public function testOwnSearchExclusionSurvivesPartialChangesOnTheMaster(): void
    {
        $shadow = wc_get_product($this->shadow_id);
        $shadow->set_catalog_visibility('catalog');
        $shadow->save();

        foreach (['hidden', 'search', 'visible'] as $visibility) {
            $this->setMasterVisibility($visibility);
        }

        $this->assertSame('catalog', $this->shadowVisibility());
    }
}
