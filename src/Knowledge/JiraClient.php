<?php

namespace AskRex\Knowledge;

/**
 * Minimal read-only Jira Cloud REST client for the knowledge sync (from REX's Assistant\JiraClient). Authenticates
 * with an Atlassian API token (Basic auth with the account email).
 */
class JiraClient
{
    private string $baseUrl;
    private string $email;
    private string $apiToken;

    public function __construct(string $baseUrl, string $email, string $apiToken)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->email = $email;
        $this->apiToken = $apiToken;
    }

    /**
     * One page of a JQL search (enhanced search API), with rendered (HTML) fields.
     *
     * @param string[] $fields
     * @return array{issues: array<int, object>, next: ?string}
     */
    public function search(string $jql, array $fields, ?string $nextPageToken = null, int $maxResults = 50): array
    {
        $body = ['jql' => $jql, 'fields' => $fields, 'maxResults' => $maxResults, 'expand' => 'renderedFields'];
        if ($nextPageToken !== null) {
            $body['nextPageToken'] = $nextPageToken;
        }
        $page = $this->post('/rest/api/3/search/jql', $body);
        return ['issues' => (array) ($page->issues ?? []), 'next' => isset($page->nextPageToken) ? (string) $page->nextPageToken : null];
    }

    public static function htmlToText(string $html): string
    {
        // Table rows first, one line each ("| a | b |"): cells contain <p> tags that would otherwise become line breaks.
        $html = (string) preg_replace_callback('/<tr[^>]*>(.*?)<\/tr>/is', function ($row) {
            preg_match_all('/<t[hd][^>]*>(.*?)<\/t[hd]>/is', $row[1], $cells);
            $cells = array_map(function ($cell) {
                return trim(strip_tags((string) preg_replace('/<(br|\/p|\/li)[^>]*>/i', ' ', $cell)));
            }, $cells[1]);
            return "\n| " . implode(' | ', $cells) . " |\n";
        }, $html);
        $html = (string) preg_replace('/<li[^>]*>/i', "\n- ", $html);
        $html = (string) preg_replace('/<(br|\/p|\/div|\/h[1-6]|\/li)[^>]*>/i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace("/\n{3,}/", "\n\n", (string) preg_replace('/[ \t]+/', ' ', $text)));
    }

    /**
     * @param array<string, mixed> $json
     */
    private function post(string $path, array $json): object
    {
        $curl = curl_init($this->baseUrl . $path);
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_USERPWD => $this->email . ':' . $this->apiToken,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
        $body = curl_exec($curl);
        $status = $body === false ? 0 : (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($status === 401 || $status === 403) {
            throw new \RuntimeException('Jira refused access: check knowledge.jira.email and api_token.');
        }
        if ($status !== 200) {
            $decoded = is_string($body) ? json_decode($body) : null;
            $detail = $status === 0 ? $error : implode(' ', array_merge(
                (array) ($decoded->errorMessages ?? []),
                array_values((array) ($decoded->errors ?? []))
            ));
            throw new \RuntimeException("Jira request failed (HTTP $status)" . ($detail !== '' ? ": $detail" : '.'));
        }
        $decoded = json_decode((string) $body);
        if (!is_object($decoded)) {
            throw new \RuntimeException('Jira answered with no JSON.');
        }
        return $decoded;
    }
}
