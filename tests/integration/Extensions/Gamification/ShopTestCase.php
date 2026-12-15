<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Http\Admin\AdminAccess;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The shop's scenario (task 7.4): images uploaded through the admin route, items created through the admin route,
 * members given coins by the administrator's adjustment, and the members' store requests.
 */
abstract class ShopTestCase extends GamificationTestCase
{
    /**
     * A small valid PNG image (1×1, transparent).
     */
    protected static function png(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
            true
        );
    }

    /**
     * A PNG header that says the image is wider than the limit.
     */
    protected static function widePng(int $width): string
    {
        $header = pack('NN', $width, 1) . "\x08\x06\x00\x00\x00";

        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $header . pack('N', crc32('IHDR' . $header))
            . substr(self::png(), 33);
    }

    /**
     * An administrator's multipart upload of these bytes as the field `media` (null sends no file).
     */
    protected function upload(
        ?string $bytes,
        string $route = '/gamification/upload/asset',
        ?string $role = null
    ): WP_REST_Response {
        $this->newRequest();
        $files = [];
        if (null !== $bytes) {
            $path = wp_tempnam('quelora-upload');
            file_put_contents($path, $bytes);
            $files['media'] = [
                'name' => 'frame.png',
                'type' => 'image/png',
                'tmp_name' => $path,
                'error' => UPLOAD_ERR_OK,
                'size' => strlen($bytes),
            ];
        }
        $user = self::factory()->user->create(['role' => $role ?? 'administrator']);
        wp_set_current_user($user);
        $request = new WP_REST_Request('POST', AdminAccess::BASE . $route);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_file_params($files);
        try {
            return rest_do_request($request);
        } finally {
            wp_set_current_user(0);
            if (isset($path) && is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * A stored image's path, uploaded through the admin route.
     */
    protected function image(): string
    {
        $answer = $this->upload(self::png());
        $this->assertSame(200, $answer->get_status(), (string) wp_json_encode($answer->get_data()));

        return (string) $this->body($answer)['mediaUrl'];
    }

    /**
     * Whether a stored image's file exists.
     */
    protected function stored(string $path): bool
    {
        return $this->assets()->exists($path);
    }

    /**
     * Creates an item through the admin route; answers its `_id`.
     *
     * @param array<string, mixed> $body
     */
    protected function item(array $body): string
    {
        $answer = $this->admin('POST', '/gamification/shop/items', [], $body + [
            'priceCoins' => 10,
            'category' => 'COSMETIC',
        ]);
        $this->assertSame(201, $answer->get_status(), (string) wp_json_encode($answer->get_data()));

        return (string) $this->body($answer)['item']['_id'];
    }

    /**
     * A frame item with a new image.
     */
    protected function frame(string $name, int $price = 10, string $shape = 'SQUARED'): string
    {
        return $this->item([
            'name' => $name,
            'effectType' => 'PROFILE_FRAME',
            'priceCoins' => $price,
            'metadata' => ['assetUrl' => $this->image(), 'shape' => $shape],
        ]);
    }

    /**
     * Gives a member a gamification row (one comment, applied by the tick) and then these extra coins.
     *
     * @param array{token: string, profile: object} $user
     */
    protected function fund(array $user, int $coins): string
    {
        $profileId = (string) $user['profile']->id;
        if (null === $this->profileRow($profileId)) {
            $this->postComment($user['token'], 'Earning a little');
            $this->tick();
        }
        if ($coins > 0) {
            $answer = $this->admin('POST', '/gamification/adjustment', [], [
                'profileId' => $profileId,
                'amount' => $coins,
            ]);
            $this->assertSame(200, $answer->get_status(), (string) wp_json_encode($answer->get_data()));
        }

        return $profileId;
    }

    /**
     * Sets a member's coins exactly.
     */
    protected function setBalance(string $profileId, int $coins): void
    {
        $db = $this->db();
        $db->query($db->prepare(
            'UPDATE %i SET walletBalance = %d WHERE profile_id = %s',
            $this->gamificationTables->name(GamificationTables::PROFILES),
            $coins,
            $profileId
        ));
    }

    /**
     * A member's purchase.
     */
    protected function buy(string $token, string $itemId): WP_REST_Response
    {
        return $this->write('POST', '/gamification/buy', $token, ['itemId' => $itemId]);
    }

    /**
     * A member's equip, unequip or use of an inventory row.
     */
    protected function act(string $action, string $token, string $inventoryId): WP_REST_Response
    {
        return $this->write('POST', '/gamification/' . $action, $token, ['inventoryId' => $inventoryId]);
    }

    /**
     * A member's inventory rows.
     *
     * @return list<array<string, mixed>>
     */
    protected function inventory(string $token): array
    {
        $answer = $this->read('/gamification/inventory', $token);
        $this->assertSame(200, $answer->get_status());

        return $this->body($answer)['inventory'];
    }

    /**
     * The `_id` of the member's inventory row of an item.
     */
    protected function rowOf(string $token, string $itemId): string
    {
        foreach ($this->inventory($token) as $row) {
            if (($row['item_id']['_id'] ?? null) === $itemId) {
                return (string) $row['_id'];
            }
        }
        $this->fail('No inventory row for ' . $itemId);
    }

    /**
     * The items the shop lists, by name.
     *
     * @return list<string>
     */
    protected function shopNames(string $token): array
    {
        $answer = $this->read('/gamification/shop', $token);
        $this->assertSame(200, $answer->get_status());

        return array_column($this->body($answer)['items']['items'], 'name');
    }

    /**
     * Turns the GIF unlock requirement on or off and registers the extension again, as the next request would.
     */
    protected function requireGifUnlock(bool $required): void
    {
        $answer = $this->admin('PUT', '/gamification/config', [], ['effects' => ['gifRequiresItem' => $required]]);
        $this->assertSame(200, $answer->get_status());
        $this->registerAgain();
    }

    /**
     * Registers the extension again, as the next request would (what it registers depends on the settings).
     */
    protected function registerAgain(): void
    {
        $points = new ExtensionPoints(function (string $line): void {
            $this->reports[] = $line;
        });
        $this->gamification->register(new ExtensionHooks($points, GamificationExtension::ID));
        $this->extensions = $points;
        $this->newRequest();
    }

    /**
     * Rows of a table of the extension for a member.
     */
    protected function countRows(string $table, string $profileId): int
    {
        $db = $this->db();

        return (int) $db->get_var($db->prepare(
            'SELECT COUNT(*) FROM %i WHERE profile_id = %s',
            $this->gamificationTables->name($table),
            $profileId
        ));
    }

    /**
     * Asserts a store refusal: `400 {"success": false, "message"}`.
     */
    protected function assertRefusedWith(string $message, WP_REST_Response $answer): void
    {
        $this->assertSame(
            [400, ['success' => false, 'message' => $message]],
            [$answer->get_status(), $this->body($answer)],
            (string) wp_json_encode($answer->get_data())
        );
    }
}
