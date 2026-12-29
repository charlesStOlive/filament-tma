<?php

namespace CharlesStOlive\FilamentTma\Models;

use CharlesStOlive\FilamentTma\Models\Scopes\ClientScope;
use CharlesStOlive\FilamentTma\Support\HostedClients;
use CharlesStOlive\FilamentTma\Support\ServiceAccount;
use CharlesStOlive\FilamentTma\Support\Terms;
use CharlesStOlive\FilamentTma\Support\Tma;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * Une application cliente, vue du maître (CDC §6.2). Elle appelle le maître avec le jeton de `apiUser` ; le maître
 * l'appelle avec `token`, émis par elle. Une instance inactive n'est plus reconnue.
 *
 * @property string $uid
 * @property string $name
 * @property string|null $short_name le nom court du client (« EDM »), voir `Support\Terms`
 * @property bool $is_hosted un client sans application, hébergé ici (docs/ESPACE-EXT.md) : ni adresse, ni jeton, ni envoi
 * @property string|null $ticket_prefix hébergé : le début des numéros de ses demandes
 * @property string|null $url
 * @property string|null $panel_url son panneau tel que le navigateur l'ouvre (`panelUrl()`)
 * @property string|null $token
 * @property bool $is_active
 */
class Instance extends Model
{
    protected $table = 'tma_instances';

    protected $guarded = [];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'is_active' => 'boolean',
            'is_hosted' => 'boolean',
            'last_seen_at' => 'datetime',
            'last_pushed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new ClientScope);

        $flush = function (): void {
            Terms::flush();
            HostedClients::flush();
        };
        static::saved($flush);
        static::deleted($flush);
    }

    public function client(): MorphTo
    {
        return $this->morphTo();
    }

    public function apiUser(): BelongsTo
    {
        return $this->belongsTo(Tma::userModel(), 'api_user_id');
    }

    public function agentLinks(): HasMany
    {
        return $this->hasMany(AgentLink::class);
    }

    /** Les comptes des personnes d'un client hébergé. */
    public function hostedUsers(): HasMany
    {
        return $this->hasMany(HostedUser::class);
    }

    /** Une personne d'un client hébergé ne lit que la fiche de son client (`Scopes\ClientScope`). */
    public function limitToClient(Builder $query, string $uid): void
    {
        $query->where($query->qualifyColumn('uid'), $uid);
    }

    /** @param  array<int, string>  $hosted */
    public function hideFromSupport(Builder $query, array $hosted): void {}

    /** Les applications avec qui le maître échange : actives, et pas un client hébergé. */
    public function scopeConnected(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('is_hosted', false);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public static function forUid(?string $uid): ?self
    {
        return $uid === null ? null : static::query()->where('uid', $uid)->first();
    }

    /** Des tickets ou des tâches ont déjà été reçus de cette application, ou lui sont destinés : son identifiant ne change plus. */
    public function hasTickets(): bool
    {
        return Ticket::withTrashed()->where('source_instance_uid', $this->getOriginal('uid') ?? $this->uid)->exists()
            || ProjectTask::withTrashed()->where('target_instance_uid', $this->getOriginal('uid') ?? $this->uid)->exists();
    }

    /**
     * Le compte de service de l'application, ici : créé au besoin, dédié (sans rôle, jamais un compte de quelqu'un) ;
     * c'est à son jeton que le Support reconnaît l'application.
     */
    public function ensureServiceAccount(): Authenticatable
    {
        if ($this->apiUser !== null) {
            return $this->apiUser;
        }

        $base = 'tma-'.(Str::slug($this->name) ?: 'application');
        $email = $base.'@tma.local';

        if (ServiceAccount::isTaken($email)) {
            $email = $base.'-'.strtolower(substr($this->uid, -6)).'@tma.local';
        }

        $user = ServiceAccount::user($email, __('filament-tma::instances.service_account_name', ['name' => $this->name]));
        $this->forceFill(['api_user_id' => $user->getAuthIdentifier()])->save();
        $this->setRelation('apiUser', $user);

        return $user;
    }

    public function apiUrl(string $path = ''): string
    {
        return rtrim((string) $this->url, '/').'/api/tma/v1/'.ltrim($path, '/');
    }

    /**
     * Son panneau, tel que le navigateur l'ouvre (« https://desapp.fr/admin ») : les liens que le Support copie pour le
     * client (`Support\ClientLinks`). `panel_url`, sinon son adresse suivie de /admin ; en développement, l'adresse
     * n'est souvent joignable que d'un conteneur à l'autre (« http://desapp.test ») : il faut alors `panel_url`.
     */
    public function panelUrl(): string
    {
        return filled($this->panel_url) ? rtrim($this->panel_url, '/') : rtrim((string) $this->url, '/').'/admin';
    }
}
