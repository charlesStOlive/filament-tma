<?php

namespace CharlesStOlive\FilamentTma\Models;

use CharlesStOlive\FilamentTma\Support\HostedClients;
use CharlesStOlive\FilamentTma\Support\Tma;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Le compte d'une personne d'un client hébergé, dans le maître (docs/ESPACE-EXT.md) : son client, un seul. Elle y regarde
 * et y agit en client (`Support\Viewpoint`). Fermé (`disabled_at`), le compte n'entre plus et ne voit plus rien.
 *
 * @property int $instance_id
 * @property int $user_id
 * @property Carbon|null $disabled_at
 */
class HostedUser extends Model
{
    protected $table = 'tma_hosted_users';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['disabled_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => HostedClients::flush());
        static::deleted(fn () => HostedClients::flush());
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(Instance::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(Tma::userModel(), 'user_id');
    }
}
