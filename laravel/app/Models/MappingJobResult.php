<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A saved pair outcome for a job, separate from the suggestions shown on the mapping page. */
class MappingJobResult extends Model
{
    protected $fillable = [
        'job_id', 'clo_id', 'plo_id', 'processed', 'mapping_scales', 'explanation', 'error',
    ];

    protected $casts = [
        'clo_id' => 'integer',
        'plo_id' => 'integer',
        'processed' => 'boolean',
        'mapping_scales' => 'array',
    ];

    public function job(): BelongsTo
    {
        return $this->belongsTo(MappingJob::class, 'job_id', 'job_id');
    }
}
