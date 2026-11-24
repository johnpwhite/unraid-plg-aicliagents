<?php
/**
 * <module_context>
 *     <name>MuseCodeProjector</name>
 *     <description>Muse Code (Meta) MCP projection into ~/.config/muse/settings.json
 *     (global). Uses the "mcp_servers" JSON key with a per-server "transport" of
 *     "stdio" ({command,args,env}) or "streamable_http" ({url,headers}). The file
 *     must also hold "schema_version": 1 or Muse refuses every command at
 *     startup, so the write seeds that key when it is absent and never changes
 *     an existing value. Verified against
 *     https://dev.meta.ai/docs/muse-code/extending (MCP section) and
 *     https://dev.meta.ai/docs/muse-code/configuration (settings file).</description>
 *     <dependencies>JsonMcpProjector</dependencies>
 *     <constraints>Managed mcp_servers keys only; unparseable file → write refused.
 *     schema_version is seeded, never forced.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services\Hub;

class MuseCodeProjector extends JsonMcpProjector {

    public function agentId(): string { return 'muse-code'; }
    public function relPath(): string { return '.config/muse/settings.json'; }
    public function label(): string   { return 'Muse Code'; }

    /** Muse names the block "mcp_servers" (not the de-facto "mcpServers"). */
    protected function topKey(): string { return 'mcp_servers'; }

    protected function vendorValue(array $def): array {
        $transport = $def['transport'] ?? 'stdio';
        if ($transport === 'stdio') {
            return ['transport' => 'stdio'] + $this->stdioShape($def);
        }
        // The hub's http and sse remotes both ride Muse's streamable_http
        // transport (the only documented remote shape); headers ride along.
        return self::withHeaders(['transport' => 'streamable_http', 'url' => (string)($def['url'] ?? '')], $def);
    }

    /**
     * settings.json without "schema_version": 1 fails every Muse command at
     * startup ("malformed settings file"). A first projection usually
     * creates the file, so seed the key then; an existing file keeps its
     * own value (a future schema 2 must not be forced back to 1).
     */
    public function write(string $file, array $set, array $remove): bool {
        if (!parent::write($file, $set, $remove)) return false;
        return $this->ensureSchemaVersion($file);
    }

    /** Set "schema_version": 1 when the file has no such key; never change one. */
    private function ensureSchemaVersion(string $file): bool {
        $raw = (string)@file_get_contents($file);
        $data = json_decode($raw);
        if (!($data instanceof \stdClass)) return true; // parent already refused it
        if (property_exists($data, 'schema_version')) return true;
        $data->schema_version = 1;
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) return false;
        return $this->atomicWrite($file, $json . "\n");
    }
}
