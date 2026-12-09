<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * get_api_token: an AI connected with OAuth (claude.ai, ChatGPT, Gemini connectors, the relay) talks to TaskMAN through
 * tool calls only — the connector keeps the access token to itself. To move files (download any project file, upload
 * large ones, call the API from a script) its code sandbox needs a token of its own. This hands out a permanent token
 * (unless a lifetime is asked) with exactly the rights of the AI that asks (same agent, scopes, projects, member) — never
 * more. It shows in the AI's token list and is revoked like any other token; only the newest KEEP per AI stay valid.
 */
final class SandboxToken
{
    private const KEEP = 5;

    public static function create(Actor $a, array $in): array
    {
        $a->require('read');
        if ($a->agentId === null) {
            throw new HttpError(400, 'only an AI asks for this; people make tokens on the AI page');
        }
        $min = max(0, (int)($in['expires_minutes'] ?? 0)); // 0 = permanent
        $now = Auth::now();
        $exp = $min > 0 ? $now + $min * 60000 : null;
        $pdo = Db::pdo();
        $pdo->prepare("DELETE FROM api_tokens WHERE label = 'sandbox' AND expires_at IS NOT NULL AND expires_at < ?")
            ->execute([$now - 86400000]);
        $id = 0;
        $token = Auth::issueToken($a->userId, $a->agentId, 'sandbox', $a->scopes, $a->projectIds, $exp, $id);
        if ($a->memberId !== null) {
            $pdo->prepare('UPDATE api_tokens SET member_id = ? WHERE id = ?')->execute([$a->memberId, $id]);
        }
        // keep the newest KEEP sandbox tokens of this AI (and member); older ones are revoked
        $q = $pdo->prepare("SELECT id FROM api_tokens WHERE user_id = ? AND agent_id = ? AND label = 'sandbox' AND revoked = 0
                             AND " . ($a->memberId === null ? 'member_id IS NULL' : 'member_id = ?') . ' ORDER BY id DESC');
        $q->execute($a->memberId === null ? [$a->userId, $a->agentId] : [$a->userId, $a->agentId, $a->memberId]);
        $old = array_slice(array_map('intval', $q->fetchAll(\PDO::FETCH_COLUMN)), self::KEEP);
        if ($old) {
            $pdo->exec('UPDATE api_tokens SET revoked = 1 WHERE id IN (' . implode(',', $old) . ')');
        }
        $base = rtrim(Http::$baseUrl, '/');
        return [
            'token' => $token,
            'base_url' => $base,
            'header' => 'Authorization: Bearer ' . $token,
            'expires_at' => $exp,
            'permanent' => $exp === null,
            'rights' => $a->scopes,
            'how' => 'Keep it in your code sandbox / your saved settings (never paste it into documents, tasks or chat). Same rights as '
                . 'you; it stays valid until the user revokes it (the newest 5 per AI stay valid). '
                . 'Download a file: GET {base_url}/api/files/{file_id}/download[?version=N] — the server fetches it from '
                . 'wherever the project keeps it. Upload: POST {base_url}/api/files/upload (multipart file, project_id, path) or '
                . '/api/upload/chunk + /api/upload/finish. Any tool: POST {base_url}/api/tools/{tool_name} with the JSON arguments.',
            'curl_download' => 'curl -sSL -H "Authorization: Bearer ' . $token . '" -o FILE "' . $base . '/api/files/FILE_ID/download"',
            'python' => "import requests\nH={'Authorization': 'Bearer $token'}\nB='$base'\n"
                . "open('FILE','wb').write(requests.get(B+'/api/files/FILE_ID/download', headers=H, timeout=600).content)",
        ];
    }
}
