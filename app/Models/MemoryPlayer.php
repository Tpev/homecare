<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class MemoryPlayer extends Model
{
    public const AVATARS = ['flowers', 'apple', 'trophy', 'hive', 'postcard', 'grapes'];

    protected $fillable = ['email', 'name', 'avatar', 'listed', 'registered_at'];

    protected $attributes = ['avatar' => 'flowers', 'listed' => false];

    protected $hidden = ['email', 'name_key'];

    protected function casts(): array
    {
        return [
            'listed' => 'boolean',
            'registered_at' => 'immutable_datetime',
        ];
    }

    public function registered(): bool
    {
        return $this->registered_at !== null;
    }

    protected function name(): Attribute
    {
        // Keep nickname uniqueness consistent across SQLite and MySQL collations.
        return Attribute::make(set: static function (?string $value): array {
            $name = $value === null ? null : Str::squish($value);

            return ['name' => $name, 'name_key' => $name === null ? null : Str::lower($name)];
        });
    }
}
