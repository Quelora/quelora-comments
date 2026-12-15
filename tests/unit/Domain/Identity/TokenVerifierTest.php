<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Identity;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Domain\Identity\HmacJwt;
use Quelora\Comments\Domain\Identity\InvalidToken;
use Quelora\Comments\Domain\Identity\JwtSecretStore;
use Quelora\Comments\Domain\Identity\LocalTokenKey;
use Quelora\Comments\Domain\Identity\TokenIssuer;
use Quelora\Comments\Domain\Identity\TokenVerifier;
use Quelora\Comments\Domain\Profiles\UserIdentity;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Covers token issuance and every reason to refuse a token: other users, other secrets, tampering, algorithms other
 * than HS256, dates, sites and inactive accounts.
 */
final class TokenVerifierTest extends TestCase
{
    private const SITE = 'https://example.org/wp-json/quelora/v1';

    private const ALICE = 7;

    private const BOB = 8;

    private int $now = 1_796_428_800;

    /** @var array<int, bool> */
    private array $active = [self::ALICE => true, self::BOB => true];

    private JwtSecretStore $secrets;

    protected function setUp(): void
    {
        $this->secrets = $this->secretStore("\x01");
    }

    public function testIssuesTheClaimsOfD3(): void
    {
        $issued = $this->issuer()->issue($this->identity(self::ALICE));

        $claims = HmacJwt::decode($issued->token, $this->secrets->secret());
        self::assertSame([
            'iss' => self::SITE,
            'sub' => hash('sha256', '7'),
            'aud' => self::SITE,
            'iat' => $this->now,
            'exp' => $this->now + 900,
            'given_name' => 'Given 7',
            'family_name' => 'Family',
            'picture' => 'https://example.org/avatar/7.png',
            'locale' => 'es_ES',
            'author' => hash('sha256', '7'),
            'uid' => self::ALICE,
        ], $claims);
        self::assertArrayNotHasKey('email', $claims, 'Decision D3.');
        self::assertSame(($this->now + 900) * 1000, $issued->expiresAt);
        self::assertSame(hash('sha256', '7'), $issued->author);
        [$header] = explode('.', $issued->token);
        self::assertSame('{"alg":"HS256","typ":"JWT"}', Base64Url::decode($header));
        self::assertStringNotContainsString($issued->token, print_r($issued, true), 'Dumps hide the token.');
    }

    public function testATokenNamesOnlyTheUserItWasIssuedFor(): void
    {
        $alice = $this->issuer()->issue($this->identity(self::ALICE))->token;
        $bob = $this->issuer()->issue($this->identity(self::BOB))->token;

        $verified = $this->verifier()->verify($alice);
        self::assertSame(self::ALICE, $verified->userId);
        self::assertSame(hash('sha256', '7'), $verified->author);
        self::assertSame(self::BOB, $this->verifier()->verify($bob)->userId);

        [$aliceHeader, , $aliceSignature] = explode('.', $alice);
        [, $bobPayload, $bobSignature] = explode('.', $bob);
        $this->assertRefused($aliceHeader . '.' . $bobPayload . '.' . $aliceSignature, 'badSignature');
        [, $alicePayload] = explode('.', $alice);
        $this->assertRefused($aliceHeader . '.' . $alicePayload . '.' . $bobSignature, 'badSignature');

        $claims = HmacJwt::decode($alice, $this->secrets->secret());
        $claims['uid'] = self::BOB;
        $this->assertRefused(HmacJwt::encode($claims, $this->secrets->secret()), 'userMismatch');
        unset($claims['author']);
        $claims['sub'] = hash('sha256', '8');
        $bySub = HmacJwt::encode($claims, $this->secrets->secret());
        self::assertSame(self::BOB, $this->verifier()->verify($bySub)->userId, '`sub` replaces a missing `author`.');
    }

    public function testATokenSignedWithAnotherSecretIsRefused(): void
    {
        $other = $this->issuer($this->secretStore("\x02"))->issue($this->identity(self::ALICE))->token;

        $this->assertRefused($other, 'badSignature');
    }

    public function testAnEmptySecretNeitherSignsNorVerifies(): void
    {
        $token = $this->issuer()->issue($this->identity(self::ALICE))->token;
        $claims = HmacJwt::decode($token, $this->secrets->secret());
        $forged = $this->rawToken('{"alg":"HS256","typ":"JWT"}', (string) json_encode($claims), '');

        try {
            HmacJwt::decode($forged, Secret::none());
            self::fail('An empty secret verified a token.');
        } catch (InvalidToken $refused) {
            self::assertEquals(InvalidToken::badSignature(), $refused);
        }
        $this->expectException(InvalidArgumentException::class);
        HmacJwt::encode($claims, Secret::none());
    }

    public function testATamperedTokenIsRefused(): void
    {
        $token = $this->issuer()->issue($this->identity(self::ALICE))->token;
        [$header, $payload, $signature] = explode('.', $token);

        $this->assertRefused($header . '.' . self::flip($payload) . '.' . $signature, 'badSignature', 'malformed');
        $this->assertRefused(self::flip($header) . '.' . $payload . '.' . $signature);
        $this->assertRefused($header . '.' . $payload . '.' . self::flip($signature), 'badSignature', 'malformed');
        $this->assertRefused($header . '.' . $payload . '.', 'malformed', 'badSignature');
        $this->assertRefused($header . '.' . $payload, 'malformed');
        $this->assertRefused($token . '.' . $signature, 'malformed');
        $this->assertRefused($token . '=', 'malformed', 'badSignature');
        $this->assertRefused(str_repeat('a', 5000), 'malformed');
        $this->assertRefused('..', 'malformed');
    }

    public function testOnlyHs256IsAccepted(): void
    {
        $claims = HmacJwt::decode(
            $this->issuer()->issue($this->identity(self::ALICE))->token,
            $this->secrets->secret()
        );
        $payload = (string) json_encode($claims);
        $key = $this->secrets->secret()->reveal();

        $this->assertRefused($this->rawToken('{"alg":"none","typ":"JWT"}', $payload, ''), 'unsupportedAlgorithm');
        $this->assertRefused($this->rawToken('{"alg":"none"}', $payload, 'x'), 'unsupportedAlgorithm');
        $this->assertRefused($this->rawToken('{"typ":"JWT"}', $payload, 'x'), 'unsupportedAlgorithm');
        $this->assertRefused($this->rawToken('{"alg":"hs256"}', $payload, $key), 'unsupportedAlgorithm');
        $this->assertRefused($this->rawToken('{"alg":"RS256"}', $payload, $key), 'unsupportedAlgorithm');
        $this->assertRefused($this->rawToken('{"alg":"HS512"}', $payload, $key, 'sha512'), 'unsupportedAlgorithm');
        $this->assertRefused($this->rawToken('{"alg":["HS256"]}', $payload, $key), 'unsupportedAlgorithm');
        self::assertSame(
            self::ALICE,
            $this->verifier()->verify($this->rawToken('{"alg":"HS256"}', $payload, $key))->userId,
            'The same claims with a well-formed header pass: the refusals above are the algorithm.'
        );
    }

    public function testExpiryAllowsAMinuteOfClockDrift(): void
    {
        $token = $this->issuer()->issue($this->identity(self::ALICE))->token;

        $this->now += 900 + 59;
        self::assertSame(self::ALICE, $this->verifier()->verify($token)->userId);

        $this->now += 1;
        $this->assertRefused($token, 'expired');
    }

    public function testDatesInTheFutureOrMissingAreRefused(): void
    {
        $this->assertRefused($this->signed(['iat' => $this->now + 61]), 'notYetValid');
        self::assertSame(self::ALICE, $this->verifier()->verify($this->signed(['iat' => $this->now + 60]))->userId);
        $this->assertRefused($this->signed(['nbf' => $this->now + 61]), 'notYetValid');
        self::assertSame(self::ALICE, $this->verifier()->verify($this->signed(['nbf' => $this->now - 1]))->userId);
        $this->assertRefused($this->signed(['exp' => null]), 'expired', 'missingClaim');
        $this->assertRefused($this->signed(['exp' => (string) ($this->now + 900)]), 'missingClaim');
        $this->assertRefused($this->signed(['iat' => null]), 'missingClaim');
        $this->assertRefused($this->signed(['nbf' => 'soon']), 'missingClaim');
    }

    public function testATokenOfAnotherSiteIsRefused(): void
    {
        $this->assertRefused($this->signed(['iss' => 'https://other.example/wp-json/quelora/v1']), 'otherSite');
        $this->assertRefused($this->signed(['aud' => 'https://other.example/wp-json/quelora/v1']), 'otherSite');
        $this->assertRefused($this->signed(['aud' => null]), 'otherSite');
        self::assertSame(
            self::ALICE,
            $this->verifier()->verify($this->signed(['aud' => ['https://other.example', self::SITE]]))->userId
        );
    }

    public function testTheUserClaimsMustBeWellFormed(): void
    {
        $this->assertRefused($this->signed(['uid' => null]), 'missingClaim');
        $this->assertRefused($this->signed(['uid' => '7']), 'missingClaim');
        $this->assertRefused($this->signed(['uid' => 0]), 'missingClaim');
        $this->assertRefused($this->signed(['author' => strtoupper(hash('sha256', '7'))]), 'missingClaim');
        $this->assertRefused($this->signed(['author' => null, 'sub' => null]), 'missingClaim');
    }

    public function testAnInactiveAccountIsRefused(): void
    {
        $token = $this->issuer()->issue($this->identity(self::ALICE))->token;

        $this->active[self::ALICE] = false;

        $this->assertRefused($token, 'inactiveUser');
    }

    public function testTheMessageNeverCarriesTheToken(): void
    {
        $token = $this->issuer($this->secretStore("\x03"))->issue($this->identity(self::ALICE))->token;

        try {
            $this->verifier()->verify($token);
            self::fail('Expected a refusal.');
        } catch (InvalidToken $refused) {
            foreach (explode('.', $token) as $part) {
                self::assertStringNotContainsString($part, $refused->getMessage());
            }
        }
    }

    /**
     * A token for Alice, signed with the right secret, with some claims changed (null removes a claim).
     *
     * @param array<string, mixed> $changes
     */
    private function signed(array $changes): string
    {
        $claims = HmacJwt::decode(
            $this->issuer()->issue($this->identity(self::ALICE))->token,
            $this->secrets->secret()
        );
        foreach ($changes as $name => $value) {
            if (null === $value) {
                unset($claims[$name]);
            } else {
                $claims[$name] = $value;
            }
        }

        return HmacJwt::encode($claims, $this->secrets->secret());
    }

    /**
     * A token with any header, signed with HMAC over the given key ('' leaves the signature empty).
     */
    private function rawToken(string $header, string $payload, string $key, string $hash = 'sha256'): string
    {
        $input = Base64Url::encode($header) . '.' . Base64Url::encode($payload);

        return $input . '.' . ('' === $key ? '' : Base64Url::encode(hash_hmac($hash, $input, $key, true)));
    }

    /**
     * Asserts the token is refused, for one of the given reasons (InvalidToken factory names) when any is given.
     */
    private function assertRefused(string $token, string ...$reasons): void
    {
        try {
            $this->verifier()->verify($token);
        } catch (InvalidToken $refused) {
            if ([] !== $reasons) {
                // The claim a missing-claim message names is not part of the comparison.
                $expected = array_map(
                    static fn (string $reason): string => 'missingClaim' === $reason
                        ? InvalidToken::missingClaim('*')->getMessage()
                        : InvalidToken::$reason()->getMessage(),
                    $reasons
                );
                self::assertContains(preg_replace('/"[a-z]+"/', '"*"', $refused->getMessage()), $expected);
            }

            return;
        }
        self::fail('The token was accepted.');
    }

    /**
     * The text with its first character replaced by another base64url character.
     */
    private static function flip(string $text): string
    {
        return ('A' === $text[0] ? 'B' : 'A') . substr($text, 1);
    }

    private function identity(int $userId): UserIdentity
    {
        return new UserIdentity(
            $userId,
            "user{$userId}@example.org",
            "Given {$userId}",
            'Family',
            "https://example.org/avatar/{$userId}.png",
            'es_ES'
        );
    }

    private function secretStore(string $byte): JwtSecretStore
    {
        return new JwtSecretStore(
            new InMemoryOptionStore(),
            new SecretCipher(FixedKeySource::vectorKey()),
            static fn (int $length): string => str_repeat($byte, $length)
        );
    }

    private function issuer(?JwtSecretStore $secrets = null): TokenIssuer
    {
        return new TokenIssuer(
            new LocalTokenKey($secrets ?? $this->secrets, static fn (): string => self::SITE),
            fn (): int => $this->now
        );
    }

    private function verifier(): TokenVerifier
    {
        return new TokenVerifier(
            $this->secrets,
            static fn (): string => self::SITE,
            fn (): int => $this->now,
            fn (int $userId): bool => $this->active[$userId] ?? false
        );
    }
}
