<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\GachaConfig;
use App\Models\Machine;
use App\Models\PaymentOrder;
use App\Models\Pull;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PlayerController extends Controller
{
    public function splash(): View
    {
        return view('player.splash');
    }

    public function onboarding(): View
    {
        return view('player.onboarding');
    }

    public function dashboard(Request $request): View
    {
        /** @var User $user */
        $user = $request->user()->load('signers');
        $wallet = $this->ensureWallet($user);
        $activeConfig = $this->activeConfig();
        $priceIdr = (int) ($activeConfig?->manifest_json['price_idr'] ?? 10000);
        $featuredMachine = Machine::query()->where('status', 'ACTIVE')->orderBy('machine_code')->first();
        $primarySigner = $this->primarySigner($user);

        $recentPulls = Pull::query()
            ->with(['machine:id,machine_code,name', 'drawRecord', 'dispenseJob', 'refund'])
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        $recentTopups = PaymentOrder::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return view('player.dashboard', [
            'user' => $user,
            'wallet' => $wallet,
            'activeConfig' => $activeConfig,
            'priceIdr' => $priceIdr,
            'readyPulls' => $priceIdr > 0 ? intdiv($wallet->available_balance, $priceIdr) : 0,
            'featuredMachine' => $featuredMachine,
            'primarySigner' => $primarySigner,
            'recentPulls' => $recentPulls,
            'recentTopups' => $recentTopups,
            'chainId' => (int) config('services.blockchain.chain_id', 84532),
        ]);
    }

    public function wallet(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $wallet = $this->ensureWallet($user);
        $totalPulls = Pull::query()->where('user_id', $user->id)->count();
        $orders = PaymentOrder::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $ledgerEntries = $wallet->ledgerEntries()
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return view('player.wallet', [
            'user' => $user,
            'wallet' => $wallet,
            'totalPulls' => $totalPulls,
            'orders' => $orders,
            'ledgerEntries' => $ledgerEntries,
        ]);
    }

    public function scan(Request $request): View
    {
        /** @var User $user */
        $user = $request->user()->load('signers');
        $wallet = $this->ensureWallet($user);
        $activeConfig = $this->activeConfig();
        $machines = Machine::query()
            ->where('status', 'ACTIVE')
            ->orderBy('machine_code')
            ->get(['machine_code', 'name', 'status', 'last_seen_at']);

        return view('player.scan', [
            'user' => $user,
            'wallet' => $wallet,
            'activeConfig' => $activeConfig,
            'priceIdr' => (int) ($activeConfig?->manifest_json['price_idr'] ?? 10000),
            'machines' => $machines,
            'primarySigner' => $this->primarySigner($user),
            'chainId' => (int) config('services.blockchain.chain_id', 84532),
        ]);
    }

    public function pullConfirmation(Request $request): View
    {
        /** @var User $user */
        $user = $request->user()->load('signers');
        $wallet = $this->ensureWallet($user);
        $activeConfig = $this->activeConfig();
        $machineCode = strtoupper(trim((string) $request->query('machine_id', '')));
        $machineNonce = strtolower(trim((string) $request->query('machine_nonce', '')));
        $configVersion = (int) $request->query('config_version', (int) ($activeConfig?->config_version ?? 1));

        $machine = $machineCode !== ''
            ? Machine::query()->where('machine_code', $machineCode)->first()
            : Machine::query()->where('status', 'ACTIVE')->orderBy('machine_code')->first();

        $priceIdr = (int) ($activeConfig?->manifest_json['price_idr'] ?? 10000);
        $prizes = $activeConfig?->manifest_json['prizes'] ?? [];
        $totalWeight = max(1, (int) ($activeConfig?->total_weight ?? 100));

        return view('player.pull-confirmation', [
            'user' => $user,
            'wallet' => $wallet,
            'activeConfig' => $activeConfig,
            'configVersion' => $configVersion,
            'machine' => $machine,
            'machineCode' => $machineCode !== '' ? $machineCode : ($machine?->machine_code ?? ''),
            'machineNonce' => $machineNonce,
            'priceIdr' => $priceIdr,
            'prizes' => $prizes,
            'totalWeight' => $totalWeight,
            'primarySigner' => $this->primarySigner($user),
            'chainId' => (int) config('services.blockchain.chain_id', 84532),
            'contractAddress' => (string) config('services.blockchain.contract_address', ''),
        ]);
    }

    public function receipt(Request $request, string $pullId): View
    {
        /** @var User $user */
        $user = $request->user();
        $validFormat = preg_match('/^0x[0-9a-fA-F]{64}$/', $pullId) === 1;

        $pull = $validFormat
            ? Pull::query()
                ->with(['machine:id,machine_code,name', 'drawRecord', 'dispenseJob', 'refund'])
                ->where('pull_id', $pullId)
                ->first()
            : null;

        $errorState = null;
        if (! $validFormat) {
            $errorState = 'INVALID_FORMAT';
        } elseif (! $pull) {
            $errorState = 'NOT_FOUND';
        } elseif ($pull->user_id !== $user->id) {
            $errorState = 'FORBIDDEN';
            $pull = null;
        }

        return view('player.receipt', [
            'user' => $user,
            'requestedPullId' => $pullId,
            'pull' => $pull,
            'errorState' => $errorState,
            'chainId' => (int) config('services.blockchain.chain_id', 84532),
            'contractAddress' => (string) config('services.blockchain.contract_address', ''),
        ]);
    }

    public function drawResult(Request $request, string $pullId): View
    {
        /** @var User $user */
        $user = $request->user();
        $validFormat = preg_match('/^0x[0-9a-fA-F]{64}$/', $pullId) === 1;

        $pull = $validFormat
            ? Pull::query()
                ->with(['machine:id,machine_code,name', 'drawRecord', 'dispenseJob', 'refund'])
                ->where('pull_id', $pullId)
                ->first()
            : null;

        $errorState = null;
        if (! $validFormat) {
            $errorState = 'INVALID_FORMAT';
        } elseif (! $pull) {
            $errorState = 'NOT_FOUND';
        } elseif ($pull->user_id !== $user->id) {
            $errorState = 'FORBIDDEN';
            $pull = null;
        }

        return view('player.draw-result', [
            'user' => $user,
            'requestedPullId' => $pullId,
            'pull' => $pull,
            'errorState' => $errorState,
        ]);
    }

    public function history(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $pulls = Pull::query()
            ->with(['machine:id,machine_code,name', 'drawRecord', 'dispenseJob', 'refund'])
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'pulls_page');

        $topups = PaymentOrder::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return view('player.history', [
            'user' => $user,
            'pulls' => $pulls,
            'topups' => $topups,
        ]);
    }

    public function audit(Request $request): View
    {
        $rawPullId = trim((string) $request->query('pullId', $request->query('pull_id', '')));
        $initialAudit = null;
        $initialState = 'EMPTY';

        if ($rawPullId !== '') {
            if (preg_match('/^0x[0-9a-fA-F]{64}$/', $rawPullId) !== 1) {
                $initialState = 'INVALID';
            } else {
                $pull = Pull::query()
                    ->with(['machine:id,machine_code,name', 'drawRecord', 'refund'])
                    ->where('pull_id', $rawPullId)
                    ->first();

                if (! $pull) {
                    $initialState = 'NOT_FOUND';
                } else {
                    $config = GachaConfig::query()
                        ->where('config_version', $pull->config_version)
                        ->first();
                    $initialAudit = [
                        'pull_id' => $pull->pull_id,
                        'pull_status' => $pull->status,
                        'machine_code' => $pull->machine?->machine_code,
                        'config_version' => $pull->config_version,
                        'config_hash' => $config?->config_hash,
                        'manifest_hash' => $config?->manifest_hash,
                        'draw_record' => $pull->drawRecord?->toArray(),
                        'refund' => $pull->refund?->toArray(),
                        'created_at' => $pull->created_at?->toIso8601String(),
                    ];
                    $initialState = 'FOUND';
                }
            }
        }

        return view('player.audit', [
            'requestedPullId' => $rawPullId,
            'initialAudit' => $initialAudit,
            'initialState' => $initialState,
            'chainId' => (int) config('services.blockchain.chain_id', 84532),
        ]);
    }

    public function profile(Request $request): View
    {
        /** @var User $user */
        $user = $request->user()->load('signers');
        $wallet = $this->ensureWallet($user);

        return view('player.profile', [
            'user' => $user,
            'wallet' => $wallet,
            'primarySigner' => $this->primarySigner($user),
            'chainId' => (int) config('services.blockchain.chain_id', 84532),
        ]);
    }

    private function ensureWallet(User $user): Wallet
    {
        return Wallet::query()->firstOrCreate(
            ['user_id' => $user->id, 'currency' => 'IDR'],
            ['available_balance' => 0, 'reserved_balance' => 0, 'version' => 0],
        );
    }

    private function activeConfig(): ?GachaConfig
    {
        return GachaConfig::query()
            ->where('local_status', 'ACTIVE')
            ->orderByDesc('config_version')
            ->first();
    }

    private function primarySigner(User $user)
    {
        $chainId = (int) config('services.blockchain.chain_id', 84532);

        return $user->signers()
            ->where('chain_id', $chainId)
            ->orderByDesc('is_primary')
            ->first();
    }
}
