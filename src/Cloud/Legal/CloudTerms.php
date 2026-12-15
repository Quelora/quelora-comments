<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Legal;

use Closure;
use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The acceptance of Quelora Cloud's Terms of Service and Privacy Policy (decision D149, specs/cloud-mode.md §1.3):
 * the condition for connecting to the cloud and sending it any site data.
 *
 * Stored in `quelora_comments_cloud_terms` as `{"termsVersion", "privacyVersion", "acceptedAt", "userId"}`: the
 * versions accepted (CloudLegal), when (Unix time) and the WordPress user who accepted, an administrator
 * (`manage_options`, checked by the route). The acceptance is **current** while both versions are the ones this
 * release of the plugin asks for; a release with a newer version asks again. Until an administrator accepts it, the
 * sync of posts and user accounts waits; in cloud mode the widget, moderation through the admin adapter and personal
 * data requests go on (the gate's places are listed in the spec). Reading it calls nothing remote.
 */
final class CloudTerms
{
    /** @var Closure(): int */
    private Closure $clock;

    /**
     * @param OptionStore    $options        The site's options.
     * @param Closure(): int $clock          Current Unix time in seconds.
     * @param string         $termsVersion   The Terms of Service version this release asks for.
     * @param string         $privacyVersion The Privacy Policy version this release asks for.
     */
    public function __construct(
        private OptionStore $options,
        Closure $clock,
        private string $termsVersion = CloudLegal::TERMS_VERSION,
        private string $privacyVersion = CloudLegal::PRIVACY_VERSION
    ) {
        $this->clock = $clock;
    }

    /**
     * Whether an administrator accepted the versions this release asks for.
     */
    public function current(): bool
    {
        $accepted = $this->accepted();

        return null !== $accepted
            && $this->termsVersion === $accepted['termsVersion']
            && $this->privacyVersion === $accepted['privacyVersion'];
    }

    /**
     * Fails unless the acceptance is current: called before anything sends site data to the cloud.
     *
     * @throws CloudTermsRequired
     */
    public function require(): void
    {
        if (!$this->current()) {
            throw new CloudTermsRequired();
        }
    }

    /**
     * Records that an administrator accepts the versions this release asks for, replacing an earlier acceptance.
     *
     * @param int $userId The administrator (the route checks `manage_options`).
     * @return array{termsVersion: string, privacyVersion: string, acceptedAt: int, userId: int} The record.
     * @throws InvalidArgumentException When no user is given.
     */
    public function accept(int $userId): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('An administrator accepts the terms.');
        }
        $record = [
            'termsVersion' => $this->termsVersion,
            'privacyVersion' => $this->privacyVersion,
            'acceptedAt' => ($this->clock)(),
            'userId' => $userId,
        ];
        $this->options->set(OptionNames::CLOUD_TERMS, $record, false);

        return $record;
    }

    /**
     * The stored acceptance, whatever its versions; null when none is stored or it is not readable.
     *
     * @return array{termsVersion: string, privacyVersion: string, acceptedAt: int, userId: int}|null
     */
    public function accepted(): ?array
    {
        $stored = $this->options->get(OptionNames::CLOUD_TERMS);
        if (
            !is_array($stored)
            || !is_string($stored['termsVersion'] ?? null)
            || !is_string($stored['privacyVersion'] ?? null)
            || !is_int($stored['acceptedAt'] ?? null)
            || !is_int($stored['userId'] ?? null)
        ) {
            return null;
        }

        return [
            'termsVersion' => $stored['termsVersion'],
            'privacyVersion' => $stored['privacyVersion'],
            'acceptedAt' => $stored['acceptedAt'],
            'userId' => $stored['userId'],
        ];
    }

    /**
     * What the Cloud tab shows (`GET /cloud/status` `terms`): the documents and versions asked for, whether the
     * acceptance is current, and the stored one (an older version's too, so the tab says who accepted what).
     *
     * @return array{termsUrl: string, privacyUrl: string, termsVersion: string, privacyVersion: string,
     *               current: bool, accepted: array{termsVersion: string, privacyVersion: string, acceptedAt: int,
     *               userId: int}|null}
     */
    public function describe(): array
    {
        return [
            'termsUrl' => CloudLegal::TERMS_URL,
            'privacyUrl' => CloudLegal::PRIVACY_URL,
            'termsVersion' => $this->termsVersion,
            'privacyVersion' => $this->privacyVersion,
            'current' => $this->current(),
            'accepted' => $this->accepted(),
        ];
    }

    /**
     * The versions this release asks for.
     *
     * @return array{termsVersion: string, privacyVersion: string}
     */
    public function required(): array
    {
        return ['termsVersion' => $this->termsVersion, 'privacyVersion' => $this->privacyVersion];
    }
}
