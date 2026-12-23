<?php

/** The language bar ships its script and style inline, without extra requests. */
class LanguageBarTest extends WP_UnitTestCase
{
    public function tear_down(): void
    {
        unset($_SERVER['HTTP_HOST'], $GLOBALS['wp_styles']);
        parent::tear_down();
    }

    public function testStyleAndScriptAreInline(): void
    {
        $_SERVER['HTTP_HOST'] = 'master.test';
        $GLOBALS['wp_styles'] = new WP_Styles();

        polyglot_enqueue_bar_assets();
        ob_start();
        wp_print_styles('polyglot-bar');
        $style = (string) ob_get_clean();
        ob_start();
        polyglot_language_switcher_bar();
        $bar = (string) ob_get_clean();

        $this->assertStringContainsString(trim((string) file_get_contents(POLYGLOT_PLUGIN_DIR.'assets/polyglot-bar.css')), $style);
        $this->assertStringNotContainsString('<link', $style);
        $this->assertStringContainsString('id="polyglot-bar-js"', $bar);
        $this->assertStringContainsString(trim((string) file_get_contents(POLYGLOT_PLUGIN_DIR.'assets/polyglot-bar.js')), $bar);
        $this->assertStringNotContainsString('polyglot-bar.js', $bar);
    }
}
