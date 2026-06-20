<?php

namespace Convoro\Ext\Downloads\Models;

use Illuminate\Database\Eloquent\Model;

class DlDownload extends Model
{
    protected $table = 'dl_downloads';

    protected $guarded = [];

    protected $casts = [
        'file_size' => 'integer',
        'download_count' => 'integer',
    ];

    public function category()
    {
        return $this->belongsTo(DlCategory::class, 'category_id');
    }

    /** Human-readable file size (e.g. "12.4 MB"). */
    public function sizeLabel(): ?string
    {
        $b = $this->file_size;
        if (! $b) {
            return null;
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = (int) floor(log(max($b, 1), 1024));
        $i = min($i, count($units) - 1);

        return round($b / (1024 ** $i), $i ? 1 : 0).' '.$units[$i];
    }
}
