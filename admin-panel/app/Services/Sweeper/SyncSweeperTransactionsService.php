<?php

namespace App\Services\Sweeper;

use App\Models\SweeperTransactionLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Copies the sweeps that were sent to the network from the sweeper into sweeper_transaction_logs. */
class SyncSweeperTransactionsService
{
    private const PAGE_LIMIT = 100;

    /**
     * A broadcasted sweep becomes confirmed when someone checks its status in the sweeper.
     * Confirmed first: it moves saved rows out of broadcasted, so the count check below stays right.
     */
    private const STATUSES = ['confirmed', 'broadcasted'];

    /**
     * @return array<string, mixed> Summary shown in the result modal
     *
     * @throws RuntimeException When the sweeper refuses; pages read before that stay saved
     */
    public function sync(): array
    {
        $baseUrl = rtrim((string) config('sweeper.base_url'), '/');
        $apiKey = (string) config('sweeper.api_key');

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException('تنظیمات sweeper ناقص است (SWEEPER_BASE_URL / SWEEPER_API_KEY).');
        }

        $startedAt = now();
        $startedMicro = microtime(true);
        $fetched = 0;
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $pagesFetched = 0;
        $remoteTotalCount = 0;
        $byNetwork = [];
        $bySymbol = [];
        $byType = [];
        $createdSamples = [];
        $updatedSamples = [];

        foreach (self::STATUSES as $status) {
            $page = 1;

            do {
                $response = Http::timeout(60)
                    ->acceptJson()
                    ->withHeaders(['x-api-key' => $apiKey])
                    ->get("{$baseUrl}/api/logs/transactions", [
                        'status' => $status,
                        'type' => 'sweep',
                        'page' => $page,
                        'limit' => self::PAGE_LIMIT,
                        'sortBy' => 'updatedAt',
                        'sortOrder' => 'desc',
                    ]);

                if (!$response->successful()) {
                    $error = $response->json('error.message') ?? $response->json('error');

                    throw new RuntimeException(
                        "sweeper پاسخ HTTP {$response->status()} داد (صفحه {$page})" . (is_string($error) ? ': ' . $error : '')
                    );
                }

                $payload = $response->json();
                if (!($payload['success'] ?? false)) {
                    throw new RuntimeException('پاسخ نامعتبر از sweeper دریافت شد.');
                }

                $transactions = $payload['data']['transactions'] ?? [];
                $pagination = $payload['data']['pagination'] ?? [];
                $totalPages = max(1, (int) ($pagination['totalPages'] ?? 1));
                $remoteCount = (int) ($pagination['totalCount'] ?? 0);
                $createdBefore = $created;

                foreach ($transactions as $tx) {
                    $result = $this->upsertTransaction($tx);
                    $fetched++;

                    $network = (string) ($tx['network'] ?? 'unknown');
                    $symbol = strtoupper((string) ($tx['symbol'] ?? 'unknown'));
                    $type = (string) ($tx['type'] ?? 'unknown');
                    $byNetwork[$network] = ($byNetwork[$network] ?? 0) + 1;
                    $bySymbol[$symbol] = ($bySymbol[$symbol] ?? 0) + 1;
                    $byType[$type] = ($byType[$type] ?? 0) + 1;

                    $sample = [
                        'sweeper_id' => (string) ($tx['_id'] ?? $tx['id'] ?? ''),
                        'tx_hash' => $tx['txHash'] ?? null,
                        'network' => $network,
                        'symbol' => $symbol,
                        'type' => $type,
                        'amount' => isset($tx['amount']) ? (string) $tx['amount'] : null,
                    ];

                    if ($result === 'created') {
                        $created++;
                        if (count($createdSamples) < 8) {
                            $createdSamples[] = $sample;
                        }
                    } elseif ($result === 'updated') {
                        $updated++;
                        if (count($updatedSamples) < 8) {
                            $updatedSamples[] = $sample;
                        }
                    } else {
                        $skipped++;
                    }
                }

                $page++;

                // Last changed come first (a sweep can be approved long after it was created), so a page
                // with nothing new means the rest is saved too. The count check keeps going when an
                // earlier sync failed half way and left older ones out. Reading every page each time
                // goes over the sweeper's limit of 30 requests per minute.
                $upToDate = $created === $createdBefore
                    && SweeperTransactionLog::query()->where('status', $status)->count() >= $remoteCount;
            } while ($page <= $totalPages && !$upToDate);

            $pagesFetched += $page - 1;
            $remoteTotalCount += $remoteCount;
        }

        arsort($byNetwork);
        arsort($bySymbol);
        arsort($byType);

        $durationMs = (int) max(0, round((microtime(true) - $startedMicro) * 1000));

        return [
            'fetched' => $fetched,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'pages_fetched' => $pagesFetched,
            'page_limit' => self::PAGE_LIMIT,
            'remote_total_count' => $remoteTotalCount,
            'total' => SweeperTransactionLog::count(),
            'duration_ms' => $durationMs,
            'duration_human' => $this->formatDuration($durationMs),
            'filter' => [
                'status' => implode(', ', self::STATUSES),
                'type' => 'sweep',
                'endpoint' => '/api/logs/transactions',
            ],
            'breakdown' => [
                'by_network' => $byNetwork,
                'by_symbol' => $bySymbol,
                'by_type' => $byType,
            ],
            'samples' => [
                'created' => $createdSamples,
                'updated' => $updatedSamples,
            ],
            'started_at' => $startedAt->toDateTimeString(),
            'last_synced_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $tx
     */
    private function upsertTransaction(array $tx): string
    {
        $sweeperId = (string) ($tx['_id'] ?? $tx['id'] ?? '');
        if ($sweeperId === '') {
            return 'skipped';
        }

        $hdWalletInfo = is_array($tx['hdWalletInfo'] ?? null) ? $tx['hdWalletInfo'] : [];
        $attributes = [
            'tx_hash' => $tx['txHash'] ?? null,
            'network' => $tx['network'] ?? null,
            'symbol' => isset($tx['symbol']) ? strtoupper((string) $tx['symbol']) : null,
            'wallet_id' => $tx['walletId'] ?? ($hdWalletInfo['walletId'] ?? null),
            'address_index' => $tx['addressIndex'] ?? ($hdWalletInfo['addressIndex'] ?? null),
            'type' => $tx['type'] ?? null,
            'coin_type' => $tx['coinType'] ?? null,
            'from_address' => $tx['fromAddress'] ?? null,
            'to_address' => $tx['toAddress'] ?? null,
            'derivation_path' => $hdWalletInfo['derivationPath'] ?? null,
            'amount' => isset($tx['amount']) ? (string) $tx['amount'] : null,
            'amount_in_wei' => isset($tx['amountInWei']) ? (string) $tx['amountInWei'] : null,
            'amount_in_satoshi' => isset($tx['amountInSatoshi']) ? (string) $tx['amountInSatoshi'] : null,
            'fee' => isset($tx['fee']) ? (string) $tx['fee'] : null,
            'fee_in_wei' => isset($tx['feeInWei']) ? (string) $tx['feeInWei'] : null,
            'fee_in_satoshi' => isset($tx['feeInSatoshi']) ? (string) $tx['feeInSatoshi'] : null,
            'gas_used' => isset($tx['gasUsed']) ? (string) $tx['gasUsed'] : null,
            'gas_price' => isset($tx['gasPrice']) ? (string) $tx['gasPrice'] : null,
            'status' => $tx['status'] ?? 'broadcasted',
            'confirmations' => (int) ($tx['confirmations'] ?? 0),
            'required_confirmations' => isset($tx['requiredConfirmations']) ? (int) $tx['requiredConfirmations'] : null,
            'block_number' => isset($tx['blockNumber']) ? (int) $tx['blockNumber'] : null,
            'block_hash' => $tx['blockHash'] ?? null,
            'broadcast_at' => $this->parseDate($tx['broadcastAt'] ?? null),
            'confirmed_at' => $this->parseDate($tx['confirmedAt'] ?? null),
            'sweeper_created_at' => $this->parseDate($tx['createdAt'] ?? null),
            'sweeper_updated_at' => $this->parseDate($tx['updatedAt'] ?? null),
            'synced_at' => now(),
            'error' => $tx['error'] ?? null,
            'metadata' => $tx['metadata'] ?? null,
            'raw_payload' => $tx,
        ];

        $existing = SweeperTransactionLog::query()->where('sweeper_id', $sweeperId)->first();
        if ($existing) {
            $existing->update($attributes);

            return 'updated';
        }

        SweeperTransactionLog::create(array_merge(['sweeper_id' => $sweeperId], $attributes));

        return 'created';
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function formatDuration(int $durationMs): string
    {
        if ($durationMs < 1000) {
            return $durationMs . 'ms';
        }

        $seconds = round($durationMs / 1000, 1);

        return $seconds . 's';
    }
}
