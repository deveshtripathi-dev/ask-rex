<?php

namespace AskRex\Browser;

/**
 * Talks to the central browser runner (tools/browser-runner of this repository: a headless Chromium, started next to
 * the brain with RUNNER_SECRET and RUNNER_ALLOWED_ORIGINS = the test servers' backoffice addresses). The same calls as REX's
 * Qa\BrowserClient, which talked to a runner on each REX server.
 */
class BrowserRunner
{
    private string $url;
    private string $secret;

    public function __construct(string $url, string $secret)
    {
        $this->url = rtrim($url, '/');
        $this->secret = $secret;
    }

    /**
     * Opens a browser at $startUrl with the given cookies (the browser-test user's login).
     *
     * @param array<int, array{name: string, value: string}> $cookies
     * @return array<string, mixed> the session id and the first page snapshot
     */
    public function start(string $startUrl, array $cookies, string $viewport = 'desktop'): array
    {
        return $this->json('POST', '/sessions', ['start_url' => $startUrl, 'cookies' => $cookies, 'viewport' => $viewport]);
    }

    /** @return array<string, mixed> the page: url, title, text, elements (ref, role, name, value...), dialogs, errors */
    public function snapshot(string $session): array
    {
        return $this->json('GET', '/sessions/' . rawurlencode($session) . '/snapshot');
    }

    /**
     * One action (click, type, select, press, navigate, scroll, wait); returns the page after it.
     *
     * @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    public function act(string $session, array $action): array
    {
        return $this->json('POST', '/sessions/' . rawurlencode($session) . '/act', $action);
    }

    /** PNG of the visible part of the page (evidence for a test result). */
    public function screenshot(string $session): string
    {
        return $this->request('GET', '/sessions/' . rawurlencode($session) . '/screenshot', null)[1];
    }

    /**
     * The live view: the latest screen-cast frame (JPEG) when it is newer than frame $after, else null.
     *
     * @return array{no: int, jpeg: string}|null
     */
    public function frame(string $session, int $after): ?array
    {
        $no = 0;
        $ch = curl_init($this->url . '/sessions/' . rawurlencode($session) . '/frame?after=' . $after);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['X-Runner-Secret: ' . $this->secret],
            CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 5,
            CURLOPT_HEADERFUNCTION => function ($ch, string $header) use (&$no) {
                if (stripos($header, 'X-Frame-No:') === 0) {
                    $no = (int) trim(substr($header, 11));
                }
                return strlen($header);
            },
        ]);
        $jpeg = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $status === 200 && is_string($jpeg) && $jpeg !== '' ? ['no' => $no, 'jpeg' => $jpeg] : null;
    }

    public function close(string $session): void
    {
        try {
            $this->request('DELETE', '/sessions/' . rawurlencode($session), null);
        } catch (\RuntimeException $e) {
            // already ended
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, ?array $body = null): array
    {
        [$status, $raw] = $this->request($method, $path, $body);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException("The browser runner gave an unreadable answer (HTTP $status).");
        }
        if ($status >= 400) {
            // 4xx: the page could not do it (no such element, not clickable, outside the allowed sites): the AI may try otherwise.
            throw new \InvalidArgumentException((string) ($data['error'] ?? "HTTP $status"));
        }
        return $data;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{0: int, 1: string}
     */
    private function request(string $method, string $path, ?array $body): array
    {
        $ch = curl_init($this->url . $path);
        $headers = ['X-Runner-Secret: ' . $this->secret];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 90,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false || $status === 0) {
            throw new \RuntimeException('The browser runner is not reachable (' . ($error ?: 'no answer') . '). Is it started?');
        }
        if ($status === 401) {
            throw new \RuntimeException('The browser runner refused the secret (browser.runner_secret).');
        }
        return [$status, (string) $raw];
    }
}
