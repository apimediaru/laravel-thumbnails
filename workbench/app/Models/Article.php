<?php

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Article extends Model
{
    public function cover(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }
}
