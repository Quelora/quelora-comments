<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Admin;

use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use stdClass;

/**
 * The admin API in cloud mode (specs/cloud-mode.md §3, decision D93): each route runs its policy of the §3.2 table
 * against the cloud's dashboard API, so the same admin app works in both modes and the browser never calls the cloud.
 *
 * - **proxy**: method, path, query and body forwarded; the query's `cid` set to the site's (§3.1 item 4).
 * - **proxy-cid**: also the `cid` of the body or of the path.
 * - **S1**, **S2** and **S3**: CloudSettings.
 * - **strip**: the profiles of the answer reduced to the local projection (ProfileProjection).
 * - **edit-post** (P2, P3): proxy-cid; the `edit_post` check already ran against the local entity map.
 *
 * A `cid` input other than `local`, `all`, `null` or empty is refused before any call, with the local route's
 * answer. Every value of an answer that equals the site's `cid` comes back as `local`. Failed calls answer as
 * CloudErrors says. A call the cloud answered records the tenant as no longer suspended (a suspended one is refused,
 * D150), which leaves a read-only one read-only (the cloud serves it the admin routes, D154). A policy this class does
 * not know is refused with 501 (§3.1 item 2).
 *
 * Built for one request: the S1 read it memoises lasts as long as the request.
 */
final class CloudAdminProxy
{
    /** The refusal of a route without a cloud policy. */
    public const NOT_AVAILABLE = 'Not available in cloud mode';

    /** Query parameters of WordPress's own, never forwarded. */
    private const WORDPRESS_QUERY = ['rest_route'];

    /** Body fields P3 forwards (the cloud writes every other field into the post, admin-api §6 D7). */
    private const POST_FIELDS = ['cid', 'entity', 'config', 'description'];

    /** P1's sort keys that name no stored field of the cloud's posts (admin-api §6 D2). */
    private const POST_SORTS = ['commentsCount' => 'commentCount', 'deleted_at' => 'deletion.movedToTrashAt'];

    private ?CloudSettings $settings = null;

    /**
     * @param CloudClient|null $cloud The site's cloud client; null when no connection is saved.
     * @param AdminSite        $site  WordPress's side of the settings routes.
     */
    public function __construct(private ?CloudClient $cloud, private AdminSite $site)
    {
    }

    /**
     * The answer of a route in cloud mode.
     */
    public function answer(AdminCall $call): AdminAnswer
    {
        if (null === $this->cloud) {
            // Cloud mode without a connection: only a damaged state gets here (the mode switch needs one).
            return CloudErrors::answer(new CloudFailure(CloudFailure::AUTH, 'not_connected'));
        }
        $answered = $this->cloud->answered();
        try {
            $answer = $this->run($call, $this->cloud);
        } catch (CloudFailure $failure) {
            return CloudErrors::answer($failure);
        }
        if ($this->cloud->answered() > $answered) {
            // The cloud refuses the site's admin routes to a suspended tenant: an answer means it is not (D150). It
            // serves them to a read-only one, so the answer leaves that status alone (D154).
            $this->cloud->recordServed();
        }

        return $answer;
    }

    /**
     * @throws CloudFailure
     */
    private function run(AdminCall $call, CloudClient $cloud): AdminAnswer
    {
        switch ($call->policy) {
            case CloudPolicy::S1:
                return $this->settings($cloud)->clients();
            case CloudPolicy::S2:
                return $this->settings($cloud)->save($call->body ?? []);
            case CloudPolicy::S3:
                return $this->settings($cloud)->quickSetup($call);
            case CloudPolicy::S4:
                return $this->moderationTest($call, $cloud);
            case CloudPolicy::S5:
                return $this->toxicityTest($call, $cloud);
            case CloudPolicy::P1:
                return $this->postList($call, $cloud);
            case CloudPolicy::P2:
                return $this->postForm($call, $cloud);
            case CloudPolicy::P3:
                return $this->postSave($call, $cloud);
            case CloudPolicy::P4:
            case CloudPolicy::P5:
                return $this->forward($call, $cloud, bodyCid: true, refusal: self::messageRefusal());
            case CloudPolicy::M3:
            case CloudPolicy::M4:
                return $this->forward($call, $cloud, refusal: AdminAnswer::error(403, 'CID mismatch'));
            case CloudPolicy::M5:
            case CloudPolicy::M6:
                return self::stripped($this->forward($call, $cloud), ['data']);
            case CloudPolicy::U1:
                return self::stripped($this->forward($call, $cloud), ['data', 'users', '*']);
            case CloudPolicy::P6:
            case CloudPolicy::M1:
            case CloudPolicy::M2:
            case CloudPolicy::U2:
            case CloudPolicy::U3:
            case CloudPolicy::T1:
            case CloudPolicy::T2:
            case CloudPolicy::T3:
            case CloudPolicy::T4:
                return $this->forward($call, $cloud);
        }

        return AdminAnswer::error(501, self::NOT_AVAILABLE);
    }

    /**
     * Forwards a call and answers with the cloud's status and body, the site's `cid` turned back into `local`.
     *
     * @param AdminCall               $call     The call.
     * @param CloudClient             $cloud    The cloud.
     * @param bool                    $bodyCid  Whether the body's `cid` is rewritten too (proxy-cid).
     * @param AdminAnswer|null        $refusal  The local answer to a refused `cid` (403 "Access denied" when null).
     * @param array<string, mixed>|null $body   The body to send instead of the call's.
     * @param list<string>            $extra    Further `cid` values the route accepts.
     * @throws CloudFailure
     */
    private function forward(
        AdminCall $call,
        CloudClient $cloud,
        bool $bodyCid = false,
        ?AdminAnswer $refusal = null,
        ?array $body = null,
        array $extra = []
    ): AdminAnswer {
        $cid = $cloud->connection()->cid;
        $body ??= $call->body;
        $inputs = [$call->query['cid'] ?? null, $call->params['cid'] ?? null];
        if ($bodyCid) {
            $inputs[] = $body['cid'] ?? null;
        }
        foreach ($inputs as $input) {
            if (!LocalCid::accepts($input, $extra)) {
                return $refusal ?? AdminAnswer::error(403, AdminResponse::ACCESS_DENIED);
            }
        }
        if ($bodyCid && null !== $body) {
            $body['cid'] = $cid;
        }
        $query = array_diff_key($call->query, array_flip(self::WORDPRESS_QUERY));
        foreach ($query as $name => $value) {
            // Only scalars go out: `?q[$ne]=` and `?q[]=` would reach the cloud's query parser as objects or lists.
            if (str_starts_with((string) $name, '_') || !is_scalar($value)) {
                unset($query[$name]);
            }
        }
        $query['cid'] = $cid;
        $params = $call->params;
        if (array_key_exists('cid', $params)) {
            $params['cid'] = $cid;
        }

        $answer = $cloud->dashboard($call->method, self::path($call->template, $params), $body, $query);

        return new AdminAnswer($answer->status, LocalCid::inAnswer($answer->body, $cid));
    }

    /**
     * S4: the moderation test, with the stored key in place of a masked one. The cloud tests its saved settings, not
     * the form's (admin-api §6 D3, C11).
     *
     * @throws CloudFailure
     */
    private function moderationTest(AdminCall $call, CloudClient $cloud): AdminAnswer
    {
        $body = $call->body ?? [];
        if (LocalCid::accepts($body['cid'] ?? null) && is_array($body['config'] ?? null)) {
            $body['config'] = $this->settings($cloud)->revealed('moderation', $body['config']);
        }

        return $this->forward($call, $cloud, bodyCid: true, body: $body);
    }

    /**
     * S5: the toxicity test, with the stored keys in place of masked ones (so the cloud item C13 is not needed).
     *
     * @throws CloudFailure
     */
    private function toxicityTest(AdminCall $call, CloudClient $cloud): AdminAnswer
    {
        $body = $call->body ?? [];
        if (LocalCid::accepts($call->param('cid'), ['new_client']) && is_array($body['toxicityConfig'] ?? null)) {
            try {
                $body['toxicityConfig'] = $this->settings($cloud)->revealed('toxicity', $body['toxicityConfig']);
            } catch (InvalidSettings $retype) {
                // Finding S-12: a new URL needs the key typed again; the cloud is not asked.
                return AdminAnswer::error(400, $retype->getMessage());
            }
        }

        return $this->forward($call, $cloud, body: $body, extra: ['new_client']);
    }

    /**
     * P1: the post list, its rows given the local aliases `commentsCount` and `deleted_at` (admin-api §6 D2), and the
     * sorts on those aliases sent as the fields they stand for.
     *
     * @throws CloudFailure
     */
    private function postList(AdminCall $call, CloudClient $cloud): AdminAnswer
    {
        $sort = $call->query['sort'] ?? null;
        if (is_string($sort) && isset(self::POST_SORTS[$sort])) {
            $query = ['sort' => self::POST_SORTS[$sort]] + $call->query;
            $call = new AdminCall($call->policy, $call->method, $call->template, $call->params, $query, $call->body);
        }
        $answer = $this->forward($call, $cloud);
        $posts = is_array($answer->body) ? ConfigTree::get($answer->body, ['data', 'posts']) : null;
        if (!is_array($posts)) {
            return $answer;
        }
        $body = $answer->body;
        foreach ($posts as $index => $post) {
            if (is_array($post)) {
                $body['data']['posts'][$index] = self::withPostAliases($post)
                    + ['deleted_at' => ConfigTree::get($post, ['deletion', 'movedToTrashAt'])];
            }
        }

        return new AdminAnswer($answer->status, $body, $answer->headers);
    }

    /**
     * P2: one post for the edit form. The cloud answers only part of its configuration (admin-api §6 D5); it is laid
     * over the site's post defaults read from the cloud and resolved as locally (EffectivePostConfig), so the form
     * sees effective values as in local mode (D71). What the cloud left out (limits, editing, language, …) shows the
     * site's values until the cloud answers the whole configuration (C11).
     *
     * @throws CloudFailure
     */
    private function postForm(AdminCall $call, CloudClient $cloud): AdminAnswer
    {
        $answer = $this->forward($call, $cloud);
        $data = is_array($answer->body) ? ($answer->body['data'] ?? null) : null;
        if ($answer->status >= 300 || !is_array($data)) {
            return $answer;
        }
        $overrides = [];
        foreach (is_array($data['config'] ?? null) ? $data['config'] : [] as $key => $value) {
            // The cloud fills a missing key with null, `{}` or `[]`: only what the post holds overrides the site.
            if (null !== $value && [] !== $value && !$value instanceof stdClass) {
                $overrides[$key] = $value;
            }
        }
        $data['config'] = EffectivePostConfig::resolve($this->settings($cloud)->postConfig(), $overrides);
        $body = $answer->body;
        $body['data'] = self::withPostAliases($data);

        return new AdminAnswer($answer->status, $body, $answer->headers);
    }

    /**
     * P3: the post form's save, with only the fields the cloud should write. A body without a valid entity is
     * answered here, as the local route answers it: the `edit_post` check ran against no post for it
     * (PostEditRights::allows(null)), so the cloud must not get to write one. The entity goes out in the lowercase
     * form the check used.
     *
     * @throws CloudFailure
     */
    private function postSave(AdminCall $call, CloudClient $cloud): AdminAnswer
    {
        $body = array_intersect_key($call->body ?? [], array_flip(self::POST_FIELDS));
        $entity = Input::objectId($body['entity'] ?? null);
        if (null === $entity) {
            $cid = $body['cid'] ?? null;
            if (!JsValue::truthy($cid)) {
                return AdminAnswer::message(400, 'CID missing');
            }

            return LocalCid::accepts($cid) ? AdminAnswer::message(400, 'Invalid entity ID.') : self::messageRefusal();
        }
        $body['entity'] = $entity;

        return $this->forward($call, $cloud, bodyCid: true, refusal: self::messageRefusal(), body: $body);
    }

    /**
     * A post with `commentsCount` from the cloud's `commentCount` when it has no value of its own (0 when the cloud
     * sent neither: its projections select the misspelt field, admin-api §6 D2, C11).
     *
     * @param array<mixed> $post
     * @return array<mixed>
     */
    private static function withPostAliases(array $post): array
    {
        if (!is_int($post['commentsCount'] ?? null)) {
            $post['commentsCount'] = is_int($post['commentCount'] ?? null) ? $post['commentCount'] : 0;
        }

        return $post;
    }

    /**
     * An answer whose profiles at a path are reduced to the local projection (strip, §3.5). `*` stands for every
     * item of a list.
     *
     * @param list<string> $path
     */
    private static function stripped(AdminAnswer $answer, array $path): AdminAnswer
    {
        if ($answer->status >= 300 || !is_array($answer->body)) {
            return $answer;
        }

        return new AdminAnswer($answer->status, self::project($answer->body, $path), $answer->headers);
    }

    /**
     * @param list<string> $path
     */
    private static function project(mixed $value, array $path): mixed
    {
        if ([] === $path) {
            return ProfileProjection::of($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $key = array_shift($path);
        if ('*' === $key) {
            return array_map(static fn (mixed $item): mixed => self::project($item, $path), $value);
        }
        if (array_key_exists($key, $value)) {
            $value[$key] = self::project($value[$key], $path);
        }

        return $value;
    }

    /**
     * The path of a route template with its parameters filled in: `/client/post/(?P<cid>…)/(?P<entity>…)/?` becomes
     * `/client/post/QU-…/<entity>` (the dashboard API's routes take the trailing slash or not).
     *
     * @param array<string, mixed> $params
     */
    private static function path(string $template, array $params): string
    {
        $path = (string) preg_replace_callback(
            '/\(\?P<([A-Za-z0-9_]+)>[^)]*\)/',
            static fn (array $match): string => rawurlencode(is_string($params[$match[1]] ?? null)
                ? $params[$match[1]] : ''),
            $template
        );

        return str_ends_with($path, '/?') ? substr($path, 0, -2) : $path;
    }

    /**
     * The local refusal of a `cid` on the routes whose original answered `{"message": …}` (P3, P4, P5).
     */
    private static function messageRefusal(): AdminAnswer
    {
        return AdminAnswer::message(403, AdminResponse::ACCESS_DENIED);
    }

    private function settings(CloudClient $cloud): CloudSettings
    {
        return $this->settings ??= new CloudSettings($cloud, $this->site);
    }
}
