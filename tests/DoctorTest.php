<?php

/**
 * @group doctor
 */
class DoctorTest extends WP_UnitTestCase
{
    private Polyglot_CLI $cli;

    public function set_up(): void
    {
        parent::set_up();
        $this->cli = new Polyglot_CLI();
    }

    /**
     * Run the offline doctor checks and index the rows by name.
     *
     * @return array<string, array{name:string, status:string, detail:string}>
     */
    private function checks(): array
    {
        $method = new ReflectionMethod(Polyglot_CLI::class, 'run_doctor_checks');
        $method->setAccessible(true);
        $by_name = [];
        foreach ($method->invoke($this->cli, true) as $row) {
            $by_name[$row['name']] = $row;
        }

        return $by_name;
    }

    private function make_master(string $status = 'publish'): int
    {
        return self::factory()->post->create([
            'post_type' => 'page',
            'post_status' => $status,
            'post_title' => 'Master',
        ]);
    }

    private function make_shadow(int $master_id, string $locale, string $status = 'publish'): int
    {
        $GLOBALS['polyglot_pending_locale'] = $locale;
        $sid = self::factory()->post->create([
            'post_type' => 'page',
            'post_status' => $status,
            'post_title' => 'Shadow '.$locale,
        ]);
        unset($GLOBALS['polyglot_pending_locale']);
        update_post_meta($sid, '_master_id', $master_id);
        update_post_meta($sid, '_locale', $locale);

        return $sid;
    }

    public function testCleanSetupPasses(): void
    {
        $master = $this->make_master();
        $this->make_shadow($master, 'en_IE');

        $checks = $this->checks();
        $this->assertSame('ok', $checks['Locale config']['status']);
        $this->assertSame('ok', $checks['Orphan shadows']['status']);
        $this->assertSame('ok', $checks['Shadow locales']['status']);
        $this->assertSame('ok', $checks['Status parity']['status']);
        $this->assertSame('ok', $checks['Access parity']['status']);
        $this->assertSame('ok', $checks['hreflang uniqueness']['status']);
        // Test locales are all EUR → no conversion needed.
        $this->assertSame('ok', $checks['Exchange rates']['status']);
    }

    public function testOrphanShadowFails(): void
    {
        // _master_id points to a post that does not exist.
        $this->make_shadow(999999, 'en_IE');

        $this->assertSame('fail', $this->checks()['Orphan shadows']['status']);
    }

    public function testPublicShadowOfAProtectedMasterFails(): void
    {
        global $wpdb;
        $master = $this->make_master();
        $this->make_shadow($master, 'en_IE');
        // Bypass the hooks, as a database import would.
        $wpdb->update($wpdb->posts, ['post_password' => 'secret'], ['ID' => $master]);
        clean_post_cache($master);

        $this->assertSame('fail', $this->checks()['Access parity']['status']);
    }

    public function testInvalidShadowLocaleFails(): void
    {
        $master = $this->make_master();
        $this->make_shadow($master, 'xx_XX'); // not in POLYGLOT_LOCALES

        $this->assertSame('fail', $this->checks()['Shadow locales']['status']);
    }

    public function testStatusDriftWarns(): void
    {
        $master = $this->make_master('publish');
        $this->make_shadow($master, 'en_IE', 'draft');

        $this->assertSame('warn', $this->checks()['Status parity']['status']);
    }

    public function testDuplicateHreflangPairFails(): void
    {
        $master = $this->make_master();
        $this->make_shadow($master, 'en_IE');
        $this->make_shadow($master, 'en_IE'); // two EN shadows for one master

        $this->assertSame('fail', $this->checks()['hreflang uniqueness']['status']);
    }

    /**
     * Run the full (non-quick) checks with the HTTP layer mocked and return
     * just the per-locale "Feed …" endpoint rows.
     *
     * @return array<int, array{name:string, status:string, detail:string}>
     */
    private function feed_checks(callable $http): array
    {
        // 3 args: the probed URL is the third. Without it a mock can only see the
        // response, never the request — which is how a hardcoded http:// scheme
        // survived here unnoticed.
        add_filter('pre_http_request', $http, 10, 3);

        try {
            $method = new ReflectionMethod(Polyglot_CLI::class, 'run_doctor_checks');
            $method->setAccessible(true);
            $rows = $method->invoke($this->cli, false);
        } finally {
            remove_filter('pre_http_request', $http);
        }

        return array_values(array_filter($rows, static fn ($r) => str_starts_with($r['name'], 'Feed ')));
    }

    /**
     * The probe must use each locale's real scheme, not a hardcoded one.
     *
     * Regression: it forced http:// with redirection => 0, so on any site that
     * redirects http→https (i.e. every production site) doctor reported its own
     * 301 as a failure — 8 permanent "Feed … HTTP 301" rows on a healthy install,
     * which is how a check stops being read. The mocked HTTP layer here never
     * followed a redirect, so the existing tests couldn't see it.
     */
    public function testFeedProbeUsesTheLocaleScheme(): void
    {
        $urls = [];
        $this->feed_checks(static function ($_pre, $_args, $url) use (&$urls) {
            $urls[] = $url;

            return ['response' => ['code' => 200], 'body' => '<?xml version="1.0"?><rss><channel><item/></channel></rss>'];
        });

        $this->assertNotEmpty($urls);
        foreach ($urls as $url) {
            $authority = wp_parse_url($url, \PHP_URL_HOST) ?? '';
            $expected = str_starts_with(polyglot_authority_to_url($authority), 'https://') ? 'https' : 'http';
            $this->assertSame($expected, wp_parse_url($url, \PHP_URL_SCHEME), "Wrong scheme probed for {$authority}: {$url}");
        }
    }

    public function testFeedEndpointOkOn200Xml(): void
    {
        $feed = $this->feed_checks(static fn () => [
            'response' => ['code' => 200],
            'body' => '<?xml version="1.0"?><rss><channel><item/></channel></rss>',
        ]);

        $this->assertNotEmpty($feed);
        $this->assertSame('ok', $feed[0]['status']);
    }

    public function testFeedEndpointFailsOnNon200(): void
    {
        $feed = $this->feed_checks(static fn () => ['response' => ['code' => 404], 'body' => '']);

        $this->assertNotEmpty($feed);
        $this->assertSame('fail', $feed[0]['status']);
    }

    public function testFeedEndpointWarnsWhenUnreachable(): void
    {
        $feed = $this->feed_checks(static fn () => new WP_Error('http_request_failed', 'connection refused'));

        $this->assertNotEmpty($feed);
        $this->assertSame('warn', $feed[0]['status']);
    }

    /**
     * Run doctor_check_fx() with a forced non-base target currency and return
     * its rows indexed by name. The test config is all-EUR, so the filter is
     * what lets the failure/freshness branches be exercised at all.
     *
     * @return array<string, array{name:string, status:string, detail:string}>
     */
    private function fx_checks(callable $currencies): array
    {
        add_filter('polyglot_fx_target_currencies', $currencies);

        try {
            $method = new ReflectionMethod(Polyglot_CLI::class, 'doctor_check_fx');
            $method->setAccessible(true);
            $rows = $method->invoke($this->cli);
        } finally {
            remove_filter('polyglot_fx_target_currencies', $currencies);
        }

        $by_name = [];
        foreach ($rows as $row) {
            $by_name[$row['name']] = $row;
        }

        return $by_name;
    }

    public function testFxFailsWhenNoRatesStored(): void
    {
        delete_option(POLYGLOT_FX_OPTION);

        $fx = $this->fx_checks(static fn () => ['DKK']);
        $this->assertSame('fail', $fx['Exchange rates']['status']);
    }

    public function testFxCoverageFailsWhenCurrencyMissing(): void
    {
        update_option(POLYGLOT_FX_OPTION, ['rates' => ['EUR' => 1.0], 'updated_at' => gmdate('c')]);

        $fx = $this->fx_checks(static fn () => ['DKK']);
        $this->assertSame('fail', $fx['FX coverage']['status']);
    }

    public function testFxFreshnessWarnsWhenStale(): void
    {
        update_option(POLYGLOT_FX_OPTION, [
            'rates' => ['EUR' => 1.0, 'DKK' => 7.46],
            'updated_at' => gmdate('c', time() - 3 * DAY_IN_SECONDS),
        ]);

        $fx = $this->fx_checks(static fn () => ['DKK']);
        $this->assertSame('ok', $fx['FX coverage']['status']);
        $this->assertSame('warn', $fx['FX freshness']['status']);
    }
}
