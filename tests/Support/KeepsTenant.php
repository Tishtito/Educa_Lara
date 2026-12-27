<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

/**
 * Every request ends by forgetting its tenant, so a test that then reads the
 * database would find nothing. This makes the test's school current again.
 * Use beside FinanceFixture.
 */
trait KeepsTenant
{
    public function json($method, $uri, array $data = [], array $headers = [], $options = 0): TestResponse
    {
        $response = parent::json($method, $uri, $data, $headers, $options);
        $this->actingForSchool($this->school);

        return $response;
    }
}
