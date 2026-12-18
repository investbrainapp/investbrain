<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use App\Models\Alert;
use App\Support\Ai;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Turns a sentence like "tell me if Apple drops under 180" into the alert form's fields.
 */
class DraftAlertAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    /**
     * @param  Collection<int, array{id: string, title: string}>  $portfolios
     */
    public function __construct(public readonly Collection $portfolios) {}

    public function instructions(): Stringable|string
    {
        $portfolios = $this->portfolios->isEmpty()
            ? 'The investor has no portfolios.'
            : "The investor's portfolios (ID: title):\n".Ai::untrusted($this->portfolios->map(fn (array $portfolio) => $portfolio['id'].': '.$portfolio['title'])->implode("\n"), 'portfolios')."\n\n".Ai::UNTRUSTED_DATA_RULES;

        return 'You turn an investor\'s description of an alert into the fields of an alert form.

Pick the type:
- "'.Alert::TYPE_PRICE.'" when they want to know a symbol\'s price rises above or falls below a level. Use the ticker symbol, e.g. AAPL for Apple.
- "'.Alert::TYPE_PORTFOLIO.'" when they want to know a portfolio\'s market gain %, market gain, market value, or day change % passes a level. Metric is one of '.implode(', ', Alert::PORTFOLIO_METRICS).'. Amounts are plain numbers; percentages are numbers like 20 for 20%.
- "'.Alert::TYPE_AI_WATCH.'" for anything else that needs judgment, such as news, dividends, or comparisons. Put the condition, written clearly, in "prompt".

Use a portfolio ID from the list below only when they name one; otherwise leave it empty for all portfolios. Set repeat to "'.Alert::REPEAT_ONCE.'" when they say once or only the first time, otherwise "'.Alert::REPEAT_EVERY_CROSSING.'". Leave fields that don\'t apply empty.

'.$portfolios;
    }

    public function schema(JsonSchema $schema): array
    {
        // strict structured output needs every field present, so fields that may not apply are nullable
        return [
            'type' => $schema->string()->enum([Alert::TYPE_PRICE, Alert::TYPE_PORTFOLIO, Alert::TYPE_AI_WATCH])->required(),
            'symbol' => $schema->string()->nullable()->description('Ticker symbol, for a price alert')->required(),
            'portfolio_id' => $schema->string()->nullable()->description('A portfolio ID from the list, or null for all portfolios')->required(),
            'metric' => $schema->string()->nullable()->description('For a portfolio alert: '.implode(', ', Alert::PORTFOLIO_METRICS))->required(),
            'direction' => $schema->string()->nullable()->description('For a price or portfolio alert: '.Alert::DIRECTION_ABOVE.' or '.Alert::DIRECTION_BELOW)->required(),
            'threshold' => $schema->number()->nullable()->description('The level, for a price or portfolio alert')->required(),
            'prompt' => $schema->string()->nullable()->description('The condition, for an AI watch')->required(),
            'repeat' => $schema->string()->enum([Alert::REPEAT_ONCE, Alert::REPEAT_EVERY_CROSSING])->required(),
        ];
    }
}
