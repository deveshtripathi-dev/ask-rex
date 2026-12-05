<?php

namespace AskRex\Engine;

/**
 * Which AI model Ask REX uses, from the ai.* config, the same for the backoffice and the field app.
 */
class Models
{
    /**
     * The default model provider (ModelRouter uses it when no rule applies): "claude", "gemini", "ollama" (our own model,
     * see OllamaClient), "own" (our own model on an OpenAI-compatible server, see OpenAiCompatibleClient) or "demo" (free
     * keyword-based stand-in, see DemoClient). ai.provider decides when its key is set (for "ollama": ai.ollama_model;
     * for "own": ai.own_url and ai.own_model); without
     * ai.provider the first configured key wins
     * (Claude, then Gemini). With no key at all, a debug (development) environment uses "demo";
     * anywhere else the assistant is off (null).
     *
     * @param mixed $config the config service
     */
    public static function provider($config): ?string
    {
        $keys = ['claude' => self::apiKey($config, 'claude'), 'gemini' => self::apiKey($config, 'gemini')];
        $chosen = $config->get('ai.provider');
        if ($chosen === 'ollama' && (string) $config->get('ai.ollama_model') !== '') {
            return 'ollama';
        }
        if ($chosen === 'own' && (string) $config->get('ai.own_url') !== '' && (string) $config->get('ai.own_model') !== '') {
            return 'own';
        }
        if ($chosen === 'demo' || (isset($keys[$chosen]) && !empty($keys[$chosen]))) {
            return $chosen;
        }
        foreach ($keys as $provider => $key) {
            if (!empty($key)) {
                return $provider;
            }
        }
        return $config->get('environment.debug') == true ? 'demo' : null;
    }

    /**
     * API key of a provider: ai.anthropic_api_key / ai.gemini_api_key, or the older keys.anthropic / keys.gemini.
     *
     * @param mixed $config the config service
     */
    public static function apiKey($config, string $provider): string
    {
        $names = ['claude' => 'anthropic', 'gemini' => 'gemini'];
        return (string) ($config->get('ai.' . $names[$provider] . '_api_key') ?: $config->get('keys.' . $names[$provider]));
    }

    /**
     * The client for a provider.
     *
     * @param mixed $config the config service
     */
    public static function client($config, string $provider): ModelClient
    {
        if ($provider === 'gemini') {
            return new GeminiClient(
                self::apiKey($config, 'gemini'),
                // 3.6 rather than the newest 3.8: on the free tier 3.8 often takes 20s+ or times out (Oct 2026).
                (string) ($config->get('ai.gemini_model') ?: 'gemini-3.6-flash'),
                // Used when the main model is overloaded or out of daily quota.
                (array) ($config->get('ai.gemini_fallback_models') ?: ['gemini-2.5-flash'])
            );
        }
        if ($provider === 'claude') {
            return new ClaudeClient(
                self::apiKey($config, 'claude'),
                (string) ($config->get('ai.model') ?: 'claude-opus-5-5'),
                (string) ($config->get('ai.effort') ?: 'medium')
            );
        }
        if ($provider === 'ollama') {
            return new OllamaClient(
                (string) ($config->get('ai.ollama_url') ?: 'http://127.0.0.1:11434'),
                (string) $config->get('ai.ollama_model'),
                (bool) $config->get('ai.ollama_think'),
                (int) ($config->get('ai.ollama_context') ?: 32768),
                (int) ($config->get('ai.ollama_timeout') ?: 600)
            );
        }
        if ($provider === 'own') {
            return new OpenAiCompatibleClient(
                (string) $config->get('ai.own_url'),
                (string) $config->get('ai.own_model'),
                (string) $config->get('ai.own_api_key'),
                (int) ($config->get('ai.own_timeout') ?: 600)
            );
        }
        return new DemoClient();
    }
}
