<?php
declare(strict_types=1);

namespace TaskMan;

/** Storage report: how many files/attachments a project holds and how much space they take. */
final class Reports
{
    public static function storage(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id', false);
        if ($pid !== null) {
            Projects::get($a, $pid);
            $projects = [$pid];
        } else {
            $projects = array_values(array_filter(
                array_column(Projects::list($a, true), 'id'),
                fn($id) => $a->canProject($id)
            ));
        }
        $pdo = Db::pdo();
        $files = $pdo->prepare(
            'SELECT f.deleted,
                    COUNT(DISTINCT f.id) AS files,
                    COALESCE(SUM(CASE WHEN v.version_no = f.version_no THEN v.size ELSE 0 END), 0) AS latest_bytes,
                    COALESCE(SUM(CASE WHEN v.version_no <> f.version_no THEN 1 ELSE 0 END), 0) AS old_versions,
                    COALESCE(SUM(CASE WHEN v.version_no <> f.version_no THEN v.size ELSE 0 END), 0) AS old_bytes,
                    COALESCE(SUM(v.size), 0) AS all_bytes
               FROM files f LEFT JOIN file_versions v ON v.file_id = f.id
              WHERE f.user_id = ? AND f.project_id = ?
              GROUP BY f.deleted');
        $att = $pdo->prepare(
            'SELECT COUNT(*) AS n, COALESCE(SUM(a.size), 0) AS bytes
               FROM attachments a JOIN tasks t ON t.id = a.task_id
              WHERE a.user_id = ? AND t.project_id = ? AND a.deleted = 0');
        $names = array_column(Projects::list($a, true), 'name', 'id');
        $out = [];
        $tot = ['files' => 0, 'latest_bytes' => 0, 'old_versions' => 0, 'old_bytes' => 0, 'deleted_files' => 0,
            'deleted_bytes' => 0, 'attachments' => 0, 'attachment_bytes' => 0, 'total_bytes' => 0];
        foreach ($projects as $id) {
            $files->execute([$a->userId, $id]);
            $r = ['project_id' => $id, 'name' => $names[$id] ?? null, 'files' => 0, 'latest_bytes' => 0,
                'old_versions' => 0, 'old_bytes' => 0, 'deleted_files' => 0, 'deleted_bytes' => 0];
            foreach ($files->fetchAll() as $row) {
                if ((int)$row['deleted'] === 0) {
                    $r['files'] = (int)$row['files'];
                    $r['latest_bytes'] = (int)$row['latest_bytes'];
                    $r['old_versions'] = (int)$row['old_versions'];
                    $r['old_bytes'] = (int)$row['old_bytes'];
                } else {
                    // Deleted files keep all their versions on disk.
                    $r['deleted_files'] = (int)$row['files'];
                    $r['deleted_bytes'] = (int)$row['all_bytes'];
                }
            }
            $att->execute([$a->userId, $id]);
            $x = $att->fetch();
            $r['attachments'] = (int)$x['n'];
            $r['attachment_bytes'] = (int)$x['bytes'];
            $r['total_bytes'] = $r['latest_bytes'] + $r['old_bytes'] + $r['deleted_bytes'] + $r['attachment_bytes'];
            foreach ($tot as $k => $_) {
                $tot[$k] += $r[$k];
            }
            $out[] = $r;
        }
        usort($out, fn($x, $y) => $y['total_bytes'] <=> $x['total_bytes']);
        $res = ['projects' => $out, 'totals' => $tot,
            'note' => 'Sizes are the stored bytes of each version (identical content stored again counts again). '
                . 'Deleted files and old versions are kept on disk until removed by an admin.'];
        if ($pid === null) {
            $dir = rtrim((string)Config::get('storage_dir'), '/');
            $res['disk_free_bytes'] = is_dir($dir) ? (int)@disk_free_space($dir) : null;
        }
        return $res;
    }
}
