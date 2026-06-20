<?php

namespace Convoro\Ext\Downloads;

use App\Support\ExtensionManager;
use App\Support\ExtPage;
use Convoro\Ext\Downloads\Models\DlCategory;
use Convoro\Ext\Downloads\Models\DlDownload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

/**
 * Downloads — a first-party Convoro extension: a downloads directory organised
 * into categories, where each download either links to a GitHub release / URL or
 * is an uploaded file (.zip/.exe/…). Files are stored privately and served
 * through a counted route. Managing is gated by the downloads.manage permission.
 */
class Extension extends ServiceProvider
{
    /** Extensions allowed for uploaded files (served as attachments, never executed). */
    private const ALLOWED_EXT = ['zip', 'exe', 'msi', 'dmg', 'pkg', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'pdf', 'jar', 'apk', 'deb', 'rpm', 'bin', 'iso', 'img', 'mp3', 'wav', 'epub', 'txt'];

    public function boot(): void
    {
        $this->registerRoutes();
    }

    /** Does the current user hold the downloads-management permission? */
    private static function canManage(): bool
    {
        return (bool) Auth::user()?->hasPermission('downloads.manage');
    }

    private function registerRoutes(): void
    {
        // --- Public browsing ------------------------------------------------
        Route::middleware('web')->get('/downloads', fn () => self::indexPage());
        Route::middleware('web')->get('/downloads/manage', function () {
            abort_unless(self::canManage(), 403);

            return self::managePage();
        });

        // Counted download: stream the file (attachment) or redirect to the link.
        Route::middleware('web')->get('/downloads/{slug}/get', function (string $slug) {
            $d = DlDownload::where('slug', $slug)->first();
            abort_unless($d, 404);
            $d->increment('download_count');

            if ($d->type === 'file' && $d->file_path) {
                abort_unless(Storage::disk('local')->exists($d->file_path), 404);

                return response()->download(
                    Storage::disk('local')->path($d->file_path),
                    $d->file_name ?: ($d->slug.'.bin')
                );
            }
            abort_unless($d->external_url, 404);

            return redirect()->away($d->external_url);
        });

        Route::middleware('web')->get('/downloads/{slug}', function (string $slug) {
            $d = DlDownload::where('slug', $slug)->first();
            abort_unless($d, 404);

            return self::detailPage($d);
        });

        // --- Manager API (downloads.manage) ---------------------------------
        Route::middleware(['web', 'auth'])->group(function () {
            // Upload a file → store privately, return its handle for the create call.
            Route::post('/api/ext/dl/upload', function (Request $request) {
                abort_unless(self::canManage(), 403);
                $maxMb = (int) ExtensionManager::setting('convoro-downloads', 'max_upload_mb', 128);
                $request->validate(['file' => ['required', 'file', 'max:'.($maxMb * 1024)]]);

                $file = $request->file('file');
                $ext = strtolower($file->getClientOriginalExtension());
                abort_unless(in_array($ext, self::ALLOWED_EXT, true), 422, 'That file type is not allowed.');

                $path = $file->storeAs('dl', Str::random(28).'.'.$ext, 'local');

                return response()->json([
                    'path' => $path,
                    'name' => $file->getClientOriginalName(),
                    'size' => $file->getSize(),
                ]);
            });

            Route::post('/api/ext/dl/categories', function (Request $request) {
                abort_unless(self::canManage(), 403);
                $data = $request->validate([
                    'name' => 'required|string|max:120',
                    'description' => 'nullable|string|max:1000',
                ]);
                $c = DlCategory::create([
                    'name' => $data['name'],
                    'slug' => self::uniqueSlug(DlCategory::class, $data['name']),
                    'description' => $data['description'] ?? null,
                    'position' => (int) DlCategory::max('position') + 1,
                ]);

                return response()->json(['ok' => true, 'id' => $c->id]);
            });

            Route::post('/api/ext/dl/categories/{category}/delete', function (int $category) {
                abort_unless(self::canManage(), 403);
                DlDownload::where('category_id', $category)->update(['category_id' => null]);
                DlCategory::where('id', $category)->delete();

                return response()->json(['ok' => true]);
            });

            Route::post('/api/ext/dl/downloads', function (Request $request) {
                abort_unless(self::canManage(), 403);
                $data = $request->validate([
                    'title' => 'required|string|max:160',
                    'description' => 'nullable|string|max:8000',
                    'category_id' => 'nullable|integer',
                    'version' => 'nullable|string|max:60',
                    'image' => 'nullable|string|max:500',
                    'source' => 'required|string|max:1024',   // owner/repo, a URL, or an upload path
                    'file_name' => 'nullable|string|max:255',
                    'file_size' => 'nullable|integer',
                ]);

                $fields = [
                    'user_id' => Auth::id(),
                    'title' => $data['title'],
                    'slug' => self::uniqueSlug(DlDownload::class, $data['title']),
                    'description' => $data['description'] ?? null,
                    'category_id' => $data['category_id'] ?: null,
                    'version' => $data['version'] ?? null,
                    'image' => self::safeImage($data['image'] ?? null),
                ];

                // An uploaded file (the upload route stores under "dl/…").
                if (str_starts_with($data['source'], 'dl/') && Storage::disk('local')->exists($data['source'])) {
                    $fields += [
                        'type' => 'file',
                        'file_path' => $data['source'],
                        'file_name' => $data['file_name'] ?? basename($data['source']),
                        'file_size' => $data['file_size'] ?? Storage::disk('local')->size($data['source']),
                    ];
                } else {
                    $link = self::resolveSource($data['source']);
                    abort_unless($link, 422, 'Enter a GitHub repo (owner/repo), a URL, or upload a file.');
                    $fields += [
                        'type' => 'link',
                        'repo' => $link['repo'],
                        'external_url' => $link['url'],
                        'version' => $fields['version'] ?: $link['version'],
                    ];
                }

                $d = DlDownload::create($fields);

                return response()->json(['ok' => true, 'slug' => $d->slug]);
            });

            Route::post('/api/ext/dl/downloads/{download}/delete', function (int $download) {
                abort_unless(self::canManage(), 403);
                $d = DlDownload::find($download);
                if ($d) {
                    if ($d->file_path) {
                        Storage::disk('local')->delete($d->file_path);
                    }
                    $d->delete();
                }

                return response()->json(['ok' => true]);
            });
        });
    }

    /** Resolve a "source": owner/repo → latest GitHub release asset; a URL → itself. */
    private static function resolveSource(string $input): ?array
    {
        $input = trim($input);
        if (preg_match('#^https?://#i', $input)) {
            return ['url' => $input, 'repo' => null, 'version' => null];
        }
        if (preg_match('#^([\w.-]+/[\w.-]+)$#', $input, $m)) {
            $repo = $m[1];
            try {
                $res = Http::timeout(8)->acceptJson()
                    ->withHeaders(['User-Agent' => 'Convoro-Downloads'])
                    ->get("https://api.github.com/repos/{$repo}/releases/latest");
                if ($res->ok()) {
                    $rel = $res->json();
                    $asset = $rel['assets'][0]['browser_download_url'] ?? ($rel['zipball_url'] ?? null);
                    if ($asset) {
                        return ['url' => $asset, 'repo' => $repo, 'version' => $rel['tag_name'] ?? null];
                    }
                }
            } catch (\Throwable) {
                // fall through to the default-branch zipball
            }

            return ['url' => "https://api.github.com/repos/{$repo}/zipball", 'repo' => $repo, 'version' => null];
        }

        return null;
    }

    private static function safeImage(?string $v): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        $origin = rtrim(url('/'), '/');

        return (str_starts_with($v, '/') || str_starts_with($v, $origin)) ? mb_substr($v, 0, 500) : null;
    }

    private static function uniqueSlug(string $model, string $name): string
    {
        $base = Str::slug($name) ?: 'item';
        $slug = $base;
        $n = 2;
        while ($model::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES);
    }

    // -- Pages ---------------------------------------------------------------

    private static function indexPage()
    {
        $e = fn ($v) => self::e($v);
        $cats = DlCategory::orderBy('position')->orderBy('name')->get();
        $downloads = DlDownload::orderByDesc('created_at')->get()->groupBy('category_id');
        $total = DlDownload::count();
        $manage = self::canManage()
            ? '<a class="dl-btn dl-ok" href="/downloads/manage">Manage downloads</a>' : '';

        $card = function (DlDownload $d) use ($e) {
            $meta = $d->version ? 'v'.$e(ltrim($d->version, 'vV')) : ($d->sizeLabel() ? $e($d->sizeLabel()) : '');
            $sub = trim(($meta ? $meta.' · ' : '').number_format($d->download_count).' downloads', ' ·');

            return '<a class="dl-card" href="/downloads/'.$e($d->slug).'">'
                .'<div class="dl-card-ico">'.($d->type === 'file' ? '📦' : '🔗').'</div>'
                .'<div class="dl-card-meta"><div class="dl-card-title">'.$e($d->title).'</div>'
                .'<div class="dl-card-sub">'.$sub.'</div></div></a>';
        };

        $sections = '';
        foreach ($cats as $cat) {
            $items = ($downloads[$cat->id] ?? collect())->map($card)->implode('');
            $sections .= '<section class="dl-sec"><h2 class="dl-h2">'.$e($cat->name).'</h2>'
                .($cat->description ? '<p class="dl-muted">'.$e($cat->description).'</p>' : '')
                .'<div class="dl-grid">'.($items ?: '<p class="dl-muted">Nothing here yet.</p>').'</div></section>';
        }
        // Uncategorised
        $loose = ($downloads[null] ?? ($downloads[''] ?? collect()))->map($card)->implode('');
        if ($loose !== '') {
            $sections .= '<section class="dl-sec"><h2 class="dl-h2">Other</h2><div class="dl-grid">'.$loose.'</div></section>';
        }
        if ($sections === '') {
            $sections = '<div class="dl-blank"><div class="dl-blank-ico">📂</div><p class="dl-muted">No downloads yet.</p></div>';
        }

        $body = <<<HTML
        <div class="dl-wrap">
          <div class="dl-hero">
            <div><div class="dl-eyebrow">📥 Downloads</div><h1 class="dl-title">Downloads</h1>
            <div class="dl-muted">{$total} file(s) available.</div></div>
            <div class="dl-actions">{$manage}</div>
          </div>
          {$sections}
        </div>
        HTML;

        return ExtPage::render('Downloads', $body, self::css());
    }

    private static function detailPage(DlDownload $d)
    {
        $e = fn ($v) => self::e($v);
        $cat = $d->category;
        $crumb = $cat ? '<a href="/downloads" class="dl-back">← Downloads</a> · '.$e($cat->name) : '<a href="/downloads" class="dl-back">← Downloads</a>';
        $desc = $d->description ? '<div class="dl-desc">'.nl2br($e($d->description)).'</div>' : '';
        $rows = '';
        if ($d->version) {
            $rows .= '<div class="dl-row"><dt>Version</dt><dd>'.$e($d->version).'</dd></div>';
        }
        if ($d->type === 'file' && $d->sizeLabel()) {
            $rows .= '<div class="dl-row"><dt>Size</dt><dd>'.$e($d->sizeLabel()).'</dd></div>';
        }
        if ($d->repo) {
            $rows .= '<div class="dl-row"><dt>Source</dt><dd><a href="https://github.com/'.$e($d->repo).'" target="_blank" rel="noopener">'.$e($d->repo).'</a></dd></div>';
        }
        $rows .= '<div class="dl-row"><dt>Downloads</dt><dd>'.number_format($d->download_count).'</dd></div>';
        $btn = $d->type === 'file' ? 'Download' : 'Get it';

        $manage = self::canManage()
            ? '<button class="dl-btn dl-del" data-del="'.$d->id.'">Delete</button>' : '';

        $body = <<<HTML
        <div class="dl-detail">
          <div class="dl-crumb">{$crumb}</div>
          <h1 class="dl-d-title">{$e($d->title)}</h1>
          {$desc}
          <dl class="dl-info">{$rows}</dl>
          <div class="dl-getrow">
            <a class="dl-btn dl-ok dl-get" href="/downloads/{$e($d->slug)}/get">⬇ {$btn}</a>
            {$manage}
          </div>
        </div>
        HTML;

        $js = <<<'JS'
        document.querySelectorAll('[data-del]').forEach(function (b) {
          b.addEventListener('click', function () {
            if (!confirm('Delete this download?')) return;
            fetch('/api/ext/dl/downloads/' + b.getAttribute('data-del') + '/delete', { method: 'POST', headers: H, credentials: 'same-origin' })
              .then(function (r) { if (r.ok) location.href = '/downloads'; });
          });
        });
        JS;

        return ExtPage::render($d->title, $body, self::css(), $js);
    }

    private static function managePage()
    {
        $e = fn ($v) => self::e($v);
        $cats = DlCategory::orderBy('position')->orderBy('name')->get();
        $catOptions = '<option value="">— No category —</option>'
            .$cats->map(fn ($c) => '<option value="'.$c->id.'">'.$e($c->name).'</option>')->implode('');
        $catList = $cats->map(fn ($c) => '<div class="dl-srow" data-cat="'.$c->id.'"><span>'.$e($c->name).'</span>'
            .'<button class="dl-x" data-delcat="'.$c->id.'">×</button></div>')->implode('') ?: '<p class="dl-muted">No categories yet.</p>';

        $downloads = DlDownload::orderByDesc('created_at')->get()->map(fn ($d) => '<div class="dl-srow">'
            .'<span>'.($d->type === 'file' ? '📦' : '🔗').' '.$e($d->title).' <span class="dl-muted">'.number_format($d->download_count).' dl</span></span>'
            .'<button class="dl-x" data-deldl="'.$d->id.'">×</button></div>')->implode('') ?: '<p class="dl-muted">No downloads yet.</p>';

        $body = <<<HTML
        <div class="dl-manage">
          <h1 class="dl-title">Manage downloads</h1>

          <section class="dl-sec">
            <h2 class="dl-h2">Add a download</h2>
            <form id="dl-form" class="dl-form">
              <label class="dl-l">Title<input name="title" required></label>
              <label class="dl-l">Category<select name="category_id">{$catOptions}</select></label>
              <label class="dl-l">Description<textarea name="description" rows="3"></textarea></label>
              <label class="dl-l">Version (optional)<input name="version" placeholder="e.g. 1.2.0"></label>
              <div class="dl-source">
                <div class="dl-tabs"><button type="button" class="dl-tab on" data-tab="link">GitHub / link</button><button type="button" class="dl-tab" data-tab="file">Upload a file</button></div>
                <div class="dl-pane" data-pane="link"><label class="dl-l">GitHub repo or URL<input name="source" placeholder="owner/repo or https://…"></label></div>
                <div class="dl-pane" data-pane="file" style="display:none">
                  <input type="file" id="dl-file" class="dl-file">
                  <div id="dl-file-status" class="dl-muted"></div>
                </div>
              </div>
              <div class="dl-cf-foot"><button type="submit" class="dl-btn dl-ok">Add download</button><span id="dl-msg" class="dl-muted"></span></div>
            </form>
          </section>

          <section class="dl-sec">
            <h2 class="dl-h2">Categories</h2>
            <div id="dl-cats">{$catList}</div>
            <form id="dl-catform" class="dl-catform">
              <input name="name" placeholder="New category name" required>
              <button type="submit" class="dl-btn">Add category</button>
            </form>
          </section>

          <section class="dl-sec">
            <h2 class="dl-h2">All downloads</h2>
            <div id="dl-list">{$downloads}</div>
          </section>
        </div>
        HTML;

        $js = <<<'JS'
        var form = document.getElementById('dl-form');
        var upload = { path: '', name: '', size: 0 };

        document.querySelectorAll('.dl-tab').forEach(function (t) {
          t.addEventListener('click', function () {
            document.querySelectorAll('.dl-tab').forEach(function (x) { x.classList.remove('on'); });
            t.classList.add('on');
            var tab = t.getAttribute('data-tab');
            document.querySelectorAll('.dl-pane').forEach(function (p) { p.style.display = p.getAttribute('data-pane') === tab ? '' : 'none'; });
          });
        });

        var fileInput = document.getElementById('dl-file');
        fileInput && fileInput.addEventListener('change', function () {
          var f = fileInput.files && fileInput.files[0]; if (!f) return;
          var st = document.getElementById('dl-file-status'); st.textContent = 'Uploading ' + f.name + '…';
          var fd = new FormData(); fd.append('file', f);
          fetch('/api/ext/dl/upload', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, credentials: 'same-origin', body: fd })
            .then(function (r) { return r.ok ? r.json() : r.json().then(function (d) { throw new Error(d.message || 'Upload failed'); }); })
            .then(function (d) { upload = d; st.textContent = 'Ready: ' + d.name; })
            .catch(function (err) { st.textContent = err.message || 'Upload failed.'; });
        });

        form.addEventListener('submit', function (ev) {
          ev.preventDefault();
          var msg = document.getElementById('dl-msg');
          function v(n) { var el = form.querySelector('[name="' + n + '"]'); return el ? el.value.trim() : ''; }
          var activeTab = document.querySelector('.dl-tab.on').getAttribute('data-tab');
          var payload = { title: v('title'), category_id: v('category_id') || null, description: v('description'), version: v('version') };
          if (activeTab === 'file') {
            if (!upload.path) { msg.textContent = 'Upload a file first.'; return; }
            payload.source = upload.path; payload.file_name = upload.name; payload.file_size = upload.size;
          } else {
            payload.source = v('source');
            if (!payload.source) { msg.textContent = 'Enter a GitHub repo or URL.'; return; }
          }
          if (!payload.title) { msg.textContent = 'Title is required.'; return; }
          msg.textContent = 'Saving…';
          fetch('/api/ext/dl/downloads', { method: 'POST', headers: H, credentials: 'same-origin', body: JSON.stringify(payload) })
            .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
            .then(function (res) { if (res.ok) location.reload(); else msg.textContent = (res.d && res.d.message) || 'Could not save.'; })
            .catch(function () { msg.textContent = 'Could not save.'; });
        });

        document.getElementById('dl-catform').addEventListener('submit', function (ev) {
          ev.preventDefault();
          var name = this.querySelector('[name="name"]').value.trim(); if (!name) return;
          fetch('/api/ext/dl/categories', { method: 'POST', headers: H, credentials: 'same-origin', body: JSON.stringify({ name: name }) })
            .then(function (r) { if (r.ok) location.reload(); });
        });

        document.getElementById('dl-cats').addEventListener('click', function (ev) {
          var b = ev.target.closest('[data-delcat]'); if (!b) return;
          if (!confirm('Delete this category? Its downloads become uncategorised.')) return;
          fetch('/api/ext/dl/categories/' + b.getAttribute('data-delcat') + '/delete', { method: 'POST', headers: H, credentials: 'same-origin' })
            .then(function (r) { if (r.ok) location.reload(); });
        });
        document.getElementById('dl-list').addEventListener('click', function (ev) {
          var b = ev.target.closest('[data-deldl]'); if (!b) return;
          if (!confirm('Delete this download?')) return;
          fetch('/api/ext/dl/downloads/' + b.getAttribute('data-deldl') + '/delete', { method: 'POST', headers: H, credentials: 'same-origin' })
            .then(function (r) { if (r.ok) location.reload(); });
        });
        JS;

        return ExtPage::render('Manage downloads', $body, self::css(), $js);
    }

    /** Shared page CSS (theme-token based). */
    private static function css(): string
    {
        return <<<CSS
        .dl-wrap,.dl-detail,.dl-manage{max-width:900px;margin:0 auto;padding:24px 16px 48px}
        .dl-hero{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;padding:24px 26px;margin-bottom:20px;
          border-radius:20px;border:1px solid rgb(var(--c-border));
          background:radial-gradient(120% 140% at 0% 0%,rgba(91,91,214,.16),transparent 55%),rgb(var(--c-surface))}
        .dl-eyebrow{font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:rgb(var(--c-primary));margin-bottom:6px}
        .dl-title{font-size:30px;font-weight:800;letter-spacing:-.02em;margin:0;color:rgb(var(--c-text))}
        .dl-muted{color:rgb(var(--c-muted));font-size:14px}
        .dl-sec{margin-bottom:26px}
        .dl-h2{font-size:17px;font-weight:700;margin:0 0 12px;color:rgb(var(--c-text))}
        .dl-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px}
        .dl-card{display:flex;align-items:center;gap:14px;padding:14px 16px;border:1px solid rgb(var(--c-border));
          border-radius:14px;background:rgb(var(--c-surface));text-decoration:none;transition:transform .15s,border-color .15s,box-shadow .15s}
        .dl-card:hover{transform:translateY(-3px);border-color:rgb(var(--c-primary));box-shadow:0 12px 28px -16px rgba(0,0,0,.4)}
        .dl-card-ico{font-size:24px;flex-shrink:0}
        .dl-card-title{font-weight:700;color:rgb(var(--c-text))}
        .dl-card-sub{font-size:12px;color:rgb(var(--c-muted));margin-top:2px}
        .dl-btn{display:inline-flex;align-items:center;gap:6px;font:inherit;font-size:14px;font-weight:600;padding:9px 16px;border-radius:999px;
          border:1px solid rgb(var(--c-border));background:rgb(var(--c-surface));color:rgb(var(--c-text));cursor:pointer;text-decoration:none}
        .dl-ok{background:rgb(var(--c-primary));border-color:rgb(var(--c-primary));color:#fff}
        .dl-del:hover,.dl-x:hover{border-color:#dc2626;color:#dc2626}
        .dl-actions{flex-shrink:0}
        .dl-blank{text-align:center;padding:56px 16px}.dl-blank-ico{font-size:46px;opacity:.5;margin-bottom:8px}
        .dl-crumb{margin-bottom:10px}.dl-back{color:rgb(var(--c-primary));text-decoration:none;font-size:14px;font-weight:600}
        .dl-d-title{font-size:28px;font-weight:800;margin:0 0 12px;color:rgb(var(--c-text))}
        .dl-desc{color:rgb(var(--c-text-2));line-height:1.7;margin-bottom:20px}
        .dl-info{margin:0 0 20px;border:1px solid rgb(var(--c-border));border-radius:12px;overflow:hidden}
        .dl-row{display:flex;border-top:1px solid rgb(var(--c-border))}.dl-row:first-child{border-top:none}
        .dl-row dt{width:140px;flex-shrink:0;padding:10px 16px;font-weight:600;color:rgb(var(--c-text-2));background:rgb(var(--c-surface-2))}
        .dl-row dd{margin:0;padding:10px 16px;color:rgb(var(--c-text))}
        .dl-row a{color:rgb(var(--c-primary));text-decoration:none}
        .dl-getrow{display:flex;align-items:center;gap:10px}
        .dl-get{font-size:15px;padding:11px 22px}
        .dl-form,.dl-catform{border:1px solid rgb(var(--c-border));border-radius:14px;background:rgb(var(--c-surface));padding:18px}
        .dl-catform{display:flex;gap:8px;margin-top:10px;align-items:center}
        .dl-l{display:block;font-size:13px;font-weight:600;color:rgb(var(--c-text-2));margin-bottom:12px}
        .dl-l input,.dl-l textarea,.dl-l select,.dl-catform input{display:block;width:100%;margin-top:5px;font:inherit;font-size:14px;font-weight:400;
          padding:9px 11px;border-radius:8px;border:1px solid rgb(var(--c-border));background:rgb(var(--c-appbg,var(--c-surface)));color:rgb(var(--c-text))}
        .dl-catform input{margin-top:0}
        .dl-source{margin:6px 0 14px;border-top:1px dashed rgb(var(--c-border));padding-top:12px}
        .dl-tabs{display:flex;gap:6px;margin-bottom:12px}
        .dl-tab{font:inherit;font-size:13px;font-weight:600;padding:6px 12px;border-radius:999px;border:1px solid rgb(var(--c-border));
          background:rgb(var(--c-surface));color:rgb(var(--c-text-2));cursor:pointer}
        .dl-tab.on{background:rgb(var(--c-primary));border-color:rgb(var(--c-primary));color:#fff}
        .dl-cf-foot{display:flex;align-items:center;gap:12px;margin-top:6px}
        .dl-srow{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 14px;border:1px solid rgb(var(--c-border));
          border-radius:10px;background:rgb(var(--c-surface));margin-bottom:6px;color:rgb(var(--c-text))}
        .dl-x{border:none;background:none;font-size:18px;color:rgb(var(--c-muted));cursor:pointer;line-height:1}
        CSS;
    }
}
