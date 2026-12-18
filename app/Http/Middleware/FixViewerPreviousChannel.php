<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PGVirtual\Core\Models\Channel;
use PGVirtual\Core\Models\Event;

/**
 * Nelle librerie dei giochi (dogs, horses, harness: sotto hash, non modificabili) previous.game_statics
 * prende channel_name e channel_track_name dal canale dell'evento PRECEDENTE, ma channel_id e game_id
 * da quello CORRENTE ($channel->game_id). Questo middleware ricava canale e gioco reali dell'evento
 * precedente da int_pal_id/int_event_id e corregge i due campi.
 */
class FixViewerPreviousChannel
{
    public const ROUTES = ['viewer.event.info'];
    public const CACHE_TTL = 1800;

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        $route = $request->route();
        if (!$route || !in_array($route->getName(), self::ROUTES, true)) {
            return $response;
        }

        try {
            $content = $response->getContent();
            if (!is_string($content) || $content === '') {
                return $response;
            }
            // decode a oggetti per preservare {} vs [] nella risposta originale
            $data = json_decode($content);
            $previous = is_object($data) ? ($data->previous ?? null) : null;
            if (!is_object($previous) || !isset($previous->int_pal_id, $previous->int_event_id)
                || !isset($previous->game_statics) || !is_object($previous->game_statics)) {
                return $response;
            }

            $key = 'viewer:prevchannel:' . $previous->int_pal_id . ':' . $previous->int_event_id
                . ':' . ($previous->ext_pal_id ?? '') . ':' . ($previous->ext_event_id ?? '');
            $ids = Cache::remember($key, self::CACHE_TTL, function () use ($previous) {
                return $this->channelFor($previous) ?? false;
            });
            if ($ids === false) {
                return $response;
            }

            $statics = $previous->game_statics;
            if ((int) ($statics->channel_id ?? 0) !== $ids['channel_id'] || (int) ($statics->game_id ?? 0) !== $ids['game_id']) {
                $statics->channel_id = $ids['channel_id'];
                $statics->game_id = $ids['game_id'];
                $response->setContent(json_encode($data, JSON_PRETTY_PRINT));
            }
        } catch (\Throwable $e) {
            Log::error('FixViewerPreviousChannel: ' . $e->getMessage());
        }

        return $response;
    }

    /** ['channel_id' => .., 'game_id' => ..] dell'evento precedente, null se non trovato. */
    private function channelFor(object $previous): ?array
    {
        $query = Event::where('int_pal_id', $previous->int_pal_id)->where('int_event_id', $previous->int_event_id);
        if (!empty($previous->ext_pal_id) && !empty($previous->ext_event_id)) {
            $query->where('ext_pal_id', $previous->ext_pal_id)->where('ext_event_id', $previous->ext_event_id);
        }
        $event = $query->orderByDesc('time')->first(['channel_id']);
        $channel = $event ? Channel::find($event->channel_id) : null;
        if (!$channel) {
            return null;
        }
        return ['channel_id' => (int) $channel->id, 'game_id' => (int) $channel->game_id];
    }
}
