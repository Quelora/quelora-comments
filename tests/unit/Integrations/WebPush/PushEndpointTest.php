<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\WebPush;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\WebPush\PushEndpoint;

/**
 * The endpoints the site stores and calls: the browsers' push services only (an allow-list a filter extends), over
 * HTTPS, never the site itself or an internal address (server-side request forgery).
 */
final class PushEndpointTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function pushServices(): array
    {
        return [
            'Chrome' => ['https://fcm.googleapis.com/fcm/send/dQw4w9WgXcQ:APA91bH-abc_def'],
            'Firefox' => ['https://updates.push.services.mozilla.com/wpush/v2/gAAAAABk'],
            'Safari' => ['https://web.push.apple.com/QGuQyavXutnMH-1ZdM5-6VvY'],
            'Edge' => ['https://wns2-par02p.notify.windows.com/w/?token=BQYAAAB'],
            'Edge, WNS' => ['https://db5p.wns.windows.com/w/?token=BQYAAAB'],
            'Firefox, a regional host' => ['https://eu.push.services.mozilla.com/wpush/v2/x'],
            'explicit port 443' => ['https://fcm.googleapis.com:443/fcm/send/x'],
            'trailing dot' => ['https://fcm.googleapis.com./fcm/send/x'],
        ];
    }

    /**
     * @dataProvider pushServices
     */
    public function testBrowserPushServicesAreAccepted(string $endpoint): void
    {
        $this->assertTrue((new PushEndpoint('blog.example.org'))->accepts($endpoint));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return [
            'plain HTTP' => ['http://fcm.googleapis.com/fcm/send/x'],
            'another scheme' => ['ftp://fcm.googleapis.com/x'],
            'no scheme' => ['fcm.googleapis.com/fcm/send/x'],
            'localhost' => ['https://localhost/push'],
            'a localhost name' => ['https://push.localhost/x'],
            'IPv4 loopback' => ['https://127.0.0.1/x'],
            'IPv4 private' => ['https://10.0.0.5/x'],
            'IPv4 public literal' => ['https://8.8.8.8/x'],
            'IPv4 as an integer' => ['https://2130706433/x'],
            'IPv4 in hexadecimal' => ['https://0x7f.0x0.0x0.0x1/x'],
            'IPv6 loopback' => ['https://[::1]/x'],
            'IPv6 mapped' => ['https://[::ffff:127.0.0.1]/x'],
            'single label' => ['https://intranet/x'],
            'internal suffix' => ['https://push.internal/x'],
            'local suffix' => ['https://printer.local/x'],
            'lan suffix' => ['https://router.lan/x'],
            'home.arpa' => ['https://nas.home.arpa/x'],
            'another port' => ['https://fcm.googleapis.com:8080/x'],
            'credentials' => ['https://user:pass@fcm.googleapis.com/x'],
            'a user' => ['https://user@fcm.googleapis.com/x'],
            'the site itself' => ['https://blog.example.org/wp-json/x'],
            'the site in capitals' => ['https://BLOG.example.org/x'],
            'whitespace' => ['https://fcm.googleapis.com/a b'],
            'a newline' => ["https://fcm.googleapis.com/x\r\nHost: evil"],
            'too long' => ['https://fcm.googleapis.com/' . str_repeat('a', 2048)],
            'empty' => [''],
            'trailing-dot localhost' => ['https://localhost./x'],
            'underscore host' => ['https://push_service.example.com/x'],
            'a public host that is no push service' => ['https://push.example.com/x'],
            'the cloud metadata name' => ['https://metadata.google.internal/x'],
            'a look-alike of a service' => ['https://fcm.googleapis.com.evil.example/x'],
            'a name ending like a service' => ['https://evilpush.apple.com/x'],
            'the domain of a wildcard itself' => ['https://push.apple.com/x'],
            'another Google API' => ['https://storage.googleapis.com/x'],
            'a name that may resolve inside' => ['https://169.254.169.254.nip.io/latest/meta-data'],
        ];
    }

    /**
     * @dataProvider refused
     */
    public function testOtherAddressesAreRefused(string $endpoint): void
    {
        $this->assertFalse((new PushEndpoint('blog.example.org'))->accepts($endpoint));
    }

    public function testTheFilterAddsHostsThatStillPassTheOtherChecks(): void
    {
        $endpoint = new PushEndpoint(
            'blog.example.org',
            ['push.example.com', '*.push.example.net', 'localhost', 'Bad Host']
        );

        $this->assertTrue($endpoint->accepts('https://push.example.com/send/1'));
        $this->assertTrue($endpoint->accepts('https://eu.push.example.net/send/1'));
        $this->assertFalse(
            $endpoint->accepts('https://push.example.net/send/1'),
            'The wildcard covers subdomains only.'
        );
        $this->assertFalse($endpoint->accepts('http://push.example.com/send/1'), 'Still HTTPS only.');
        $this->assertFalse($endpoint->accepts('https://localhost/send/1'), 'Still no local name.');
        $this->assertFalse($endpoint->accepts('https://other.example.com/send/1'));
    }
}
