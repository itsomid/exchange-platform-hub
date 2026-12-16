<?php

namespace Tests\Unit\Exchanges;

use App\Models\ExchangeTransaction;
use Tests\TestCase;

class ExchangeTransactionCompletedAtTest extends TestCase
{
    public function test_binance_transact_time_is_the_tehran_completion_time(): void
    {
        $transaction = new ExchangeTransaction;
        $transaction->setRawAttributes([
            'response' => json_encode(json_encode([
                'transactTime' => 1796490518426,
            ])),
        ]);

        $completedAt = $transaction->completedAt();

        $this->assertNotNull($completedAt);
        $this->assertSame('Asia/Tehran', $completedAt->timezoneName);
        $this->assertSame('2026-12-05 20:38:38', $completedAt->format('Y-m-d H:i:s'));
    }

    public function test_row_created_at_is_used_when_the_exchange_sent_no_time(): void
    {
        $transaction = new ExchangeTransaction;
        $transaction->setRawAttributes([
            'response' => null,
            'created_at' => '2026-12-05 20:32:30',
        ]);

        $completedAt = $transaction->completedAt();

        $this->assertNotNull($completedAt);
        $this->assertSame('2026-12-05 20:32:30', $completedAt->timezone('Asia/Tehran')->format('Y-m-d H:i:s'));
    }
}
