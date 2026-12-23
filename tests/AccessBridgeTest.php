<?php

/**
 * A password set on a master must cover its translations (inc/access-bridge.php).
 *
 * @group access
 */
class AccessBridgeTest extends WP_UnitTestCase
{
    private int $master_id;

    private int $shadow_id;

    public function set_up(): void
    {
        parent::set_up();
        $this->master_id = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Master']);
        $this->shadow_id = $this->makeShadow('en_IE');
    }

    private function makeShadow(string $locale, string $password = ''): int
    {
        $GLOBALS['polyglot_pending_locale'] = $locale;
        $id = self::factory()->post->create([
            'post_type' => 'page',
            'post_title' => 'Shadow '.$locale,
            'post_password' => $password,
        ]);
        unset($GLOBALS['polyglot_pending_locale']);
        update_post_meta($id, '_master_id', $this->master_id);
        update_post_meta($id, '_locale', $locale);

        return $id;
    }

    private function protectMaster(string $password): void
    {
        wp_update_post(['ID' => $this->master_id, 'post_password' => $password]);
    }

    public function testProtectingTheMasterProtectsItsShadows(): void
    {
        $this->protectMaster('secret');

        $this->assertTrue(post_password_required($this->shadow_id));
    }

    public function testChangingThenRemovingThePasswordReachesTheShadows(): void
    {
        $this->protectMaster('secret');
        $this->protectMaster('other');
        $this->assertSame('other', get_post($this->shadow_id)->post_password);

        $this->protectMaster('');
        $this->assertFalse(post_password_required($this->shadow_id));
    }

    public function testShadowKeepsItsOwnPassword(): void
    {
        wp_update_post(['ID' => $this->shadow_id, 'post_password' => 'own']);

        $this->protectMaster('secret');
        $this->protectMaster('');

        $this->assertSame('own', get_post($this->shadow_id)->post_password);
    }

    public function testShadowCreatedAfterwardsIsProtected(): void
    {
        $this->protectMaster('secret');

        $this->assertTrue(post_password_required($this->makeShadow('de_DE')));
        $this->assertSame('own', get_post($this->makeShadow('es_ES', 'own'))->post_password);
    }

    public function testOtherPostsAndOtherEditsAreLeftAlone(): void
    {
        $unrelated = self::factory()->post->create(['post_type' => 'page']);
        $this->protectMaster('secret');
        wp_update_post(['ID' => $this->master_id, 'post_title' => 'New title']);

        $this->assertFalse(post_password_required($unrelated));
        $this->assertSame('secret', get_post($this->shadow_id)->post_password);
    }

    public function testShadowIsNotFlaggedAsEditedByHand(): void
    {
        $before = get_post($this->shadow_id);
        $this->protectMaster('secret');
        $after = get_post($this->shadow_id);

        $this->assertSame('', get_post_meta($this->shadow_id, '_translation_mode', true));
        $this->assertSame($before->post_modified, $after->post_modified);
        $this->assertSame($before->post_content, $after->post_content);
    }

    public function testEveryExistingShadowReceivesThePassword(): void
    {
        $other = $this->makeShadow('de_DE');

        $this->protectMaster('secret');

        $this->assertSame('secret', get_post($this->shadow_id)->post_password);
        $this->assertSame('secret', get_post($other)->post_password);
    }

    public function testUnusableMasterIdInheritsNothing(): void
    {
        // get_post(0) would return this protected current post.
        $GLOBALS['post'] = self::factory()->post->create_and_get(['post_password' => 'secret']);

        foreach (['', '0', 'abc', '999999'] as $master_id) {
            $id = self::factory()->post->create(['post_type' => 'page']);
            add_post_meta($id, '_master_id', $master_id);

            $this->assertSame('', get_post($id)->post_password, "_master_id '$master_id'");
        }
    }

    public function testOnlyLiveShadowsMorePublicThanTheirMasterAreExposed(): void
    {
        global $wpdb;
        $trashed = $this->makeShadow('de_DE');
        wp_trash_post($trashed);
        $this->makeShadow('es_ES', 'own');
        // Bypass the hooks, as a database import would.
        $wpdb->update($wpdb->posts, ['post_password' => 'secret'], ['ID' => $this->master_id]);
        clean_post_cache($this->master_id);

        $this->assertSame([$this->shadow_id], polyglot_exposed_shadow_ids());
    }
}
