<?php

declare(strict_types=1);

namespace TaskMan;

/** Models without a connector still receive a distinct identity and must provide a report. */
final class ImportedWork
{
    public static function actor(Actor $person, array $body): Actor
    {
        $report = Util::str($body, 'report', 60000, true);
        if (mb_strlen(trim($report)) < 10) {
            throw new HttpError(422, 'خروجی مدل باید report شامل گزارش کامل کار داشته باشد.');
        }
        $model = Util::str($body, 'model', 128, true);
        $id = (int)($body['agent_id'] ?? 0);
        if ($id === 0) {
            if (Policy::permissions($person)['agents'] !== null) {
                throw new HttpError(403, 'یک اتصال مجاز را برای این خروجی انتخاب کنید.');
            }
            $id = Auth::agentId($person->userId, mb_substr('Imported: '.$model, 0, 64), 'other');
        }
        Policy::agent($person, $id);
        $q = Db::pdo()->prepare('SELECT name FROM agents WHERE id=? AND user_id=?');
        $q->execute([$id,$person->userId]);
        $name = $q->fetchColumn();
        if (!$name) {
            throw new HttpError(404, 'unknown model connection');
        }
        $a = Auth::build($person->userId, $id, (string)$name, array_values(array_intersect($person->scopes, ['read','write'])), $person->projectIds, $person->memberId);
        Ai::recordModel($a, $model);
        return $a;
    }
    public static function finish(Actor $a, array $body, array $projects, bool $failed): void
    {
        foreach (array_unique($projects, SORT_REGULAR) as $pid) {
            $q = Db::pdo()->prepare("SELECT id FROM agent_runs WHERE user_id=? AND agent_id=? AND member_id <=> ? AND project_id <=> ? AND status='running' AND started_at>=?");
            $q->execute([$a->userId,$a->agentId,$a->memberId,$pid,$body['_started_at']]);
            $runs = $q->fetchAll(\PDO::FETCH_COLUMN);
            if (!$runs) {
                $runs = [WorkRuns::start($a, ['project_id' => $pid,'goal' => 'واردسازی خروجی مدل '.$body['model'],'model' => $body['model']])['run_id']];
            }
            foreach ($runs as $run) {
                WorkRuns::finish($a, ['run_id' => $run,'report' => $body['report'],'status' => $failed ? 'failed' : 'completed','remaining' => $body['remaining'] ?? null,'blockers' => $body['blockers'] ?? null,'next_step' => $body['next_step'] ?? null]);
            }
        }
    }
}
