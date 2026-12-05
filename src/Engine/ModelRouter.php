<?php

namespace AskRex\Engine;

/**
 * Chooses the AI model provider of a question: the providers the rules list for its task type (ai.router.rules), in
 * order, keeping only those that are configured here and that the client allows (servers.allowed_providers). The
 * first is used; the others are the fallback chain (FallbackClient). Without rules, the one provider of Models::provider
 * is used, as before the router.
 *
 * Rules, e.g. in config.php: 'router' => ['rules' => ['app' => ['own', 'gemini'], 'developer' => ['claude', 'gemini'],
 * 'default' => ['gemini', 'own']]]. Task types: see TASKS.
 */
class ModelRouter
{
    /** Task types a rule can name; anything else uses the rule "default". */
    public const TASKS = ['assistant', 'setup', 'qc', 'tester', 'api', 'developer', 'diagnose', 'app', 'knowledge'];

    /** Providers on our own infrastructure: allowed by "own" in a server's allowed_providers (no data leaves). */
    public const OWN = ['own', 'ollama', 'demo'];

    /** @var mixed the config service */
    private $config;

    /**
     * @param mixed $config the config service
     */
    public function __construct($config)
    {
        $this->config = $config;
    }

    /** The task type of a question: the field app, or the chat mode of the backoffice. */
    public static function task(string $source, string $mode): string
    {
        if ($source === 'app') {
            return 'app';
        }
        return in_array($mode, self::TASKS, true) ? $mode : 'assistant';
    }

    /**
     * The providers for a task, in order, that are configured and allowed.
     *
     * @param string[]|null $allowed the server's allowed_providers; null = no restriction
     * @return string[]
     */
    public function candidates(string $task, ?array $allowed): array
    {
        $rules = (array) $this->config->get('ai.router.rules');
        $wanted = $rules[$task] ?? $rules['default'] ?? array_filter([Models::provider($this->config)]);
        $result = [];
        foreach ((array) $wanted as $provider) {
            $provider = (string) $provider;
            if (!in_array($provider, $result, true) && $this->configured($provider) && self::allows($allowed, $provider)) {
                $result[] = $provider;
            }
        }
        return $result;
    }

    /**
     * @param string[]|null $allowed
     */
    public static function allows(?array $allowed, string $provider): bool
    {
        if ($allowed === null) {
            return true;
        }
        return in_array($provider, $allowed, true) || (in_array('own', $allowed, true) && in_array($provider, self::OWN, true));
    }

    private function configured(string $provider): bool
    {
        switch ($provider) {
            case 'claude':
            case 'gemini':
                return Models::apiKey($this->config, $provider) !== '';
            case 'ollama':
                return (string) $this->config->get('ai.ollama_model') !== '';
            case 'own':
                return (string) $this->config->get('ai.own_url') !== '' && (string) $this->config->get('ai.own_model') !== '';
            case 'demo':
                return $this->config->get('environment.debug') == true;
        }
        return false;
    }
}
