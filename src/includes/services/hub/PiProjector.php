<?php
/**
 * <module_context>
 *     <name>PiProjector</name>
 *     <description>Pi Coder (1.x) MCP projection into ~/.pi/agent/mcp.json. Key
 *     "mcpServers". A stdio entry is {command, args?, env?}; a remote entry is
 *     {url, headers?} (streamable HTTP). Pi selects the transport from the field
 *     (command or url), so no type field is written. Pi rejects "sse", so an SSE
 *     server is written as a plain url entry. Official source:
 *     https://github.com/earendil-works/pi/blob/main/packages/coding-agent/docs/mcp.md</description>
 *     <dependencies>JsonMcpProjector, AgentCapabilityVersions (capability hub.mcp, min 1.0.0)</dependencies>
 *     <constraints>Managed keys only; unparseable file means write refused. The
 *     project file .pi/mcp.json is never touched. HubProjector skips this vendor
 *     for a Pi older than 1.0.0 and never removes entries it wrote earlier.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services\Hub;

class PiProjector extends JsonMcpProjector {

    public function agentId(): string { return 'pi-coder'; }
    public function relPath(): string { return '.pi/agent/mcp.json'; }
    public function label(): string   { return 'Pi Coder'; }

    protected function vendorValue(array $def): array {
        $transport = $def['transport'] ?? 'stdio';
        if ($transport === 'stdio') return $this->stdioShape($def);
        return self::withHeaders(['url' => (string)($def['url'] ?? '')], $def);
    }
}
