<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Http;

use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * What the site last learned from Quelora Cloud (`quelora_comments_cloud_status`, specs/cloud-mode.md §2, §3.1 item
 * 9): the last call (time, route, status, latency, error code), the last connection test, the capabilities, API
 * version and dashboard URL of the integration config, the plan's modules and limits (`plan`, from
 * `capabilities.modules` and `capabilities.limits`, bridge contract v1 §6) and the tenant's status (`tenant`,
 * `{"status": "active"|"suspended"|"read_only", "at"}`, decisions D150 and D154). Never a body, a header or a
 * secret: this is the plugin's only record of cloud traffic.
 */
final class CloudStatus
{
    public const TENANT_ACTIVE = 'active';

    public const TENANT_SUSPENDED = 'suspended';

    /**
     * The account's plan ended (bridge contract v1 §7 item 18, decision D154): the cloud serves everything, sync,
     * admin and moderation included, and refuses only new comments and replies.
     */
    public const TENANT_READ_ONLY = 'read_only';

    private const TENANT_STATUSES = [self::TENANT_ACTIVE, self::TENANT_SUSPENDED, self::TENANT_READ_ONLY];

    /**
     * A key of the plan's modules and limits: the cloud's form (bridge contract v1 §6, `^[a-z][a-z0-9_]{1,39}$`) and
     * the camel case of its own module names (`liveMode`), which the integration config may report.
     */
    private const PLAN_KEY = '/^[A-Za-z][A-Za-z0-9_]{1,39}$/D';

    /** At most this many modules and limits are kept. */
    private const PLAN_MAX = 50;

    public function __construct(private OptionStore $options)
    {
    }

    /**
     * Records a call.
     *
     * @param string      $route     Method and path, without the query (`POST /client/QU-…/v1/integration/config`).
     * @param int         $status    The HTTP status; 0 when no answer arrived.
     * @param int         $latencyMs Milliseconds the call took.
     * @param string|null $error     The error code (CloudFailure::$errorCode), or null on success.
     * @param int         $at        Unix time.
     */
    public function recordCall(string $route, int $status, int $latencyMs, ?string $error, int $at): void
    {
        $this->update(['lastCall' => [
            'at' => $at,
            'route' => $route,
            'status' => $status,
            'latencyMs' => $latencyMs,
            'error' => $error,
        ]]);
    }

    /**
     * Records the outcome of a connection test.
     *
     * @param array<string, mixed> $result The test's summary (ConnectionTest::run()).
     * @param int                  $at     Unix time.
     */
    public function recordTest(array $result, int $at): void
    {
        $this->update(['lastTest' => ['at' => $at] + $result]);
    }

    /**
     * Forgets the last connection test: a new connection has not been tested (the migration's pre-flight needs a
     * test of the connection in force, specs/cloud-mode.md §6.5).
     */
    public function forgetTest(): void
    {
        $status = $this->read();
        if (array_key_exists('lastTest', $status)) {
            unset($status['lastTest']);
            $this->options->delete(OptionNames::CLOUD_STATUS);
            $this->update($status);
        }
    }

    /**
     * Records what the integration config reported (cloud items C3 and C12).
     *
     * @param array<mixed> $capabilities The capabilities object; `{}` when the cloud sent none.
     * @param string|null  $apiVersion   The API version, when sent.
     * @param string|null  $dashboardUrl The cloud dashboard's address (`dashboardUrl`, the front end the
     *                                   administrator opens), when sent as a URL (ConnectionString::baseUrl()).
     */
    public function recordIntegration(array $capabilities, ?string $apiVersion, ?string $dashboardUrl = null): void
    {
        $this->update([
            'capabilities' => $capabilities,
            'apiVersion' => $apiVersion,
            'dashboardUrl' => $dashboardUrl,
            'plan' => self::planOf($capabilities),
        ]);
    }

    /**
     * The plan's modules and limits as the integration config last reported them (`capabilities.modules` and
     * `capabilities.limits`, bridge contract v1 §6): shown read-only on the Cloud tab, never a condition of a feature
     * of the plugin (D148: the free plugin is never crippled). Null when the cloud reported neither.
     *
     * @return array{modules: list<string>, limits: array<string, int>}|null
     */
    public function plan(): ?array
    {
        $plan = $this->read()['plan'] ?? null;

        return is_array($plan)
            ? self::planOf(['modules' => $plan['modules'] ?? null, 'limits' => $plan['limits'] ?? null])
            : null;
    }

    /**
     * Records the tenant's status: what `whoami` reported (`tenant.status`), `suspended` after a `tenant_suspended`
     * refusal, `read_only` after a `tenant_read_only` one. Writes only a change. An answer from a route that stays
     * open to a read-only tenant goes through recordServed() instead.
     *
     * @param string $status TENANT_ACTIVE, TENANT_SUSPENDED or TENANT_READ_ONLY; anything else is ignored.
     * @param int    $at     Unix time.
     */
    public function recordTenant(string $status, int $at): void
    {
        if (!in_array($status, self::TENANT_STATUSES, true)) {
            return;
        }
        if (($this->tenant()['status'] ?? null) === $status) {
            return;
        }
        $this->update(['tenant' => ['status' => $status, 'at' => $at]]);
    }

    /**
     * Records that the cloud answered a route it refuses a suspended tenant but serves a read-only one (the sync
     * routes, the site's admin and moderation routes, the public thread): the tenant is not suspended. A suspended or
     * unknown status becomes active (decision D150); a read-only one stays (decision D154), because the answer says
     * nothing of the plan: only whoami, or a comment the cloud let the site create, says it ended.
     *
     * @param int $at Unix time.
     */
    public function recordServed(int $at): void
    {
        if (self::TENANT_READ_ONLY !== ($this->tenant()['status'] ?? null)) {
            $this->recordTenant(self::TENANT_ACTIVE, $at);
        }
    }

    /**
     * The tenant's last known status, or null before the site learned it.
     *
     * @return array{status: string, at: int}|null
     */
    public function tenant(): ?array
    {
        $tenant = $this->read()['tenant'] ?? null;
        if (!is_array($tenant)) {
            return null;
        }
        $status = $tenant['status'] ?? null;
        if (!in_array($status, self::TENANT_STATUSES, true)) {
            return null;
        }

        return ['status' => $status, 'at' => is_int($tenant['at'] ?? null) ? $tenant['at'] : 0];
    }

    /**
     * Whether the site's tenant was last known to be suspended (decision D150).
     */
    public function tenantSuspended(): bool
    {
        return self::TENANT_SUSPENDED === ($this->tenant()['status'] ?? null);
    }

    /**
     * Whether the site's tenant was last known to be read-only: its plan ended, and the cloud takes no new comments
     * or replies (decision D154).
     */
    public function tenantReadOnly(): bool
    {
        return self::TENANT_READ_ONLY === ($this->tenant()['status'] ?? null);
    }

    /**
     * Forgets the tenant's status: a new connection may name another tenant.
     */
    public function forgetTenant(): void
    {
        $status = $this->read();
        if (array_key_exists('tenant', $status)) {
            unset($status['tenant']);
            $this->options->delete(OptionNames::CLOUD_STATUS);
            $this->update($status);
        }
    }

    /**
     * The cloud dashboard's address the integration config last reported; null when it reported none. The admin app
     * links to it for what the cloud manages in cloud mode (decision D100: gamification, specs/gamification.md §10.1).
     */
    public function dashboardUrl(): ?string
    {
        $url = $this->read()['dashboardUrl'] ?? null;

        return is_string($url) && '' !== $url ? $url : null;
    }

    /**
     * Whether the cloud reported the export and erasure of personal data (`capabilities.privacy`, cloud item C6) when
     * the site last connected or tested the connection (decision D98).
     */
    public function offersPrivacy(): bool
    {
        $capabilities = $this->read()['capabilities'] ?? null;

        return is_array($capabilities) && true === ($capabilities['privacy'] ?? null);
    }

    /**
     * Whether the cloud reported this enterprise module for the tenant (`capabilities.enterpriseModules`, cloud item
     * C12 through C3) when the site last connected or tested the connection. A fact about the cloud, read to load
     * the widget's own chunk for it (specs/gamification.md §10.1), never to withhold a feature of the plugin (D148).
     */
    public function offersModule(string $module): bool
    {
        $capabilities = $this->read()['capabilities'] ?? null;
        $modules = is_array($capabilities) ? ($capabilities['enterpriseModules'] ?? null) : null;

        return is_array($modules) && in_array($module, $modules, true);
    }

    /**
     * The stored status.
     *
     * @return array<mixed>
     */
    public function read(): array
    {
        $value = $this->options->get(OptionNames::CLOUD_STATUS);
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return JsValue::isObject($value) ? $value : [];
    }

    /**
     * Forgets everything (Disconnect).
     */
    public function clear(): void
    {
        $this->options->delete(OptionNames::CLOUD_STATUS);
    }

    /**
     * The modules and limits of a capabilities object: module keys as the cloud accepts them, limits as integers of 0
     * or more (contract v1 §7 item 8), each list cut at PLAN_MAX. Null when it has neither member.
     *
     * @param array<mixed> $capabilities
     * @return array{modules: list<string>, limits: array<string, int>}|null
     */
    private static function planOf(array $capabilities): ?array
    {
        $modules = $capabilities['modules'] ?? null;
        $limits = $capabilities['limits'] ?? null;
        if (!is_array($modules) && !is_array($limits)) {
            return null;
        }
        $plan = ['modules' => [], 'limits' => []];
        foreach (is_array($modules) ? $modules : [] as $module) {
            $known = in_array($module, $plan['modules'], true);
            if (is_string($module) && 1 === preg_match(self::PLAN_KEY, $module) && !$known) {
                $plan['modules'][] = $module;
            }
            if (count($plan['modules']) >= self::PLAN_MAX) {
                break;
            }
        }
        foreach (is_array($limits) ? $limits : [] as $key => $value) {
            if (is_string($key) && 1 === preg_match(self::PLAN_KEY, $key) && is_int($value) && $value >= 0) {
                $plan['limits'][$key] = $value;
            }
            if (count($plan['limits']) >= self::PLAN_MAX) {
                break;
            }
        }

        return $plan;
    }

    /**
     * Replaces some members.
     *
     * @param array<string, mixed> $members
     */
    private function update(array $members): void
    {
        $json = json_encode(
            array_merge($this->read(), $members),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        // Not autoloaded: only the Cloud tab and the status page read it.
        $this->options->set(OptionNames::CLOUD_STATUS, false === $json ? '{}' : $json, false);
    }
}
