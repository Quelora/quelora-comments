<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Site;

use Quelora\Comments\Infrastructure\Database\Uninstaller;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use WP_REST_Request;
use WP_REST_Response;

/**
 * "Delete all data on uninstall" (docs/conventions.md, task 6.6, decision D132): the opt-in `uninstall.php` reads
 * (Uninstaller::optedIn()), shown and changed on the Settings tab. Off by default; only `manage_options` users, in
 * every mode (policy local: the site's own tables and options are what uninstalling removes).
 *
 * - `GET /settings/uninstall`: `{"success": true, "deleteDataOnUninstall": bool}`.
 * - `PUT /settings/uninstall` `{"deleteDataOnUninstall": bool}`: stores `1` or `0` (not autoloaded) and answers the
 *   same shape; 400 `invalid_value` for anything but a boolean.
 */
final class UninstallController extends AdminController
{
    /**
     * @param OptionStore $options The site's options.
     */
    public function __construct(private OptionStore $options)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/settings/uninstall',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->current(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'PUT',
                '/settings/uninstall',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->update($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function update(WP_REST_Request $request): WP_REST_Response
    {
        $value = Input::body($request)['deleteDataOnUninstall'] ?? null;
        if (!is_bool($value)) {
            return new WP_REST_Response(
                [
                    'success' => false,
                    'code' => 'invalid_value',
                    'error' => 'deleteDataOnUninstall must be true or false.',
                ],
                400
            );
        }
        $this->options->set(OptionNames::DELETE_DATA_ON_UNINSTALL, $value ? '1' : '0', false);

        return $this->current();
    }

    private function current(): WP_REST_Response
    {
        $stored = $this->options->get(OptionNames::DELETE_DATA_ON_UNINSTALL);

        return $this->json(['success' => true, 'deleteDataOnUninstall' => Uninstaller::optedInBy($stored)]);
    }
}
