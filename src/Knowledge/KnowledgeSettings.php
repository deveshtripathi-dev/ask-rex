<?php

namespace AskRex\Knowledge;

use AskRex\Support\Config;

/**
 * The knowledge settings of the brain (config knowledge.*), with the same defaults as ai.knowledge in REX.
 */
class KnowledgeSettings
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /** On when switched on and tickets were imported or synced; otherwise the door's knowledge tools are used. */
    public function enabled(): bool
    {
        return $this->config->get('knowledge.enabled') == true;
    }

    /** @return string[] resolutions of tickets that were built (tickets without a resolution count as built) */
    public function resolutions(): array
    {
        $list = array_values(array_filter(array_map('strval', (array) $this->config->get('knowledge.resolutions'))));
        return empty($list) ? ['Done'] : $list;
    }

    /** Normal searches leave out tickets not changed for this many years. */
    public function maxAgeYears(): int
    {
        return max(1, (int) ($this->config->get('knowledge.max_age_years') ?: 4));
    }

    /** Chunks less similar than this to the question are not search results on meaning. */
    public function minSimilarity(): float
    {
        $value = $this->config->get('knowledge.min_similarity');
        return $value === null ? 0.45 : (float) $value;
    }

    /**
     * Weight of the keyword list against the meaning list (1) when merging. Below 1 because a question in the user's
     * own words matches many tickets on common words; exact terms (a ticket key, a setting name) still rank high.
     */
    public function keywordWeight(): float
    {
        $value = $this->config->get('knowledge.keyword_weight');
        return $value === null ? 0.3 : (float) $value;
    }

    /** @return string[] Jira projects the sync copies */
    public function projects(): array
    {
        return $this->names($this->config->get('knowledge.projects'), ['RD', 'FR', 'RBR', 'R3', 'TS', 'SR']);
    }

    /** @return string[] Jira statuses that count as finished */
    public function statuses(): array
    {
        return $this->names($this->config->get('knowledge.statuses'), ['Closed', 'Done', 'Tested']);
    }

    /**
     * The Jira client of the sync, or null when the account is not set. The email and API token may also come from
     * the environment (ASKREX_JIRA_EMAIL, ASKREX_JIRA_API_TOKEN), so they need not be in config.php.
     */
    public function jira(): ?JiraClient
    {
        $base = (string) $this->config->get('knowledge.jira_base_url');
        $email = (string) ($this->config->get('knowledge.jira.email') ?: getenv('ASKREX_JIRA_EMAIL'));
        $token = (string) ($this->config->get('knowledge.jira.api_token') ?: getenv('ASKREX_JIRA_API_TOKEN'));
        return $base === '' || $email === '' || $token === '' ? null : new JiraClient($base, $email, $token);
    }

    /**
     * Local git checkouts for tagging tickets by the files they changed and for module summaries (code at the main
     * branch knowledge.code_branch, default development_features), or null when none is set (tickets are then tagged by
     * their text and links only, summaries are not checked against code).
     */
    public function codeFiles(): ?CodeFiles
    {
        $repos = array_map('strval', (array) ($this->config->get('knowledge.code_repos') ?: []));
        $code = new CodeFiles($repos, (string) ($this->config->get('knowledge.code_branch') ?: 'development_features'));
        return empty($code->names()) ? null : $code;
    }

    /** Whether a summary that passed the code check is approved without a person (default on, as in REX). */
    public function autoApprove(): bool
    {
        return $this->config->get('knowledge.summaries.auto_approve') !== false;
    }

    /** How many module summaries the nightly run (summaries build --due) writes at most (default 3, as in REX). */
    public function summariesPerNight(): int
    {
        $value = $this->config->get('knowledge.summaries.per_night');
        return max(0, $value === null ? 3 : (int) $value);
    }

    /**
     * Names that are safe inside JQL quotes.
     *
     * @param mixed $value
     * @param string[] $default
     * @return string[]
     */
    private function names($value, array $default): array
    {
        $items = array_values(array_filter(array_map('trim', array_map('strval', (array) $value)), function ($item) {
            return preg_match('/^[A-Za-z0-9 _\'-]+$/', $item) === 1;
        }));
        return empty($items) ? $default : $items;
    }

    public function browseUrl(string $key): string
    {
        $base = rtrim((string) $this->config->get('knowledge.jira_base_url'), '/');
        return $base === '' ? '' : $base . '/browse/' . rawurlencode($key);
    }

    /** The embedding model, or null when none is set (search on keywords only). */
    public function embeddings(): ?EmbeddingClient
    {
        $model = (string) $this->config->get('knowledge.embeddings.model');
        if ($model === '' || ($this->config->get('knowledge.embeddings.provider') ?: 'ollama') !== 'ollama') {
            return null;
        }
        return new OllamaEmbeddings(
            (string) ($this->config->get('knowledge.embeddings.url') ?: 'http://127.0.0.1:11434'),
            $model,
            (int) ($this->config->get('knowledge.embeddings.dimensions') ?: 256),
            (int) ($this->config->get('knowledge.embeddings.timeout') ?: 600)
        );
    }
}
