<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * MCP server over Streamable HTTP (stateless, JSON responses).
 * Endpoint: POST /mcp with Authorization: Bearer <agent token>.
 */
final class Mcp
{
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public static function handle(): never
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (Http::bearer() === null) {
            // Unauthenticated: point the client to OAuth discovery (any method).
            header('WWW-Authenticate: Bearer realm="taskman", resource_metadata="' . Http::$baseUrl . '/.well-known/oauth-protected-resource"');
            Http::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'authentication required']], 401);
        }
        if ($method === 'GET') {
            // No server-initiated stream.
            header('Allow: POST');
            Http::json(['error' => 'use POST'], 405);
        }
        if ($method === 'DELETE') {
            http_response_code(204);
            exit;
        }
        $raw = file_get_contents('php://input') ?: '';
        $msg = json_decode($raw, true);
        if (!is_array($msg)) {
            Http::json(self::error(null, -32700, 'Parse error'), 400);
        }
        try {
            $actor = Auth::actor();
        } catch (HttpError $e) {
            header('WWW-Authenticate: Bearer realm="taskman", resource_metadata="' . Http::$baseUrl . '/.well-known/oauth-protected-resource"');
            Http::json(self::error($msg['id'] ?? null, -32001, $e->getMessage()), 401);
        }

        if (array_is_list($msg)) { // JSON-RPC batch (2025-03-26)
            $out = [];
            foreach ($msg as $m) {
                $r = is_array($m) ? self::dispatch($actor, $m) : self::error(null, -32600, 'Invalid Request');
                if ($r !== null) {
                    $out[] = $r;
                }
            }
            if (!$out) {
                http_response_code(202);
                exit;
            }
            Http::json($out);
        }
        $r = self::dispatch($actor, $msg);
        if ($r === null) {
            http_response_code(202);
            exit;
        }
        Http::json($r);
    }

    private static function dispatch(Actor $a, array $m): ?array
    {
        $id = $m['id'] ?? null;
        $method = (string)($m['method'] ?? '');
        $params = is_array($m['params'] ?? null) ? $m['params'] : [];
        if (!array_key_exists('id', $m)) {
            return null; // notification (e.g. notifications/initialized)
        }
        try {
            $result = match ($method) {
                'initialize' => self::initialize($params + ['_actor' => $a]),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => self::toolList($a)],
                'tools/call' => self::callTool($a, $params),
                'prompts/list' => ['prompts' => self::promptList()],
                'prompts/get' => self::getPrompt($params),
                'resources/list' => ['resources' => []],
                'resources/templates/list' => ['resourceTemplates' => []],
                default => throw new \DomainException("Method not found: $method"),
            };
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (\DomainException $e) {
            return self::error($id, -32601, $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return self::error($id, -32602, $e->getMessage());
        } catch (\Throwable $e) {
            error_log('TaskMAN MCP: ' . $e);
            return self::error($id, -32603, 'Internal error');
        }
    }

    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private static function initialize(array $p): array
    {
        $want = (string)($p['protocolVersion'] ?? '');
        $ci = is_array($p['clientInfo'] ?? null) ? $p['clientInfo'] : [];
        if (($p['_actor'] ?? null) instanceof Actor && $p['_actor']->isAgent() && !empty($ci['name'])) {
            // Remember which client connects (e.g. "claude-ai 0.1.0"): shown in the list of connected models.
            Ai::recordClient($p['_actor'], trim((string)$ci['name'] . ' ' . (string)($ci['version'] ?? '')));
        }
        return [
            'protocolVersion' => in_array($want, self::VERSIONS, true) ? $want : self::VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false], 'prompts' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'taskman', 'title' => 'TaskMAN', 'version' => '1.0.0'],
            'instructions' => (($w = ClientVersion::warning($p['_actor'] ?? null)) ? "⚠ $w\n\n" : '') . Guide::text(),
        ];
    }

    private static function toolList(Actor $a): array
    {
        $out = [];
        foreach (Tools::all() as $name => $t) {
            if (!$t['read'] && !$a->can('write')) {
                continue;
            }
            $out[] = [
                'name' => $name,
                'description' => $t['description'],
                'inputSchema' => $t['input'],
                'annotations' => ['readOnlyHint' => $t['read'], 'destructiveHint' => str_starts_with($name, 'delete_') || $name === 'forget' || $name === 'apply_server_update' || $name === 'rollback_server_update'],
            ] + (!empty($t['meta']) ? ['_meta' => $t['meta']] : []);
        }
        return $out;
    }

    private static function callTool(Actor $a, array $p): array
    {
        $name = (string)($p['name'] ?? '');
        if (!isset(Tools::all()[$name])) {
            throw new \InvalidArgumentException("Unknown tool: $name");
        }
        $args = is_array($p['arguments'] ?? null) ? $p['arguments'] : [];
        try {
            $data = Tools::call($a, $name, $args);
            $w = ClientVersion::warning($a);
            if ($w !== null && !array_is_list($data)) {
                $data['_warning'] = $w;
            }
            // 2.2: images / file pieces travel as MCP content blocks; JSON is compact (no pretty print) and large answers are
            // not sent twice (structuredContent only for small answers) — less to transfer, less for the model to read.
            $blocks = [];
            if (!array_is_list($data) && isset($data['_mcp_blocks'])) {
                $blocks = (array)$data['_mcp_blocks'];
                unset($data['_mcp_blocks']);
            }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $content = [['type' => 'text', 'text' => $json], ...$blocks];
            if ($w !== null) {
                $content[] = ['type' => 'text', 'text' => '⚠ ' . $w];
            }
            $out = ['content' => $content, 'isError' => false];
            if (strlen((string)$json) <= 65536) {
                $out['structuredContent'] = (object)$data;
            }
            return $out;
        } catch (HttpError $e) {
            // Tool-level errors go back to the model so it can correct itself.
            $w = ClientVersion::warning($a);
            return ['content' => [['type' => 'text', 'text' => 'Error: ' . $e->getMessage() . ($w ? "\n⚠ $w" : '')]], 'isError' => true];
        }
    }

    private static function promptList(): array
    {
        $out = [];
        foreach (Guide::prompts() as $name => $p) {
            $out[] = ['name' => $name, 'title' => $p['title'], 'description' => $p['description'], 'arguments' => []];
        }
        return $out;
    }

    private static function getPrompt(array $p): array
    {
        $name = (string)($p['name'] ?? '');
        $pr = Guide::prompts()[$name] ?? null;
        if ($pr === null) {
            throw new \InvalidArgumentException("Unknown prompt: $name");
        }
        return [
            'description' => $pr['description'],
            'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $pr['text']]]],
        ];
    }
}
