<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CvBlock extends Model
{
    protected $fillable = ['title', 'subtitle', 'date', 'stack', 'body', 'position', 'is_visible'];

    protected $casts = [
        'body' => 'array',
        'is_visible' => 'boolean',
    ];

    public function section()
    {
        return $this->belongsTo(CvSection::class, 'cv_section_id');
    }

    public function scopeVisible($query)
    {
        return $query->where('is_visible', true);
    }
}
