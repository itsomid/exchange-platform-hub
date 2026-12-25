<?php

namespace App\Infrastructure\HDWalletNew;

use App\Infrastructure\HDWallet\DTO\HDDeposit\GetDepositListsRequestDTO as OldGetDepositListsRequestDTO;
use App\Infrastructure\HDWallet\DTO\HDDeposit\GetDepositListsResponseDTO as OldGetDepositListsResponseDTO;
use App\Infrastructure\HDWallet\DTO\Withdrawal\GetWithdrawalStatusRequestDTO as OldGetWithdrawalStatusRequestDTO;
use App\Infrastructure\HDWallet\DTO\Withdrawal\GetWithdrawalStatusResponseDTO as OldGetWithdrawalStatusResponseDTO;
use App\Infrastructure\HDWallet\DTO\Withdrawal\WithdrawRequestDTO as OldWithdrawRequestDTO;
use App\Infrastructure\HDWallet\DTO\Withdrawal\WithdrawResponseDTO as OldWithdrawResponseDTO;
use App\Infrastructure\HDWalletNew\DTO\Address\GenerateAddressRequestDTO;
use App\Infrastructure\HDWalletNew\DTO\Address\GenerateAddressResponseDTO;
use App\Infrastructure\HDWalletNew\DTO\Deposit\GetDepositListsRequestDTO as NewGetDepositListsRequestDTO;
use App\Infrastructure\HDWalletNew\DTO\Deposit\GetDepositListsResponseDTO as NewGetDepositListsResponseDTO;
use App\Infrastructure\HDWalletNew\DTO\Withdrawal\GetWithdrawalStatusRequestDTO as NewGetWithdrawalStatusRequestDTO;
use App\Infrastructure\HDWalletNew\DTO\Withdrawal\GetWithdrawalStatusResponseDTO as NewGetWithdrawalStatusResponseDTO;
use App\Infrastructure\HDWalletNew\DTO\Withdrawal\WithdrawRequestDTO as NewWithdrawRequestDTO;
use App\Infrastructure\HDWalletNew\DTO\Withdrawal\WithdrawResponseDTO as NewWithdrawResponseDTO;
use App\Infrastructure\HDWalletNew\BlockchainNetworkMapper;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Entry point to the HD wallet service (Node.js).
 */
class HDWalletFacade
{
    private NewHDWalletService $newService;

    public function __construct()
    {
        $this->newService = resolve(NewHDWalletService::class);
    }

    // ──────────────────────────────────────────────
    //  Address Generation
    // ──────────────────────────────────────────────

    /**
     * Generate or get the address of a user
     *
     * @param int $userId
     * @param string $network Network name (bitcoin, ethereum, tron, bnb, dogecoin)
     * @param string $currencySymbol Currency symbol (BTC, ETH, TRX, BNB, DOGE, USDT, etc.)
     * @return string The generated address
     */
    public function generateAddress(int $userId, string $network, string $currencySymbol): string
    {
        // Convert old blockchain name to new network name
        $newNetwork = BlockchainNetworkMapper::toNewNetwork($network);
        
        $requestDTO = resolve(GenerateAddressRequestDTO::class)
            ->setUserId($userId)
            ->setNetwork($newNetwork)
            ->setCurrencySymbol($currencySymbol);

        $response = $this->newService->generateAddress($requestDTO);
        return $response->getAddress();
    }

    // ──────────────────────────────────────────────
    //  Withdrawal
    // ──────────────────────────────────────────────

    /**
     * Create withdrawal
     */
    public function withdraw(OldWithdrawRequestDTO $requestDTO): OldWithdrawResponseDTO
    {
        // Convert old blockchain name to new network name
        $newNetwork = BlockchainNetworkMapper::toNewNetwork($requestDTO->getBlockchain());
        
        $newRequestDTO = resolve(NewWithdrawRequestDTO::class)
            ->setWithdrawalId($requestDTO->getWithdrawalId())
            ->setUserId($requestDTO->getUserId())
            ->setNetwork($newNetwork)
            ->setCurrencySymbol($requestDTO->getCurrencySymbol())
            ->setAmount($requestDTO->getAmount())
            ->setToAddress($requestDTO->getWithdrawAddress());

        $newResponse = $this->newService->withdraw($newRequestDTO);

        // Map new response back to old WithdrawResponseDTO
        return resolve(OldWithdrawResponseDTO::class)
            ->setWithdrawalId($requestDTO->getWithdrawalId())
            ->setUserId($requestDTO->getUserId())
            ->setCurrencySymbol($requestDTO->getCurrencySymbol())
            ->setBlockchain($requestDTO->getBlockchain())
            ->setAmount($newResponse->getRequestedAmount())
            ->setWithdrawAddress($newResponse->getToAddress())
            ->setTransactionHash(null)
            ->setBlockNumber(null)
            ->setStatus($newResponse->getStatus())
            ->setTimestamp((string) now()->timestamp)
            ->setFee(null)
            ->setDescription(null);
    }

    /**
     * Get withdrawal status
     */
    public function getWithdrawalStatus(OldGetWithdrawalStatusRequestDTO $requestDTO): OldGetWithdrawalStatusResponseDTO
    {
        $newRequestDTO = resolve(NewGetWithdrawalStatusRequestDTO::class)
            ->setWithdrawalId((string) $requestDTO->getWithdrawalId());

        $newResponse = $this->newService->getWithdrawalStatus($newRequestDTO);

        // Map status from new to old system format
        $status = $this->mapWithdrawalStatus($newResponse->getStatus());
        
        // Convert new network name back to old blockchain name
        $oldBlockchain = BlockchainNetworkMapper::toOldBlockchain($newResponse->getNetwork());
        
        return resolve(OldGetWithdrawalStatusResponseDTO::class)
            ->setWithdrawalId($requestDTO->getWithdrawalId())
            ->setUserId((int) $newResponse->getUserId())
            ->setCurrencySymbol($newResponse->getCurrencySymbol())
            ->setBlockchain($oldBlockchain)
            ->setAmount($newResponse->getRequestedAmount())
            ->setWithdrawAddress($newResponse->getToAddress())
            ->setTransactionHash($newResponse->getTxHash())
            ->setBlockNumber(null)
            ->setStatus($status)
            ->setTimestamp($newResponse->getCreatedAt() ? (string) Carbon::parse($newResponse->getCreatedAt())->timestamp : null)
            ->setFee($newResponse->getFee())
            ->setDescription($newResponse->getFailureReason());
    }

    // ──────────────────────────────────────────────
    //  Deposit
    // ──────────────────────────────────────────────

    /**
     * Get deposit lists
     *
     * @return OldGetDepositListsResponseDTO[]
     */
    public function getDepositLists(OldGetDepositListsRequestDTO $requestDTO): array
    {
        // The service looks deposits up by userId, so find the owner of the address
        $userAddress = \App\Models\WalletChain::where('address', $requestDTO->getWalletAddress())->first();

        if ($userAddress) {
            // Convert old blockchain name to new network name
            $newNetwork = BlockchainNetworkMapper::toNewNetwork($requestDTO->getBlockchain());
         
            $newRequestDTO = resolve(NewGetDepositListsRequestDTO::class)
                ->setUserId((string) $userAddress->wallet->user_id)
                ->setNetwork($newNetwork)
                ->setCurrencySymbol($requestDTO->getCurrencySymbol())
                ->setLimit($requestDTO->getLimit());

            $newDeposits = $this->newService->getDepositLists($newRequestDTO);
     
            // Map new response back to old GetDepositListsResponseDTO format
            return array_map(function (NewGetDepositListsResponseDTO $deposit) use ($requestDTO) {
                return resolve(OldGetDepositListsResponseDTO::class)
                    ->setTimestamp(Carbon::parse($deposit->getCreatedAt())->timestamp)
                    ->setCryptocurrency($deposit->getCurrencySymbol())
                    ->setAmount($deposit->getAmount())
                    ->setTransactionHash($deposit->getTxHash())
                    ->setStatus($deposit->getStatus())
                    ->setConfirmationBlocks($deposit->getConfirmations())
                    ->setBlockChain(strtoupper($requestDTO->getBlockchain()))
                    ->setWalletAddress($deposit->getToAddress())
                    ->setContractAddress($deposit->getContractAddress())
                    ->setType(null)
                    ->setBlockNumber($deposit->getBlockNumber())
                    ->setFrom($deposit->getFromAddress() ?? '')
                    ->setTo($deposit->getToAddress());
            }, $newDeposits);
        }

        // No user owns this address any more, so there is nothing to look up
        Log::channel('hd-wallet')->warning('HD Wallet Facade - Could not find user for address', [
            'wallet_address' => $requestDTO->getWalletAddress(),
        ]);

        return [];
    }

    // ──────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────

    /**
     * Start watching an address for deposits
     */
    public function watchDeposit(int $userId, string $address, string $blockchain, string $currencySymbol, int $ttlMinutes = 10): ?array
    {
        $newNetwork = BlockchainNetworkMapper::toNewNetwork($blockchain);
        return $this->newService->watchDeposit(
            (string) $userId,
            $address,
            $newNetwork,
            $currencySymbol,
            $ttlMinutes,
        );
    }

    /**
     * Stop watching an address for deposits
     */
    public function unwatchDeposit(int $userId, string $blockchain, string $currencySymbol): void
    {
        $newNetwork = BlockchainNetworkMapper::toNewNetwork($blockchain);
        $this->newService->unwatchDeposit(
            (string) $userId,
            $newNetwork,
            $currencySymbol,
        );
    }

    /**
     * Map withdrawal status from new system to old system format
     */
    private function mapWithdrawalStatus(string $newStatus): string
    {
        return match ($newStatus) {
            'pending' => 'pending',
            'processing' => 'processing',
            'completed', 'confirmed' => 'completed',
            'failed' => 'failed',
            'cancelled' => 'failed',
            default => $newStatus,
        };
    }
}
