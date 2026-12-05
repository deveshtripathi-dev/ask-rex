<?php

namespace AskRex\Engine;

/**
 * The fallback chain of ModelRouter: the first provider answers; when it is temporarily unavailable (overloaded, out of
 * quota, not reachable) on the first model call of a new conversation, the next provider is tried. Later calls stay
 * with the provider that answered, because a stored conversation can only be continued by the provider that wrote it
 * (Gemini, for one, stores its own message parts).
 */
class FallbackClient implements ModelClient
{
    /**
     * HTTP statuses that mean "try another provider": not reachable (0), no credit (402), model gone (404), quota or
     * overload (429, 529), server errors.
     */
    private const UNAVAILABLE = [0, 402, 404, 429, 500, 502, 503, 504, 529];

    /** @var string[] */
    private array $providers;
    /** @var callable(string): ModelClient */
    private $factory;
    /** @var callable(string): void called when another provider than the first one answered */
    private $onSwitch;
    private ?ModelClient $client = null;
    private bool $answered = false;

    /**
     * @param string[] $providers in order (ModelRouter::candidates)
     * @param callable(string): ModelClient $factory
     * @param callable(string): void $onSwitch
     */
    public function __construct(array $providers, callable $factory, callable $onSwitch)
    {
        $this->providers = array_values($providers);
        $this->factory = $factory;
        $this->onSwitch = $onSwitch;
    }

    public function createMessage(array $system, array $tools, array $messages, bool $allowTools = true): object
    {
        if ($this->answered) {
            return $this->client->createMessage($system, $tools, $messages, $allowTools);
        }
        $failures = [];
        foreach ($this->providers as $index => $provider) {
            $this->client = ($this->factory)($provider);
            try {
                $response = $this->client->createMessage($system, $tools, $messages, $allowTools);
            } catch (ModelUnavailableException | AssistantException $e) {
                $last = $index === count($this->providers) - 1;
                $unavailable = $e instanceof ModelUnavailableException || in_array((int) $e->getCode(), self::UNAVAILABLE, true);
                if ($last || !$unavailable) {
                    throw new AssistantException(implode(' ', array_merge($failures, [$e->getMessage()])), (int) $e->getCode());
                }
                $failures[] = "$provider: " . $e->getMessage();
                continue;
            }
            $this->answered = true;
            if ($index > 0) {
                ($this->onSwitch)($provider);
            }
            return $response;
        }
        throw new AssistantException('No AI model is available.', 503);
    }
}
