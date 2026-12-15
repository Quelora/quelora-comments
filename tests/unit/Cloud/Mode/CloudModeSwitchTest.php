<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Mode;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Admin\CloudLoginSetup;
use Quelora\Comments\Cloud\CloudConfigVersion;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\CloudModeSwitch;
use Quelora\Comments\Cloud\CloudWidget;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\ModeSwitchFailure;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FakeAdminSite;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\TestTerms;

/**
 * The minimal mode switch of stage 5.3 (specs/cloud-mode.md §6.5 step 3) against the mock cloud: the login and CORS
 * values first, then a new `configVersion`, then the mode; nothing changes when a step fails. A cloud without the
 * export and erasure of personal data blocks the switch in production and lets a development site switch with a
 * warning (decision D98, stage 5.5).
 */
final class CloudModeSwitchTest extends TestCase
{
    private const NOW = 1800000000;

    private InMemoryOptionStore $options;

    private MockCloud $cloud;

    private FakeAdminSite $site;

    private int $random = 0;

    /** Backfills the switch queued. */
    private int $backfills = 0;

    /** The reconciles of the posts queued (D157). */
    private int $reconciles = 0;

    /** Whether the site is a development site. */
    private bool $development = false;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        TestTerms::accept($this->options);
        $this->options->values[OptionNames::CLIENT_ID] = MockCloud::CID;
        $this->cloud = (new MockCloud(self::NOW))->complete();
        $this->site = new FakeAdminSite();
    }

    public function testSwitchingToTheCloudSetsTheLoginValuesThenTheVersionThenTheMode(): void
    {
        $this->connect();
        $before = $this->widget()->configVersion();

        $warnings = $this->switcher()->toCloud();

        self::assertSame([], $warnings);
        self::assertSame(CloudMode::CLOUD, (new CloudMode($this->options))->current());
        self::assertSame(['GET /user/clients', 'PUT /client/update-cid'], $this->calls());
        $login = $this->cloud->admin->config['login'];
        self::assertFalse($login['queloraSession']);
        self::assertSame('https://site.example.test/wp-login.php', $login['loginUrl']);
        self::assertContains('https://site.example.test', $this->cloud->admin->config['cors']['allowedOrigins']);
        self::assertNotSame($before, $this->widget()->configVersion(), 'The widget drops its cached config.');
        self::assertSame(MockCloud::PUBLIC_API, $this->widget()->apiUrl());
        self::assertSame(1, $this->backfills, 'Every post and user is sent (stage 5.4).');
        self::assertSame(0, $this->reconciles);
    }

    public function testSwitchingBackToLocalChangesTheVersionAndCallsNothing(): void
    {
        $this->connect();
        $this->switcher()->toCloud();
        $this->cloud->requests = [];
        $inCloud = $this->widget()->configVersion();

        $this->switcher()->toLocal();

        self::assertSame(CloudMode::LOCAL, (new CloudMode($this->options))->current());
        self::assertNotSame($inCloud, $this->widget()->configVersion());
        self::assertNull($this->widget()->apiUrl(), 'The widget talks to the site again.');
        self::assertSame([], $this->cloud->requests);
        self::assertSame(1, $this->backfills, 'Only the switch to the cloud queues one.');
        self::assertSame(1, $this->reconciles, 'The way back queues the reconcile of the posts (D157).');
    }

    public function testWithoutAConnectionNothingChanges(): void
    {
        self::assertSame(ModeSwitchFailure::NOT_CONNECTED, $this->failure()->reason);
        $this->assertUnchanged();
    }

    public function testWithoutAWidgetSecretNothingChanges(): void
    {
        $this->connect(Secret::none());

        self::assertSame(ModeSwitchFailure::WIDGET_SECRET_MISSING, $this->failure()->reason);
        self::assertSame([], $this->cloud->requests);
        $this->assertUnchanged();
    }

    public function testWithoutASiteKeyNothingIsCalledAndNothingChanges(): void
    {
        $this->connect(Secret::of(MockCloud::WIDGET_SECRET), false);

        $failure = $this->failure();

        self::assertSame(ModeSwitchFailure::CLOUD_SETTINGS, $failure->reason);
        self::assertSame('site_key_missing', $failure->cloud?->errorCode);
        self::assertSame([], $this->cloud->requests);
        $this->assertUnchanged();
    }

    public function testACloudThatRefusesTheValuesLeavesTheSiteLocal(): void
    {
        $this->connect();
        $this->cloud->failWith(403, '{"success":false,"code":"site_key_scope","message":"Wrong client"}');

        $failure = $this->failure();

        self::assertSame(ModeSwitchFailure::CLOUD_SETTINGS, $failure->reason);
        self::assertSame('http_403', $failure->cloud?->errorCode);
        $this->assertUnchanged();
    }

    public function testWithoutThePrivacyRoutesAProductionSiteCannotSwitch(): void
    {
        $this->connect(null, true, false);

        self::assertSame(
            ['allowed' => false, 'blockers' => [ModeSwitchFailure::PRIVACY_UNAVAILABLE], 'warnings' => []],
            $this->switcher()->check()
        );
        self::assertSame(ModeSwitchFailure::PRIVACY_UNAVAILABLE, $this->failure()->reason);
        self::assertSame([], $this->cloud->requests, 'Refused before any call.');
        $this->assertUnchanged();
    }

    public function testWithoutThePrivacyRoutesADevelopmentSiteSwitchesWithAWarning(): void
    {
        $this->connect(null, true, false);
        $this->development = true;

        self::assertSame(
            ['allowed' => true, 'blockers' => [], 'warnings' => [ModeSwitchFailure::PRIVACY_UNAVAILABLE]],
            $this->switcher()->check()
        );
        self::assertSame([ModeSwitchFailure::PRIVACY_UNAVAILABLE], $this->switcher()->toCloud());
        self::assertSame(CloudMode::CLOUD, (new CloudMode($this->options))->current());
    }

    public function testWithoutTheAcceptedTermsNothingIsCalledAndNothingChanges(): void
    {
        $this->connect();
        unset($this->options->values[OptionNames::CLOUD_TERMS]);

        self::assertSame(
            ['allowed' => false, 'blockers' => [CloudTermsRequired::CODE], 'warnings' => []],
            $this->switcher()->check()
        );
        try {
            $this->switcher()->toCloud();
            self::fail('The terms are not accepted.');
        } catch (CloudTermsRequired) {
        }
        self::assertSame([], $this->cloud->requests, 'Not even the login and CORS values are sent.');
        $this->assertUnchanged();

        TestTerms::accept($this->options);
        $this->switcher()->toCloud();
        self::assertSame(CloudMode::CLOUD, (new CloudMode($this->options))->current());
    }

    public function testSwitchingBackToLocalNeverNeedsTheTerms(): void
    {
        $this->connect();
        $this->switcher()->toCloud();
        unset($this->options->values[OptionNames::CLOUD_TERMS]);
        $this->cloud->requests = [];

        $this->switcher()->toLocal();

        self::assertSame(CloudMode::LOCAL, (new CloudMode($this->options))->current());
        self::assertSame([], $this->cloud->requests);
    }

    public function testTheCheckListsEveryBlockerWithoutACall(): void
    {
        self::assertSame(
            [
                'allowed' => false,
                'blockers' => [ModeSwitchFailure::NOT_CONNECTED, ModeSwitchFailure::PRIVACY_UNAVAILABLE],
                'warnings' => [],
            ],
            $this->switcher()->check()
        );
        $this->connect(Secret::none());
        self::assertSame([ModeSwitchFailure::WIDGET_SECRET_MISSING], $this->switcher()->check()['blockers']);
        self::assertSame([], $this->cloud->requests);
    }

    private function assertUnchanged(): void
    {
        self::assertSame(CloudMode::LOCAL, (new CloudMode($this->options))->current());
        self::assertArrayNotHasKey(OptionNames::CLOUD_CONFIG_VERSION, $this->options->values);
        self::assertSame(0, $this->site->saves);
        self::assertSame(0, $this->backfills);
    }

    private function failure(): ModeSwitchFailure
    {
        try {
            $this->switcher()->toCloud();
        } catch (ModeSwitchFailure $failure) {
            return $failure;
        }
        self::fail('The switch fails.');
    }

    private function connect(?Secret $widgetSecret = null, bool $withKey = true, bool $privacy = true): void
    {
        // What the integration config reported at connect (C3, C12).
        (new CloudStatus($this->options))->recordIntegration(['privacy' => $privacy], '1');
        $this->store()->save(new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            $withKey ? new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)) : null,
            $widgetSecret ?? Secret::of(MockCloud::WIDGET_SECRET)
        ));
    }

    private function switcher(): CloudModeSwitch
    {
        $dev = new CloudDevOverrides($this->options, static fn (): string => 'production');

        return new CloudModeSwitch(
            $this->options,
            $this->store(),
            new CloudClients(
                $this->cloud,
                new CloudSigner(static fn (): int => self::NOW, static fn (): string => 'https://site.example.test'),
                new CloudStatus($this->options),
                $dev,
                static fn (): float => (float) self::NOW
            ),
            new ClientId($this->options),
            new CloudLoginSetup($this->site),
            $this->version(),
            new CloudStatus($this->options),
            TestTerms::of($this->options),
            fn (): bool => $this->development,
            function (): void {
                ++$this->backfills;
            },
            function (): void {
                ++$this->reconciles;
            }
        );
    }

    private function widget(): CloudWidget
    {
        return new CloudWidget(new CloudMode($this->options), $this->store(), $this->version(), '1.2.3');
    }

    private function version(): CloudConfigVersion
    {
        return new CloudConfigVersion($this->options, fn (int $length): string => pack('N', ++$this->random));
    }

    private function store(): CloudConnectionStore
    {
        return new CloudConnectionStore(
            $this->options,
            new SecretCipher(FixedKeySource::vectorKey()),
            new CloudDevOverrides($this->options, static fn (): string => 'production')
        );
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        return array_map(
            static fn (array $request): string => $request['method'] . ' '
                . (string) parse_url($request['url'], PHP_URL_PATH),
            $this->cloud->requests
        );
    }
}
