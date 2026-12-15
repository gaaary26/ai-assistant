<?php

namespace App\Http\Controllers;

use App\Ai\Agents\ToolAssistant;
use App\Enums\AiProvider;
use App\Http\Requests\ToolChatRequest;
use App\Models\BikeStation;
use Generator;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\StreamedEvent;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ToolAssistantController extends Controller
{
    /**
     * The message shown to the visitor when the AI provider cannot handle the request.
     */
    private const string PROVIDER_FAILURE_MESSAGE = 'AI 供應商無法處理這次請求，請稍後再試或確認 API key。';

    /**
     * Show the tool-calling assistant page.
     */
    public function index(): Response
    {
        return Inertia::render('ToolAssistant', [
            'stationStats' => $this->stationStats(),
            'providers' => collect(AiProvider::cases())
                ->pluck('value')
                ->all(),
        ]);
    }

    /**
     * Stream the assistant's reply and the tools it uses as server-sent events, using the visitor's own API key.
     */
    public function chat(ToolChatRequest $request): StreamedResponse
    {
        $stream = (new ToolAssistant($request->validated('history')))->stream(
            $request->validated('message'),
            provider: [Ai::build([
                'driver' => $request->validated('provider'),
                'key' => $request->validated('api_key'),
            ])],
        );

        return response()->eventStream(function () use ($stream, $request): Generator {
            try {
                foreach ($stream as $event) {
                    if ($event instanceof Error) {
                        $this->reportProviderFailure($request, $event->message);

                        yield new StreamedEvent('error', ['message' => self::PROVIDER_FAILURE_MESSAGE]);

                        return;
                    }

                    $streamedEvent = match (true) {
                        $event instanceof StreamStart => new StreamedEvent('step_start', []),
                        $event instanceof TextDelta => new StreamedEvent('text_delta', ['delta' => $event->delta]),
                        $event instanceof ToolCall => new StreamedEvent('tool_call', [
                            'id' => $event->toolCall->id,
                            'name' => $event->toolCall->name,
                            'arguments' => $event->toolCall->arguments,
                        ]),
                        $event instanceof ToolResult => new StreamedEvent('tool_result', [
                            'id' => $event->toolResult->id,
                            'result' => $event->toolResult->text(),
                            'successful' => $event->successful,
                        ]),
                        default => null,
                    };

                    if ($streamedEvent !== null) {
                        yield $streamedEvent;
                    }
                }
            } catch (AiException|RequestException $exception) {
                $this->reportProviderFailure($request, $exception->getMessage(), $exception->getPrevious()?->getMessage());

                yield new StreamedEvent('error', ['message' => self::PROVIDER_FAILURE_MESSAGE]);

                return;
            }

            yield new StreamedEvent('done', ['stationStats' => $this->stationStats()]);
        });
    }

    /**
     * Log that the AI provider rejected or failed the chat request.
     */
    private function reportProviderFailure(ToolChatRequest $request, string $error, ?string $cause = null): void
    {
        Log::warning('AI provider rejected the chat request.', [
            'provider' => $request->validated('provider'),
            'error' => $error,
            'cause' => $cause,
        ]);
    }

    /**
     * Get an overview of the synced station data for display.
     *
     * @return array{station_count: int, data_updated_at: string|null}
     */
    private function stationStats(): array
    {
        return [
            'station_count' => BikeStation::count(),
            'data_updated_at' => BikeStation::latestSourceUpdate()?->toDateTimeString(),
        ];
    }
}
