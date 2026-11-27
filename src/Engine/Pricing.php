<?php

namespace AskRex\Engine;

/**
 * Estimated cost of an AI call, in USD, from a price table per model (prices per million tokens).
 *
 * The built-in table below holds the providers' list prices; config ai.prices overrides or adds models, e.g.
 *   'prices' => ['gemini-3.6-flash' => [['from' => '2026-01-01', 'input' => 0, 'output' => 0, 'cache_read' => 0]]]
 * for a free-tier key that is never billed. Each model has a list of periods; the one with the latest
 * 'from' date on or before the call is used, so announced price changes can be entered ahead of time.
 * Keys per period: input, output, cache_read, cache_write_5m, cache_write_1h (missing cache keys fall back to input).
 * A model without a price gets a NULL cost, which the usage page reports.
 */
class Pricing
{
    /**
     * List prices (USD per 1M tokens). Claude: Anthropic model table as of 2026-10-06 (cache writes 1.25x input
     * for 5 minutes, 2x for 1 hour). Gemini: ai.google.dev/gemini-api/docs/pricing as fetched 2026-10-27,
     * paid tier, output includes thinking; Gemini caching here is implicit (no storage cost).
     */
    private const DEFAULTS = [
        'claude-fable-5-1' => [['from' => '2026-01-01', 'input' => 10.00, 'output' => 50.00, 'cache_read' => 0.25, 'cache_write_5m' => 12.50, 'cache_write_1h' => 20.00]],
        'claude-opus-5-5' => [['from' => '2026-01-01', 'input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write_5m' => 5.00, 'cache_write_1h' => 8.00]],
        'claude-opus-5' => [['from' => '2026-01-01', 'input' => 5.00, 'output' => 25.00, 'cache_read' => 0.50, 'cache_write_5m' => 6.25, 'cache_write_1h' => 10.00]],
        'claude-opus-4-8' => [['from' => '2026-01-01', 'input' => 5.00, 'output' => 25.00, 'cache_read' => 0.50, 'cache_write_5m' => 6.25, 'cache_write_1h' => 10.00]],
        'claude-sonnet-5-5' => [['from' => '2026-01-01', 'input' => 2.00, 'output' => 10.00, 'cache_read' => 0.20, 'cache_write_5m' => 2.50, 'cache_write_1h' => 4.00]],
        'claude-sonnet-5' => [['from' => '2026-01-01', 'input' => 2.00, 'output' => 10.00, 'cache_read' => 0.20, 'cache_write_5m' => 2.50, 'cache_write_1h' => 4.00]],
        // Prompts up to 100K tokens (above that $0.50 / $2.50); Ask REX prompts stay well below.
        'claude-haiku-5-5' => [['from' => '2026-01-01', 'input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write_5m' => 0.125, 'cache_write_1h' => 0.20]],
        'gemini-3.8-flash' => [
            ['from' => '2026-01-01', 'input' => 0.75, 'output' => 3.75, 'cache_read' => 0.075],
            ['from' => '2027-01-01', 'input' => 1.50, 'output' => 7.50, 'cache_read' => 0.15],
        ],
        'gemini-3.6-flash' => [
            ['from' => '2026-01-01', 'input' => 0.75, 'output' => 3.75, 'cache_read' => 0.075],
            ['from' => '2027-01-01', 'input' => 1.50, 'output' => 7.50, 'cache_read' => 0.15],
        ],
        'gemini-3-flash-preview' => [['from' => '2026-01-01', 'input' => 0.50, 'output' => 3.00, 'cache_read' => 0.05]],
        'gemini-2.5-flash' => [['from' => '2026-01-01', 'input' => 0.30, 'output' => 2.50, 'cache_read' => 0.03]],
        'demo' => [['from' => '2026-01-01', 'input' => 0, 'output' => 0, 'cache_read' => 0]],
    ];

    /** @var array<string, array<int, array<string, mixed>>> */
    private $prices;

    /**
     * @param mixed $config the config service
     */
    public function __construct($config)
    {
        $this->prices = array_merge(self::DEFAULTS, (array) ($config->get('ai.prices') ?: []));
    }

    /**
     * @param array{input: int, output: int, cache_read: int, cache_write_5m: int, cache_write_1h: int} $tokens
     * @return float|null USD, or null when the model has no price
     */
    public function cost(string $model, array $tokens, ?string $date = null): ?float
    {
        $price = $this->price($model, $date ?? date('Y-m-d'));
        if ($price === null) {
            return null;
        }
        $input = (float) $price['input'];
        $cost = $tokens['input'] * $input
            + $tokens['output'] * (float) $price['output']
            + $tokens['cache_read'] * (float) ($price['cache_read'] ?? $input)
            + $tokens['cache_write_5m'] * (float) ($price['cache_write_5m'] ?? $input)
            + $tokens['cache_write_1h'] * (float) ($price['cache_write_1h'] ?? $input);
        return round($cost / 1000000, 6);
    }

    /**
     * The price period of $model in effect on $date. Models are matched exactly, then without a date suffix
     * (claude-x-20260101) or provider prefix (models/gemini-x).
     */
    private function price(string $model, string $date): ?array
    {
        $model = strtolower(preg_replace('#^models/#', '', $model));
        $periods = $this->prices[$model] ?? $this->prices[preg_replace('/-\d{8}$/', '', $model)] ?? null;
        if (empty($periods)) {
            return null;
        }
        $current = null;
        foreach ($periods as $period) {
            if (($period['from'] ?? '0000-00-00') <= $date && ($current === null || $period['from'] > $current['from'])) {
                $current = $period;
            }
        }
        return $current;
    }
}
