<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Closure;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Extensions\Gamification\Content\AutoTranslator;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Text\JsString;
use Quelora\Comments\Integrations\Translation\TranslationFailure;
use Quelora\Comments\Integrations\Translation\TranslationUnavailable;
use WP_REST_Request;
use WP_REST_Response;

/**
 * "Translate automatically" of the Translations sections (specs/gamification.md §6.14, decision D138):
 *
 * - `GET /gamification/translate`: `{"success": true, "available": bool, "languages": [...], "siteLanguage"}`,
 *   whether the site's translation provider is set up for comments, the languages a text can be translated into,
 *   and the site's widget language (the base texts' language, as far as the plugin knows: the screen fills the
 *   others).
 * - `POST /gamification/translate` with `{"kind": "level"|"quest"|"item"|"currency", "target": "<language>",
 *   "texts": {"<field>": "<base text>"}}`: the texts in that language, `{"success": true, "target", "texts"}`, each
 *   plain and within its field's length. One language per request, so a request asks the provider at most twice
 *   and stays within the host's time limit; the screen asks for the empty languages one after the other.
 *
 * Nothing is stored: the screen puts the answers in the form, and the administrator reviews them and saves. Refusals:
 * `400 Invalid kind`, `Invalid language`, `Invalid texts`; `400 Automatic translation is not set up` when the
 * provider is not; `502 The translation provider did not answer` when it failed (the reason is logged).
 */
final class TranslateController extends AdminController
{
    public const PATH = '/gamification/translate';

    public const NOT_SET_UP = 'Automatic translation is not set up';

    public const FAILED = 'The translation provider did not answer';

    /** @var Closure(): string */
    private Closure $siteLanguage;

    /**
     * @param AutoTranslator    $translator   The provider, as comments use it.
     * @param Closure(): string $siteLanguage The site's widget language (InterfaceLanguage::forLocale()).
     */
    public function __construct(private AutoTranslator $translator, Closure $siteLanguage)
    {
        $this->siteLanguage = $siteLanguage;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                self::PATH,
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->json([
                    'success' => true,
                    'available' => $this->translator->available(),
                    'languages' => InterfaceLanguage::SHIPPED,
                    'siteLanguage' => ($this->siteLanguage)(),
                ])
            ),
            new AdminRoute(
                'POST',
                self::PATH,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->translate($request)
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function translate(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        try {
            $kind = Fields::oneOf($body['kind'] ?? null, array_keys(ContentTranslations::FIELDS), 'Invalid kind');
            $target = Fields::oneOf($body['target'] ?? null, InterfaceLanguage::SHIPPED, 'Invalid language');
            $texts = self::texts($kind, $body['texts'] ?? null);
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        $limits = ContentTranslations::FIELDS[$kind];
        $translated = [];
        try {
            foreach ($texts as $field => $text) {
                $translated[$field] = $this->translator->translate($text, $target, $limits[$field]);
            }
        } catch (TranslationUnavailable) {
            return (new Invalid(self::NOT_SET_UP))->response();
        } catch (TranslationFailure) {
            return (new Invalid(self::FAILED, 502))->response();
        }

        return $this->json(['success' => true, 'target' => $target, 'texts' => $translated]);
    }

    /**
     * The base texts to translate: an object of the kind's fields, each a text of at most the field's length; empty
     * texts are left out, and at least one must remain.
     *
     * @return array<string, string>
     * @throws Invalid `Invalid texts`.
     */
    private static function texts(string $kind, mixed $value): array
    {
        $fields = Fields::object($value ?? [], 'Invalid texts');
        $limits = ContentTranslations::FIELDS[$kind];
        $texts = [];
        foreach ($fields as $field => $text) {
            if (!isset($limits[$field]) || !is_string($text) || JsString::length(trim($text)) > $limits[$field]) {
                throw new Invalid('Invalid texts');
            }
            if ('' !== trim($text)) {
                $texts[$field] = trim($text);
            }
        }
        if ([] === $texts) {
            throw new Invalid('Invalid texts');
        }

        return $texts;
    }
}
