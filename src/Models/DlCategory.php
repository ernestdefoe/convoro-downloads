<?php

namespace Convoro\Ext\Downloads\Models;

use Illuminate\Database\Eloquent\Model;

class DlCategory extends Model
{
    protected $table = 'dl_categories';

    protected $guarded = [];

    public function downloads()
    {
        return $this->hasMany(DlDownload::class, 'category_id');
    }
}
