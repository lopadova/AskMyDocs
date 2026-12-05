<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Rebuildable, source-bound material for the wiki home page. */
final class KbProjectManualDocument extends Model
{
    use BelongsToTenant;

    protected $primaryKey = 'document_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['payload' => 'array'];
}
