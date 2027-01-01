<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Admin;

use Quelora\Comments\Admin\MigrationErrorNotice;
use Quelora\Comments\Admin\Notices\UpdateMessage;
use Quelora\Comments\Admin\Notices\UserNotices;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * The admin app's notice slot (task 5.9, decisions D101, D102): dismissals and the "What's new" version are kept per
 * user, the changelog comes from the bundled readme, and nothing promotional reaches WordPress's site-wide notices.
 */
final class NoticesTest extends AdminRoutesTestCase
{
    public function test_no_site_wide_notice_is_promotional(): void
    {
        global $wp_filter;
        $plugin = [];
        foreach ($wp_filter['admin_notices']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                $owner = is_array($function) ? $function[0] : $function;
                $class = is_object($owner) ? get_class($owner) : (is_string($owner) ? $owner : '');
                if (str_starts_with($class, 'Quelora\\Comments\\')) {
                    $plugin[] = $class;
                }
            }
        }

        $this->assertSame(
            [MigrationErrorNotice::class],
            $plugin,
            'The plugin\'s only admin_notices callback is the error of a failed database migration (D101).'
        );
    }

    public function test_the_update_row_shows_the_readmes_upgrade_notice_only(): void
    {
        $hooks = array_keys(array_filter(
            $GLOBALS['wp_filter'],
            static fn (string $hook): bool => str_starts_with($hook, 'in_plugin_update_message-'),
            ARRAY_FILTER_USE_KEY
        ));
        $this->assertSame(['in_plugin_update_message-' . plugin_basename(QUELORA_COMMENTS_FILE)], $hooks);

        $message = new UpdateMessage('quelora-comments/quelora-comments.php');
        $this->assertSame('', $this->output($message, (object) []), 'No notice in the readme: nothing.');
        $this->assertSame(
            '<br><strong>Upgrade notice:</strong> Run the &lt;b&gt;migration&lt;/b&gt; after updating.',
            $this->output(
                $message,
                (object) ['upgrade_notice' => '<p>Run the &lt;b&gt;migration&lt;/b&gt; after updating.</p>']
            )
        );
        $long = $this->output($message, (object) ['upgrade_notice' => str_repeat('a', 400)]);
        $this->assertStringEndsWith(str_repeat('a', 300) . '…', $long, 'At most 300 characters.');
    }

    public function test_dismissals_and_the_seen_version_are_kept_per_user(): void
    {
        $first = self::factory()->user->create(['role' => 'administrator']);
        $second = self::factory()->user->create(['role' => 'administrator']);
        $before = new UserNotices('1.0.0');
        $after = new UserNotices('1.1.0');

        $this->assertSame(
            [
                'promotionDismissed' => false,
                'reviewDue' => false,
                'whatsNew' => ['version' => '1.0.0', 'seen' => null, 'unseen' => false],
            ],
            $before->forUser($first),
            'Reading does not remember.'
        );
        $this->assertSame('1.0.0', $before->forUser($first, true)['whatsNew']['seen'], 'A first visit is silent.');
        $this->assertTrue($after->forUser($first, true)['whatsNew']['unseen'], 'An update is new to the user.');
        $this->assertFalse($after->forUser($second, true)['whatsNew']['unseen'], 'A new user starts at this one.');

        $this->assertTrue($after->dismiss($first, UserNotices::WHATS_NEW));
        $this->assertTrue($after->dismiss($first, UserNotices::PROMOTION));
        $this->assertFalse($after->dismiss($first, 'unknown'));

        $this->assertSame(
            [
                'promotionDismissed' => true,
                'reviewDue' => false,
                'whatsNew' => ['version' => '1.1.0', 'seen' => '1.1.0', 'unseen' => false],
            ],
            $after->forUser($first, true)
        );
        $this->assertFalse($after->forUser($second)['promotionDismissed'], 'Another user still sees it.');
    }

    public function test_a_review_is_asked_for_after_two_weeks_on_a_site_in_use_until_dismissed(): void
    {
        $user = self::factory()->user->create(['role' => 'administrator']);
        $asked = 0;
        $inUse = true;
        $notices = new UserNotices('1.0.0', static function () use (&$asked, &$inUse): bool {
            $asked++;

            return $inUse;
        });

        $this->assertFalse($notices->forUser($user, true)['reviewDue'], 'Not on the first visit.');
        $this->assertSame(0, $asked, 'The comments are counted only when the rest holds.');

        $stored = get_user_option(UserNotices::OPTION, $user);
        $stored['since'] = time() - UserNotices::REVIEW_AFTER;
        update_user_option($user, UserNotices::OPTION, $stored);
        $this->assertTrue($notices->forUser($user, true)['reviewDue']);
        $inUse = false;
        $this->assertFalse($notices->forUser($user, true)['reviewDue'], 'A site without comments is not asked.');
        $this->assertFalse((new UserNotices('1.0.0'))->forUser($user)['reviewDue']);

        $inUse = true;
        $this->assertTrue($notices->dismiss($user, UserNotices::REVIEW));
        $this->assertFalse($notices->forUser($user, true)['reviewDue'], 'Dismissed for good.');
    }

    public function test_a_user_of_an_earlier_version_starts_the_two_weeks_with_the_update(): void
    {
        $user = self::factory()->user->create(['role' => 'administrator']);
        update_user_option($user, UserNotices::OPTION, ['version' => '1.0.0']);

        $seen = (new UserNotices('1.1.0', static fn (): bool => true))->forUser($user, true);

        $this->assertFalse($seen['reviewDue']);
        $this->assertTrue($seen['whatsNew']['unseen'], 'The last seen version is kept.');
        $this->assertEqualsWithDelta(time(), get_user_option(UserNotices::OPTION, $user)['since'], 5);
    }

    public function test_the_routes_serve_the_changelog_and_keep_dismissals(): void
    {
        $user = $this->logIn('editor');

        $whatsNew = $this->body($this->call('GET', '/whats-new'));
        $this->assertTrue($whatsNew['success']);
        $this->assertSame(QUELORA_COMMENTS_VERSION, $whatsNew['version']);
        $this->assertSame(QUELORA_COMMENTS_VERSION, $whatsNew['releases'][0]['version'], 'From the bundled readme.');
        $this->assertNotSame([], $whatsNew['releases'][0]['items']);

        $dismissed = $this->call('POST', '/notices/dismiss', ['notice' => UserNotices::PROMOTION]);
        $this->assertSame(200, $dismissed->get_status());
        $this->assertTrue((new UserNotices(QUELORA_COMMENTS_VERSION))->forUser($user)['promotionDismissed']);

        $invalid = $this->call('POST', '/notices/dismiss', ['notice' => 'banner']);
        $this->assertSame(400, $invalid->get_status());
        $this->assertSame('invalid_notice', $this->body($invalid)['code']);

        $this->logIn('subscriber');
        $this->assertSame(403, $this->call('GET', '/whats-new')->get_status());
        $this->assertSame(403, $this->call('POST', '/notices/dismiss', ['notice' => 'whats-new'])->get_status());
    }

    private function output(UpdateMessage $message, object $response): string
    {
        ob_start();
        $message->render([], $response);

        return (string) ob_get_clean();
    }
}
