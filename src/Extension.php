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

    /** Preset category icons (emoji) the manager can choose from. */
    private const ICONS = ['📁', '🛠️', '🎨', '🎮', '🧩', '📦', '⚙️', '🎵', '🎬', '📚', '💾', '🔌', '🧰', '🌐', '⭐', '🚀', '🎯', '🖼️', '📱', '🔧'];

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
                    'icon' => 'nullable|string|max:2048',
                ]);
                $c = DlCategory::create([
                    'name' => $data['name'],
                    'slug' => self::uniqueSlug(DlCategory::class, $data['name']),
                    'description' => $data['description'] ?? null,
                    'icon' => self::safeIcon($data['icon'] ?? null),
                    'position' => (int) DlCategory::max('position') + 1,
                ]);

                return response()->json(['ok' => true, 'id' => $c->id]);
            });

            // Edit a category (rename / change its icon).
            Route::post('/api/ext/dl/categories/{category}', function (Request $request, int $category) {
                abort_unless(self::canManage(), 403);
                $c = DlCategory::find($category);
                abort_unless($c, 404);
                $data = $request->validate([
                    'name' => 'nullable|string|max:120',
                    'icon' => 'nullable|string|max:2048',
                ]);
                if (filled($data['name'] ?? null)) {
                    $c->name = $data['name'];
                }
                if ($request->has('icon')) {
                    $c->icon = self::safeIcon($data['icon'] ?? null);
                }
                $c->save();

                return response()->json(['ok' => true]);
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
                    'screenshots' => 'nullable|array|max:12',
                    'screenshots.*' => 'string|max:500',
                ]);

                $shots = collect($data['screenshots'] ?? [])->map(fn ($u) => self::safeImage($u))->filter()->values()->all();

                $fields = [
                    'user_id' => Auth::id(),
                    'title' => $data['title'],
                    'slug' => self::uniqueSlug(DlDownload::class, $data['title']),
                    'description' => $data['description'] ?? null,
                    'category_id' => $data['category_id'] ?: null,
                    'version' => $data['version'] ?? null,
                    'image' => self::safeImage($data['image'] ?? null),
                    'screenshots' => $shots ?: null,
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

            Route::post('/api/ext/dl/settings', function (Request $request) {
                abort_unless(self::canManage(), 403);
                $mb = max(1, min(2048, (int) $request->input('max_upload_mb', 128)));
                \App\Support\Settings::set(ExtensionManager::settingKey('convoro-downloads', 'max_upload_mb'), $mb);

                return response()->json(['ok' => true, 'max_upload_mb' => $mb]);
            });
        });
    }

    /** A file-type glyph for a download. */
    private static function iconFor(DlDownload $d): string
    {
        if ($d->type === 'link') {
            return '🔗';
        }
        $ext = strtolower(pathinfo($d->file_name ?? $d->file_path ?? '', PATHINFO_EXTENSION));

        return match (true) {
            in_array($ext, ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2'], true) => '📦',
            in_array($ext, ['exe', 'msi', 'bin'], true) => '⚙️',
            in_array($ext, ['dmg', 'pkg'], true) => '🍎',
            $ext === 'apk' => '🤖',
            in_array($ext, ['deb', 'rpm'], true) => '🐧',
            $ext === 'pdf' => '📄',
            in_array($ext, ['mp3', 'wav'], true) => '🎵',
            in_array($ext, ['iso', 'img'], true) => '💿',
            in_array($ext, ['epub', 'txt'], true) => '📑',
            default => '📁',
        };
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
        // Already a relative path — same-origin by definition.
        if (str_starts_with($v, '/')) {
            return mb_substr($v, 0, 2048);
        }
        // Absolute URL: accept only if it points at this site, and store it as a
        // relative path so http/https (e.g. behind TLS-terminating Herd) both work.
        $host = parse_url($v, PHP_URL_HOST);
        if ($host && strcasecmp($host, request()->getHost()) === 0) {
            $path = parse_url($v, PHP_URL_PATH) ?: '/';
            $q = parse_url($v, PHP_URL_QUERY);

            return mb_substr($path.($q ? '?'.$q : ''), 0, 2048);
        }

        return null;
    }

    /** A preset emoji, or a same-origin uploaded image URL. */
    private static function safeIcon(?string $v): ?string
    {
        $v = trim((string) $v);
        if (in_array($v, self::ICONS, true)) {
            return $v;
        }

        return self::safeImage($v); // a custom uploaded icon (same-origin only)
    }

    /** Render a category icon — an <img> for a custom upload, else the emoji. */
    private static function catIcon(?string $icon): string
    {
        $icon = $icon ?: '📁';
        if (str_starts_with($icon, '/') || preg_match('#^https?://#i', $icon)) {
            return '<img class="dl-cat-img" src="'.self::e($icon).'" alt="">';
        }

        return self::e($icon);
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
        $grouped = DlDownload::orderByDesc('download_count')->orderByDesc('created_at')->get()->groupBy('category_id');
        $total = DlDownload::count();
        $totalDl = (int) DlDownload::sum('download_count');
        $manage = self::canManage()
            ? '<a class="dl-btn dl-ok" href="/downloads/manage">⚙ Manage</a>' : '';

        $card = function (DlDownload $d) use ($e) {
            $chips = '';
            if ($d->version) {
                $chips .= '<span class="dl-chip">v'.$e(ltrim($d->version, 'vV')).'</span>';
            }
            if ($d->type === 'file' && $d->sizeLabel()) {
                $chips .= '<span class="dl-chip">'.$e($d->sizeLabel()).'</span>';
            }
            if ($d->type === 'link') {
                $chips .= '<span class="dl-chip dl-chip-link">External</span>';
            }
            $hay = $e(Str::lower($d->title.' '.$d->excerpt(160).' '.$d->version.' '.$d->repo));
            $cover = $d->cover();
            $coverHtml = $cover
                ? '<div class="dl-cover" style="background-image:url(\''.$e($cover).'\')"></div>'
                : '<div class="dl-cover dl-cover-blank"></div>';
            $excerpt = $d->excerpt(120);
            $descHtml = $excerpt ? '<p class="dl-card-desc">'.$e($excerpt).'</p>' : '';

            return '<a class="dl-card" href="/downloads/'.$e($d->slug).'" data-hay="'.$hay.'">'
                .$coverHtml
                .'<div class="dl-card-pad">'
                .'<div class="dl-card-title">'.$e($d->title).'</div>'
                .$descHtml
                .'<div class="dl-card-foot"><div class="dl-card-chips">'.$chips.'</div>'
                .'<div class="dl-card-dl"><span class="dl-dl-n">'.number_format($d->download_count).'</span> <span class="dl-dl-l">dl</span></div></div>'
                .'</div></a>';
        };

        $sections = '';
        $render = function ($title, $count, $desc, $items, $iconHtml = '') use ($e) {
            return '<section class="dl-sec"><div class="dl-sec-head"><h2 class="dl-h2">'
                .($iconHtml ? '<span class="dl-sec-ico">'.$iconHtml.'</span>' : '').$e($title)
                .'</h2><span class="dl-count">'.$count.'</span></div>'
                .($desc ? '<p class="dl-muted dl-sec-desc">'.$e($desc).'</p>' : '')
                .'<div class="dl-grid">'.$items.'</div></section>';
        };
        foreach ($cats as $cat) {
            $items = ($grouped[$cat->id] ?? collect());
            if ($items->isEmpty()) {
                continue;
            }
            $sections .= $render($cat->name, $items->count(), $cat->description, $items->map($card)->implode(''), $cat->icon ? self::catIcon($cat->icon) : '');
        }
        $loose = ($grouped[null] ?? collect());
        if ($loose->isNotEmpty()) {
            $sections .= $render('Other', $loose->count(), null, $loose->map($card)->implode(''));
        }
        if ($sections === '') {
            $sections = '<div class="dl-blank"><div class="dl-blank-ico">📂</div><div class="dl-blank-t">No downloads yet</div>'
                .'<p class="dl-muted">'.(self::canManage() ? 'Add your first from the Manage page.' : 'Check back soon.').'</p></div>';
        }
        $search = $total > 4
            ? '<div class="dl-tools"><span class="dl-search-ico">🔍</span><input id="dl-search" class="dl-search" type="search" placeholder="Search downloads…" autocomplete="off"></div>'
            : '';

        $body = <<<HTML
        <div class="dl-wrap">
          <div class="dl-hero">
            <div class="dl-hero-text">
              <div class="dl-eyebrow">📥 Downloads</div>
              <h1 class="dl-title">Downloads</h1>
              <div class="dl-hero-sub">{$total} file(s) · {$totalDl} downloads</div>
            </div>
            <div class="dl-actions">{$manage}</div>
          </div>
          {$search}
          <div id="dl-results">{$sections}</div>
          <p class="dl-muted dl-empty" id="dl-empty" style="display:none;text-align:center;padding:40px">Nothing matches your search.</p>
        </div>
        HTML;

        $js = <<<'JS'
        var s = document.getElementById('dl-search');
        if (s) {
          var cards = Array.prototype.slice.call(document.querySelectorAll('.dl-card'));
          s.addEventListener('input', function () {
            var q = s.value.trim().toLowerCase(); var shown = 0;
            cards.forEach(function (c) { var hit = !q || (c.getAttribute('data-hay') || '').indexOf(q) >= 0; c.style.display = hit ? '' : 'none'; if (hit) shown++; });
            document.querySelectorAll('.dl-sec').forEach(function (sec) {
              var any = sec.querySelector('.dl-card:not([style*="display: none"])'); sec.style.display = (q && !any) ? 'none' : '';
            });
            document.getElementById('dl-empty').style.display = shown ? 'none' : '';
          });
        }
        JS;

        return ExtPage::render('Downloads', $body, self::css(), $js);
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

        $tags = '';
        if ($d->version) {
            $tags .= '<span class="dl-chip">v'.$e(ltrim($d->version, 'vV')).'</span>';
        }
        if ($d->type === 'file' && $d->sizeLabel()) {
            $tags .= '<span class="dl-chip">'.$e($d->sizeLabel()).'</span>';
        }
        if ($cat) {
            $tags .= '<span class="dl-chip">'.$e($cat->name).'</span>';
        }
        $gallery = '';
        if (is_array($d->screenshots) && $d->screenshots) {
            $imgs = collect($d->screenshots)->map(fn ($u) => '<a class="dl-shot" href="'.$e($u).'" target="_blank" rel="noopener" style="background-image:url(\''.$e($u).'\')"></a>')->implode('');
            $gallery = '<div class="dl-gallery-wrap"><h2 class="dl-h2 dl-gallery-h">Screenshots</h2><div class="dl-gallery">'.$imgs.'</div></div>';
        }

        $body = <<<HTML
        <div class="dl-detail">
          <div class="dl-crumb">{$crumb}</div>
          <div class="dl-d-head">
            <h1 class="dl-d-title">{$e($d->title)}</h1>
            <div class="dl-card-chips">{$tags}</div>
          </div>
          <div class="dl-getrow">
            <a class="dl-btn dl-ok dl-get" href="/downloads/{$e($d->slug)}/get">⬇&nbsp; {$btn}</a>
            <span class="dl-muted dl-getcount">{$d->download_count} downloads</span>
            {$manage}
          </div>
          {$desc}
          {$gallery}
          <dl class="dl-info">{$rows}</dl>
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
        $embedded = (bool) request()->boolean('embed');
        $cats = DlCategory::orderBy('position')->orderBy('name')->get();
        $counts = DlDownload::selectRaw('category_id, count(*) c')->groupBy('category_id')->pluck('c', 'category_id');
        $maxMb = (int) ExtensionManager::setting('convoro-downloads', 'max_upload_mb', 128);

        $isImg = fn ($i) => $i && (str_starts_with($i, '/') || preg_match('#^https?://#i', $i));
        $catOptions = '<option value="">— No category —</option>'
            .$cats->map(fn ($c) => '<option value="'.$c->id.'">'.(($c->icon && ! $isImg($c->icon)) ? $e($c->icon).' ' : '').$e($c->name).'</option>')->implode('');
        $uploadTile = fn ($t) => '<button type="button" class="dl-iconopt dl-iconup" data-upload="'.$t.'" title="Upload a custom icon">⬆</button>';
        $editIconOpts = function ($id, $cur) use ($e, $isImg, $uploadTile) {
            $out = $isImg($cur) ? '<span class="dl-iconopt on" style="background-image:url(\''.$e($cur).'\')"></span>' : '';
            $out .= collect(self::ICONS)->map(fn ($i) => '<button type="button" class="dl-iconopt'.((! $isImg($cur) && $cur === $i) ? ' on' : '').'" data-seticon="'.$id.'" data-icon="'.$e($i).'">'.$e($i).'</button>')->implode('');

            return $out.$uploadTile($id);
        };
        $newIconOpts = collect(self::ICONS)->map(fn ($i) => '<button type="button" class="dl-iconopt'.($i === '📁' ? ' on' : '').'" data-icon="'.$e($i).'">'.$e($i).'</button>')->implode('').$uploadTile('new');
        $catList = $cats->map(fn ($c) => '<div class="dl-srow">'
            .'<span class="dl-srow-name"><button type="button" class="dl-cat-ico" data-editicon="'.$c->id.'" title="Change icon">'.self::catIcon($c->icon).'</button> '.$e($c->name)
            .' <span class="dl-count dl-count-sm">'.((int) ($counts[$c->id] ?? 0)).'</span></span>'
            .'<button class="dl-x" data-delcat="'.$c->id.'" title="Delete category">×</button></div>'
            .'<div class="dl-iconedit dl-iconrow" id="dl-iconedit-'.$c->id.'">'.$editIconOpts($c->id, $c->icon).'</div>')->implode('')
            ?: '<p class="dl-muted">No categories yet — add one below.</p>';

        $downloads = DlDownload::orderByDesc('created_at')->get()->map(fn ($d) => '<div class="dl-srow">'
            .'<span class="dl-srow-name"><a href="/downloads/'.$e($d->slug).'">'.$e($d->title).'</a>'
            .' <span class="dl-muted">'.number_format($d->download_count).' dl</span></span>'
            .'<button class="dl-x" data-deldl="'.$d->id.'" title="Delete download">×</button></div>')->implode('')
            ?: '<p class="dl-muted">No downloads yet.</p>';

        // "Add a download" (a full-page task with screenshots) lives only on the
        // standalone /downloads/manage page — the admin pane just has categories
        // + settings, no extra chrome.
        $heading = $embedded ? '' : '<h1 class="dl-title dl-m-title">Manage downloads</h1>';
        $addSection = $embedded ? '' : <<<HTML
          <section class="dl-sec dl-panel">
            <h2 class="dl-h2">Add a download</h2>
            <form id="dl-form">
              <label class="dl-l">Title<input name="title" required placeholder="What is it?"></label>
              <div class="dl-grid2">
                <label class="dl-l">Category<select name="category_id">{$catOptions}</select></label>
                <label class="dl-l">Version (optional)<input name="version" placeholder="e.g. 1.2.0"></label>
              </div>
              <label class="dl-l">Description<textarea name="description" rows="3" placeholder="What's in it, changelog, notes…"></textarea></label>
              <label class="dl-l">Screenshots (optional)
                <div id="dl-shots" class="dl-shots"></div>
                <label class="dl-shot-add" for="dl-shot-input"><span class="dl-shot-plus">＋</span> Add images</label>
                <input type="file" id="dl-shot-input" accept="image/png,image/jpeg,image/gif,image/webp" multiple hidden>
              </label>
              <div class="dl-source">
                <div class="dl-tabs"><button type="button" class="dl-tab on" data-tab="link">🔗 GitHub / link</button><button type="button" class="dl-tab" data-tab="file">⬆ Upload a file</button></div>
                <div class="dl-pane" data-pane="link"><label class="dl-l">GitHub repo or URL<input name="source" placeholder="owner/repo  ·  or  ·  https://…"></label>
                  <p class="dl-hint">Paste <b>owner/repo</b> to track its latest GitHub release, or any direct download URL.</p></div>
                <div class="dl-pane" data-pane="file" style="display:none">
                  <label class="dl-drop" for="dl-file"><span class="dl-drop-ico">⬆</span><span id="dl-file-status">Choose a file to upload (max {$maxMb} MB)</span></label>
                  <input type="file" id="dl-file" class="dl-file" hidden>
                </div>
              </div>
              <div class="dl-cf-foot"><button type="submit" class="dl-btn dl-ok">Add download</button><span id="dl-msg" class="dl-muted"></span></div>
            </form>
          </section>
        HTML;

        $body = <<<HTML
        <div class="dl-manage">
          {$heading}

          <section class="dl-sec dl-panel">
            <h2 class="dl-h2">Categories</h2>
            <p class="dl-muted dl-sec-desc">Group your downloads — click a category's icon to change it (pick an emoji or ⬆ upload your own). Deleting a category leaves its downloads uncategorised.</p>
            <input type="file" id="dl-cat-file" accept="image/png,image/jpeg,image/gif,image/webp,image/svg+xml" hidden>
            <div id="dl-cats" class="dl-rows">{$catList}</div>
            <form id="dl-catform" class="dl-catadd">
              <div class="dl-iconrow" id="dl-newicon">{$newIconOpts}</div>
              <div class="dl-catline">
                <input name="name" class="dl-catname" placeholder="New category name" required>
                <input type="hidden" name="icon" value="📁">
                <button type="submit" class="dl-btn dl-ok">+ Add category</button>
              </div>
            </form>
          </section>

          {$addSection}

          <section class="dl-sec dl-panel">
            <h2 class="dl-h2">All downloads</h2>
            <div id="dl-list" class="dl-rows">{$downloads}</div>
          </section>

          <section class="dl-sec dl-panel">
            <h2 class="dl-h2">Settings</h2>
            <form id="dl-setform" class="dl-catform">
              <label class="dl-l dl-l-inline">Max upload size (MB)<input name="max_upload_mb" type="number" min="1" max="2048" value="{$maxMb}"></label>
              <button type="submit" class="dl-btn">Save</button>
              <span id="dl-set-msg" class="dl-muted"></span>
            </form>
          </section>
        </div>
        HTML;

        $js = <<<'JS'
        var form = document.getElementById('dl-form');
        if (form) {
          var upload = { path: '', name: '', size: 0 };
          var shots = [];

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

          // Screenshots — upload each image, show removable thumbnails.
          var shotInput = document.getElementById('dl-shot-input');
          var shotBox = document.getElementById('dl-shots');
          function renderShots() {
            shotBox.innerHTML = shots.map(function (u, i) {
              return '<div class="dl-thumb" style="background-image:url(\'' + u + '\')"><button type="button" class="dl-thumb-x" data-i="' + i + '">×</button></div>';
            }).join('');
          }
          shotBox && shotBox.addEventListener('click', function (ev) {
            var x = ev.target.closest('.dl-thumb-x'); if (!x) return;
            shots.splice(parseInt(x.getAttribute('data-i'), 10), 1); renderShots();
          });
          shotInput && shotInput.addEventListener('change', function () {
            Array.prototype.slice.call(shotInput.files || []).forEach(function (f) {
              var fd = new FormData(); fd.append('file', f);
              fetch('/uploads/image', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, credentials: 'same-origin', body: fd })
                .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
                .then(function (d) { if (d.url) { shots.push(d.url); renderShots(); } })
                .catch(function () {});
            });
            shotInput.value = '';
          });

          form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var msg = document.getElementById('dl-msg');
            function v(n) { var el = form.querySelector('[name="' + n + '"]'); return el ? el.value.trim() : ''; }
            var activeTab = document.querySelector('.dl-tab.on').getAttribute('data-tab');
            var payload = { title: v('title'), category_id: v('category_id') || null, description: v('description'), version: v('version'), screenshots: shots };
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
        }

        // Custom icon uploads (shared file input; target = 'new' or a category id).
        var catFile = document.getElementById('dl-cat-file');
        var catUploadTarget = null;
        catFile && catFile.addEventListener('change', function () {
          var f = catFile.files && catFile.files[0]; if (!f) return;
          var target = catUploadTarget; catFile.value = '';
          var fd = new FormData(); fd.append('file', f);
          fetch('/uploads/image', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, credentials: 'same-origin', body: fd })
            .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
            .then(function (d) {
              if (!d.url) return;
              if (target === 'new') {
                var h = document.querySelector('#dl-catform [name="icon"]'); if (h) h.value = d.url;
                var row = document.getElementById('dl-newicon');
                row.querySelectorAll('.dl-iconopt').forEach(function (x) { x.classList.remove('on'); });
                var up = row.querySelector('[data-upload="new"]');
                if (up) { up.classList.add('on'); up.textContent = ''; up.style.backgroundImage = 'url(' + d.url + ')'; up.style.backgroundSize = 'cover'; }
              } else {
                fetch('/api/ext/dl/categories/' + target, { method: 'POST', headers: H, credentials: 'same-origin', body: JSON.stringify({ icon: d.url }) })
                  .then(function (r) { if (r.ok) location.reload(); });
              }
            })
            .catch(function () { alert('Upload failed.'); });
        });

        var newIcon = document.getElementById('dl-newicon');
        newIcon && newIcon.addEventListener('click', function (ev) {
          var up = ev.target.closest('[data-upload]');
          if (up) { catUploadTarget = up.getAttribute('data-upload'); catFile && catFile.click(); return; }
          var o = ev.target.closest('[data-icon]'); if (!o) return;
          newIcon.querySelectorAll('.dl-iconopt').forEach(function (x) { x.classList.remove('on'); x.style.backgroundImage = ''; });
          o.classList.add('on');
          var h = document.querySelector('#dl-catform [name="icon"]'); if (h) h.value = o.getAttribute('data-icon');
        });

        document.getElementById('dl-catform').addEventListener('submit', function (ev) {
          ev.preventDefault();
          var name = this.querySelector('[name="name"]').value.trim(); if (!name) return;
          var ic = this.querySelector('[name="icon"]'); var icon = ic ? ic.value : null;
          fetch('/api/ext/dl/categories', { method: 'POST', headers: H, credentials: 'same-origin', body: JSON.stringify({ name: name, icon: icon }) })
            .then(function (r) { if (r.ok) location.reload(); });
        });

        document.getElementById('dl-cats').addEventListener('click', function (ev) {
          var up = ev.target.closest('[data-upload]');
          if (up) { catUploadTarget = up.getAttribute('data-upload'); catFile && catFile.click(); return; }
          var edit = ev.target.closest('[data-editicon]');
          if (edit) { var row = document.getElementById('dl-iconedit-' + edit.getAttribute('data-editicon')); if (row) row.classList.toggle('open'); return; }
          var set = ev.target.closest('[data-seticon]');
          if (set) {
            fetch('/api/ext/dl/categories/' + set.getAttribute('data-seticon'), { method: 'POST', headers: H, credentials: 'same-origin', body: JSON.stringify({ icon: set.getAttribute('data-icon') }) })
              .then(function (r) { if (r.ok) location.reload(); });
            return;
          }
          var b = ev.target.closest('[data-delcat]');
          if (b) {
            if (!confirm('Delete this category? Its downloads become uncategorised.')) return;
            fetch('/api/ext/dl/categories/' + b.getAttribute('data-delcat') + '/delete', { method: 'POST', headers: H, credentials: 'same-origin' })
              .then(function (r) { if (r.ok) location.reload(); });
          }
        });
        document.getElementById('dl-list').addEventListener('click', function (ev) {
          var b = ev.target.closest('[data-deldl]'); if (!b) return;
          if (!confirm('Delete this download?')) return;
          fetch('/api/ext/dl/downloads/' + b.getAttribute('data-deldl') + '/delete', { method: 'POST', headers: H, credentials: 'same-origin' })
            .then(function (r) { if (r.ok) location.reload(); });
        });

        var setForm = document.getElementById('dl-setform');
        setForm && setForm.addEventListener('submit', function (ev) {
          ev.preventDefault();
          var msg = document.getElementById('dl-set-msg'); msg.textContent = 'Saving…';
          var mb = setForm.querySelector('[name="max_upload_mb"]').value;
          fetch('/api/ext/dl/settings', { method: 'POST', headers: H, credentials: 'same-origin', body: JSON.stringify({ max_upload_mb: mb }) })
            .then(function (r) { return r.json(); })
            .then(function () { msg.textContent = '✓ Saved'; })
            .catch(function () { msg.textContent = 'Could not save.'; });
        });
        JS;

        return ExtPage::render('Manage downloads', $body, self::css(), $js);
    }

    /** Shared page CSS (theme-token based). */
    private static function css(): string
    {
        return <<<CSS
        .dl-wrap,.dl-detail,.dl-manage{max-width:920px;margin:0 auto;padding:24px 16px 56px}
        .ext-embed .dl-wrap,.ext-embed .dl-detail,.ext-embed .dl-manage{padding:0}
        .dl-muted{color:rgb(var(--c-muted));font-size:14px}
        .dl-hero{position:relative;display:flex;align-items:flex-end;justify-content:space-between;gap:16px;padding:26px 28px;margin-bottom:22px;
          border-radius:22px;overflow:hidden;border:1px solid rgb(var(--c-border));
          background:radial-gradient(130% 150% at 0% 0%,rgba(91,91,214,.18),transparent 55%),
            radial-gradient(120% 150% at 100% 0%,rgba(168,85,247,.13),transparent 50%),rgb(var(--c-surface))}
        .dl-eyebrow{font-size:12px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:rgb(var(--c-primary));margin-bottom:6px}
        .dl-title{font-size:32px;font-weight:800;letter-spacing:-.02em;margin:0;color:rgb(var(--c-text))}
        .dl-hero-sub{margin-top:6px;font-size:14px;color:rgb(var(--c-muted))}
        .dl-actions{flex-shrink:0}
        .dl-tools{display:flex;align-items:center;gap:10px;margin-bottom:20px;padding:0 16px;border-radius:999px;
          border:1px solid rgb(var(--c-border));background:rgb(var(--c-surface))}
        .dl-search-ico{opacity:.6;font-size:14px}
        .dl-search{flex:1;border:none;background:none;padding:11px 0;font:inherit;font-size:14px;color:rgb(var(--c-text));outline:none}
        .dl-sec{margin-bottom:28px}
        .dl-sec-head{display:flex;align-items:center;gap:10px;margin-bottom:13px}
        .dl-h2{font-size:17px;font-weight:700;margin:0;color:rgb(var(--c-text))}
        .dl-count{font-size:12px;font-weight:700;color:rgb(var(--c-muted));background:rgb(var(--c-surface-2));border-radius:999px;padding:2px 9px}
        .dl-count-sm{padding:1px 7px}
        .dl-sec-desc{margin:0 0 12px}
        .dl-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:16px}
        .dl-card{display:flex;flex-direction:column;border:1px solid rgb(var(--c-border));border-radius:16px;
          background:rgb(var(--c-surface));overflow:hidden;text-decoration:none;transition:transform .16s ease,border-color .16s ease,box-shadow .16s ease}
        .dl-card:hover{transform:translateY(-4px);border-color:rgb(var(--c-primary));box-shadow:0 18px 36px -18px rgba(0,0,0,.5)}
        .dl-cover{height:152px;background-size:cover;background-position:center;background-color:rgb(var(--c-surface-2))}
        .dl-cover-blank{display:flex;align-items:center;justify-content:center;font-size:44px;opacity:.5;
          background:radial-gradient(130% 130% at 30% 15%,rgba(91,91,214,.16),transparent 60%),rgb(var(--c-surface-2))}
        .dl-card-pad{display:flex;flex-direction:column;gap:8px;padding:14px 16px 16px;flex:1}
        .dl-card-head{display:flex;align-items:center;gap:10px}
        .dl-ico{flex-shrink:0;width:46px;height:46px;border-radius:13px;display:flex;align-items:center;justify-content:center;
          font-size:23px;background:rgb(var(--c-surface-2));border:1px solid rgb(var(--c-border))}
        .dl-ico-sm{width:34px;height:34px;border-radius:10px;font-size:18px}
        .dl-ico-lg{width:68px;height:68px;border-radius:18px;font-size:34px}
        .dl-card-title{font-weight:700;font-size:15.5px;color:rgb(var(--c-text));overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .dl-card-desc{margin:0;font-size:13px;line-height:1.55;color:rgb(var(--c-text-2));
          display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
        .dl-card-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:auto;padding-top:4px}
        .dl-card-chips{display:flex;flex-wrap:wrap;gap:5px}
        .dl-chip{font-size:11px;font-weight:600;color:rgb(var(--c-text-2));background:rgb(var(--c-surface-2));padding:2px 8px;border-radius:999px}
        .dl-chip-link{color:rgb(var(--c-primary));background:rgba(91,91,214,.1)}
        .dl-card-dl{flex-shrink:0;color:rgb(var(--c-muted));font-size:12px;white-space:nowrap}
        .dl-dl-n{font-weight:800;color:rgb(var(--c-text));font-size:14px}
        .dl-dl-l{font-size:11px}
        .dl-gallery-wrap{margin:26px 0}.dl-gallery-h{margin-bottom:12px}
        .dl-gallery{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px}
        .dl-shot{display:block;aspect-ratio:16/10;border-radius:12px;border:1px solid rgb(var(--c-border));
          background-size:cover;background-position:center;background-color:rgb(var(--c-surface-2));transition:transform .15s,box-shadow .15s}
        .dl-shot:hover{transform:scale(1.02);box-shadow:0 12px 26px -14px rgba(0,0,0,.45)}
        .dl-shots{display:flex;flex-wrap:wrap;gap:9px;margin:7px 0 0}
        .dl-thumb{position:relative;width:88px;height:62px;border-radius:9px;background-size:cover;background-position:center;border:1px solid rgb(var(--c-border))}
        .dl-thumb-x{position:absolute;top:-7px;right:-7px;width:21px;height:21px;border-radius:50%;border:2px solid rgb(var(--c-surface));background:#dc2626;color:#fff;font-size:12px;line-height:1;cursor:pointer;padding:0}
        .dl-shot-add{display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:600;color:rgb(var(--c-text-2));
          background:rgb(var(--c-surface-2));border:1px dashed rgb(var(--c-border));border-radius:9px;padding:9px 15px;cursor:pointer;margin-top:8px;width:fit-content}
        .dl-shot-add:hover{border-color:rgb(var(--c-primary));color:rgb(var(--c-primary))}
        .dl-shot-plus{font-size:15px}
        .dl-btn{display:inline-flex;align-items:center;gap:6px;font:inherit;font-size:14px;font-weight:600;padding:9px 16px;border-radius:999px;
          border:1px solid rgb(var(--c-border));background:rgb(var(--c-surface));color:rgb(var(--c-text));cursor:pointer;text-decoration:none;transition:border-color .15s,transform .15s}
        .dl-btn:hover{border-color:rgb(var(--c-primary));transform:translateY(-1px)}
        .dl-ok{background:rgb(var(--c-primary));border-color:rgb(var(--c-primary));color:#fff}
        .dl-ok:hover{border-color:rgb(var(--c-primary))}
        .dl-del,.dl-x{color:rgb(var(--c-muted))}.dl-del:hover,.dl-x:hover{border-color:#dc2626;color:#dc2626}
        .dl-blank{text-align:center;padding:60px 16px;border:1px dashed rgb(var(--c-border));border-radius:18px}
        .dl-blank-ico{font-size:48px;opacity:.55;margin-bottom:10px}.dl-blank-t{font-size:17px;font-weight:700;color:rgb(var(--c-text));margin-bottom:4px}
        .dl-crumb{margin-bottom:14px}.dl-back{color:rgb(var(--c-primary));text-decoration:none;font-size:14px;font-weight:600}
        .dl-d-head{display:flex;align-items:center;gap:18px;margin-bottom:20px}
        .dl-d-title{font-size:27px;font-weight:800;letter-spacing:-.01em;margin:0;color:rgb(var(--c-text))}
        .dl-d-headmeta{min-width:0}
        .dl-getrow{display:flex;align-items:center;gap:14px;margin-bottom:24px;flex-wrap:wrap}
        .dl-get{font-size:15px;padding:13px 26px;box-shadow:0 12px 26px -12px rgb(var(--c-primary))}
        .dl-getcount{font-weight:600}
        .dl-desc{color:rgb(var(--c-text-2));line-height:1.7;margin-bottom:22px;white-space:pre-wrap}
        .dl-info{margin:0;border:1px solid rgb(var(--c-border));border-radius:14px;overflow:hidden}
        .dl-row{display:flex;border-top:1px solid rgb(var(--c-border))}.dl-row:first-child{border-top:none}
        .dl-row dt{width:150px;flex-shrink:0;padding:12px 18px;font-weight:600;font-size:13px;color:rgb(var(--c-text-2));background:rgb(var(--c-surface-2))}
        .dl-row dd{margin:0;padding:12px 18px;font-size:14px;color:rgb(var(--c-text))}
        .dl-row a{color:rgb(var(--c-primary));text-decoration:none}
        .dl-m-title{font-size:26px;margin-bottom:20px}
        .dl-topbar{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:18px;flex-wrap:wrap}
        .dl-panel{border:1px solid rgb(var(--c-border));border-radius:18px;background:rgb(var(--c-surface));padding:20px 22px}
        .dl-rows{margin-bottom:12px}
        .dl-grid2{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}
        .dl-l{display:block;font-size:13px;font-weight:600;color:rgb(var(--c-text-2));margin-bottom:14px}
        .dl-l input,.dl-l textarea,.dl-l select,.dl-catform input{display:block;width:100%;margin-top:6px;font:inherit;font-size:14px;font-weight:400;
          padding:10px 12px;border-radius:9px;border:1px solid rgb(var(--c-border));background:rgb(var(--c-appbg,var(--c-surface)));color:rgb(var(--c-text))}
        .dl-l input:focus,.dl-l textarea:focus,.dl-l select:focus,.dl-catform input:focus{outline:none;border-color:rgb(var(--c-primary))}
        .dl-l input[type="file"]{display:none}
        .dl-l-inline{display:flex;align-items:center;gap:10px;margin:0;flex:1}.dl-l-inline input{margin-top:0;width:120px}
        .dl-catform{display:flex;gap:10px;align-items:center;margin-top:6px}.dl-catform input{margin-top:0}
        .dl-catadd{margin-top:10px}
        .dl-catline{display:flex;gap:10px;align-items:center}
        .dl-catname{flex:0 1 280px;font:inherit;font-size:14px;padding:10px 12px;border-radius:9px;
          border:1px solid rgb(var(--c-border));background:rgb(var(--c-appbg,var(--c-surface)));color:rgb(var(--c-text))}
        .dl-catname:focus{outline:none;border-color:rgb(var(--c-primary))}
        .dl-iconrow{display:flex;flex-wrap:wrap;gap:5px;margin-bottom:11px}
        .dl-iconopt{font-size:16px;width:34px;height:34px;border-radius:9px;border:1px solid rgb(var(--c-border));
          background:rgb(var(--c-surface));cursor:pointer;line-height:1;padding:0}
        .dl-iconopt:hover{border-color:rgb(var(--c-primary))}
        .dl-iconopt.on{background:rgba(91,91,214,.13);border-color:rgb(var(--c-primary))}
        .dl-iconopt[style*="background-image"]{background-size:cover;background-position:center;color:transparent}
        .dl-iconup{font-size:14px;color:rgb(var(--c-text-2))}
        .dl-cat-ico{font-size:17px;width:32px;height:32px;border-radius:9px;border:1px solid transparent;
          background:rgb(var(--c-surface-2));cursor:pointer;line-height:1;padding:0;flex-shrink:0;overflow:hidden;
          display:inline-flex;align-items:center;justify-content:center}
        .dl-cat-ico:hover{border-color:rgb(var(--c-primary))}
        .dl-cat-img{width:100%;height:100%;object-fit:cover;border-radius:inherit;display:block}
        .dl-sec-ico{display:inline-flex;align-items:center;margin-right:8px;vertical-align:middle}
        .dl-sec-ico .dl-cat-img{width:1.1em;height:1.1em;border-radius:5px}
        .dl-iconedit{display:none;margin:-2px 0 8px;padding:11px;border:1px solid rgb(var(--c-border));border-radius:11px;background:rgb(var(--c-surface-2))}
        .dl-iconedit.open{display:flex}
        .dl-source{margin:4px 0 16px;border-top:1px dashed rgb(var(--c-border));padding-top:14px}
        .dl-tabs{display:flex;gap:6px;margin-bottom:14px}
        .dl-tab{font:inherit;font-size:13px;font-weight:600;padding:7px 14px;border-radius:999px;border:1px solid rgb(var(--c-border));
          background:rgb(var(--c-surface));color:rgb(var(--c-text-2));cursor:pointer}
        .dl-tab.on{background:rgb(var(--c-primary));border-color:rgb(var(--c-primary));color:#fff}
        .dl-hint{font-size:12px;color:rgb(var(--c-muted));margin:2px 0 0}
        .dl-drop{display:flex;flex-direction:column;align-items:center;gap:8px;padding:26px;border:1.5px dashed rgb(var(--c-border));
          border-radius:12px;cursor:pointer;color:rgb(var(--c-text-2));text-align:center;transition:border-color .15s,background .15s}
        .dl-drop:hover{border-color:rgb(var(--c-primary));background:rgb(var(--c-surface-2))}
        .dl-drop-ico{font-size:26px}
        .dl-cf-foot{display:flex;align-items:center;gap:12px;margin-top:8px}
        .dl-srow{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:11px 14px;border:1px solid rgb(var(--c-border));
          border-radius:11px;background:rgb(var(--c-surface));margin-bottom:7px}
        .dl-srow-name{color:rgb(var(--c-text));font-weight:500;display:flex;align-items:center;gap:8px}
        .dl-srow-name a{color:rgb(var(--c-text));text-decoration:none}.dl-srow-name a:hover{color:rgb(var(--c-primary))}
        .dl-x{border:1px solid transparent;background:none;font-size:18px;cursor:pointer;line-height:1;width:26px;height:26px;border-radius:7px}
        @media(max-width:560px){.dl-hero{flex-direction:column;align-items:flex-start}.dl-grid2{grid-template-columns:1fr}}
        CSS;
    }
}
