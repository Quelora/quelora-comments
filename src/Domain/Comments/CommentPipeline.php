<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

use Closure;
use Quelora\Comments\Domain\Moderation\BannedWords;
use Quelora\Comments\Domain\Moderation\ContentModerator;
use Quelora\Comments\Domain\Moderation\DisallowedKeys;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\SpamFilter;
use Quelora\Comments\Domain\Moderation\ToxicityScorer;
use Quelora\Comments\Domain\Moderation\ToxicityVerdict;
use Quelora\Comments\Domain\Posts\PostTargets;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * `processCommentLogic` (specs/public-api.md §5.0, specs/services.md §1-§4): the checks every new comment, reply
 * and edit goes through, in the original's order and with its messages. A refusal is a 500, as the original's
 * thrown errors were, except the closed post, which the original never refused (decision D30).
 *
 * Differences from the original, each from a decision: the post's rules are its effective configuration (D19);
 * a closed post takes no new comment or reply (D30); banned words are enforced between the length check and the
 * toxicity check (D22); length is counted in UTF-16 units (D20); the language is the site's (D13) unless the post's
 * `language.auto_translate` is on and a detection provider is set up (D83); the toxicity scores are kept for the
 * comment (D25); WordPress's Disallowed Comment Keys refuse a text after the banned words
 * (D82). A new comment or reply is also checked by the site's spam filter (Akismet when the site runs it, product
 * scope "Akismet when present") after the local checks and before the paid provider checks, with the message of the
 * other content rejections.
 *
 * A text with a GIF (GifTokens) is refused with 403 while GIFs are off for the post: the site's GIF switch is off or
 * no Giphy key is stored (the widget then hides the picker and renders no GIF), or the post's effective
 * `comments.allowGif` is not true (decision D132; the original never checked it, specs/services.md §13.6). Extensions
 * (specs/gamification.md §11.1 item 7) may raise or lower a member's length limit, and refuse a text with a GIF from a
 * member they do not allow GIFs (403 with their message); both checks run right after the length check.
 */
final class CommentPipeline
{
    /**
     * Length limit when the post sets none, or sets 0 (JavaScript `limit || 200`).
     */
    private const DEFAULT_LIMIT = 200;

    /**
     * Message of every content rejection: banned words, disallowed keys and spam reuse the toxicity message so the
     * widget needs no new string.
     */
    private const BLOCKED = 'Your comment has been blocked due to inappropriate content.';

    /** The refusal of a text with a GIF while GIFs are off for the post (decision D132). */
    public const GIFS_OFF = 'GIFs are not allowed for this post.';

    /** @var Closure(): string */
    private Closure $language;

    /** @var Closure(): bool */
    private Closure $gifsOffered;

    /**
     * @param PostTargets      $targets   The post and its rules.
     * @param TextCleaner      $cleaner   The stored text.
     * @param BannedWords      $banned    The banned words filter.
     * @param DisallowedKeys   $disallowed WordPress's Disallowed Comment Keys.
     * @param SpamFilter       $spam      The spam filter of new comments and replies.
     * @param ToxicityScorer   $toxicity  The toxicity provider.
     * @param ContentModerator $moderator The moderation provider.
     * @param LanguageDetector $detector  The language detection provider (decision D83).
     * @param Closure(): string $language The site's two-letter language (decision D13).
     * @param Closure(): bool $gifsOffered Whether the site offers GIFs: its GIF switch is on and a Giphy key is
     *                              stored (GifSwitch::ready()).
     * @param ExtensionPoints|null $extensions The enabled extensions' length limit filters and GIF checks
     *                              (specs/gamification.md §9.2, §9.4); null for none.
     */
    public function __construct(
        private PostTargets $targets,
        private TextCleaner $cleaner,
        private BannedWords $banned,
        private DisallowedKeys $disallowed,
        private SpamFilter $spam,
        private ToxicityScorer $toxicity,
        private ContentModerator $moderator,
        private LanguageDetector $detector,
        Closure $language,
        Closure $gifsOffered,
        private ?ExtensionPoints $extensions = null
    ) {
        $this->language = $language;
        $this->gifsOffered = $gifsOffered;
    }

    /**
     * Runs the checks on a text for a post.
     *
     * @param mixed       $text     The `text` of the request body.
     * @param string|null $entity   The post's entity; null when the request's ids are invalid.
     * @param bool        $isReply  A reply (its own limit and switch) rather than a top-level comment.
     * @param CommentSender $sender The writer and the request's origin: the author of an edit, who is the one
     *                              editing. The disallowed keys check every text; the spam filter new ones only.
     * @param bool        $isNew    A new comment or reply, which a closed post refuses and the spam filter checks;
     *                              false for an edit.
     * @param (Closure(array<string, mixed>): ?Refusal)|null $beforeProviders The caller's own checks on the post's
     *                              effective configuration (an edit's permission and time limit), run before the
     *                              paid provider checks so a refused edit spends no tokens (specs/services.md §6.3,
     *                              "Order defect").
     * @throws DatabaseError
     */
    public function check(
        mixed $text,
        ?string $entity,
        bool $isReply,
        CommentSender $sender,
        bool $isNew = true,
        ?Closure $beforeProviders = null
    ): CommentDraft|Refusal {
        $cleaned = $this->cleaner->clean($text);
        if ('' === $cleaned) {
            return self::refuse($isReply ? 'Reply text is required.' : 'Comment text is required.');
        }
        if (null === $entity) {
            return self::refuse('Invalid entity or comment ID.');
        }
        $post = $this->targets->forWrite($entity);
        if (null === $post) {
            return self::refuse('Post not found.');
        }
        $config = $this->targets->config($post);
        if ('public' !== ($config['visibility'] ?? 'public')) {
            return self::refuse('This post is not public.');
        }
        if (false === self::value($config, 'interaction', $isReply ? 'allow_replies' : 'allow_comments')) {
            return self::refuse(
                $isReply ? 'Replies are not allowed for this post.' : 'Comments are not allowed for this post.'
            );
        }
        if ($isNew && 'closed' === ($config['comment_status'] ?? 'open')) {
            return new Refusal(403, 'Comments are closed for this post.');
        }
        $limit = self::limit(self::value($config, 'limits', $isReply ? 'reply_text' : 'comment_text'));
        if (null !== $this->extensions) {
            $limit = $this->extensions->commentLimit($limit, $sender->userId, $isReply);
        }
        if (JsString::length($cleaned) > $limit) {
            return self::refuse(sprintf('Text must not exceed %d characters.', $limit));
        }
        $gifs = $this->gifRefusal($cleaned, $config, $sender);
        if (null !== $gifs) {
            return $gifs;
        }
        if ($this->banned->found($cleaned, $this->targets->bannedWords($post))) {
            return self::refuse(self::BLOCKED);
        }
        // The site's Disallowed Comment Keys, a local check too, after the plugin's own list (decision D82).
        if ($this->disallowed->refuses($cleaned, $post->wpPostId, $sender)) {
            return self::refuse(self::BLOCKED);
        }
        $refused = null === $beforeProviders ? null : $beforeProviders($config);
        if (null !== $refused) {
            return $refused;
        }
        // Spam is checked after the local checks, so a text they refuse never leaves the site, and before toxicity
        // and moderation, so spam spends no provider request or tokens. Edits are not checked, as Akismet does not
        // check edits of native comments.
        if ($isNew && $this->spam->isSpam($cleaned, $isReply, $post->link, $sender)) {
            return self::refuse(self::BLOCKED);
        }
        $language = ($this->language)();
        $toxicity = $this->toxicity($cleaned, $config, $language);
        if ($toxicity instanceof Refusal) {
            return $toxicity;
        }
        $refused = $this->moderate($cleaned, $config);
        if (null !== $refused) {
            return $refused;
        }

        $detected = $this->detectLanguage($cleaned, $config, $language);

        return new CommentDraft($cleaned, $detected, $post, $toxicity->scores);
    }

    /**
     * The refusal of a text with a GIF, or null: while GIFs are off for the post (decision D132), then from a member
     * an extension does not allow GIFs, checked only while an extension decides who may use GIFs.
     *
     * @param array<string, mixed> $config The post's effective configuration.
     */
    private function gifRefusal(string $text, array $config, CommentSender $sender): ?Refusal
    {
        if (!GifTokens::found($text)) {
            return null;
        }
        if (true !== self::value($config, 'comments', 'allowGif') || !($this->gifsOffered)()) {
            return new Refusal(403, self::GIFS_OFF);
        }
        if (null === $this->extensions || !$this->extensions->checksGifs()) {
            return null;
        }
        $refusal = $this->extensions->gifRefusal($sender->userId);

        return null === $refusal ? null : new Refusal(403, $refusal);
    }

    /**
     * The language the comment stores (step 9): the site's, or the detected one when the post asks for it
     * (`language.auto_translate`) and a provider is set up. A failed detection gives `un` (fail open, §7).
     *
     * The original detected only when the author's locale differed from the default language; tokens carry no
     * locale here, and a member may write in any language, so every text of such a post is detected.
     *
     * @param array<string, mixed> $config The post's effective configuration.
     */
    private function detectLanguage(string $text, array $config, string $siteLanguage): string
    {
        if (true !== self::value($config, 'language', 'auto_translate')) {
            return $siteLanguage;
        }

        return $this->detector->detect($text) ?? $siteLanguage;
    }

    /**
     * Toxicity, when the post asks for it (step 7): the verdict, whose scores the comment stores (decision D25), or
     * the refusal.
     *
     * @param array<string, mixed> $config The post's effective configuration.
     */
    private function toxicity(string $text, array $config, string $language): ToxicityVerdict|Refusal
    {
        if (true !== self::value($config, 'moderation', 'enable_toxicity_filter')) {
            return ToxicityVerdict::unscored();
        }
        try {
            $verdict = $this->toxicity->score($text, $language);
        } catch (ModerationFailure) {
            return self::refuse('Error analyzing toxicity');
        }

        return $verdict->polite ? $verdict : self::refuse(self::BLOCKED);
    }

    /**
     * The language model, when the post asks for it (step 8).
     *
     * @param array<string, mixed> $config The post's effective configuration.
     */
    private function moderate(string $text, array $config): ?Refusal
    {
        if (true === self::value($config, 'moderation', 'enable_content_moderation')) {
            $prompt = self::value($config, 'moderation', 'moderation_prompt');
            try {
                $verdict = $this->moderator->moderate($text, is_string($prompt) ? $prompt : '');
            } catch (ModerationFailure) {
                return self::refuse('Error analyzing moderation');
            }
            if (!$verdict->approved) {
                return self::refuse($verdict->reason);
            }
        }

        return null;
    }

    /**
     * The limit as JavaScript's `limit || 200` reads it: a positive number counts, anything else is 200.
     */
    private static function limit(mixed $value): int
    {
        return (is_int($value) || is_float($value)) && $value > 0 ? (int) floor($value) : self::DEFAULT_LIMIT;
    }

    /**
     * A field of a configuration block, or null.
     *
     * @param array<string, mixed> $config
     */
    private static function value(array $config, string $block, string $field): mixed
    {
        $values = $config[$block] ?? null;

        return is_array($values) ? ($values[$field] ?? null) : null;
    }

    /**
     * A refusal as the original's thrown pipeline errors answered: 500 with the message.
     */
    private static function refuse(string $message): Refusal
    {
        return new Refusal(500, $message);
    }
}
