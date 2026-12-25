<?php

namespace App\Http\Controllers\Wallet;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

/**
 * Adds wallets to the HD wallet service (super admin only). The panel only ever carries a seed that
 * is already encrypted with the KMS key; it has no access to KMS and cannot open it.
 */
class HdWalletImportController extends Controller
{
    private const NETWORKS = [
        'ethereum' => 'Ethereum',
        'bnb' => 'BNB (BSC)',
        'polygon' => 'Polygon',
        'arbitrum' => 'Arbitrum',
        'optimism' => 'Optimism',
        'avalanche' => 'Avalanche',
        'sonic' => 'Sonic',
        'tron' => 'Tron',
        'bitcoin' => 'Bitcoin',
        'dogecoin' => 'Dogecoin',
        'litecoin' => 'Litecoin',
        'dash' => 'Dash',
    ];

    public function index()
    {
        return view('dashboard.hd-wallet.wallets.index', [
            'wallets' => $this->wallets(),
            'networks' => self::NETWORKS,
        ]);
    }

    public function store(Request $request, TwoFactorAuthenticationProvider $twoFactor)
    {
        $validator = Validator::make($request->all(), [
            'wallet_id' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'networks' => ['required', 'array'],
            'networks.*' => [Rule::in(array_keys(self::NETWORKS))],
            // No spaces, so a plain seed phrase pasted here by mistake is refused
            'ciphertext' => ['required', 'string', 'min:100', 'max:10000', 'regex:/^[A-Za-z0-9+\/=._-]+$/'],
            'code' => ['required', 'string'],
        ], [
            'wallet_id.regex' => 'شناسهٔ ولت فقط می‌تواند حروف انگلیسی، عدد، - و _ داشته باشد.',
            'networks.required' => 'حداقل یک شبکه را انتخاب کنید.',
            'ciphertext.*' => 'متن رمزشده معتبر نیست. خود seed را هیچ‌وقت اینجا وارد نکنید.',
            'code.required' => 'کد دو مرحله‌ای را وارد کنید.',
        ], ['wallet_id' => 'شناسهٔ ولت', 'name' => 'نام ولت', 'description' => 'توضیحات']);

        if ($validator->fails()) {
            return $this->refuse($request, $validator);
        }

        // A stolen session alone must not be enough
        $admin = $request->user('admin');
        if (! $admin->twoFAStatus()) {
            return $this->refuse($request, ['code' => 'اول 2FA را در پروفایل خودتان فعال کنید.']);
        }
        if (! $twoFactor->verify(Fortify::currentEncrypter()->decrypt($admin->two_factor_secret), $request->input('code'))) {
            return $this->refuse($request, ['code' => 'کد دو مرحله‌ای درست نیست یا قبلاً استفاده شده است. کد بعدی را وارد کنید.']);
        }

        $data = $validator->validated();
        $context = [
            'admin_id' => $admin->id,
            'ip' => $request->ip(),
            'wallet_id' => $data['wallet_id'],
            'networks' => $data['networks'],
        ];

        try {
            $response = $this->client()->timeout(30)->post('/api/wallets/import/encrypted', [
                'walletId' => $data['wallet_id'],
                'name' => $data['name'],
                'description' => $data['description'] ?? '',
                'ciphertextBlob' => $data['ciphertext'],
                'supportedNetworks' => $data['networks'],
            ]);
        } catch (\Throwable $exception) {
            Log::channel('hd-wallet')->error('HD wallet import: no answer', $context + ['error' => $exception->getMessage()]);

            return $this->refuse($request, ['api' => 'سرویس ولت جواب نداد. قبل از تلاش دوباره، لیست ولت‌ها را ببینید.']);
        }

        if (! $response->successful()) {
            $reason = collect([$response->json('error'), $response->json('details')])->filter(fn ($text) => is_string($text))->implode(': ');
            Log::channel('hd-wallet')->warning('HD wallet import refused', $context + ['status' => $response->status(), 'error' => $reason]);

            return $this->refuse($request, ['api' => $response->status() === 409
                ? 'ولتی با این شناسه از قبل وجود دارد.'
                : 'سرویس ولت ایمپورت را قبول نکرد: ' . ($reason ?: $response->status())]);
        }

        Log::channel('hd-wallet')->warning('HD wallet imported', $context);

        return redirect()->route('admin.hd-wallet.wallets')
            ->with('success', "ولت {$data['wallet_id']} اضافه شد. حالا آن را در «لیست ارزها» به کوین اصلی هر شبکه وصل کنید.");
    }

    /** Back to the form without the encrypted seed and the code: old input is stored in the session. */
    private function refuse(Request $request, mixed $errors)
    {
        return redirect()->route('admin.hd-wallet.wallets')
            ->withErrors($errors)
            ->withInput($request->only(['wallet_id', 'name', 'description', 'networks']));
    }

    /** @return array<int, array>|null null when the wallet service does not answer */
    private function wallets(): ?array
    {
        try {
            $response = $this->client()->timeout(15)->get('/api/wallets', ['limit' => 100]);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }

        return $response->successful() ? $response->json('data.wallets', []) : null;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('hd-wallet.new_base_url'), '/'))
            ->acceptJson()
            ->withHeaders(['x-api-key' => config('hd-wallet.api_key')]);
    }
}
