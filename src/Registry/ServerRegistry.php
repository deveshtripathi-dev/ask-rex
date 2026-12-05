<?php

namespace AskRex\Registry;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * The REX servers the brain serves (table servers, docs/contracts/server-registry.md). The server secret is stored
 * encrypted with the brain's master key (sodium secretbox), because the brain needs the secret itself to sign door calls
 * and to check calls from REX.
 */
class ServerRegistry
{
    /** Values of allowed_providers ("own" also covers a local Ollama model). */
    public const PROVIDERS = ['claude', 'gemini', 'own'];

    private string $masterKey;

    public function __construct(string $masterKeyHex)
    {
        $key = (string) @hex2bin($masterKeyHex);
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('master_key must be 64 hex characters (32 bytes).');
        }
        $this->masterKey = $key;
    }

    /**
     * An active server with its decrypted secret, or null.
     *
     * @return array<string, mixed>|null
     */
    public function active(string $serverId): ?array
    {
        $row = DB::table('servers')->where('id', $serverId)->where('status', 'active')->first();
        if ($row === null) {
            return null;
        }
        $server = (array) $row;
        $server['secret'] = $this->decrypt((string) $server['secret_encrypted']);
        unset($server['secret_encrypted']);
        $server['allowed_providers'] = json_decode((string) $server['allowed_providers'], true) ?: [];
        return $server;
    }

    /**
     * Adds or updates a server.
     *
     * @param array<string, mixed> $server id, name, environment, backoffice_door_url, app_door_url, allowed_providers, status
     */
    public function save(array $server, string $secret): void
    {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('The server secret must be at least 32 characters.');
        }
        $now = date('Y-m-d H:i:s');
        $row = [
            'name' => (string) $server['name'],
            'environment' => (string) ($server['environment'] ?? 'production'),
            'backoffice_door_url' => (string) $server['backoffice_door_url'],
            'app_door_url' => $server['app_door_url'] ?? null,
            'secret_encrypted' => $this->encrypt($secret),
            'status' => (string) ($server['status'] ?? 'paused'),
            'updated_at' => $now,
        ];
        if (isset($server['allowed_providers'])) {
            $row['allowed_providers'] = self::encodeProviders((array) $server['allowed_providers']);
        }
        if (DB::table('servers')->where('id', $server['id'])->exists()) {
            // Without allowed_providers the client's model policy stays as it is.
            DB::table('servers')->where('id', $server['id'])->update($row);
        } else {
            $row += ['allowed_providers' => self::encodeProviders(['gemini', 'claude'])];
            DB::table('servers')->insert($row + ['id' => (string) $server['id'], 'created_at' => $now]);
        }
    }

    /**
     * Sets which model providers may answer for a server's client (ModelRouter): claude, gemini, own (our own models,
     * no data leaves our infrastructure). Returns false for an unknown server.
     *
     * @param string[] $providers
     */
    public function setProviders(string $serverId, array $providers): bool
    {
        $unknown = array_diff($providers, self::PROVIDERS);
        if (!empty($unknown) || empty($providers)) {
            throw new \InvalidArgumentException('Allowed providers: ' . implode(', ', self::PROVIDERS) . ' (at least one).');
        }
        return DB::table('servers')->where('id', $serverId)
            ->update(['allowed_providers' => self::encodeProviders($providers), 'updated_at' => date('Y-m-d H:i:s')]) > 0;
    }

    /**
     * @param string[] $providers
     */
    private static function encodeProviders(array $providers): string
    {
        return (string) json_encode(array_values(array_unique(array_map('strval', $providers))));
    }

    private function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->masterKey));
    }

    private function decrypt(string $stored): string
    {
        $raw = (string) base64_decode($stored, true);
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $this->masterKey);
        if ($plain === false) {
            throw new \RuntimeException('A server secret could not be decrypted (wrong master_key?).');
        }
        return $plain;
    }
}
