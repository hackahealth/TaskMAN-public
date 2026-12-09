<?php
session_start();
define('ADMIN_PASSWORD', 'YourAdminPass123!'); // رمز عبور پنل
define('API_URL', 'mll.php');
define('API_KEY', 'YOUR_SECRET_KEY_123456789'); // کلید API

if (isset($_GET['logout'])) { session_destroy(); header("Location: admin.php"); exit; }

$error = '';
if (isset($_POST['password'])) {
    if ($_POST['password'] === ADMIN_PASSWORD) $_SESSION['admin_logged_in'] = true;
    else $error = 'رمز عبور اشتباه است!';
}

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    ?>
    <!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="UTF-8"><title>ورود به پنل</title><style>body { font-family: Tahoma; background: #ecf0f1; display: flex; justify-content: center; align-items: center; height: 100vh; margin: 0; } .login-box { background: white; padding: 30px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); text-align: center; width: 300px; } input { width: 100%; padding: 10px; margin: 15px 0; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; text-align: center; direction: ltr; } button { background: #3498db; color: white; border: none; padding: 10px; width: 100%; border-radius: 4px; cursor: pointer; font-family: Tahoma; } .error { color: #e74c3c; font-size: 0.9em; }</style></head><body><div class="login-box"><h2 style="margin-top:0;">ورود به مخازن AI</h2><?php if($error) echo "<div class='error'>$error</div>"; ?><form method="POST"><input type="password" name="password" placeholder="رمز عبور..." required autofocus><button type="submit">ورود</button></form></div></body></html>
    <?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت مخازن و فضای کاری AI</title>
    <style>
        :root { --primary: #2c3e50; --secondary: #34495e; --accent: #3498db; --danger: #e74c3c; --warning: #f39c12; --success: #2ecc71; --bg: #ecf0f1; --text: #333; }
        body { font-family: Tahoma, Arial, sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 20px; }
        .header { display: flex; justify-content: space-between; align-items: center; max-width: 1300px; margin: 0 auto 20px auto; }
        h1 { color: var(--primary); margin: 0; }
        .logout-btn { background: var(--danger); color: white; padding: 8px 15px; text-decoration: none; border-radius: 4px; font-size: 0.9em; }
        .dashboard-grid { display: grid; grid-template-columns: 1fr 2fr; gap: 20px; max-width: 1300px; margin: 0 auto; }
        .card { background: white; border-radius: 8px; padding: 20px; box-shadow: 0 4px 6px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .card-full { grid-column: 1 / -1; }
        .card-update { border-right: 4px solid var(--danger); background: #fef9f9; }
        h2 { color: var(--secondary); border-bottom: 2px solid var(--accent); padding-bottom: 10px; margin-top: 0; font-size: 1.2em; }
        .form-group { margin-bottom: 15px; } .form-group label { display: block; margin-bottom: 5px; font-weight: bold; font-size: 0.9em; } .form-group input, .form-group select { width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; font-family: Tahoma; }
        .btn { background: var(--accent); color: white; border: none; padding: 6px 12px; border-radius: 4px; cursor: pointer; font-family: Tahoma; font-size: 0.9em; text-decoration:none; }
        .btn-danger { background: var(--danger); } .btn-warning { background: var(--warning); color: #fff;} .btn-success { background: var(--success); }
        .repo-item { padding: 12px; border: 1px solid #eee; border-radius: 5px; margin-bottom: 10px; cursor: pointer; background: #fcfcfc; } .repo-item:hover { background: #f1f1f1; } .repo-title { font-weight: bold; color: var(--primary); } .repo-meta { font-size: 0.8em; color: #777; margin-top: 5px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.9em; } th, td { text-align: right; padding: 10px; border-bottom: 1px solid #eee; } th { background: var(--secondary); color: white; } tr:hover { background: #f9f9f9; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 12px; font-size: 0.8em; color: white; margin-right: 5px; } .bg-green { background: var(--success); } .bg-orange { background: var(--warning); }
        #alert-box { padding: 15px; border-radius: 5px; margin-bottom: 20px; display: none; text-align: center; font-weight: bold; max-width: 1300px; margin: 0 auto 20px auto; }
        .alert-error { background: #fadbd8; color: #c0392b; border: 1px solid var(--danger); } .alert-success { background: #d5f5e3; color: #27ae60; border: 1px solid var(--success); }
    </style>
</head>
<body>
    <div class="header"><h1>سیستم مدیریت مخازن (Repositories) و فضای کاری AI</h1><a href="?logout=true" class="logout-btn">خروج</a></div>
    <div id="alert-box"></div>

    <div class="dashboard-grid">
        <div>
            <!-- فرم آپدیت هسته سیستم -->
            <div class="card card-update">
                <h2>آپدیت هسته سیستم (System Updater)</h2>
                <form onsubmit="updateSystem(event)" style="display: flex; gap: 10px; align-items: flex-end;">
                    <div class="form-group" style="flex:2; margin-bottom:0;">
                        <label>بخش مورد نظر:</label>
                        <select name="target"><option value="api">API Core (mll.php)</option><option value="admin">Admin Panel (admin.php)</option></select>
                    </div>
                    <div class="form-group" style="flex:3; margin-bottom:0;"><label>فایل جدید (PHP):</label><input type="file" name="file" accept=".php" required></div>
                    <button type="submit" class="btn btn-danger" style="flex:1;">آپدیت</button>
                </form>
            </div>

            <div class="card">
                <h2>ثبت مخزن جدید (Repository)</h2>
                <form onsubmit="registerRepo(event)">
                    <div class="form-group"><label>عنوان مخزن (Title):</label><input type="text" name="title" required></div>
                    <div class="form-group"><label>شناسه (Key):</label><input type="text" name="repo_key" placeholder="مثال: app_core" required></div>
                    <div class="form-group"><label>نام پوشه (Folder):</label><input type="text" name="folder_name" placeholder="مثال: App_Core" required></div>
                    <div class="form-group"><label>نوع مخزن (Type):</label>
                        <select name="type"><option>پروژه مهندسی</option><option>نرم‌افزار / سورس کد</option><option>Skill / پلاگین</option><option>سایر</option></select>
                    </div>
                    <button type="submit" class="btn btn-success" style="width:100%;">ثبت و ایجاد مخزن</button>
                </form>
            </div>
            <div class="card"><h2>مخازن فعال</h2><div id="repos-list">در حال دریافت...</div></div>
        </div>

        <div>
            <div class="card">
                <h2>آپلود سند به مخزن (پشتیبانی از History)</h2>
                <form onsubmit="uploadFile(event)" style="display: flex; gap: 10px; align-items: flex-end;">
                    <div class="form-group" style="flex:2; margin-bottom:0;"><label>مسیر در هاست:</label><input type="text" id="upload-path" name="path" required dir="ltr"></div>
                    <div class="form-group" style="flex:2; margin-bottom:0;"><label>انتخاب فایل:</label><input type="file" name="file" required></div>
                    <button type="submit" class="btn btn-success" style="flex:1;">آپلود</button>
                </form>
            </div>
            <div class="card">
                <h2 id="log-title">آخرین تغییرات مخزن (Changelog)</h2>
                <pre id="repo-log" style="background:#f4f4f4; padding:15px; border-radius:5px; max-height:150px; overflow-y:auto; direction:ltr; text-align:left; font-family:monospace; font-size:13px;"></pre>
            </div>
            <div class="card">
                <h2 id="files-title">فایل‌های مخزن</h2>
                <div style="overflow-x: auto;">
                    <table>
                        <thead><tr><th>مسیر فایل</th><th>حجم</th><th>تغییر</th><th>وضعیت</th><th>عملیات</th></tr></thead>
                        <tbody id="files-list"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="card card-full">
            <h2>تابلوی وظایف بین‌مدلی (Tasks Queue)</h2>
            <div style="overflow-x: auto;">
                <table>
                    <thead><tr><th>شناسه تسک</th><th>مخزن</th><th>عنوان وظیفه</th><th>وضعیت</th><th>ایجاد کننده</th><th>انجام دهنده</th><th>نتیجه</th></tr></thead>
                    <tbody id="tasks-list"></tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        const API_URL = '<?php echo API_URL; ?>'; 
        const API_KEY = '<?php echo API_KEY; ?>'; 
        let currentFolderFilter = ''; 

        function showAlert(msg, isSuccess=true) {
            const b=document.getElementById('alert-box'); b.textContent=msg; b.className=isSuccess?'alert-success':'alert-error'; b.style.display='block'; setTimeout(()=>{b.style.display='none';},5000);
        }

        async function updateSystem(e) {
            e.preventDefault();
            if(!confirm("اخطار: با این کار کدهای هسته سیستم جایگزین می‌شوند (بک‌آپ گرفته خواهد شد). آیا مطمئن هستید؟")) return;
            const fd = new FormData(e.target); fd.append('key', API_KEY);
            const res = await fetch(`${API_URL}?action=update_system`, {method:'POST', body:fd});
            const data = await res.json();
            if(data.status==='success') { showAlert(data.message); e.target.reset(); setTimeout(() => location.reload(), 2000); } else showAlert(data.message, false);
        }

        async function loadRepos() {
            const res = await fetch(`${API_URL}?action=repos_status&key=${API_KEY}`);
            const data = await res.json();
            if (data.status === 'success') {
                const c = document.getElementById('repos-list');
                c.innerHTML = `<div class="repo-item" onclick="loadRepoDetails('all', {folder:'', title:'تمام فایل‌های سیستم', latest_changes:[]})"><div class="repo-title">📁 تمام فایل‌های سیستم</div></div>`;
                for (const [key, info] of Object.entries(data.repos)) {
                    const badge = info.metrics.has_mdl_or_readme === 'Yes' ? '<span class="badge bg-green">Readme/MDL</span>' : '<span class="badge bg-orange">بدون مستندات</span>';
                    c.innerHTML += `<div class="repo-item" onclick="loadRepoDetails('${key}', ${JSON.stringify(info).replace(/"/g, '&quot;')})">
                        <div class="repo-title">${info.title} (${info.type})</div><div class="repo-meta">Key: ${key} | Folder: ${info.folder}</div>
                        <div style="margin-top:8px;"><span class="badge" style="background:#7f8c8d">Files: ${info.metrics.total_files}</span>${badge}</div></div>`;
                }
            }
        }

        function loadRepoDetails(key, info) {
            currentFolderFilter = info.folder;
            document.getElementById('files-title').textContent = `فایل‌ها: ${info.title}`;
            document.getElementById('log-title').textContent = key==='all' ? 'لاگ سراسری' : `لاگ مخزن: ${info.title}`;
            document.getElementById('upload-path').value = info.folder ? info.folder+'/' : '';
            document.getElementById('repo-log').textContent = info.latest_changes.length ? info.latest_changes.join('\n') : 'لاگی نیست.';
            fetchFiles();
        }

        async function fetchFiles() {
            const tb = document.getElementById('files-list'); tb.innerHTML = '<tr><td colspan="5" align="center">در حال بارگذاری...</td></tr>';
            const res = await fetch(`${API_URL}?action=list&key=${API_KEY}`);
            const data = await res.json();
            if (data.status === 'success') {
                let files = currentFolderFilter ? data.files.filter(f=>f.path.startsWith(currentFolderFilter+'/')) : data.files;
                if (!files.length) { tb.innerHTML = '<tr><td colspan="5" align="center">فایلی یافت نشد.</td></tr>'; return; }
                tb.innerHTML = '';
                files.forEach(f => {
                    const url = `${API_URL}?action=download&path=${encodeURIComponent(f.path)}&key=${API_KEY}`;
                    const lck = f.is_locked ? '<span style="color:var(--danger);font-weight:bold;">🔒 قفل</span>' : '✅ آزاد';
                    const restoreBtn = f.has_backup ? `<button onclick="restoreFile('${f.path}')" class="btn btn-warning">بازیابی</button>` : '';
                    tb.innerHTML += `<tr><td dir="ltr" align="left">${f.path}</td><td>${(f.size/1024).toFixed(2)}</td><td dir="ltr">${f.modified}</td><td>${lck}</td>
                        <td><a href="${url}" target="_blank" class="btn">دانلود</a> ${restoreBtn} <button onclick="deleteFile('${f.path}')" class="btn btn-danger">حذف</button></td></tr>`;
                });
            }
        }

        async function loadTasks() {
            const tb = document.getElementById('tasks-list');
            const res = await fetch(`${API_URL}?action=get_tasks&key=${API_KEY}`);
            const data = await res.json();
            if (data.status === 'success') {
                if(!data.tasks.length) { tb.innerHTML = '<tr><td colspan="7" align="center">تسک ثبت نشده است.</td></tr>'; return; }
                tb.innerHTML = '';
                data.tasks.forEach(t => {
                    let st = t.status==='pending' ? '<span class="badge" style="background:#e74c3c">Pending</span>' : (t.status==='in_progress' ? '<span class="badge" style="background:#f39c12">Progress</span>' : '<span class="badge bg-green">Done</span>');
                    tb.innerHTML += `<tr><td dir="ltr">${t.id}</td><td>${t.repo_key}</td><td>${t.title}</td><td>${st}</td><td>${t.created_by||'-'}</td><td>${t.assigned_to||'-'}</td><td style="font-size:0.85em;">${t.result||'-'}</td></tr>`;
                });
            }
        }

        async function registerRepo(e) {
            e.preventDefault(); const fd = new FormData(e.target); fd.append('key', API_KEY);
            const res = await fetch(`${API_URL}?action=register_repo`, {method:'POST', body:fd});
            const data = await res.json(); if(data.status==='success') { showAlert(data.message); e.target.reset(); loadRepos(); } else showAlert(data.message, false);
        }

        async function uploadFile(e) {
            e.preventDefault(); const fd = new FormData(e.target); fd.append('key', API_KEY);
            const res = await fetch(`${API_URL}?action=upload`, {method:'POST', body:fd});
            const data = await res.json();
            if(data.status==='success') { showAlert(data.message); e.target.reset(); if(currentFolderFilter) document.getElementById('upload-path').value=currentFolderFilter+'/'; fetchFiles(); loadRepos(); } else showAlert(data.message, false);
        }

        async function deleteFile(path) {
            if(!confirm(`حذف فایل:\n${path}`)) return;
            const res = await fetch(`${API_URL}?action=delete&path=${encodeURIComponent(path)}&key=${API_KEY}`);
            const data = await res.json(); if(data.status==='success') { showAlert('حذف شد'); fetchFiles(); loadRepos(); } else showAlert(data.message, false);
        }

        async function restoreFile(path) {
            if(!confirm(`بازیابی نسخه پشتیبان باعث رونویسی می‌شود. مطمئن هستید؟`)) return;
            const res = await fetch(`${API_URL}?action=restore_version&path=${encodeURIComponent(path)}&key=${API_KEY}`);
            const data = await res.json(); if(data.status==='success') { showAlert(data.message); fetchFiles(); } else showAlert(data.message, false);
        }

        window.onload = () => { loadRepos(); fetchFiles(); loadTasks(); };
    </script>
</body>
</html>