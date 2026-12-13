<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Alert\CreateAlert;
use App\Http\Resources\AlertResource;
use App\Models\Alert;
use App\Support\Ai;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('create-alert')]
#[Description('Create an alert that notifies the authenticated user when a value crosses a line: a symbol\'s price ("price"), a portfolio\'s market gain %, market gain, market value, or day change % ("portfolio"), or a condition checked by AI each weekday or Friday ("ai_watch", only when AI features are on). Alerts fire on the next crossing, not if the value is already past the line. Every alert shows in the notification bell; email and a webhook are optional.')]
class CreateAlertTool extends Tool
{
    public function handle(Request $request, CreateAlert $action): Response
    {
        if ($request->get('type') === Alert::TYPE_AI_WATCH && ! Ai::enabled()) {
            return Response::error('AI features are off on this server, so AI watches can\'t be created.');
        }

        $alert = $action->handle($request->all());

        return Response::text((string) json_encode(AlertResource::make($alert->load(['portfolio', 'marketData', 'user']))->resolve()));
    }

    /**
     * The fields an alert can be created or updated with.
     *
     * @return array<string, JsonSchema>
     */
    public static function alertFields(JsonSchema $schema): array
    {
        return [
            'symbol' => $schema->string()
                ->description('For a price alert: the symbol to watch, e.g. AAPL. It does not have to be held.'),

            'portfolio_id' => $schema->string()
                ->description('For a portfolio alert or AI watch: the portfolio it is about. Leave out for all portfolios (wishlists left out).'),

            'metric' => $schema->string()
                ->enum(Alert::PORTFOLIO_METRICS)
                ->description('For a portfolio alert: what to watch. Percentages are numbers like 20 for 20%; amounts are in the user\'s display currency.'),

            'direction' => $schema->string()
                ->enum([Alert::DIRECTION_ABOVE, Alert::DIRECTION_BELOW])
                ->description('For a price or portfolio alert: fire when the value rises above or falls below the threshold.'),

            'threshold' => $schema->number()
                ->description('For a price or portfolio alert: the line to watch. Prices are in the symbol\'s currency.'),

            'prompt' => $schema->string()
                ->description('For an AI watch: the condition to watch for, in plain words, e.g. "Any of my holdings announces a dividend cut". Up to '.Alert::PROMPT_MAX_LENGTH.' characters.'),

            'check_frequency' => $schema->string()
                ->enum([Alert::FREQUENCY_DAILY, Alert::FREQUENCY_WEEKLY])
                ->description('For an AI watch: check each weekday ("daily", the default) or on Fridays ("weekly").'),

            'repeat' => $schema->string()
                ->enum([Alert::REPEAT_ONCE, Alert::REPEAT_EVERY_CROSSING])
                ->description('"once" turns the alert off after it fires; "every_crossing" (the default) fires again each time the value crosses back over the line.'),

            'notify_email' => $schema->boolean()
                ->description('Also email the user when the alert fires.'),

            'webhook_url' => $schema->string()
                ->description('Also post the alert as JSON to this http(s) URL. Set to an empty string to stop.'),

            'ai_message' => $schema->boolean()
                ->description('For a price or portfolio alert, when AI features are on: have AI write the message, with context such as the user\'s position, in place of the standard one.'),
        ];
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()
                ->enum(CreateAlert::allowedTypes())
                ->description('What the alert watches.')
                ->required(),

            ...self::alertFields($schema),
        ];
    }
}
