<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use Closure;
use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Integrations\Translation\LanguageCode;

/**
 * The language a comment is translated into for a reader (specs/services.md §22, specs/public-api.md §5.7): the
 * language the reader's widget shows, `settings.interface.defaultLanguage` of their profile (decision D74), which is
 * also what the widget compares with a comment's language to offer the link; then the profile's `locale`; then the
 * language a new profile would get. Always one of the widget's languages (InterfaceLanguage::SHIPPED): the reader
 * chooses among them in the widget, and the API accepts any text for the setting, so another value would let one
 * account ask the paid provider for the same comment in every two-letter code there is.
 *
 * The original took the profile's `locale` (the site locale its SSO token sent), then the token's `locale`, then
 * `en`, unnormalized. Tokens here carry no locale, and the profile's `locale` is the site's, not the reader's choice.
 */
final class ReaderLanguage
{
    /** The last resort, as in the original. */
    private const FALLBACK = 'en';

    /** @var Closure(): string */
    private Closure $newProfileLanguage;

    /**
     * @param UserProfiles      $profiles           The reader's profile.
     * @param Closure(): string $newProfileLanguage The interface language of a new profile
     *                                              (InterfaceLanguage::forLocale(get_locale())).
     */
    public function __construct(private UserProfiles $profiles, Closure $newProfileLanguage)
    {
        $this->newProfileLanguage = $newProfileLanguage;
    }

    /**
     * The reader's two-letter language.
     *
     * @throws DatabaseError
     */
    public function of(AuthenticatedUser $user): string
    {
        $profile = $this->profiles->find($user->userId);
        $candidates = null === $profile
            ? []
            : [$profile->settings->interfaceDefaultLanguage, $profile->locale];
        $candidates[] = ($this->newProfileLanguage)();
        foreach ($candidates as $candidate) {
            $language = LanguageCode::target($candidate);
            if (null !== $language && in_array($language, InterfaceLanguage::SHIPPED, true)) {
                return $language;
            }
        }

        return self::FALLBACK;
    }
}
