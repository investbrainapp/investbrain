<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Whether this instance has AI features turned on: the chat window, AI watches and AI-written alert
 * messages. Set by AI_CHAT_ENABLED, which also needs a provider configured to work.
 */
class Ai
{
    public static function enabled(): bool
    {
        return (bool) config('services.ai_chat_enabled');
    }
}
