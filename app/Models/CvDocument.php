<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CvDocument extends Model
{
    protected $fillable = [
        'name',
        'source_type',
        'source_filename',
        'source_html',
        'source_text',
        'header',
        'photo_path',
        'show_photo',
        'language',
        'parent_id',
        'pdf_stats',
    ];

    protected $casts = [
        'header' => 'array',
        'show_photo' => 'boolean',
        'pdf_stats' => 'array',
    ];

    public function sections()
    {
        return $this->hasMany(CvSection::class)->orderBy('position');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
