<?php

namespace App\Console\Commands;

use App\Services\Binance\SpotEquityValuator;
use App\Services\BinanceSpotAPI\Convert;
use App\Services\BinanceSpotAPI\Market;
use App\Services\BinanceSpotAPI\Trade;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

class SweepToUsdt extends Command
{
    protected $signature = 'binance:sweep-usdt
        {--execute : Actually place sells / converts (default is dry-run)}
        {--min-usd=0.5 : Skip assets marked below this USDT value}
        {--ignore=ETHW : Comma-separated assets to skip}';

    protected $description = 'Sweep every free spot leftover into USDT (market sell, Convert fallback). Dry-run by default.';

    protected string $apiUrl = 'https://api.binance.com/api/v3';

    /** @var array<string, array<string, mixed>> */
    protected array $exchangeInfoCache = [];

    protected ?PendingRequest $binanceHttp = null;

    public function handle(SpotEquityValuator $valuator): int
    {
        $execute = (bool) $this->option('execute');
        $minUsd = max(0.0, (float) $this->option('min-usd'));
        $ignore = array_values(array_unique(array_merge(
            ['USDT'],
            $this->parseList((string) $this->option('ignore')),
        )));

        $trade = new Trade;
        $balances = $trade->freeBalancesMap();
        if ($balances === []) {
            $this->error('Could not load free balances.');

            return self::FAILURE;
        }

        $usdtBefore = (float) ($balances['USDT'] ?? 0);
        $this->info(sprintf(
            'Mode: %s | free USDT: %s | min-usd: %s',
            $execute ? 'EXECUTE' : 'DRY-RUN',
            number_format($usdtBefore, 8, '.', ''),
            number_format($minUsd, 2, '.', '')
        ));

        $candidates = [];
        foreach ($balances as $asset => $qty) {
            $asset = strtoupper((string) $asset);
            $qty = (float) $qty;
            if ($qty < 1e-8) {
                continue;
            }
            if (in_array($asset, $ignore, true)) {
                continue;
            }

            $marked = $valuator->value([$asset => $qty]);
            $usd = $marked['total'];
            if ($usd + 1e-12 < $minUsd) {
                $this->line(sprintf(
                    'skip %-8s qty=%s marked≈%s (below min-usd)%s',
                    $asset,
                    $this->fmtQty($qty),
                    number_format($usd, 4, '.', ''),
                    $marked['skipped'] !== [] ? ' [unpriced]' : ''
                ));
                continue;
            }

            $candidates[] = [
                'asset' => $asset,
                'qty' => $qty,
                'usd' => $usd,
            ];
        }

        if ($candidates === []) {
            $this->warn('Nothing to sweep.');

            return self::SUCCESS;
        }

        usort($candidates, fn ($a, $b) => $b['usd'] <=> $a['usd']);

        $this->table(
            ['Asset', 'Free qty', 'Marked USDT', 'Plan'],
            array_map(function (array $row) {
                $plan = $this->planFor($row['asset'], $row['qty'], $row['usd']);

                return [
                    $row['asset'],
                    $this->fmtQty($row['qty']),
                    number_format($row['usd'], 4, '.', ''),
                    $plan['summary'],
                ];
            }, $candidates)
        );

        if (! $execute) {
            $this->comment('Dry-run only. Re-run with --execute to place orders.');

            return self::SUCCESS;
        }

        $ok = 0;
        $fail = 0;
        foreach ($candidates as $row) {
            $plan = $this->planFor($row['asset'], $row['qty'], $row['usd']);
            $this->info("→ {$row['asset']}: {$plan['summary']}");

            try {
                if ($plan['method'] === 'market_sell') {
                    $this->marketSell($plan['symbol'], $row['asset'], $row['qty']);
                } elseif ($plan['method'] === 'convert') {
                    $this->convertToUsdt($row['asset'], $row['qty']);
                } else {
                    $this->warn("  skipped: {$plan['summary']}");
                    $fail++;
                    continue;
                }
                $ok++;
                $this->info("  done");
            } catch (\Throwable $e) {
                $fail++;
                $this->error('  failed: '.$e->getMessage());
                report($e);
            }

            usleep(250_000);
        }

        $usdtAfter = (float) ($trade->freeBalancesMap()['USDT'] ?? 0);
        $this->newLine();
        $this->info(sprintf(
            'Finished. ok=%d fail=%d | USDT %s → %s (Δ %+0.8f)',
            $ok,
            $fail,
            number_format($usdtBefore, 8, '.', ''),
            number_format($usdtAfter, 8, '.', ''),
            $usdtAfter - $usdtBefore
        ));

        return $fail > 0 && $ok === 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{method: string, symbol?: string, summary: string}
     */
    protected function planFor(string $asset, float $qty, float $usd): array
    {
        $symbol = $asset.'USDT';
        $info = $this->cachedExchangeSymbol($symbol);
        $status = (string) ($info['status'] ?? '');

        if ($info !== [] && $status === 'TRADING') {
            $stepped = $this->stepLotQty($symbol, $qty);
            if ($stepped <= 0) {
                return [
                    'method' => 'skip',
                    'summary' => "qty too small for {$symbol} LOT_SIZE",
                ];
            }

            $min = $this->symbolMinNotional($symbol);
            $bid = $this->bookBid($symbol);
            $notional = $bid > 0 ? $stepped * $bid : $usd;
            if ($min > 0 && $notional + 1e-12 < $min) {
                return [
                    'method' => 'convert',
                    'summary' => sprintf(
                        'convert→USDT (market notional %.4f < minNotional %.4f)',
                        $notional,
                        $min
                    ),
                ];
            }

            return [
                'method' => 'market_sell',
                'symbol' => $symbol,
                'summary' => sprintf('MARKET SELL %s qty=%s (~%.4f USDT)', $symbol, $this->fmtQty($stepped), $notional),
            ];
        }

        return [
            'method' => 'convert',
            'summary' => 'convert→USDT (no TRADING '.$symbol.' pair)',
        ];
    }

    protected function marketSell(string $symbol, string $asset, float $qty): void
    {
        $stepped = $this->stepLotQty($symbol, $qty);
        if ($stepped <= 0) {
            throw new \RuntimeException("{$symbol}: stepped qty is 0");
        }

        $precision = $this->lotPrecision($symbol);
        $params = [
            'symbol' => $symbol,
            'side' => 'SELL',
            'type' => 'MARKET',
            'quantity' => $precision > 0
                ? number_format($stepped, $precision, '.', '')
                : (string) (int) $stepped,
            'timestamp' => (new Market)->CheckServerTime(),
        ];

        $response = (new Trade)->newOrder($params);
        $body = $this->orderResponseBody($response);
        if ($response instanceof ClientException) {
            throw new \RuntimeException($body);
        }

        $decoded = json_decode($body, true);
        if (! is_array($decoded) || empty($decoded['orderId'])) {
            throw new \RuntimeException('Unexpected order response: '.$body);
        }

        $this->line('  orderId='.$decoded['orderId'].' status='.($decoded['status'] ?? '?'));
    }

    protected function convertToUsdt(string $asset, float $qty): void
    {
        $convert = new Convert;
        $quoteParams = [
            'fromAsset' => $asset,
            'toAsset' => 'USDT',
            'fromAmount' => rtrim(rtrim(sprintf('%.10f', $qty), '0'), '.') ?: '0',
        ];

        $quoteResponse = $convert->sendQuote($quoteParams);
        if ($quoteResponse instanceof ClientException) {
            throw new \RuntimeException($this->orderResponseBody($quoteResponse));
        }

        $quoteBody = $this->orderResponseBody($quoteResponse);
        $quote = json_decode($quoteBody, true);
        if (! is_array($quote) || empty($quote['quoteId'])) {
            throw new \RuntimeException('Convert quote invalid: '.$quoteBody);
        }

        $this->line(sprintf(
            '  quoteId=%s from=%s to≈%s USDT',
            $quote['quoteId'],
            $quote['fromAmount'] ?? $qty,
            $quote['toAmount'] ?? '?'
        ));

        usleep(200_000);

        $accept = $convert->acceptQuote(['quoteId' => $quote['quoteId']]);
        if ($accept instanceof ClientException) {
            throw new \RuntimeException($this->orderResponseBody($accept));
        }

        $acceptBody = $this->orderResponseBody($accept);
        $accepted = json_decode($acceptBody, true);
        if (! is_array($accepted) || empty($accepted['orderId'])) {
            // Some convert accepts return quoteId/orderStatus without orderId
            if (! is_array($accepted) || (($accepted['orderStatus'] ?? '') !== 'SUCCESS' && empty($accepted['quoteId']))) {
                throw new \RuntimeException('Convert accept failed: '.$acceptBody);
            }
        }

        $this->line('  convert '.$acceptBody);
    }

    protected function stepLotQty(string $symbol, float $qty): float
    {
        $filters = collect($this->cachedExchangeSymbol($symbol)['filters'] ?? []);
        $lot = $filters->firstWhere('filterType', 'LOT_SIZE') ?? [];
        $stepSize = (float) ($lot['stepSize'] ?? 0.00000001);
        if ($stepSize <= 0) {
            $stepSize = 0.00000001;
        }

        $stepped = floor($qty / $stepSize) * $stepSize;
        $precision = $this->lotPrecision($symbol);

        return $precision > 0
            ? (float) number_format($stepped, $precision, '.', '')
            : (float) (int) $stepped;
    }

    protected function lotPrecision(string $symbol): int
    {
        $filters = collect($this->cachedExchangeSymbol($symbol)['filters'] ?? []);
        $lot = $filters->firstWhere('filterType', 'LOT_SIZE') ?? [];
        $stepSize = (string) ($lot['stepSize'] ?? '0.00000001');
        $stepSize = rtrim($stepSize, '0');
        if (! str_contains($stepSize, '.')) {
            return 0;
        }

        return strlen(substr(strrchr($stepSize, '.') ?: '', 1));
    }

    protected function symbolMinNotional(string $symbol): float
    {
        $filters = collect($this->cachedExchangeSymbol($symbol)['filters'] ?? []);
        $row = $filters->firstWhere('filterType', 'NOTIONAL')
            ?? $filters->firstWhere('filterType', 'MIN_NOTIONAL');

        if (! $row) {
            return 0.0;
        }

        return (float) ($row['minNotional'] ?? $row['notional'] ?? 0);
    }

    protected function bookBid(string $symbol): float
    {
        try {
            $response = $this->binance()->get('ticker/bookTicker', ['symbol' => strtoupper($symbol)]);
            if (! $response->successful()) {
                return 0.0;
            }

            return (float) ($response->json('bidPrice') ?? 0);
        } catch (\Throwable) {
            return 0.0;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function cachedExchangeSymbol(string $symbol): array
    {
        $symbol = strtoupper($symbol);
        if (! isset($this->exchangeInfoCache[$symbol])) {
            try {
                $response = $this->binance()->get('exchangeInfo', ['symbol' => $symbol]);
                if (! $response->successful()) {
                    $this->exchangeInfoCache[$symbol] = [];
                } else {
                    $this->exchangeInfoCache[$symbol] = $response->json('symbols.0') ?? [];
                }
            } catch (\Throwable) {
                $this->exchangeInfoCache[$symbol] = [];
            }
        }

        return $this->exchangeInfoCache[$symbol];
    }

    protected function binance(): PendingRequest
    {
        return $this->binanceHttp ??= Http::baseUrl($this->apiUrl)
            ->timeout(20)
            ->connectTimeout(10)
            ->acceptJson();
    }

    /**
     * @return list<string>
     */
    protected function parseList(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($v) => strtoupper(trim($v)),
            explode(',', $raw)
        )));
    }

    protected function fmtQty(float $qty): string
    {
        $s = rtrim(rtrim(sprintf('%.10f', $qty), '0'), '.');

        return $s === '' ? '0' : $s;
    }

    protected function orderResponseBody(mixed $response): string
    {
        if ($response instanceof ClientException) {
            $resp = $response->getResponse();

            return $resp ? (string) $resp->getBody() : $response->getMessage();
        }

        if ($response instanceof ResponseInterface) {
            return (string) $response->getBody();
        }

        if ($response instanceof \Throwable) {
            return $response->getMessage();
        }

        return is_string($response) ? $response : json_encode($response);
    }
}
