<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Experience extends Model
{
    use HasFactory;

    /** CV track an experience belongs to; 'all' is sent for every session track. */
    public const TRACKS = [
        'all' => 'Semua jalur',
        'dev' => 'Dev saja',
        'ops' => 'Ops/Support saja',
    ];

    protected $attributes = ['track' => 'all'];

    protected $fillable = [
        'track',
        'company',
        'position',
        'start_date',
        'end_date',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    /** Experiences sent for a session track: that track plus 'all'. Null = no filter. */
    public function scopeForTrack($query, ?string $track)
    {
        return $track === null ? $query : $query->whereIn('track', ['all', $track]);
    }

    public function bulletPoints()
    {
        return $this->hasMany(ExperienceBullet::class)->orderBy('order');
    }
}
