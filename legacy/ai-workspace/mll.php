<?php
// ==========================================
// AI Shared Workspace API - Repository & M2M Edition
// Version: 2.0.0
// ==========================================

ini_set('display_errors', 0);
error_reporting(E_ALL);

define('API_KEY', 'YOUR_SECRET_KEY_123456789'); // رمز خود را اینجا قرار دهید
define('STORAGE_DIR', __DIR__ . '/ai_workspace');
define('REPOS_REGISTRY', STORAGE_DIR . '/repos.json');
define('TASKS_REGISTRY', STORAGE_DIR . '/tasks.json');
define('GLOBAL_LOG', STORAGE_DIR . '/global_changelog.md');

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-API-KEY");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') { http_response_code(200); exit(); }
header('Content-Type: application/json; charset=utf-8');

if (!is_dir(STORAGE_DIR)) {
    @mkdir(STORAGE_DIR, 0755, true);
    file_put_contents(STORAGE_DIR . '/.htaccess', "php_flag engine off\nOptions -Indexes");
}
if (!file_exists(REPOS_REGISTRY)) file_put_contents(REPOS_REGISTRY, json_encode([]));
if (!file_exists(TASKS_REGISTRY)) file_put_contents(TASKS_REGISTRY, json_encode([]));

$headers = function_exists('getallheaders') ? getallheaders() : [];
$provided_key = '';
foreach ($headers as $name => $value) { if (strtolower($name) == 'x-api-key') { $provided_key = $value; break; } }
if (empty($provided_key) && isset($_SERVER['HTTP_X_API_KEY'])) $provided_key = $_SERVER['HTTP_X_API_KEY'];
if (empty($provided_key) && isset($_GET['key'])) $provided_key = $_GET['key'];
if (empty($provided_key) && isset($_POST['key'])) $provided_key = $_POST['key'];

if ($provided_key !== API_KEY) {
    http_response_code(401);
    die(json_encode(['status' => 'error', 'message' => 'Unauthorized: Invalid API Key']));
}

function getSafePath($filepath) {
    $filepath = str_replace('\\', '/', $filepath);
    $parts = explode('/', $filepath); $safe_parts = [];
    foreach ($parts as $part) { if ($part === '.' || $part === '..') continue; if (!empty($part)) $safe_parts[] = $part; }
    if (empty($safe_parts) || $safe_parts[0] === '.htaccess') return false;
    return STORAGE_DIR . '/' . implode('/', $safe_parts);
}

function isLocked($filepath) {
    $lockfile = $filepath . '.lock';
    if (file_exists($lockfile)) {
        if (time() - filemtime($lockfile) > 3600) { @unlink($lockfile); return false; }
        return true;
    }
    return false;
}

function tail($filepath, $lines = 5) {
    if (!file_exists($filepath)) return "No logs.";
    $file_content = file($filepath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (empty($file_content)) return "Empty log.";
    return implode("\n", array_slice($file_content, -$lines));
}

function getRepoFolder($repo_key) {
    $registry = json_decode(file_get_contents(REPOS_REGISTRY), true);
    return isset($registry[$repo_key]) ? $registry[$repo_key]['folder'] : null;
}

$action =$_GET['action'] ?? 'guide';

switch ($action) {
    case 'update_system':
        $target =$_POST['target'] ?? 'api';
        if (!isset($_FILES['file'])) die(json_encode(['status' => 'error', 'message' => 'فایلی ارسال نشده است.']));
        if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) die(json_encode(['status' => 'error', 'message' => 'خطا در دریافت فایل.']));
        $ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
        if ($ext !== 'php') die(json_encode(['status' => 'error', 'message' => 'فقط فایل‌های PHP برای آپدیت هسته مجاز هستند.']));
        $target_file = ($target === 'api') ? __FILE__ : __DIR__ . '/admin.php';
        @copy($target_file,$target_file . '.' . date('YmdHis') . '.bak');
        if (@move_uploaded_file($_FILES['file']['tmp_name'],$target_file) || @copy($_FILES['file']['tmp_name'],$target_file) || @file_put_contents($target_file, @file_get_contents($_FILES['file']['tmp_name']))) {
            echo json_encode(['status' => 'success', 'message' => "هسته سیستم ($target) با موفقیت به‌روزرسانی شد."]);
        } else {
            http_response_code(500); echo json_encode(['status' => 'error', 'message' => 'خطای سرور در جایگزینی فایل هسته. سطح دسترسی فایل را چک کنید.']);
        }
        break;

    case 'register_repo':
        $repo_key = strtolower($_POST['repo_key'] ?? ''); $folder_name =$_POST['folder_name'] ?? ''; $title =$_POST['title'] ?? 'بدون عنوان'; $type =$_POST['type'] ?? 'پروژه';
        if (!$repo_key || !$folder_name) die(json_encode(['status' => 'error', 'message' => 'repo_key and folder_name required.']));
        $registry = json_decode(file_get_contents(REPOS_REGISTRY), true);$registry[$repo_key] = ['folder' =>$folder_name, 'title' => $title, 'type' =>$type, 'created_at' => date('Y-m-d H:i:s')];
        file_put_contents(REPOS_REGISTRY, json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $target_dir = getSafePath($folder_name); if (!is_dir($target_dir)) @mkdir($target_dir, 0755, true);
        echo json_encode(['status' => 'success', 'message' => "مخزن '$title' ($type) ثبت شد."]);
        break;

    case 'repos_status':
        $registry = json_decode(file_get_contents(REPOS_REGISTRY), true) ?: [];$status_report = [];
        foreach ($registry as $key =>$info) {
            $folder_path = getSafePath($info['folder']); $file_count = 0; $has_mdl = false;
            if ($folder_path && is_dir($folder_path)) {
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder_path, RecursiveDirectoryIterator::SKIP_DOTS));
                foreach ($iterator as$fileInfo) {
                    if (!$fileInfo->isDir() && strpos($fileInfo->getPathname(), '.history') === false && strpos($fileInfo->getFilename(), '.lock') === false) {
                        $file_count++; if (stripos($fileInfo->getFilename(), 'mdl') !== false || stripos($fileInfo->getFilename(), 'readme') !== false)$has_mdl = true;
                    }
                }
            }
            $log_file =$folder_path . '/changelog.md';
            $status_report[$key] = ['title' => $info['title'], 'folder' =>$info['folder'], 'type' => $info['type'] ?? 'پروژه', 'metrics' => [ 'total_files' => $file_count, 'has_mdl_or_readme' => $has_mdl ? 'Yes' : 'No' ], 'latest_changes' => explode("\n", tail($log_file, 5))];
        }
        echo json_encode(['status' => 'success', 'repos' => $status_report]);
        break;

    case 'onboard':
        $repo_key = strtolower($_GET['repo_key'] ?? '');$registry = json_decode(file_get_contents(REPOS_REGISTRY), true) ?: [];
        if (empty($repo_key)) {$available_repos = []; foreach ($registry as$k => $v) {$available_repos[] = "- Key: `$k` | Type: {$v['type']} | Title: {$v['title']}"; }
            echo json_encode(['status' => 'require_context', 'message' => 'No repo_key provided. AI MUST ask the user which repository to load from the following list:', 'available_repos' => $available_repos]); exit;
        }
        $folder = getRepoFolder($repo_key); if (!$folder) die(json_encode(['status' => 'error', 'message' => 'Repository not found.']));$folder_path = getSafePath($folder);$project_logs = tail($folder_path . '/changelog.md', 10);$files = [];
        if (is_dir($folder_path)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder_path, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as$fileInfo) {
                if ($fileInfo->isDir()) continue;
                $rel_path = str_replace(STORAGE_DIR . '/', '', str_replace('\\', '/',$fileInfo->getPathname()));
                if (strpos($rel_path, '.history/') !== false || strpos($rel_path, '.lock') !== false || basename($rel_path) === 'changelog.md') continue;
                $files[] = ['path' => $rel_path, 'is_locked' => isLocked($fileInfo->getPathname())];
            }
        }
        $all_tasks = json_decode(file_get_contents(TASKS_REGISTRY), true) ?: [];$active_tasks = array_filter($all_tasks, function($t) use ($repo_key) { return$t['repo_key'] === $repo_key && in_array($t['status'], ['pending', 'in_progress']); });
        echo json_encode(['status' => 'success', 'onboard_context' => [ 'repo_key' => $repo_key, 'repo_info' =>$registry[$repo_key], 'active_tasks' => array_values($active_tasks), 'file_tree' => $files, 'recent_logs' => explode("\n", $project_logs)]]);
        break;

    case 'upload':
        if (!isset($_FILES['file']) ||$_FILES['file']['error'] !== UPLOAD_ERR_OK) die(json_encode(['status' => 'error', 'message' => 'خطا در دریافت فایل.']));
        $requested_path = trim($_POST['path'] ?? ''); $original_filename = basename($_FILES['file']['name']);
        if (empty($requested_path)) $requested_path =$original_filename; elseif (substr($requested_path, -1) === '/')$requested_path .= $original_filename; elseif (is_dir(STORAGE_DIR . '/' .$requested_path)) $requested_path .= '/' .$original_filename;
        $target_path = getSafePath($requested_path);
        if (!$target_path) die(json_encode(['status' => 'error', 'message' => 'مسیر نامعتبر است.']));
        if (file_exists($target_path) && isLocked($target_path)) die(json_encode(['status' => 'error', 'message' => 'فایل قفل است.']));
        $dir = dirname($target_path); if (!is_dir($dir)) { if (!@mkdir($dir, 0775, true)) die(json_encode(['status' => 'error', 'message' => 'سرور اجازه ساخت پوشه را نمی‌دهد.'])); }
        $ext = strtolower(pathinfo($target_path, PATHINFO_EXTENSION)); if (in_array($ext, ['php', 'php5', 'phtml', 'exe', 'sh', 'bat'])) die(json_encode(['status' => 'error', 'message' => 'فرمت غیرمجاز.']));
        if (file_exists($target_path)) {$history_dir = $dir . '/.history'; if (!is_dir($history_dir)) @mkdir($history_dir, 0775, true); @copy($target_path, $history_dir . '/' . basename($target_path) . '_' . date('Ymd_His') . '.bak'); }
        if (@move_uploaded_file($_FILES['file']['tmp_name'],$target_path) || @copy($_FILES['file']['tmp_name'],$target_path) || @file_put_contents($target_path, @file_get_contents($_FILES['file']['tmp_name']))) { 
            echo json_encode(['status' => 'success', 'message' => 'فایل با موفقیت در مسیر ' . str_replace(STORAGE_DIR.'/', '', $target_path) . ' آپلود شد.']); 
        } else { http_response_code(500); $err = error_get_last(); echo json_encode(['status' => 'error', 'message' => 'خطای سرور: ' . ($err['message'] ?? '')]); }
        break;

    case 'log':
        $ai_name = $_POST['ai_name'] ?? 'Unknown AI';$msg = $_POST['message'] ?? 'تغییراتی اعمال شد.'; $repo_key = strtolower($_POST['repo_key'] ?? '');$log_entry = "- **[" . date('Y-m-d H:i:s') . "]** (`$ai_name`): $msg\n"; $log_file = GLOBAL_LOG;
        if ($repo_key) {$folder = getRepoFolder($repo_key); if ($folder) $log_file = getSafePath($folder) . '/changelog.md'; }
        file_put_contents($log_file,$log_entry, FILE_APPEND); echo json_encode(['status' => 'success', 'message' => 'Log saved.']); break;

    case 'add_task':
        $repo_key = strtolower($_POST['repo_key'] ?? ''); $title =$_POST['title'] ?? ''; $ai_creator =$_POST['ai_name'] ?? 'Unknown';
        if (!$repo_key || !$title) die(json_encode(['status' => 'error', 'message' => 'repo_key and title required.']));
        $tasks = json_decode(file_get_contents(TASKS_REGISTRY), true) ?: [];$task_id = 'tsk_' . substr(md5(uniqid()), 0, 8);
        $tasks[] = ['id' => $task_id, 'repo_key' =>$repo_key, 'title' => $title, 'created_by' =>$ai_creator, 'status' => 'pending', 'assigned_to' => null, 'created_at' => date('Y-m-d H:i:s')];
        file_put_contents(TASKS_REGISTRY, json_encode($tasks, JSON_PRETTY_PRINT)); echo json_encode(['status' => 'success', 'task_id' =>$task_id, 'message' => 'Task added.']); break;

    case 'get_tasks': $tasks = json_decode(file_get_contents(TASKS_REGISTRY), true) ?: []; usort($tasks, function($a, $b) { return strtotime($b['created_at']) - strtotime($a['created_at']); }); echo json_encode(['status' => 'success', 'tasks' =>$tasks]); break;
    case 'claim_task': $task_id = $_GET['task_id'] ?? '';$ai_assignee = $_POST['ai_name'] ?? 'Unknown';$tasks = json_decode(file_get_contents(TASKS_REGISTRY), true) ?: []; $found = false; foreach ($tasks as &$t) { if ($t['id'] ===$task_id) { $t['status'] = 'in_progress';$t['assigned_to'] = $ai_assignee; $found = true; break; } } if (!$found) die(json_encode(['status' => 'error', 'message' => 'Task not found.'])); file_put_contents(TASKS_REGISTRY, json_encode($tasks, JSON_PRETTY_PRINT)); echo json_encode(['status' => 'success', 'message' => "Task claimed."]); break;
    case 'complete_task': $task_id = $_GET['task_id'] ?? '';$result_msg = $_POST['message'] ?? 'Done.';$tasks = json_decode(file_get_contents(TASKS_REGISTRY), true) ?: []; $found = false; foreach ($tasks as &$t) { if ($t['id'] === $task_id) {$t['status'] = 'completed'; $t['result'] =$result_msg; $t['completed_at'] = date('Y-m-d H:i:s');$found = true; break; } } if (!$found) die(json_encode(['status' => 'error', 'message' => 'Task not found.'])); file_put_contents(TASKS_REGISTRY, json_encode($tasks, JSON_PRETTY_PRINT)); echo json_encode(['status' => 'success', 'message' => "Task completed."]); break;
    case 'list': $file_details = []; $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STORAGE_DIR, RecursiveDirectoryIterator::SKIP_DOTS)); foreach ($iterator as $fileInfo) { if ($fileInfo->isDir()) continue; $path =$fileInfo->getPathname(); $rel_path = str_replace(STORAGE_DIR . '/', '', str_replace('\\', '/',$path)); if ($rel_path === '.htaccess' || basename($path) === 'changelog.md' || basename($path) === 'repos.json' || basename($path) === 'tasks.json') continue; if (strpos($rel_path, '.history/') !== false || strpos($rel_path, '.lock') !== false) continue; $has_backup = count(glob(dirname($path) . '/.history/' . basename($path) . '_*.bak')) > 0; $file_details[] = ['path' => $rel_path, 'size' =>$fileInfo->getSize(), 'modified' => date("Y-m-d H:i:s", $fileInfo->getMTime()), 'is_locked' => isLocked($path), 'has_backup' => $has_backup]; } echo json_encode(['status' => 'success', 'files' =>$file_details]); break;
    case 'lock': $filepath = $_GET['path'] ?? '';$target_path = getSafePath($filepath); if (!$target_path) die(json_encode(['status' => 'error', 'message' => 'Invalid path'])); if (!is_dir(dirname($target_path))) @mkdir(dirname($target_path), 0775, true); if (isLocked($target_path)) die(json_encode(['status' => 'error', 'message' => 'File locked.'])); file_put_contents($target_path . '.lock', "Locked at " . date('Y-m-d H:i:s')); echo json_encode(['status' => 'success', 'message' => "Path locked."]); break;
    case 'unlock': $target_path = getSafePath($_GET['path'] ?? ''); if ($target_path && file_exists($target_path . '.lock')) @unlink($target_path . '.lock'); echo json_encode(['status' => 'success', 'message' => "Path unlocked."]); break;
    case 'download': $target_path = getSafePath($_GET['path'] ?? ''); if ($target_path && file_exists($target_path)) { header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="' . basename($target_path) . '"'); header('Content-Length: ' . filesize($target_path)); readfile($target_path); exit; } http_response_code(404); echo json_encode(['status' => 'error', 'message' => 'File not found.']); break;
    case 'delete': $target_path = getSafePath($_GET['path'] ?? ''); if ($target_path && isLocked($target_path)) die(json_encode(['status' => 'error', 'message' => 'File is locked.'])); if ($target_path && file_exists($target_path)) { @unlink($target_path); echo json_encode(['status' => 'success', 'message' => 'فایل حذف شد.']); } else { http_response_code(404); echo json_encode(['status' => 'error', 'message' => 'File not found.']); } break;
    case 'restore_version': $filepath =$_GET['path'] ?? ''; $target_path = getSafePath($filepath); if (!$target_path) die(json_encode(['status' => 'error', 'message' => 'Invalid path'])); if (isLocked($target_path)) die(json_encode(['status' => 'error', 'message' => 'Locked.'])); $history_dir = dirname($target_path) . '/.history'; if (!is_dir($history_dir)) die(json_encode(['status' => 'error', 'message' => 'No backup found.']));$backups = glob($history_dir . '/' . basename($target_path) . '_*.bak'); if (empty($backups)) die(json_encode(['status' => 'error', 'message' => 'No backup versions.'])); rsort($backups); if (@copy($backups[0],$target_path)) echo json_encode(['status' => 'success', 'message' => 'نسخه پشتیبان بازیابی شد.']); else { http_response_code(500); echo json_encode(['status' => 'error', 'message' => 'Failed to restore.']); } break;

    default: http_response_code(400); echo json_encode(['status' => 'error', 'message' => 'Invalid action.']); break;
}
?>