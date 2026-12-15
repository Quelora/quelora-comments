<?php

/**
 * Comments template of posts that show Quelora (AnchorPlacement::onCommentsTemplate()): WordPress's own comment list
 * and form are replaced by the Quelora anchor, printed here unless the post content already holds it.
 *
 * SPDX-License-Identifier: MIT
 *
 * @package Quelora\Comments
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

do_action(\Quelora\Comments\Frontend\AnchorPlacement::COMMENTS_AREA_ACTION);
