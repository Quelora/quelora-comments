<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Gamification\Admin\ShopItemsController;
use WP_REST_Response;

/**
 * The shop's admin routes of task 7.4 (specs/gamification.md §6.11, §6.12): items created, changed and deleted with
 * their fields checked per effect, images uploaded by content, an owned item that keeps its effect and cannot be
 * deleted, a frame's new image reaching its wearers, and images deleted once nothing names them.
 */
final class GamificationShopAdminTest extends ShopTestCase
{
    public function test_items_are_created_listed_and_changed(): void
    {
        $image = $this->image();
        $created = $this->admin('POST', '/gamification/shop/items', [], [
            'name' => '  Gold ring ',
            'description' => 'Shiny',
            'priceCoins' => '25',
            'effectType' => 'PROFILE_FRAME',
            'metadata' => ['assetUrl' => $image, 'shape' => 'SQUARED', 'extra' => 'dropped'],
            'cid' => 'ignored',
        ]);

        $this->assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $item = $this->body($created)['item'];
        $this->assertSame(
            ['_id', 'cid', 'name', 'description', 'priceCoins', 'type', 'effectType', 'metadata', 'category', 'active',
                'order', 'created_at', 'translations', '__v'],
            array_keys($item)
        );
        $this->assertSame(
            ['Gold ring', 25, 'PERMANENT', 'UTILITY', true, 0, ['assetUrl' => $image, 'shape' => 'SQUARED']],
            [$item['name'], $item['priceCoins'], $item['type'], $item['category'], $item['active'], $item['order'],
                $item['metadata']]
        );
        $second = $this->item(['name' => 'Freeze', 'effectType' => 'STREAK_FREEZE', 'priceCoins' => 0]);
        $ghost = $this->item([
            'name' => 'Ghost',
            'effectType' => 'GHOST_MODE',
            'metadata' => ['any' => ['thing' => 1]],
        ]);

        $list = $this->body($this->admin('GET', '/gamification/shop/items'));
        $this->assertSame(['Gold ring', 'Freeze', 'Ghost'], array_column($list, 'name'));
        $this->assertSame(
            ['CONSUMABLE', ['value' => 1], 1],
            [$list[1]['type'], $list[1]['metadata'], $list[1]['order']]
        );
        $this->assertSame(
            [false, ['any' => ['thing' => 1]]],
            [$list[2]['active'], $list[2]['metadata']],
            'Stored, never sold.'
        );

        $changed = $this->admin('PUT', '/gamification/shop/items/' . $item['_id'], [], [
            'priceCoins' => 40,
            'active' => false,
            'order' => 9,
            'description' => '',
        ]);
        $this->assertSame(200, $changed->get_status());
        $after = $this->body($changed)['item'];
        $this->assertSame([40, false, 9, ['assetUrl' => $image, 'shape' => 'SQUARED']], [
            $after['priceCoins'],
            $after['active'],
            $after['order'],
            $after['metadata'],
        ]);
        $this->assertArrayNotHasKey('description', $after);
        $this->assertFalse(
            $this->body(
                $this->admin('PUT', '/gamification/shop/items/' . $ghost, [], ['active' => true])
            )['item']['active']
        );
        $this->assertSame(
            [404, ['success' => false, 'message' => 'Item not found', 'error' => 'Item not found']],
            [
                $this->admin(
                    'PUT',
                    '/gamification/shop/items/' . str_repeat('a', 24),
                    [],
                    ['name' => 'X']
                )->get_status(),
                $this->body($this->admin('PUT', '/gamification/shop/items/nope', [], ['name' => 'X'])),
            ]
        );
        $this->assertSame(['success' => true, 'message' => 'Item deleted'], $this->body(
            $this->admin('DELETE', '/gamification/shop/items/' . $second)
        ));
        $this->assertSame(['success' => true, 'message' => 'Item deleted'], $this->body(
            $this->admin('DELETE', '/gamification/shop/items/' . $second)
        ), 'An unknown id answers success.');
    }

    public function test_invalid_items_are_refused(): void
    {
        $image = $this->image();
        $frame = ['name' => 'Frame', 'priceCoins' => 1, 'effectType' => 'PROFILE_FRAME'];
        $cases = [
            'Invalid item name' => ['name' => '', 'priceCoins' => 1, 'effectType' => 'STREAK_FREEZE'],
            'Invalid price' => ['name' => 'X', 'priceCoins' => -1, 'effectType' => 'STREAK_FREEZE'],
            'Invalid effect type' => ['name' => 'X', 'priceCoins' => 1, 'effectType' => 'FLY'],
            'This effect needs a consumable item' => [
                'name' => 'X',
                'priceCoins' => 1,
                'effectType' => 'STREAK_FREEZE',
                'type' => 'PERMANENT',
            ],
            'This effect needs a permanent item' => $frame + [
                'type' => 'CONSUMABLE',
                'metadata' => ['assetUrl' => $image],
            ],
            'Invalid item image' => $frame + [
                'metadata' => ['assetUrl' => '/gamification/' . str_repeat('0', 32) . '.png'],
            ],
            'Invalid metadata' => [
                'name' => 'X',
                'priceCoins' => 1,
                'effectType' => 'NICKNAME_COLOR',
                'metadata' => ['value' => 'red'],
            ],
            'Invalid category' => $frame + ['metadata' => ['assetUrl' => $image], 'category' => 'FOOD'],
        ];
        foreach ($cases as $message => $body) {
            $this->assertInvalid($message, $this->admin('POST', '/gamification/shop/items', [], $body));
        }
        $this->assertInvalid('Invalid metadata', $this->admin('POST', '/gamification/shop/items', [], [
            'name' => 'Wide',
            'priceCoins' => 1,
            'effectType' => 'CHAR_LIMIT_INCREASE',
            'metadata' => ['value' => 5001],
        ]));
        $this->assertSame([], $this->body($this->admin('GET', '/gamification/shop/items')));
        $this->assertSame(403, $this->admin('GET', '/gamification/shop/items', [], null, 'moderator')->get_status());
    }

    public function test_an_owned_item_keeps_its_effect_and_dresses_its_wearers(): void
    {
        $this->fund($this->user1, 100);
        $frame = $this->frame('Worn', 10, 'CIRCULAR');
        $token = $this->user1['token'];
        $this->buy($token, $frame);
        $this->act('equip', $token, $this->rowOf($token, $frame));
        $old = (string) ($this->profileRow($this->user1['profile']->id)['equippedFrame_assetUrl'] ?? '');
        $this->assertTrue($this->stored($old));

        $this->assertInvalid(ShopItemsController::OWNED, $this->admin('DELETE', '/gamification/shop/items/' . $frame));
        $retype = ['effectType' => 'NICKNAME_COLOR', 'metadata' => ['value' => '#112233']];
        $this->assertInvalid(
            ShopItemsController::OWNED_EFFECT,
            $this->admin('PUT', '/gamification/shop/items/' . $frame, [], $retype)
        );
        $new = $this->image();
        $changed = $this->admin('PUT', '/gamification/shop/items/' . $frame, [], [
            'metadata' => ['assetUrl' => $new, 'shape' => 'SQUARED'],
        ]);

        $this->assertSame(200, $changed->get_status(), (string) wp_json_encode($changed->get_data()));
        $row = $this->profileRow($this->user1['profile']->id) ?? [];
        $this->assertSame([$new, 'SQUARED'], [$row['equippedFrame_assetUrl'], $row['equippedFrame_shape']]);
        $this->assertFalse($this->stored($old), 'Nothing names the old image any more.');
        $this->assertTrue($this->stored($new));
        $deactivated = $this->admin('PUT', '/gamification/shop/items/' . $frame, [], ['active' => false]);
        $this->assertFalse($this->body($deactivated)['item']['active']);
        $this->assertSame([], $this->shopNames($token));
        $this->assertCount(1, $this->inventory($token), 'The owner keeps it.');
    }

    public function test_images_are_deleted_once_nothing_names_them(): void
    {
        $shared = $this->image();
        $first = $this->item(['name' => 'One', 'effectType' => 'PROFILE_FRAME', 'metadata' => ['assetUrl' => $shared]]);
        $thumb = $this->image();
        $this->item([
            'name' => 'Two',
            'effectType' => 'PROFILE_FRAME',
            'metadata' => ['assetUrl' => $shared, 'thumbnailUrl' => $thumb],
        ]);

        $this->admin('DELETE', '/gamification/shop/items/' . $first);

        $this->assertTrue($this->stored($shared), 'Still named by the other item.');
        $this->assertTrue($this->stored($thumb));

        $levels = $this->body($this->admin('GET', '/gamification/levels'));
        $levelFrame = $this->image();
        $this->admin('POST', '/gamification/levels', [], ['_id' => $levels[1]['_id'], 'avatarFrameUrl' => $levelFrame]);
        $next = $this->image();
        $this->admin('POST', '/gamification/levels', [], ['_id' => $levels[1]['_id'], 'avatarFrameUrl' => $next]);
        $this->assertFalse($this->stored($levelFrame));
        $this->admin('DELETE', '/gamification/levels/' . $levels[1]['_id']);
        $this->assertFalse($this->stored($next));
    }

    public function test_images_are_accepted_by_content(): void
    {
        $asset = $this->upload(self::png());
        $thumb = $this->upload(self::png(), '/gamification/upload/thumb');

        $this->assertSame(200, $asset->get_status(), (string) wp_json_encode($asset->get_data()));
        $body = $this->body($asset);
        $this->assertSame(['success', 'mediaUrl', 'mediaType'], array_keys($body));
        $this->assertMatchesRegularExpression('#^/gamification/[0-9a-f]{32}\.png$#', $body['mediaUrl']);
        $this->assertSame([true, 'image'], [$body['success'], $body['mediaType']]);
        $this->assertTrue($this->stored($body['mediaUrl']));
        $this->assertSame(200, $thumb->get_status());
        $folder = untrailingslashit((string) wp_upload_dir(null, false)['basedir']) . '/quelora-comments/gamification';
        foreach (['index.php', '.htaccess', 'web.config'] as $guard) {
            $this->assertFileExists($folder . '/' . $guard);
        }

        $this->assertInvalid('No file', $this->upload(null));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $this->assertInvalid('Unsupported image', $this->upload($svg));
        $this->assertInvalid('Unsupported image', $this->upload('<?php echo 1;'));
        $this->assertInvalid('Unsupported image', $this->upload(self::widePng(2049)));
        $this->assertSame(200, $this->upload(self::widePng(2048))->get_status());
        $this->assertSame(403, $this->upload(self::png(), '/gamification/upload/asset', 'subscriber')->get_status());
    }

    private function assertInvalid(string $message, WP_REST_Response $answer): void
    {
        $this->assertSame(
            [400, ['success' => false, 'message' => $message, 'error' => $message]],
            [$answer->get_status(), $this->body($answer)],
            (string) wp_json_encode($answer->get_data())
        );
    }
}
