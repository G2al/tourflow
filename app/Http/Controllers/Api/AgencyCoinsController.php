<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgencyCoinTransaction;
use App\Support\CamelKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Wallet Queen Coins dell'agenzia autenticata: saldo e movimenti.
 * 1 coin = 1 €; oggi si accumulano soltanto (+1 per ogni pratica saldata).
 */
class AgencyCoinsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $agency = $request->user()->agency;
        abort_unless($agency, 403, 'Disponibile solo per le agenzie.');

        $transactions = $agency->coinTransactions()->with('booking:id,code')->latest()->limit(100)->get();

        return response()->json(['data' => CamelKeys::convert([
            'name' => 'Queen Coins',
            'balance' => $agency->coinsBalance(),
            'value_per_coin' => 1.0,
            'currency' => 'EUR',
            'can_spend' => false,
            'image_url' => asset('images/queen-coin.png'),
            'icon_url' => asset('images/queen-coin-mono.png'),
            'transactions' => $transactions->map(fn (AgencyCoinTransaction $transaction) => [
                'id' => $transaction->id,
                'amount' => $transaction->amount,
                'reason' => $transaction->reason,
                'booking_code' => $transaction->booking?->code,
                'created_at' => $transaction->created_at->toIso8601String(),
            ])->all(),
        ])]);
    }
}
