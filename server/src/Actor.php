<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Who is calling: the human user (app/web), a member of the workspace, or one of their AI agents.
 * userId is always the workspace owner (all data belongs to the owner); memberId is the person logged in
 * when that is not the owner. levels = project_id => viewer|editor|manager for a restricted member (null = full access).
 */
final class Actor
{
    public const LEVELS = ['viewer' => 1, 'editor' => 2, 'manager' => 3];

    /** @param list<string> $scopes  @param list<string>|null $projectIds  @param array<string,string>|null $levels */
    public function __construct(
        public readonly int $userId,
        public readonly ?int $agentId,
        public readonly string $name,
        public readonly array $scopes,
        public readonly ?array $projectIds,
        public readonly ?int $memberId = null,
        public readonly string $role = 'owner',
        public readonly ?array $levels = null,
        ?bool $restricted = null,
    ) {
        // A member's project list comes from their grants; only a token issued for some projects restricts them.
        $this->restricted = $restricted ?? ($levels === null && $projectIds !== null);
    }

    /** The token itself is limited to some projects: such callers never see project-less (inbox/general) tasks. */
    public readonly bool $restricted;

    public function withName(string $name): self
    {
        return new self($this->userId, $this->agentId, $name, $this->scopes, $this->projectIds, $this->memberId, $this->role,
            $this->levels, $this->restricted);
    }

    public function isAgent(): bool
    {
        return $this->agentId !== null;
    }

    public function type(): string
    {
        return $this->isAgent() ? 'agent' : 'user';
    }

    /** The person behind this call (users.id): the member, or the owner. */
    public function personId(): int
    {
        return $this->memberId ?? $this->userId;
    }

    /** Owner or an admin member (not an AI). */
    public function isAdmin(): bool
    {
        return !$this->isAgent() && in_array($this->role, ['owner', 'admin'], true);
    }

    public function requireAdmin(): void
    {
        if (!$this->isAdmin()) {
            throw new HttpError(403, 'only the workspace owner or an admin can do this');
        }
    }

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function require(string $scope): void
    {
        if (!$this->can($scope)) {
            throw new HttpError(403, "token lacks the '$scope' scope");
        }
    }

    public function canProject(?string $projectId): bool
    {
        if ($this->projectIds === null) {
            return true;
        }
        // Agents restricted to projects cannot see project-less (Inbox) items.
        return $projectId !== null && in_array($projectId, $this->projectIds, true);
    }

    public function requireProject(?string $projectId): void
    {
        if (!$this->canProject($projectId)) {
            throw new HttpError(403, 'no access to this project');
        }
    }

    /** viewer | editor | manager, or null without access. */
    public function level(?string $projectId): ?string
    {
        if (!$this->canProject($projectId)) {
            return null;
        }
        if ($this->levels === null) {
            return 'manager';
        }
        return $projectId === null ? null : ($this->levels[$projectId] ?? null);
    }

    public function requireLevel(?string $projectId, string $need): void
    {
        $have = $this->level($projectId);
        if ($have === null || self::LEVELS[$have] < self::LEVELS[$need]) {
            $fa = ['viewer' => 'مشاهده', 'editor' => 'ویرایش', 'manager' => 'مدیریت'][$need];
            throw new HttpError(403, "your access to this project is not enough (needs $need / $fa)");
        }
    }

    // ------------------------------------------------------------ 1.7 task access

    /** Rights on one task, weakest first. */
    public const TASK_RIGHTS = ['view' => 1, 'comment' => 2, 'work' => 3, 'edit' => 4, 'manage' => 5];

    /** Owner or admin of the workspace (people and their unrestricted AIs). */
    public function isWorkspaceAdmin(): bool
    {
        return in_array($this->role, ['owner', 'admin'], true) && !$this->restricted;
    }

    /** @return list<int> users.id from a JSON list column (or an array). */
    public static function ids(mixed $v): array
    {
        if (is_string($v)) {
            $v = json_decode($v, true);
        }
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $x) {
            if (is_numeric($x) && (int)$x > 0) {
                $out[(int)$x] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * What this caller may do with a task row: null (not even see it), view, comment, work (status, checklist, comments,
     * time, attachments), edit (all fields, assign) or manage (also delete / move).
     */
    public function taskRight(array $t): ?string
    {
        $pid = $t['project_id'] ?? null;
        $me = $this->personId();
        $assigned = in_array($me, self::ids($t['assignee_ids'] ?? null), true);
        if ($pid !== null && $pid !== '') {
            $lvl = $this->level($pid);
            return match ($lvl) {
                'manager' => 'manage',
                'editor' => 'edit',
                'viewer' => $assigned ? 'work' : 'view',
                default => null,
            };
        }
        if ($this->restricted) {
            return null;
        }
        if ($this->isWorkspaceAdmin()) {
            return 'manage';
        }
        $creator = (int)($t['created_by_id'] ?? 0) === $me;
        if (($t['kind'] ?? 'inbox') !== 'general') {
            return $creator ? 'manage' : null; // inbox items stay private to their creator (+ owner/admin)
        }
        if ($creator) {
            return 'manage';
        }
        if ($assigned) {
            return 'edit';
        }
        if (($t['visibility'] ?? 'private') === 'team') {
            return 'comment';
        }
        return in_array($me, self::ids($t['watcher_ids'] ?? null), true) ? 'view' : null;
    }

    public function canSeeTask(array $t): bool
    {
        return $this->taskRight($t) !== null;
    }

    public function canTask(array $t, string $need): bool
    {
        $r = $this->taskRight($t);
        return $r !== null && self::TASK_RIGHTS[$r] >= self::TASK_RIGHTS[$need];
    }

    public function requireTask(array $t, string $need): void
    {
        if (!$this->canTask($t, $need)) {
            if (!$this->canSeeTask($t)) {
                throw new HttpError(403, ($t['project_id'] ?? null) !== null ? 'no access to this project' : 'no access to this task');
            }
            $fa = ['view' => 'مشاهده', 'comment' => 'نظر', 'work' => 'کار روی کار', 'edit' => 'ویرایش', 'manage' => 'مدیریت'][$need];
            throw new HttpError(403, "your access to this task is not enough (needs $need / $fa)");
        }
    }
}
