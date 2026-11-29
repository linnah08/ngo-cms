<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * SESSION_SHARE_SUBDOMAINS: the session cookie shared with the site's own
 * subdomains (session_cookie_domain() in config.php). Off = host-only, as before.
 */
final class SessionCookieDomainTest extends TestCase
{
    public function test_off_means_host_only(): void
    {
        $this->assertSame('', session_cookie_domain('https://example.org', 'example.org', false));
        $this->assertSame('', session_cookie_domain('https://example.org', 'kampaniya.example.org', false));
    }

    public function test_on_shares_with_the_sites_own_subdomains(): void
    {
        $this->assertSame('example.org', session_cookie_domain('https://example.org', 'example.org', true));
        $this->assertSame('example.org', session_cookie_domain('https://example.org', 'kampaniya.example.org', true));
        $this->assertSame('example.org', session_cookie_domain('https://example.org', 'Kampaniya.Example.org:443', true));
        $this->assertSame('example.org', session_cookie_domain('https://www.example.org', 'kampaniya.example.org', true), 'www. is dropped so its siblings share it');
    }

    public function test_never_above_the_sites_own_host_so_public_suffix_hosts_keep_working(): void
    {
        $this->assertSame('ngo.cpanel.site', session_cookie_domain('https://ngo.cpanel.site', 'ngo.cpanel.site', true), 'not cpanel.site, which the browser would refuse');
        $this->assertSame('ngo.github.io', session_cookie_domain('https://ngo.github.io', 'sub.ngo.github.io', true));
        $this->assertSame('example.co.uk', session_cookie_domain('https://www.example.co.uk', 'example.co.uk', true));
    }

    public function test_host_only_whenever_the_browser_would_refuse_the_domain(): void
    {
        $this->assertSame('', session_cookie_domain('http://localhost:8000', 'localhost:8000', true));
        $this->assertSame('', session_cookie_domain('http://127.0.0.1', '127.0.0.1', true));
        $this->assertSame('', session_cookie_domain('https://example.org', 'preview.hosting.net', true), 'a request on another host');
        $this->assertSame('', session_cookie_domain('https://example.org', 'evilexample.org', true), 'not a subdomain, just similar');
        $this->assertSame('', session_cookie_domain('', 'example.org', true));
    }

    public function test_config_uses_it_for_the_session_and_the_admin_bar_only_when_switched_on(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/config.php');
        $this->assertStringContainsString("defined('SESSION_SHARE_SUBDOMAINS') && SESSION_SHARE_SUBDOMAINS === true", $src);
        $this->assertStringContainsString("ini_set('session.cookie_domain', \$_om_cookie_domain)", $src);
        $this->assertMatchesRegularExpression('/function _admin_bar_domain\(\): string \{[^}]*site_session_cookie_domain\(\)/s', $src);
        $this->assertStringContainsString("define('SESSION_SHARE_SUBDOMAINS'", (string) file_get_contents(dirname(__DIR__, 2) . '/site.config.example.php'), 'documented for site owners');
        if (!defined('SESSION_SHARE_SUBDOMAINS')) $this->assertSame('', site_session_cookie_domain(), 'off unless the site says so');
    }

    /*
     * The cookie's NAME. A site that keeps its session to itself needs a name of
     * its own: a parent site that shares its session (oddminds.org sends
     * OMSESSID to every *.oddminds.org) would otherwise hand a subdomain site its
     * cookie too. The browser sends both, PHP reads only the first (the parent's,
     * the older one), and a login on the subdomain silently never sticks.
     */
    public function test_a_site_that_shares_keeps_the_shared_name(): void
    {
        $this->assertSame('OMSESSID', session_cookie_name('https://example.org', true));
        $this->assertSame('OMSESSID', session_cookie_name('https://www.example.org', true));
    }

    public function test_a_host_only_site_never_uses_a_name_a_parent_site_shares(): void
    {
        $child = session_cookie_name('https://lindytop.oddminds.org', false);
        $this->assertNotSame(session_cookie_name('https://oddminds.org', true), $child);
        $this->assertMatchesRegularExpression('/^OMSESSID_[0-9a-f]{8}$/', $child);
        $this->assertNotSame($child, session_cookie_name('https://other.oddminds.org', false), 'sibling sites differ too');
    }

    public function test_a_host_only_name_is_stable_for_the_site(): void
    {
        $this->assertSame(session_cookie_name('https://example.org', false), session_cookie_name('https://Example.org/', false));
        $this->assertSame(session_cookie_name('https://example.org', false), session_cookie_name('https://example.org:443/admin/', false));
        $this->assertSame('OMSESSID', session_cookie_name('', false), 'no address yet (before install)');
    }

    public function test_config_names_the_session_with_it(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/config.php');
        $this->assertStringContainsString('session_name(site_session_cookie_name());', $src);
        $this->assertStringNotContainsString("session_name('OMSESSID')", $src);
    }
}
