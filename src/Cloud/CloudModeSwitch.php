<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud;

use Closure;
use Quelora\Comments\Cloud\Admin\CloudLoginSetup;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * The minimal mode switch of stage 5.3 (specs/cloud-mode.md §6.5 step 3): what pointing the widget at the cloud and
 * back needs, and nothing of the migration. Stage 5.7 builds the full switch around it (pre-flight checklist, export,
 * hand-over, `migrating`, backfill); until then it is reached only through WP-CLI (`wp quelora-comments mode`).
 *
 * - To cloud: an administrator must have accepted the cloud's current Terms of Service and Privacy Policy (CloudTerms,
 *   decision D149; the blocker `quelora_cloud_terms_required`, and toCloud() throws CloudTermsRequired before any
 *   call). The saved connection must hold the widget secret (tokens are signed with it) and know the public API,
 *   and the cloud must offer the export and erasure of personal data (C6, its `capabilities.privacy`), without which
 *   WordPress's privacy tools cannot reach the members' data held there: decision D98 blocks the switch in production
 *   and allows it on a development site (CloudDevOverrides::honoured()) with a warning. Then the cloud client gets
 *   the site's login and CORS values (§3.4 item 4); the cloud backfill is queued (stage 5.4, §6.4: every published
 *   post and every user); then `configVersion` changes and the mode becomes `cloud`. When any step fails the mode is
 *   unchanged.
 * - To local: the reconcile of the posts trashed or deleted in WordPress while in cloud mode is queued (decision D157:
 *   the local `trashed_post` and `deleted_post` handlers were not registered, §6.1), then `configVersion` changes and
 *   the mode becomes `local`. The cloud client keeps its values.
 */
final class CloudModeSwitch
{
    /**
     * @param OptionStore          $options     The site's options.
     * @param CloudConnectionStore $store       The saved connection.
     * @param CloudClients         $clients     Builds its client.
     * @param ClientId             $clientId    The site's `cid`.
     * @param CloudLoginSetup      $login       Sets the cloud client's login and CORS values.
     * @param CloudConfigVersion   $version     The widget's configuration version.
     * @param CloudStatus          $status      What the cloud reported (its capabilities).
     * @param CloudTerms           $terms       The acceptance of the cloud's terms (D149).
     * @param Closure(): bool      $development Whether the site is a development site (D98 allows the switch without
     *                                          C6 there).
     * @param Closure(): void|null $backfill    Queues the cloud backfill; null where no queue exists (tests of the
     *                                          switch alone).
     * @param Closure(): void|null $reconcile   Queues the reconcile of the posts trashed or deleted in cloud mode
     *                                          (D157); null where no queue exists.
     */
    public function __construct(
        private OptionStore $options,
        private CloudConnectionStore $store,
        private CloudClients $clients,
        private ClientId $clientId,
        private CloudLoginSetup $login,
        private CloudConfigVersion $version,
        private CloudStatus $status,
        private CloudTerms $terms,
        private Closure $development,
        private ?Closure $backfill = null,
        private ?Closure $reconcile = null
    ) {
    }

    /**
     * What a switch to cloud mode would meet, from what the site knows (no call): `blockers` stop it (the
     * ModeSwitchFailure reasons, in the order the switch checks them), `warnings` are said and let it go on. The
     * cloud's answer to the login and CORS values is known only by switching.
     *
     * @return array{allowed: bool, blockers: list<string>, warnings: list<string>}
     */
    public function check(): array
    {
        $blockers = [];
        $warnings = [];
        if (!$this->terms->current()) {
            $blockers[] = CloudTermsRequired::CODE;
        }
        $connection = $this->store->load($this->clientId->current());
        if (null === $connection) {
            $blockers[] = ModeSwitchFailure::NOT_CONNECTED;
        } else {
            if (!$connection->widgetSecret->hasValue()) {
                $blockers[] = ModeSwitchFailure::WIDGET_SECRET_MISSING;
            }
            if ('' === $connection->publicApiUrl) {
                $blockers[] = ModeSwitchFailure::PUBLIC_API_UNKNOWN;
            }
            if ($this->status->tenantSuspended()) {
                $blockers[] = ModeSwitchFailure::TENANT_SUSPENDED;
            }
        }
        if (!$this->status->offersPrivacy()) {
            if (($this->development)()) {
                $warnings[] = ModeSwitchFailure::PRIVACY_UNAVAILABLE;
            } else {
                $blockers[] = ModeSwitchFailure::PRIVACY_UNAVAILABLE;
            }
        }

        return ['allowed' => [] === $blockers, 'blockers' => $blockers, 'warnings' => $warnings];
    }

    /**
     * Switches the site to cloud mode; returns the warnings of check().
     *
     * @return list<string>
     * @throws CloudTermsRequired When no administrator accepted the cloud's current terms; nothing was sent.
     * @throws ModeSwitchFailure  When a step failed; the mode is unchanged.
     */
    public function toCloud(): array
    {
        $this->terms->require();
        $check = $this->check();
        if ([] !== $check['blockers']) {
            throw new ModeSwitchFailure($check['blockers'][0]);
        }
        $connection = $this->store->load($this->clientId->current());
        if (null === $connection) {
            throw new ModeSwitchFailure(ModeSwitchFailure::NOT_CONNECTED);
        }
        try {
            $this->login->apply($this->clients->of($connection));
        } catch (CloudFailure $failure) {
            if (CloudFailure::SUSPENDED === $failure->kind) {
                throw new ModeSwitchFailure(ModeSwitchFailure::TENANT_SUSPENDED, $failure);
            }
            throw new ModeSwitchFailure(ModeSwitchFailure::CLOUD_SETTINGS, $failure);
        }
        if (null !== $this->backfill) {
            ($this->backfill)();
        }
        $this->version->bump();
        $this->options->set(OptionNames::MODE, CloudMode::CLOUD, true);

        return $check['warnings'];
    }

    /**
     * Switches the site back to local mode, the reconcile of the posts queued first (it waits while the mode is
     * `cloud`, so it runs once the switch is done).
     */
    public function toLocal(): void
    {
        if (null !== $this->reconcile) {
            ($this->reconcile)();
        }
        $this->version->bump();
        $this->options->set(OptionNames::MODE, CloudMode::LOCAL, true);
    }
}
