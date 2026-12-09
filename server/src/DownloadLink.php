<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Download links: the server is the relay for project files. An AI connected with OAuth (claude.ai, ChatGPT, Gemini
 * connectors, the relay) never sees its access token, and the project may keep its files somewhere the AI has no access
 * to (Google Drive, Dropbox, FTP/SFTP, WebDAV, S3, the user's computer). The link below needs no Authorization header:
 * when it is opened, this server fetches the bytes from wherever they are kept, with its own credentials, and streams
 * them back. Neither the link nor any answer says where the file is kept.
 *
 *   GET {base}/api/dl/{file_id}/{version}/{expires}/{agent}/{sig}/{name}
 *
 * The link is an unpredictable, session-bound capability, valid for the minutes asked (default 2 h, max 24 h), can be fetched
 * again while valid (retries), and stops working when its session, current project/module permission, AI connection or file is revoked.
 */
final class DownloadLink
{
    public const DEFAULT_MIN = 120;
    private const MAX_MIN = 24 * 60;

    /** A signed link to one version of a file (the caller already checked read access). */
    public static function forVersion(Actor $a, array $f, array $v, int $minutes = self::DEFAULT_MIN): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $a->requireProject($f['project_id']);
        $bearer = Http::bearer();
        if (!$bearer) {
            throw new HttpError(400, 'a session is required to create a download link');
        }
        $min = max(5, min(self::MAX_MIN, $minutes));
        $exp = intdiv(Auth::now(), 1000) + $min * 60;
        $ver = (int)$v['version_no'];
        $agent = (int)($a->agentId ?? 0);
        $name = basename((string)$f['path']);
        $signature = bin2hex(random_bytes(20));
        $snapshot = ['user' => $a->userId,'agent' => $a->agentId,'member' => $a->memberId,'name' => $a->name,'scopes' => $a->scopes,'projects' => $a->projectIds];
        Db::pdo()->prepare('DELETE FROM download_tickets WHERE expires_at<?')->execute([intdiv(Auth::now(), 1000)]);
        Db::pdo()->prepare('INSERT INTO download_tickets VALUES (?,?,?,?,?,?)')->execute([hash('sha256', $signature),hash('sha256', $bearer),json_encode($snapshot),$f['id'],$ver,$exp]);
        $url = rtrim(Http::$baseUrl, '/') . '/api/dl/' . $f['id'] . '/' . $ver . '/' . $exp . '/' . $agent . '/'
            . $signature . '/' . rawurlencode($name);
        return ['download_url' => $url, 'expires_in_minutes' => $min, 'file_name' => $name, 'size' => (int)$v['size'],
            'mime' => (string)$v['mime'], 'sha256' => (string)($v['sha256'] ?? '')];
    }

    /** Tool get_download_link. */
    public static function create(Actor $a, array $in): array
    {
        $a->require('read');
        $f = FileStore::resolve($a, $in);
        $v = FileStore::versionRow($f, isset($in['version']) ? (int)$in['version'] : null);
        $out = self::forVersion($a, $f, $v, (int)($in['expires_minutes'] ?? self::DEFAULT_MIN));
        return ['file_id' => $f['id'], 'path' => $f['path'], 'version' => (int)$v['version_no']] + $out + [
            'how' => 'No Authorization header needed: the link is the permission. From your code sandbox: '
                . 'curl -sSL -o "' . $out['file_name'] . '" "' . $out['download_url'] . '"  or  '
                . 'requests.get(download_url).content. No internet in your sandbox: read_file with encoding "base64" '
                . '(pieces, offset / next_offset), or give download_url to the user.',
        ];
    }

    /** GET /api/dl/… */
    public static function handle(string $fileId, int $ver, int $exp, int $agent, string $sig): never
    {
        if ($exp < intdiv(Auth::now(), 1000)) {
            throw new HttpError(410, 'this download link expired: ask for a new one (get_download_link or read_file)');
        }
        $q = Db::pdo()->prepare('SELECT * FROM download_tickets WHERE sig_hash=?');
        $q->execute([hash('sha256', $sig)]);
        $ticket = $q->fetch();
        if (!$ticket || $ticket['file_id'] !== $fileId || (int)$ticket['version_no'] !== $ver || (int)$ticket['expires_at'] !== $exp) {
            throw new HttpError(404, 'unknown download link; request a new link after upgrading');
        }
        $snap = json_decode($ticket['actor_json'], true);
        if ((int)($snap['agent'] ?? 0) !== $agent) {
            throw new HttpError(404, 'unknown download link');
        }
        $origin = Auth::actor(false, $ticket['token_hash']);
        $scopes = array_values(array_intersect($origin->scopes, $snap['scopes']));
        $projects = $origin->projectIds === null ? $snap['projects'] : ($snap['projects'] === null ? $origin->projectIds : array_values(array_intersect($origin->projectIds, $snap['projects'])));
        $a = Auth::build($origin->userId, $snap['agent'], $snap['name'], $scopes, $projects, $origin->memberId);
        $a->require('read');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, ['file_id' => $fileId]);
        $v = FileStore::versionRow($f, $ver);
        Http::sendFile(Blobs::path((int)$f['user_id'], $v), basename((string)$f['path']), (string)$v['mime']);
    }
}
