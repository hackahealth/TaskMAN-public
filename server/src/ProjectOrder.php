<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 1.7 project folders (nested) and manual project order / pinning. Shared by the whole workspace, so only the owner
 * or an admin arranges them; everyone sees the same order (projects list: pinned first, then sort_order).
 */
final class ProjectOrder
{
    /**
     * POST /api/projects/order {folders:[{id,sort_order,parent_id,name?,color?,deleted?}], projects:[{id,folder_id,sort_order,pinned}]}
     * A folder id that does not exist yet is created (name required).
     */
    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'projects');
        $folders = $in['folders'] ?? [];
        $projects = $in['projects'] ?? [];
        if (!is_array($folders) || !is_array($projects)) {
            throw new HttpError(400, "'folders' and 'projects' must be lists");
        }
        $ignored = 0;
        if (!$a->isWorkspaceAdmin()) {
            // The order is shared by the workspace: members change only projects they manage; the rest is ignored.
            $ignored = count($folders);
            $folders = [];
            $mine = array_values(array_filter($projects, fn ($p) => is_array($p) && Sync::validId($p['id'] ?? null)
                && $a->level(strtolower((string)$p['id'])) === 'manager'));
            $ignored += count($projects) - count($mine);
            $projects = array_map(function ($p) {
                unset($p['folder_id']); // folders are arranged by the owner/admins
                return $p;
            }, $mine);
        }
        return Atomic::run($a->userId, function () use ($a, $folders, $projects, $ignored) {
            $pdo = Db::pdo();
            $nf = 0;
            $np = 0;
            $get = $pdo->prepare('SELECT * FROM project_folders WHERE id = ? AND user_id = ?');
            // create/rename first, then parents (so a batch may reference folders it creates)
            $parents = [];
            foreach (array_slice($folders, 0, 500) as $f) {
                if (!is_array($f)) {
                    continue;
                }
                $id = Util::id($f, 'id');
                $get->execute([$id, $a->userId]);
                $cur = $get->fetch();
                $fields = [];
                if (array_key_exists('name', $f)) {
                    $fields['name'] = Util::str($f, 'name', 255, true);
                }
                if (array_key_exists('color', $f)) {
                    $fields['color'] = $f['color'] === null ? null : (int)$f['color'];
                }
                if (array_key_exists('sort_order', $f)) {
                    $fields['sort_order'] = (int)$f['sort_order'];
                }
                if (array_key_exists('deleted', $f)) {
                    $fields['deleted'] = empty($f['deleted']) ? 0 : 1;
                }
                if (!$cur) {
                    if (empty($fields['name'])) {
                        throw new HttpError(404, "folder $id not found (give a name to create it)");
                    }
                    Sync::serverInsert('project_folders', $fields + ['id' => $id, 'user_id' => $a->userId, 'parent_id' => null]);
                } elseif ($fields) {
                    Sync::serverUpdate('project_folders', $id, $fields);
                }
                if (array_key_exists('parent_id', $f)) {
                    $parents[$id] = Util::id($f, 'parent_id', false);
                }
                $nf++;
            }
            foreach ($parents as $id => $parent) {
                if ($parent !== null) {
                    self::checkParent($a, $id, $parent);
                }
                Sync::serverUpdate('project_folders', $id, ['parent_id' => $parent]);
            }
            foreach (array_slice($projects, 0, 2000) as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $pid = Util::id($p, 'id');
                Projects::get($a, $pid);
                $fields = [];
                if (array_key_exists('folder_id', $p)) {
                    $fid = Util::id($p, 'folder_id', false);
                    if ($fid !== null) {
                        $get->execute([$fid, $a->userId]);
                        $fr = $get->fetch();
                        if (!$fr || $fr['deleted']) {
                            throw new HttpError(404, "folder $fid not found");
                        }
                    }
                    $fields['folder_id'] = $fid;
                }
                if (array_key_exists('sort_order', $p)) {
                    $fields['sort_order'] = (int)$p['sort_order'];
                }
                if (array_key_exists('pinned', $p)) {
                    $fields['pinned'] = empty($p['pinned']) ? 0 : 1;
                }
                if ($fields) {
                    Sync::serverUpdate('projects', $pid, $fields);
                    $np++;
                }
            }
            History::log($a, null, null, 'projects_ordered', "$nf folders, $np projects");
            return ['ok' => true, 'folders' => $nf, 'projects' => $np, 'ignored' => $ignored] + self::current($a);
        });
    }

    /** Folders and project order as the caller sees them. */
    public static function current(Actor $a): array
    {
        $st = Db::pdo()->prepare('SELECT id, parent_id, name, color, sort_order FROM project_folders WHERE user_id = ? AND deleted = 0
                                   ORDER BY sort_order, name');
        $st->execute([$a->userId]);
        $folders = array_map(fn ($f) => ['id' => $f['id'], 'parent_id' => $f['parent_id'], 'name' => $f['name'],
            'color' => $f['color'] === null ? null : (int)$f['color'], 'sort_order' => (int)$f['sort_order']], $st->fetchAll());
        $p = Db::pdo()->prepare('SELECT id, name, folder_id, sort_order, pinned FROM projects WHERE user_id = ? AND deleted = 0
                                  ORDER BY pinned DESC, sort_order, created_at DESC');
        $p->execute([$a->userId]);
        $projects = [];
        foreach ($p->fetchAll() as $r) {
            if ($a->canProject($r['id'])) {
                $projects[] = ['id' => $r['id'], 'name' => $r['name'], 'folder_id' => $r['folder_id'],
                    'sort_order' => (int)$r['sort_order'], 'pinned' => (bool)$r['pinned']];
            }
        }
        return ['folder_list' => $folders, 'project_order' => $projects];
    }

    /** A folder cannot be inside itself or its own sub-folder. */
    public static function checkParent(Actor $a, string $id, string $parent): void
    {
        $st = Db::pdo()->prepare('SELECT parent_id FROM project_folders WHERE id = ? AND user_id = ? AND deleted = 0');
        $x = $parent;
        for ($i = 0; $i < 100 && $x !== null; $i++) {
            if ($x === $id) {
                throw new HttpError(422, 'a folder cannot be inside itself / پوشه نمی‌تواند داخل خودش باشد');
            }
            $st->execute([$x, $a->userId]);
            $row = $st->fetch();
            if (!$row) {
                if ($x === $parent) {
                    throw new HttpError(404, "parent folder $parent not found");
                }
                return;
            }
            $x = $row['parent_id'];
        }
    }
}
