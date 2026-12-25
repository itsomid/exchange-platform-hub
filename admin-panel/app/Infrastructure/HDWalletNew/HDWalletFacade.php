<?php

namespace App\Infrastructure\HDWalletNew;

use App\Infrastructure\HDWallet\DTO\HDDeposit\GetDepositListsRequestDTO as OldGetDepositListsRequestDTO;
use App\Infrastructure\HDWallet\DTO\HDDeposit\GetDepositListsResponseDTO as OldGetDepositListsResponseDTO;
use App\Infrastructure\HDWallet\DTO\Withdrawal\GetWithdrawalStatusRequestDTO as OldGetWithdrawalStatusRequestDTO;
use App\Infrastructure\HDWallet\DTO\Withdrawal\GetWithdrawalStatusResponseDTO as OldGetWithdrawalStatusResponseDTO;
use App\Infrastructure\HDWallet\DTO\Withdrawal\WithdrawRequestDTO as OldWithdrawRequestDTO;
use App\Infrastructure\HDWallet\DTO\Withdrawal\WithdrawResponseDTO as OldWithdrawResponseDTO;
use App\Infrastructure\HDWalletNew\DTO\Address\GenerateAddressRequestDTO as NewGenerateAddressRequestDTO;
use App\Infrastructure\HDWalletNew\DTO\Deposit\GetDepositListsRequestDTO as NewGetDepositListsRequestDTO;
use App\Infrastructure\HDWalletNew\DTO\Deposit\GetDepositListsResponseDTO as NewGetDepositListsResponseDTO;
use App\Infrastructure\HDWalletNew\DTO\Withdrawal\GetWithdrawalStatusRequestDTO as NewGetWithdrawalStatusRequestDTO;
use App\Infrastructure\HDWalletNew\DTO\Withdrawal\GetWithdrawalStatusResponseDTO as NewGetWithdrawalStatusResponseDTO;
use App\Infrastructure\HDWalletNew\DTO\Withdrawal\WithdrawRequestDTO as NewWithdrawRequestDTO;
use App\Infrastructure\HDWalletNew\DTO\Withdrawal\WithdrawResponseDTO as NewWithdrawResponseDTO;
use App\Infrastructure\HDWallet\Exceptions\NotFoundException;
use App\Infrastructure\HDWalletNew\BlockchainNetworkMapper;
use App\Infrastructure\HDWalletNew\Exceptions\HDWalletNewNotFoundException;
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
     * Generate or get existing address for a user
     * 
     * @param int $userId User ID
     * @param string $blockchain Old blockchain name (BINANCE, BITCOIN, etc.)
     * @param string $currencySymbol Currency symbol (BNB, BTC, etc.)
     * @return string The generated or existing wallet address
     */
    public function generateAddress(int $userId, string $blockchain, string $currencySymbol): string
    {
        // Convert old blockchain name to new network name
        $newNetwork = BlockchainNetworkMapper::toNewNetwork($blockchain);

        $newRequestDTO = resolve(NewGenerateAddressRequestDTO::class)
            ->setUserId((string) $userId)
            ->setNetwork($newNetwork)
            ->setCurrencySymbol($currencySymbol);

        $newResponse = $this->newService->generateAddress($newRequestDTO);

        return $newResponse->getAddress();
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
        $userAddress = \App\Models\WalletChain::where('address', $requestDTO->getAddress())->first();

        if ($userAddress) {
            // Convert old blockchain name to new network name
            $newNetwork = BlockchainNetworkMapper::toNewNetwork($requestDTO->getNetwork());

            $newRequestDTO = resolve(NewGetDepositListsRequestDTO::class)
                ->setUserId((string) $userAddress->wallet->user_id)
                ->setNetwork($newNetwork)
                ->setCurrencySymbol($requestDTO->getTokenSymbol())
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
                    ->setBlockChain(strtoupper($requestDTO->getNetwork()))
                    ->setWalletAddress($deposit->getToAddress())
                    ->setContractAddress($deposit->getContractAddress())
                    ->setType(null)
                    ->setBlockNumber($deposit->getBlockNumber())
                    ->setFrom($deposit->getFromAddress() ?? '')
                    ->setTo($deposit->getToAddress())
                    ->setGasPrice(null)
                    ->setGasUsed(null);
            }, $newDeposits);
        }

        // No user owns this address any more, so there is nothing to look up
        Log::channel('hd-wallet')->warning('HD Wallet Facade - Could not find user for address', [
            'wallet_address' => $requestDTO->getAddress(),
        ]);

        return [];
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
    public function getStatus(OldGetWithdrawalStatusRequestDTO $requestDTO): OldGetWithdrawalStatusResponseDTO
    {
        $newRequestDTO = resolve(NewGetWithdrawalStatusRequestDTO::class)
            ->setWithdrawalId((string) $requestDTO->getWithdrawalId());

        try {
            $newResponse = $this->newService->getWithdrawalStatus($newRequestDTO);
        } catch (HDWalletNewNotFoundException $e) {
            throw new NotFoundException($e->getMessage());
        }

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
    //  Helpers
    // ──────────────────────────────────────────────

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
