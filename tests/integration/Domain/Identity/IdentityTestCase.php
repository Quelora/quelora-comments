<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Identity;

use Quelora\Comments\Domain\Identity\ActiveAccounts;
use Quelora\Comments\Domain\Identity\ApiIssuer;
use Quelora\Comments\Domain\Identity\JwtSecretStore;
use Quelora\Comments\Domain\Identity\LocalTokenKey;
use Quelora\Comments\Domain\Identity\RequestAuthenticator;
use Quelora\Comments\Domain\Identity\TokenIssuer;
use Quelora\Comments\Domain\Identity\TokenMintEndpoint;
use Quelora\Comments\Domain\Identity\TokenVerifier;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Builds the identity services the way Plugin does, against the test site's options and users.
 */
abstract class IdentityTestCase extends WP_UnitTestCase
{
    protected int $now;

    public function set_up(): void
    {
        parent::set_up();
        $this->now = time();
    }

    protected function secrets(): JwtSecretStore
    {
        return new JwtSecretStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
    }

    protected function endpoint(): TokenMintEndpoint
    {
        $issuer = new ApiIssuer();

        return new TokenMintEndpoint(
            new TokenIssuer(
                new LocalTokenKey($this->secrets(), static fn (): string => $issuer->url()),
                fn (): int => $this->now
            ),
            new WordPressUsers(),
            new ActiveAccounts()
        );
    }

    protected function authenticator(): RequestAuthenticator
    {
        $issuer = new ApiIssuer();
        $accounts = new ActiveAccounts();

        return new RequestAuthenticator(
            new TokenVerifier(
                $this->secrets(),
                static fn (): string => $issuer->url(),
                fn (): int => $this->now,
                static fn (int $userId): bool => $accounts->isActive($userId)
            )
        );
    }

    /**
     * A token minted by the endpoint for the user, as the front end receives it.
     */
    protected function mint(int $userId): string
    {
        wp_set_current_user($userId);
        $response = $this->endpoint()->respond('POST', null, null, null);
        $this->assertSame(200, $response->status);
        $data = $response->body['data'];
        $this->assertIsArray($data);
        $this->assertIsString($data['token']);

        return $data['token'];
    }

    /**
     * A public API request, with an `Authorization` header when one is given.
     *
     * @return WP_REST_Request<array<string, mixed>>
     */
    protected function request(?string $authorization): WP_REST_Request
    {
        $request = new WP_REST_Request('GET', '/quelora/v1/posts/stats');
        if (null !== $authorization) {
            $request->set_header('Authorization', $authorization);
        }

        return $request;
    }
}
