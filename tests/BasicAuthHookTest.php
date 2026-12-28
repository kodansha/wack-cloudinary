<?php

namespace WackCloudinaryTest;

use WP_Mock;
use Mockery;
use WackCloudinary\BasicAuthHook;
use WackCloudinary\Constants;

final class BasicAuthHookTest extends WP_Mock\Tools\TestCase
{
    private const BASIC_AUTH = 'Basic dXNlcjpwYXNz'; // user:pass

    private function mockSettings(array $settings): void
    {
        $mock = Mockery::mock('overload:' . Constants::class)->makePartial();
        $mock->shouldReceive('settingsConstant')->andReturn($settings);

        WP_Mock::userFunction('site_url')->andReturn('http://cms.example.com/wp');
        WP_Mock::userFunction('admin_url')->andReturn('https://cms.example.com/wp/wp-admin/');
    }

    private function mockBasicAuth(): void
    {
        $this->mockSettings(['basic_auth' => ['username' => 'user', 'password' => 'pass']]);
    }

    public function test_init(): void
    {
        $hook = new BasicAuthHook();
        WP_Mock::expectFilterAdded('http_request_args', [$hook, 'httpRequestArgs'], 10, 2);
        WP_Mock::expectActionAdded('requests-requests.before_redirect', [$hook, 'removeBasicAuthOnRedirect'], 10, 2);
        $hook->init();
        $this->assertConditionsMet();
    }

    public static function ownUrls(): array
    {
        return [
            'async request' => ['https://cms.example.com/wp/wp-admin/admin-ajax.php?action=a'],
            'WP-Cron' => ['http://cms.example.com/wp/wp-cron.php'],
            'explicit default port' => ['https://cms.example.com:443/'],
            'case-insensitive' => ['HTTPS://CMS.EXAMPLE.COM/'],
        ];
    }

    /**
     * @dataProvider ownUrls
     */
    public function test_httpRequestArgs_own_url(string $url): void
    {
        $this->mockBasicAuth();
        $result = (new BasicAuthHook())->httpRequestArgs(['headers' => ['X-Test' => '1']], $url);
        $this->assertSame(['X-Test' => '1', 'Authorization' => self::BASIC_AUTH], $result['headers']);
    }

    public static function otherUrls(): array
    {
        return [
            'other host' => ['https://api.wordpress.org/'],
            'subdomain' => ['https://sub.cms.example.com/'],
            'host suffix' => ['https://cms.example.com.attacker.example/'],
            'userinfo' => ['https://cms.example.com@attacker.example/'],
            'other port' => ['https://cms.example.com:8443/'],
            'other scheme' => ['ftp://cms.example.com/'],
            'no host' => ['/wp-admin/admin-ajax.php'],
            'malformed' => ['https:///'],
        ];
    }

    /**
     * @dataProvider otherUrls
     */
    public function test_httpRequestArgs_other_url(string $url): void
    {
        $this->mockBasicAuth();
        $args = ['headers' => ['X-Test' => '1']];
        $this->assertSame($args, (new BasicAuthHook())->httpRequestArgs($args, $url));
    }

    public function test_httpRequestArgs_not_configured(): void
    {
        $this->mockSettings([]);
        $args = ['headers' => []];
        $this->assertSame($args, (new BasicAuthHook())->httpRequestArgs($args, 'https://cms.example.com/'));
    }

    public function test_httpRequestArgs_keeps_existing_authorization(): void
    {
        $this->mockBasicAuth();
        $args = ['headers' => ['authorization' => 'Bearer token']];
        $this->assertSame($args, (new BasicAuthHook())->httpRequestArgs($args, 'https://cms.example.com/'));
    }

    public function test_httpRequestArgs_string_headers(): void
    {
        $this->mockBasicAuth();
        $hook = new BasicAuthHook();
        $result = $hook->httpRequestArgs(['headers' => ''], 'https://cms.example.com/');
        $this->assertSame(['Authorization' => self::BASIC_AUTH], $result['headers']);

        $args = ['headers' => 'X-Test: 1'];
        $this->assertSame($args, $hook->httpRequestArgs($args, 'https://cms.example.com/'));
    }

    public function test_removeBasicAuthOnRedirect(): void
    {
        $this->mockBasicAuth();
        $hook = new BasicAuthHook();

        $headers = ['X-Test' => '1', 'Authorization' => self::BASIC_AUTH];
        $hook->removeBasicAuthOnRedirect('https://cms.example.com/next', $headers);
        $this->assertSame(self::BASIC_AUTH, $headers['Authorization']);

        $hook->removeBasicAuthOnRedirect('https://attacker.example/', $headers);
        $this->assertSame(['X-Test' => '1'], $headers);

        // Headers set by others are not touched
        $headers = ['Authorization' => 'Bearer token'];
        $hook->removeBasicAuthOnRedirect('https://attacker.example/', $headers);
        $this->assertSame(['Authorization' => 'Bearer token'], $headers);
    }
}
