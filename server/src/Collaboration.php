<?php

declare(strict_types=1);

namespace TaskMan;

final class Collaboration
{
    public static function tools(): array
    {
        $str = fn ($d) => ['type' => 'string','description' => $d];
        $int = fn ($d) => ['type' => 'integer','description' => $d];
        $obj = fn ($p, $req = []) => ['type' => 'object','properties' => (object)$p,'required' => $req,'additionalProperties' => false];
        $defs = [];
        foreach ([
            'get_project_standards' => [true,'Read immutable project standard version.',['project_id' => $str('Project UUID'),'version' => $int('Historical version')],['project_id'],[ProjectStandards::class,'get']],
            'save_project_standards' => [false,'Manager: save standards with optimistic concurrency. Codes are project-specific.',['project_id' => $str('Project UUID'),'base_version' => $int('Last read version'),'data' => ['type' => 'object']],['project_id','base_version','data'],[ProjectStandards::class,'save']],
            'get_task_context' => [true,'Bounded task entry packet. Fetch omitted instructions and project rules before execution.',['task_id' => $str('Task UUID'),'limit' => $int('Subtasks, 1 to 20'),'text_chars' => $int('Maximum characters per instruction field; oversized fields are omitted explicitly')],['task_id'],[TaskContext::class,'get']],
            'save_task_contract' => [false,'Save the execution contract of a task (versioned): goal, acceptance_criteria[], steps[], constraints[], missing_inputs[], output_format, sources [{file_id, version}].',['task_id' => $str('Task UUID'),'base_version' => $int('Last read version (0 for the first)'),'data' => ['type' => 'object']],['task_id','base_version','data'],[TaskContext::class,'saveContract']],
            'get_task_contract' => [true,'Execution contract of a task (latest or a given version).',['task_id' => $str('Task UUID'),'version' => $int('Historical version')],['task_id'],[TaskContext::class,'getContract']],
            'request_issue' => [false,'Request an issue of one exact document version at a stage of the project standard. Stages run in order; skipping one needs exception_reason from a manager (a person). A person approves with decide_issue.',['file_id' => $str('File UUID'),'project_id' => $str('Project UUID (with path)'),'path' => $str('File path'),'version' => $int('Version (default latest)'),'stage_id' => $str('Stage id from the project standard'),'exception_reason' => $str('Why a previous stage is skipped'),'note' => $str('Note')],['stage_id'],[IssueWorkflow::class,'request']],
            'decide_issue' => [false,'Person with manager access: approve or reject a requested issue.',['issue_id' => $str('Issue UUID'),'decision' => $str('approved or rejected'),'note' => $str('Note')],['issue_id','decision'],[IssueWorkflow::class,'decide']],
            'issue_status' => [true,'Issues of a document or a project: stage, party codes as issued, standard version, and the version valid for use next to the latest upload.',['file_id' => $str('File UUID'),'project_id' => $str('Project UUID')],[],[IssueWorkflow::class,'status']],
            'reply_document_comment' => [false,'Answer a review comment with an owner and a due date; resolve=true closes it.',['comment_id' => $str('Comment UUID'),'body' => $str('Reply'),'owner' => $str('Who acts'),'due' => $str('Due date'),'resolve' => ['type' => 'boolean']],['comment_id','body'],[IssueWorkflow::class,'reply']],
            'list_comment_replies' => [true,'Replies of a review comment.',['comment_id' => $str('Comment UUID')],['comment_id'],[IssueWorkflow::class,'replies']],
            'generate_document' => [false,'Make a letter or document (DOCX or PDF) from fields and the project standard (fonts, page, language, logos, letter number, optional DOCX template). Missing required fields give a marked draft and the list "missing"; never invent them. letter fields: to, subject, body, cc, attachments, reference, number, date. document fields: doc_code, title, revision, sections [{heading, body}], revisions [{rev, date, description, by}].',['project_id' => $str('Project UUID'),'kind' => $str('letter or document'),'format' => $str('docx (default) or pdf'),'language' => $str('fa or en (default: the standard)'),'fields' => ['type' => 'object'],'sources' => ['type' => 'array','items' => ['type' => 'object'],'description' => 'Exact sources used: [{file_id, version}]'],'path' => $str('Where to save (default generated/…)')],['project_id','kind','fields'],[DocumentGenerator::class,'generate']],
            'generation_manifest' => [true,'How a generated file was made: standard version, fields, missing fields, sources, warnings.',['file_id' => $str('File UUID')],['file_id'],[DocumentGenerator::class,'manifest']],
            'model_routing_catalog' => [true,'Model profiles used for recommendations: connection, model, quality with evidence, capabilities, privacy, prices.',[],[],[ModelRouting::class,'catalog']],
            'save_model_routing_catalog' => [false,'Admin (a person): replace the model profile catalog. A quality score needs evidence; prices are per million tokens.',['base_version' => $int('Last read version'),'currency' => $str('3-letter currency'),'profiles' => ['type' => 'array','items' => ['type' => 'object']]],['base_version','profiles'],[ModelRouting::class,'saveCatalog']],
            'recommend_task_models' => [true,'Three options (main, economic, precise) for who should do a task, from evaluated and currently permitted connections only, with estimated cost. Never assigns or spends.',['task_id' => $str('Task UUID'),'confidential' => ['type' => 'boolean'],'min_quality' => $int('0 to 100'),'max_cost' => ['type' => 'number'],'capabilities' => ['type' => 'array','items' => ['type' => 'string']]],['task_id'],[ModelRouting::class,'recommend']],
            'model_usage' => [true,'Token use per model: provider-reported vs server-estimated.',['project_id' => $str('Project UUID'),'days' => $int('Days back (default 30)')],[],[ModelRouting::class,'usage']],
            'ocr_document' => [false,'Read scanned PDF/image text locally; at most five pages per request.',['file_id' => $str('File UUID'),'version' => $int('Version'),'language' => $str('eng, fas, ara or combinations'),'first_page' => $int('First page'),'last_page' => $int('Last page')],['file_id'],[Ocr::class,'extract']],
            'semantic_settings' => [false,'Admin: local embedding endpoint configuration; secrets never returned.',['url' => $str('OpenAI-compatible base URL'),'model' => $str('Embedding model'),'api_key' => $str('Optional secret')],[],[Semantic::class,'configure']],
            'reindex_knowledge' => [false,'Index the next batch of document passages for semantic retrieval.',['project_id' => $str('Project UUID')],['project_id'],[Semantic::class,'index']],
            'start_work_run' => [false,'Start a durable work run. Save context version and goal before making changes.',['project_id' => $str('Project UUID'),'task_id' => $str('Task UUID'),'goal' => $str('Work goal'),'model' => $str('Exact model'),'context_version' => $int('Context revision')],['goal'],[WorkRuns::class,'start']],
            'checkpoint_work_run' => [false,'Save progress and renew the lease.',['run_id' => $str('Run UUID'),'report' => $str('Full progress report')],['run_id','report'],[WorkRuns::class,'checkpoint']],
            'finish_work_run' => [false,'Required when ending work: save outcome, changes, remaining work, blockers and next step.',['run_id' => $str('Run UUID'),'report' => $str('Full final report'),'status' => $str('completed, blocked, interrupted or failed'),'changes' => $str('Changes'),'remaining' => $str('Remaining work'),'blockers' => $str('Blockers'),'next_step' => $str('Next step'),'artifacts' => ['type' => 'array','items' => ['type' => 'object']]],['run_id','report'],[WorkRuns::class,'finish']],
            'list_work_runs' => [true,'Durable AI reports, interrupted work and checkpoints.',['project_id' => $str('Project UUID'),'limit' => $int('Page size'),'offset' => $int('Offset')],[],[WorkRuns::class,'list']],
            'get_handoff' => [true,'Context for continuing another model\'s work.',['project_id' => $str('Project UUID')],['project_id'],[self::class,'handoff']],
            'get_project_changes' => [true,'Changes since your last visit; acknowledge after reading.',['project_id' => $str('Project UUID'),'since_id' => $int('Event cursor'),'acknowledge' => ['type' => 'boolean'],'limit' => $int('Page size')],['project_id'],[self::class,'changes']],
            'browse_files' => [true,'Folder explorer; stable virtual folders, no file moves.',['project_id' => $str('Project UUID'),'folder' => ['type' => 'array','items' => ['type' => 'string']],'view' => $str('auto, mdl, category, path, daily, monthly, yearly'),'q' => $str('Search'),'category' => $str('Document category, or uncategorized (never categorized)'),'filter' => $str('letters_open, letters_in, letters_out'),'offset' => $int('Offset'),'limit' => $int('Page size')],['project_id'],[FileBrowser::class,'browse']],
            'set_file_view' => [false,'Set project document organization and date policy.',['project_id' => $str('Project UUID'),'view' => $str('auto, mdl, category, path, daily, monthly, yearly'),'date_basis' => $str('uploaded or document'),'timezone' => $str('IANA timezone')],['project_id','view'],[FileBrowser::class,'settings']],
            'create_preview' => [true,'Private in-app preview for a specific version.',['file_id' => $str('File UUID'),'version' => $int('Version')],['file_id'],[Preview::class,'create']],
            'memory_history' => [true,'Full previous versions and evidence of a memory.',['memory_id' => $str('Memory UUID')],['memory_id'],[MemoryLedger::class,'history']],
            'set_connection_limits' => [false,'Admin: connection pause, token budget and parallel run limit.',['agent_id' => $int('Connection id'),'daily_tokens' => $int('Daily rolling token budget; zero unlimited'),'max_parallel' => $int('Parallel runs; zero unlimited'),'paused' => ['type' => 'boolean']],['agent_id'],[self::class,'limits']],
            'knowledge_links' => [true,'Documents, memories, tasks and reports connected through evidence.',['project_id' => $str('Project UUID')],['project_id'],[self::class,'links']],
        ] as $name => [$read,$desc,$props,$required,$run]) {
            $defs[$name] = ['read' => $read,'description' => $desc,'input' => $obj($props, $required),'run' => $run];
        }
        $props = (array)$defs['get_handoff']['input']['properties'];
        $props['task_id'] = ['type' => 'string','description' => 'Optional current task UUID'];
        $defs['get_handoff']['input']['properties'] = (object)$props;
        return $defs;
    }
    public static function handoff(Actor $a, array $in): array
    {
        $pid = Util::id($in, 'project_id');
        $context = Projects::context($a, $pid);
        if (!empty($in['task_id'])) {
            Policy::module($a, 'tasks');
            $t = Tasks::get($a, Util::id($in, 'task_id'));
            if ($t['project_id'] !== $pid) {
                throw new HttpError(400, 'task belongs to another project');
            }
            $context['current_task'] = Tasks::detail($a, $t['id']);
            try {
                $context['relevant_sources'] = Insights::ask($a, ['project_id' => $pid,'question' => $t['title']]);
            } catch (HttpError) {
                $context['relevant_sources'] = ['sources' => []];
            }
        }
        return $context;
    }

    public static function manifest(Actor $a, string $pid): array
    {
        $out = ['generated_at' => Auth::now(),'version' => 0,'totals' => [],'included_limits' => ['memories' => 40,'files' => 300,'open_tasks' => 200,'recent_activity' => 25],'has_more' => []];
        foreach (['memories' => 40,'files' => 300,'tasks' => 200,'history' => 25] as $table => $limit) {
            // 2.1: files = official files (no document parts, nothing in the AI workspace), the same as context file_counts
            $ws = $table === 'files' ? strtr(rtrim((string)DocRules::forProject($a->userId, $pid)['workspace'], '/') . '/', ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%' : null;
            $q = Db::pdo()->prepare("SELECT COUNT(*) AS n,COALESCE(MAX(rev),0) AS rev FROM `$table` WHERE user_id=? AND project_id=? AND deleted=0".($table === 'tasks' ? " AND status<>'done'" : '').($table === 'files' ? ' AND version_no>0 AND doc_parent_id IS NULL AND path NOT LIKE ?' : ''));
            $q->execute($ws === null ? [$a->userId,$pid] : [$a->userId,$pid,$ws]);
            $r = $q->fetch();
            $out['totals'][$table] = (int)$r['n'];
            $out['has_more'][$table] = (int)$r['n'] > $limit;
            $out['version'] = max($out['version'], (int)$r['rev']);
        }
        $q = Db::pdo()->prepare('SELECT COUNT(*) FROM files WHERE user_id=? AND project_id=? AND deleted=0 AND version_no=0');
        $q->execute([$a->userId,$pid]);
        $out['totals']['planned_documents'] = (int)$q->fetchColumn(); // MDL rows without a file, not counted in files
        return $out;
    }
    public static function changes(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'reports');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $q = Db::pdo()->prepare('SELECT event_id FROM project_visits WHERE user_id=? AND person_id=? AND project_id=?');
        $q->execute([$a->userId,$a->personId(),$pid]);
        $since = (int)($in['since_id'] ?? $q->fetchColumn());
        $limit = max(1, min(200, (int)($in['limit'] ?? 50)));
        $q = Db::pdo()->prepare('SELECT id,actor,action,details,task_id,created_at FROM workspace_events WHERE user_id=? AND project_id=? AND id>? ORDER BY id LIMIT '.($limit + 1));
        $q->execute([$a->userId,$pid,$since]);
        $rows = $q->fetchAll();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $next = $rows ? (int)end($rows)['id'] : $since;
        if (!empty($in['acknowledge'])) {
            Db::pdo()->prepare('INSERT INTO project_visits VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE event_id=GREATEST(event_id,VALUES(event_id))')->execute([$a->userId,$a->personId(),$pid,$next]);
        }
        return ['events' => $rows,'next_id' => $next,'has_more' => $more];
    }
    public static function limits(Actor $a, array $in): array
    {
        $a->requireAdmin();
        $id = (int)($in['agent_id'] ?? 0);
        $l = ['daily_tokens' => max(0, (int)($in['daily_tokens'] ?? 0)),'max_parallel' => max(0, (int)($in['max_parallel'] ?? 0)),'paused' => !empty($in['paused'])];
        $q = Db::pdo()->prepare('UPDATE agents SET limits_json=? WHERE user_id=? AND id=?');
        $q->execute([json_encode($l),$a->userId,$id]);
        return ['ok' => true,'limits' => $l];
    }
    public static function links(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $q = Db::pdo()->prepare('SELECT id,kind,content,state,evidence,supersedes FROM memories WHERE user_id=? AND project_id=? AND deleted=0 ORDER BY updated_at DESC LIMIT 500');
        $q->execute([$a->userId,$pid]);
        return ['memories' => $q->fetchAll(),'runs' => in_array('reports', Policy::permissions($a)['modules'], true) ? WorkRuns::list($a, ['project_id' => $pid,'limit' => 100]) : ['runs' => []]];
    }
}
