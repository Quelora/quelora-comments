<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\UserIdentity;

/**
 * Covers how an account's values are normalized before they reach a profile.
 */
final class UserIdentityTest extends TestCase
{
    public function testDerivesTheAuthorAndNormalizesTheEmail(): void
    {
        $identity = new UserIdentity(42, "  Nolan@Example.ORG\u{00a0}", 'Nolan', 'Smith', null, 'es_ES');

        self::assertSame('73475cb40a568e8da8a045ced110137e159f890ac4da883b6b17dc651b3a8049', $identity->author);
        self::assertSame('nolan@example.org', $identity->email);
        self::assertSame('es_ES', $identity->locale);
    }

    public function testAnEmptyEmailIsAbsent(): void
    {
        self::assertNull((new UserIdentity(1, ' ', '', '', null, null))->email);
        self::assertNull((new UserIdentity(1, null, '', '', null, null))->email);
    }

    public function testTheFullNameJoinsBothPartsWithoutASpace(): void
    {
        self::assertSame('NolanSmith', (new UserIdentity(1, null, ' Nolan', 'Smith ', null, null))->fullName());
        self::assertSame('', (new UserIdentity(1, null, '', '', null, null))->fullName());
    }

    public function testNamesAreCutToTheirColumns(): void
    {
        $identity = new UserIdentity(1, null, str_repeat('é', 300), 'x', null, null);

        self::assertSame(str_repeat('é', 255), $identity->givenName);
    }
}
