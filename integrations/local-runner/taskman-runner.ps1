<#
  TaskMAN local runner: runs the scheduled AI jobs defined in the TaskMAN app with the local model in LM Studio.
  Windows Task Scheduler starts it every few minutes (install.ps1). Each run:
    1. checks that LM Studio's server is up (otherwise exits without touching TaskMAN),
    2. asks TaskMAN for a due job (claim_due_job),
    3. lets the model work through the TaskMAN tools until it gives a final report,
    4. reports the result (finish_agent_job) — success or error — so the app shows it.
  Works with Windows PowerShell 5.1 and PowerShell 7. All HTTP bodies are sent as UTF-8 bytes (Persian text safe).
#>
param([string]$Config = (Join-Path $PSScriptRoot 'config.json'), [string]$Role = '', [switch]$Once)

$ErrorActionPreference = 'Stop'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$LogFile = if ($env:TASKMAN_RUNNER_LOG) { $env:TASKMAN_RUNNER_LOG } else { Join-Path $PSScriptRoot 'runner.log' }

function Log([string]$msg) {
    $line = '{0:yyyy-MM-dd HH:mm:ss}  {1}' -f (Get-Date), $msg
    [IO.File]::AppendAllText($LogFile, $line + [Environment]::NewLine, [Text.Encoding]::UTF8)
    if ((Get-Item $LogFile).Length -gt 2MB) { Move-Item $LogFile "$LogFile.old" -Force }
}

function Read-ToolArgs([string]$json) {
    $obj = $json | ConvertFrom-Json
    $out = @{}
    if ($null -ne $obj) { foreach ($p in $obj.PSObject.Properties) { $out[$p.Name] = $p.Value } }
    return $out
}

function Read-Json([string]$path) {
    [IO.File]::ReadAllText($path, [Text.Encoding]::UTF8) | ConvertFrom-Json
}

function Invoke-JsonPost([string]$url, $body, [hashtable]$headers = @{}, [int]$timeoutSec = 120) {
    $json = $body | ConvertTo-Json -Depth 50 -Compress
    $bytes = [Text.Encoding]::UTF8.GetBytes($json)
    $req = [Net.HttpWebRequest]::Create($url)
    $req.Method = 'POST'
    $req.ContentType = 'application/json; charset=utf-8'
    $req.Accept = 'application/json'
    $req.Timeout = $timeoutSec * 1000
    $req.ReadWriteTimeout = $timeoutSec * 1000
    foreach ($k in $headers.Keys) { $req.Headers[$k] = $headers[$k] }
    $s = $req.GetRequestStream(); $s.Write($bytes, 0, $bytes.Length); $s.Close()
    try {
        $resp = $req.GetResponse()
    } catch [Net.WebException] {
        $resp = $_.Exception.Response
        if ($null -eq $resp) { throw }
    }
    $reader = New-Object IO.StreamReader($resp.GetResponseStream(), [Text.Encoding]::UTF8)
    $text = $reader.ReadToEnd(); $reader.Close()
    $code = [int]$resp.StatusCode
    $resp.Close()
    return @{ status = $code; text = $text }
}

function Invoke-JsonGet([string]$url, [hashtable]$headers = @{}, [int]$timeoutSec = 30) {
    $req = [Net.HttpWebRequest]::Create($url)
    $req.Method = 'GET'
    $req.Accept = 'application/json'
    $req.Timeout = $timeoutSec * 1000
    foreach ($k in $headers.Keys) { $req.Headers[$k] = $headers[$k] }
    $resp = $req.GetResponse()
    $reader = New-Object IO.StreamReader($resp.GetResponseStream(), [Text.Encoding]::UTF8)
    $text = $reader.ReadToEnd(); $reader.Close(); $resp.Close()
    return $text | ConvertFrom-Json
}

if (-not (Test-Path $Config)) { Log "config not found: $Config (copy config.example.json to config.json)"; exit 1 }
$cfg = Read-Json $Config
$server = $cfg.server.TrimEnd('/')
$RunnerVersion = '{{TASKMAN_CLIENT_VERSION}}'
$auth = @{ Authorization = 'Bearer ' + $cfg.token; 'X-TaskMAN-Client' = "local-runner.zip/$RunnerVersion" }

# The TaskMAN server carries the newest runner: twice a day it is compared and, when it changed, the files of this folder are
# replaced (config.json and logs stay) and used from the next run. https only; "auto_update": false in config.json turns it off.
function Update-Runner {
    if ($cfg.auto_update -eq $false -or $RunnerVersion -notmatch '^[0-9a-f]{10}$') { return }
    if ($server -notmatch '^(https://|http://(127\.0\.0\.1|localhost)(:|$))') { return }
    $stamp = Join-Path $PSScriptRoot 'update.check'
    if ((Test-Path $stamp) -and (Get-Item $stamp).LastWriteTimeUtc -gt [DateTime]::UtcNow.AddHours(-12)) { return }
    [IO.File]::WriteAllText($stamp, $RunnerVersion)
    $tmp = Join-Path ([IO.Path]::GetTempPath()) ('taskman-runner-' + [Guid]::NewGuid().ToString('N'))
    try {
        $latest = ((Invoke-JsonGet "$server/api/integrations?format=json").files | Where-Object { $_.name -eq 'local-runner.zip' }).version
        if ($latest -notmatch '^[0-9a-f]{10}$' -or $latest -eq $RunnerVersion) { return }
        [void](New-Item -ItemType Directory $tmp)
        (New-Object Net.WebClient).DownloadFile("$server/api/integrations/local-runner.zip", (Join-Path $tmp 'r.zip'))
        Expand-Archive (Join-Path $tmp 'r.zip') (Join-Path $tmp 'x')
        $src = Join-Path (Join-Path $tmp 'x') 'taskman-runner'
        $main = Join-Path $src 'taskman-runner.ps1'
        $errors = $null
        [void][Management.Automation.Language.Parser]::ParseFile($main, [ref]$null, [ref]$errors)
        if ($errors.Count -or -not [IO.File]::ReadAllText($main).Contains("'$latest'")) { throw 'the downloaded runner is not usable' }
        # the running script last: a copy that stops half-way is repeated by the next check
        foreach ($f in @(Get-ChildItem $src -Recurse -File | Sort-Object { $_.Name -eq 'taskman-runner.ps1' })) {
            $rel = $f.FullName.Substring($src.Length + 1)
            if ($rel -in @('config.json', 'runner.log', 'update.check')) { continue }
            $dest = Join-Path $PSScriptRoot $rel
            [void](New-Item -ItemType Directory -Force (Split-Path $dest))
            Copy-Item $f.FullName $dest -Force
        }
        Log "runner updated $RunnerVersion -> $latest; used from the next run"
    } catch {
        Log "runner update failed: $($_.Exception.Message)"
    } finally {
        if (Test-Path $tmp) { Remove-Item $tmp -Recurse -Force }
    }
}
Update-Runner
$lm = $cfg.lmstudio_url.TrimEnd('/')
# Credentials may be supplied by the environment; never write them into model messages or logs.
$modelAuth = @{}
if ($cfg.api_key_env) {
    $key = [Environment]::GetEnvironmentVariable([string]$cfg.api_key_env)
    if (-not $key) { throw 'The configured model API key environment variable is empty' }
    $modelAuth.Authorization = 'Bearer ' + $key
}
$toolChunkChars = if ($cfg.tool_chunk_chars) { [Math]::Max(1000, [Math]::Min(24000, [int]$cfg.tool_chunk_chars)) } else { 12000 }
$modelTimeout = if ($cfg.model_timeout_seconds) { [Math]::Max(5, [Math]::Min(300, [int]$cfg.model_timeout_seconds)) } else { 90 }
$maxJobMinutes = if ($cfg.max_job_minutes) { [Math]::Max(1, [Math]::Min(20, [int]$cfg.max_job_minutes)) } else { 15 }
$queueMode = if ($cfg.queue_mode) { [string]$cfg.queue_mode } else { 'scheduled' }
if ($queueMode -notin @('scheduled', 'ai_engine')) { throw 'queue_mode must be scheduled or ai_engine' }
if ($queueMode -eq 'ai_engine') { $maxJobMinutes = [Math]::Min(4, $maxJobMinutes); $modelTimeout = [Math]::Min(60, $modelTimeout) }
$script:runId = $null
$script:resultCache = @{}
$script:resultOffsets = @{}
$script:lastCheckpoint = [DateTime]::UtcNow

function Tool-Result([string]$text) {
    # Keep the entire UTF-8 result in memory. The model explicitly pages through it via a local read-only tool.
    # Never cut JSON halfway or silently lose the tail of a document.
    if ($text.Length -le $toolChunkChars) { return $text }
    if ($text.Length -gt 4194304) { throw 'Tool result exceeds the four-million-character runner limit; narrow the query or use server pagination' }
    $cached = 0; foreach ($value in $script:resultCache.Values) { $cached += $value.Length }
    if ($cached + $text.Length -gt 16777216) { throw 'Job tool-result cache budget exceeded; split this job into smaller tasks' }
    $id = [Guid]::NewGuid().ToString('N')
    $script:resultCache[$id] = $text
    $script:resultOffsets[$id] = 0
    return (@{ paged_result = $true; result_id = $id; total_chars = $text.Length; next_offset = 0;
        instruction = 'Call runner_read_result repeatedly until next_offset is null. This is the full original tool response, including any server pagination metadata.' } | ConvertTo-Json -Compress)
}

function Read-Result($argsObj) {
    $id = [string]$argsObj.result_id
    if (-not $script:resultCache.ContainsKey($id)) { throw 'Unknown result_id for this job' }
    $text = [string]$script:resultCache[$id]
    $offset = [int]$argsObj.offset
    if ($offset -lt 0 -or $offset -ge $text.Length) { throw 'Result offset is out of range' }
    if ($offset -gt $script:resultOffsets[$id]) { throw 'Read the preceding result chunk first; skipping evidence is not allowed' }
    $size = [Math]::Min($toolChunkChars, $text.Length - $offset)
    $next = $offset + $size
    $script:resultOffsets[$id] = [Math]::Max($script:resultOffsets[$id], $next)
    return (@{ result_id = $id; offset = $offset; total_chars = $text.Length; text = $text.Substring($offset, $size);
        next_offset = $(if ($next -lt $text.Length) { $next } else { $null }) } | ConvertTo-Json -Compress)
}

function Model-Post($body) {
    # Retrying model inference is safe: the runner executes returned tool calls only once.
    for ($attempt = 0; $attempt -lt 3; $attempt++) {
        try {
            $remainingSeconds = [int][Math]::Floor(($deadline - [DateTime]::UtcNow).TotalSeconds)
            if ($remainingSeconds -le 0) { throw 'Model request cannot exceed the job deadline' }
            $requestTimeout = [Math]::Min($modelTimeout, $remainingSeconds)
            $r = Invoke-JsonPost "$lm/chat/completions" $body $modelAuth $requestTimeout
            if ($r.status -notin @(429, 502, 503, 504) -or $attempt -eq 2) { return $r }
        } catch {
            if ($attempt -eq 2) { throw }
        }
        Start-Sleep -Seconds ([Math]::Pow(2, $attempt))
    }
}

function Checkpoint([string]$report) {
    if ($script:runId -and ([DateTime]::UtcNow - $script:lastCheckpoint).TotalSeconds -ge 60) {
        $r = TaskMan 'checkpoint_work_run' @{ run_id = $script:runId; report = $report }
        if ($r.status -ne 200) { throw 'Durable run checkpoint failed; execution stopped' }
        $script:lastCheckpoint = [DateTime]::UtcNow
    }
}

function Finish-Job($job, [string]$status, [string]$result) {
    if ($queueMode -eq 'ai_engine') {
        return TaskMan 'finish_ai_job' @{ job_id = $job.id; lease_token = $job.lease_token; status = $status; result = $result }
    }
    return TaskMan 'finish_agent_job' @{ job_id = $job.id; status = $status; result = $result }
}

function TaskMan([string]$tool, $toolArgs) {
    if ($script:runId -and $tool -notin @('claim_due_job', 'finish_agent_job', 'list_work_runs')) {
        $toolArgs['work_run_id'] = $script:runId
    }
    # Do not blindly retry mutations: a timed-out write may already have committed.
    $r = Invoke-JsonPost "$server/api/tools/$tool" $toolArgs $auth 45
    return $r
}

# 1. LM Studio up? (no claim when the model cannot run)
try {
    $models = Invoke-JsonGet "$lm/models" $modelAuth 5
} catch {
    Log "LM Studio is not reachable at $lm — nothing to do"; exit 0
}
$model = $cfg.model
if (-not $model) {
    $model = ($models.data | Select-Object -First 1).id
    if (-not $model) { Log 'LM Studio has no model loaded — nothing to do'; exit 0 }
}

# Tool definitions from TaskMAN, limited to the configured set, in OpenAI "tools" format.
$allow = @{}; foreach ($t in $cfg.tools) { $allow[$t] = $true }
if (-not $Role -and $cfg.role) { $Role = [string]$cfg.role }
if ($Role) {
    $roles = Read-Json (Join-Path $PSScriptRoot 'roles.json')
    $profile = $roles.PSObject.Properties[$Role]
    if (-not $profile) { throw "Unknown runner role: $Role" }
    $roleAllow = @{}; foreach ($t in $profile.Value.tools) { $roleAllow[[string]$t] = $true }
    foreach ($t in @($allow.Keys)) { if (-not $roleAllow.ContainsKey($t)) { $allow.Remove($t) } }
}
$defs = (Invoke-JsonGet "$server/api/tools" $auth).tools | Where-Object { $allow.ContainsKey($_.name) }
$tools = @($defs | ForEach-Object {
    @{ type = 'function'; function = @{ name = $_.name; description = $_.description; parameters = $_.input_schema } }
})

$tools += @{ type = 'function'; function = @{ name = 'runner_read_result';
    description = 'Read one complete chunk of a large tool response. Keep reading next_offset until null before drawing conclusions.';
    parameters = @{ type = 'object'; properties = @{ result_id = @{ type = 'string' }; offset = @{ type = 'integer'; minimum = 0 } }; required = @('result_id', 'offset') } } }

$maxJobs = [int]($cfg.max_jobs_per_run); if ($maxJobs -lt 1) { $maxJobs = 1 }
for ($n = 0; $n -lt $maxJobs; $n++) {
    $claim = if ($queueMode -eq 'ai_engine') { TaskMan 'claim_ai_job' @{} } else { TaskMan 'claim_due_job' @{ runner = $cfg.runner; model = $model } }
    if ($claim.status -ne 200) { Log "claim_due_job failed: $($claim.status) $($claim.text)"; exit 1 }
    $job = ($claim.text | ConvertFrom-Json).job
    if ($null -eq $job) { if ($n -eq 0) { Log 'no job due' }; break }
    Log "job '$($job.name)' ($($job.kind)) started with model $model"

    $script:resultCache = @{}
$script:resultOffsets = @{}
    $script:runId = $null
    # claim_due_job already creates the durable run; reuse it rather than creating a duplicate.
    $runs = if ($queueMode -eq 'scheduled') { TaskMan 'list_work_runs' @{ project_id = $job.project_id; limit = 100 } } else { @{status=204} }
    if ($runs.status -eq 200) {
        $script:runId = (($runs.text | ConvertFrom-Json).runs | Where-Object { $_.job_id -eq $job.id -and $_.status -eq 'running' } | Select-Object -First 1).id
    }
    $script:lastCheckpoint = [DateTime]::UtcNow
    $deadline = [DateTime]::UtcNow.AddMinutes($maxJobMinutes)
    $rolePrompt = ''
    if ($Role) { $rolePrompt = [IO.File]::ReadAllText((Join-Path $PSScriptRoot "prompts/$Role.md"), [Text.Encoding]::UTF8) }
    $instructions = if ($queueMode -eq 'ai_engine') { [string]$job.prompt } else { [string]$job.instructions }
    $messages = New-Object System.Collections.ArrayList
    [void]$messages.Add(@{ role = 'system'; content = $instructions + "`n`n" + $rolePrompt + "`nLarge results are preserved. Use runner_read_result until next_offset=null, then follow server pagination. Never treat a partial response as complete." })
    [void]$messages.Add(@{ role = 'user'; content = 'شروع کن. در پایان یک گزارش کوتاه فارسی بده.' })
    $final = $null; $err = $null
    try {
        for ($step = 0; $step -lt [int]$cfg.max_steps; $step++) {
            if ([DateTime]::UtcNow -ge $deadline) { throw 'Job time budget exceeded; remaining work must be resumed by a later execution' }
            Checkpoint "اجرا در حال انجام است؛ گام $step از $($cfg.max_steps). کار: $($job.name)"
            $r = Model-Post @{
                model = $model; messages = $messages; tools = $tools; tool_choice = 'auto'; temperature = $cfg.temperature
            }
            if ($r.status -ne 200) { throw "LM Studio error $($r.status): $($r.text)" }
            $msg = ($r.text | ConvertFrom-Json).choices[0].message
            $calls = @($msg.tool_calls | Where-Object { $_ })
            if ($calls.Count -eq 0) {
                foreach ($id in $script:resultCache.Keys) {
                    if ($script:resultOffsets[$id] -lt $script:resultCache[$id].Length) { throw 'Model tried to finish before reading a complete paged tool result' }
                }
                $final = [string]$msg.content; break
            }
            [void]$messages.Add(@{ role = 'assistant'; content = $msg.content; tool_calls = $msg.tool_calls })
            foreach ($c in $calls) {
                if ([DateTime]::UtcNow -ge $deadline) { throw 'Job time budget exceeded before executing the next tool' }
                $name = $c.function.name
                $argsObj = if ($c.function.arguments) { Read-ToolArgs $c.function.arguments } else { @{} }
                if ($name -eq 'runner_read_result') {
                    $out = Read-Result $argsObj
                } elseif (-not $allow.ContainsKey($name)) {
                    $out = '{"error":"tool not allowed for the local runner"}'
                } else {
                    $res = TaskMan $name $argsObj
                    $out = if ($res.status -eq 200) { $res.text } else { "{`"error`":`"HTTP $($res.status)`",`"detail`":" + ($res.text | ConvertTo-Json -Compress) + '}' }
                    Log "  $name -> $($res.status)"
                }
                if ($name -ne 'runner_read_result') { $out = Tool-Result $out }
                [void]$messages.Add(@{ role = 'tool'; tool_call_id = $c.id; name = $name; content = $out })
            }
        }
        if ($null -eq $final -or $final.Trim().Length -lt 10) { $err = "stopped without a meaningful final report after at most $($cfg.max_steps) steps" }
    } catch {
        $err = $_.Exception.Message
    }
    if ($err) {
        Log "job '$($job.name)' failed: $err"
        $f = Finish-Job $job 'error' "خطای اجراکننده محلی: $err"
        if ($f.status -ne 200) { throw "Job error report could not be saved (HTTP $($f.status))" }
    } else {
        $f = Finish-Job $job 'ok' $final
        if ($f.status -ne 200) { throw "Job final report could not be saved (HTTP $($f.status)); it must not be reported as completed" }
        Log "job '$($job.name)' done ($($f.status))"
    }
    $script:runId = $null
    $script:resultCache = @{}
$script:resultOffsets = @{}
    if ($Once) { break }
}
