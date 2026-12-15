<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * S4 `POST /client/moderation` and S5 `POST /client/:cid/test-toxicity` (specs/admin-api.md §2) against the golden
 * fixtures, with each documented difference applied to the expected body and its reason.
 */
final class ProviderTestsContractTest extends AdminRoutesTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function toxicityCases(): iterable
    {
        yield 'disabled' => ['client/test-toxicity'];
        yield 'missing text' => ['client/test-toxicity-missing-text'];
        yield 'the new-client cid' => ['client/test-toxicity-new-client'];
        yield 'no configuration' => ['client/test-toxicity-no-config'];
        yield 'unsupported provider' => ['client/test-toxicity-unsupported-provider'];
    }

    /**
     * @dataProvider toxicityCases
     */
    public function test_the_toxicity_test_answers_as_recorded(string $case): void
    {
        $fixture = $this->fixture($case);

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_the_moderation_test_uses_the_form_configuration(): void
    {
        $fixture = $this->fixture('client/moderation');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        // D3: the form's configuration decides, and the form sent `enabled: false`. The original moderated with the
        // saved configuration, which had moderation on and no key, and failed with its global error handler.
        $fixture->status = 200;
        $fixture->responseBody = (object) ['success' => true, 'isApproved' => true, 'reason' => 'Moderation disabled.'];
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_the_moderation_test_accepts_a_request_without_cid(): void
    {
        $fixture = $this->fixture('client/moderation-missing-cid');

        $response = $this->dispatcher()->dispatch($fixture);

        // §0.3: an absent cid names the site. The body has no configuration, so the saved one (off by default)
        // answers.
        $fixture->status = 200;
        $fixture->responseBody = (object) ['success' => true, 'isApproved' => true, 'reason' => 'Moderation disabled.'];
        ContractAssert::matches($fixture, $response);
    }
}
