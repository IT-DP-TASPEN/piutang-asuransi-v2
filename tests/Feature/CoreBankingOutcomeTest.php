<?php

namespace Tests\Feature;

use App\Services\CoreBanking\CoreBankingClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CoreBankingOutcomeTest extends TestCase
{
    /**
     * @return array<string, array{int|null, string|null, string|null, bool}>
     */
    public static function outcomes(): array
    {
        return [
            'success' => [200, '00', null, false],
            'definite insufficient balance' => [200, '14', null, false],
            'definite transaction failed' => [200, '78', null, false],
            'system unavailable' => [200, '01', null, true],
            'internal error' => [200, '06', null, true],
            'timeout / being processed' => [200, '07', null, true],
            'journal already exists' => [200, '10', null, true],
            'data already exists' => [200, '24', null, true],
            'trxReference already exists' => [200, '87', null, true],
            'no response code' => [200, null, null, true],
            'transport error' => [null, null, 'cURL error 28', true],
            'coded 5xx' => [502, '78', null, true],
            '00 on a 5xx' => [500, '00', null, true],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_unknown_outcome_classification(?int $status, ?string $code, ?string $error, bool $unknown): void
    {
        $result = [
            'ok' => $status !== null && $status >= 200 && $status < 300 && $code === '00' && $error === null,
            'status' => $status,
            'response_code' => $code,
            'error_message' => $error,
        ];

        $this->assertSame($unknown, CoreBankingClient::isUnknownOutcome($result));
    }
}
