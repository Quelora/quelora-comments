<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Privacy;

/**
 * Hooks the plugin into WordPress's privacy tools: the personal data exporters and eraser (Tools → Export and Erase
 * Personal Data) and the suggested privacy policy text (Settings → Privacy → Policy Guide).
 */
final class PrivacyTools
{
    /**
     * Key of the eraser in `wp_privacy_personal_data_erasers`.
     */
    public const ERASER = 'quelora-comments';

    /**
     * @param PersonalDataExporter $exporter The exporters.
     * @param PersonalDataEraser   $eraser   The eraser.
     */
    public function __construct(private PersonalDataExporter $exporter, private PersonalDataEraser $eraser)
    {
    }

    /**
     * Registers the filters and the policy text.
     */
    public function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [$this, 'addExporters']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'addErasers']);
        add_action('admin_init', [$this, 'addPolicyContent']);
    }

    /**
     * `wp_privacy_personal_data_exporters`.
     *
     * @param mixed $exporters The exporters registered so far.
     * @return mixed
     */
    public function addExporters(mixed $exporters): mixed
    {
        return is_array($exporters) ? array_merge($exporters, $this->exporter->exporters()) : $exporters;
    }

    /**
     * `wp_privacy_personal_data_erasers`.
     *
     * @param mixed $erasers The erasers registered so far.
     * @return mixed
     */
    public function addErasers(mixed $erasers): mixed
    {
        if (!is_array($erasers)) {
            return $erasers;
        }
        $erasers[self::ERASER] = [
            'eraser_friendly_name' => __('Quelora Comments', 'quelora-comments'),
            'callback' => [$this->eraser, 'erase'],
        ];

        return $erasers;
    }

    /**
     * `admin_init`: the suggested privacy policy text. WordPress accepts it only inside wp-admin, so a run of
     * `admin_init` elsewhere (a WP-CLI command, for example) adds nothing instead of raising a notice.
     */
    public function addPolicyContent(): void
    {
        if (is_admin() && function_exists('wp_add_privacy_policy_content')) {
            wp_add_privacy_policy_content(__('Quelora Comments', 'quelora-comments'), PrivacyPolicyText::html());
        }
    }
}
