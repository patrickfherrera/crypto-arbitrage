<?php

namespace App\Http\Controllers;

use App\Models\LiveTradeLog;
use App\Services\Binance\SpotEquityValuator;
use App\Services\BinanceSpotAPI\Trade;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LiveTradeLogsController extends Controller
{
    public function index(SpotEquityValuator $equity): Response
    {
        $summary = LiveTradeLog::query()
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN status = 'partial' THEN 1 ELSE 0 END) as partial")
            ->selectRaw('COALESCE(SUM(usdt_delta), 0) as net_usdt')
            ->selectRaw('COALESCE(AVG(usdt_delta_pct), 0) as mean_delta_pct')
            ->selectRaw('COALESCE(SUM(equity_delta), 0) as net_equity')
            ->selectRaw('COALESCE(AVG(equity_delta_pct), 0) as mean_equity_delta_pct')
            ->first();

        $wallet = $this->currentWalletEquity($equity);

        return Inertia::render('LiveTradeLogs/Index', [
            'wallet' => $wallet,
            'summary' => [
                'total' => (int) ($summary->total ?? 0),
                'completed' => (int) ($summary->completed ?? 0),
                'partial' => (int) ($summary->partial ?? 0),
                'net_usdt' => (float) ($summary->net_usdt ?? 0),
                'mean_delta_pct' => (float) ($summary->mean_delta_pct ?? 0),
                'net_equity' => (float) ($summary->net_equity ?? 0),
                'mean_equity_delta_pct' => (float) ($summary->mean_equity_delta_pct ?? 0),
            ],
            'logs' => $this->filteredLogsQuery()
                ->with([
                    'coinArbitrage:id,coin_one_id,coin_two_id,coin_three_id',
                    'coinArbitrage.coin_one:id,symbol',
                    'coinArbitrage.coin_two:id,symbol',
                    'coinArbitrage.coin_three:id,symbol',
                ])
                ->orderByDesc('id')
                ->paginate(25)
                ->withQueryString()
                ->through(function (LiveTradeLog $log) {
                    return [
                        'id' => $log->id,
                        'created_at' => $log->created_at?->toIso8601String(),
                        'source' => $log->source,
                        'path' => $this->pathLabel($log),
                        'direction' => $log->direction,
                        'capital' => $log->capital,
                        'usdt_before' => $log->usdt_before,
                        'usdt_after' => $log->usdt_after,
                        'usdt_delta' => $log->usdt_delta,
                        'usdt_delta_pct' => $log->usdt_delta_pct,
                        'equity_before' => $log->equity_before,
                        'equity_after' => $log->equity_after,
                        'equity_delta' => $log->equity_delta,
                        'equity_delta_pct' => $log->equity_delta_pct,
                        'sim_profit_pct' => $log->sim_profit_pct,
                        'quote_age_ms' => $log->quote_age_ms,
                        'status' => $log->status,
                        'error' => $log->error,
                    ];
                }),
            'filters' => [
                'status' => Request::input('status'),
            ],
        ]);
    }

    public function export(): StreamedResponse
    {
        $filename = 'live-trades-'.now()->format('Y-m-d-His').'.csv';

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');

            fputcsv($out, [
                'id',
                'created_at',
                'path',
                'direction',
                'capital',
                'usdt_before',
                'usdt_after',
                'usdt_delta',
                'usdt_delta_pct',
                'equity_before',
                'equity_after',
                'equity_delta',
                'equity_delta_pct',
                'sim_profit_pct',
                'quote_age_ms',
                'status',
                'source',
                'error',
                'coin_arbitrage_id',
            ]);

            $query = $this->filteredLogsQuery()
                ->with([
                    'coinArbitrage:id,coin_one_id,coin_two_id,coin_three_id',
                    'coinArbitrage.coin_one:id,symbol',
                    'coinArbitrage.coin_two:id,symbol',
                    'coinArbitrage.coin_three:id,symbol',
                ])
                ->orderByDesc('id');

            foreach ($query->cursor() as $log) {
                /** @var LiveTradeLog $log */
                fputcsv($out, [
                    $log->id,
                    $log->created_at?->toIso8601String(),
                    $this->pathLabel($log),
                    $log->direction,
                    $log->capital,
                    $log->usdt_before,
                    $log->usdt_after,
                    $log->usdt_delta,
                    $log->usdt_delta_pct,
                    $log->equity_before,
                    $log->equity_after,
                    $log->equity_delta,
                    $log->equity_delta_pct,
                    $log->sim_profit_pct,
                    $log->quote_age_ms,
                    $log->status,
                    $log->source,
                    $log->error,
                    $log->coin_arbitrage_id,
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function filteredLogsQuery(): Builder
    {
        return LiveTradeLog::query()
            ->when(Request::filled('status'), fn ($q) => $q->where('status', Request::input('status')));
    }

    protected function pathLabel(LiveTradeLog $log): string
    {
        $arb = $log->coinArbitrage;

        return $arb
            ? $arb->coin_one->symbol.' → '.$arb->coin_two->symbol.' → '.$arb->coin_three->symbol
            : '—';
    }

    /**
     * @return array{est_total_usdt: float|null, usdt: float|null, spot_marked_usdt: float|null, skipped: list<string>, error: string|null}
     */
    protected function currentWalletEquity(SpotEquityValuator $equity): array
    {
        try {
            $trade = new Trade;
            $estTotal = $trade->walletEstTotalUsdt();
            $balances = $trade->portfolioBalancesMap();
            $valued = $equity->value($balances);

            // Prefer Binance's own wallet total when available (matches dashboard Est. Total).
            $displayTotal = $estTotal !== null && $estTotal > 0
                ? $estTotal
                : $valued['total'];

            return [
                'est_total_usdt' => $displayTotal,
                'usdt' => (float) ($balances['USDT'] ?? 0),
                'spot_marked_usdt' => $valued['total'],
                'skipped' => $valued['skipped'],
                'error' => null,
            ];
        } catch (\Throwable $e) {
            report($e);

            return [
                'est_total_usdt' => null,
                'usdt' => null,
                'spot_marked_usdt' => null,
                'skipped' => [],
                'error' => $e->getMessage(),
            ];
        }
    }
}
