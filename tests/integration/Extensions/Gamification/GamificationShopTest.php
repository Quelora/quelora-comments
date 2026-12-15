<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\Shop\StoreRefused;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * The members' shop of task 7.4 (specs/gamification.md §5.6–§5.11, §8.4, §9) through the public API: the listed
 * items, purchases (coins, ledger, inventory), equip, unequip and use, the frame, level and name color in threads,
 * the length bonus, the GIF unlock, and purchases that meet another payment at the member's lock, which never take
 * the balance below zero nor create a second row for one item.
 */
final class GamificationShopTest extends ShopTestCase
{
    public function test_the_shop_lists_the_items_for_sale_in_order(): void
    {
        $this->item([
            'name' => 'Wide',
            'effectType' => 'CHAR_LIMIT_INCREASE',
            'metadata' => ['value' => 100],
            'order' => 2,
        ]);
        $this->item([
            'name' => 'Teal',
            'effectType' => 'NICKNAME_COLOR',
            'metadata' => ['value' => '#119988'],
            'order' => 1,
        ]);
        $this->item([
            'name' => 'Cheap teal',
            'effectType' => 'NICKNAME_COLOR',
            'metadata' => ['value' => '#119989'],
            'order' => 1,
            'priceCoins' => 1,
        ]);
        $this->item([
            'name' => 'Hidden',
            'effectType' => 'NICKNAME_COLOR',
            'metadata' => ['value' => '#000000'],
            'active' => false,
        ]);
        $this->item(['name' => 'Ghost', 'effectType' => 'GHOST_MODE', 'active' => true]);
        $this->item(['name' => 'GIFs', 'effectType' => 'UNLOCK_MEDIA_GIF']);
        $this->item(['name' => 'Freeze', 'effectType' => 'STREAK_FREEZE', 'order' => 3]);

        $answer = $this->read('/gamification/shop', $this->user1['token']);

        $this->assertSame(200, $answer->get_status());
        $body = $this->body($answer);
        $this->assertSame(['items'], array_keys($body), 'The cloud\'s double nesting (G32).');
        $this->assertSame(['items', 'currency'], array_keys($body['items']));
        $this->assertSame(['name' => 'Coins', 'singularName' => 'Coin', 'symbol' => '🪙'], $body['items']['currency']);
        // Unsupported effects, inactive items and the GIF unlock while it is not required are left out.
        $this->assertSame(['Cheap teal', 'Teal', 'Wide', 'Freeze'], array_column($body['items']['items'], 'name'));
        $teal = $body['items']['items'][1];
        $this->assertSame(
            [
                '_id',
                'name',
                'priceCoins',
                'type',
                'effectType',
                'metadata',
                'category',
                'active',
                'order',
                'created_at',
            ],
            array_keys($teal)
        );
        $this->assertSame(['value' => '#119988'], $teal['metadata']);
        $this->assertSame(
            ['PERMANENT', 'COSMETIC', true, 1],
            [$teal['type'], $teal['category'], $teal['active'], $teal['order']]
        );
        $this->assertSame(401, $this->read('/gamification/shop', null)->get_status(), 'The token is required.');

        $this->requireGifUnlock(true);
        $this->assertContains('GIFs', $this->shopNames($this->user1['token']));
    }

    public function test_a_member_buys_an_item_once(): void
    {
        $profileId = $this->fund($this->user1, 100);
        [$coins] = $this->totals($profileId);
        $frame = $this->frame('Gold ring', 30);

        $bought = $this->buy($this->user1['token'], $frame);

        $this->assertSame(200, $bought->get_status(), (string) wp_json_encode($bought->get_data()));
        $body = $this->body($bought);
        $this->assertSame(['success', 'balance', 'item', 'currency'], array_keys($body));
        $this->assertSame([true, $coins - 30, $frame], [$body['success'], $body['balance'], $body['item']['_id']]);
        $this->assertSame([$coins - 30], array_slice($this->totals($profileId), 0, 1));
        $db = $this->db();
        $spend = $db->get_row($db->prepare(
            'SELECT amount, type, source, reference_id, description FROM %i WHERE profile_id = %s AND source = %s',
            $this->gamificationTables->name(GamificationTables::LEDGERS),
            $profileId,
            'SHOP'
        ), ARRAY_A);
        $this->assertSame(
            [
                'amount' => '-30',
                'type' => 'SPEND',
                'source' => 'SHOP',
                'reference_id' => $frame,
                'description' => 'Bought: Gold ring',
            ],
            $spend
        );
        $inventory = $this->inventory($this->user1['token']);
        $this->assertCount(1, $inventory);
        $this->assertSame(
            ['_id', 'profile_id', 'item_id', 'quantity', 'isActive', 'metadata', 'created_at'],
            array_keys($inventory[0])
        );
        $this->assertSame([$profileId, $frame, 1, false], [
            $inventory[0]['profile_id'],
            $inventory[0]['item_id']['_id'],
            $inventory[0]['quantity'],
            $inventory[0]['isActive'],
        ]);

        $again = $this->buy($this->user1['token'], $frame);

        $this->assertRefusedWith(StoreRefused::ALREADY_OWNED, $again);
        $this->assertSame([$coins - 30], array_slice($this->totals($profileId), 0, 1), 'No coins taken (G22).');
        $this->assertSame([], $this->inventory($this->user2['token']));
    }

    public function test_the_store_refuses_with_the_clouds_texts(): void
    {
        $profileId = $this->fund($this->user1, 5);
        $this->setBalance($profileId, 5);
        $dear = $this->frame('Dear', 50);
        $freeze = $this->item(['name' => 'Freeze', 'effectType' => 'STREAK_FREEZE', 'priceCoins' => 1]);
        $ghost = $this->item(['name' => 'Ghost', 'effectType' => 'GHOST_MODE']);
        $gif = $this->item(['name' => 'GIFs', 'effectType' => 'UNLOCK_MEDIA_GIF', 'priceCoins' => 1]);
        $token = $this->user1['token'];

        $this->assertRefusedWith(StoreRefused::ITEM_NOT_FOUND, $this->buy($token, 'not-an-id'));
        $this->assertRefusedWith(StoreRefused::ITEM_NOT_FOUND, $this->buy($token, str_repeat('a', 24)));
        $this->assertRefusedWith(StoreRefused::ITEM_NOT_FOUND, $this->buy($token, $ghost));
        $this->assertRefusedWith(
            StoreRefused::ITEM_NOT_FOUND,
            $this->buy($token, $gif),
            'Not sold while not required.'
        );
        $this->assertRefusedWith(StoreRefused::INSUFFICIENT, $this->buy($token, $dear));
        $this->assertRefusedWith(StoreRefused::INSUFFICIENT, $this->buy($this->user2['token'], $freeze), 'No row yet.');
        $this->assertSame(200, $this->buy($token, $freeze)->get_status());
        $freezeRow = $this->rowOf($token, $freeze);

        $this->assertRefusedWith(StoreRefused::CONSUMABLE, $this->act('equip', $token, $freezeRow));
        $this->assertRefusedWith(
            StoreRefused::NOT_IN_INVENTORY,
            $this->act('equip', $this->user2['token'], $freezeRow)
        );
        $this->assertRefusedWith(StoreRefused::NOT_IN_INVENTORY, $this->act('unequip', $token, 'nope'));
        $this->assertRefusedWith(StoreRefused::NOT_AVAILABLE, $this->act('use', $this->user2['token'], $freezeRow));
        $this->setBalance($profileId, 100);
        $this->assertSame(200, $this->buy($token, $dear)->get_status());
        $this->assertRefusedWith(StoreRefused::NOT_CONSUMABLE, $this->act('use', $token, $this->rowOf($token, $dear)));
        $this->assertSame(
            401,
            $this->write('POST', '/gamification/buy', 'bad-token', ['itemId' => $dear])->get_status()
        );
    }

    public function test_an_equipped_frame_and_color_show_in_the_thread(): void
    {
        $this->fund($this->user1, 100);
        $gold = $this->frame('Gold', 10, 'SQUARED');
        $silver = $this->frame('Silver', 10, 'CIRCULAR');
        $color = $this->item([
            'name' => 'Teal',
            'effectType' => 'NICKNAME_COLOR',
            'metadata' => ['value' => '#119988'],
        ]);
        $token = $this->user1['token'];
        foreach ([$gold, $silver, $color] as $item) {
            $this->assertSame(200, $this->buy($token, $item)->get_status());
        }
        $before = $this->authorOf($this->user1['profile']->id);
        $this->assertSame([null, null, 'Novice', 0], [
            $before['avatarFrameUrl'],
            $before['avatarFrameType'],
            $before['levelName'],
            $before['levelOrder'],
        ]);
        $this->assertArrayNotHasKey('nameColor', $before);

        $equipped = $this->act('equip', $token, $this->rowOf($token, $gold));

        $this->assertSame(200, $equipped->get_status(), (string) wp_json_encode($equipped->get_data()));
        $body = $this->body($equipped);
        $this->assertSame(['success', 'equipped'], array_keys($body));
        $this->assertTrue($body['equipped']['isActive']);
        $goldImage = $body['equipped']['item_id']['metadata']['assetUrl'];
        $profile = $this->authorOf($this->user1['profile']->id);
        $this->assertSame([$goldImage, 'SQUARED'], [$profile['avatarFrameUrl'], $profile['avatarFrameType']]);

        // One frame at a time: the other one comes off.
        $this->act('equip', $token, $this->rowOf($token, $silver));
        $this->act('equip', $token, $this->rowOf($token, $color));
        $active = array_column(
            array_map(
                static fn (array $row): array => ['name' => $row['item_id']['name'], 'active' => $row['isActive']],
                $this->inventory($token)
            ),
            'active',
            'name'
        );
        $this->assertSame(['Gold' => false, 'Silver' => true, 'Teal' => true], $active);
        $profile = $this->authorOf($this->user1['profile']->id);
        $this->assertSame('CIRCULAR', $profile['avatarFrameType']);
        $this->assertNotSame($goldImage, $profile['avatarFrameUrl']);
        $this->assertSame('#119988', $profile['nameColor']);

        // Unequipping the worn frame leaves the level's frame, round (§8.4).
        $levelFrame = $this->image();
        $levels = $this->body($this->admin('GET', '/gamification/levels'));
        $this->admin('POST', '/gamification/levels', [], ['_id' => $levels[0]['_id'], 'avatarFrameUrl' => $levelFrame]);
        $unequipped = $this->act('unequip', $token, $this->rowOf($token, $silver));
        $this->assertSame(['success', 'unequipped'], array_keys($this->body($unequipped)));
        $this->assertFalse($this->body($unequipped)['unequipped']['isActive']);
        $profile = $this->authorOf($this->user1['profile']->id);
        $this->assertSame([$levelFrame, 'CIRCULAR'], [$profile['avatarFrameUrl'], $profile['avatarFrameType']]);
        $row = $this->profileRow($this->user1['profile']->id) ?? [];
        $this->assertNull($row['equippedFrame_assetUrl']);
        // Unequipping a frame not worn changes nothing.
        $this->act('equip', $token, $this->rowOf($token, $gold));
        $this->act('unequip', $token, $this->rowOf($token, $silver));
        $this->assertSame($goldImage, $this->authorOf($this->user1['profile']->id)['avatarFrameUrl']);
        // A member without a gamification row keeps the core's values.
        $this->postComment($this->user2['token'], 'No points yet');
        $other = $this->authorOf($this->user2['profile']->id);
        $this->assertSame([null, null], [$other['avatarFrameUrl'], $other['levelName']]);
    }

    public function test_length_increases_add_up(): void
    {
        $this->fund($this->user1, 100);
        $wide = $this->item(['name' => 'Wide', 'effectType' => 'CHAR_LIMIT_INCREASE', 'metadata' => ['value' => 100]]);
        $token = $this->user1['token'];
        $long = str_repeat('a', 350);
        $path = '/comments/' . $this->post->entity . '/comment';

        $this->assertSame(500, $this->write('POST', $path, $token, ['text' => $long])->get_status());
        $this->assertSame(200, $this->buy($token, $wide)->get_status());
        $this->assertSame(200, $this->buy($token, $wide)->get_status(), 'A length increase stacks (G23).');
        $row = $this->inventory($token)[0];
        $this->assertSame([2, true], [$row['quantity'], $row['isActive']]);

        $mine = $this->write('POST', $path, $token, ['text' => $long]);
        $tooLong = $this->write('POST', $path, $token, ['text' => str_repeat('a', 401)]);
        $theirs = $this->write('POST', $path, $this->user2['token'], ['text' => $long]);

        $this->assertSame(201, $mine->get_status(), (string) wp_json_encode($mine->get_data()));
        $this->assertSame(['message' => 'Text must not exceed 400 characters.'], $this->body($tooLong));
        $this->assertSame(['message' => 'Text must not exceed 200 characters.'], $this->body($theirs));
        $effects = $this->body($this->read('/gamification/me', $token))['activeEffects'];
        $this->assertSame(['CHAR_LIMIT_INCREASE' => ['value' => 200]], $effects);
    }

    public function test_the_gif_unlock_opens_gifs_when_the_site_requires_it(): void
    {
        // The site offers GIFs (decision D132), so only the unlock decides.
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['giphy' => ['apiKey' => 'synthetic-giphy-key-0004', 'searchUrl' => '', 'trendingUrl' => '']]);
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['comments' => ['allowGif' => true]]);
        $this->registerAgain();
        $this->fund($this->user1, 100);
        $this->fund($this->user2, 0);
        $before = $this->config();
        $this->assertSame(['gifRequiresItem' => false], $before['gamification']);
        $gifComment = ['text' => 'Look ![GIF](giphy|abc123)'];
        $path = '/comments/' . $this->post->entity . '/comment';
        $this->assertSame(201, $this->write('POST', $path, $this->user1['token'], $gifComment)->get_status());

        $this->requireGifUnlock(true);

        $after = $this->config();
        $this->assertSame(['gifRequiresItem' => true], $after['gamification']);
        $this->assertNotSame($before['configVersion'], $after['configVersion']);
        $refused = $this->write('POST', $path, $this->user1['token'], $gifComment);
        $this->assertSame(
            [403, ['message' => GamificationExtension::GIFS_LOCKED]],
            [$refused->get_status(), $this->body($refused)]
        );
        $gif = $this->item(['name' => 'GIFs', 'effectType' => 'UNLOCK_MEDIA_GIF', 'priceCoins' => 5]);
        $this->assertSame(200, $this->buy($this->user1['token'], $gif)->get_status());
        $this->assertSame(
            403,
            $this->write('POST', $path, $this->user1['token'], $gifComment)->get_status(),
            'Owned, not on.'
        );
        $this->act('equip', $this->user1['token'], $this->rowOf($this->user1['token'], $gif));

        $this->assertSame(201, $this->write('POST', $path, $this->user1['token'], $gifComment)->get_status());
        $this->assertSame(403, $this->write('POST', $path, $this->user2['token'], $gifComment)->get_status());
        $this->assertSame(201, $this->write('POST', $path, $this->user2['token'], ['text' => 'No GIF'])->get_status());

        update_option(OptionNames::MODE, 'cloud');
        $this->registerAgain();
        $this->assertArrayNotHasKey('gamification', $this->config(), 'Cloud mode: the cloud\'s configuration.');
    }

    public function test_a_streak_freeze_is_used_one_at_a_time(): void
    {
        $profileId = $this->fund($this->user1, 100);
        $freeze = $this->item(['name' => 'Freeze', 'effectType' => 'STREAK_FREEZE', 'priceCoins' => 5]);
        $token = $this->user1['token'];
        $this->buy($token, $freeze);
        $this->buy($token, $freeze);
        $rowId = $this->rowOf($token, $freeze);
        $freezes = (int) ($this->profileRow($profileId)['streaks_freezeInventory'] ?? 0);

        $first = $this->act('use', $token, $rowId);

        $this->assertSame(['success' => true, 'remaining' => 1, 'effect' => 'STREAK_FREEZE'], $this->body($first));
        $this->assertSame($freezes + 1, (int) ($this->profileRow($profileId)['streaks_freezeInventory'] ?? 0));
        $this->assertSame(
            ['success' => true, 'remaining' => 0, 'effect' => 'STREAK_FREEZE'],
            $this->body($this->act('use', $token, $rowId))
        );
        $this->assertSame([], $this->inventory($token), 'The row goes at zero.');
        $this->assertRefusedWith(StoreRefused::NOT_AVAILABLE, $this->act('use', $token, $rowId));
        $this->assertSame($freezes + 2, (int) ($this->profileRow($profileId)['streaks_freezeInventory'] ?? 0));
    }

    public function test_a_purchase_that_meets_another_payment_never_takes_the_balance_below_zero(): void
    {
        $profileId = $this->fund($this->user1, 0);
        $this->setBalance($profileId, 100);
        $frame = $this->frame('Contested', 80);
        $profiles = $this->gamificationTables->name(GamificationTables::PROFILES);
        $queries = [];
        // Another purchase of 50 commits while this one waits for the member's lock.
        $competitor = function (string $query) use ($profiles, $profileId, &$queries): string {
            if (str_contains($query, $profiles)) {
                $queries[] = $query;
                if (1 === count($queries)) {
                    $this->setBalance($profileId, 50);
                }
            }

            return $query;
        };

        add_filter('query', $competitor);
        try {
            $answer = $this->buy($this->user1['token'], $frame);
        } finally {
            remove_filter('query', $competitor);
        }

        // The member's row is the first thing a purchase touches, and it locks it.
        $this->assertStringEndsWith('FOR UPDATE', $queries[0]);
        $this->assertRefusedWith(StoreRefused::INSUFFICIENT, $answer);
        $this->assertGreaterThanOrEqual(0, $this->totals($profileId)[0]);
        $this->assertSame(0, $this->countRows(GamificationTables::INVENTORIES, $profileId));
        $this->assertSame([], $this->inventory($this->user1['token']));
    }

    public function test_the_debit_is_conditional_even_past_the_lock(): void
    {
        $profileId = $this->fund($this->user1, 0);
        $this->setBalance($profileId, 100);
        $frame = $this->frame('Guarded', 80);
        $ledgerRows = $this->countRows(GamificationTables::LEDGERS, $profileId);
        $debits = 0;
        // Should anything change the balance between the read and the debit, the debit itself refuses.
        $competitor = function (string $query) use ($profileId, &$debits): string {
            if (str_contains($query, 'walletBalance = walletBalance - ')) {
                ++$debits;
                $this->setBalance($profileId, 10);
            }

            return $query;
        };

        add_filter('query', $competitor);
        try {
            $answer = $this->buy($this->user1['token'], $frame);
        } finally {
            remove_filter('query', $competitor);
        }

        $this->assertSame(1, $debits);
        $this->assertRefusedWith(StoreRefused::INSUFFICIENT, $answer);
        $this->assertGreaterThanOrEqual(0, $this->totals($profileId)[0]);
        $this->assertSame(0, $this->countRows(GamificationTables::INVENTORIES, $profileId));
        $this->assertSame($ledgerRows, $this->countRows(GamificationTables::LEDGERS, $profileId));
    }

    public function test_a_second_purchase_of_one_item_never_creates_a_second_row(): void
    {
        $profileId = $this->fund($this->user1, 100);
        [$coins] = $this->totals($profileId);
        $frame = $this->frame('Once', 10);
        $inventories = $this->gamificationTables->name(GamificationTables::INVENTORIES);
        $profiles = $this->gamificationTables->name(GamificationTables::PROFILES);
        $done = false;
        // The same purchase in another request commits first: its row is there when this one locks.
        $competitor = function (string $query) use ($profiles, $inventories, $profileId, $frame, &$done): string {
            if (!$done && str_contains($query, $profiles)) {
                $done = true;
                $this->db()->insert($inventories, [
                    '_id' => str_repeat('b', 24),
                    'profile_id' => $profileId,
                    'item_id' => $frame,
                    'quantity' => 1,
                    'isActive' => 0,
                    'metadata' => '{}',
                    'created_at' => '2026-01-01 00:00:00.000',
                ]);
            }

            return $query;
        };

        add_filter('query', $competitor);
        try {
            $answer = $this->buy($this->user1['token'], $frame);
        } finally {
            remove_filter('query', $competitor);
        }

        $this->assertRefusedWith(StoreRefused::ALREADY_OWNED, $answer);
        $this->assertSame($coins, $this->totals($profileId)[0]);
    }

    public function test_the_shop_has_no_route_in_cloud_mode(): void
    {
        update_option(OptionNames::MODE, 'cloud');
        foreach (['/gamification/shop', '/gamification/inventory'] as $path) {
            $answer = $this->read($path, $this->user1['token']);
            $this->assertSame(
                [404, 'rest_no_route'],
                [$answer->get_status(), $answer->get_data()['code'] ?? null],
                $path
            );
        }
    }

    /**
     * The profile object of the member's latest comment in the thread, as a reader sees it.
     *
     * @return array<string, mixed>
     */
    private function authorOf(string $profileId): array
    {
        $this->newRequest();
        $thread = $this->body($this->dispatch('GET', '/posts/' . $this->post->entity . '/thread'));
        $found = null;
        foreach ($thread['comments']['list'] as $comment) {
            if (($comment['profile']['_id'] ?? null) === $profileId) {
                $found ??= $comment['profile'];
            }
        }
        $this->assertNotNull($found, 'No comment of the member in the thread.');

        return $found;
    }

    /**
     * The `/config` body.
     *
     * @return array<string, mixed>
     */
    private function config(): array
    {
        $this->newRequest();
        $answer = $this->dispatch('GET', '/config');
        $this->assertSame(200, $answer->get_status());

        return $this->body($answer);
    }
}
