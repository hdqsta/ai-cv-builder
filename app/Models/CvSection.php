<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CvSection extends Model
{
    public const TYPES = ['summary', 'experience', 'project', 'education', 'certification', 'skills', 'other'];

    protected $fillable = ['type', 'heading', 'position', 'is_visible'];

    protected $casts = ['is_visible' => 'boolean'];

    public function document()
    {
        return $this->belongsTo(CvDocument::class, 'cv_document_id');
    }

    public function blocks()
    {
        return $this->hasMany(CvBlock::class)->orderBy('position');
    }

    public function scopeVisible($query)
    {
        return $query->where('is_visible', true);
    }
}
